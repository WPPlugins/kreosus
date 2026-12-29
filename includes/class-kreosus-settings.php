<?php
/**
 * Settings > Kreosus: Connect with Kreosus, the connection test, sign-in options and post sharing.
 *
 * @package Kreosus
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every form posts to admin-post.php with its own nonce. The page never prints
 * the client secret or a token. Connecting sends the admin to Kreosus to approve
 * the site (Kreosus_Connect); Kreosus sends them back to this page.
 */
final class Kreosus_Settings {

	const PAGE = 'kreosus';

	/**
	 * The settings page's hook suffix.
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_kreosus_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_kreosus_connect', array( __CLASS__, 'handle_connect' ) );
		add_action( 'admin_post_kreosus_test', array( __CLASS__, 'handle_test' ) );
		add_action( 'admin_post_kreosus_disconnect', array( __CLASS__, 'handle_disconnect' ) );
		add_action( 'admin_post_kreosus_dismiss_notice', array( __CLASS__, 'handle_dismiss_notice' ) );
		add_action( 'admin_post_kreosus_dismiss_reconnect', array( __CLASS__, 'handle_dismiss_reconnect' ) );
		add_action( 'admin_notices', array( __CLASS__, 'setup_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'reconnect_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( KREOSUS_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Adds the page under Settings.
	 */
	public static function menu() {
		self::$hook = (string) add_options_page( __( 'Kreosus', 'kreosus' ), __( 'Kreosus', 'kreosus' ), 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
		if ( '' !== self::$hook ) {
			add_action( 'load-' . self::$hook, array( __CLASS__, 'help' ) );
			add_action( 'load-' . self::$hook, array( __CLASS__, 'handle_callback' ) );
		}
	}

	/**
	 * The return from the Kreosus approval page (?kreosus_connect=1&code=&state=).
	 * The state, tied to the admin who started the approval, protects this request.
	 */
	public static function handle_callback() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the approval state is checked in Kreosus_Connect::finish().
		if ( empty( $_GET['kreosus_connect'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$query = array();
		foreach ( array( 'code', 'state', 'error' ) as $field ) {
			if ( isset( $_GET[ $field ] ) && is_string( $_GET[ $field ] ) ) {
				$query[ $field ] = sanitize_text_field( wp_unslash( $_GET[ $field ] ) );
			}
		}
		// phpcs:enable
		$result = Kreosus_Connect::finish( $query, get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			self::back( 'error', $result->get_error_message() );
		}
		/* translators: %s: the creator's Kreosus URL name. */
		self::back( 'success', sprintf( __( 'This site is connected to kreosus.com/%s.', 'kreosus' ), $result['creator_slug'] ) );
	}

	/**
	 * The Help tab of the settings page.
	 */
	public static function help() {
		$screen = get_current_screen();
		if ( null === $screen ) {
			return;
		}
		$screen->add_help_tab(
			array(
				'id'      => 'kreosus-setup',
				'title'   => __( 'Setup', 'kreosus' ),
				'content' => '<ol><li>' . esc_html__( 'Choose Connect with Kreosus. Kreosus asks you to sign in with your creator account and approve this site.', 'kreosus' ) . '</li><li>'
					. esc_html__( 'After you approve, Kreosus sends you back here and the status shows your creator page.', 'kreosus' ) . '</li><li>'
					. esc_html__( 'Choose Test the connection to see your creator name and tiers.', 'kreosus' ) . '</li><li>'
					. esc_html__( 'Choose who can read a post in the Kreosus supporters box of the post editor, or with the Supporters only block.', 'kreosus' ) . '</li></ol>',
			)
		);
		$screen->add_help_tab(
			array(
				'id'      => 'kreosus-shortcodes',
				'title'   => __( 'Shortcodes', 'kreosus' ),
				'content' => '<p><code>[kreosus_login]</code> ' . esc_html__( 'The Sign in with Kreosus button. A signed-in reader without a linked account sees a button to link it.', 'kreosus' ) . '</p>'
					. '<p><code>[kreosus_gate tier="Gold"]...[/kreosus_gate]</code> ' . esc_html__( 'Text only supporters of that tier or a higher one can read. Leave out tier for active supporters, or write visibility="all_supporters" to include past supporters.', 'kreosus' ) . '</p>'
					. '<p><code>[kreosus_button]</code> <code>[kreosus_badge]</code> <code>[kreosus_card]</code> ' . esc_html__( 'Support button, badge and creator card.', 'kreosus' ) . '</p>',
			)
		);
		$screen->add_help_tab(
			array(
				'id'      => 'kreosus-accounts',
				'title'   => __( 'Accounts', 'kreosus' ),
				'content' => '<p>' . esc_html__( 'A Kreosus account is linked to one account on this site. Readers link it on their profile page. The Users screen shows who linked an account, and you can unlink it on that user\'s profile page.', 'kreosus' ) . '</p>'
					. '<p>' . esc_html__( 'While new accounts are created on first sign-in, Kreosus asks the supporter to share their email address. They can refuse, and the account is then made without one. The plugin never matches accounts by email.', 'kreosus' ) . '</p>',
			)
		);
		$screen->add_help_tab(
			array(
				'id'      => 'kreosus-sharing',
				'title'   => __( 'Post sharing', 'kreosus' ),
				'content' => '<p>' . esc_html__( 'With post sharing on, a published post also appears on your Kreosus page with its title, a short text, a link back here, the featured image and the same readers. Updating the post updates it there. Unpublishing, trashing or deleting it removes it there.', 'kreosus' ) . '</p>'
					. '<p>' . esc_html__( 'A post for supporters shares only its teaser or manual excerpt. Posts and comments on Kreosus do not come back here.', 'kreosus' ) . '</p>',
			)
		);
		$screen->set_help_sidebar(
			'<p><a href="' . esc_url( Kreosus_Options::base_url() . '/developers' ) . '">' . esc_html__( 'Kreosus for developers', 'kreosus' ) . '</a></p>'
		);
	}

	/**
	 * The "connect this site" notice, on the Plugins screen only.
	 */
	public static function setup_notice() {
		$screen = get_current_screen();
		if ( null === $screen || 'plugins' !== $screen->id || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( null !== Kreosus_Options::client() || get_user_meta( get_current_user_id(), Kreosus_Options::META_NOTICE_OFF, true ) ) {
			return;
		}
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=kreosus_dismiss_notice' ), 'kreosus_dismiss_notice' );
		printf(
			'<div class="notice notice-info"><p>%1$s</p><p><a class="button button-primary" href="%2$s">%3$s</a> <a class="button-link" href="%4$s">%5$s</a></p></div>',
			esc_html__( 'Kreosus is active, but this site is not connected yet. Connect it so your supporters can sign in and read the posts for them.', 'kreosus' ),
			esc_url( self::url() ),
			esc_html__( 'Connect with Kreosus', 'kreosus' ),
			esc_url( $dismiss ),
			esc_html__( 'Do not show again', 'kreosus' )
		);
	}

	/**
	 * Admin-post: hide the setup notice for this user.
	 */
	public static function handle_dismiss_notice() {
		self::guard( 'kreosus_dismiss_notice' );
		update_user_meta( get_current_user_id(), Kreosus_Options::META_NOTICE_OFF, 1 );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * After the upgrade from 0.1: the API key is deleted, connect again with Kreosus.
	 * Shown to admins on every admin screen until they connect again or dismiss it.
	 */
	public static function reconnect_notice() {
		if ( ! self::notice_screen() || ! current_user_can( 'manage_options' ) || ! get_option( Kreosus_Options::RECONNECT_NOTICE ) ) {
			return;
		}
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=kreosus_dismiss_reconnect' ), 'kreosus_dismiss_reconnect' );
		printf(
			'<div class="notice notice-warning"><p>%1$s</p><p><a class="button button-primary" href="%2$s">%3$s</a> <a class="button-link" href="%4$s">%5$s</a></p></div>',
			esc_html__( 'Kreosus no longer uses an API key on this site, so the saved key was deleted. Connect with Kreosus again to approve the site. Sign-in keeps working meanwhile.', 'kreosus' ),
			esc_url( self::url() ),
			esc_html__( 'Open Kreosus settings', 'kreosus' ),
			esc_url( $dismiss ),
			esc_html__( 'Do not show again', 'kreosus' )
		);
	}

	/**
	 * Whether the current admin screen may show a Kreosus notice: only the Plugins screen and the Kreosus settings page.
	 *
	 * @return bool
	 */
	public static function notice_screen() {
		$screen = get_current_screen();
		return null !== $screen && in_array( $screen->id, array( 'plugins', 'settings_page_' . self::PAGE ), true );
	}

	/**
	 * Admin-post: hide the reconnect notice.
	 */
	public static function handle_dismiss_reconnect() {
		self::guard( 'kreosus_dismiss_reconnect' );
		delete_option( Kreosus_Options::RECONNECT_NOTICE );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * A Settings link on the Plugins screen.
	 *
	 * @param string[] $links The plugin's links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'kreosus' ) . '</a>' );
		return $links;
	}

	/**
	 * The settings page URL.
	 *
	 * @return string
	 */
	public static function url() {
		return admin_url( 'options-general.php?page=' . self::PAGE );
	}

	/**
	 * Admin-post: save the sign-in and sharing options. Turning sharing on without
	 * the posts permission sends the admin to Kreosus to approve it.
	 */
	public static function handle_save() {
		self::guard( 'kreosus_save' );
		$before = Kreosus_Options::settings();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() checked the nonce.
		$settings = array(
			'allow_registration' => ! empty( $_POST['allow_registration'] ),
			'login_button'       => ! empty( $_POST['login_button'] ),
			'new_user_role'      => isset( $_POST['new_user_role'] ) ? sanitize_key( wp_unslash( $_POST['new_user_role'] ) ) : '',
			'sync_enabled'       => ! empty( $_POST['sync_enabled'] ),
			// The share-by-default box is disabled while sharing is off, and the browser
			// leaves a disabled box out: keep the stored choice then.
			'sync_default'       => empty( $_POST['sync_enabled'] ) ? $before['sync_default'] : ! empty( $_POST['sync_default'] ),
		);
		// phpcs:enable
		Kreosus_Options::set_settings( $settings );
		$url = self::approval_needed( $before ) ? Kreosus_Connect::start( get_current_user_id(), true ) : null;
		if ( null !== $url ) {
			wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the Kreosus approval page.
			exit;
		}
		self::back( 'success', __( 'Settings saved.', 'kreosus' ) );
	}

	/**
	 * Whether saved settings need a new approval: sharing was just turned on for a
	 * connected site that lacks the posts permission.
	 *
	 * @param array $before The settings before the save.
	 * @return bool
	 */
	public static function approval_needed( array $before ) {
		$now = Kreosus_Options::settings();
		return $now['sync_enabled'] && ! $before['sync_enabled'] && null !== Kreosus_Options::client() && ! Kreosus_Options::has_site_scope( Kreosus_Options::SCOPE_POSTS_WRITE );
	}

	/**
	 * Admin-post: send the admin to Kreosus to approve this site.
	 */
	public static function handle_connect() {
		self::guard( 'kreosus_connect' );
		wp_redirect( Kreosus_Connect::start( get_current_user_id(), Kreosus_Options::settings()['sync_enabled'] ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the Kreosus approval page.
		exit;
	}

	/**
	 * Admin-post: test the connection.
	 */
	public static function handle_test() {
		self::guard( 'kreosus_test' );
		$result = Kreosus_Connect::test();
		if ( is_wp_error( $result ) ) {
			/* translators: %s: the reason Kreosus gave. */
			self::back( 'error', sprintf( __( 'The connection test failed: %s', 'kreosus' ), $result->get_error_message() ) );
		}
		self::back( 'success', __( 'The connection works.', 'kreosus' ) );
	}

	/**
	 * Admin-post: disconnect this site.
	 */
	public static function handle_disconnect() {
		self::guard( 'kreosus_disconnect' );
		$result = Kreosus_Connect::disconnect();
		if ( is_wp_error( $result ) ) {
			/* translators: %s: the reason Kreosus gave. */
			self::back( 'error', sprintf( __( 'The site was disconnected here, but Kreosus could not delete it. Delete it on the Developer Apps page of your Kreosus account. Reason: %s', 'kreosus' ), $result->get_error_message() ) );
		}
		self::back( 'success', __( 'This site is disconnected from Kreosus. Readers stay linked and sign in again after you connect the site again.', 'kreosus' ) );
	}

	/**
	 * Renders the page.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$client   = Kreosus_Options::client();
		$settings = Kreosus_Options::settings();
		$profile  = null !== $client ? Kreosus_Membership::profile() : null;
		$notice   = get_transient( 'kreosus_notice_' . get_current_user_id() );
		delete_transient( 'kreosus_notice_' . get_current_user_id() );
		$post_url = admin_url( 'admin-post.php' );
		$confirm  = __( 'Disconnect this site from Kreosus? Kreosus deletes the site and readers can no longer sign in here until you connect it again.', 'kreosus' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Kreosus', 'kreosus' ); ?></h1>
			<?php if ( is_array( $notice ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?>"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
			<?php endif; ?>
			<?php if ( null !== $client && null === Kreosus_Options::client_secret() ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'The saved connection cannot be read, probably because the security keys in wp-config.php changed. Connect with Kreosus again.', 'kreosus' ); ?></p></div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Status', 'kreosus' ); ?></h2>
			<table class="widefat striped kreosus-status" role="presentation" style="max-width:900px">
				<tbody>
					<?php foreach ( self::status_rows( $client, $settings ) as $row ) : ?>
						<tr>
							<th scope="row" style="width:180px"><?php echo esc_html( $row['label'] ); ?></th>
							<td>
								<span class="dashicons <?php echo esc_attr( $row['icon'] ); ?>" style="color:<?php echo esc_attr( $row['color'] ); ?>" aria-hidden="true"></span>
								<span class="screen-reader-text"><?php echo esc_html( $row['state_text'] ); ?></span>
								<?php
								echo wp_kses(
									$row['text'],
									array(
										'a'    => array( 'href' => true ),
										'code' => array(),
										'br'   => array(),
									)
								);
								?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<h2><?php esc_html_e( 'Connection', 'kreosus' ); ?></h2>
			<?php if ( null !== $client ) : ?>
				<p>
					<?php esc_html_e( 'This site is listed among your apps on Kreosus. Deleting it there ends every sign-in here.', 'kreosus' ); ?>
					<a href="<?php echo esc_url( Kreosus_Options::panel_url( 'developer-apps' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open Developer Apps on Kreosus', 'kreosus' ); ?></a>
				</p>
			<?php else : ?>
				<p><?php esc_html_e( 'Connecting takes you to Kreosus. Sign in with your creator account there and approve this site. Your supporters can then sign in here with their Kreosus account. No API key is needed.', 'kreosus' ); ?></p>
			<?php endif; ?>
			<?php if ( is_array( $profile ) && isset( $profile['creator'] ) ) : ?>
				<p>
					<?php
					/* translators: %s: the creator's name on Kreosus. */
					echo esc_html( sprintf( __( 'Creator: %s', 'kreosus' ), isset( $profile['creator']['title'] ) ? $profile['creator']['title'] : '' ) );
					?>
				</p>
				<?php $tiers = Kreosus_Membership::tiers(); ?>
				<?php if ( array() === $tiers ) : ?>
					<p><?php esc_html_e( 'This creator has no tiers yet. Posts for active or all supporters still work.', 'kreosus' ); ?></p>
				<?php else : ?>
					<p><?php esc_html_e( 'Tiers, from the lowest amount to the highest:', 'kreosus' ); ?></p>
					<ul class="ul-disc">
						<?php foreach ( $tiers as $tier ) : ?>
							<li><?php echo esc_html( Kreosus_Embeds::tier_label( $tier ) ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			<?php endif; ?>
			<div class="kreosus-actions">
				<form method="post" action="<?php echo esc_url( $post_url ); ?>" style="display:inline-block;margin:0 8px 8px 0">
					<input type="hidden" name="action" value="kreosus_connect">
					<?php wp_nonce_field( 'kreosus_connect' ); ?>
					<?php submit_button( null === $client ? __( 'Connect with Kreosus', 'kreosus' ) : __( 'Connect again', 'kreosus' ), null === $client ? 'primary' : 'secondary', 'submit', false ); ?>
				</form>
				<?php if ( null !== $client ) : ?>
					<form method="post" action="<?php echo esc_url( $post_url ); ?>" style="display:inline-block;margin:0 8px 8px 0">
						<input type="hidden" name="action" value="kreosus_test">
						<?php wp_nonce_field( 'kreosus_test' ); ?>
						<?php submit_button( __( 'Test the connection', 'kreosus' ), 'secondary', 'submit', false ); ?>
					</form>
					<form method="post" action="<?php echo esc_url( $post_url ); ?>" style="display:inline-block;margin:0 0 8px" onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( $confirm ) ); ?>)">
						<input type="hidden" name="action" value="kreosus_disconnect">
						<?php wp_nonce_field( 'kreosus_disconnect' ); ?>
						<?php submit_button( __( 'Disconnect', 'kreosus' ), 'delete', 'submit', false ); ?>
					</form>
				<?php endif; ?>
			</div>

			<h2><?php esc_html_e( 'Sign-in and post sharing', 'kreosus' ); ?></h2>
			<form method="post" action="<?php echo esc_url( $post_url ); ?>">
				<input type="hidden" name="action" value="kreosus_save">
				<?php wp_nonce_field( 'kreosus_save' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Sign in with Kreosus', 'kreosus' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Sign in with Kreosus', 'kreosus' ); ?></legend>
								<label><input type="checkbox" name="login_button" value="1" <?php checked( $settings['login_button'] ); ?>> <?php esc_html_e( 'Show the Sign in with Kreosus button on the login page', 'kreosus' ); ?></label><br>
								<label><input type="checkbox" id="kreosus-allow-registration" name="allow_registration" value="1" <?php checked( $settings['allow_registration'] ); ?> onchange="document.getElementById('kreosus-role-row').hidden=!this.checked"> <?php esc_html_e( 'Create an account on this site for a supporter who signs in for the first time', 'kreosus' ); ?></label>
								<p class="description"><?php esc_html_e( 'When this is off, only people who already linked their Kreosus account from their profile page can sign in with Kreosus. When it is on, Kreosus also asks the supporter to share their email address for the new account.', 'kreosus' ); ?></p>
							</fieldset>
						</td>
					</tr>
					<tr id="kreosus-role-row"<?php echo $settings['allow_registration'] ? '' : ' hidden'; ?>>
						<th scope="row"><label for="kreosus-new-user-role"><?php esc_html_e( 'Role for new accounts', 'kreosus' ); ?></label></th>
						<td>
							<select id="kreosus-new-user-role" name="new_user_role">
								<?php foreach ( Kreosus_Options::safe_roles() as $slug => $name ) : ?>
									<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $settings['new_user_role'], $slug ); ?>><?php echo esc_html( $name ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Only roles that cannot write posts or change the site are listed.', 'kreosus' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Post sharing', 'kreosus' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Post sharing', 'kreosus' ); ?></legend>
								<label><input type="checkbox" name="sync_enabled" value="1" <?php checked( $settings['sync_enabled'] ); ?> onchange="document.getElementById('kreosus-sync-default').disabled=!this.checked"> <?php esc_html_e( 'Share published posts to my Kreosus page', 'kreosus' ); ?></label><br>
								<label><input type="checkbox" id="kreosus-sync-default" name="sync_default" value="1" <?php checked( $settings['sync_default'] ); ?><?php disabled( ! $settings['sync_enabled'] ); ?>> <?php esc_html_e( 'Share new posts by default', 'kreosus' ); ?></label>
								<p class="description"><?php esc_html_e( 'Turning sharing on takes you to Kreosus once more, to allow this site to publish posts there. Each post can override the default in its Kreosus supporters box.', 'kreosus' ); ?></p>
							</fieldset>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save', 'kreosus' ) ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * The rows of the status panel.
	 *
	 * @param array|null $client   The connected client.
	 * @param array      $settings The settings.
	 * @return array<int, array{label: string, icon: string, color: string, state_text: string, text: string}>
	 */
	public static function status_rows( $client, array $settings ) {
		$ok   = array( 'dashicons-yes-alt', '#00a32a', __( 'OK', 'kreosus' ) );
		$todo = array( 'dashicons-warning', '#d63638', __( 'Needs action', 'kreosus' ) );
		$info = array( 'dashicons-info', '#646970', __( 'Information', 'kreosus' ) );
		$rows = array();

		if ( null !== $client ) {
			$slug = (string) $client['creator_slug'];
			$text = sprintf(
				/* translators: %s: a link to the creator's Kreosus page. */
				esc_html__( 'Connected to %s.', 'kreosus' ),
				'<a href="' . esc_url( Kreosus_Options::base_url() . '/' . rawurlencode( $slug ) ) . '">kreosus.com/' . esc_html( $slug ) . '</a>'
			);
			if ( ! empty( $client['connected_at'] ) ) {
				/* translators: %s: a date. */
				$text .= ' ' . esc_html( sprintf( __( 'Since %s.', 'kreosus' ), wp_date( get_option( 'date_format' ), (int) $client['connected_at'] ) ) );
			}
			/* translators: %s: the sign-in address. */
			$text  .= '<br>' . sprintf( esc_html__( 'Sign-in address: %s', 'kreosus' ), '<code>' . esc_html( $client['redirect_uri'] ) . '</code>' );
			$rows[] = self::status_row( __( 'Site', 'kreosus' ), $ok, $text );
		} else {
			$rows[] = self::status_row( __( 'Site', 'kreosus' ), $todo, esc_html__( 'Not connected. Choose Connect with Kreosus below.', 'kreosus' ) );
		}

		if ( null !== $client ) {
			$allowed = array();
			if ( Kreosus_Options::has_site_scope( Kreosus_Options::SCOPE_SITE_READ ) ) {
				$allowed[] = esc_html__( 'Read your creator page and tiers.', 'kreosus' );
			}
			if ( Kreosus_Options::has_site_scope( Kreosus_Options::SCOPE_POSTS_WRITE ) ) {
				$allowed[] = esc_html__( 'Publish, change and delete the posts it shares.', 'kreosus' );
			}
			$rows[] = array() === $allowed
				? self::status_row( __( 'Permissions', 'kreosus' ), $todo, esc_html__( 'Not approved yet. Choose Connect again to approve this site on Kreosus.', 'kreosus' ) )
				: self::status_row( __( 'Permissions', 'kreosus' ), $ok, implode( '<br>', $allowed ) );
		}

		if ( null === $client ) {
			$button = array( $info, __( 'Readers cannot sign in with Kreosus until the site is connected.', 'kreosus' ) );
		} elseif ( $settings['login_button'] ) {
			$button = array( $ok, __( 'The Sign in with Kreosus button shows on the login page.', 'kreosus' ) );
		} else {
			$button = array( $info, __( 'The button is hidden on the login page. You can place it on any page with the [kreosus_login] shortcode.', 'kreosus' ) );
		}
		$rows[] = self::status_row( __( 'Sign-in button', 'kreosus' ), $button[0], esc_html( $button[1] ) );

		if ( ! $settings['sync_enabled'] ) {
			$sharing = array( $info, __( 'Off.', 'kreosus' ) );
		} elseif ( null !== $client && Kreosus_Options::has_site_scope( Kreosus_Options::SCOPE_POSTS_WRITE ) ) {
			$sharing = array( $ok, $settings['sync_default'] ? __( 'On. New posts are shared unless you turn it off for a post.', 'kreosus' ) : __( 'On. Posts are shared only when you turn it on for a post.', 'kreosus' ) );
		} else {
			$sharing = array( $todo, __( 'Waiting for your approval on Kreosus. Choose Connect again.', 'kreosus' ) );
		}
		$rows[] = self::status_row( __( 'Post sharing', 'kreosus' ), $sharing[0], esc_html( $sharing[1] ) );

		$count  = Kreosus_Users::linked_count();
		$rows[] = self::status_row(
			__( 'Linked accounts', 'kreosus' ),
			$info,
			sprintf(
				/* translators: %s: a link with the number of users. */
				esc_html__( 'Linked accounts on this site: %s', 'kreosus' ),
				'<a href="' . esc_url( add_query_arg( Kreosus_Users::FILTER, '1', admin_url( 'users.php' ) ) ) . '">' . esc_html( number_format_i18n( $count ) ) . '</a>'
			)
		);
		return $rows;
	}

	/**
	 * One status row.
	 *
	 * @param string $label The label.
	 * @param array  $state Icon, colour and screen reader text.
	 * @param string $text  Escaped HTML.
	 * @return array{label: string, icon: string, color: string, state_text: string, text: string}
	 */
	private static function status_row( $label, array $state, $text ) {
		return array(
			'label'      => $label,
			'icon'       => $state[0],
			'color'      => $state[1],
			'state_text' => $state[2],
			'text'       => $text,
		);
	}

	/**
	 * Checks the capability and the nonce of an admin-post request.
	 *
	 * @param string $action The nonce action.
	 */
	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'kreosus' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Back to the settings page with a notice.
	 *
	 * @param string $type    success or error.
	 * @param string $message The notice.
	 */
	private static function back( $type, $message ) {
		set_transient(
			'kreosus_notice_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			60
		);
		wp_safe_redirect( self::url() );
		exit;
	}
}
