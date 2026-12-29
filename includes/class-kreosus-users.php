<?php
/**
 * The Users screen: a Kreosus column and a "Kreosus linked" view.
 *
 * @package Kreosus
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads only what the plugin stored (the link and the last known membership), so
 * the list never sends a request to Kreosus.
 */
final class Kreosus_Users {

	const COLUMN = 'kreosus';
	const FILTER = 'kreosus_linked';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'manage_users_columns', array( __CLASS__, 'columns' ) );
		add_filter( 'manage_users_custom_column', array( __CLASS__, 'column' ), 10, 3 );
		add_filter( 'views_users', array( __CLASS__, 'views' ) );
		add_filter( 'users_list_table_query_args', array( __CLASS__, 'query_args' ) );
	}

	/**
	 * How many users of this site have linked a Kreosus account.
	 *
	 * @return int
	 */
	public static function linked_count() {
		$query = new WP_User_Query(
			array(
				'meta_key'     => Kreosus_Options::META_SUB, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_compare' => 'EXISTS',
				'number'       => 1,
				'fields'       => 'ID',
				'count_total'  => true,
			)
		);
		return (int) $query->get_total();
	}

	/**
	 * Adds the column.
	 *
	 * @param array<string, string> $columns The columns.
	 * @return array<string, string>
	 */
	public static function columns( $columns ) {
		$columns[ self::COLUMN ] = __( 'Kreosus', 'kreosus' );
		return $columns;
	}

	/**
	 * The column's cell: @username and tier, or a dash.
	 *
	 * @param string $output  The cell so far.
	 * @param string $column  The column.
	 * @param int    $user_id The user.
	 * @return string
	 */
	public static function column( $output, $column, $user_id ) {
		if ( self::COLUMN !== $column ) {
			return $output;
		}
		if ( '' === (string) get_user_meta( $user_id, Kreosus_Options::META_SUB, true ) ) {
			return '<span aria-hidden="true">-</span><span class="screen-reader-text">' . esc_html__( 'Not linked', 'kreosus' ) . '</span>';
		}
		$username = (string) get_user_meta( $user_id, Kreosus_Options::META_NAME, true );
		$cell     = '' !== $username ? '@' . $username : __( 'Linked', 'kreosus' );
		$known    = Kreosus_Membership::last_known( $user_id );
		$detail   = '';
		if ( null !== $known && 'member' === $known['state'] ) {
			$tier   = Kreosus_Membership::tier_title( $known );
			$detail = '' !== $tier ? $tier : __( 'Supporter', 'kreosus' );
		}
		return esc_html( $cell ) . ( '' !== $detail ? '<br><span class="description">' . esc_html( $detail ) . '</span>' : '' );
	}

	/**
	 * Adds "Kreosus linked (N)" to the views above the list.
	 *
	 * @param array<string, string> $views The views.
	 * @return array<string, string>
	 */
	public static function views( $views ) {
		$count   = self::linked_count();
		$current = self::filtering();
		if ( 0 === $count && ! $current ) {
			return $views;
		}
		$views[ self::FILTER ] = sprintf(
			'<a href="%1$s"%2$s>%3$s</a>',
			esc_url( add_query_arg( self::FILTER, '1', admin_url( 'users.php' ) ) ),
			$current ? ' class="current" aria-current="page"' : '',
			sprintf(
				/* translators: %s: the number of users, in a count span. */
				esc_html__( 'Kreosus linked %s', 'kreosus' ),
				'<span class="count">(' . esc_html( number_format_i18n( $count ) ) . ')</span>'
			)
		);
		return $views;
	}

	/**
	 * Narrows the list to linked users while the view is chosen.
	 *
	 * @param array $args WP_User_Query arguments.
	 * @return array
	 */
	public static function query_args( $args ) {
		if ( self::filtering() ) {
			$args['meta_key']     = Kreosus_Options::META_SUB; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			$args['meta_compare'] = 'EXISTS';
		}
		return $args;
	}

	/**
	 * Whether the "Kreosus linked" view is chosen.
	 *
	 * @return bool
	 */
	private static function filtering() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a list filter, it changes nothing.
		return ! empty( $_GET[ self::FILTER ] );
	}
}
