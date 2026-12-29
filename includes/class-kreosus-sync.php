<?php
/**
 * Shares WordPress posts to Kreosus (WordPress to Kreosus only).
 *
 * @package Kreosus
 */

defined( 'ABSPATH' ) || exit;

/**
 * Off by default. While post sharing is on and the creator approved
 * kreosus.posts:write, a published post becomes one Kreosus post with the title,
 * a short text, the permalink, the featured image and the same audience as the
 * WordPress gate. Every change only schedules a WP-Cron event; the event looks at
 * the post as it is then and makes Kreosus match:
 *
 * - should be shared, no Kreosus post yet: create (with an Idempotency-Key)
 * - should be shared, Kreosus post exists: update when something changed
 * - should not be shared (unpublished, trashed, deleted, switched off), Kreosus post exists: delete
 *
 * A failure that can pass (network, 429, 5xx) is tried again with backoff, at
 * most MAX_ATTEMPTS times. Turning sharing off in the settings stops all calls
 * and leaves the Kreosus posts as they are.
 */
final class Kreosus_Sync {

	const HOOK            = 'kreosus_sync_post';
	const MAX_ATTEMPTS    = 5;
	const BACKOFF_SECONDS = 60;
	const TEXT_CHARS      = 300;
	const MAX_CONTENT     = 10000;
	const MAX_IMAGE_BYTES = 5242880;
	const IMAGE_TYPES     = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' );

	/**
	 * Seconds a save from the block editor waits before it is shared. The block
	 * editor saves the post over REST first and the Kreosus box (audience, teaser,
	 * per-post choice) in a second request; the run waits for that one.
	 */
	const REST_DELAY = 300;

	/**
	 * The stored image key after a PATCH that failed: never equal to a real key.
	 */
	const IMAGE_UNKNOWN = '?';

	/**
	 * Seconds after a create whose answer was lost before no request with its key
	 * can still make a post: Kreosus ends a request after 300 seconds and holds
	 * its key for 310.
	 */
	const LOST_WAIT = 900;

	/**
	 * Pages of LOST_LIMIT posts read at most while looking for a lost create's post.
	 */
	const LOST_PAGES = 10;
	const LOST_LIMIT = 100;

	/**
	 * Seconds before a run that did not read every post since a lost create goes on reading.
	 */
	const LOST_SCAN_DELAY = 60;

	/**
	 * Seconds after its first use that a key still keeps Kreosus from making a
	 * second post: Kreosus holds a key's answer for 24 hours, less an hour for clock drift.
	 */
	const KEY_WINDOW = 82800;

	/**
	 * The option that keeps a lost create's record once its post is deleted, with the post id appended.
	 */
	const LOST_OPTION = 'kreosus_sync_lost_';

	/**
	 * The remote argument of the event that settles the lost create of a deleted post.
	 */
	const LOST = 'lost';

	/**
	 * The option with deleted posts whose Kreosus copy may still be live, for the admin notice.
	 * It starts with LOST_OPTION, so uninstall removes it with the records.
	 */
	const LOST_NOTICE = 'kreosus_sync_lost_notice';

	/**
	 * The option row of a post's sync lock, with the post id appended. It starts with
	 * LOST_OPTION, so uninstall removes a lock a dead run left.
	 */
	const LOCK_OPTION = 'kreosus_sync_lost_lock_';

	/**
	 * Seconds a run may hold a post's sync lock: past the longest create, a token
	 * request and the create sent twice after a 401 (10 + 20 + 10 + 20 s of request
	 * timeouts), with the image encoding and two minutes to spare.
	 */
	const LOCK_SECONDS = 180;

	/**
	 * The single event, a day out, that queues the run of every deleted post's lost
	 * create that has none. It renews itself while such a record exists, so a run
	 * WP-Cron dropped (it writes its one option without a lock) is not lost for good.
	 */
	const RESUME_HOOK = 'kreosus_sync_resume';

	/**
	 * An autoloaded flag that a deleted post's lost-create record exists, so every
	 * request can arm the daily check without a query. It starts with LOST_OPTION,
	 * so uninstall removes it with the records.
	 */
	const LOST_FLAG = 'kreosus_sync_lost_flag';

	/**
	 * REST requests running now, so a save from the block editor can be told apart.
	 *
	 * @var int
	 */
	private static $rest = 0;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'pre_post_update', array( __CLASS__, 'before_update' ) );
		add_action( 'save_post', array( __CLASS__, 'save_toggle' ), 9, 2 );
		add_action( 'wp_after_insert_post', array( __CLASS__, 'after_insert' ), 10, 2 );
		add_action( 'before_delete_post', array( __CLASS__, 'before_delete' ) );
		add_action( self::HOOK, array( __CLASS__, 'run' ), 10, 3 );
		add_action( self::RESUME_HOOK, array( __CLASS__, 'daily_check' ) );
		add_action( 'init', array( __CLASS__, 'rearm' ) );
		add_action( 'admin_notices', array( __CLASS__, 'lost_notice' ) );
		add_action( 'admin_post_kreosus_dismiss_lost', array( __CLASS__, 'handle_dismiss_lost' ) );
		// Sharing on again (settings, or the approval that stores the client): the lost
		// creates of posts deleted meanwhile are looked for again.
		foreach ( array( Kreosus_Options::SETTINGS, Kreosus_Options::CLIENT ) as $option ) {
			add_action( 'add_option_' . $option, array( __CLASS__, 'resume_lost' ), 10, 0 );
			add_action( 'update_option_' . $option, array( __CLASS__, 'resume_lost' ), 10, 0 );
		}
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'rest_started' ) );
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'rest_ended' ) );
	}

	/**
	 * Filter rest_request_before_callbacks: a REST request starts.
	 *
	 * @param mixed $response The response so far.
	 * @return mixed
	 */
	public static function rest_started( $response ) {
		++self::$rest;
		return $response;
	}

	/**
	 * Filter rest_request_after_callbacks: a REST request ended.
	 *
	 * @param mixed $response The response.
	 * @return mixed
	 */
	public static function rest_ended( $response ) {
		self::$rest = max( 0, self::$rest - 1 );
		return $response;
	}

	/**
	 * Whether post sharing is on and approved.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return Kreosus_Options::settings()['sync_enabled'] && null !== Kreosus_Options::client() && Kreosus_Options::has_site_scope( Kreosus_Options::SCOPE_POSTS_WRITE );
	}

	/**
	 * The post types that can be shared.
	 *
	 * @return string[]
	 */
	public static function post_types() {
		/**
		 * Filters the post types the plugin shares to Kreosus.
		 *
		 * @param string[] $types Post types, ['post'] by default.
		 */
		return (array) apply_filters( 'kreosus_sync_post_types', array( 'post' ) );
	}

	/**
	 * Whether a post should be on Kreosus now: published, not password protected,
	 * of a shared type, and switched on (or left on the site default while the
	 * default is to share).
	 *
	 * @param WP_Post|null $post The post.
	 * @return bool
	 */
	public static function wanted( $post ) {
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || '' !== $post->post_password || ! in_array( $post->post_type, self::post_types(), true ) ) {
			return false;
		}
		$choice = (string) get_post_meta( $post->ID, Kreosus_Options::POST_SYNC, true );
		return 'on' === $choice || ( '' === $choice && Kreosus_Options::settings()['sync_default'] );
	}

	/**
	 * Saves the per-post choice from the meta box (the gate box's nonce).
	 *
	 * @param int     $post_id The post.
	 * @param WP_Post $post    The post.
	 */
	public static function save_toggle( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || ! isset( $_POST['kreosus_sync'] ) || ! isset( $_POST['kreosus_gate_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['kreosus_gate_nonce'] ) ), 'kreosus_gate_' . $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$choice = sanitize_key( wp_unslash( $_POST['kreosus_sync'] ) );
		if ( in_array( $choice, array( 'on', 'off' ), true ) ) {
			update_post_meta( $post_id, Kreosus_Options::POST_SYNC, $choice );
		} else {
			delete_post_meta( $post_id, Kreosus_Options::POST_SYNC );
		}
		unset( $post );
	}

	/**
	 * Action pre_post_update: a save from the block editor marks the post as waiting
	 * for its Kreosus box before the new text is stored. A run in another process
	 * between that store and wp_after_insert_post would send the new text under the
	 * old audience.
	 *
	 * @param int $post_id The post.
	 */
	public static function before_update( $post_id ) {
		if ( 0 === self::$rest || ! self::enabled() || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$type = get_post_type( $post_id );
		if ( false === $type || ! in_array( $type, self::post_types(), true ) || ! self::has_meta_box( $type ) ) {
			return;
		}
		self::set_box_wait( $post_id, time() + self::REST_DELAY );
	}

	/**
	 * Action wp_after_insert_post: runs after the post and its meta are saved, for
	 * publish, update, scheduled publish, unpublish and trash.
	 *
	 * @param int     $post_id The post.
	 * @param WP_Post $post    The post.
	 */
	public static function after_insert( $post_id, $post ) {
		if ( ! self::enabled() || ! $post instanceof WP_Post || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$box_saved = self::meta_box_save( $post_id );
		if ( $box_saved ) {
			self::set_box_wait( $post_id, 0 );
		}
		if ( ! self::wanted( $post ) && '' === (string) get_post_meta( $post_id, Kreosus_Options::POST_REMOTE_ID, true ) && array() === self::lost_tries( $post_id ) ) {
			return;
		}
		if ( self::$rest > 0 && self::has_meta_box( $post->post_type ) ) {
			// The block editor saves the Kreosus box in a request of its own after this
			// one. Until it lands, the audience and the per-post choice are the old ones:
			// no run sends the post before then, a retry or an earlier run neither.
			self::set_box_wait( $post_id, time() + self::REST_DELAY );
			self::schedule( $post_id, '', 0, self::REST_DELAY );
			return;
		}
		if ( $box_saved ) {
			// The Kreosus box is saved now: a run waiting for it can go at once.
			$args = array( (int) $post_id, '', 0 );
			$next = wp_next_scheduled( self::HOOK, $args );
			if ( false !== $next && $next > time() ) {
				wp_unschedule_event( $next, self::HOOK, $args );
			}
		}
		self::schedule( $post_id );
	}

	/**
	 * Until when the post waits for the block editor to save its Kreosus box, or 0.
	 *
	 * @param int $post_id The post.
	 * @return int
	 */
	private static function box_wait( $post_id ) {
		$state = self::state( $post_id );
		return isset( $state['box_wait'] ) ? (int) $state['box_wait'] : 0;
	}

	/**
	 * Marks the post as waiting for its Kreosus box save until a time, or clears the mark (0).
	 *
	 * @param int $post_id The post.
	 * @param int $until   A time, or 0.
	 */
	private static function set_box_wait( $post_id, $until ) {
		$state = self::state( $post_id );
		if ( 0 === (int) $until ) {
			if ( ! isset( $state['box_wait'] ) ) {
				return;
			}
			unset( $state['box_wait'] );
		} else {
			$state['box_wait'] = (int) $until;
		}
		self::write_state( $post_id, $state );
	}

	/**
	 * Whether the post editor shows the Kreosus box for a post type (as Kreosus_Gate::add_meta_box).
	 *
	 * @param string $post_type The post type.
	 * @return bool
	 */
	private static function has_meta_box( $post_type ) {
		$type = get_post_type_object( $post_type );
		return $type && $type->public && 'attachment' !== $post_type;
	}

	/**
	 * Whether this request saves the Kreosus box of the post (it carries the box's nonce).
	 *
	 * @param int $post_id The post.
	 * @return bool
	 */
	private static function meta_box_save( $post_id ) {
		return isset( $_POST['kreosus_gate_nonce'] ) && false !== wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['kreosus_gate_nonce'] ) ), 'kreosus_gate_' . $post_id );
	}

	/**
	 * Action before_delete_post: the Kreosus post id goes with the event, because
	 * the post meta is gone when it runs. The record of a create whose answer was
	 * lost moves to an option for the same reason, so the copy it may have made is
	 * still looked for and deleted. Its own event (remote self::LOST) settles it,
	 * apart from any new post that is given the same id later (an import).
	 *
	 * @param int $post_id The post.
	 */
	public static function before_delete( $post_id ) {
		if ( ! self::enabled() ) {
			return;
		}
		$remote = (string) get_post_meta( $post_id, Kreosus_Options::POST_REMOTE_ID, true );
		if ( '' !== $remote ) {
			self::schedule( (int) $post_id, $remote );
		}
		$record = self::create_record( $post_id );
		if ( empty( $record['tries'] ) ) {
			return;
		}
		$kept = self::create_record( $post_id, true );
		if ( ! empty( $kept['tries'] ) ) {
			// An earlier post with this id left a record too: look for both.
			foreach ( $kept['tries'] as $index => $try ) {
				$kept['tries'][ $index ]['key'] = isset( $try['key'] ) ? $try['key'] : ( isset( $kept['key'] ) ? $kept['key'] : '' );
			}
			$record['tries'] = array_merge( $kept['tries'], $record['tries'] );
			unset( $record['scan'] );
		}
		$record['title'] = (string) get_post_field( 'post_title', $post_id );
		self::write_create_record( $post_id, $record, true );
		self::schedule( (int) $post_id, self::LOST );
		self::watch_lost();
	}

	/**
	 * Schedules one sync run for a post, once.
	 *
	 * @param int    $post_id The post.
	 * @param string $remote  The Kreosus post id, for a post being deleted, or self::LOST.
	 * @param int    $attempt The attempt number, from 0.
	 * @param int    $delay   Seconds to wait.
	 */
	public static function schedule( $post_id, $remote = '', $attempt = 0, $delay = 0 ) {
		$args = array( (int) $post_id, (string) $remote, (int) $attempt );
		if ( false !== wp_next_scheduled( self::HOOK, $args ) ) {
			return;
		}
		wp_schedule_single_event( time() + (int) $delay, self::HOOK, $args );
		if ( 0 === $attempt && self::LOST !== (string) $remote && get_post( $post_id ) ) {
			self::set_state( $post_id, array( 'status' => 'queued' ) );
		}
	}

	/**
	 * The WP-Cron event: makes Kreosus match the post.
	 *
	 * @param int    $post_id The post.
	 * @param string $remote  The Kreosus post id of a deleted post, or self::LOST for the lost create of a deleted post.
	 * @param int    $attempt The attempt number, from 0.
	 */
	public static function run( $post_id, $remote = '', $attempt = 0 ) {
		if ( ! self::enabled() ) {
			return;
		}
		if ( self::LOST === (string) $remote ) {
			$post   = null;
			$again  = self::LOST;
			$result = self::settle_lost( (int) $post_id, null, (int) $attempt );
		} else {
			$post      = get_post( (int) $post_id );
			$remote_id = $post ? (int) get_post_meta( $post->ID, Kreosus_Options::POST_REMOTE_ID, true ) : 0;
			if ( 0 === $remote_id ) {
				$remote_id = (int) $remote;
			}
			$again  = $post ? '' : (string) $remote_id;
			$wanted = $post && self::wanted( $post );

			if ( $wanted ) {
				$wait = self::box_wait( $post->ID ) - time();
				if ( $wait > 0 ) {
					// The block editor has not saved the Kreosus box yet: what it holds now
					// may be new text under the old audience. Its save runs this at once.
					self::schedule( (int) $post_id, '', (int) $attempt, $wait );
					return;
				}
			}

			if ( $post && ! $wanted && 0 === $remote_id && array() !== self::lost_tries( $post->ID ) ) {
				$result = self::settle_lost( $post->ID, $post, (int) $attempt );
			} elseif ( $wanted && 0 === $remote_id ) {
				$result = self::create( $post );
			} elseif ( $wanted ) {
				$result = self::update( $post, $remote_id );
			} elseif ( 0 !== $remote_id ) {
				$result = self::remove( $post, $remote_id );
			} else {
				if ( $post ) {
					self::set_state( $post->ID, array( 'status' => 'off' ) );
				}
				return;
			}
		}
		if ( ! is_wp_error( $result ) ) {
			return;
		}
		if ( in_array( $result->get_error_code(), array( 'kreosus_lost_scan', 'kreosus_sync_busy', 'kreosus_sync_stale' ), true ) ) {
			// The look for a lost create's post read what one run may, or another run
			// holds the post's lock: it goes on soon and is not a failed try.
			self::schedule( (int) $post_id, $again, (int) $attempt, self::LOST_SCAN_DELAY );
			return;
		}

		Kreosus_Membership::log( 'post sync of ' . (int) $post_id, $result );
		$next = (int) $attempt + 1;
		if ( self::retriable( $result ) && $next < self::MAX_ATTEMPTS ) {
			$delay = self::BACKOFF_SECONDS * (int) pow( 4, (int) $attempt );
			self::schedule( (int) $post_id, $again, $next, $delay );
			if ( $post ) {
				self::set_state(
					$post->ID,
					array(
						'status'   => 'retrying',
						'error'    => $result->get_error_message(),
						'attempts' => $next,
						'next_at'  => time() + $delay,
					)
				);
			}
			return;
		}
		if ( $post ) {
			self::set_state(
				$post->ID,
				array(
					'status'   => 'error',
					'error'    => $result->get_error_message(),
					'attempts' => $next,
				)
			);
			return;
		}
		// A deleted post has no sidebar: its Kreosus copy may stay, so an admin is told.
		self::give_up( (int) $post_id, $result, self::LOST === $again );
	}

	/**
	 * Ends the work for a deleted post that failed for good and keeps the failure
	 * for the admin notice (lost_notice).
	 *
	 * @param int      $post_id The deleted post.
	 * @param WP_Error $error   The failure.
	 * @param bool     $lost    Whether it was the look for a lost create, whose record ends here.
	 */
	private static function give_up( $post_id, WP_Error $error, $lost ) {
		$title = '';
		if ( $lost ) {
			$record = self::create_record( $post_id, true );
			$title  = isset( $record['title'] ) ? (string) $record['title'] : '';
			self::write_create_record( $post_id, array(), true );
		}
		$list   = get_option( self::LOST_NOTICE, array() );
		$list   = is_array( $list ) ? $list : array();
		$list[] = array(
			'post'  => (int) $post_id,
			'title' => $title,
			'error' => $error->get_error_message(),
			'at'    => time(),
		);
		update_option( self::LOST_NOTICE, array_slice( $list, -20 ), false );
	}

	/**
	 * Action admin_notices: deleted posts whose Kreosus copy may still be live.
	 */
	public static function lost_notice() {
		if ( ! Kreosus_Settings::notice_screen() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$list = get_option( self::LOST_NOTICE, array() );
		if ( ! is_array( $list ) || array() === $list ) {
			return;
		}
		$items = '';
		foreach ( $list as $entry ) {
			$name   = isset( $entry['title'] ) && '' !== $entry['title'] ? (string) $entry['title'] : '#' . ( isset( $entry['post'] ) ? (int) $entry['post'] : 0 );
			$items .= '<li>' . esc_html( $name . ': ' . self::sentence( isset( $entry['error'] ) ? (string) $entry['error'] : '' ) ) . '</li>';
		}
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=kreosus_dismiss_lost' ), 'kreosus_dismiss_lost' );
		printf(
			'<div class="notice notice-warning"><p>%1$s</p><ul>%2$s</ul><p><a class="button-link" href="%3$s">%4$s</a></p></div>',
			esc_html__( 'Kreosus may still show a copy of these deleted posts, because sharing could not delete it. Check your posts on Kreosus and delete what should be gone.', 'kreosus' ),
			$items, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			esc_url( $dismiss ),
			esc_html__( 'Do not show again', 'kreosus' )
		);
	}

	/**
	 * Admin-post: hides the notice of deleted posts.
	 */
	public static function handle_dismiss_lost() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'kreosus' ), 403 );
		}
		check_admin_referer( 'kreosus_dismiss_lost' );
		delete_option( self::LOST_NOTICE );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Creates the Kreosus post. A create whose answer was lost more than a key
	 * window ago is looked for first: Kreosus no longer knows its key, so sending
	 * it again would make a second post.
	 *
	 * @param WP_Post $post The post.
	 * @return true|WP_Error
	 */
	private static function create( WP_Post $post ) {
		$fields = self::fields( $post );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		$image = self::image( $post );
		$key   = self::create_key( $post->ID );
		$tries = self::lost_tries( $post->ID );
		if ( array() !== $tries && self::first_try( $tries ) < time() - self::KEY_WINDOW ) {
			$found = self::find_lost( $post->ID );
			if ( is_wp_error( $found ) ) {
				return $found;
			}
			if ( array() !== $found['found'] ) {
				return self::adopt( $post, $found['found'] );
			}
			if ( $found['unsure'] ) {
				return self::unconfirmed();
			}
		}
		$answer = self::send_try( $post->ID, $fields, $image, $key );
		if ( self::key_reused( $answer ) ) {
			return self::recover( $post, $key, $fields, $image );
		}
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		return self::created( $post, $answer, $fields, $image, $key );
	}

	/**
	 * Sends a create and keeps a record of it from before it is sent, so a run in
	 * another process counts it while it is on its way. The record goes again when
	 * Kreosus answers that it made nothing.
	 *
	 * @param int        $post_id The post.
	 * @param array      $fields  The fields without images.
	 * @param array|null $image   The image.
	 * @param string     $key     The Idempotency-Key.
	 * @return array|WP_Error
	 */
	private static function send_try( $post_id, array $fields, $image, $key ) {
		// Held from the record to the answer: a settling run cannot end the record in between.
		$lock = self::lock( $post_id );
		if ( null === $lock ) {
			return self::busy();
		}
		// While this run waited, the post may have stopped being shared, been deleted,
		// or had its create settled and ended: then nothing is sent. The next run
		// starts over (with a new key when the post is shared again).
		clean_post_cache( $post_id );
		$record = self::create_record( $post_id );
		if ( ! self::wanted( get_post( $post_id ) ) || empty( $record['key'] ) || (string) $record['key'] !== (string) $key ) {
			self::unlock( $post_id, $lock );
			return new WP_Error( 'kreosus_sync_stale', 'The post changed while this run waited; the next run starts over.' );
		}
		$before = self::remember_try( $post_id, $fields, $image );
		$answer = self::send_create( $fields, $image, $key );
		// The post may have changed or gone while the request ran.
		clean_post_cache( $post_id );
		if ( null === $before && is_wp_error( $answer ) && ! self::uncertain( $answer ) ) {
			self::forget_try( $post_id, self::hash( $fields, $image ) );
		}
		self::unlock( $post_id, $lock );
		return $answer;
	}

	/**
	 * Sends POST /api/v1/posts.
	 *
	 * @param array      $fields The fields without images.
	 * @param array|null $image  The image.
	 * @param string     $key    The Idempotency-Key.
	 * @return array|WP_Error
	 */
	private static function send_create( array $fields, $image, $key ) {
		if ( null !== $image ) {
			$fields['images'] = array( $image['data'] );
		}
		return Kreosus_Connect::with_site_token(
			static function ( $token ) use ( $fields, $key ) {
				return Kreosus_Api::create_post( $token, $fields, $key );
			}
		);
	}

	/**
	 * Stores the Kreosus post of a create answer, then queues a run when the post
	 * stopped being wanted while the create ran (unpublished, trashed, switched off).
	 * A post deleted meanwhile keeps no meta: the Kreosus id rides with the run that
	 * deletes it, and the tries of this key leave the deleted post's record.
	 *
	 * @param WP_Post    $post   The post.
	 * @param array      $answer The answer.
	 * @param array      $fields The fields sent, without images.
	 * @param array|null $image  The image sent.
	 * @param string     $key    The Idempotency-Key it was sent with.
	 * @return true|WP_Error
	 */
	private static function created( WP_Post $post, array $answer, array $fields, $image, $key ) {
		if ( empty( $answer['post']['id'] ) ) {
			return new WP_Error( 'kreosus_bad_answer', __( 'Kreosus sent an incomplete answer. Try again in a minute.', 'kreosus' ) );
		}
		clean_post_cache( $post->ID );
		if ( get_post( $post->ID ) ) {
			update_post_meta( $post->ID, Kreosus_Options::POST_REMOTE_ID, (string) (int) $answer['post']['id'] );
			update_post_meta( $post->ID, Kreosus_Options::POST_REMOTE_URL, esc_url_raw( isset( $answer['post']['url'] ) ? (string) $answer['post']['url'] : '' ) );
			self::synced( $post, $fields, $image );
		} else {
			$kept = self::create_record( $post->ID, true );
			if ( ! empty( $kept['tries'] ) ) {
				$tries = array();
				foreach ( $kept['tries'] as $try ) {
					if ( ( isset( $try['key'] ) ? $try['key'] : ( isset( $kept['key'] ) ? $kept['key'] : '' ) ) !== $key ) {
						$tries[] = $try;
					}
				}
				$kept['tries'] = $tries;
				self::write_create_record( $post->ID, $kept, true );
			}
		}
		self::recheck( $post->ID, (int) $answer['post']['id'] );
		return true;
	}

	/**
	 * A save or a delete during a create saw no Kreosus id and queued nothing:
	 * look again. A post deleted since takes the Kreosus id along, because its
	 * meta is gone when the run comes.
	 *
	 * @param int $post_id   The post.
	 * @param int $remote_id The Kreosus post id the create got.
	 */
	private static function recheck( $post_id, $remote_id ) {
		clean_post_cache( $post_id );
		$now = get_post( $post_id );
		if ( ! self::wanted( $now ) ) {
			self::schedule( $post_id, $now ? '' : (string) (int) $remote_id );
		}
	}

	/**
	 * The record of the post's create that has not succeeded: key, lost tries and
	 * how far the look for a lost try's post got. It is in the post's sync state;
	 * a deleted post's ($orphan) is in an option, apart from any new post that is
	 * given the same id.
	 *
	 * @param int  $post_id The post.
	 * @param bool $orphan  Whether it is the record of a deleted post.
	 * @return array
	 */
	private static function create_record( $post_id, $orphan = false ) {
		if ( $orphan ) {
			$record = get_option( self::LOST_OPTION . (int) $post_id, array() );
			return is_array( $record ) ? $record : array();
		}
		$state = self::state( $post_id );
		return isset( $state['create'] ) && is_array( $state['create'] ) ? $state['create'] : array();
	}

	/**
	 * Stores the record of the post's create, or ends it (an empty record). A
	 * deleted post's record ends when no try is left in it.
	 *
	 * @param int   $post_id The post.
	 * @param array $record  The record.
	 * @param bool  $orphan  Whether it is the record of a deleted post.
	 */
	private static function write_create_record( $post_id, array $record, $orphan = false ) {
		if ( $orphan ) {
			if ( empty( $record['tries'] ) ) {
				delete_option( self::LOST_OPTION . (int) $post_id );
				if ( array() === self::lost_ids() ) {
					self::clear_flag();
				}
			} else {
				update_option( self::LOST_OPTION . (int) $post_id, $record, false );
				self::set_flag();
			}
			return;
		}
		$state = self::state( $post_id );
		if ( array() === $record ) {
			unset( $state['create'] );
		} else {
			$state['create'] = $record;
		}
		self::write_state( $post_id, $state );
	}

	/**
	 * The record as stored now, past this process's caches: another process may
	 * have written it since it was read.
	 *
	 * @param int  $post_id The post.
	 * @param bool $orphan  Whether it is the record of a deleted post.
	 * @return array
	 */
	private static function fresh_record( $post_id, $orphan ) {
		if ( $orphan ) {
			wp_cache_delete( self::LOST_OPTION . (int) $post_id, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		} else {
			wp_cache_delete( (int) $post_id, 'post_meta' );
		}
		return self::create_record( $post_id, $orphan );
	}

	/**
	 * The Idempotency-Key of the post's create: made once and used for every try
	 * until a create succeeds or a Kreosus post that is gone is made again.
	 *
	 * @param int $post_id The post.
	 * @return string
	 */
	private static function create_key( $post_id ) {
		$record = self::create_record( $post_id );
		if ( ! empty( $record['key'] ) ) {
			return (string) $record['key'];
		}
		$key = 'wp-' . substr( md5( home_url( '/' ) ), 0, 8 ) . '-' . (int) $post_id . '-' . wp_generate_uuid4();
		self::write_create_record(
			$post_id,
			array(
				'key'   => $key,
				'tries' => array(),
			)
		);
		return $key;
	}

	/**
	 * Keeps what a create sends, before it is sent, so the Kreosus post it may make
	 * can be found again: a fingerprint of the text, whether the text names this
	 * post alone (it ends with the permalink), when it was first and last sent, and
	 * the fields and image to send it again. No try that may have made a post is
	 * dropped; only the newest MAX_ATTEMPTS keep their fields, the older ones keep
	 * what finds their post.
	 *
	 * @param int        $post_id The post.
	 * @param array      $fields  The fields without images.
	 * @param array|null $image   The image.
	 * @return array|null|false The record of the same try before, null for a new one, false without a create key.
	 */
	private static function remember_try( $post_id, array $fields, $image ) {
		// A post deleted while its create runs has its record in the option.
		$orphan = ! get_post( $post_id );
		$record = self::create_record( $post_id, $orphan );
		if ( empty( $record['key'] ) ) {
			return false;
		}
		$hash   = self::hash( $fields, $image );
		$tries  = isset( $record['tries'] ) && is_array( $record['tries'] ) ? $record['tries'] : array();
		$before = null;
		foreach ( $tries as $index => $try ) {
			if ( $try['hash'] === $hash ) {
				$before                = $try;
				$tries[ $index ]['at'] = time();
				break;
			}
		}
		if ( null === $before ) {
			$tries[] = array(
				'hash'   => $hash,
				'text'   => md5( trim( isset( $fields['content'] ) ? (string) $fields['content'] : '' ) ),
				'fields' => $fields,
				'image'  => null === $image ? '' : $image['key'],
				'own'    => self::names_post( $fields, $post_id ),
				'first'  => time(),
				'at'     => time(),
			);
			$full    = 0;
			for ( $index = count( $tries ) - 1; $index >= 0; $index-- ) {
				if ( isset( $tries[ $index ]['fields'] ) && ++$full > self::MAX_ATTEMPTS ) {
					unset( $tries[ $index ]['fields'] );
				}
			}
		}
		$record['tries'] = $tries;
		self::write_create_record( $post_id, $record, $orphan );
		return $before;
	}

	/**
	 * Drops the record of a try Kreosus answered without making a post.
	 *
	 * @param int    $post_id The post.
	 * @param string $hash    The try's fingerprint.
	 */
	private static function forget_try( $post_id, $hash ) {
		$orphan = ! get_post( $post_id );
		$record = self::create_record( $post_id, $orphan );
		if ( empty( $record['tries'] ) || ! is_array( $record['tries'] ) ) {
			return;
		}
		$tries = array();
		foreach ( $record['tries'] as $try ) {
			if ( $try['hash'] !== $hash ) {
				$tries[] = $try;
			}
		}
		$record['tries'] = $tries;
		self::write_create_record( $post_id, $record, $orphan );
	}

	/**
	 * The fingerprint of a try's text, as a Kreosus post that holds it is matched.
	 *
	 * @param array $sent The try.
	 * @return string
	 */
	private static function try_text( array $sent ) {
		if ( isset( $sent['text'] ) ) {
			return (string) $sent['text'];
		}
		return md5( trim( isset( $sent['fields']['content'] ) ? (string) $sent['fields']['content'] : '' ) );
	}

	/**
	 * Whether a create text names one post alone: it ends with the post's permalink.
	 * A long text loses the permalink to the length limit, and then two posts with
	 * the same title and text send the same text.
	 *
	 * @param array $fields  The fields.
	 * @param int   $post_id The post.
	 * @return bool
	 */
	private static function names_post( array $fields, $post_id ) {
		$link = (string) get_permalink( $post_id );
		$text = trim( isset( $fields['content'] ) ? (string) $fields['content'] : '' );
		return '' !== $link && strlen( $text ) >= strlen( $link ) && substr( $text, -strlen( $link ) ) === $link;
	}

	/**
	 * When the first of the tries was sent.
	 *
	 * @param array[] $tries The lost tries.
	 * @return int
	 */
	private static function first_try( array $tries ) {
		$first = PHP_INT_MAX;
		foreach ( $tries as $try ) {
			$first = min( $first, isset( $try['first'] ) ? (int) $try['first'] : ( isset( $try['at'] ) ? (int) $try['at'] : 0 ) );
		}
		return $first;
	}

	/**
	 * The answer when a create may have made a post that cannot be confirmed.
	 *
	 * @return WP_Error
	 */
	private static function unconfirmed() {
		return new WP_Error( 'kreosus_create_unconfirmed', __( 'An earlier try may already have shared this post on Kreosus, and Kreosus did not confirm it. It was not shared again, so no second copy was made. Check your posts on Kreosus.', 'kreosus' ) );
	}

	/**
	 * Kreosus refused the key because an earlier create sent other content with it:
	 * that create made the post. Sending its content again with the same key returns
	 * the first answer and makes nothing. Never creates with a new key.
	 *
	 * @param WP_Post    $post   The post.
	 * @param string     $key    The Idempotency-Key.
	 * @param array      $fields The fields just sent.
	 * @param array|null $image  The image just sent.
	 * @return true|WP_Error
	 */
	private static function recover( WP_Post $post, $key, array $fields, $image ) {
		$tries = self::lost_tries( $post->ID );
		if ( array() !== $tries ) {
			// Found by its text, whatever image it was sent with.
			$found = self::find_lost( $post->ID );
			if ( is_wp_error( $found ) ) {
				return $found;
			}
			if ( array() !== $found['found'] ) {
				return self::adopt( $post, $found['found'] );
			}
			if ( $found['unsure'] ) {
				return self::unconfirmed();
			}
		}
		$now = self::hash( $fields, $image );
		foreach ( $tries as $try ) {
			if ( $try['hash'] === $now || empty( $try['fields'] ) ) {
				continue;
			}
			$was = null;
			if ( '' !== $try['image'] ) {
				$was = self::attachment_image( (int) strtok( $try['image'], ':' ) );
				if ( null === $was || $was['key'] !== $try['image'] ) {
					// The image file changed since: the same request cannot be sent again.
					continue;
				}
			}
			$answer = self::send_try( $post->ID, $try['fields'], $was, $key );
			if ( self::key_reused( $answer ) ) {
				continue;
			}
			if ( is_wp_error( $answer ) ) {
				return $answer;
			}
			$done = self::created( $post, $answer, $try['fields'], $was, $key );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
			// Kreosus holds the content of that try: bring it up to date.
			return self::update( $post, (int) $answer['post']['id'] );
		}
		return self::unconfirmed();
	}

	/**
	 * The creates of the post whose answer was lost, while its create is not settled.
	 *
	 * @param int  $post_id The post.
	 * @param bool $orphan  Whether it is the record of a deleted post.
	 * @return array[]
	 */
	private static function lost_tries( $post_id, $orphan = false ) {
		$record = self::create_record( $post_id, $orphan );
		return isset( $record['tries'] ) && is_array( $record['tries'] ) ? $record['tries'] : array();
	}

	/**
	 * Looks for the Kreosus post that a create whose answer was lost made: among
	 * the live posts this site wrote (GET /api/v1/posts lists only those, newest
	 * first), the ones whose text is the text a try sent. A post a WordPress post
	 * holds as its own is never taken (for a live post: another one). A match on a
	 * text that does not name this post alone (its permalink was cut off) cannot be
	 * told from another post's and is only reported as unsure.
	 *
	 * One run reads at most LOST_PAGES pages; the look goes on from there on the
	 * next run (kreosus_lost_scan), so every post since the first try is read. A
	 * text added while a look is under way is looked for from the top, down to its
	 * own first try, and the look goes on where it was.
	 *
	 * @param int  $post_id The post.
	 * @param bool $orphan  Whether it is the record of a deleted post.
	 * @return array{found: array<int, string>, unsure: bool}|WP_Error found: Kreosus post id => URL, newest first.
	 */
	private static function find_lost( $post_id, $orphan = false ) {
		$record = self::create_record( $post_id, $orphan );
		$tries  = isset( $record['tries'] ) && is_array( $record['tries'] ) ? $record['tries'] : array();
		$want   = array();
		foreach ( $tries as $try ) {
			$text          = self::try_text( $try );
			$want[ $text ] = ! empty( $try['own'] ) || ! empty( $want[ $text ] );
		}
		$owner  = $orphan ? 0 : (int) $post_id;
		$scan   = isset( $record['scan'] ) && is_array( $record['scan'] ) ? $record['scan'] : null;
		$found  = null !== $scan && isset( $scan['found'] ) && is_array( $scan['found'] ) ? $scan['found'] : array();
		$unsure = null !== $scan && ! empty( $scan['unsure'] );
		if ( null !== $scan ) {
			$covered = isset( $scan['texts'] ) && is_array( $scan['texts'] ) ? $scan['texts'] : array();
			$new     = array_diff_key( $want, array_flip( $covered ) );
			if ( array() !== $new ) {
				// Their posts, if any, are newer than the pages read so far.
				$new_tries = array();
				foreach ( $tries as $try ) {
					if ( isset( $new[ self::try_text( $try ) ] ) ) {
						$new_tries[] = $try;
					}
				}
				$head = self::read_pages( $new, self::first_try( $new_tries ) - DAY_IN_SECONDS, 1, $owner, $found, $unsure );
				if ( is_wp_error( $head ) ) {
					return $head;
				}
				// More than a run's pages since then: the look starts again.
				$scan = true === $head ? array_merge( $scan, array( 'texts' => array_keys( $want ) ) ) : null;
			}
		}
		if ( null === $scan ) {
			$scan   = array(
				'page'  => 1,
				'texts' => array_keys( $want ),
			);
			$found  = array();
			$unsure = false;
		}
		// Posts made a day before the first try cannot be its post (a day covers clock drift).
		$next = self::read_pages( $want, self::first_try( $tries ) - DAY_IN_SECONDS, max( 1, (int) $scan['page'] ), $owner, $found, $unsure );
		if ( is_wp_error( $next ) ) {
			return $next;
		}
		// The create this look was for may have ended, and a new one begun, while it read.
		$key = isset( $record['key'] ) ? (string) $record['key'] : '';
		if ( true === $next ) {
			$saved = self::save_scan( $post_id, $orphan, null, $key );
			if ( true !== $saved ) {
				return $saved;
			}
			return array(
				'found'  => $found,
				'unsure' => $unsure,
			);
		}
		$saved = self::save_scan(
			$post_id,
			$orphan,
			array(
				'page'   => $next,
				'texts'  => $scan['texts'],
				'found'  => $found,
				'unsure' => $unsure,
			),
			$key
		);
		if ( true !== $saved ) {
			return $saved;
		}
		// Never shown: run() queues the next part of the look.
		return new WP_Error( 'kreosus_lost_scan', 'The look for a lost create goes on in the next run.' );
	}

	/**
	 * Stores how far the look got, or drops it (null), into the record as it is now:
	 * under the post's lock and read again, so a try another run recorded during the
	 * look stays. The record must still be the one the look read (the same key):
	 * a create that ended meanwhile, or a new one begun since, makes the look stale,
	 * and nothing is written.
	 *
	 * @param int        $post_id The post.
	 * @param bool       $orphan  Whether it is the record of a deleted post.
	 * @param array|null $scan    The progress, or null.
	 * @param string     $key     The key of the record the look read.
	 * @return true|WP_Error kreosus_sync_busy when another run holds the lock, kreosus_sync_stale when the record is another one now.
	 */
	private static function save_scan( $post_id, $orphan, $scan, $key ) {
		$lock = self::lock( $post_id );
		if ( null === $lock ) {
			return self::busy();
		}
		$record = self::fresh_record( $post_id, $orphan );
		if ( empty( $record['tries'] ) || ! isset( $record['key'] ) || (string) $record['key'] !== $key ) {
			self::unlock( $post_id, $lock );
			return new WP_Error( 'kreosus_sync_stale', 'The create this look was for ended meanwhile; the next run starts over.' );
		}
		if ( null !== $scan || isset( $record['scan'] ) ) {
			if ( null === $scan ) {
				unset( $record['scan'] );
			} else {
				$record['scan'] = $scan;
			}
			self::write_create_record( $post_id, $record, $orphan );
		}
		self::unlock( $post_id, $lock );
		return true;
	}

	/**
	 * Reads at most LOST_PAGES pages of this site's live Kreosus posts from a page,
	 * matching the texts wanted, down to a time.
	 *
	 * @param array<string, bool> $want   Text fingerprint => whether it names this post alone.
	 * @param int                 $since  Posts made before this are not read.
	 * @param int                 $start  The first page.
	 * @param int                 $owner  The post whose own Kreosus post may match, 0 for none.
	 * @param array<int, string>  $found  Matches that name this post alone, added to.
	 * @param bool                $unsure Set when a text that does not name this post alone matched.
	 * @return true|int|WP_Error True when every post down to $since was read, else the page to go on from (the last one read: posts made meanwhile push older ones down).
	 */
	private static function read_pages( array $want, $since, $start, $owner, array &$found, &$unsure ) {
		for ( $page = $start; $page < $start + self::LOST_PAGES; $page++ ) {
			$answer = Kreosus_Connect::with_site_token(
				static function ( $token ) use ( $page ) {
					return Kreosus_Api::posts( $token, $page, self::LOST_LIMIT );
				}
			);
			if ( is_wp_error( $answer ) ) {
				return $answer;
			}
			$done  = empty( $answer['has_more'] );
			$items = isset( $answer['items'] ) && is_array( $answer['items'] ) ? $answer['items'] : array();
			foreach ( $items as $item ) {
				if ( ! is_array( $item ) || empty( $item['id'] ) ) {
					continue;
				}
				$made = isset( $item['created_at'] ) ? strtotime( (string) $item['created_at'] ) : false;
				if ( false !== $made && $made < $since ) {
					$done = true;
					break;
				}
				$text = md5( isset( $item['content'] ) ? trim( (string) $item['content'] ) : '' );
				if ( ! isset( $want[ $text ] ) || 0 !== self::owner( (int) $item['id'], $owner ) ) {
					continue;
				}
				if ( $want[ $text ] ) {
					$found[ (int) $item['id'] ] = isset( $item['url'] ) ? (string) $item['url'] : '';
				} else {
					$unsure = true;
				}
			}
			if ( $done ) {
				return true;
			}
		}
		return $page - 1;
	}

	/**
	 * The WordPress post, other than this one, that holds a Kreosus post as its own, or 0.
	 *
	 * @param int $remote_id The Kreosus post id.
	 * @param int $post_id   This post, 0 to count every post.
	 * @return int
	 */
	private static function owner( $remote_id, $post_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lookup by meta value, only for a match while a lost create is looked for.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s AND post_id <> %d LIMIT 1",
				Kreosus_Options::POST_REMOTE_ID,
				(string) (int) $remote_id,
				(int) $post_id
			)
		);
	}

	/**
	 * Takes over the Kreosus post a lost create made and brings it up to date. Its
	 * image is not known, so it is sent again. A second copy the same create made
	 * is deleted. A post deleted meanwhile takes nothing: the run for its record
	 * deletes what its creates made.
	 *
	 * @param WP_Post            $post  The post.
	 * @param array<int, string> $found Kreosus post id => URL, newest first.
	 * @return true|WP_Error
	 */
	private static function adopt( WP_Post $post, array $found ) {
		if ( ! get_post( $post->ID ) ) {
			return true;
		}
		$ids  = array_keys( $found );
		$keep = (int) array_shift( $ids );
		foreach ( $ids as $extra ) {
			$gone = self::delete_remote( (int) $extra );
			if ( is_wp_error( $gone ) ) {
				return $gone;
			}
		}
		update_post_meta( $post->ID, Kreosus_Options::POST_REMOTE_ID, (string) $keep );
		update_post_meta( $post->ID, Kreosus_Options::POST_REMOTE_URL, esc_url_raw( $found[ $keep ] ) );
		$state = self::state( $post->ID );
		unset( $state['hash'], $state['create'] );
		$state['image'] = self::IMAGE_UNKNOWN;
		self::write_state( $post->ID, $state );
		$done = self::update( $post, $keep );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		self::recheck( $post->ID, $keep );
		return true;
	}

	/**
	 * Settles a create whose answer was lost, for a post that should not be on
	 * Kreosus or was deleted: deletes the post the create made, or, once no try can
	 * still land, ends the create, so the next share starts with a new key. A copy
	 * that cannot be told from another post's is left for a person. The record ends
	 * only while it holds the tries this run judged: a try another run recorded
	 * meanwhile may still land.
	 *
	 * @param int          $post_id The post.
	 * @param WP_Post|null $post    The post, null for the record of a deleted post.
	 * @param int          $attempt The attempt number of this run.
	 * @return true|WP_Error
	 */
	private static function settle_lost( $post_id, $post, $attempt ) {
		$orphan = null === $post;
		$again  = $orphan ? self::LOST : '';
		$tries  = self::lost_tries( $post_id, $orphan );
		if ( array() === $tries ) {
			self::write_create_record( $post_id, array(), $orphan );
			return true;
		}
		$found = self::find_lost( $post_id, $orphan );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		foreach ( array_keys( $found['found'] ) as $remote_id ) {
			$gone = self::delete_remote( (int) $remote_id );
			if ( is_wp_error( $gone ) ) {
				return $gone;
			}
		}
		$wait = 0;
		if ( array() === $found['found'] && ! $found['unsure'] ) {
			$last = 0;
			foreach ( $tries as $try ) {
				$last = max( $last, isset( $try['at'] ) ? (int) $try['at'] : 0 );
			}
			$wait = $last + self::LOST_WAIT - time();
		}
		// No try is recorded or sent while this run holds the lock (send_try takes it
		// too), so the record read now is the one that ends.
		$lock = self::lock( $post_id );
		if ( null === $lock ) {
			self::schedule( $post_id, $again, $attempt, self::LOST_SCAN_DELAY );
			return true;
		}
		$now = self::lost_tries_of( self::fresh_record( $post_id, $orphan ) );
		if ( $wait > 0 || self::try_marks( $now ) !== self::try_marks( $tries ) ) {
			self::unlock( $post_id, $lock );
			// A try sent a moment ago, or since this run read the record, may still be
			// running on Kreosus: look again once it can no longer land.
			$last = 0;
			foreach ( $now as $try ) {
				$last = max( $last, isset( $try['at'] ) ? (int) $try['at'] : 0 );
			}
			self::schedule( $post_id, $again, $attempt, max( $wait, $last + self::LOST_WAIT - time(), 0 ) );
			return true;
		}
		if ( $found['unsure'] ) {
			// Never deleted on a guess: the error goes to the log, and to the sidebar or,
			// for a deleted post, the admin notice, whose give_up() reads the title from
			// the record and then ends it.
			if ( ! $orphan ) {
				self::write_create_record( $post_id, array() );
			}
			self::unlock( $post_id, $lock );
			return self::unconfirmed();
		}
		if ( $post ) {
			delete_post_meta( $post_id, Kreosus_Options::POST_REMOTE_ID );
			delete_post_meta( $post_id, Kreosus_Options::POST_REMOTE_URL );
			self::set_state( $post_id, array( 'status' => array() === $found['found'] ? 'off' : 'removed' ) );
		}
		self::write_create_record( $post_id, array(), $orphan );
		self::unlock( $post_id, $lock );
		return true;
	}

	/**
	 * Takes the post's sync lock: a row in the options table that only one INSERT can
	 * create (as Kreosus_Membership's refresh lock). A lock older than LOCK_SECONDS
	 * (its run died) is taken over with a compare-and-swap on its value.
	 *
	 * @param int $post_id The post.
	 * @return string|null The lock value to release it with, or null when another run holds it.
	 */
	private static function lock( $post_id ) {
		global $wpdb;
		$name  = self::LOCK_OPTION . (int) $post_id;
		$value = ( time() + self::LOCK_SECONDS ) . ':' . wp_generate_password( 16, false );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- an atomic lock; the options API cannot insert only when absent.
		if ( 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value ) ) ) {
			return $value;
		}
		$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		if ( null !== $held && (int) strtok( (string) $held, ':' ) < time()
			&& 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, $name, $held ) ) ) {
			return $value;
		}
		// phpcs:enable
		return null;
	}

	/**
	 * Releases the post's sync lock, when it is still this run's.
	 *
	 * @param int    $post_id The post.
	 * @param string $value   The value lock() returned.
	 */
	private static function unlock( $post_id, $value ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the lock row lock() wrote.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK_OPTION . (int) $post_id, $value ) );
	}

	/**
	 * The answer of a run that could not take the post's sync lock. Never shown:
	 * run() tries again soon without counting a failed try.
	 *
	 * @return WP_Error
	 */
	private static function busy() {
		return new WP_Error( 'kreosus_sync_busy', 'Another run holds the sync lock of this post.' );
	}

	/**
	 * Queues the run of every deleted post's lost create that has none, while sharing
	 * is on. A run that came while sharing was off did nothing and is gone.
	 */
	public static function resume_lost() {
		if ( ! self::enabled() ) {
			return;
		}
		foreach ( self::lost_ids() as $post_id ) {
			$queued = false;
			for ( $attempt = 0; $attempt < self::MAX_ATTEMPTS && ! $queued; $attempt++ ) {
				$queued = false !== wp_next_scheduled( self::HOOK, array( $post_id, self::LOST, $attempt ) );
			}
			if ( ! $queued ) {
				self::schedule( $post_id, self::LOST );
			}
		}
	}

	/**
	 * The ids of the deleted posts whose lost create has a record.
	 *
	 * @return int[]
	 */
	private static function lost_ids() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the records are named by post id; no options API lists them.
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::LOST_OPTION ) . '%' ) );
		$ids   = array();
		foreach ( $names as $name ) {
			if ( preg_match( '/^' . preg_quote( self::LOST_OPTION, '/' ) . '(\d+)$/', (string) $name, $match ) ) {
				$ids[] = (int) $match[1];
			}
		}
		return $ids;
	}

	/**
	 * Action RESUME_HOOK: queues what resume_lost() finds missing, and the next check
	 * while a record is left. Sharing off queues nothing, but the check goes on, so
	 * sharing turned on again without a changed option is still caught.
	 */
	public static function daily_check() {
		self::resume_lost();
		if ( array() !== self::lost_ids() ) {
			self::watch_lost();
		} else {
			self::clear_flag();
		}
	}

	/**
	 * Clears the flag that a lost-create record exists, then reads the records again
	 * from the database: one another run stored meanwhile saw the flag still set and
	 * left it, so it is set again.
	 */
	private static function clear_flag() {
		delete_option( self::LOST_FLAG );
		if ( array() !== self::lost_ids() ) {
			self::set_flag();
		}
	}

	/**
	 * Sets the flag in the database, whatever this request's options cache holds:
	 * another request may have cleared it since this one cached it. Only a deleted
	 * post's record write calls this, which is rare.
	 */
	private static function set_flag() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- an upsert past the cache; the cache is dropped right after.
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'yes') ON DUPLICATE KEY UPDATE option_value = '1'", self::LOST_FLAG ) );
		wp_cache_delete( self::LOST_FLAG, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Action init: arms the daily check again while a lost-create record exists. A
	 * request that read the cron option before this one's events were added writes
	 * its copy back without them; the next request restores the check.
	 */
	public static function rearm() {
		if ( ! get_option( self::LOST_FLAG ) || false !== wp_next_scheduled( self::RESUME_HOOK ) ) {
			return;
		}
		// A flag left without records (an old cache, a failed write) heals here.
		if ( array() === self::lost_ids() ) {
			self::clear_flag();
			return;
		}
		self::watch_lost();
	}

	/**
	 * Schedules the daily check, once.
	 */
	private static function watch_lost() {
		if ( false === wp_next_scheduled( self::RESUME_HOOK ) ) {
			wp_schedule_single_event( time() + DAY_IN_SECONDS, self::RESUME_HOOK );
		}
	}

	/**
	 * The tries of a record.
	 *
	 * @param array $record The record.
	 * @return array[]
	 */
	private static function lost_tries_of( array $record ) {
		return isset( $record['tries'] ) && is_array( $record['tries'] ) ? $record['tries'] : array();
	}

	/**
	 * What tells the tries of a record apart from those of a later read: each try and when it was last sent.
	 *
	 * @param array[] $tries The tries.
	 * @return string[]
	 */
	private static function try_marks( array $tries ) {
		$marks = array();
		foreach ( $tries as $try ) {
			$marks[] = ( isset( $try['hash'] ) ? $try['hash'] : '' ) . ':' . ( isset( $try['at'] ) ? (int) $try['at'] : 0 );
		}
		sort( $marks );
		return $marks;
	}

	/**
	 * Whether a failed call may have been carried out by Kreosus all the same: no
	 * answer, or a timeout or server error on the way back.
	 *
	 * @param mixed $answer The answer.
	 * @return bool
	 */
	private static function uncertain( $answer ) {
		if ( ! is_wp_error( $answer ) ) {
			return false;
		}
		$status = Kreosus_Connect::status( $answer );
		return 'kreosus_http' === $answer->get_error_code() || 408 === $status || $status >= 500;
	}

	/**
	 * Whether Kreosus refused the Idempotency-Key because it came with other content.
	 *
	 * @param mixed $answer The answer.
	 * @return bool
	 */
	private static function key_reused( $answer ) {
		if ( ! is_wp_error( $answer ) || 422 !== Kreosus_Connect::status( $answer ) ) {
			return false;
		}
		$data = $answer->get_error_data();
		return is_array( $data ) && isset( $data['code'] ) && 'IDEMPOTENCY_KEY_REUSED' === $data['code'];
	}

	/**
	 * Updates the Kreosus post when the shared fields changed. A Kreosus post that
	 * is gone (404) is made again.
	 *
	 * @param WP_Post $post      The post.
	 * @param int     $remote_id The Kreosus post id.
	 * @return true|WP_Error
	 */
	private static function update( WP_Post $post, $remote_id ) {
		$fields = self::fields( $post );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		$image = self::image( $post );
		$state = self::state( $post->ID );
		if ( isset( $state['hash'] ) && self::hash( $fields, $image ) === $state['hash'] ) {
			// Nothing Kreosus shows changed since the last share.
			self::synced( $post, $fields, $image );
			return true;
		}
		$was = isset( $state['image'] ) ? (string) $state['image'] : '';
		$now = null === $image ? '' : $image['key'];
		if ( $was !== $now ) {
			// The featured image changed: replace the post's images with it, or with none.
			$fields['images']      = null === $image ? array() : array( $image['data'] );
			$fields['keep_images'] = array();
		}
		$answer = Kreosus_Connect::with_site_token(
			static function ( $token ) use ( $remote_id, $fields ) {
				return Kreosus_Api::update_post( $token, $remote_id, $fields );
			}
		);
		if ( 404 === Kreosus_Connect::status( $answer ) ) {
			delete_post_meta( $post->ID, Kreosus_Options::POST_REMOTE_ID );
			delete_post_meta( $post->ID, Kreosus_Options::POST_REMOTE_URL );
			// Made again on purpose: a new create with a key of its own.
			$state = self::state( $post->ID );
			unset( $state['create'] );
			self::write_state( $post->ID, $state );
			return self::create( $post );
		}
		if ( is_wp_error( $answer ) ) {
			// Kreosus may hold the new fields or the old ones: send them all next time.
			$state = self::state( $post->ID );
			unset( $state['hash'] );
			$state['image'] = self::IMAGE_UNKNOWN;
			self::write_state( $post->ID, $state );
			return $answer;
		}
		if ( ! empty( $answer['post']['url'] ) ) {
			update_post_meta( $post->ID, Kreosus_Options::POST_REMOTE_URL, esc_url_raw( (string) $answer['post']['url'] ) );
		}
		unset( $fields['keep_images'] );
		self::synced( $post, $fields, $image );
		return true;
	}

	/**
	 * Deletes the Kreosus post. One Kreosus no longer has counts as deleted.
	 *
	 * @param WP_Post|null $post      The post, null when it was deleted.
	 * @param int          $remote_id The Kreosus post id.
	 * @return true|WP_Error
	 */
	private static function remove( $post, $remote_id ) {
		$answer = self::delete_remote( $remote_id );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		if ( $post ) {
			delete_post_meta( $post->ID, Kreosus_Options::POST_REMOTE_ID );
			delete_post_meta( $post->ID, Kreosus_Options::POST_REMOTE_URL );
			self::set_state( $post->ID, array( 'status' => 'removed' ) );
		}
		return true;
	}

	/**
	 * Sends DELETE /api/v1/posts/{id}. One Kreosus no longer has counts as deleted.
	 *
	 * @param int $remote_id The Kreosus post id.
	 * @return true|WP_Error
	 */
	private static function delete_remote( $remote_id ) {
		$answer = Kreosus_Connect::with_site_token(
			static function ( $token ) use ( $remote_id ) {
				return Kreosus_Api::delete_post( $token, $remote_id );
			}
		);
		if ( is_wp_error( $answer ) && 404 !== Kreosus_Connect::status( $answer ) ) {
			return $answer;
		}
		return true;
	}

	/**
	 * The Kreosus post fields of a WordPress post, without images.
	 *
	 * @param WP_Post $post The post.
	 * @return array|WP_Error
	 */
	public static function fields( WP_Post $post ) {
		$audience = Kreosus_Gate::post_audience( $post );
		if ( 'invalid' === $audience['visibility'] ) {
			return new WP_Error( 'kreosus_audience', __( 'The saved choice of who can read this post is broken. Choose it again in the Kreosus supporters box.', 'kreosus' ) );
		}
		$title   = trim( html_entity_decode( wp_strip_all_tags( (string) $post->post_title ), ENT_QUOTES, 'UTF-8' ) );
		$content = implode( "\n\n", array_filter( array( $title, self::text( $post, $audience ), (string) get_permalink( $post ) ), 'strlen' ) );
		return array_merge(
			array( 'content' => mb_substr( $content, 0, self::MAX_CONTENT ) ),
			Kreosus_Audience::api_fields( $audience ),
			array( 'locked_view' => 'teaser' )
		);
	}

	/**
	 * The short text of a post. A gated post shares only what WordPress shows
	 * everyone: its teaser or manual excerpt. A public post shares its manual
	 * excerpt, else the first TEXT_CHARS characters of its text without the
	 * supporters-only parts.
	 *
	 * @param WP_Post $post     The post.
	 * @param array   $audience The post's audience.
	 * @return string
	 */
	private static function text( WP_Post $post, array $audience ) {
		if ( 'public' !== $audience['visibility'] ) {
			return Kreosus_Gate::teaser( $post );
		}
		$excerpt = trim( wp_strip_all_tags( (string) $post->post_excerpt ) );
		if ( '' !== $excerpt ) {
			return $excerpt;
		}
		$content = serialize_blocks( self::without_gates( parse_blocks( (string) $post->post_content ) ) );
		$content = strip_shortcodes( $content );
		// Block-level tags become spaces, so paragraphs do not run together.
		$content = (string) preg_replace( '/<\/?(?:p|div|h[1-6]|li|ul|ol|br|blockquote|figure|figcaption|pre|table|tr|td|th)\b[^>]*>/i', ' ', $content );
		$text    = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $content ), ENT_QUOTES, 'UTF-8' ) ) );
		return mb_strlen( $text ) > self::TEXT_CHARS ? rtrim( mb_substr( $text, 0, self::TEXT_CHARS ) ) . '…' : $text;
	}

	/**
	 * Blocks without the gate blocks, at any depth.
	 *
	 * @param array $blocks Parsed blocks.
	 * @return array
	 */
	private static function without_gates( array $blocks ) {
		$kept = array();
		foreach ( $blocks as $block ) {
			if ( Kreosus_Gate::BLOCK === $block['blockName'] ) {
				continue;
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$inner   = array();
				$dropped = array();
				foreach ( $block['innerBlocks'] as $index => $child ) {
					if ( Kreosus_Gate::BLOCK === $child['blockName'] ) {
						$dropped[ $index ] = true;
						continue;
					}
					$inner[] = self::without_gates( array( $child ) )[0];
				}
				// innerContent holds one null per inner block, in order: drop those of removed blocks.
				$content = array();
				$index   = 0;
				foreach ( $block['innerContent'] as $piece ) {
					if ( null === $piece ) {
						$skip = isset( $dropped[ $index ] );
						++$index;
						if ( $skip ) {
							continue;
						}
					}
					$content[] = $piece;
				}
				$block['innerBlocks']  = $inner;
				$block['innerContent'] = $content;
			}
			$kept[] = $block;
		}
		return $kept;
	}

	/**
	 * The featured image as a data URI (the large size when there is one), or null.
	 *
	 * @param WP_Post $post The post.
	 * @return array{data: string, key: string}|null
	 */
	private static function image( WP_Post $post ) {
		return self::attachment_image( (int) get_post_thumbnail_id( $post ) );
	}

	/**
	 * An image attachment as a data URI (the large size when there is one), or null.
	 *
	 * @param int $thumb The attachment.
	 * @return array{data: string, key: string}|null
	 */
	private static function attachment_image( $thumb ) {
		if ( $thumb <= 0 ) {
			return null;
		}
		$file  = get_attached_file( $thumb );
		$large = image_get_intermediate_size( $thumb, 'large' );
		if ( is_array( $large ) && ! empty( $large['path'] ) ) {
			$uploads = wp_get_upload_dir();
			$file    = trailingslashit( $uploads['basedir'] ) . $large['path'];
		}
		if ( ! is_string( $file ) || ! is_readable( $file ) ) {
			return null;
		}
		$type = wp_check_filetype( $file );
		$size = (int) filesize( $file );
		if ( ! in_array( $type['type'], self::IMAGE_TYPES, true ) || $size <= 0 || $size > self::MAX_IMAGE_BYTES ) {
			return null;
		}
		$bytes = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local upload.
		if ( false === $bytes ) {
			return null;
		}
		return array(
			'data' => 'data:' . $type['type'] . ';base64,' . base64_encode( $bytes ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the API takes data URIs.
			'key'  => $thumb . ':' . md5( $bytes ),
		);
	}

	/**
	 * Records a successful sync.
	 *
	 * @param WP_Post    $post   The post.
	 * @param array      $fields The fields sent, without images.
	 * @param array|null $image  The image.
	 */
	private static function synced( WP_Post $post, array $fields, $image ) {
		unset( $fields['images'] );
		self::set_state(
			$post->ID,
			array(
				'status' => 'synced',
				'hash'   => self::hash( $fields, $image ),
				'image'  => null === $image ? '' : $image['key'],
			)
		);
	}

	/**
	 * A fingerprint of what was shared.
	 *
	 * @param array      $fields The fields without images.
	 * @param array|null $image  The image.
	 * @return string
	 */
	private static function hash( array $fields, $image ) {
		unset( $fields['images'], $fields['keep_images'] );
		return md5( (string) wp_json_encode( array( $fields, null === $image ? '' : $image['key'] ) ) );
	}

	/**
	 * Whether a failure can pass by itself.
	 *
	 * @param WP_Error $error The failure.
	 * @return bool
	 */
	private static function retriable( WP_Error $error ) {
		if ( 'kreosus_http' === $error->get_error_code() ) {
			return true;
		}
		$status = Kreosus_Connect::status( $error );
		return in_array( $status, array( 408, 409, 425, 429 ), true ) || $status >= 500;
	}

	/**
	 * The sync state of a post.
	 *
	 * @param int $post_id The post.
	 * @return array{status: string, error?: string, attempts?: int, next_at?: int, hash?: string, image?: string, create?: array, box_wait?: int, at?: int}
	 */
	public static function state( $post_id ) {
		$state = get_post_meta( (int) $post_id, Kreosus_Options::POST_SYNC_STATE, true );
		return is_array( $state ) && isset( $state['status'] ) ? $state : array( 'status' => 'none' );
	}

	/**
	 * Stores the sync state of a post, keeping what was shared last.
	 *
	 * @param int   $post_id The post.
	 * @param array $state   status and its details.
	 */
	private static function set_state( $post_id, array $state ) {
		$before = self::state( $post_id );
		$keep   = 'removed' === $state['status'] ? array( 'box_wait' ) : array( 'hash', 'image', 'box_wait' );
		if ( 'synced' !== $state['status'] ) {
			// A create that has not succeeded keeps its key.
			$keep[] = 'create';
		}
		foreach ( $keep as $field ) {
			if ( ! array_key_exists( $field, $state ) && isset( $before[ $field ] ) ) {
				$state[ $field ] = $before[ $field ];
			}
		}
		$state['at'] = time();
		self::write_state( $post_id, $state );
	}

	/**
	 * Writes the sync state as it is.
	 *
	 * @param int   $post_id The post.
	 * @param array $state   The state.
	 */
	private static function write_state( $post_id, array $state ) {
		if ( ! get_post( $post_id ) ) {
			// A post deleted while its run was on its way keeps no meta rows.
			return;
		}
		update_post_meta( (int) $post_id, Kreosus_Options::POST_SYNC_STATE, wp_slash( $state ) );
	}

	/**
	 * The sharing part of the post's Kreosus box: the per-post choice and the state.
	 *
	 * @param WP_Post $post The post.
	 */
	public static function render_meta_box_part( $post ) {
		if ( ! Kreosus_Options::settings()['sync_enabled'] || ! in_array( $post->post_type, self::post_types(), true ) ) {
			return;
		}
		echo '<hr><p><strong>' . esc_html__( 'Share to Kreosus', 'kreosus' ) . '</strong></p>';
		if ( ! self::enabled() ) {
			echo '<p class="description">' . esc_html__( 'Post sharing waits for your approval on Kreosus. Open Settings, Kreosus to approve it.', 'kreosus' ) . '</p>';
			return;
		}
		$choice  = (string) get_post_meta( $post->ID, Kreosus_Options::POST_SYNC, true );
		$default = Kreosus_Options::settings()['sync_default'] ? __( 'Site setting: share', 'kreosus' ) : __( 'Site setting: do not share', 'kreosus' );
		?>
		<p>
			<label class="screen-reader-text" for="kreosus-sync"><?php esc_html_e( 'Share to Kreosus', 'kreosus' ); ?></label>
			<select id="kreosus-sync" name="kreosus_sync" class="widefat">
				<option value="" <?php selected( $choice, '' ); ?>><?php echo esc_html( $default ); ?></option>
				<option value="on" <?php selected( $choice, 'on' ); ?>><?php esc_html_e( 'Share this post', 'kreosus' ); ?></option>
				<option value="off" <?php selected( $choice, 'off' ); ?>><?php esc_html_e( 'Do not share this post', 'kreosus' ); ?></option>
			</select>
		</p>
		<p class="kreosus-sync-state">
		<?php
		echo wp_kses(
			self::state_text( $post->ID ),
			array(
				'a' => array(
					'href'   => true,
					'target' => true,
					'rel'    => true,
				),
			)
		);
		?>
										</p>
		<?php
	}

	/**
	 * The sharing state as HTML for the post sidebar.
	 *
	 * @param int $post_id The post.
	 * @return string
	 */
	public static function state_text( $post_id ) {
		$state = self::state( $post_id );
		$url   = (string) get_post_meta( $post_id, Kreosus_Options::POST_REMOTE_URL, true );
		$link  = '' === $url ? '' : ' <a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html__( 'View on Kreosus', 'kreosus' ) . '</a>';
		switch ( $state['status'] ) {
			case 'synced':
				return esc_html__( 'Shared on Kreosus.', 'kreosus' ) . $link;
			case 'queued':
				return esc_html__( 'Waiting to be shared.', 'kreosus' ) . $link;
			case 'retrying':
				return esc_html(
					sprintf(
						/* translators: 1: the error, 2: a time. */
						__( 'Could not share yet: %1$s Next try at %2$s.', 'kreosus' ),
						self::sentence( isset( $state['error'] ) ? (string) $state['error'] : '' ),
						wp_date( (string) get_option( 'time_format' ), isset( $state['next_at'] ) ? (int) $state['next_at'] : time() )
					)
				) . $link;
			case 'error':
				return esc_html(
					sprintf(
						/* translators: %s: the error. */
						__( 'Could not share: %s Save the post to try again.', 'kreosus' ),
						self::sentence( isset( $state['error'] ) ? (string) $state['error'] : '' )
					)
				) . $link;
			case 'removed':
				return esc_html__( 'Removed from Kreosus.', 'kreosus' );
		}
		return esc_html__( 'Not shared.', 'kreosus' );
	}

	/**
	 * A message that ends with a full stop.
	 *
	 * @param string $message The message.
	 * @return string
	 */
	private static function sentence( $message ) {
		$message = trim( $message );
		return '' === $message || in_array( substr( $message, -1 ), array( '.', '!', '?' ), true ) ? $message : $message . '.';
	}
}
