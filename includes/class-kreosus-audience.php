<?php
/**
 * The audience of gated content, in the same model as a Kreosus post.
 *
 * @package Kreosus
 */

defined( 'ABSPATH' ) || exit;

/**
 * An audience is array{visibility: string, schedule: array}. visibility is
 * public, active_supporters, all_supporters or custom. A custom schedule has 1
 * to MAX_STAGES stages {audience, tier_id?, days?}, counted from the WordPress
 * publish date: each stage but the last lasts its days, the last one runs on.
 * Stages only widen (tiers, then active supporters, then all supporters, then
 * everyone), the same rule Kreosus checks when it saves a post.
 *
 * Kreosus decides who may read (POST /api/v1/me/access). This class only
 * stores, checks and reads audiences, and works out the public side for
 * signed-out readers: public, or a schedule stage that is public by now.
 *
 * Values saved by plugin 0.1 migrate on read: '' is public, 'any' is active
 * supporters, a tier id is a custom schedule of that one tier. Anything it cannot
 * read is the internal visibility "invalid", which no one but editors may read.
 */
final class Kreosus_Audience {

	const MAX_STAGES = 4;
	const MAX_DAYS   = 365;

	const VISIBILITIES = array( 'public', 'active_supporters', 'all_supporters', 'custom' );

	/** Stage audiences, narrowest first. */
	const RANKS = array(
		'tier'              => 0,
		'active_supporters' => 1,
		'all_supporters'    => 2,
		'public'            => 3,
	);

	/**
	 * An audience from a stored or typed value. Never fails: what cannot be read
	 * is "invalid", which stays closed.
	 *
	 * @param mixed $raw A stored gate (JSON or a 0.1 value) or an audience array.
	 * @return array{visibility: string, schedule: array}
	 */
	public static function from( $raw ) {
		if ( is_array( $raw ) ) {
			$checked = self::check( isset( $raw['visibility'] ) ? $raw['visibility'] : null, isset( $raw['schedule'] ) ? $raw['schedule'] : array() );
			return is_wp_error( $checked ) ? self::invalid() : $checked;
		}
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return self::make( 'public' );
		}
		if ( 'any' === strtolower( $raw ) ) {
			return self::make( 'active_supporters' );
		}
		if ( ctype_digit( $raw ) ) {
			return self::make( 'custom', array( self::tier_stage( (int) $raw ) ) );
		}
		if ( in_array( $raw, array( 'active_supporters', 'all_supporters' ), true ) ) {
			return self::make( $raw );
		}
		$decoded = json_decode( $raw, true );
		return is_array( $decoded ) ? self::from( $decoded ) : self::invalid();
	}

	/**
	 * Checks and normalizes a visibility and its schedule.
	 *
	 * @param mixed $visibility The visibility.
	 * @param mixed $schedule   The schedule, for custom.
	 * @param bool  $known_tier Refuse tiers the connected creator does not have (when the tiers are known).
	 * @return array{visibility: string, schedule: array}|WP_Error
	 */
	public static function check( $visibility, $schedule, $known_tier = false ) {
		if ( ! is_string( $visibility ) || ! in_array( $visibility, self::VISIBILITIES, true ) ) {
			return self::error( __( 'Choose who can read this.', 'kreosus' ) );
		}
		if ( 'custom' !== $visibility ) {
			return self::make( $visibility );
		}
		if ( ! is_array( $schedule ) || array() === $schedule || count( $schedule ) > self::MAX_STAGES || array_values( $schedule ) !== $schedule ) {
			/* translators: %d: the largest number of stages. */
			return self::error( sprintf( __( 'A schedule has 1 to %d stages.', 'kreosus' ), self::MAX_STAGES ) );
		}
		$tiers    = Kreosus_Membership::tiers();
		$stages   = array();
		$last     = count( $schedule ) - 1;
		$rank     = -1;
		$previous = null;
		foreach ( $schedule as $i => $stage ) {
			$audience = is_array( $stage ) && isset( $stage['audience'] ) ? $stage['audience'] : null;
			if ( ! is_string( $audience ) || ! isset( self::RANKS[ $audience ] ) ) {
				return self::error( __( 'Choose who can read at each stage.', 'kreosus' ) );
			}
			$entry = array( 'audience' => $audience );
			if ( 'tier' === $audience ) {
				$tier_id = isset( $stage['tier_id'] ) ? $stage['tier_id'] : null;
				if ( ! self::is_count( $tier_id ) || (int) $tier_id <= 0 ) {
					return self::error( __( 'Choose a tier for each tier stage.', 'kreosus' ) );
				}
				$amount = self::tier_amount( $tiers, (int) $tier_id );
				if ( $known_tier && array() !== $tiers && null === $amount ) {
					return self::error( __( 'One of the tiers no longer exists on Kreosus.', 'kreosus' ) );
				}
				if ( $rank > 0 || ( 0 === $rank && null !== $previous && null !== $amount && $amount >= $previous ) ) {
					return self::error( __( 'Each stage has to open the content to more people than the one before: tiers from the highest down, then active supporters, then all supporters, then everyone.', 'kreosus' ) );
				}
				$entry['tier_id'] = (int) $tier_id;
				$previous         = $amount;
			} elseif ( self::RANKS[ $audience ] <= $rank ) {
				return self::error( __( 'Each stage has to open the content to more people than the one before: tiers from the highest down, then active supporters, then all supporters, then everyone.', 'kreosus' ) );
			}
			if ( $i < $last ) {
				$days = isset( $stage['days'] ) ? $stage['days'] : null;
				if ( ! self::is_count( $days ) || (int) $days < 1 || (int) $days > self::MAX_DAYS ) {
					/* translators: %d: the largest number of days. */
					return self::error( sprintf( __( 'Each stage but the last needs 1 to %d days.', 'kreosus' ), self::MAX_DAYS ) );
				}
				$entry['days'] = (int) $days;
			}
			$rank     = self::RANKS[ $audience ];
			$stages[] = $entry;
		}
		if ( 1 === count( $stages ) && 'tier' !== $stages[0]['audience'] ) {
			// One stage of a plain audience is that audience.
			return self::make( $stages[0]['audience'] );
		}
		return self::make( 'custom', $stages );
	}

	/**
	 * The value stored in post meta: '' for public, else JSON.
	 *
	 * @param array $audience An audience.
	 * @return string
	 */
	public static function encode( array $audience ) {
		return 'public' === $audience['visibility'] ? '' : (string) wp_json_encode( $audience );
	}

	/**
	 * Whether everyone may read now, without asking Kreosus.
	 *
	 * @param array    $audience  An audience.
	 * @param int      $published The publish time (Unix).
	 * @param int|null $now       The time to check, now when null.
	 * @return bool
	 */
	public static function public_now( array $audience, $published, $now = null ) {
		if ( 'public' === $audience['visibility'] ) {
			return true;
		}
		if ( 'custom' !== $audience['visibility'] ) {
			return false;
		}
		$stage = self::current_stage( $audience, $published, $now );
		return 'public' === $stage['audience'];
	}

	/**
	 * When a schedule opens the content to everyone (Unix), or null.
	 *
	 * @param array $audience  An audience.
	 * @param int   $published The publish time (Unix).
	 * @return int|null
	 */
	public static function public_at( array $audience, $published ) {
		if ( 'custom' !== $audience['visibility'] ) {
			return null;
		}
		$start = (int) $published;
		foreach ( $audience['schedule'] as $stage ) {
			if ( 'public' === $stage['audience'] ) {
				return $start;
			}
			$start += isset( $stage['days'] ) ? (int) $stage['days'] * DAY_IN_SECONDS : 0;
		}
		return null;
	}

	/**
	 * The stage in force at a time; a plain visibility is its own one stage.
	 *
	 * @param array    $audience  An audience.
	 * @param int      $published The publish time (Unix).
	 * @param int|null $now       The time, now when null.
	 * @return array{audience: string, tier_id?: int, days?: int}
	 */
	public static function current_stage( array $audience, $published, $now = null ) {
		if ( 'custom' !== $audience['visibility'] ) {
			return array( 'audience' => 'invalid' === $audience['visibility'] ? 'tier' : $audience['visibility'] );
		}
		$now     = null === $now ? time() : (int) $now;
		$start   = (int) $published;
		$current = $audience['schedule'][0];
		foreach ( $audience['schedule'] as $stage ) {
			if ( $now < $start ) {
				break;
			}
			$current = $stage;
			$start  += isset( $stage['days'] ) ? (int) $stage['days'] * DAY_IN_SECONDS : PHP_INT_MAX - $start;
		}
		return $current;
	}

	/**
	 * The body of POST /api/v1/me/access and the audience fields of a Kreosus post.
	 *
	 * @param array $audience An audience (not invalid).
	 * @return array{visibility: string, schedule?: array}
	 */
	public static function api_fields( array $audience ) {
		$fields = array( 'visibility' => $audience['visibility'] );
		if ( 'custom' === $audience['visibility'] ) {
			$fields['schedule'] = $audience['schedule'];
		}
		return $fields;
	}

	/**
	 * A short description: "Active supporters", "Gold or higher, then everyone after 30 days".
	 *
	 * @param array $audience An audience.
	 * @return string
	 */
	public static function label( array $audience ) {
		switch ( $audience['visibility'] ) {
			case 'public':
				return __( 'Everyone', 'kreosus' );
			case 'active_supporters':
				return __( 'Active supporters', 'kreosus' );
			case 'all_supporters':
				return __( 'All supporters, past ones included', 'kreosus' );
			case 'custom':
				$parts = array();
				foreach ( $audience['schedule'] as $i => $stage ) {
					$who = self::stage_label( $stage );
					if ( 0 === $i ) {
						$parts[] = $who;
						continue;
					}
					$days = 0;
					for ( $j = 0; $j < $i; $j++ ) {
						$days += (int) $audience['schedule'][ $j ]['days'];
					}
					/* translators: 1: who can read, 2: a number of days. */
					$parts[] = sprintf( _n( '%1$s after %2$d day', '%1$s after %2$d days', $days, 'kreosus' ), $who, $days );
				}
				/* translators: list separator between schedule stages. */
				return implode( __( ', then ', 'kreosus' ), $parts );
		}
		return __( 'Closed: the saved setting cannot be read. Choose who can read again.', 'kreosus' );
	}

	/**
	 * Who one stage is for.
	 *
	 * @param array $stage A stage.
	 * @return string
	 */
	public static function stage_label( array $stage ) {
		switch ( $stage['audience'] ) {
			case 'tier':
				$tier = Kreosus_Membership::find_tier( (string) $stage['tier_id'] );
				return null === $tier
					/* translators: %d: a tier id. */
					? sprintf( __( 'Tier %d (not found)', 'kreosus' ), (int) $stage['tier_id'] )
					/* translators: %s: a tier name. */
					: sprintf( __( '%s or higher', 'kreosus' ), $tier['title'] );
			case 'active_supporters':
				return __( 'active supporters', 'kreosus' );
			case 'all_supporters':
				return __( 'all supporters', 'kreosus' );
		}
		return __( 'everyone', 'kreosus' );
	}

	/**
	 * An audience array.
	 *
	 * @param string $visibility The visibility.
	 * @param array  $schedule   The stages.
	 * @return array{visibility: string, schedule: array}
	 */
	private static function make( $visibility, array $schedule = array() ) {
		return array(
			'visibility' => $visibility,
			'schedule'   => $schedule,
		);
	}

	/**
	 * The closed audience of an unreadable value.
	 *
	 * @return array{visibility: string, schedule: array}
	 */
	public static function invalid() {
		return self::make( 'invalid' );
	}

	/**
	 * A one-tier stage.
	 *
	 * @param int $tier_id The tier.
	 * @return array{audience: string, tier_id: int}
	 */
	private static function tier_stage( $tier_id ) {
		return array(
			'audience' => 'tier',
			'tier_id'  => $tier_id,
		);
	}

	/**
	 * A tier's amount from the tier list, or null.
	 *
	 * @param array $tiers   Kreosus_Membership::tiers().
	 * @param int   $tier_id The tier.
	 * @return float|null
	 */
	private static function tier_amount( array $tiers, $tier_id ) {
		foreach ( $tiers as $tier ) {
			if ( (int) $tier['id'] === (int) $tier_id ) {
				return (float) $tier['amount'];
			}
		}
		return null;
	}

	/**
	 * Whether a value is a whole number, as an int or a string of digits.
	 *
	 * @param mixed $value The value.
	 * @return bool
	 */
	private static function is_count( $value ) {
		return is_int( $value ) || ( is_string( $value ) && '' !== $value && ctype_digit( $value ) );
	}

	/**
	 * A validation error.
	 *
	 * @param string $message The message.
	 * @return WP_Error
	 */
	private static function error( $message ) {
		return new WP_Error( 'kreosus_audience', $message );
	}
}
