<?php

namespace SmoothCDN\CDNConnector;

defined( 'ABSPATH' ) || exit;

class Admin {
	private const AUTH_TRANSIENT_PREFIX = 'smoothcc_auth_pending_';
	private const INTEGRATION_SESSION_OPTION_PREFIX = 'smoothcc_integration_session_';
	private const FLASH_TRANSIENT_PREFIX = 'smoothcc_flash_';
	private const SYNC_PROGRESS_TRANSIENT_PREFIX = 'smoothcc_sync_progress_';
	private const UNSYNC_PROGRESS_TRANSIENT_PREFIX = 'smoothcc_unsync_progress_';
	private const PURGE_PROGRESS_TRANSIENT_PREFIX = 'smoothcc_purge_progress_';
	private const RESTORE_PROGRESS_TRANSIENT_PREFIX = 'smoothcc_restore_progress_';
	private const SYNC_PROGRESS_CHUNK_SIZE = 9;
	private const SYNC_PROGRESS_CODEBASE_CHUNK_SIZE = 30;
	private const SYNC_PROGRESS_CHUNK_BYTES = 100000000;
	private const UNSYNC_PROGRESS_CHUNK_SIZE = 5;
	private const PURGE_PROGRESS_CHUNK_SIZE = 5;
	private const RESTORE_PROGRESS_CHUNK_SIZE = 100;
	private const CDN_SYNC_CUTOFF_GRACE_SECONDS = 300;

	private Settings $settings;
	private Media_Sync $sync;
	private Smooth_CDN_Client $client;
	private Media_Repository $repository;
	private string $redirect_host = '';

	public function __construct( Settings $settings, Media_Sync $sync, Smooth_CDN_Client $client, Media_Repository $repository ) {
		$this->settings   = $settings;
		$this->sync       = $sync;
		$this->client     = $client;
		$this->repository = $repository;
	}

	public function hooks(): void {
		add_action( 'admin_menu', [ $this, 'register_menu' ] );
		add_action( 'admin_head', [ $this, 'hide_progress_submenu_pages' ] );
		add_action( 'all_admin_notices', [ $this, 'render_media_library_active_sync_banner' ] );
		add_action( 'admin_footer-upload.php', [ $this, 'render_media_library_sync_button' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_action( 'admin_init', [ $this, 'maybe_redirect_protected_pages' ] );
		add_action( 'admin_init', [ $this, 'maybe_handle_media_bulk_action' ] );

		add_action( 'admin_post_smoothcc_save_settings', [ $this, 'handle_save_settings' ] );
		add_action( 'admin_post_smoothcc_refresh_account_status', [ $this, 'handle_refresh_account_status' ] );
		add_action( 'admin_post_smoothcc_start_account_connection', [ $this, 'handle_start_account_connection' ] );
		add_action( 'admin_post_smoothcc_integration_callback', [ $this, 'handle_integration_callback' ] );
		add_action( 'admin_post_smoothcc_wizard_save_mode', [ $this, 'handle_wizard_save_mode' ] );
		add_action( 'admin_post_smoothcc_wizard_start_sync', [ $this, 'handle_wizard_start_sync' ] );
		add_action( 'admin_post_smoothcc_sync_media', [ $this, 'handle_sync_media' ] );
		add_action( 'admin_post_smoothcc_purge_data', [ $this, 'handle_purge_data' ] );
		add_action( 'admin_post_smoothcc_logout', [ $this, 'handle_logout' ] );
		add_action( 'admin_post_smoothcc_grant_access', [ $this, 'handle_grant_access' ] );
		add_action( 'admin_post_smoothcc_revoke_access', [ $this, 'handle_revoke_access' ] );
		add_action( 'admin_post_smoothcc_save_collaborator', [ $this, 'handle_save_collaborator' ] );
		add_action( 'admin_post_smoothcc_remove_collaborator', [ $this, 'handle_remove_collaborator' ] );
		add_action( 'admin_post_smoothcc_restore_cdn_asset', [ $this, 'handle_restore_cdn_asset' ] );
		add_action( 'admin_post_smoothcc_open_protected_asset', [ $this, 'handle_open_protected_asset' ] );
		add_action( 'admin_post_smoothcc_upgrade_guest_account', [ $this, 'handle_upgrade_guest_account' ] );

		add_action( 'wp_ajax_smoothcc_auth_start', [ $this, 'handle_auth_start' ] );
		add_action( 'wp_ajax_smoothcc_integration_start', [ $this, 'handle_integration_start' ] );
		add_action( 'wp_ajax_smoothcc_integration_poll', [ $this, 'handle_integration_poll' ] );
		add_action( 'wp_ajax_smoothcc_auth_poll', [ $this, 'handle_auth_poll' ] );
		add_action( 'wp_ajax_smoothcc_revoke_access', [ $this, 'handle_ajax_revoke_access' ] );
		add_action( 'wp_ajax_smoothcc_active_sync_status', [ $this, 'handle_active_sync_status' ] );
		add_action( 'wp_ajax_smoothcc_refresh_account_status', [ $this, 'handle_ajax_refresh_account_status' ] );
		add_action( 'wp_ajax_smoothcc_sync_process_chunk', [ $this, 'handle_sync_process_chunk' ] );
		add_action( 'wp_ajax_smoothcc_unsync_process_chunk', [ $this, 'handle_unsync_process_chunk' ] );
		add_action( 'wp_ajax_smoothcc_purge_process_chunk', [ $this, 'handle_purge_process_chunk' ] );
		add_action( 'wp_ajax_smoothcc_restore_process_chunk', [ $this, 'handle_restore_process_chunk' ] );
	}

	public function register_menu(): void {
		add_menu_page(
			__( 'Smooth CDN Connector', 'smooth-cdn-connector' ),
			__( 'Smooth CDN Connector', 'smooth-cdn-connector' ),
			'manage_options',
			'smooth-cdn-connector',
			[ $this, 'render_dashboard_page' ],
			SMOOTH_CDN_CONNECTOR_URL . 'assets/images/menu-logo.svg',
			100
		);

		if ( ! $this->settings->is_connected() ) {
			return;
		}

		add_submenu_page(
			'smooth-cdn-connector',
			__( 'Smooth CDN Connector', 'smooth-cdn-connector' ),
			__( 'Overview', 'smooth-cdn-connector' ),
			'manage_options',
			'smooth-cdn-connector',
			[ $this, 'render_dashboard_page' ]
		);

		if ( $this->settings->is_connected() ) {
			add_submenu_page(
				'smooth-cdn-connector',
				__( 'Assets', 'smooth-cdn-connector' ),
				__( 'Assets', 'smooth-cdn-connector' ),
				'manage_options',
				'smooth-cdn-connector--assets',
				[ $this, 'render_media_page' ]
			);

			add_submenu_page(
				'smooth-cdn-connector',
				__( 'Accesses', 'smooth-cdn-connector' ),
				__( 'Accesses', 'smooth-cdn-connector' ),
				'manage_options',
				'smooth-cdn-connector--accesses',
				[ $this, 'render_accesses_page' ]
			);

			add_submenu_page(
				'smooth-cdn-connector',
				__( 'Collaborators', 'smooth-cdn-connector' ),
				__( 'Collaborators', 'smooth-cdn-connector' ),
				'manage_options',
				'smooth-cdn-connector--collaborators',
				[ $this, 'render_collaborators_page' ]
			);

			add_submenu_page(
				'smooth-cdn-connector',
				__( 'Unused assets', 'smooth-cdn-connector' ),
				__( 'Unused assets', 'smooth-cdn-connector' ),
				'manage_options',
				'smooth-cdn-connector--unused-assets',
				[ $this, 'render_unused_assets_page' ]
			);

			add_submenu_page(
				'smooth-cdn-connector',
				__( 'Restore assets from CDN', 'smooth-cdn-connector' ),
				__( 'Restore assets', 'smooth-cdn-connector' ),
				'manage_options',
				'smooth-cdn-connector--restore-assets',
				[ $this, 'render_restore_assets_page' ]
			);

			add_submenu_page(
				'smooth-cdn-connector',
				__( 'Grant access', 'smooth-cdn-connector' ),
				__( 'Grant access', 'smooth-cdn-connector' ),
				'manage_options',
				'smooth-cdn-connector--grant-access',
				[ $this, 'render_grant_access_page' ]
			);
		}

		add_submenu_page(
			'smooth-cdn-connector',
			__( 'Settings', 'smooth-cdn-connector' ),
			__( 'Settings', 'smooth-cdn-connector' ),
			'manage_options',
			'smooth-cdn-connector--settings',
			[ $this, 'render_settings_page' ]
		);

		if ( $this->settings->is_connected() ) {
			add_submenu_page(
				'smooth-cdn-connector',
				__( 'Sync progress', 'smooth-cdn-connector' ),
				__( 'Sync progress', 'smooth-cdn-connector' ),
				'manage_options',
				'smooth-cdn-connector--sync-progress',
				[ $this, 'render_sync_progress_page' ]
			);

			add_submenu_page(
				'smooth-cdn-connector',
				__( 'Purge progress', 'smooth-cdn-connector' ),
				__( 'Purge progress', 'smooth-cdn-connector' ),
				'manage_options',
				'smooth-cdn-connector--purge-progress',
				[ $this, 'render_purge_progress_page' ]
			);

			add_submenu_page(
				'smooth-cdn-connector',
				__( 'Unsync progress', 'smooth-cdn-connector' ),
				__( 'Unsync progress', 'smooth-cdn-connector' ),
				'manage_options',
				'smooth-cdn-connector--unsync-progress',
				[ $this, 'render_unsync_progress_page' ]
			);

			add_submenu_page(
				'smooth-cdn-connector',
				__( 'Restore progress', 'smooth-cdn-connector' ),
				__( 'Restore progress', 'smooth-cdn-connector' ),
				'manage_options',
				'smooth-cdn-connector--restore-progress',
				[ $this, 'render_restore_progress_page' ]
			);
		}
	}

	public function hide_progress_submenu_pages(): void {
		remove_submenu_page( 'smooth-cdn-connector', 'smooth-cdn-connector--sync-progress' );
		remove_submenu_page( 'smooth-cdn-connector', 'smooth-cdn-connector--purge-progress' );
		remove_submenu_page( 'smooth-cdn-connector', 'smooth-cdn-connector--unsync-progress' );
		remove_submenu_page( 'smooth-cdn-connector', 'smooth-cdn-connector--restore-progress' );
		remove_submenu_page( 'smooth-cdn-connector', 'smooth-cdn-connector--grant-access' );
	}

	public function maybe_redirect_protected_pages(): void {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( $this->settings->is_connected() ) {
			return;
		}

		$page = $this->read_request_key_param( 'page' );
		if ( 0 !== strpos( $page, 'smooth-cdn-connector--' ) ) {
			return;
		}

		$this->flash( 'error', __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ) );
		wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--settings' ) );
		exit;
	}

	public function enqueue_assets( string $hook ): void {
		if ( false === strpos( $hook, 'smooth-cdn-connector' ) && 'upload.php' !== $hook ) {
			return;
		}

		$admin_script_path    = SMOOTH_CDN_CONNECTOR_PATH . 'assets/js/admin.js';
		$admin_script_version = is_file( $admin_script_path ) ? (string) filemtime( $admin_script_path ) : SMOOTH_CDN_CONNECTOR_VERSION;

		wp_enqueue_script(
			'smooth-cdn-connector-admin',
			SMOOTH_CDN_CONNECTOR_URL . 'assets/js/admin.js',
			[],
			$admin_script_version,
			true
		);

		wp_enqueue_script(
			'smooth-cdn-connector-playground-auth',
			SMOOTH_CDN_CONNECTOR_URL . 'assets/js/playground-auth.js',
			[ 'smooth-cdn-connector-admin' ],
			SMOOTH_CDN_CONNECTOR_VERSION,
			true
		);

		wp_localize_script(
			'smooth-cdn-connector-admin',
			'smoothccAdmin',
			[
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( 'smoothcc_ajax_nonce' ),
				'pollInterval' => 1500,
			]
		);
	}

	public function render_media_library_sync_button(): void {
		if ( ! $this->settings->is_connected() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<style>
			#smoothcc-media-library-sync-form {
				display: none;
				margin-left: 4px;
			}

			#smoothcc-media-library-sync-form .smoothcc-media-library-sync-button {
				-webkit-appearance: none;
				appearance: none;
				background: #2271b1;
				border-color: #2271b1;
				box-sizing: border-box;
				color: #fff;
				cursor: pointer;
				font-family: inherit;
			}

			#smoothcc-media-library-sync-form .smoothcc-media-library-sync-button:hover,
			#smoothcc-media-library-sync-form .smoothcc-media-library-sync-button:focus {
				background: #135e96;
				border-color: #135e96;
				color: #fff;
			}
		</style>
		<form id="smoothcc-media-library-sync-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'smoothcc_sync_media_action', 'smoothcc_nonce' ); ?>
			<input type="hidden" name="action" value="smoothcc_sync_media">
			<input type="hidden" name="async_sync" value="1">
			<input type="hidden" name="return_media_library" value="1">
			<button type="submit" class="page-title-action smoothcc-media-library-sync-button"><?php esc_html_e( 'Sync with Smooth Bundle', 'smooth-cdn-connector' ); ?></button>
		</form>
		<script>
			(function() {
				var form = document.getElementById('smoothcc-media-library-sync-form');
				var addButton = document.querySelector('.wrap > .page-title-action, .wrap > h1 + .page-title-action');

				if (!form || !addButton || !addButton.parentNode) {
					return;
				}

				form.style.display = 'inline';
				addButton.parentNode.insertBefore(form, addButton.nextSibling);
			})();
		</script>
		<?php
	}

	public function render_media_library_active_sync_banner(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'upload' !== (string) $screen->id ) {
			return;
		}

		$this->render_active_sync_banner();
	}

	public function render_dashboard_page(): void {
		if ( ! $this->settings->is_connected() || '' !== $this->read_request_key_param( 'smoothcc_wizard_step' ) ) {
			$this->render_wizard_page();
			return;
		}

		$options      = $this->settings->all();
		$is_connected = $this->settings->is_connected();
		$status_payload = $this->get_connection_status_payload();
		$is_guest     = $this->is_guest_account( $options, $status_payload );
		$storage_usage_percent = $this->calculate_account_storage_usage_percent( $status_payload );
		$storage_is_near_limit = null !== $storage_usage_percent && $storage_usage_percent >= 90;
		$storage_is_over_limit = null !== $storage_usage_percent && $storage_usage_percent > 100;
		$show_storage_banner   = $is_connected && ( $is_guest || $storage_is_near_limit );
		$storage_banner_style  = $storage_is_near_limit
			? 'display:flex; justify-content:space-between; align-items:center; gap:18px; flex-wrap:wrap; margin-top:22px; max-width:unset; padding:20px 22px; border:2px solid #d63638; background:#fcf0f1;'
			: 'display:flex; justify-content:space-between; align-items:center; gap:18px; flex-wrap:wrap; margin-top:22px; max-width:unset; padding:20px 22px; border:2px solid #0086d1; background:#f0f6fc;';
		?>
		<div class="wrap smooth-cdn-connector-admin">
			<?php $this->render_flash(); ?>
			<img
				src="<?php echo esc_url( SMOOTH_CDN_CONNECTOR_URL . 'assets/images/banner-1544x500.svg' ); ?>"
				alt="<?php esc_attr_e( 'Smooth CDN Connector banner', 'smooth-cdn-connector' ); ?>"
				loading="lazy"
				decoding="async"
				width="1544"
				height="500"
				style="width: 100%; height: auto;"
			/>

			<div class="card" style="max-width: unset;">
				<h1 style="margin-top:0;"><?php esc_html_e( 'Welcome to Smooth CDN Connector', 'smooth-cdn-connector' ); ?></h1>
				<p><?php esc_html_e( 'Connect your WordPress media library with Smooth Bundle and keep synced assets current from one admin flow.', 'smooth-cdn-connector' ); ?></p>
				<p style="margin-top:16px;">
					<?php if ( $is_connected ) : ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=smooth-cdn-connector--assets' ) ); ?>" class="button button-secondary button-large"><?php esc_html_e( 'Open Assets', 'smooth-cdn-connector' ); ?></a>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=smooth-cdn-connector--settings' ) ); ?>" class="button button-secondary button-large" style="margin-left:8px;"><?php esc_html_e( 'Settings', 'smooth-cdn-connector' ); ?></a>
					<?php else : ?>
						<a href="<?php echo esc_url( $this->admin_page_url( 'smooth-cdn-connector' ) ); ?>" class="button button-primary button-large"><?php esc_html_e( 'Connect with Smooth Bundle account', 'smooth-cdn-connector' ); ?></a>
					<?php endif; ?>
				</p>
			</div>

			<?php $this->render_active_sync_banner(); ?>

			<?php if ( $show_storage_banner ) : ?>
				<div class="card" style="<?php echo esc_attr( $storage_banner_style ); ?>">
					<div>
						<p style="margin:0 0 6px; font-size:20px; line-height:1.3;">
							<strong><?php echo esc_html( $storage_is_over_limit ? __( 'Account storage limit exceeded', 'smooth-cdn-connector' ) : __( 'Need more storage?', 'smooth-cdn-connector' ) ); ?></strong>
						</p>
						<p style="margin:0; font-size:15px; line-height:1.5;">
							<?php
							echo esc_html(
								$is_guest
									? __( 'Get 1GB for free by creating a free Smooth Bundle account.', 'smooth-cdn-connector' )
									: __( 'Upgrade your account to get more available storage.', 'smooth-cdn-connector' )
							);
							?>
						</p>
					</div>
					<p style="margin:0;">
						<a href="<?php echo esc_url( $is_guest ? $this->guest_account_upgrade_url() : 'https://smoothbundle.com/panel/account/plan-billing/upgrade' ); ?>" class="button button-primary<?php echo $is_guest ? ' smoothcc-upgrade-guest-account' : ''; ?>">
							<?php echo esc_html( $is_guest ? __( 'Create Smooth Bundle account', 'smooth-cdn-connector' ) : __( 'Upgrade Smooth Bundle account', 'smooth-cdn-connector' ) ); ?>
						</a>
					</p>
					<?php if ( $is_guest ) : ?>
						<div class="smoothcc-upgrade-guest-status" hidden style="flex-basis:100%; margin-top:4px; padding-top:14px; border-top:1px solid rgba(0, 134, 209, .25);">
							<p class="smoothcc-upgrade-guest-loading" style="display:flex; align-items:center; gap:8px; margin:0; font-size:14px;">
								<span class="spinner is-active" style="float:none; margin:0;"></span>
								<span><?php esc_html_e( 'Waiting for Smooth Bundle account upgrade...', 'smooth-cdn-connector' ); ?></span>
							</p>
							<p class="smoothcc-upgrade-guest-error" hidden style="margin:8px 0 0; font-size:14px; color:#d63638;"></p>
						</div>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<?php $this->render_connection_overview_card( $options, 'smooth-cdn-connector' ); ?>

			<div style="display:flex; flex-wrap:wrap; gap:16px;">
				<div class="card" style="width: calc((100% / 4) - 12px); min-width: 240px; box-sizing: border-box;">
					<h2><?php esc_html_e( 'Media Sync', 'smooth-cdn-connector' ); ?></h2>
					<p><?php esc_html_e( 'Sync WordPress attachments to Smooth Bundle instead of generating API snapshot files.', 'smooth-cdn-connector' ); ?></p>
				</div>
				<div class="card" style="width: calc((100% / 4) - 12px); min-width: 240px; box-sizing: border-box;">
					<h2><?php esc_html_e( 'Serve assets from CDN', 'smooth-cdn-connector' ); ?></h2>
					<p><?php esc_html_e( 'Rewrite local media URLs to Smooth Bundle public URLs so your site keeps serving the same assets from the edge.', 'smooth-cdn-connector' ); ?></p>
				</div>
				<div class="card" style="width: calc((100% / 4) - 12px); min-width: 240px; box-sizing: border-box;">
					<h2><?php esc_html_e( 'Offload', 'smooth-cdn-connector' ); ?></h2>
					<p><?php esc_html_e( 'Offload synced media from local storage and restore it back from Smooth Bundle when you need to unsync an asset.', 'smooth-cdn-connector' ); ?></p>
				</div>
				<div class="card" style="width: calc((100% / 4) - 12px); min-width: 240px; box-sizing: border-box;">
					<h2><?php esc_html_e( 'Check unused assets', 'smooth-cdn-connector' ); ?></h2>
					<p><?php esc_html_e( 'Review synced assets that do not appear in recent usage logs, so you can spot candidates for cleanup or further verification.', 'smooth-cdn-connector' ); ?></p>
				</div>
			</div>

            <div class="card"
                 style="margin-top:20px; padding-top:16px; max-width: unset; border-left:6px solid #0086d1;">
                <h2 style="margin-top:0;"><?php esc_html_e( 'Powered by Smooth Bundle', 'smooth-cdn-connector' ); ?></h2>
                <p><?php esc_html_e( 'Smooth Bundle is a developer-first platform for globally distributing web assets.', 'smooth-cdn-connector' ); ?></p>
                <p>
                    <a href="https://smoothbundle.com" target="_blank" rel="noopener noreferrer"
                       class="button button-primary"><?php esc_html_e( 'Learn more about Smooth Bundle', 'smooth-cdn-connector' ); ?></a>
                </p>
            </div>
		</div>
		<?php
	}

	public function render_wizard_page(): void {
		$step = $this->read_request_key_param( 'smoothcc_wizard_step', 'welcome' );
		if ( ! in_array( $step, [ 'welcome', 'connect', 'mode', 'thank-you' ], true ) ) {
			$step = 'welcome';
		}

		if ( in_array( $step, [ 'mode', 'thank-you' ], true ) && ! $this->settings->is_connected() ) {
			$step = 'connect';
		}

		$options    = $this->settings->all();
		$asset_mode = sanitize_key( (string) ( $options['asset_mode'] ?? 'sync_only' ) );
		if ( ! in_array( $asset_mode, [ 'sync_only', 'sync_rewrite_urls', 'sync_rewrite_offload' ], true ) ) {
			$asset_mode = 'sync_only';
		}
		?>
		<div class="wrap smooth-cdn-connector-admin">
			<?php $this->render_flash(); ?>
			<?php $this->render_active_sync_banner(); ?>
			<h1><?php esc_html_e( 'Smooth CDN Connector setup', 'smooth-cdn-connector' ); ?></h1>

			<div class="card" style="max-width:760px;">
				<?php if ( 'welcome' === $step ) : ?>
					<h2 style="margin-top:0;"><?php esc_html_e( 'Welcome to Smooth CDN Connector', 'smooth-cdn-connector' ); ?></h2>
					<p><?php esc_html_e( 'Smooth CDN Connector helps serve your WordPress media and code assets from a global CDN while keeping control inside wp-admin.', 'smooth-cdn-connector' ); ?></p>
					<p>
						<a class="button button-primary button-large" href="<?php echo esc_url( $this->wizard_step_url( 'connect' ) ); ?>"><?php esc_html_e( 'Start setup', 'smooth-cdn-connector' ); ?></a>
					</p>
				<?php elseif ( 'connect' === $step ) : ?>
					<h2 style="margin-top:0;"><?php esc_html_e( 'Connect', 'smooth-cdn-connector' ); ?></h2>
					<p><?php esc_html_e( 'Connect your Smooth Bundle account or continue in guest mode.', 'smooth-cdn-connector' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:16px;">
						<?php wp_nonce_field( 'smoothcc_start_account_connection_action', 'smoothcc_nonce' ); ?>
						<input type="hidden" name="action" value="smoothcc_start_account_connection">
						<input type="hidden" name="wizard" value="1">
						<?php submit_button( __( 'Connect with Smooth Bundle account', 'smooth-cdn-connector' ), 'primary large', '', false ); ?>
					</form>
					<hr>
					<fieldset>
						<div id="smoothcc-guest-privacy-row">
							<label>
								<input type="checkbox" name="privacy_accepted" value="1">
								<?php esc_html_e( 'I agree to the Terms of Service and acknowledge the Privacy Policy of Smooth Bundle.', 'smooth-cdn-connector' ); ?>
							</label>
							<p><a href="https://smoothbundle.com/terms" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Terms of Service', 'smooth-cdn-connector' ); ?></a></p>
							<p><a href="https://smoothbundle.com/privacy" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy Policy', 'smooth-cdn-connector' ); ?></a></p>
						</div>
						<p>
							<button type="button" class="button button-secondary" id="smoothcc-start-auth" data-mode="guest" data-wizard="1"><?php esc_html_e( 'Continue as guest', 'smooth-cdn-connector' ); ?></button>
						</p>
						<p class="description" id="smoothcc-auth-status"></p>
					</fieldset>
				<?php elseif ( 'mode' === $step ) : ?>
					<h2 style="margin-top:0;"><?php esc_html_e( 'Choose mode', 'smooth-cdn-connector' ); ?></h2>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'smoothcc_wizard_save_mode_action', 'smoothcc_nonce' ); ?>
						<input type="hidden" name="action" value="smoothcc_wizard_save_mode">
						<p><label><input type="radio" name="asset_mode" value="sync_only" <?php checked( 'sync_only', $asset_mode ); ?>> <strong><?php esc_html_e( 'Sync only', 'smooth-cdn-connector' ); ?></strong></label><br><?php esc_html_e( 'Upload enabled assets to Smooth Bundle and keep local WordPress URLs unchanged.', 'smooth-cdn-connector' ); ?></p>
						<p><label><input type="radio" name="asset_mode" value="sync_rewrite_urls" <?php checked( 'sync_rewrite_urls', $asset_mode ); ?>> <strong><?php esc_html_e( 'Sync and rewrite URLs', 'smooth-cdn-connector' ); ?></strong></label><br><?php esc_html_e( 'Upload assets and serve successfully synced media through Smooth Bundle URLs.', 'smooth-cdn-connector' ); ?></p>
						<p><label><input type="radio" name="asset_mode" value="sync_rewrite_offload" <?php checked( 'sync_rewrite_offload', $asset_mode ); ?>> <strong><?php esc_html_e( 'Sync, rewrite URLs and offload Media files', 'smooth-cdn-connector' ); ?></strong></label><br><?php esc_html_e( 'Serve synced media from Smooth Bundle and remove local files after upload.', 'smooth-cdn-connector' ); ?></p>
						<?php submit_button( __( 'Continue', 'smooth-cdn-connector' ), 'primary large', '', false ); ?>
					</form>
				<?php else : ?>
					<h2 style="margin-top:0;"><?php esc_html_e( 'Thank you', 'smooth-cdn-connector' ); ?></h2>
					<p><?php esc_html_e( 'Smooth CDN Connector is ready. The next step will open the assets sync view and start syncing enabled assets.', 'smooth-cdn-connector' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'smoothcc_wizard_start_sync_action', 'smoothcc_nonce' ); ?>
						<input type="hidden" name="action" value="smoothcc_wizard_start_sync">
						<?php submit_button( __( 'Sync assets', 'smooth-cdn-connector' ), 'primary large', '', false ); ?>
					</form>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	public function render_media_page(): void {
		if ( ! $this->settings->is_connected() ) {
			$this->flash( 'error', __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ) );
			wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--settings' ) );
			exit;
		}

		$this->sync->refresh_asset_indexes();
		$items                 = $this->repository->all();
		$codebase_items        = array_values(
			array_filter(
				$items,
				static function ( array $item ): bool {
					return 'enqueued_asset' === sanitize_key( (string) ( $item['asset_kind'] ?? '' ) );
				}
			)
		);
		$has_codebase_assets   = ! empty( $codebase_items );
			$media_list_table      = new Media_List_Table(
				$this->client,
				[
					'asset_mode'              => sanitize_key( (string) $this->settings->get( 'asset_mode', 'sync_only' ) ),
					'asset_kind'              => 'media_item',
					'scope_label'             => 'Media items',
					'search_query_arg'        => 's_media',
				'status_filter_query_arg' => 'status_filter_media',
				'mime_filter_query_arg'   => 'mime_filter_media',
				'page_query_arg'          => 'paged_media',
				'search_box_id'           => 'smoothcc-media-items-search',
				'selection_storage_key'   => 'smoothcc_media_items',
				'no_items_label'          => 'No media items found.',
			]
		);
		$media_list_table->set_items( $items );
		$media_list_table->prepare_items();
		$codebase_entries_table = new Codebase_Entries_List_Table(
			[
				'source_defaults'         => (array) $this->settings->get( 'codebase_source_sync_defaults', [] ),
				'default_syncable'        => $this->settings->get_bool( 'codebase_assets_sync_enabled', false ),
				'search_query_arg'        => 's_codebase',
				'status_filter_query_arg' => 'status_filter_codebase',
				'search_box_id'           => 'smoothcc-codebase-entries-search',
				'page_slug'               => 'smooth-cdn-connector--assets',
			]
		);
		$codebase_entries_table->set_items( $codebase_items );
		$codebase_entries_table->prepare_items();
		?>
			<div class="wrap">
				<?php $this->render_flash(); ?>
				<?php $this->render_active_sync_banner(); ?>
				<h1><?php esc_html_e( 'Assets', 'smooth-cdn-connector' ); ?></h1>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:8px 0 16px;">
					<?php wp_nonce_field( 'smoothcc_sync_media_action', 'smoothcc_nonce' ); ?>
					<input type="hidden" name="action" value="smoothcc_sync_media">
					<input type="hidden" name="return_page" value="smooth-cdn-connector--assets">
					<input type="hidden" name="async_sync" value="1">
					<?php submit_button( __( 'Trigger assets sync', 'smooth-cdn-connector' ), 'primary small', '', false ); ?>
				</form>
				<?php if ( ! $has_codebase_assets ) : ?>
					<div class="notice notice-info inline">
						<p><?php esc_html_e( 'No codebase JS/CSS assets were detected in the active theme or active plugins during scan.', 'smooth-cdn-connector' ); ?></p>
				</div>
			<?php endif; ?>

			<div class="card" style="max-width:unset;">
				<div style="display:flex; justify-content:space-between; align-items:flex-start; gap:16px; flex-wrap:wrap;">
					<h2 style="margin:0;"><?php esc_html_e( 'Media items', 'smooth-cdn-connector' ); ?></h2>
					<form method="get" style="margin:0; display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
						<input type="hidden" name="page" value="smooth-cdn-connector--assets">
						<label for="smoothcc-media-status-filter" class="screen-reader-text"><?php esc_html_e( 'Filter media items by sync status', 'smooth-cdn-connector' ); ?></label>
						<select id="smoothcc-media-status-filter" name="status_filter_media" style="width:auto; max-width:180px; min-height:30px; height:30px; line-height:28px; vertical-align:middle;">
							<?php foreach ( $media_list_table->get_status_filter_options() as $status_value => $status_label ) : ?>
								<option value="<?php echo esc_attr( $status_value ); ?>" <?php selected( $media_list_table->get_current_status_filter(), $status_value ); ?>><?php echo esc_html( $status_label ); ?></option>
							<?php endforeach; ?>
						</select>
						<label for="smoothcc-media-mime-filter" class="screen-reader-text"><?php esc_html_e( 'Filter media items by MIME type', 'smooth-cdn-connector' ); ?></label>
						<select id="smoothcc-media-mime-filter" name="mime_filter_media" style="width:auto; max-width:220px; min-height:30px; height:30px; line-height:28px; vertical-align:middle;">
							<?php foreach ( $media_list_table->get_mime_filter_options() as $mime_value => $mime_label ) : ?>
								<option value="<?php echo esc_attr( $mime_value ); ?>" <?php selected( $media_list_table->get_current_mime_filter(), $mime_value ); ?>><?php echo esc_html( $mime_label ); ?></option>
							<?php endforeach; ?>
						</select>
						<?php $media_list_table->search_box( __( 'Search media items', 'smooth-cdn-connector' ), $media_list_table->get_search_box_id() ); ?>
					</form>
				</div>
				<?php $this->render_asset_scope_actions( $media_list_table, 'smooth-cdn-connector--assets' ); ?>

				<form method="post">
					<input type="hidden" name="page" value="smooth-cdn-connector--assets">
					<?php wp_nonce_field( 'smoothcc_media_bulk_action', 'smoothcc_bulk_nonce' ); ?>
					<?php $media_list_table->display(); ?>
				</form>
			</div>

			<div class="card" style="max-width:unset;">
				<div style="display:flex; justify-content:space-between; align-items:flex-start; gap:16px; flex-wrap:wrap;">
					<h2 style="margin:0;"><?php esc_html_e( 'Codebase assets', 'smooth-cdn-connector' ); ?></h2>
					<form method="get" style="margin:0;">
						<input type="hidden" name="page" value="smooth-cdn-connector--assets">
						<?php $codebase_entries_table->search_box( __( 'Search codebase entries', 'smooth-cdn-connector' ), $codebase_entries_table->get_search_box_id() ); ?>
					</form>
				</div>
				<form method="post">
					<input type="hidden" name="page" value="smooth-cdn-connector--assets">
					<?php wp_nonce_field( 'smoothcc_media_bulk_action', 'smoothcc_bulk_nonce' ); ?>
					<?php $codebase_entries_table->display(); ?>
				</form>
			</div>
		</div>
		<?php
	}

	public function render_settings_page(): void {
		$options            = $this->settings->all();
		$mode               = (string) ( $options['connection_mode'] ?: 'account' );
		$is_connected       = $this->settings->is_connected();
		$asset_mode         = sanitize_key( (string) ( $options['asset_mode'] ?? 'sync_only' ) );
		$delete_cdn_assets_with_media_items = ! empty( $options['delete_cdn_assets_with_media_items'] );
		$user_plan          = trim( (string) ( $options['user_plan'] ?? '' ) );
		$custom_subdomain   = trim( (string) ( $options['custom_subdomain'] ?? '' ) );
		if ( ! in_array( $asset_mode, [ 'sync_only', 'sync_rewrite_urls', 'sync_rewrite_offload' ], true ) ) {
			$asset_mode = 'sync_only';
		}
		$auto_sync_frequency = sanitize_key( (string) ( $options['auto_sync_frequency'] ?? 'hourly' ) );
		if ( ! in_array( $auto_sync_frequency, [ 'hourly', 'daily', 'weekly' ], true ) ) {
			$auto_sync_frequency = 'hourly';
		}
		if ( $is_connected ) {
			$this->sync->maybe_schedule_auto_sync();
		}
		$auto_sync_schedule      = $this->sync->get_auto_sync_schedule_details();
		$auto_sync_last_executed = $this->format_auto_sync_schedule_timestamp( (int) ( $auto_sync_schedule['last_executed_timestamp'] ?? 0 ), __( 'Never', 'smooth-cdn-connector' ) );
		$auto_sync_next          = $this->format_auto_sync_schedule_timestamp( (int) ( $auto_sync_schedule['next_timestamp'] ?? 0 ), __( 'Not scheduled', 'smooth-cdn-connector' ) );
		$status_response = [];
		if ( $is_connected ) {
			$status_response = $this->client->get_cached_status_payload();
			if ( ! empty( $status_response['success'] ) && isset( $status_response['data'] ) && is_array( $status_response['data'] ) ) {
				$status_user_plan = $this->extract_user_plan_value( $status_response['data'] );
				if ( '' !== $status_user_plan ) {
					$user_plan = $status_user_plan;
				}
			}
		}

		$default_cdn_url           = $this->build_default_asset_cdn_url( $options, $status_response );
		?>
		<div class="wrap">
			<?php $this->render_flash(); ?>
			<?php $this->render_active_sync_banner(); ?>
			<h1><?php esc_html_e( 'Settings', 'smooth-cdn-connector' ); ?></h1>

			<?php $this->render_connection_overview_card( $options, 'smooth-cdn-connector--settings' ); ?>

			<div class="card" style="max-width:unset;">
				<h2 style="margin-top:0;"><?php esc_html_e( 'Settings', 'smooth-cdn-connector' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'smoothcc_save_settings_action', 'smoothcc_nonce' ); ?>
					<input type="hidden" name="action" value="smoothcc_save_settings">
					<input type="hidden" name="return_page" value="smooth-cdn-connector--settings">

				<table class="form-table" role="presentation">
					<tbody>
					<?php if ( ! $is_connected ) : ?>
						<input type="hidden" name="connection_mode" value="guest">
						<tr>
							<th scope="row"></th>
							<td>
								<a href="<?php echo esc_url( $this->account_connection_url() ); ?>" class="button button-primary"><?php esc_html_e( 'Connect with Smooth Bundle account', 'smooth-cdn-connector' ); ?></a>
							</td>
						</tr>
						<tr id="smoothcc-guest-privacy-row">
							<th scope="row"></th>
							<td>
								<label>
									<input type="checkbox" name="privacy_accepted" value="1">
									<?php esc_html_e( 'I agree to the Terms of Service and acknowledge the Privacy Policy of Smooth Bundle.', 'smooth-cdn-connector' ); ?>
								</label>
								<p><a href="https://smoothbundle.com/terms" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Terms of Service', 'smooth-cdn-connector' ); ?></a></p>
								<p><a href="https://smoothbundle.com/privacy" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy Policy', 'smooth-cdn-connector' ); ?></a></p>
							</td>
						</tr>
						<tr>
							<th scope="row"></th>
							<td>
								<button type="button" class="button button-primary" id="smoothcc-start-auth" data-mode="guest" disabled><?php esc_html_e( 'Continue as guest', 'smooth-cdn-connector' ); ?></button>
								<p class="description" id="smoothcc-auth-status"></p>
							</td>
						</tr>
					<?php endif; ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Auto sync', 'smooth-cdn-connector' ); ?></th>
							<td>
								<select name="auto_sync_frequency">
									<option value="hourly" <?php selected( 'hourly', $auto_sync_frequency ); ?>><?php esc_html_e( 'Every hour', 'smooth-cdn-connector' ); ?></option>
									<option value="daily" <?php selected( 'daily', $auto_sync_frequency ); ?>><?php esc_html_e( 'Every day', 'smooth-cdn-connector' ); ?></option>
									<option value="weekly" <?php selected( 'weekly', $auto_sync_frequency ); ?>><?php esc_html_e( 'Every week', 'smooth-cdn-connector' ); ?></option>
								</select>
								<p class="description">
									<?php esc_html_e( 'Last executed:', 'smooth-cdn-connector' ); ?>
									<strong><?php echo esc_html( $auto_sync_last_executed ); ?></strong>
									<br>
									<?php esc_html_e( 'Next scheduled:', 'smooth-cdn-connector' ); ?>
									<strong><?php echo esc_html( $auto_sync_next ); ?></strong>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Mode', 'smooth-cdn-connector' ); ?></th>
							<td>
								<select name="asset_mode">
									<option value="sync_only" <?php selected( 'sync_only', $asset_mode ); ?>><?php esc_html_e( 'Sync only', 'smooth-cdn-connector' ); ?></option>
									<option value="sync_rewrite_urls" <?php selected( 'sync_rewrite_urls', $asset_mode ); ?>><?php esc_html_e( 'Sync and rewrite URLs', 'smooth-cdn-connector' ); ?></option>
									<option value="sync_rewrite_offload" <?php selected( 'sync_rewrite_offload', $asset_mode ); ?>><?php esc_html_e( 'Sync, rewrite URLs and offload Media files', 'smooth-cdn-connector' ); ?></option>
								</select>
								<p class="description">
                                    <?php esc_html_e( 'URL rewriting uses WordPress asset hooks and only applies to assets that were uploaded successfully.', 'smooth-cdn-connector' ); ?>
                                    <br>
                                    <?php esc_html_e( 'Offload removes local media-library files after upload and restores them back from Smooth Bundle during unsync.', 'smooth-cdn-connector' ); ?>
                                </p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Delete CDN assets with Media Library items', 'smooth-cdn-connector' ); ?></th>
							<td>
								<select name="delete_cdn_assets_with_media_items">
									<option value="0" <?php selected( false, $delete_cdn_assets_with_media_items ); ?>><?php esc_html_e( 'Disabled', 'smooth-cdn-connector' ); ?></option>
									<option value="1" <?php selected( true, $delete_cdn_assets_with_media_items ); ?>><?php esc_html_e( 'Enabled', 'smooth-cdn-connector' ); ?></option>
								</select>
								<p class="description"><?php esc_html_e( 'When enabled, deleting a Media Library item also deletes its synced Smooth Bundle assets.', 'smooth-cdn-connector' ); ?></p>
							</td>
						</tr>
						<?php if ( $is_connected ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Custom subdomain', 'smooth-cdn-connector' ); ?></th>
							<td>
								<input
									type="text"
									name="custom_subdomain"
                                    <?php disabled( $this->is_custom_subdomain_disabled_for_plan( $user_plan ) ); ?>
									value="<?php echo esc_attr( $custom_subdomain ); ?>"
									class="regular-text"
									placeholder="<?php esc_attr_e( 'my-project', 'smooth-cdn-connector' ); ?>"
								>
								<p class="description">
									<?php
									printf(
										/* translators: 1: default CDN URL, 2: custom subdomain example */
										esc_html__( 'CDN subdomain to point to your project. Default one is %1$s. You can replace it with %2$s.', 'smooth-cdn-connector' ),
										esc_html( $default_cdn_url ),
										esc_html__( 'https://[custom-subdomain].smoothbundle.com', 'smooth-cdn-connector' )
									);
									?>
								</p>
							</td>
						</tr>
						<?php endif; ?>
					</tbody>
				</table>

				<?php submit_button( __( 'Save settings', 'smooth-cdn-connector' ) ); ?>
				</form>
			</div>

			<?php if ( $is_connected ) : ?>
				<div class="card" style="max-width:unset;">
					<h2 style="margin-top:0;"><?php esc_html_e( 'Maintenance', 'smooth-cdn-connector' ); ?></h2>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:12px;">
						<?php wp_nonce_field( 'smoothcc_logout_action', 'smoothcc_nonce' ); ?>
						<input type="hidden" name="action" value="smoothcc_logout">
						<input type="hidden" name="return_page" value="smooth-cdn-connector--settings">
						<?php submit_button( __( 'Log out from Smooth Bundle', 'smooth-cdn-connector' ), 'secondary', '', false ); ?>
					</form>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'This will remove synced assets from Smooth Bundle and disable all local assets. Your connection and project will stay connected. Continue?', 'smooth-cdn-connector' ) ); ?>');">
						<?php wp_nonce_field( 'smoothcc_purge_data_action', 'smoothcc_nonce' ); ?>
						<input type="hidden" name="action" value="smoothcc_purge_data">
						<input type="hidden" name="return_page" value="smooth-cdn-connector--settings">
						<input type="hidden" name="async_purge" value="1">
						<?php submit_button( __( 'Purge connector data', 'smooth-cdn-connector' ), 'delete', '', false ); ?>
					</form>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	public function render_unused_assets_page(): void {
		if ( ! $this->settings->is_connected() ) {
			$this->flash( 'error', __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ) );
			wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--settings' ) );
			exit;
		}

		$options        = $this->settings->all();
		$usage_response = $this->client->get_daily_asset_usage();
		$usage_rows     = $this->build_unused_assets_rows( $usage_response );
		$list_table     = new Unused_Assets_List_Table(
			[
				'page_query_arg'             => 'paged_unused_assets',
				'page_slug'                  => 'smooth-cdn-connector--unused-assets',
				'per_page'                   => 20,
			]
		);
		$user_plan      = trim( (string) ( $options['user_plan'] ?? '' ) );
		if ( ! empty( $usage_response['success'] ) && isset( $usage_response['data'] ) && is_array( $usage_response['data'] ) ) {
			$status_user_plan = $this->extract_user_plan_value( $usage_response['data'] );
			if ( '' !== $status_user_plan ) {
				$user_plan = $status_user_plan;
			}
		}
		$list_table->set_items( $usage_rows );
		$list_table->prepare_items();
		?>
		<div class="wrap">
			<?php $this->render_flash(); ?>
			<?php $this->render_active_sync_banner(); ?>
			<h1><?php esc_html_e( 'Unused assets', 'smooth-cdn-connector' ); ?></h1>

			<div class="card" style="max-width:unset;">
			<?php if ( empty( $usage_response['success'] ) ) : ?>
				<div class="notice notice-error inline">
					<p><?php echo esc_html( (string) ( $usage_response['message'] ?? __( 'Could not load daily asset usage.', 'smooth-cdn-connector' ) ) ); ?></p>
				</div>
			<?php endif; ?>

			<form method="get">
				<input type="hidden" name="page" value="smooth-cdn-connector--unused-assets">
				<?php $list_table->display(); ?>
			</form>

			<p class="description" style="margin-top:12px;">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: usage log retention period */
						__( 'Asset usage logs are reset on a rolling basis. Your current plan keeps these logs for %s.', 'smooth-cdn-connector' ),
						$this->get_unused_assets_usage_retention_label( $user_plan )
					)
				);
				?>
			</p>
			</div>
		</div>
		<?php
	}

	public function render_restore_assets_page(): void {
		$response = $this->client->get_project_assets();
		$assets   = ! empty( $response['success'] )
			? $this->get_orphaned_cdn_media_assets( $this->normalize_project_assets_payload( $response['data'] ?? [] ) )
			: [];
		?>
		<div class="wrap">
			<?php $this->render_flash(); ?>
			<?php $this->render_active_sync_banner(); ?>
			<h1><?php esc_html_e( 'Restore assets from CDN', 'smooth-cdn-connector' ); ?></h1>
			<div class="card" style="max-width:unset;">
			<p><?php esc_html_e( 'Assets listed here still exist in Smooth Bundle but no longer have a matching WordPress Media Library item.', 'smooth-cdn-connector' ); ?></p>
			<?php if ( empty( $response['success'] ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( (string) ( $response['message'] ?? __( 'Could not fetch project assets from Smooth Bundle.', 'smooth-cdn-connector' ) ) ); ?></p></div>
			<?php elseif ( empty( $assets ) ) : ?>
				<p><?php esc_html_e( 'No restorable CDN assets found.', 'smooth-cdn-connector' ); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th style="width:64px;"><?php esc_html_e( 'Thumbnail', 'smooth-cdn-connector' ); ?></th>
							<th><?php esc_html_e( 'File', 'smooth-cdn-connector' ); ?></th>
							<th><?php esc_html_e( 'Path', 'smooth-cdn-connector' ); ?></th>
							<th><?php esc_html_e( 'Action', 'smooth-cdn-connector' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $assets as $asset ) : ?>
							<tr>
								<td><?php echo $this->render_restore_asset_thumbnail( $asset ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Helper returns escaped thumbnail markup. ?></td>
								<td><?php echo esc_html( (string) ( $asset['fileName'] ?? '' ) ); ?></td>
								<td><?php echo esc_html( (string) ( $asset['path'] ?? '' ) ); ?></td>
								<td>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
										<?php wp_nonce_field( 'smoothcc_restore_cdn_asset_action', 'smoothcc_nonce' ); ?>
										<input type="hidden" name="action" value="smoothcc_restore_cdn_asset">
										<input type="hidden" name="asset_id" value="<?php echo esc_attr( (string) ( $asset['id'] ?? '' ) ); ?>">
										<?php submit_button( __( 'Restore', 'smooth-cdn-connector' ), 'secondary', '', false ); ?>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
			</div>
		</div>
		<?php
	}

	public function render_accesses_page(): void {
		if ( ! $this->settings->is_connected() ) {
			$this->flash( 'error', __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ) );
			wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--settings' ) );
			exit;
		}

		$accesses_response = $this->client->get_project_accesses();
		$list_table        = new Accesses_List_Table(
			[
				'page_query_arg' => 'paged_accesses',
				'page_slug'      => 'smooth-cdn-connector--accesses',
				'per_page'       => 20,
			]
		);
		$list_table->set_items( $this->extract_project_access_rows( $accesses_response ) );
		$list_table->prepare_items();
		?>
		<div class="wrap">
			<?php $this->render_flash(); ?>
			<?php $this->render_active_sync_banner(); ?>
			<h1><?php esc_html_e( 'Accesses', 'smooth-cdn-connector' ); ?></h1>

			<div class="card" style="max-width:unset;">
			<?php if ( empty( $accesses_response['success'] ) ) : ?>
				<div class="notice notice-error inline">
					<p><?php echo esc_html( (string) ( $accesses_response['message'] ?? __( 'Could not load project accesses.', 'smooth-cdn-connector' ) ) ); ?></p>
				</div>
			<?php endif; ?>

			<?php $list_table->display(); ?>

			<p style="margin-top:16px;">
				<a href="<?php echo esc_url( $this->admin_page_url( 'smooth-cdn-connector--grant-access' ) ); ?>" class="button button-primary"><?php esc_html_e( 'Grant access', 'smooth-cdn-connector' ); ?></a>
			</p>
			</div>
		</div>
		<?php
	}

	public function render_collaborators_page(): void {
		if ( ! $this->settings->is_connected() ) {
			$this->flash( 'error', __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ) );
			wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--settings' ) );
			exit;
		}

		$collaborators_response = $this->client->get_project_collaborators();
		$collaborators          = $this->extract_project_collaborator_rows( $collaborators_response );
		$action                 = $this->read_request_key_param( 'smoothcc_action' );
		$collaborator_id        = $this->read_request_text_param( 'collaborator_id' );
		$editing_collaborator   = 'edit' === $action ? $this->find_collaborator_row( $collaborators, $collaborator_id ) : null;
		$show_form              = 'new' === $action || is_array( $editing_collaborator );

		if ( 'edit' === $action && ! is_array( $editing_collaborator ) ) {
			$this->flash( 'error', __( 'Collaborator not found.', 'smooth-cdn-connector' ) );
			wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--collaborators' ) );
			exit;
		}

		$list_table = new Collaborators_List_Table(
			[
				'page_query_arg' => 'paged_collaborators',
				'page_slug'      => 'smooth-cdn-connector--collaborators',
				'per_page'       => 20,
			]
		);
		$list_table->set_items( $collaborators );
		$list_table->prepare_items();
		?>
		<div class="wrap">
			<?php $this->render_flash(); ?>
			<?php $this->render_active_sync_banner(); ?>
			<h1><?php esc_html_e( 'Collaborators', 'smooth-cdn-connector' ); ?></h1>

			<div class="card" style="max-width:unset;">
			<?php if ( empty( $collaborators_response['success'] ) ) : ?>
				<div class="notice notice-error inline">
					<p><?php echo esc_html( (string) ( $collaborators_response['message'] ?? __( 'Could not load project collaborators.', 'smooth-cdn-connector' ) ) ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $show_form ) : ?>
				<?php $this->render_collaborator_form( $editing_collaborator ); ?>
			<?php else : ?>
				<?php $list_table->display(); ?>
				<p style="margin-top:16px;">
					<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'smooth-cdn-connector--collaborators', 'smoothcc_action' => 'new' ], admin_url( 'admin.php' ) ) ); ?>" class="button button-primary"><?php esc_html_e( 'Add collaborator', 'smooth-cdn-connector' ); ?></a>
				</p>
			<?php endif; ?>
			</div>
		</div>
		<?php
	}

	public function render_grant_access_page(): void {
		if ( ! $this->settings->is_connected() ) {
			$this->flash( 'error', __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ) );
			wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--settings' ) );
			exit;
		}

		$asset_options = $this->get_grant_access_asset_options();
		$form_values   = [
			'email'      => '',
			'assets'     => [],
			'expires_at' => '',
		];
		?>
		<div class="wrap">
			<?php $this->render_flash(); ?>
			<?php $this->render_active_sync_banner(); ?>
			<h1><?php esc_html_e( 'Grant access', 'smooth-cdn-connector' ); ?></h1>
			<div class="card" style="max-width:unset;">
			<?php if ( empty( $asset_options ) ) : ?>
				<div class="notice notice-warning inline">
					<p><?php esc_html_e( 'You have no protected assets in this project to assign access to', 'smooth-cdn-connector' ); ?></p>
				</div>
			<?php else : ?>
				<p><?php esc_html_e( 'Grant access to selected protected assets for a specific email address.', 'smooth-cdn-connector' ); ?></p>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'smoothcc_grant_access_action', 'smoothcc_nonce' ); ?>
					<input type="hidden" name="action" value="smoothcc_grant_access">
					<input type="hidden" name="return_page" value="smooth-cdn-connector--grant-access">

					<table class="form-table" role="presentation">
						<tbody>
						<tr>
							<th scope="row"><label for="smoothcc-grant-access-email"><?php esc_html_e( 'Email', 'smooth-cdn-connector' ); ?></label></th>
							<td>
								<input type="email" id="smoothcc-grant-access-email" name="email" class="regular-text" value="<?php echo esc_attr( $form_values['email'] ); ?>" required>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="smoothcc-grant-access-assets"><?php esc_html_e( 'Assets', 'smooth-cdn-connector' ); ?></label></th>
							<td>
								<select id="smoothcc-grant-access-assets" name="assets[]" multiple size="<?php echo esc_attr( (string) min( 10, max( 3, count( $asset_options ) ) ) ); ?>" style="width: auto; max-width: none;">
									<?php foreach ( $asset_options as $asset_value => $asset_label ) : ?>
										<option value="<?php echo esc_attr( $asset_value ); ?>" <?php selected( in_array( $asset_value, $form_values['assets'], true ) ); ?>><?php echo esc_html( $asset_label ); ?></option>
									<?php endforeach; ?>
								</select>
								<p class="description"><?php esc_html_e( 'Leave this empty to grant access to all protected assets in the project.', 'smooth-cdn-connector' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="smoothcc-grant-access-expiration"><?php esc_html_e( 'Expires at', 'smooth-cdn-connector' ); ?></label></th>
							<td>
								<input type="datetime-local" id="smoothcc-grant-access-expiration" name="expires_at" value="<?php echo esc_attr( $form_values['expires_at'] ); ?>">
								<p class="description"><?php esc_html_e( 'Leave empty to grant access without expiration.', 'smooth-cdn-connector' ); ?></p>
							</td>
						</tr>
						</tbody>
					</table>

					<?php submit_button( __( 'Grant access', 'smooth-cdn-connector' ) ); ?>
				</form>
			<?php endif; ?>
			</div>
		</div>
		<?php
	}

	public function render_sync_progress_page(): void {
		$sync_token = $this->read_request_key_param( 'sync_token' );
		$state      = $this->get_sync_progress_state( $sync_token );

		if ( ! is_array( $state ) ) {
			?>
			<div class="wrap">
				<h1><?php esc_html_e( 'Sync progress', 'smooth-cdn-connector' ); ?></h1>
				<div class="notice notice-error"><p><?php esc_html_e( 'Sync session not found or expired. Start sync again.', 'smooth-cdn-connector' ); ?></p></div>
			</div>
			<?php
				return;
			}
			$total     = isset( $state['total'] ) ? max( 0, (int) $state['total'] ) : count( (array) ( $state['remaining_ids'] ?? [] ) );
			$processed = isset( $state['processed'] ) ? max( 0, (int) $state['processed'] ) : 0;
			$synced    = isset( $state['synced'] ) ? max( 0, (int) $state['synced'] ) : 0;
			$downloaded = isset( $state['downloaded'] ) ? max( 0, (int) $state['downloaded'] ) : 0;
			$failed    = isset( $state['failed'] ) ? max( 0, (int) $state['failed'] ) : 0;
			$skipped   = isset( $state['skipped'] ) ? max( 0, (int) $state['skipped'] ) : 0;
			$errors    = isset( $state['errors'] ) && is_array( $state['errors'] ) ? $state['errors'] : [];
			$remaining = max( 0, $total - $processed );
			$progress  = $total > 0 ? min( 100, (int) floor( ( $processed / $total ) * 100 ) ) : 0;
			?>
			<div class="wrap">
				<h1><?php esc_html_e( 'Sync progress', 'smooth-cdn-connector' ); ?></h1>
				<div class="card" style="max-width:unset;">
				<p><?php esc_html_e( 'Smooth CDN Connector is syncing enabled assets.', 'smooth-cdn-connector' ); ?></p>
				<div id="smoothcc-sync-progress-root" data-sync-token="<?php echo esc_attr( $sync_token ); ?>" data-status="<?php echo esc_attr( (string) ( $state['status'] ?? 'pending' ) ); ?>" data-media-url="<?php echo esc_url( $this->admin_page_url( 'smooth-cdn-connector--assets' ) ); ?>">
					<p id="smoothcc-sync-status"><?php esc_html_e( 'Starting sync...', 'smooth-cdn-connector' ); ?></p>
					<div style="max-width:720px; width:100%; background:#f0f0f1; border:1px solid #dcdcde; border-radius:4px; overflow:hidden;">
						<div id="smoothcc-sync-progress-bar" style="height:22px; width:<?php echo esc_attr( (string) $progress ); ?>%; background:#2271b1; transition:width .25s ease;"></div>
					</div>
					<p style="margin-top:8px;">
						<strong id="smoothcc-sync-progress-text"><?php echo esc_html( sprintf( '%d%% (%d/%d)', $progress, $processed, $total ) ); ?></strong>
					</p>
					<table class="widefat striped" style="max-width:720px;">
						<tbody>
						<tr><td><strong><?php esc_html_e( 'Remaining', 'smooth-cdn-connector' ); ?></strong></td><td id="smoothcc-sync-remaining"><?php echo esc_html( (string) $remaining ); ?></td></tr>
						<tr><td><strong><?php esc_html_e( 'Processed', 'smooth-cdn-connector' ); ?></strong></td><td id="smoothcc-sync-processed"><?php echo esc_html( (string) $processed ); ?></td></tr>
						<tr><td><strong><?php esc_html_e( 'Uploaded files', 'smooth-cdn-connector' ); ?></strong></td><td id="smoothcc-sync-synced"><?php echo esc_html( (string) $synced ); ?></td></tr>
						<tr><td><strong><?php esc_html_e( 'Downloaded files', 'smooth-cdn-connector' ); ?></strong></td><td id="smoothcc-sync-downloaded"><?php echo esc_html( (string) $downloaded ); ?></td></tr>
						<tr><td><strong><?php esc_html_e( 'Failed', 'smooth-cdn-connector' ); ?></strong></td><td id="smoothcc-sync-failed"><?php echo esc_html( (string) $failed ); ?></td></tr>
						<tr><td><strong><?php esc_html_e( 'Skipped', 'smooth-cdn-connector' ); ?></strong></td><td id="smoothcc-sync-skipped"><?php echo esc_html( (string) $skipped ); ?></td></tr>
						</tbody>
					</table>
					<div id="smoothcc-sync-errors"<?php echo empty( $errors ) ? ' hidden' : ''; ?> style="margin-top:16px; max-width:720px;">
						<h3><?php esc_html_e( 'Sync errors', 'smooth-cdn-connector' ); ?></h3>
						<ul id="smoothcc-sync-error-list">
							<?php foreach ( $errors as $message ) : ?>
								<li><?php echo esc_html( (string) $message ); ?></li>
							<?php endforeach; ?>
						</ul>
				</div>
			</div>
			</div>
		</div>
		<?php
	}

	public function render_purge_progress_page(): void {
		$purge_token = $this->read_request_key_param( 'purge_token' );
		$state       = $this->get_purge_progress_state( $purge_token );

		if ( ! is_array( $state ) ) {
			?>
			<div class="wrap">
				<h1><?php esc_html_e( 'Purge progress', 'smooth-cdn-connector' ); ?></h1>
				<div class="notice notice-error"><p><?php esc_html_e( 'Purge session not found or expired. Start purge again.', 'smooth-cdn-connector' ); ?></p></div>
			</div>
			<?php
				return;
			}
			$total     = isset( $state['total'] ) ? max( 0, (int) $state['total'] ) : count( (array) ( $state['remaining_ids'] ?? [] ) );
			$processed = isset( $state['processed'] ) ? max( 0, (int) $state['processed'] ) : 0;
			$deleted   = isset( $state['deleted'] ) ? max( 0, (int) $state['deleted'] ) : 0;
			$disabled  = isset( $state['disabled'] ) ? max( 0, (int) $state['disabled'] ) : 0;
			$failed    = isset( $state['failed'] ) ? max( 0, (int) $state['failed'] ) : 0;
			$errors    = isset( $state['errors'] ) && is_array( $state['errors'] ) ? $state['errors'] : [];
			$remaining = max( 0, $total - $processed );
			$progress  = $total > 0 ? min( 100, (int) floor( ( $processed / $total ) * 100 ) ) : 0;
			?>
			<div class="wrap">
				<h1><?php esc_html_e( 'Purge progress', 'smooth-cdn-connector' ); ?></h1>
				<div class="card" style="max-width:unset;">
				<p><?php esc_html_e( 'Purge runs in chunks. It removes assets from Smooth Bundle and disables all local assets while keeping your connection and project settings.', 'smooth-cdn-connector' ); ?></p>
				<div id="smoothcc-purge-progress-root" data-purge-token="<?php echo esc_attr( $purge_token ); ?>" data-settings-url="<?php echo esc_url( $this->admin_page_url( 'smooth-cdn-connector--settings' ) ); ?>">
					<p id="smoothcc-purge-status"><?php esc_html_e( 'Starting purge...', 'smooth-cdn-connector' ); ?></p>
					<div style="max-width:720px; width:100%; background:#f0f0f1; border:1px solid #dcdcde; border-radius:4px; overflow:hidden;">
						<div id="smoothcc-purge-progress-bar" style="height:22px; width:<?php echo esc_attr( (string) $progress ); ?>%; background:#b32d2e; transition:width .25s ease;"></div>
					</div>
					<p style="margin-top:8px;">
						<strong id="smoothcc-purge-progress-text"><?php echo esc_html( sprintf( '%d%% (%d/%d)', $progress, $processed, $total ) ); ?></strong>
					</p>
					<table class="widefat striped" style="max-width:720px;">
						<tbody>
						<tr><td><strong><?php esc_html_e( 'Remaining', 'smooth-cdn-connector' ); ?></strong></td><td id="smoothcc-purge-remaining"><?php echo esc_html( (string) $remaining ); ?></td></tr>
						<tr><td><strong><?php esc_html_e( 'Deleted in CDN', 'smooth-cdn-connector' ); ?></strong></td><td id="smoothcc-purge-deleted"><?php echo esc_html( (string) $deleted ); ?></td></tr>
						<tr><td><strong><?php esc_html_e( 'Cleared locally', 'smooth-cdn-connector' ); ?></strong></td><td id="smoothcc-purge-disabled"><?php echo esc_html( (string) $disabled ); ?></td></tr>
						<tr><td><strong><?php esc_html_e( 'Failed', 'smooth-cdn-connector' ); ?></strong></td><td id="smoothcc-purge-failed"><?php echo esc_html( (string) $failed ); ?></td></tr>
						</tbody>
					</table>
					<div id="smoothcc-purge-errors"<?php echo empty( $errors ) ? ' hidden' : ''; ?> style="margin-top:16px; max-width:720px;">
						<h3><?php esc_html_e( 'Purge errors', 'smooth-cdn-connector' ); ?></h3>
						<ul id="smoothcc-purge-error-list">
							<?php foreach ( $errors as $message ) : ?>
								<li><?php echo esc_html( (string) $message ); ?></li>
							<?php endforeach; ?>
						</ul>
				</div>
			</div>
			</div>
		</div>
		<?php
	}

	public function render_unsync_progress_page(): void {
		$unsync_token = $this->read_request_key_param( 'unsync_token' );
		$state        = $this->get_unsync_progress_state( $unsync_token );

		if ( ! is_array( $state ) ) {
			?>
			<div class="wrap">
				<h1><?php esc_html_e( 'Unsync progress', 'smooth-cdn-connector' ); ?></h1>
				<div class="notice notice-error"><p><?php esc_html_e( 'Unsync session not found or expired. Start unsync again.', 'smooth-cdn-connector' ); ?></p></div>
			</div>
			<?php
			return;
		}

		$total     = isset( $state['total'] ) ? max( 0, (int) $state['total'] ) : count( (array) ( $state['remaining_ids'] ?? [] ) );
		$processed = isset( $state['processed'] ) ? max( 0, (int) $state['processed'] ) : 0;
		$deleted   = isset( $state['deleted'] ) ? max( 0, (int) $state['deleted'] ) : 0;
		$failed    = isset( $state['failed'] ) ? max( 0, (int) $state['failed'] ) : 0;
		$errors    = isset( $state['errors'] ) && is_array( $state['errors'] ) ? $state['errors'] : [];
		$remaining = max( 0, $total - $processed );
		$progress  = $total > 0 ? min( 100, (int) floor( ( $processed / $total ) * 100 ) ) : 0;
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Unsync progress', 'smooth-cdn-connector' ); ?></h1>
			<div class="card" style="max-width:unset;">
			<p><?php esc_html_e( 'Unsync removes selected assets from Smooth Bundle in chunks and only then disables them locally.', 'smooth-cdn-connector' ); ?></p>
			<div id="smoothcc-unsync-progress-root" data-unsync-token="<?php echo esc_attr( $unsync_token ); ?>" data-assets-url="<?php echo esc_url( $this->admin_page_url( 'smooth-cdn-connector--assets' ) ); ?>">
				<p id="smoothcc-unsync-status"><?php esc_html_e( 'Starting unsync...', 'smooth-cdn-connector' ); ?></p>
				<div style="max-width:720px; width:100%; background:#f0f0f1; border:1px solid #dcdcde; border-radius:4px; overflow:hidden;">
					<div id="smoothcc-unsync-progress-bar" style="height:22px; min-width:2px; width:<?php echo esc_attr( (string) $progress ); ?>%; background:#dba617; transition:width .25s ease;"></div>
				</div>
				<p style="margin-top:8px;">
					<strong id="smoothcc-unsync-progress-text"><?php echo esc_html( sprintf( '%d%% (%d/%d)', $progress, $processed, $total ) ); ?></strong>
				</p>
				<table class="widefat striped" style="max-width:720px;">
					<tbody>
					<tr><td><strong><?php esc_html_e( 'Remaining', 'smooth-cdn-connector' ); ?></strong></td><td id="smoothcc-unsync-remaining"><?php echo esc_html( (string) $remaining ); ?></td></tr>
					<tr><td><strong><?php esc_html_e( 'Deleted in CDN', 'smooth-cdn-connector' ); ?></strong></td><td id="smoothcc-unsync-deleted"><?php echo esc_html( (string) $deleted ); ?></td></tr>
					<tr><td><strong><?php esc_html_e( 'Failed', 'smooth-cdn-connector' ); ?></strong></td><td id="smoothcc-unsync-failed"><?php echo esc_html( (string) $failed ); ?></td></tr>
					</tbody>
				</table>
				<div id="smoothcc-unsync-errors"<?php echo empty( $errors ) ? ' hidden' : ''; ?> style="margin-top:16px; max-width:720px;">
					<h3><?php esc_html_e( 'Unsync errors', 'smooth-cdn-connector' ); ?></h3>
					<ul id="smoothcc-unsync-error-list">
						<?php foreach ( $errors as $message ) : ?>
							<li><?php echo esc_html( (string) $message ); ?></li>
						<?php endforeach; ?>
					</ul>
				</div>
			</div>
			</div>
		</div>
		<?php
	}

	public function render_restore_progress_page(): void {
		$restore_token = $this->read_request_key_param( 'restore_token' );
		$state         = $this->get_restore_progress_state( $restore_token );

		if ( ! is_array( $state ) ) {
			?>
			<div class="wrap">
				<h1><?php esc_html_e( 'Restore progress', 'smooth-cdn-connector' ); ?></h1>
				<div class="notice notice-error"><p><?php esc_html_e( 'Restore session not found or expired. Start restore again.', 'smooth-cdn-connector' ); ?></p></div>
			</div>
			<?php
			return;
		}

		$total     = isset( $state['total'] ) ? max( 0, (int) $state['total'] ) : count( (array) ( $state['remaining_ids'] ?? [] ) );
		$processed = isset( $state['processed'] ) ? max( 0, (int) $state['processed'] ) : 0;
		$restored  = isset( $state['restored'] ) ? max( 0, (int) $state['restored'] ) : 0;
		$failed    = isset( $state['failed'] ) ? max( 0, (int) $state['failed'] ) : 0;
		$errors    = isset( $state['errors'] ) && is_array( $state['errors'] ) ? $state['errors'] : [];
		$remaining = max( 0, $total - $processed );
		$progress  = $total > 0 ? min( 100, (int) floor( ( $processed / $total ) * 100 ) ) : 0;
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Restore progress', 'smooth-cdn-connector' ); ?></h1>
			<div class="card" style="max-width:unset;">
			<p><?php esc_html_e( 'Offloaded media files are being restored from Smooth Bundle in chunks. Keep this page open until it finishes.', 'smooth-cdn-connector' ); ?></p>
			<div id="smoothcc-restore-progress-root" data-restore-token="<?php echo esc_attr( $restore_token ); ?>" data-settings-url="<?php echo esc_url( $this->admin_page_url( 'smooth-cdn-connector--settings' ) ); ?>">
				<p id="smoothcc-restore-status"><?php esc_html_e( 'Starting restore...', 'smooth-cdn-connector' ); ?></p>
				<div style="max-width:720px; width:100%; background:#f0f0f1; border:1px solid #dcdcde; border-radius:4px; overflow:hidden;">
					<div id="smoothcc-restore-progress-bar" style="height:22px; width:<?php echo esc_attr( (string) $progress ); ?>%; background:#2271b1; transition:width .25s ease;"></div>
				</div>
				<p style="margin-top:8px;">
					<strong id="smoothcc-restore-progress-text"><?php echo esc_html( sprintf( '%d%% (%d/%d)', $progress, $processed, $total ) ); ?></strong>
				</p>
				<table class="widefat striped" style="max-width:720px;">
					<tbody>
					<tr><td><strong><?php esc_html_e( 'Remaining', 'smooth-cdn-connector' ); ?></strong></td><td id="smoothcc-restore-remaining"><?php echo esc_html( (string) $remaining ); ?></td></tr>
					<tr><td><strong><?php esc_html_e( 'Processed', 'smooth-cdn-connector' ); ?></strong></td><td id="smoothcc-restore-processed"><?php echo esc_html( (string) $processed ); ?></td></tr>
					<tr><td><strong><?php esc_html_e( 'Restored files', 'smooth-cdn-connector' ); ?></strong></td><td id="smoothcc-restore-restored"><?php echo esc_html( (string) $restored ); ?></td></tr>
					<tr><td><strong><?php esc_html_e( 'Failed', 'smooth-cdn-connector' ); ?></strong></td><td id="smoothcc-restore-failed"><?php echo esc_html( (string) $failed ); ?></td></tr>
					</tbody>
				</table>
				<div id="smoothcc-restore-errors"<?php echo empty( $errors ) ? ' hidden' : ''; ?> style="margin-top:16px; max-width:720px;">
					<h3><?php esc_html_e( 'Restore errors', 'smooth-cdn-connector' ); ?></h3>
					<ul id="smoothcc-restore-error-list">
						<?php foreach ( $errors as $message ) : ?>
							<li><?php echo esc_html( (string) $message ); ?></li>
						<?php endforeach; ?>
					</ul>
				</div>
			</div>
			</div>
		</div>
		<?php
	}

	private function render_connection_overview_card( array $options, string $return_page ): void {
		?>
		<div class="card" style="max-width:unset;">
			<div style="display:flex; justify-content:space-between; align-items:center; gap:12px; margin-bottom:8px;">
				<h2 style="margin:0;"><?php esc_html_e( 'Connection Overview', 'smooth-cdn-connector' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0;">
					<?php wp_nonce_field( 'smoothcc_refresh_account_status_action', 'smoothcc_nonce' ); ?>
					<input type="hidden" name="action" value="smoothcc_refresh_account_status">
					<input type="hidden" name="return_page" value="<?php echo esc_attr( $return_page ); ?>">
					<?php submit_button( __( 'Refresh', 'smooth-cdn-connector' ), 'secondary small', '', false ); ?>
				</form>
			</div>
			<?php $this->render_connection_summary_table( $options ); ?>
		</div>
		<?php
	}

	private function render_connection_summary_table( array $options ): void {
		$is_connected       = $this->settings->is_connected();
		$user_plan          = trim( (string) ( $options['user_plan'] ?? '' ) );
		$account_storage    = trim( (string) ( $options['account_storage'] ?? '' ) );
		$connected_user_email   = trim( (string) ( $options['user_email'] ?? '' ) );
		$connected_project_name = trim( (string) ( $options['project_name'] ?? '' ) );
		$status_payload     = [];
		$usage              = [];
		$requests_display   = '-';
		$bandwidth_display  = '-';
		$storage_display    = '-';

		if ( $is_connected ) {
			$status_response = $this->client->get_cached_status_payload();
			if ( ! empty( $status_response['success'] ) && isset( $status_response['data'] ) && is_array( $status_response['data'] ) ) {
				$status_payload = $status_response['data'];
			}

			if ( '' === $connected_project_name ) {
				$project_response = $this->client->refresh_project_metadata();
				if ( ! empty( $project_response['success'] ) && isset( $project_response['data'] ) && is_array( $project_response['data'] ) ) {
					$connected_project_name = $this->extract_project_name_value( $project_response['data'] );
				}
			}
		}

		if ( isset( $status_payload['usage'] ) && is_array( $status_payload['usage'] ) ) {
			$usage = $status_payload['usage'];
		}

		$status_user_plan = $this->extract_user_plan_value( $status_payload );
		if ( '' !== $status_user_plan ) {
			$user_plan = $status_user_plan;
		}

		$status_user_email = $this->extract_user_email_value( $status_payload );
		if ( '' !== $status_user_email ) {
			$connected_user_email = $status_user_email;
		}

		$status_project_name = $this->extract_project_name_value( $status_payload );
		if ( '' !== $status_project_name ) {
			$connected_project_name = $status_project_name;
		}

		$status_account_storage = $this->extract_account_storage_value( $status_payload );
		if ( '' !== $status_account_storage ) {
			$account_storage = $status_account_storage;
		}

		$requests_display       = $this->format_usage_metric( $usage['requests'] ?? null, $usage['maxRequests'] ?? null, false );
		$bandwidth_display      = $this->format_usage_metric( $usage['bandwidth'] ?? null, $usage['maxBandwidth'] ?? null, true );
		$used_account_storage   = $this->extract_used_account_storage_value( $status_payload );
		$storage_display        = $this->format_usage_metric( $used_account_storage, $account_storage, true );
		if ( '-' === $storage_display && '' !== $account_storage ) {
			$storage_display = is_numeric( $account_storage ) ? $this->format_bytes_short( (float) $account_storage ) : $account_storage;
		}
		$storage_usage_percent  = $this->calculate_account_storage_usage_percent( $status_payload );
		$storage_is_over_limit  = null !== $storage_usage_percent && $storage_usage_percent > 100;
		$plan_label             = $this->map_user_plan_label( $user_plan );
		?>
		<div role="region" aria-label="<?php esc_attr_e( 'Connection summary', 'smooth-cdn-connector' ); ?>" tabindex="0" style="max-width:100%; overflow-x:auto;">
		<table class="widefat striped" style="min-width:480px;">
			<tbody>
			<tr>
				<td><strong><?php esc_html_e( 'Status', 'smooth-cdn-connector' ); ?></strong></td>
				<td>
					<?php
					echo esc_html(
						$is_connected
							? ( '' !== $connected_user_email
								? sprintf(
									/* translators: %s: connected user email */
									__( 'Connected (%s)', 'smooth-cdn-connector' ),
									$connected_user_email
								)
								: __( 'Connected', 'smooth-cdn-connector' ) )
							: __( 'Not connected', 'smooth-cdn-connector' )
					);
					?>
				</td>
			</tr>
			<?php if ( $is_connected ) : ?>
				<tr>
					<td><strong><?php esc_html_e( 'Connected project', 'smooth-cdn-connector' ); ?></strong></td>
					<td><?php echo esc_html( '' !== $connected_project_name ? $connected_project_name : '-' ); ?></td>
				</tr>
				<tr>
					<td><strong><?php esc_html_e( 'User plan', 'smooth-cdn-connector' ); ?></strong></td>
					<td><?php echo esc_html( '' !== $plan_label ? $plan_label : '-' ); ?></td>
				</tr>
				<tr>
					<td><strong><?php esc_html_e( 'Used requests', 'smooth-cdn-connector' ); ?></strong></td>
					<td><?php echo esc_html( $requests_display ); ?></td>
				</tr>
				<tr>
					<td><strong><?php esc_html_e( 'Used bandwidth', 'smooth-cdn-connector' ); ?></strong></td>
					<td><?php echo esc_html( $bandwidth_display ); ?></td>
				</tr>
				<tr>
					<td><strong><?php esc_html_e( 'Account storage', 'smooth-cdn-connector' ); ?></strong></td>
					<td>
						<?php if ( $storage_is_over_limit ) : ?>
							<strong style="color:#d63638;"><?php echo esc_html( $storage_display ); ?></strong>
						<?php else : ?>
							<?php echo esc_html( $storage_display ); ?>
						<?php endif; ?>
					</td>
				</tr>
			<?php endif; ?>
			</tbody>
		</table>
		</div>
		<p class="description" style="margin-top:12px;">
			<?php esc_html_e( 'Quota for requests, bandwidth, and account storage depends on your selected Smooth Bundle plan.', 'smooth-cdn-connector' ); ?>
			<a href="https://smoothbundle.com/cdn-connector#plan-comparison" target="_blank" rel="noopener noreferrer">
				<?php esc_html_e( 'More info and plan details', 'smooth-cdn-connector' ); ?>
			</a>
		</p>
		<?php
	}

	private function get_connection_status_payload(): array {
		if ( ! $this->settings->is_connected() ) {
			return [];
		}

		$status_response = $this->client->get_cached_status_payload();
		if ( empty( $status_response['success'] ) || ! isset( $status_response['data'] ) || ! is_array( $status_response['data'] ) ) {
			return [];
		}

		return $status_response['data'];
	}

	private function calculate_account_storage_usage_percent( array $status_payload ): ?float {
		$used_storage  = $this->extract_used_account_storage_value( $status_payload );
		$total_storage = $this->extract_account_storage_value( $status_payload );

		if ( '' === $used_storage || '' === $total_storage || ! is_numeric( $used_storage ) || ! is_numeric( $total_storage ) ) {
			return null;
		}

		$total_storage = (float) $total_storage;
		if ( $total_storage <= 0 ) {
			return null;
		}

		return ( (float) $used_storage / $total_storage ) * 100;
	}

	private function is_guest_account( array $options, array $status_payload = [] ): bool {
		$status_user_plan = $this->extract_user_plan_value( $status_payload );
		if ( '' !== $status_user_plan ) {
			return -1 === $this->normalize_user_plan_value( $status_user_plan );
		}

		$stored_user_plan = trim( (string) ( $options['user_plan'] ?? '' ) );
		if ( '' !== $stored_user_plan ) {
			return -1 === $this->normalize_user_plan_value( $stored_user_plan );
		}

		return 'guest' === sanitize_key( (string) ( $options['connection_mode'] ?? '' ) );
	}

	private function extract_daily_asset_usage_rows( array $usage_response ): array {
		$payload = isset( $usage_response['data'] ) && is_array( $usage_response['data'] ) ? $usage_response['data'] : [];
		$rows    = [];

		if ( isset( $payload['data'] ) && is_array( $payload['data'] ) ) {
			$rows = $payload['data'];
		} elseif ( isset( $payload['rows'] ) && is_array( $payload['rows'] ) ) {
			$rows = $payload['rows'];
		} elseif ( $this->is_list_array( $payload ) ) {
			$rows = $payload;
		}

		return array_values(
			array_filter(
				$rows,
				static function ( $row ): bool {
					return is_array( $row );
				}
			)
		);
	}

	private function build_unused_assets_rows( array $usage_response ): array {
		$usage_rows        = $this->extract_daily_asset_usage_rows( $usage_response );
		$usage_by_asset    = [];
		$unused_assets     = [];

		foreach ( $usage_rows as $usage_row ) {
			$asset_id = trim( (string) ( $usage_row['assetId'] ?? $usage_row['asset_id'] ?? '' ) );
			if ( '' === $asset_id ) {
				continue;
			}

			if ( ! isset( $usage_by_asset[ $asset_id ] ) || ! is_array( $usage_by_asset[ $asset_id ] ) ) {
				$usage_by_asset[ $asset_id ] = [];
			}

			$usage_by_asset[ $asset_id ][] = $usage_row;
		}

		foreach ( $this->repository->all() as $item ) {
			if ( ! is_array( $item ) || ! $this->is_unused_assets_item_synced( $item ) ) {
				continue;
			}

			$item_asset_ids = $this->get_unused_assets_item_asset_ids( $item );
			if ( empty( $item_asset_ids ) ) {
				continue;
			}

			if ( $this->unused_assets_item_has_usage( $item_asset_ids, $usage_by_asset ) ) {
				continue;
			}

			$primary_asset_id = (string) $item_asset_ids[0];
			$unused_assets[] = [
				'assetId'          => $primary_asset_id,
				'asset'            => $this->resolve_unused_assets_item_label( $item ),
				'updatedAt'        => '',
				'date'             => '',
				'has_usage_record' => false,
			];
		}

		return $unused_assets;
	}

	private function unused_assets_item_has_usage( array $asset_ids, array $usage_by_asset ): bool {
		foreach ( $asset_ids as $asset_id ) {
			$asset_id = trim( (string) $asset_id );
			if ( '' !== $asset_id && ! empty( $usage_by_asset[ $asset_id ] ) ) {
				return true;
			}
		}

		return false;
	}

	private function is_unused_assets_item_synced( array $item ): bool {
		$asset_id         = trim( (string) ( $item['asset_id'] ?? '' ) );
		$sync_status      = sanitize_key( (string) ( $item['sync_status'] ?? '' ) );
		$uploaded_targets = isset( $item['uploaded_targets'] ) && is_array( $item['uploaded_targets'] ) ? $item['uploaded_targets'] : [];
		$public_url       = trim( (string) ( $item['public_url'] ?? '' ) );
		$last_synced_at   = trim( (string) ( $item['last_synced_at'] ?? '' ) );

		if ( '' !== $sync_status ) {
			return 'uploaded' === $sync_status;
		}

		return '' !== $asset_id || '' !== $public_url || '' !== $last_synced_at || ! empty( $uploaded_targets );
	}

	private function get_unused_assets_item_asset_ids( array $item ): array {
		$asset_ids   = [];
		$primary_id  = trim( (string) ( $item['asset_id'] ?? '' ) );
		$targets     = isset( $item['uploaded_targets'] ) && is_array( $item['uploaded_targets'] ) ? $item['uploaded_targets'] : [];

		if ( '' !== $primary_id ) {
			$asset_ids[] = $primary_id;
		}

		foreach ( $targets as $target ) {
			if ( ! is_array( $target ) ) {
				continue;
			}

			$target_asset_id = trim( (string) ( $target['asset_id'] ?? '' ) );
			if ( '' !== $target_asset_id ) {
				$asset_ids[] = $target_asset_id;
			}
		}

		return array_values( array_unique( array_filter( $asset_ids ) ) );
	}

	private function resolve_unused_assets_usage_row_for_item( array $asset_ids, array $usage_by_asset ): array {
		$matched_rows = [];

		foreach ( $asset_ids as $asset_id ) {
			if ( ! isset( $usage_by_asset[ $asset_id ] ) || ! is_array( $usage_by_asset[ $asset_id ] ) ) {
				continue;
			}

			foreach ( $usage_by_asset[ $asset_id ] as $usage_row ) {
				if ( is_array( $usage_row ) ) {
					$matched_rows[] = $usage_row;
				}
			}
		}

		if ( empty( $matched_rows ) ) {
			return [];
		}

		usort(
			$matched_rows,
			function ( array $left, array $right ): int {
				$left_updated_at  = $this->parse_datetime_timestamp( (string) ( $left['updatedAt'] ?? $left['updated_at'] ?? '' ), 'auto' );
				$right_updated_at = $this->parse_datetime_timestamp( (string) ( $right['updatedAt'] ?? $right['updated_at'] ?? '' ), 'auto' );

				return $right_updated_at <=> $left_updated_at;
			}
		);

		return $matched_rows[0];
	}

	private function resolve_unused_assets_item_label( array $item ): string {
		$candidates = [
			$item['title'] ?? '',
			$item['relative_path'] ?? '',
			$item['upload_filename'] ?? '',
			$item['asset_id'] ?? '',
		];

		foreach ( $candidates as $candidate ) {
			$value = trim( is_scalar( $candidate ) ? (string) $candidate : '' );
			if ( '' !== $value ) {
				return $value;
			}
		}

		return __( 'Unknown asset', 'smooth-cdn-connector' );
	}

	private function get_unused_assets_usage_retention_label( string $plan ): string {
		switch ( strtolower( trim( $plan ) ) ) {
			case 'guest':
				return __( '1 day', 'smooth-cdn-connector' );
			case 'starter':
				return __( '90 days', 'smooth-cdn-connector' );
			case 'pro':
			case 'paid':
			case 'plus':
			case 'business':
			case 'enterprise':
				return __( '365 days', 'smooth-cdn-connector' );
			case 'free':
			default:
				return __( '30 days', 'smooth-cdn-connector' );
		}
	}

	private function extract_project_access_rows( array $accesses_response ): array {
		$payload = isset( $accesses_response['data'] ) && is_array( $accesses_response['data'] ) ? $accesses_response['data'] : [];
		$rows    = [];

		if ( isset( $payload['data'] ) && is_array( $payload['data'] ) ) {
			$rows = $payload['data'];
		} elseif ( isset( $payload['rows'] ) && is_array( $payload['rows'] ) ) {
			$rows = $payload['rows'];
		} elseif ( isset( $payload['accesses'] ) && is_array( $payload['accesses'] ) ) {
			$rows = $payload['accesses'];
		} elseif ( $this->is_list_array( $payload ) ) {
			$rows = $payload;
		}

		return array_values(
			array_filter(
				$rows,
				static function ( $row ): bool {
					return is_array( $row );
				}
			)
		);
	}

	private function extract_project_collaborator_rows( array $collaborators_response ): array {
		$payload = isset( $collaborators_response['data'] ) && is_array( $collaborators_response['data'] ) ? $collaborators_response['data'] : [];
		$rows    = [];

		if ( isset( $payload['data'] ) && is_array( $payload['data'] ) ) {
			$rows = $payload['data'];
		} elseif ( isset( $payload['rows'] ) && is_array( $payload['rows'] ) ) {
			$rows = $payload['rows'];
		} elseif ( isset( $payload['collaborators'] ) && is_array( $payload['collaborators'] ) ) {
			$rows = $payload['collaborators'];
		} elseif ( $this->is_list_array( $payload ) ) {
			$rows = $payload;
		}

		return array_values(
			array_filter(
				$rows,
				static function ( $row ): bool {
					return is_array( $row );
				}
			)
		);
	}

	private function find_collaborator_row( array $collaborators, string $collaborator_id ): ?array {
		$collaborator_id = trim( $collaborator_id );
		if ( '' === $collaborator_id ) {
			return null;
		}

		foreach ( $collaborators as $collaborator ) {
			if ( ! is_array( $collaborator ) ) {
				continue;
			}

			$candidate = trim( (string) ( $collaborator['id'] ?? $collaborator['collaboratorId'] ?? $collaborator['collaborator_id'] ?? '' ) );
			if ( $candidate === $collaborator_id ) {
				return $collaborator;
			}
		}

		return null;
	}

	private function render_collaborator_form( ?array $collaborator ): void {
		$is_edit         = is_array( $collaborator );
		$collaborator_id = $is_edit ? trim( (string) ( $collaborator['id'] ?? $collaborator['collaboratorId'] ?? $collaborator['collaborator_id'] ?? '' ) ) : '';
		$email           = $is_edit ? trim( (string) ( $collaborator['email'] ?? $collaborator['userEmail'] ?? $collaborator['user_email'] ?? '' ) ) : '';
		$permissions     = [
			'canManageAllFiles'  => $is_edit && ( ! empty( $collaborator['canManageAllFiles'] ) || ! empty( $collaborator['can_manage_all_files'] ) || ! empty( $collaborator['canEditProject'] ) || ! empty( $collaborator['can_edit_project'] ) ),
			'canManageProtected' => $is_edit && ( ! empty( $collaborator['canManageProtected'] ) || ! empty( $collaborator['can_manage_protected'] ) || ! empty( $collaborator['canReadProtected'] ) || ! empty( $collaborator['can_read_protected'] ) ),
		];
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="max-width:720px;">
			<?php wp_nonce_field( 'smoothcc_save_collaborator_action', 'smoothcc_nonce' ); ?>
			<input type="hidden" name="action" value="smoothcc_save_collaborator">
			<input type="hidden" name="return_page" value="smooth-cdn-connector--collaborators">
			<input type="hidden" name="collaborator_id" value="<?php echo esc_attr( $collaborator_id ); ?>">

			<h2><?php echo esc_html( $is_edit ? __( 'Edit collaborator', 'smooth-cdn-connector' ) : __( 'Add collaborator', 'smooth-cdn-connector' ) ); ?></h2>
			<table class="form-table" role="presentation">
				<tbody>
				<tr>
					<th scope="row"><label for="smoothcc-collaborator-email"><?php esc_html_e( 'Email', 'smooth-cdn-connector' ); ?></label></th>
					<td>
						<input type="email" id="smoothcc-collaborator-email" name="email" class="regular-text" value="<?php echo esc_attr( $email ); ?>" <?php disabled( $is_edit ); ?> <?php echo $is_edit ? '' : 'required'; ?>>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Permissions', 'smooth-cdn-connector' ); ?></th>
					<td>
						<fieldset>
							<label><input type="checkbox" name="can_manage_all_files" value="1" <?php checked( $permissions['canManageAllFiles'] ); ?>> <?php esc_html_e( 'Can manage all files', 'smooth-cdn-connector' ); ?></label><br>
							<label><input type="checkbox" name="can_manage_protected" value="1" <?php checked( $permissions['canManageProtected'] ); ?>> <?php esc_html_e( 'Can manage protected files', 'smooth-cdn-connector' ); ?></label>
						</fieldset>
					</td>
				</tr>
				</tbody>
			</table>

			<?php submit_button( $is_edit ? __( 'Save permissions', 'smooth-cdn-connector' ) : __( 'Add collaborator', 'smooth-cdn-connector' ) ); ?>
			<a href="<?php echo esc_url( $this->admin_page_url( 'smooth-cdn-connector--collaborators' ) ); ?>" class="button"><?php esc_html_e( 'Go back', 'smooth-cdn-connector' ); ?></a>
		</form>
		<?php
	}

	private function get_grant_access_asset_options(): array {
		$options = [];

		foreach ( $this->repository->all() as $item ) {
			if ( ! is_array( $item ) || empty( $item['is_protected'] ) ) {
				continue;
			}

			foreach ( $this->extract_grant_access_asset_paths_from_item( $item ) as $asset_path ) {
				$options[ $asset_path ] = $asset_path;
			}
		}

		ksort( $options, SORT_NATURAL | SORT_FLAG_CASE );

		return $options;
	}

	private function extract_grant_access_asset_paths_from_item( array $item ): array {
		$paths            = [];
		$uploaded_targets = isset( $item['uploaded_targets'] ) && is_array( $item['uploaded_targets'] ) ? $item['uploaded_targets'] : [];
		$attachment_id    = (int) ( $item['attachment_id'] ?? 0 );
		$is_image_item    = $attachment_id > 0 && wp_attachment_is_image( $attachment_id );
		$original_filename = trim( (string) ( $item['upload_filename'] ?? '' ) );
		$original_path     = trim( (string) ( $item['upload_path'] ?? '' ) );

		if ( $is_image_item ) {
			$original_asset_path = $this->build_grant_access_asset_path( $original_path, $original_filename );
			if ( '' !== $original_asset_path ) {
				return [ $original_asset_path ];
			}
		}

		foreach ( $uploaded_targets as $target ) {
			if ( ! is_array( $target ) ) {
				continue;
			}

			$asset_path = $this->build_grant_access_asset_path(
				(string) ( $target['path'] ?? '' ),
				(string) ( $target['filename'] ?? '' )
			);
			if ( '' !== $asset_path ) {
				$paths[] = $asset_path;
			}
		}

		$fallback_path = $this->build_grant_access_asset_path(
			(string) ( $item['upload_path'] ?? '' ),
			(string) ( $item['upload_filename'] ?? '' )
		);
		if ( '' !== $fallback_path ) {
			$paths[] = $fallback_path;
		}

		return array_values( array_unique( array_filter( $paths ) ) );
	}

	private function build_grant_access_asset_path( string $path, string $filename ): string {
		$filename = trim( $filename );
		if ( '' === $filename ) {
			return '';
		}

		$path = trim( wp_normalize_path( $path ), '/' );

		return '' !== $path
			? '/' . $path . '/' . ltrim( $filename, '/' )
			: '/' . ltrim( $filename, '/' );
	}

	private function normalize_access_expiration_input( string $expires_at_raw ): ?string {
		$expires_at_raw = trim( $expires_at_raw );
		if ( '' === $expires_at_raw ) {
			return null;
		}

		$date = \DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i', $expires_at_raw, wp_timezone() );
		if ( false === $date ) {
			return null;
		}

		return $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'c' );
	}

	private function is_list_array( array $value ): bool {
		if ( function_exists( 'array_is_list' ) ) {
			return array_is_list( $value );
		}

		$expected_key = 0;
		foreach ( array_keys( $value ) as $actual_key ) {
			if ( $expected_key !== $actual_key ) {
				return false;
			}

			++$expected_key;
		}

		return true;
	}

	private function extract_user_plan_value( array $payload ): string {
		if ( isset( $payload['user'] ) && is_array( $payload['user'] ) ) {
			$plan = trim( (string) ( $payload['user']['plan'] ?? '' ) );
			if ( '' !== $plan ) {
				return $plan;
			}
		}

		return trim( (string) ( $payload['plan'] ?? '' ) );
	}

	private function extract_user_email_value( array $payload ): string {
		$candidates = [
			$payload['email'] ?? '',
			$payload['user_email'] ?? '',
			$payload['userEmail'] ?? '',
		];

		if ( isset( $payload['user'] ) && is_array( $payload['user'] ) ) {
			$candidates[] = $payload['user']['email'] ?? '';
			$candidates[] = $payload['user']['user_email'] ?? '';
			$candidates[] = $payload['user']['userEmail'] ?? '';
		}

		foreach ( $candidates as $candidate ) {
			if ( ! is_scalar( $candidate ) ) {
				continue;
			}

			$email = sanitize_email( trim( (string) $candidate ) );
			if ( '' !== $email ) {
				return $email;
			}
		}

		return '';
	}

	private function extract_project_name_value( array $payload ): string {
		$candidates = [
			$payload['name'] ?? '',
			$payload['project_name'] ?? '',
			$payload['projectName'] ?? '',
		];

		if ( isset( $payload['project'] ) && is_array( $payload['project'] ) ) {
			$candidates[] = $payload['project']['name'] ?? '';
			$candidates[] = $payload['project']['project_name'] ?? '';
			$candidates[] = $payload['project']['projectName'] ?? '';
		}

		if ( isset( $payload['currentProject'] ) && is_array( $payload['currentProject'] ) ) {
			$candidates[] = $payload['currentProject']['name'] ?? '';
			$candidates[] = $payload['currentProject']['project_name'] ?? '';
			$candidates[] = $payload['currentProject']['projectName'] ?? '';
		}

		foreach ( $candidates as $candidate ) {
			if ( ! is_scalar( $candidate ) ) {
				continue;
			}

			$name = trim( sanitize_text_field( (string) $candidate ) );
			if ( '' !== $name ) {
				return $name;
			}
		}

		return '';
	}

	private function extract_assets_per_project_value( array $payload ): string {
		$candidates = [
			$payload['assetsPerProject'] ?? '',
			$payload['assets_per_project'] ?? '',
		];

		if ( isset( $payload['limits'] ) && is_array( $payload['limits'] ) ) {
			$candidates[] = $payload['limits']['assetsPerProject'] ?? '';
			$candidates[] = $payload['limits']['assets_per_project'] ?? '';
		}

		foreach ( $candidates as $candidate ) {
			if ( ! is_scalar( $candidate ) ) {
				continue;
			}

			$value = trim( (string) $candidate );
			if ( '' !== $value ) {
				return $value;
			}
		}

		return '';
	}

	private function extract_account_storage_value( array $payload ): string {
		$candidates = [
			$payload['accountStorage'] ?? '',
			$payload['account_storage'] ?? '',
			$payload['storage'] ?? '',
			$payload['storageLimit'] ?? '',
			$payload['storage_limit'] ?? '',
			$payload['maxStorage'] ?? '',
			$payload['max_storage'] ?? '',
		];

		if ( isset( $payload['usage'] ) && is_array( $payload['usage'] ) ) {
			$candidates[] = $payload['usage']['accountStorage'] ?? '';
			$candidates[] = $payload['usage']['account_storage'] ?? '';
			$candidates[] = $payload['usage']['maxStorage'] ?? '';
			$candidates[] = $payload['usage']['max_storage'] ?? '';
			$candidates[] = $payload['usage']['storageLimit'] ?? '';
			$candidates[] = $payload['usage']['storage_limit'] ?? '';
		}

		if ( isset( $payload['limits'] ) && is_array( $payload['limits'] ) ) {
			$candidates[] = $payload['limits']['accountStorage'] ?? '';
			$candidates[] = $payload['limits']['account_storage'] ?? '';
			$candidates[] = $payload['limits']['storage'] ?? '';
			$candidates[] = $payload['limits']['storageLimit'] ?? '';
			$candidates[] = $payload['limits']['storage_limit'] ?? '';
			$candidates[] = $payload['limits']['maxStorage'] ?? '';
			$candidates[] = $payload['limits']['max_storage'] ?? '';
		}

		if ( isset( $payload['user'] ) && is_array( $payload['user'] ) ) {
			$candidates[] = $payload['user']['accountStorage'] ?? '';
			$candidates[] = $payload['user']['account_storage'] ?? '';
			$candidates[] = $payload['user']['storageLimit'] ?? '';
			$candidates[] = $payload['user']['storage_limit'] ?? '';
			$candidates[] = $payload['user']['maxStorage'] ?? '';
			$candidates[] = $payload['user']['max_storage'] ?? '';
		}

		foreach ( $candidates as $candidate ) {
			if ( ! is_scalar( $candidate ) ) {
				continue;
			}

			$value = trim( (string) $candidate );
			if ( '' !== $value && is_numeric( $value ) ) {
				return $value;
			}
		}

		return '';
	}

	private function extract_used_account_storage_value( array $payload ): string {
		$candidates = [
			$payload['usedStorage'] ?? '',
			$payload['used_storage'] ?? '',
			$payload['storageUsed'] ?? '',
			$payload['storage_used'] ?? '',
			$payload['accountStorageUsed'] ?? '',
			$payload['account_storage_used'] ?? '',
			$payload['currentStorage'] ?? '',
			$payload['current_storage'] ?? '',
		];

		if ( isset( $payload['usage'] ) && is_array( $payload['usage'] ) ) {
			$candidates[] = $payload['usage']['storage'] ?? '';
			$candidates[] = $payload['usage']['usedStorage'] ?? '';
			$candidates[] = $payload['usage']['used_storage'] ?? '';
			$candidates[] = $payload['usage']['storageUsed'] ?? '';
			$candidates[] = $payload['usage']['storage_used'] ?? '';
			$candidates[] = $payload['usage']['accountStorageUsed'] ?? '';
			$candidates[] = $payload['usage']['account_storage_used'] ?? '';
			$candidates[] = $payload['usage']['currentStorage'] ?? '';
			$candidates[] = $payload['usage']['current_storage'] ?? '';
		}

		if ( isset( $payload['storage'] ) && is_array( $payload['storage'] ) ) {
			$candidates[] = $payload['storage']['used'] ?? '';
			$candidates[] = $payload['storage']['current'] ?? '';
			$candidates[] = $payload['storage']['value'] ?? '';
		}

		if ( isset( $payload['user'] ) && is_array( $payload['user'] ) ) {
			$candidates[] = $payload['user']['usedStorage'] ?? '';
			$candidates[] = $payload['user']['used_storage'] ?? '';
			$candidates[] = $payload['user']['storageUsed'] ?? '';
			$candidates[] = $payload['user']['storage_used'] ?? '';
			$candidates[] = $payload['user']['accountStorageUsed'] ?? '';
			$candidates[] = $payload['user']['account_storage_used'] ?? '';
		}

		foreach ( $candidates as $candidate ) {
			if ( ! is_scalar( $candidate ) ) {
				continue;
			}

			$value = trim( (string) $candidate );
			if ( '' !== $value && is_numeric( $value ) ) {
				return $value;
			}
		}

		return '';
	}

	private function extract_project_assets_value( array $payload, string $preferred_project_id = '' ): string {
		$projects = isset( $payload['projects'] ) && is_array( $payload['projects'] ) ? $payload['projects'] : [];
		if ( empty( $projects ) ) {
			return '';
		}

		$preferred_ids = array_values(
			array_filter(
				array_unique(
					[
						trim( $preferred_project_id ),
						$this->extract_project_id_value( isset( $payload['currentProject'] ) && is_array( $payload['currentProject'] ) ? $payload['currentProject'] : [] ),
						$this->extract_project_id_value( isset( $payload['project'] ) && is_array( $payload['project'] ) ? $payload['project'] : [] ),
					]
				)
			)
		);

		foreach ( $preferred_ids as $project_id ) {
			foreach ( $projects as $project ) {
				if ( ! is_array( $project ) ) {
					continue;
				}

				if ( $this->extract_project_id_value( $project ) !== $project_id ) {
					continue;
				}

				$value = $this->extract_project_assets_count_value( $project );
				if ( '' !== $value ) {
					return $value;
				}
			}
		}

		foreach ( $projects as $project ) {
			if ( ! is_array( $project ) ) {
				continue;
			}

			$value = $this->extract_project_assets_count_value( $project );
			if ( '' !== $value ) {
				return $value;
			}
		}

		return '';
	}

	private function extract_project_id_value( array $project ): string {
		foreach ( [ $project['id'] ?? '', $project['project_id'] ?? '', $project['projectId'] ?? '', $project['uuid'] ?? '' ] as $candidate ) {
			if ( ! is_scalar( $candidate ) ) {
				continue;
			}

			$value = trim( (string) $candidate );
			if ( '' !== $value ) {
				return $value;
			}
		}

		return '';
	}

	private function extract_project_assets_count_value( array $project ): string {
		foreach ( [ $project['assetsCount'] ?? '', $project['assets_count'] ?? '', $project['assetCount'] ?? '', $project['asset_count'] ?? '' ] as $candidate ) {
			if ( ! is_scalar( $candidate ) ) {
				continue;
			}

			$value = trim( (string) $candidate );
			if ( '' !== $value ) {
				return $value;
			}
		}

		return '';
	}

	private function extract_used_assets_value( array $payload, string $preferred_project_id = '' ): string {
		$project_assets = $this->extract_project_assets_value( $payload, $preferred_project_id );
		if ( '' !== $project_assets ) {
			return $project_assets;
		}

		$candidates = [
			$payload['usedAssets'] ?? '',
			$payload['used_assets'] ?? '',
			$payload['assetsUsed'] ?? '',
			$payload['assets_used'] ?? '',
			$payload['assetsCount'] ?? '',
			$payload['assets_count'] ?? '',
			$payload['assetCount'] ?? '',
			$payload['asset_count'] ?? '',
		];

		if ( isset( $payload['usage'] ) && is_array( $payload['usage'] ) ) {
			$candidates[] = $payload['usage']['usedAssets'] ?? '';
			$candidates[] = $payload['usage']['used_assets'] ?? '';
			$candidates[] = $payload['usage']['assetsCount'] ?? '';
			$candidates[] = $payload['usage']['assets_count'] ?? '';
			$candidates[] = $payload['usage']['assetCount'] ?? '';
			$candidates[] = $payload['usage']['asset_count'] ?? '';
		}

		if ( isset( $payload['project'] ) && is_array( $payload['project'] ) ) {
			$candidates[] = $payload['project']['usedAssets'] ?? '';
			$candidates[] = $payload['project']['used_assets'] ?? '';
			$candidates[] = $payload['project']['assetsCount'] ?? '';
			$candidates[] = $payload['project']['assets_count'] ?? '';
		}

		foreach ( $candidates as $candidate ) {
			if ( ! is_scalar( $candidate ) ) {
				continue;
			}

			$value = trim( (string) $candidate );
			if ( '' !== $value && is_numeric( $value ) ) {
				return $value;
			}
		}

		return '';
	}

	private function map_user_plan_label( string $plan ): string {
		$plan = trim( $plan );
		if ( '' === $plan ) {
			return '';
		}

		if ( is_numeric( $plan ) ) {
			switch ( (int) $plan ) {
				case -1:
					return 'Guest';
				case 0:
					return 'Free';
				case 1:
					return 'Starter';
				case 2:
					return 'Pro';
				case 3:
					return 'Enterprise';
			}
		}

		switch ( strtolower( $plan ) ) {
			case 'guest':
				return 'Guest';
			case 'free':
				return 'Free';
			case 'starter':
				return 'Starter';
			case 'pro':
				return 'Pro';
			case 'enterprise':
				return 'Enterprise';
		}

		return $plan;
	}

	private function normalize_user_plan_value( string $plan ): ?int {
		$plan = trim( $plan );
		if ( '' === $plan ) {
			return null;
		}

		if ( is_numeric( $plan ) ) {
			return (int) $plan;
		}

		switch ( strtolower( $plan ) ) {
			case 'guest':
				return -1;
			case 'free':
				return 0;
			case 'starter':
				return 1;
			case 'pro':
				return 2;
			case 'enterprise':
				return 3;
		}

		return null;
	}

	private function normalize_custom_subdomain_input( string $value ): string {
		$value = strtolower( trim( sanitize_text_field( $value ) ) );
		if ( '' === $value ) {
			return '';
		}

		$value = preg_replace( '#^https?://#', '', $value );
		$value = preg_replace( '#\.smoothbundle\.com/?$#', '', $value );
		$value = trim( (string) $value, " \t\n\r\0\x0B./" );
		if ( '' === $value ) {
			return '';
		}

		$value = preg_replace( '/[^a-z0-9-]+/', '-', $value );
		$value = trim( (string) $value, '-' );
		if ( '' === $value ) {
			return '';
		}

		return substr( $value, 0, 63 );
	}

	private function is_custom_subdomain_disabled_for_plan( string $user_plan ): bool {
		$normalized_plan = $this->normalize_user_plan_value( $user_plan );

		return null === $normalized_plan || $normalized_plan < 0;
	}

	private function build_default_asset_cdn_url( array $options, array $status_response ): string {
		return 'https://cdn.smoothbundle.com/[user]/[project]';
	}

	private function format_usage_metric( $current, $max, bool $as_bytes ): string {
		if ( ! is_numeric( $current ) && ! is_numeric( $max ) ) {
			return '-';
		}

		$current_label = '-';
		$max_label     = '-';

		if ( is_numeric( $current ) ) {
			$current_label = $as_bytes
				? $this->format_bytes_short( (float) $current )
				: $this->format_number_short( (float) $current );
		}

		if ( is_numeric( $max ) ) {
			$max_label = $as_bytes
				? $this->format_bytes_short( (float) $max )
				: $this->format_number_short( (float) $max );
		}

		return $current_label . ' / ' . $max_label;
	}

	private function format_bytes_short( float $bytes, int $decimals = 2 ): string {
		if ( 0.0 === $bytes ) {
			return '0B';
		}

		$units = [ 'B', 'KB', 'MB', 'GB', 'TB' ];
		$k     = 1024;
		$abs   = abs( $bytes );
		$index = (int) floor( log( $abs, $k ) );
		$index = max( 0, min( $index, count( $units ) - 1 ) );

		$value = $bytes / pow( $k, $index );

		return $this->format_decimal_without_trailing_zeros( $value, $decimals ) . $units[ $index ];
	}

	private function format_number_short( float $num ): string {
		$abs = abs( $num );

		if ( $abs < 1000 ) {
			return $this->format_decimal_without_trailing_zeros( $num, 0 );
		}

		if ( $abs < 1000000 ) {
			$decimals = 0.0 === fmod( $num, 1000.0 ) ? 0 : 1;

			return $this->format_decimal_without_trailing_zeros( $num / 1000, $decimals ) . 'k';
		}

		if ( $abs < 1000000000 ) {
			$decimals = 0.0 === fmod( $num, 1000000.0 ) ? 0 : 1;

			return $this->format_decimal_without_trailing_zeros( $num / 1000000, $decimals ) . 'M';
		}

		$decimals = 0.0 === fmod( $num, 1000000000.0 ) ? 0 : 1;

		return $this->format_decimal_without_trailing_zeros( $num / 1000000000, $decimals ) . 'B';
	}

	private function format_decimal_without_trailing_zeros( float $value, int $decimals ): string {
		$decimals = max( 0, $decimals );
		$result   = number_format( $value, $decimals, '.', '' );
		$result   = rtrim( rtrim( $result, '0' ), '.' );

		if ( '' === $result || '-0' === $result ) {
			return '0';
		}

		return $result;
	}

	private function format_auto_sync_schedule_timestamp( int $timestamp, string $empty_label ): string {
		if ( $timestamp <= 0 ) {
			return $empty_label;
		}

		$date_format = (string) get_option( 'date_format', 'Y-m-d' );
		$time_format = (string) get_option( 'time_format', 'H:i' );

		return wp_date( trim( $date_format . ' ' . $time_format ), $timestamp );
	}

	public function handle_save_settings(): void {
		$this->assert_admin_request( 'smoothcc_save_settings_action' );
		$return_page              = $this->resolve_return_page( 'smooth-cdn-connector--settings' );
		$mode                     = $this->read_post_key_param( 'connection_mode', 'account' );
		$mode                     = in_array( $mode, [ 'account', 'guest' ], true ) ? $mode : 'account';
		$current_options          = $this->settings->all();
		$current_asset_mode       = sanitize_key( (string) ( $current_options['asset_mode'] ?? 'sync_only' ) );
		$auto_sync_frequency      = $this->read_post_key_param( 'auto_sync_frequency', 'hourly' );
		$auto_sync_frequency      = in_array( $auto_sync_frequency, [ 'hourly', 'daily', 'weekly' ], true ) ? $auto_sync_frequency : 'hourly';
		$asset_mode               = $this->read_post_key_param( 'asset_mode', 'sync_only' );
		$asset_mode               = in_array( $asset_mode, [ 'sync_only', 'sync_rewrite_urls', 'sync_rewrite_offload' ], true ) ? $asset_mode : 'sync_only';
		$delete_cdn_assets_with_media_items = '1' === $this->read_post_key_param( 'delete_cdn_assets_with_media_items', '0' );
		$custom_subdomain         = $this->normalize_custom_subdomain_input( $this->read_post_text_param( 'custom_subdomain' ) );

		$this->settings->update(
			[
				'connection_mode'     => $mode,
				'auto_sync_enabled'   => true,
				'auto_sync_frequency' => $auto_sync_frequency,
				'asset_mode'          => $asset_mode,
				'delete_cdn_assets_with_media_items' => $delete_cdn_assets_with_media_items,
			]
		);
		$this->sync->maybe_schedule_auto_sync();

		$offloaded_attachment_ids = [];
		$should_trigger_sync      = false;
		if (
			'sync_rewrite_offload' === $current_asset_mode
			&& 'sync_rewrite_offload' !== $asset_mode
			&& $this->settings->is_connected()
		) {
			$offloaded_attachment_ids = $this->get_offloaded_media_attachment_ids();
		}

		if (
			'sync_rewrite_offload' !== $current_asset_mode
			&& 'sync_rewrite_offload' === $asset_mode
			&& $this->settings->is_connected()
		) {
			$should_trigger_sync = true;
		}

		$custom_subdomain_saved = false;
		if ( $this->settings->is_connected() ) {
			$current_custom_subdomain = $this->normalize_custom_subdomain_input( (string) ( $current_options['custom_subdomain'] ?? '' ) );
			if ( $custom_subdomain !== $current_custom_subdomain ) {
				$custom_subdomain_result = $this->client->update_project_custom_subdomain( $custom_subdomain );
				if ( empty( $custom_subdomain_result['success'] ) ) {
					$message = (string) ( $custom_subdomain_result['message'] ?? __( 'Could not save custom subdomain.', 'smooth-cdn-connector' ) );
					$details = trim( (string) ( $custom_subdomain_result['details'] ?? '' ) );
					if ( '' !== $details && $details !== $message ) {
						$message .= ' (' . $details . ')';
					}

					$this->flash( 'error', $message );
					wp_safe_redirect( $this->admin_page_url( $return_page ) );
					exit;
				}

				$custom_subdomain_saved = true;
			}
		}

		$settings_saved_message = $custom_subdomain_saved
			? __( 'Settings and custom subdomain saved.', 'smooth-cdn-connector' )
			: __( 'Settings saved.', 'smooth-cdn-connector' );

		if ( ! empty( $offloaded_attachment_ids ) ) {
			$token = $this->create_restore_progress_state( $offloaded_attachment_ids, $settings_saved_message );
			$url   = add_query_arg(
				[
					'page'          => 'smooth-cdn-connector--restore-progress',
					'restore_token' => $token,
				],
				admin_url( 'admin.php' )
			);
			wp_safe_redirect( $url );
			exit;
		}

		if ( $should_trigger_sync ) {
			$this->sync->refresh_asset_indexes();
			$attachment_ids = $this->sync->collect_syncable_media_ids();

			if ( ! empty( $attachment_ids ) ) {
				$token = $this->create_sync_progress_state( $attachment_ids );
				if ( '' === $token ) {
					$this->flash_sync_lock_busy_notice();
					wp_safe_redirect( $this->admin_page_url( $return_page ) );
					exit;
				}
				$this->flash( 'success', $settings_saved_message );
				$url   = add_query_arg(
					[
						'page'       => 'smooth-cdn-connector--sync-progress',
						'sync_token' => $token,
					],
					admin_url( 'admin.php' )
				);
				wp_safe_redirect( $url );
				exit;
			}
		}

		$this->flash( 'success', $settings_saved_message );
		wp_safe_redirect( $this->admin_page_url( $return_page ) );
		exit;
	}

	public function handle_start_account_connection(): void {
		$this->assert_admin_request( 'smoothcc_start_account_connection_action' );
		$session = $this->create_integration_session();
		$this->safe_redirect_to_external_url( $session['url'] );
	}

	public function handle_integration_start(): void {
		$this->assert_ajax_request();
		wp_send_json_success( $this->create_integration_session( true ) );
	}

	public function handle_integration_poll(): void {
		$this->assert_ajax_request();
		$state = $this->read_post_key_param( 'state' );
		$session = $this->get_integration_session( $state );
		if ( ! is_array( $session ) || empty( $session['popup'] ) ) {
			wp_send_json_error( [ 'message' => __( 'Smooth Bundle integration session expired. Start connection again.', 'smooth-cdn-connector' ) ] );
		}
		$status = (string) ( $session['status'] ?? 'pending' );
		if ( 'failed' === $status ) {
			wp_send_json_error( [ 'message' => (string) ( $session['message'] ?? __( 'Could not verify Smooth Bundle integration.', 'smooth-cdn-connector' ) ) ] );
		}
		$complete = 'complete' === $status;
		wp_send_json_success(
			[
				'complete' => $complete,
				'status' => $complete ? 'active' : 'pending',
				'redirectUrl' => $complete ? ( 'wizard' === ( $session['source'] ?? '' ) ? $this->wizard_step_url( 'mode' ) : $this->admin_page_url( 'smooth-cdn-connector--settings' ) ) : '',
			]
		);
	}

	private function finish_integration_session( string $state, array $session, bool $success, string $message = '' ): void {
		if ( false === $this->get_integration_session( $state ) ) {
			return;
		}
		if ( ! empty( $session['popup'] ) ) {
			$session['status'] = $success ? 'complete' : 'failed';
			$session['message'] = $message;
			$session['expires_at'] = time() + 5 * MINUTE_IN_SECONDS;
			update_option( $this->integration_session_option_key(), $session, false );
		} else {
			delete_option( $this->integration_session_option_key() );
		}
	}

	private function create_integration_session( bool $popup = false ): array {
		$this->settings->update(
			[
				'connection_mode' => 'account',
			]
		);

		$state = sanitize_key( wp_generate_password( 32, false, false ) );
		if ( '' === $state ) {
			$state = md5( uniqid( 'smoothcc_integration_', true ) );
		}

		// Authentication state must survive cache eviction. Each click replaces the user's previous attempt.
		$stored = update_option(
			$this->integration_session_option_key(),
			[
				'state' => $state,
				'source' => $this->has_post_flag( 'wizard' ) ? 'wizard' : 'settings',
				'popup'  => $popup,
				'status' => 'pending',
				'expires_at' => time() + 15 * MINUTE_IN_SECONDS,
			],
			false
		);
		if ( ! $stored ) {
			wp_die( esc_html__( 'Could not save the Smooth Bundle connection session. Please try again.', 'smooth-cdn-connector' ) );
		}

		$callback_url = add_query_arg(
			[
				'action'           => 'smoothcc_integration_callback',
				'smoothcc_state'   => $state,
			],
			admin_url( 'admin-post.php' )
		);
		$connect_url  = add_query_arg(
			[
				'api_key_name' => $this->build_project_label(),
				'project_type' => 'cdn_connector',
				'callback'     => $callback_url,
			],
			'https://smoothbundle.com/integrate'
		);

		return [ 'state' => $state, 'url' => $connect_url ];
	}

	public function handle_refresh_account_status(): void {
		$this->assert_admin_request( 'smoothcc_refresh_account_status_action' );

		$return_page = $this->read_post_key_param( 'return_page', 'smooth-cdn-connector' );
		if ( ! $this->settings->is_connected() ) {
			$this->flash( 'error', __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ) );
			wp_safe_redirect( $this->admin_page_url( $return_page ) );
			exit;
		}

		$this->client->clear_cached_status_payload();
		$project_response = $this->client->refresh_project_metadata();
		if ( empty( $project_response['success'] ) ) {
			$message = trim( (string) ( $project_response['message'] ?? '' ) );
			if ( '' !== $message ) {
				$this->flash( 'error', $message );
			}
		}

		wp_safe_redirect( $this->admin_page_url( $return_page ) );
		exit;
	}

	public function handle_integration_callback(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to perform this action.', 'smooth-cdn-connector' ) );
		}

		$api_key    = $this->read_request_text_param( 'api_key' );
		$project_id = $this->read_request_text_param( 'project_id' );
		$state      = $this->read_request_key_param( 'smoothcc_state', $this->read_request_key_param( 'state' ) );
		$session    = $this->get_integration_session( $state );
		$source     = is_array( $session ) && 'wizard' === sanitize_key( (string) ( $session['source'] ?? '' ) ) ? 'wizard' : 'settings';

		if ( ! is_array( $session ) || 'pending' !== ( $session['status'] ?? 'pending' ) ) {
			$this->flash( 'error', __( 'Smooth Bundle integration session expired. Start connection again.', 'smooth-cdn-connector' ) );
			wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--settings' ) );
			exit;
		}

		if ( '' === $api_key || '' === $project_id ) {
			$this->finish_integration_session( $state, $session, false, __( 'Smooth Bundle integration callback is missing API key or project ID.', 'smooth-cdn-connector' ) );
			$this->flash( 'error', __( 'Smooth Bundle integration callback is missing API key or project ID.', 'smooth-cdn-connector' ) );
			wp_safe_redirect( 'wizard' === $source ? $this->wizard_step_url( 'connect' ) : $this->admin_page_url( 'smooth-cdn-connector--settings' ) );
			exit;
		}

		$activate = $this->client->activate_integration_token( $api_key, $project_id, 'account' );
		if ( empty( $activate['success'] ) ) {
			$this->finish_integration_session( $state, $session, false, (string) ( $activate['message'] ?? __( 'Could not verify Smooth Bundle integration.', 'smooth-cdn-connector' ) ) );
			$this->flash( 'error', (string) ( $activate['message'] ?? __( 'Could not verify Smooth Bundle integration.', 'smooth-cdn-connector' ) ) );
			wp_safe_redirect( 'wizard' === $source ? $this->wizard_step_url( 'connect' ) : $this->admin_page_url( 'smooth-cdn-connector--settings' ) );
			exit;
		}

		$this->finish_integration_session( $state, $session, true );
		$this->flash( 'success', __( 'Connected to Smooth Bundle.', 'smooth-cdn-connector' ) );
		wp_safe_redirect( 'wizard' === $source ? $this->wizard_step_url( 'mode' ) : $this->admin_page_url( 'smooth-cdn-connector--settings' ) );
		exit;
	}

	public function handle_wizard_save_mode(): void {
		$this->assert_admin_request( 'smoothcc_wizard_save_mode_action' );

		if ( ! $this->settings->is_connected() ) {
			$this->flash( 'error', __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ) );
			wp_safe_redirect( $this->wizard_step_url( 'connect' ) );
			exit;
		}

		$asset_mode = $this->read_post_key_param( 'asset_mode', 'sync_only' );
		$asset_mode = in_array( $asset_mode, [ 'sync_only', 'sync_rewrite_urls', 'sync_rewrite_offload' ], true ) ? $asset_mode : 'sync_only';

		$this->settings->update(
			[
				'auto_sync_enabled'   => true,
				'auto_sync_frequency' => 'hourly',
				'asset_mode'          => $asset_mode,
			]
		);
		$this->sync->maybe_schedule_auto_sync();

		wp_safe_redirect( $this->wizard_step_url( 'thank-you' ) );
		exit;
	}

	public function handle_wizard_start_sync(): void {
		$this->assert_admin_request( 'smoothcc_wizard_start_sync_action' );

		if ( ! $this->settings->is_connected() ) {
			$this->flash( 'error', __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ) );
			wp_safe_redirect( $this->wizard_step_url( 'connect' ) );
			exit;
		}

		$this->sync->refresh_asset_indexes();
		$attachment_ids = $this->sync->collect_syncable_media_ids();

		$token = $this->create_sync_progress_state( $attachment_ids );
		if ( '' === $token ) {
			$this->flash_sync_lock_busy_notice();
			wp_safe_redirect( $this->wizard_step_url( 'mode' ) );
			exit;
		}
		$url   = add_query_arg(
			[
				'page'       => 'smooth-cdn-connector--sync-progress',
				'sync_token' => $token,
			],
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}

	public function handle_sync_media(): void {
		$this->assert_admin_request( 'smoothcc_sync_media_action' );
		$return_page = $this->resolve_return_page( 'smooth-cdn-connector--assets' );
		$return_url  = $this->has_post_flag( 'return_media_library' ) ? admin_url( 'upload.php' ) : $this->admin_page_url( $return_page );

		if ( ! $this->settings->is_connected() ) {
			$this->flash( 'error', __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ) );
			wp_safe_redirect( $return_url );
			exit;
		}

		$this->sync->refresh_asset_indexes();
		$attachment_ids = $this->sync->collect_syncable_media_ids();

		if ( $this->has_post_flag( 'async_sync' ) ) {
			$token = $this->create_sync_progress_state( $attachment_ids );
			if ( '' === $token ) {
				$this->flash_sync_lock_busy_notice();
				wp_safe_redirect( $return_url );
				exit;
			}
			$url   = add_query_arg(
				[
					'page'       => 'smooth-cdn-connector--sync-progress',
					'sync_token' => $token,
				],
				admin_url( 'admin.php' )
			);
			wp_safe_redirect( $url );
			exit;
		}

		$lock_owner = 'manual_direct_' . md5( uniqid( 'smoothcc_sync_', true ) );
		if ( ! $this->sync->acquire_sync_lock( $lock_owner, 'manual_sync' ) ) {
			$this->flash_sync_lock_busy_notice();
			wp_safe_redirect( $return_url );
			exit;
		}

		try {
			$summary = $this->sync->sync_syncable_media_items( 'manual_sync' );
		} finally {
			$this->sync->release_sync_lock( $lock_owner );
		}
		$this->flash(
			'success',
			sprintf(
				/* translators: 1: upload count, 2: download count, 3: skipped count */
				__( 'Sync summary finished. Uploaded files: %1$d, downloaded files: %2$d, skipped: %3$d.', 'smooth-cdn-connector' ),
				(int) ( $summary['synced'] ?? 0 ),
				(int) ( $summary['downloaded'] ?? 0 ),
				(int) ( $summary['skipped'] ?? 0 )
			)
		);
		wp_safe_redirect( $return_url );
		exit;
	}

	public function handle_purge_data(): void {
		$this->assert_admin_request( 'smoothcc_purge_data_action' );
		$return_page    = $this->resolve_return_page( 'smooth-cdn-connector--settings' );
		$attachment_ids = array_map(
			static function ( array $item ): int {
				return (int) ( $item['attachment_id'] ?? 0 );
			},
			$this->repository->all()
		);
		$attachment_ids = array_values( array_filter( $attachment_ids ) );

		$this->cancel_background_sync_for_purge( $attachment_ids );
		$this->disable_connector_sync_for_purge();

		if ( $this->has_post_flag( 'async_purge' ) ) {
			$token = $this->create_purge_progress_state( $attachment_ids );
			$url   = add_query_arg(
				[
					'page'        => 'smooth-cdn-connector--purge-progress',
					'purge_token' => $token,
				],
				admin_url( 'admin.php' )
			);
			wp_safe_redirect( $url );
			exit;
		}

		$delete_summary = $this->delete_cdn_assets_for_attachment_ids( $attachment_ids );
		$this->purge_connector_asset_state( $attachment_ids );
		$this->clear_connector_asset_cache();
		$this->flash(
			empty( $delete_summary['failed'] ) ? 'success' : 'warning',
			empty( $delete_summary['failed'] )
				? __( 'Connector asset data purged. Local asset cache was cleared.', 'smooth-cdn-connector' )
				: sprintf(
					/* translators: %d: failed delete count */
					__( 'Connector asset data purged locally. Local asset cache was cleared. Smooth Bundle delete failed for %d files.', 'smooth-cdn-connector' ),
					(int) $delete_summary['failed']
				)
		);
		wp_safe_redirect( $this->admin_page_url( $return_page ) );
		exit;
	}

	public function handle_logout(): void {
		$this->assert_admin_request( 'smoothcc_logout_action' );
		$return_page = $this->resolve_return_page( 'smooth-cdn-connector--settings' );

		$this->settings->clear_access_token();
		$this->settings->update(
			[
				'connected'        => false,
				'project_id'       => '',
				'project_slug'     => '',
				'user_slug'        => '',
				'custom_subdomain' => '',
				'user_plan'        => '',
				'user_id'          => '',
				'assets_per_project' => '',
			]
		);
		$this->sync->maybe_schedule_auto_sync();

		$this->flash( 'success', __( 'Logged out from Smooth Bundle.', 'smooth-cdn-connector' ) );
		wp_safe_redirect( $this->admin_page_url( $return_page ) );
		exit;
	}

	public function handle_grant_access(): void {
		$this->assert_admin_request( 'smoothcc_grant_access_action' );
		$return_page = $this->resolve_return_page( 'smooth-cdn-connector--grant-access' );

		if ( ! $this->settings->is_connected() ) {
			$this->flash( 'error', __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ) );
			wp_safe_redirect( $this->admin_page_url( $return_page ) );
			exit;
		}

		$email          = sanitize_email( $this->read_post_text_param( 'email' ) );
		$asset_options  = $this->get_grant_access_asset_options();
		$assets         = $this->read_post_text_list_param( 'assets' );
		$expires_at_raw = $this->read_post_text_param( 'expires_at' );
		$expires_at     = $this->normalize_access_expiration_input( $expires_at_raw );

		if ( '' === $email || ! is_email( $email ) ) {
			$this->flash( 'error', __( 'Enter a valid email address.', 'smooth-cdn-connector' ) );
			wp_safe_redirect( $this->admin_page_url( $return_page ) );
			exit;
		}

		if ( empty( $asset_options ) ) {
			$this->flash( 'error', __( 'You have no protected assets in this project to assign access to', 'smooth-cdn-connector' ) );
			wp_safe_redirect( $this->admin_page_url( $return_page ) );
			exit;
		}

		if ( '' !== $expires_at_raw && null === $expires_at ) {
			$this->flash( 'error', __( 'Enter a valid expiration date and time.', 'smooth-cdn-connector' ) );
			wp_safe_redirect( $this->admin_page_url( $return_page ) );
			exit;
		}

		$assets_payload = empty( $assets )
			? true
			: array_values(
				array_filter(
					$assets,
					static function ( string $asset ) use ( $asset_options ): bool {
						return isset( $asset_options[ $asset ] );
					}
				)
			);

		$result = $this->client->grant_project_access( $email, $assets_payload, $expires_at );

		if ( empty( $result['success'] ) ) {
			$message = (string) ( $result['message'] ?? __( 'Could not grant access.', 'smooth-cdn-connector' ) );
			$details = trim( (string) ( $result['details'] ?? '' ) );
			if ( '' !== $details && $details !== $message ) {
				$message .= ' (' . $details . ')';
			}

			$this->flash( 'error', $message );
			wp_safe_redirect( $this->admin_page_url( $return_page ) );
			exit;
		}

		$this->flash( 'success', __( 'Access granted.', 'smooth-cdn-connector' ) );
		wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--accesses' ) );
		exit;
	}

	public function handle_revoke_access(): void {
		$this->assert_admin_request( 'smoothcc_revoke_access_action' );
		$return_page = $this->resolve_return_page( 'smooth-cdn-connector--accesses' );

		if ( ! $this->settings->is_connected() ) {
			$this->flash( 'error', __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ) );
			wp_safe_redirect( $this->admin_page_url( $return_page ) );
			exit;
		}

		$access_id = $this->read_post_text_param( 'access_id' );
		if ( '' === $access_id ) {
			$this->flash( 'error', __( 'Access ID is missing.', 'smooth-cdn-connector' ) );
			wp_safe_redirect( $this->admin_page_url( $return_page ) );
			exit;
		}

		$result = $this->client->revoke_project_access( $access_id );
		if ( empty( $result['success'] ) ) {
			$message = (string) ( $result['message'] ?? __( 'Could not revoke access.', 'smooth-cdn-connector' ) );
			$details = trim( (string) ( $result['details'] ?? '' ) );
			if ( '' !== $details && $details !== $message ) {
				$message .= ' (' . $details . ')';
			}

			$this->flash( 'error', $message );
			wp_safe_redirect( $this->admin_page_url( $return_page ) );
			exit;
		}

		$this->flash( 'success', __( 'Access revoked.', 'smooth-cdn-connector' ) );
		wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--accesses' ) );
		exit;
	}

	public function handle_save_collaborator(): void {
		$this->assert_admin_request( 'smoothcc_save_collaborator_action' );
		$return_page     = $this->resolve_return_page( 'smooth-cdn-connector--collaborators' );
		$collaborator_id = $this->read_post_text_param( 'collaborator_id' );
		$email           = sanitize_email( $this->read_post_text_param( 'email' ) );
		$permissions     = [
			'canManageAllFiles'  => '1' === $this->read_post_key_param( 'can_manage_all_files', '0' ),
			'canManageProtected' => '1' === $this->read_post_key_param( 'can_manage_protected', '0' ),
		];

		if ( '' === $collaborator_id && ( '' === $email || ! is_email( $email ) ) ) {
			$this->flash( 'error', __( 'Enter a valid collaborator email address.', 'smooth-cdn-connector' ) );
			wp_safe_redirect( $this->admin_page_url( $return_page ) );
			exit;
		}

		$result = $this->client->save_project_collaborator( $email, $permissions, $collaborator_id );
		if ( empty( $result['success'] ) ) {
			$message = (string) ( $result['message'] ?? __( 'Could not save collaborator.', 'smooth-cdn-connector' ) );
			$details = trim( (string) ( $result['details'] ?? '' ) );
			if ( '' !== $details ) {
				$message .= ' | ' . $details;
			}
			$this->flash( 'error', $message );
			wp_safe_redirect( $this->admin_page_url( $return_page ) );
			exit;
		}

		$this->flash( 'success', '' === $collaborator_id ? __( 'Collaborator added.', 'smooth-cdn-connector' ) : __( 'Collaborator permissions saved.', 'smooth-cdn-connector' ) );
		wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--collaborators' ) );
		exit;
	}

	public function handle_remove_collaborator(): void {
		$this->assert_admin_request( 'smoothcc_remove_collaborator_action' );
		$return_page     = $this->resolve_return_page( 'smooth-cdn-connector--collaborators' );
		$collaborator_id = $this->read_post_text_param( 'collaborator_id' );

		if ( '' === $collaborator_id ) {
			$this->flash( 'error', __( 'Missing collaborator ID.', 'smooth-cdn-connector' ) );
			wp_safe_redirect( $this->admin_page_url( $return_page ) );
			exit;
		}

		$result = $this->client->remove_project_collaborator( $collaborator_id );
		if ( empty( $result['success'] ) ) {
			$message = (string) ( $result['message'] ?? __( 'Could not remove collaborator.', 'smooth-cdn-connector' ) );
			$details = trim( (string) ( $result['details'] ?? '' ) );
			if ( '' !== $details ) {
				$message .= ' | ' . $details;
			}
			$this->flash( 'error', $message );
			wp_safe_redirect( $this->admin_page_url( $return_page ) );
			exit;
		}

		$this->flash( 'success', __( 'Collaborator removed.', 'smooth-cdn-connector' ) );
		wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--collaborators' ) );
		exit;
	}

	public function handle_restore_cdn_asset(): void {
		$this->assert_admin_request( 'smoothcc_restore_cdn_asset_action' );

		$asset_id = $this->read_post_text_param( 'asset_id' );
		$response = $this->client->get_project_assets();
		$assets   = ! empty( $response['success'] ) ? $this->normalize_project_assets_payload( $response['data'] ?? [] ) : [];
		$asset    = $this->find_cdn_asset_by_id( $assets, $asset_id );

		if ( ! is_array( $asset ) || ! $this->is_orphaned_cdn_media_asset( $asset ) ) {
			$this->flash( 'error', __( 'The selected CDN asset is no longer available for restore.', 'smooth-cdn-connector' ) );
			wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--restore-assets' ) );
			exit;
		}

		$restore = $this->restore_cdn_asset_as_media_item( $asset );
		$this->flash(
			empty( $restore['success'] ) ? 'error' : 'success',
			(string) ( $restore['message'] ?? __( 'Asset restored from CDN.', 'smooth-cdn-connector' ) )
		);
		wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--restore-assets' ) );
		exit;
	}

	public function handle_open_protected_asset(): void {
		$this->assert_admin_request( 'smoothcc_open_protected_asset_action' );

		if ( ! $this->settings->is_connected() ) {
			wp_die( esc_html__( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ) );
		}

		$attachment_id = (int) $this->read_request_key_param( 'attachment_id' );
		$target_url    = esc_url_raw( $this->read_request_text_param( 'asset_url' ) );
		$item          = $attachment_id > 0 ? $this->repository->find( $attachment_id ) : null;

		if ( ! is_array( $item ) || empty( $item['is_protected'] ) ) {
			wp_die( esc_html__( 'Protected asset is not available.', 'smooth-cdn-connector' ) );
		}

		$openable_urls = $this->collect_openable_asset_urls( $item );
		if ( empty( $openable_urls ) ) {
			wp_die( esc_html__( 'Protected asset is not available.', 'smooth-cdn-connector' ) );
		}

		if ( '' === $target_url || ! in_array( $target_url, $openable_urls, true ) ) {
			wp_die( esc_html__( 'Protected asset URL is not available.', 'smooth-cdn-connector' ) );
		}

		$api_key = trim( (string) $this->settings->get_access_token() );
		if ( '' === $api_key ) {
			wp_die( esc_html__( 'Could not build Smooth Bundle login form.', 'smooth-cdn-connector' ) );
		}

		$this->render_auto_login_redirect_page( $api_key, $target_url );
	}

	public function handle_upgrade_guest_account(): void {
		$this->assert_admin_request( 'smoothcc_upgrade_guest_account_action' );

		if ( ! $this->settings->is_connected() ) {
			wp_die( esc_html__( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ) );
		}

		$api_key = trim( (string) $this->settings->get_access_token() );
		if ( '' === $api_key ) {
			wp_die( esc_html__( 'Could not build Smooth Bundle login form.', 'smooth-cdn-connector' ) );
		}

		$this->render_auto_login_redirect_page(
			$api_key,
			'/panel/upgrade-guest',
			__( 'Continue to Smooth Bundle', 'smooth-cdn-connector' )
		);
	}

	public function handle_ajax_revoke_access(): void {
		$this->assert_ajax_request();

		if ( ! $this->settings->is_connected() ) {
			wp_send_json_error(
				[
					'message' => __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ),
				],
				400
			);
		}

		$access_id = $this->read_request_text_param( 'access_id' );
		if ( '' === $access_id ) {
			wp_send_json_error(
				[
					'message' => __( 'Access ID is missing.', 'smooth-cdn-connector' ),
				],
				400
			);
		}

		$result = $this->client->revoke_project_access( $access_id );
		if ( empty( $result['success'] ) ) {
			wp_send_json_error(
				[
					'message' => (string) ( $result['message'] ?? __( 'Could not revoke access.', 'smooth-cdn-connector' ) ),
					'details' => (string) ( $result['details'] ?? '' ),
					'code'    => isset( $result['code'] ) ? (int) $result['code'] : 0,
				],
				400
			);
		}

		wp_send_json_success(
			[
				'message' => __( 'Access revoked.', 'smooth-cdn-connector' ),
			]
		);
	}

	public function handle_active_sync_status(): void {
		$this->assert_ajax_request();

		wp_send_json_success( $this->build_active_sync_banner_data() );
	}

	public function handle_ajax_refresh_account_status(): void {
		$this->assert_ajax_request();

		if ( ! $this->settings->is_connected() ) {
			wp_send_json_error(
				[
					'message' => __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ),
				],
				400
			);
		}

		$this->client->clear_cached_status_payload();
		$status_response = $this->client->get_cached_status_payload();
		if ( empty( $status_response['success'] ) || ! isset( $status_response['data'] ) || ! is_array( $status_response['data'] ) ) {
			wp_send_json_error(
				[
					'message' => (string) ( $status_response['message'] ?? __( 'Could not refresh account information.', 'smooth-cdn-connector' ) ),
					'details' => (string) ( $status_response['details'] ?? '' ),
					'code'    => isset( $status_response['code'] ) ? (int) $status_response['code'] : 0,
				],
				400
			);
		}

		$plan       = $this->extract_user_plan_value( $status_response['data'] );
		$plan_value = $this->normalize_user_plan_value( $plan );

		wp_send_json_success(
			[
				'plan'      => $plan,
				'planValue' => null === $plan_value ? '' : $plan_value,
				'planLabel' => $this->map_user_plan_label( $plan ),
				'upgraded'  => null !== $plan_value && $plan_value >= 0,
			]
		);
	}

	public function maybe_handle_media_bulk_action(): void {
		if ( wp_doing_ajax() || ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$page           = $this->read_request_key_param( 'page' );
		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'smooth-cdn-connector--assets' !== $page || 'post' !== strtolower( $request_method ) ) {
			return;
		}

		if ( ! isset( $_POST['smoothcc_bulk_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['smoothcc_bulk_nonce'] ) ), 'smoothcc_media_bulk_action' ) ) {
			return;
		}

		$attachment_ids = $this->read_post_attachment_ids();
		$scope_action   = $this->has_post_flag( 'smoothcc_scope_policy_action' );
		$scope_kind     = $this->read_post_key_param( 'smoothcc_scope_kind' );
		$scope_origin   = $this->read_post_key_param( 'smoothcc_scope_origin_key' );

		if ( isset( $_POST['smoothcc_single_action'] ) ) {
			$single_action = sanitize_text_field( wp_unslash( $_POST['smoothcc_single_action'] ) );
			$parts         = explode( ':', $single_action, 2 );
				$attachment_id = isset( $parts[0] ) ? (int) $parts[0] : 0;
				$action        = isset( $parts[1] ) ? sanitize_key( (string) $parts[1] ) : '';
				if ( 0 !== $attachment_id && in_array( $action, [ 'protect', 'unprotect' ], true ) ) {
					$is_protected = 'protect' === $action;
					$item         = $this->repository->find( $attachment_id );
					$asset_kind   = is_array( $item ) ? sanitize_key( (string) ( $item['asset_kind'] ?? 'media_item' ) ) : '';
					$asset_mode               = sanitize_key( (string) $this->settings->get( 'asset_mode', 'sync_only' ) );
					$force_offload_on_protect = $is_protected && 'sync_rewrite_urls' === $asset_mode;
					$restore_on_unprotect     = ! $is_protected && 'sync_rewrite_urls' === $asset_mode;

					if ( is_array( $item ) && ! empty( $item['syncable'] ) && $this->settings->is_connected() && 'media_item' === $asset_kind ) {
						$direct_protection_asset_ids = $this->collect_item_asset_ids_for_direct_protection_update( $item );
						$is_offloaded_media_item     = ! empty( $item['local_offloaded'] ) && 'uploaded' === trim( (string) ( $item['sync_status'] ?? '' ) );

						if ( $is_offloaded_media_item && ! empty( $direct_protection_asset_ids ) ) {
							if ( $restore_on_unprotect ) {
								$restore        = $this->sync->restore_local_media_files_from_cdn( [ $attachment_id ] );
								$restore_failed = isset( $restore['failed_ids'] ) && in_array( $attachment_id, array_map( 'intval', (array) $restore['failed_ids'] ), true );

								if ( $restore_failed ) {
									$this->flash(
										'error',
										(string) ( $restore['errors'][ $attachment_id ] ?? __( 'Could not restore local media file from Smooth Bundle.', 'smooth-cdn-connector' ) )
									);
									wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--assets' ) );
									exit;
								}
							}

							$protection_update = $this->client->update_assets_protection_bulk( $direct_protection_asset_ids, $is_protected );

							if ( ! empty( $protection_update['success'] ) ) {
								$restore_file_path = trim( (string) ( $item['local_file_path'] ?? '' ) );
								$restore_file_size = ( '' !== $restore_file_path && is_file( $restore_file_path ) ) ? (int) filesize( $restore_file_path ) : (int) ( $item['file_size'] ?? 0 );
								$this->repository->upsert(
									$attachment_id,
									[
										'is_protected'   => $is_protected,
										'local_offloaded' => $restore_on_unprotect ? false : ! empty( $item['local_offloaded'] ),
										'file_size'       => $restore_on_unprotect ? $restore_file_size : (int) ( $item['file_size'] ?? 0 ),
										'last_error'      => '',
									]
								);

								$this->flash(
									'success',
									$restore_on_unprotect
										? __( 'Protected flag removed and local media file restored from Smooth Bundle.', 'smooth-cdn-connector' )
										: (
											$is_protected
												? __( 'Asset marked as protected without re-uploading local files.', 'smooth-cdn-connector' )
												: __( 'Protected flag removed without re-uploading local files.', 'smooth-cdn-connector' )
										)
								);
							} else {
								$error_message = trim( (string) ( $protection_update['message'] ?? __( 'Could not update protected delivery for this asset.', 'smooth-cdn-connector' ) ) );
								$error_details = trim( (string) ( $protection_update['details'] ?? '' ) );
								if ( '' !== $error_details ) {
									$error_message .= ' | ' . $error_details;
								}

								$this->flash( 'error', $error_message );
							}

							wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--assets' ) );
							exit;
						}

						$original_item = $item;
						$restore       = $this->sync->restore_local_media_files_from_cdn( [ $attachment_id ] );
						$restore_failed = isset( $restore['failed_ids'] ) && in_array( $attachment_id, array_map( 'intval', (array) $restore['failed_ids'] ), true );

						if ( $restore_failed ) {
							$this->flash(
								'error',
								(string) ( $restore['errors'][ $attachment_id ] ?? __( 'Could not restore local media file from Smooth Bundle.', 'smooth-cdn-connector' ) )
							);
							wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--assets' ) );
							exit;
						}

						$this->sync->refresh_asset_indexes( [ $attachment_id ] );
						$restored_item      = $this->repository->find( $attachment_id );
						$restored_file_path = is_array( $restored_item ) ? trim( (string) ( $restored_item['local_file_path'] ?? '' ) ) : '';
						if ( '' === $restored_file_path ) {
							$attached_file = get_attached_file( $attachment_id );
							$restored_file_path = is_string( $attached_file ) ? trim( $attached_file ) : '';
						}

						if ( '' === $restored_file_path || ! is_file( $restored_file_path ) ) {
							$this->flash(
								'error',
								__( 'Could not restore the local original media file before updating protected delivery.', 'smooth-cdn-connector' )
							);
							wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--assets' ) );
							exit;
						}

						$this->repository->set_protected_bulk( [ $attachment_id ], $is_protected );
						$this->repository->reset_sync_state( [ $attachment_id ], true );

						$summary = $this->sync->sync_selected_media_items(
							[ $attachment_id ],
							$is_protected ? 'attachment_marked_protected' : 'attachment_unmarked_protected',
							$force_offload_on_protect
						);

						if ( (int) ( $summary['failed'] ?? 0 ) > 0 ) {
							$revert_payload = $original_item;

							$local_file_path = is_array( $item ) ? trim( (string) ( $item['local_file_path'] ?? '' ) ) : '';
							if ( ! empty( $original_item['local_offloaded'] ) && '' !== $local_file_path && is_file( $local_file_path ) ) {
								$revert_payload['local_offloaded'] = false;
								$revert_payload['file_size']       = (int) filesize( $local_file_path );
							}

							$this->repository->upsert( $attachment_id, $revert_payload );

							$error_message = (string) ( $summary['errors'][ $attachment_id ] ?? __( 'Could not update protected delivery for this asset.', 'smooth-cdn-connector' ) );
							$this->flash( 'error', $error_message );
						} elseif ( ! empty( $summary['pending_ids'] ) ) {
							$this->sync->queue_immediate_selected_sync(
								$summary['pending_ids'],
								$is_protected ? 'attachment_marked_protected' : 'attachment_unmarked_protected',
								5,
								$force_offload_on_protect
							);
							$this->flash( 'info', __( 'Protected delivery is being updated. The large file upload will continue in the background.', 'smooth-cdn-connector' ) );
						} else {
							$this->flash(
								'success',
								$force_offload_on_protect
									? __( 'Asset marked as protected, re-uploaded, and offloaded from local storage.', 'smooth-cdn-connector' )
									: (
										$is_protected
											? __( 'Asset marked as protected and re-uploaded with protected delivery.', 'smooth-cdn-connector' )
											: __( 'Protected flag removed and asset re-uploaded with public delivery.', 'smooth-cdn-connector' )
									)
							);
						}
					} elseif ( is_array( $item ) && ! empty( $item['syncable'] ) && $this->settings->is_connected() ) {
						$this->repository->set_protected_bulk( [ $attachment_id ], $is_protected );
						$this->repository->reset_sync_state( [ $attachment_id ], true );
						$this->sync->queue_immediate_selected_sync(
							[ $attachment_id ],
							$is_protected ? 'attachment_marked_protected' : 'attachment_unmarked_protected',
							5
						);

						$this->flash(
							'success',
							$is_protected
								? __( 'Asset marked as protected. Re-upload queued with protected delivery.', 'smooth-cdn-connector' )
								: __( 'Protected flag removed. Re-upload queued with public delivery.', 'smooth-cdn-connector' )
						);
					} else {
						$this->repository->set_protected_bulk( [ $attachment_id ], $is_protected );
						$this->flash(
							'success',
							$is_protected
							? __( 'Asset marked as protected.', 'smooth-cdn-connector' )
							: __( 'Protected flag removed.', 'smooth-cdn-connector' )
					);
				}

				wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--assets' ) );
				exit;
			}

			if ( 0 !== $attachment_id && in_array( $action, [ 'enable', 'disable' ], true ) ) {
				$attachment_ids = [ $attachment_id ];
				$_POST['smoothcc_syncable_action'] = $action;
			}
		}

		if ( isset( $_POST['smoothcc_codebase_entry_action'] ) ) {
			$entry_action = sanitize_text_field( wp_unslash( $_POST['smoothcc_codebase_entry_action'] ) );
			$parts        = explode( ':', $entry_action, 2 );
			$source_key   = isset( $parts[0] ) ? sanitize_key( (string) $parts[0] ) : '';
			$action       = isset( $parts[1] ) ? sanitize_key( (string) $parts[1] ) : '';

			if ( '' !== $source_key && in_array( $action, [ 'enable', 'disable' ], true ) ) {
				$attachment_ids                 = $this->repository->find_ids_by_source_origin_key( $source_key, 'enqueued_asset' );
				$scope_action                   = true;
				$scope_kind                     = 'enqueued_asset';
				$scope_origin                   = $source_key;
				$_POST['smoothcc_syncable_action'] = $action;
			}
		}

		if ( empty( $attachment_ids ) && ! $scope_action ) {
			$this->flash( 'error', __( 'No assets selected.', 'smooth-cdn-connector' ) );
			wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--assets' ) );
			exit;
		}

		$action = isset( $_POST['smoothcc_syncable_action'] ) ? sanitize_key( (string) wp_unslash( $_POST['smoothcc_syncable_action'] ) ) : '';
		if ( ! in_array( $action, [ 'enable', 'disable' ], true ) ) {
			return;
		}

		$syncable = 'enable' === $action;
		if ( ! $syncable ) {
			$this->sync->cancel_active_sync_processes( $attachment_ids );
		}

		$updated  = empty( $attachment_ids ) ? 0 : $this->repository->set_syncable_bulk( $attachment_ids, $syncable );

		if ( $scope_action ) {
			$this->persist_scope_sync_default( $scope_kind, $scope_origin, $syncable );
		}

		if ( $syncable && ! empty( $attachment_ids ) ) {
			$this->repository->reset_sync_state( $attachment_ids );
			$token = $this->create_sync_progress_state( $attachment_ids, $scope_kind, $scope_origin, $scope_action );
			if ( '' === $token ) {
				$this->flash_sync_lock_busy_notice();
				wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--assets' ) );
				exit;
			}
			$url   = add_query_arg(
				[
					'page'       => 'smooth-cdn-connector--sync-progress',
					'sync_token' => $token,
				],
				admin_url( 'admin.php' )
			);
			wp_safe_redirect( $url );
			exit;
		} elseif ( ! $syncable && ! empty( $attachment_ids ) ) {
			$token = $this->create_unsync_progress_state( $attachment_ids, $scope_kind, $scope_origin, $scope_action );
			$url   = add_query_arg(
				[
					'page'         => 'smooth-cdn-connector--unsync-progress',
					'unsync_token' => $token,
				],
				admin_url( 'admin.php' )
			);
			wp_safe_redirect( $url );
			exit;
		}

		$scope_message = $scope_action ? $this->build_scope_sync_policy_message( $scope_kind, $scope_origin, $syncable, $updated ) : '';
		if ( $syncable ) {
			/* translators: %d: number of assets */
			$scope_toggle_message = __( 'Enabled sync for %d assets.', 'smooth-cdn-connector' );
		} else {
			/* translators: %d: number of assets */
			$scope_toggle_message = __( 'Disabled sync for %d assets.', 'smooth-cdn-connector' );
		}

		$this->flash(
			'success',
			'' !== $scope_message
				? $scope_message
				: sprintf(
					$scope_toggle_message,
					$updated
				)
		);
		wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--assets' ) );
		exit;
	}

	public function handle_auth_start(): void {
		$this->assert_ajax_request();

		$mode  = $this->read_post_text_param( 'mode', $this->read_post_text_param( 'connection_mode', 'account' ) );
		$mode  = in_array( $mode, [ 'account', 'guest' ], true ) ? $mode : 'account';
		$guest = 'guest' === $mode;
		$this->settings->update(
			[
				'connection_mode' => $mode,
			]
		);
		$label = $this->build_project_label();
		$auth  = $this->client->start_cli_auth( $guest, $this->has_post_flag( 'privacy_accepted' ), $label );

		if ( empty( $auth['success'] ) ) {
			wp_send_json_error( $this->build_api_error_payload( $auth, __( 'Could not start login flow.', 'smooth-cdn-connector' ) ) );
		}

		$session_key = sanitize_key( wp_generate_password( 20, false, false ) );
		if ( '' === $session_key ) {
			$session_key = md5( uniqid( 'smoothcc_auth_', true ) );
		}

		set_transient(
			$this->auth_transient_key( $session_key ),
			[
				'key_id' => (string) ( $auth['key_id'] ?? '' ),
				'mode'   => $mode,
				'wizard' => $this->has_post_flag( 'wizard' ),
			],
			15 * MINUTE_IN_SECONDS
		);

		wp_send_json_success(
			[
				'sessionKey'          => $session_key,
				'key_id'              => (string) ( $auth['key_id'] ?? '' ),
				'verification_url'    => (string) ( $auth['verification_url'] ?? '' ),
				'should_open_browser' => ! empty( $auth['should_open_browser'] ),
				'status'              => __( 'Waiting for Smooth Bundle authentication…', 'smooth-cdn-connector' ),
				'redirectUrl'         => $this->has_post_flag( 'wizard' ) ? $this->wizard_step_url( 'mode' ) : '',
			]
		);
	}

	public function handle_auth_poll(): void {
		$this->assert_ajax_request();

		$session_key = $this->read_post_text_param( 'session_key' );
		if ( '' === $session_key ) {
			wp_send_json_error( [ 'message' => __( 'No active login session. Start login again.', 'smooth-cdn-connector' ) ] );
		}

		$session = get_transient( $this->auth_transient_key( $session_key ) );
		if ( ! is_array( $session ) ) {
			wp_send_json_error( [ 'message' => __( 'Login session expired. Start login again.', 'smooth-cdn-connector' ) ] );
		}

		$poll = $this->client->poll_cli_auth( (string) ( $session['key_id'] ?? '' ) );
		if ( empty( $poll['success'] ) ) {
			wp_send_json_error( $this->build_api_error_payload( $poll, __( 'Polling failed.', 'smooth-cdn-connector' ) ) );
		}

		$status = (string) ( $poll['status'] ?? '' );

		if ( 'pending' === $status ) {
			wp_send_json_success(
				[
					'complete' => false,
					'status'   => 'pending',
				]
			);
		}

		if ( in_array( $status, [ 'expired', 'already_active', 'unknown_state' ], true ) ) {
			delete_transient( $this->auth_transient_key( $session_key ) );
			wp_send_json_success(
				[
					'complete' => false,
					'status'   => $status,
				]
			);
		}

		if ( ! in_array( $status, [ 'active', 'approved' ], true ) ) {
			delete_transient( $this->auth_transient_key( $session_key ) );
			wp_send_json_success(
				[
					'complete'   => false,
					'status'     => 'unknown_state',
					'raw_status' => $status,
				]
			);
		}

		$api_key = trim( (string) ( $poll['api_key'] ?? '' ) );
		if ( '' === $api_key ) {
			wp_send_json_error( [ 'message' => __( 'API key missing in login response.', 'smooth-cdn-connector' ) ] );
		}

		$activate = $this->client->activate_cli_token( $api_key, (string) ( $session['mode'] ?? 'account' ) );
		delete_transient( $this->auth_transient_key( $session_key ) );

		if ( empty( $activate['success'] ) ) {
			wp_send_json_error( $this->build_api_error_payload( $activate, __( 'Could not activate session.', 'smooth-cdn-connector' ) ) );
		}

		$this->flash( 'success', __( 'Connected to Smooth Bundle.', 'smooth-cdn-connector' ) );

		wp_send_json_success(
			[
				'complete'    => true,
				'status'      => 'active',
				'redirectUrl' => ! empty( $session['wizard'] ) ? $this->wizard_step_url( 'mode' ) : $this->admin_page_url( 'smooth-cdn-connector--settings' ),
			]
		);
	}

	public function handle_sync_process_chunk(): void {
		$this->assert_ajax_request();

		$sync_token = $this->read_post_key_param( 'sync_token' );
		if ( '' === $sync_token ) {
			wp_send_json_error( [ 'message' => __( 'Invalid sync token.', 'smooth-cdn-connector' ) ] );
		}

		$state = $this->get_sync_progress_state( $sync_token );
		if ( ! is_array( $state ) ) {
			wp_send_json_error( [ 'message' => __( 'Sync session expired. Start sync again.', 'smooth-cdn-connector' ) ] );
		}

		if ( 'complete' === (string) ( $state['status'] ?? '' ) ) {
			wp_send_json_success( $this->build_sync_progress_response( $state, true ) );
		}

		if ( ! $this->ensure_sync_progress_lock( $state ) ) {
			wp_send_json_error( [ 'message' => __( "There's background sync process pending.", 'smooth-cdn-connector' ) ] );
		}

		if ( empty( $state['summary_built'] ) ) {
			$this->initialize_sync_progress_summary( $state );
			$this->set_sync_progress_state( $sync_token, $state );
			wp_send_json_success( $this->build_sync_progress_response( $state, 'complete' === (string) ( $state['status'] ?? '' ) ) );
		}

		$upload_remaining = isset( $state['upload_remaining_ids'] ) && is_array( $state['upload_remaining_ids'] ) ? array_values( array_map( 'intval', $state['upload_remaining_ids'] ) ) : [];
		if ( ! empty( $upload_remaining ) ) {
			$chunk_ids = $this->select_sync_upload_chunk_ids( $upload_remaining );
			if ( empty( $chunk_ids ) ) {
				$chunk_ids = [ (int) reset( $upload_remaining ) ];
			}
			$chunk_map = array_fill_keys( array_map( 'intval', $chunk_ids ), true );
			$state['upload_remaining_ids'] = array_values(
				array_filter(
					$upload_remaining,
					static function ( int $attachment_id ) use ( $chunk_map ): bool {
						return ! isset( $chunk_map[ $attachment_id ] );
					}
				)
			);
			$state['phase']                = 'upload';

			try {
				$summary = $this->sync->sync_selected_media_items( $chunk_ids, 'manual_sync' );
			} catch ( \Throwable $e ) {
				$summary = [
					'processed' => count( $chunk_ids ),
					'synced'    => 0,
					'failed'    => count( $chunk_ids ),
					'skipped'   => 0,
					'errors'    => [
						sprintf(
							/* translators: %s: error message. */
							__( 'Sync chunk failed: %s', 'smooth-cdn-connector' ),
							$e->getMessage()
						),
					],
				];
			}

			$pending_ids = array_values( array_intersect( $chunk_ids, $summary['pending_ids'] ?? [] ) );
			$state['upload_remaining_ids'] = array_values( array_unique( array_merge( $pending_ids, $state['upload_remaining_ids'] ) ) );
			$state['processed'] += count( $chunk_ids ) - count( $pending_ids );
			$state['synced']    += (int) ( $summary['synced'] ?? 0 );
			$state['failed']    += (int) ( $summary['failed'] ?? 0 );
			$state['skipped']   += (int) ( $summary['skipped'] ?? 0 );
			$state['errors']    = array_values( array_unique( array_merge( (array) ( $state['errors'] ?? [] ), array_values( (array) ( $summary['errors'] ?? [] ) ) ) ) );
			$state['status']    = $this->sync_progress_has_remaining_work( $state ) ? 'running' : 'complete';

			if ( 'complete' === $state['status'] ) {
				$this->mark_sync_progress_completed( $state );
				$this->maybe_flash_sync_progress_summary( $state );
			}

			$this->set_sync_progress_state( $sync_token, $state );
			wp_send_json_success( $this->build_sync_progress_response( $state, 'complete' === $state['status'] ) );
		}

		$download_remaining = isset( $state['download_remaining_assets'] ) && is_array( $state['download_remaining_assets'] ) ? array_values( $state['download_remaining_assets'] ) : [];
		if ( ! empty( $download_remaining ) ) {
			$asset = array_shift( $download_remaining );
			$state['download_remaining_assets'] = $download_remaining;
			$state['phase']                     = 'download';
			++$state['processed'];

			if ( is_array( $asset ) ) {
				$restore = $this->restore_cdn_asset_as_media_item( $asset, true, true );
				if ( empty( $restore['success'] ) ) {
					++$state['failed'];
					$message = trim( (string) ( $restore['message'] ?? __( 'Could not restore asset from Smooth Bundle.', 'smooth-cdn-connector' ) ) );
					if ( '' !== $message ) {
						$state['errors'][] = $message;
					}
				} else {
					++$state['downloaded'];
				}
			} else {
				++$state['skipped'];
			}

			$state['errors'] = array_values( array_unique( (array) ( $state['errors'] ?? [] ) ) );
			$state['status'] = $this->sync_progress_has_remaining_work( $state ) ? 'running' : 'complete';

			if ( 'complete' === $state['status'] ) {
				$this->mark_sync_progress_completed( $state );
				$this->maybe_flash_sync_progress_summary( $state );
			}

			$this->set_sync_progress_state( $sync_token, $state );
			wp_send_json_success( $this->build_sync_progress_response( $state, 'complete' === $state['status'] ) );
		}

		$state['status'] = 'complete';
		$this->mark_sync_progress_completed( $state );
		$this->maybe_flash_sync_progress_summary( $state );

		$this->set_sync_progress_state( $sync_token, $state );

		wp_send_json_success( $this->build_sync_progress_response( $state, true ) );
	}

	public function handle_purge_process_chunk(): void {
		$this->assert_ajax_request();

		$purge_token = $this->read_post_key_param( 'purge_token' );
		if ( '' === $purge_token ) {
			wp_send_json_error( [ 'message' => __( 'Invalid purge token.', 'smooth-cdn-connector' ) ] );
		}

		$state = $this->get_purge_progress_state( $purge_token );
		if ( ! is_array( $state ) ) {
			wp_send_json_error( [ 'message' => __( 'Purge session expired. Start purge again.', 'smooth-cdn-connector' ) ] );
		}

		$purge_ids = isset( $state['remaining_ids'] ) && is_array( $state['remaining_ids'] ) ? $state['remaining_ids'] : [];
		$this->cancel_background_sync_for_purge( $purge_ids );
		$this->disable_connector_sync_for_purge();

		$remaining_ids = isset( $state['remaining_ids'] ) && is_array( $state['remaining_ids'] ) ? array_values( $state['remaining_ids'] ) : [];
		if ( empty( $remaining_ids ) ) {
			$state['status'] = 'complete';
			$this->clear_connector_asset_cache();
			$this->maybe_flash_purge_progress_summary( $state );
			$this->set_purge_progress_state( $purge_token, $state );
			wp_send_json_success( $this->build_purge_progress_response( $state, true ) );
		}

		$chunk_ids      = array_slice( $remaining_ids, 0, self::PURGE_PROGRESS_CHUNK_SIZE );
		$remaining      = array_slice( $remaining_ids, self::PURGE_PROGRESS_CHUNK_SIZE );
		$asset_targets  = $this->repository->get_uploaded_asset_targets( $chunk_ids );
		$delete         = empty( $asset_targets ) ? [ 'success' => true, 'deleted' => 0 ] : $this->client->delete_assets_bulk( $asset_targets );
		$deleted_assets = max( 0, (int) ( $delete['deleted'] ?? 0 ) );
		$failed_assets  = max( 0, count( $asset_targets ) - $deleted_assets );

		$state['processed'] += count( $chunk_ids );
		$state['deleted']   += $deleted_assets;
		$this->purge_connector_asset_state( $chunk_ids );
		$state['disabled']  += count( $chunk_ids );

		if ( empty( $delete['success'] ) ) {
			$state['failed'] += $failed_assets;
			$state['errors'][] = (string) ( $delete['message'] ?? __( 'Could not purge Smooth Bundle assets.', 'smooth-cdn-connector' ) );
		}

		$state['remaining_ids'] = $remaining;
		$state['status']        = empty( $remaining ) ? 'complete' : 'running';

		if ( 'complete' === $state['status'] ) {
			$this->clear_connector_asset_cache();
			$this->maybe_flash_purge_progress_summary( $state );
		}

		$this->set_purge_progress_state( $purge_token, $state );
		wp_send_json_success( $this->build_purge_progress_response( $state, 'complete' === $state['status'] ) );
	}

	public function handle_unsync_process_chunk(): void {
		$this->assert_ajax_request();

		$unsync_token = $this->read_post_key_param( 'unsync_token' );
		if ( '' === $unsync_token ) {
			wp_send_json_error( [ 'message' => __( 'Invalid unsync token.', 'smooth-cdn-connector' ) ] );
		}

		$state = $this->get_unsync_progress_state( $unsync_token );
		if ( ! is_array( $state ) ) {
			wp_send_json_error( [ 'message' => __( 'Unsync session expired. Start unsync again.', 'smooth-cdn-connector' ) ] );
		}

		$remaining_ids = isset( $state['remaining_ids'] ) && is_array( $state['remaining_ids'] ) ? array_values( $state['remaining_ids'] ) : [];
		if ( empty( $remaining_ids ) ) {
			$state['status'] = 'complete';
			$this->maybe_flash_unsync_progress_summary( $state );
			$this->set_unsync_progress_state( $unsync_token, $state );
			wp_send_json_success( $this->build_unsync_progress_response( $state, true ) );
		}

		$chunk_ids         = array_slice( $remaining_ids, 0, self::UNSYNC_PROGRESS_CHUNK_SIZE );
		$remaining         = array_slice( $remaining_ids, self::UNSYNC_PROGRESS_CHUNK_SIZE );
		$chunk_items       = $this->repository->find_by_ids( $chunk_ids );
		$media_chunk_ids   = [];
		$codebase_chunk_ids = [];

		foreach ( $chunk_items as $chunk_item ) {
			$chunk_item_id = (int) ( $chunk_item['attachment_id'] ?? 0 );
			if ( $chunk_item_id <= 0 ) {
				continue;
			}

			$asset_kind = sanitize_key( (string) ( $chunk_item['asset_kind'] ?? 'media_item' ) );
			if ( 'media_item' === $asset_kind ) {
				$media_chunk_ids[] = $chunk_item_id;
			} else {
				$codebase_chunk_ids[] = $chunk_item_id;
			}
		}

		$restore              = empty( $media_chunk_ids ) ? [ 'failed_ids' => [], 'errors' => [] ] : $this->sync->restore_local_media_files_from_cdn( $media_chunk_ids );
		$failed_restore_ids   = isset( $restore['failed_ids'] ) && is_array( $restore['failed_ids'] ) ? array_values( array_map( 'intval', $restore['failed_ids'] ) ) : [];
		$successful_media_ids = array_values( array_diff( $media_chunk_ids, $failed_restore_ids ) );
		$successful_chunk_ids = array_values( array_unique( array_merge( $successful_media_ids, $codebase_chunk_ids ) ) );
		$asset_targets         = $this->repository->get_uploaded_asset_targets( $successful_chunk_ids );
		$delete_succeeded      = true;
		$delete_failed_message = '';
		$deleted_assets        = 0;

		if ( ! empty( $failed_restore_ids ) ) {
			$state['failed'] += count( $failed_restore_ids );

			$restore_errors = isset( $restore['errors'] ) && is_array( $restore['errors'] ) ? $restore['errors'] : [];
			foreach ( $failed_restore_ids as $failed_restore_id ) {
				$error_message = trim( (string) ( $restore_errors[ $failed_restore_id ] ?? __( 'Could not restore local media file from Smooth Bundle.', 'smooth-cdn-connector' ) ) );
				if ( '' !== $error_message ) {
					$state['errors'][] = $error_message;
				}
			}
		}

		if ( ! empty( $successful_chunk_ids ) && ! empty( $asset_targets ) ) {
			$delete         = $this->client->delete_assets_bulk( $asset_targets );
			$deleted_assets = max( 0, (int) ( $delete['deleted'] ?? 0 ) );
			if ( empty( $delete['success'] ) ) {
				$delete_succeeded      = false;
				$delete_failed_message = trim( (string) ( $delete['message'] ?? __( 'Could not delete assets from Smooth Bundle.', 'smooth-cdn-connector' ) ) );
				$delete_failed_details = trim( (string) ( $delete['details'] ?? '' ) );
				if ( '' !== $delete_failed_details ) {
					$delete_failed_message .= ' | ' . $delete_failed_details;
				}
			}
		}

		if ( $delete_succeeded ) {
			if ( ! empty( $successful_chunk_ids ) ) {
				$this->repository->set_protected_bulk( $successful_chunk_ids, false );
				$this->repository->set_syncable_bulk( $successful_chunk_ids, false );
				$this->repository->reset_sync_state( $successful_chunk_ids );
			}
			$state['processed'] += count( $chunk_ids );
			$state['deleted']   += $deleted_assets;
			$state['disabled']  += count( $successful_chunk_ids );
		} else {
			$state['processed'] += count( $chunk_ids );
			$state['deleted']   += $deleted_assets;
			$state['failed']    += count( $successful_chunk_ids );
			$state['errors'][]  = $delete_failed_message;
		}

		$state['remaining_ids'] = $remaining;
		$state['status']        = empty( $remaining ) ? 'complete' : 'running';

		if ( 'complete' === $state['status'] ) {
			$this->maybe_flash_unsync_progress_summary( $state );
		}

		$this->set_unsync_progress_state( $unsync_token, $state );
		wp_send_json_success( $this->build_unsync_progress_response( $state, 'complete' === $state['status'] ) );
	}

	public function handle_restore_process_chunk(): void {
		$this->assert_ajax_request();

		$restore_token = $this->read_post_key_param( 'restore_token' );
		if ( '' === $restore_token ) {
			wp_send_json_error( [ 'message' => __( 'Invalid restore token.', 'smooth-cdn-connector' ) ] );
		}

		$state = $this->get_restore_progress_state( $restore_token );
		if ( ! is_array( $state ) ) {
			wp_send_json_error( [ 'message' => __( 'Restore session expired. Start restore again.', 'smooth-cdn-connector' ) ] );
		}

		$remaining_ids = isset( $state['remaining_ids'] ) && is_array( $state['remaining_ids'] ) ? array_values( $state['remaining_ids'] ) : [];
		if ( empty( $remaining_ids ) ) {
			$state['status'] = 'complete';
			$this->maybe_flash_restore_progress_summary( $state );
			$this->set_restore_progress_state( $restore_token, $state );
			wp_send_json_success( $this->build_restore_progress_response( $state, true ) );
		}

		$chunk_ids   = array_slice( $remaining_ids, 0, self::RESTORE_PROGRESS_CHUNK_SIZE );
		$remaining   = array_slice( $remaining_ids, self::RESTORE_PROGRESS_CHUNK_SIZE );
		$restore     = $this->sync->restore_local_media_files_from_cdn( $chunk_ids );
		$failed_ids  = isset( $restore['failed_ids'] ) && is_array( $restore['failed_ids'] ) ? array_values( array_map( 'intval', $restore['failed_ids'] ) ) : [];
		$errors      = isset( $restore['errors'] ) && is_array( $restore['errors'] ) ? $restore['errors'] : [];

		$state['processed'] += count( $chunk_ids );
		$state['restored']  += max( 0, (int) ( $restore['restored_files'] ?? 0 ) );
		$state['failed']    += count( $failed_ids );

		foreach ( $failed_ids as $failed_id ) {
			$error_message = trim( (string) ( $errors[ $failed_id ] ?? __( 'Could not restore local media file from Smooth Bundle.', 'smooth-cdn-connector' ) ) );
			if ( '' !== $error_message ) {
				$state['errors'][] = $error_message;
			}
		}

		$state['remaining_ids'] = $remaining;
		$state['status']        = empty( $remaining ) ? 'complete' : 'running';

		if ( 'complete' === $state['status'] ) {
			$this->maybe_flash_restore_progress_summary( $state );
		}

		$this->set_restore_progress_state( $restore_token, $state );
		wp_send_json_success( $this->build_restore_progress_response( $state, 'complete' === $state['status'] ) );
	}

	private function create_sync_progress_state( array $attachment_ids, string $scope_kind = '', string $scope_origin = '', bool $scope_action = false ): string {
		$token = sanitize_key( wp_generate_password( 32, false, false ) );
		if ( '' === $token ) {
			$token = md5( uniqid( 'smoothcc_sync_', true ) );
		}

		$lock_owner = 'manual_' . $token;
		if ( ! $this->sync->acquire_sync_lock( $lock_owner, 'manual_sync' ) ) {
			return '';
		}

		$this->set_sync_progress_state(
			$token,
			[
				'remaining_ids' => array_values( array_map( 'intval', $attachment_ids ) ),
				'total'         => count( $attachment_ids ),
				'processed'     => 0,
				'synced'        => 0,
				'failed'        => 0,
				'skipped'       => 0,
				'downloaded'    => 0,
				'errors'        => [],
				'status'        => 'pending',
				'cdn_assets_initialized' => false,
				'remaining_cdn_assets'   => [],
				'last_sync_cutoff'       => $this->resolve_last_sync_cutoff(),
				'sync_started_at'        => time(),
				'sync_lock_owner'        => $lock_owner,
				'scope_kind'    => sanitize_key( $scope_kind ),
				'scope_origin'  => sanitize_key( $scope_origin ),
				'scope_action'  => $scope_action,
			]
		);

		return $token;
	}

	private function ensure_sync_progress_lock( array $state ): bool {
		$lock_owner = sanitize_key( (string) ( $state['sync_lock_owner'] ?? '' ) );
		if ( '' === $lock_owner ) {
			return false;
		}

		if ( $this->sync->refresh_sync_lock( $lock_owner ) ) {
			return true;
		}

		return $this->sync->acquire_sync_lock( $lock_owner, 'manual_sync' );
	}

	private function release_sync_progress_lock( array $state ): void {
		$lock_owner = sanitize_key( (string) ( $state['sync_lock_owner'] ?? '' ) );
		if ( '' !== $lock_owner ) {
			$this->sync->release_sync_lock( $lock_owner );
		}
	}

	private function select_sync_upload_chunk_ids( array $attachment_ids ): array {
		$chunk            = [];
		$bytes            = 0;
		$chunk_asset_kind = '';
		$items            = $this->repository->find_by_ids( $attachment_ids );
		$items_by_id = [];

		foreach ( $items as $item ) {
			$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
			if ( $attachment_id > 0 ) {
				$items_by_id[ $attachment_id ] = $item;
			}
		}

		foreach ( $attachment_ids as $attachment_id ) {
			$attachment_id = (int) $attachment_id;
			if ( $attachment_id <= 0 ) {
				continue;
			}

			$item      = isset( $items_by_id[ $attachment_id ] ) && is_array( $items_by_id[ $attachment_id ] ) ? $items_by_id[ $attachment_id ] : [];
			$asset_kind = sanitize_key( (string) ( $item['asset_kind'] ?? 'media_item' ) );
			$asset_kind = 'enqueued_asset' === $asset_kind ? 'enqueued_asset' : 'media_item';
			$file_path = trim( (string) ( $item['local_file_path'] ?? '' ) );
			$file_size = '' !== $file_path && is_file( $file_path ) ? (int) filesize( $file_path ) : (int) ( $item['file_size'] ?? 0 );
			$max_items = 'enqueued_asset' === $asset_kind ? self::SYNC_PROGRESS_CODEBASE_CHUNK_SIZE : self::SYNC_PROGRESS_CHUNK_SIZE;
			// Allow a slow Playground upload to finish within the progress request timeout.
			if ( defined( 'USE_FETCH_FOR_REQUESTS' ) && USE_FETCH_FOR_REQUESTS ) {
				$max_items = 1;
			}

			if (
				! empty( $chunk )
				&& (
					$asset_kind !== $chunk_asset_kind
					|| count( $chunk ) >= $max_items
					|| ( $bytes + $file_size ) > self::SYNC_PROGRESS_CHUNK_BYTES
				)
			) {
				break;
			}

			$chunk_asset_kind = $asset_kind;
			$chunk[]          = $attachment_id;
			$bytes           += max( 0, $file_size );
		}

		return $chunk;
	}

	private function flash_sync_lock_busy_notice(): void {
		$lock       = $this->sync->get_active_sync_lock();
		$source     = is_array( $lock ) ? sanitize_key( (string) ( $lock['source'] ?? '' ) ) : '';
		$expires_at = is_array( $lock ) ? (int) ( $lock['expires_at'] ?? 0 ) : 0;
		$expires_in = $expires_at > time() ? $this->format_lock_expiration_duration_en( max( 0, $expires_at - time() ) ) : '';
		$message    = 'auto_sync' === $source
			? __( 'Background asset sync is already running.', 'smooth-cdn-connector' )
			: __( 'Asset sync is already running. You can follow the current process in the banner above.', 'smooth-cdn-connector' );

		if ( '' !== $expires_in ) {
			$message .= ' ' . sprintf(
				/* translators: %s: relative lock expiration time. */
				__( 'If it gets stuck, the lock will expire automatically in %s.', 'smooth-cdn-connector' ),
				$expires_in
			);
		}

		$this->flash(
			'warning',
			$message
		);
	}

	private function create_purge_progress_state( array $attachment_ids ): string {
		$token = sanitize_key( wp_generate_password( 32, false, false ) );
		if ( '' === $token ) {
			$token = md5( uniqid( 'smoothcc_purge_', true ) );
		}

		$this->set_purge_progress_state(
			$token,
			[
				'remaining_ids' => array_values( array_map( 'intval', $attachment_ids ) ),
				'total'         => count( $attachment_ids ),
				'processed'     => 0,
				'deleted'       => 0,
				'disabled'      => 0,
				'failed'        => 0,
				'errors'        => [],
				'status'        => 'pending',
			]
		);

		return $token;
	}

	private function initialize_sync_progress_summary( array &$state ): void {
		$remaining_ids = isset( $state['remaining_ids'] ) && is_array( $state['remaining_ids'] ) ? array_values( $state['remaining_ids'] ) : [];

		try {
			$summary = $this->sync->build_sync_plan_summary( $remaining_ids, 'manual_sync' );
		} catch ( \Throwable $e ) {
			$state['remaining_ids']              = [];
			$state['upload_remaining_ids']       = [];
			$state['download_remaining_assets']  = [];
			$state['processed']                  = 0;
			$state['total']                      = 0;
			$state['failed']                     += 1;
			$state['status']                     = 'complete';
			$state['summary_built']              = true;
			$state['errors']                     = array_values(
				array_unique(
					array_merge(
						(array) ( $state['errors'] ?? [] ),
						[
							sprintf(
								/* translators: %s: error message. */
								__( 'Sync summary failed: %s', 'smooth-cdn-connector' ),
								$e->getMessage()
							),
						]
					)
				)
			);
			return;
		}

		$assets_to_upload   = isset( $summary['assets_to_upload'] ) && is_array( $summary['assets_to_upload'] ) ? $summary['assets_to_upload'] : [];
		$assets_to_download = isset( $summary['assets_to_download'] ) && is_array( $summary['assets_to_download'] ) ? $summary['assets_to_download'] : [];
		$upload_ids         = [];
		$download_assets    = [];

		foreach ( $assets_to_upload as $asset_row ) {
			if ( ! is_array( $asset_row ) ) {
				continue;
			}

			$attachment_id = (int) ( $asset_row['attachment_id'] ?? 0 );
			if ( 0 !== $attachment_id ) {
				$upload_ids[ $attachment_id ] = $attachment_id;
			}
		}

		foreach ( $assets_to_download as $asset_row ) {
			if ( ! is_array( $asset_row ) || ! isset( $asset_row['cdn_asset'] ) || ! is_array( $asset_row['cdn_asset'] ) ) {
				continue;
			}

			$download_assets[] = $asset_row['cdn_asset'];
		}

		$state['remaining_ids']             = [];
		$state['upload_remaining_ids']      = array_values( $upload_ids );
		$state['download_remaining_assets'] = $download_assets;
		$state['processed']                 = 0;
		$state['total']                     = count( $upload_ids ) + count( $download_assets );
		$state['synced']                    = 0;
		$state['downloaded']                = 0;
		$state['failed']                    = (int) ( $summary['failed'] ?? 0 );
		$state['skipped']                   = (int) ( $summary['skipped'] ?? 0 );
		$state['errors']                    = array_values( array_unique( array_merge( (array) ( $state['errors'] ?? [] ), array_values( (array) ( $summary['errors'] ?? [] ) ) ) ) );
		$state['status']                    = ( empty( $upload_ids ) && empty( $download_assets ) ) ? 'complete' : 'running';
		$state['phase']                     = empty( $upload_ids ) ? ( empty( $download_assets ) ? 'complete' : 'download' ) : 'upload';
		$state['summary_built']             = true;
		$state['assets_to_upload']          = $assets_to_upload;
		$state['assets_to_download']        = $assets_to_download;
		$state['assets_skipped']            = isset( $summary['assets_skipped'] ) && is_array( $summary['assets_skipped'] ) ? $summary['assets_skipped'] : [];

		if ( 'complete' === $state['status'] ) {
			$this->mark_sync_progress_completed( $state );
			$this->maybe_flash_sync_progress_summary( $state );
		}
	}

	private function sync_progress_has_remaining_work( array $state ): bool {
		$upload_remaining   = isset( $state['upload_remaining_ids'] ) && is_array( $state['upload_remaining_ids'] ) ? $state['upload_remaining_ids'] : [];
		$download_remaining = isset( $state['download_remaining_assets'] ) && is_array( $state['download_remaining_assets'] ) ? $state['download_remaining_assets'] : [];

		return ! empty( $upload_remaining ) || ! empty( $download_remaining );
	}

	private function maybe_initialize_sync_download_queue( array &$state ): void {
		if ( ! empty( $state['cdn_assets_initialized'] ) ) {
			return;
		}

		$state['cdn_assets_initialized'] = true;
		$state['remaining_cdn_assets']   = [];

		$response = $this->client->get_project_assets();
		if ( empty( $response['success'] ) ) {
			$message = trim( (string) ( $response['message'] ?? __( 'Could not fetch Smooth Bundle assets for reverse sync.', 'smooth-cdn-connector' ) ) );
			if ( '' !== $message ) {
				$state['errors'][] = $message;
			}
			return;
		}

		$assets = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [];
		if ( isset( $assets['data'] ) && is_array( $assets['data'] ) ) {
			$assets = $assets['data'];
		} elseif ( isset( $assets['assets'] ) && is_array( $assets['assets'] ) ) {
			$assets = $assets['assets'];
		}

		if ( empty( $assets ) ) {
			return;
		}

		$cdn_assets = $this->get_orphaned_cdn_media_assets( $assets );
		$cutoff     = trim( (string) ( $state['last_sync_cutoff'] ?? '' ) );
		if ( '' !== $cutoff ) {
			$cdn_assets = array_values(
				array_filter(
					$cdn_assets,
					function ( array $asset ) use ( $cutoff ): bool {
						return $this->cdn_asset_was_added_after_sync_cutoff( $asset, $cutoff );
					}
				)
			);
		}

		if ( empty( $cdn_assets ) ) {
			return;
		}

		$state['remaining_cdn_assets'] = $cdn_assets;
		$state['total']                = (int) ( $state['total'] ?? 0 ) + count( $cdn_assets );
	}

	private function mark_sync_progress_completed( array &$state ): void {
		if ( ! empty( $state['last_sync_updated'] ) ) {
			$this->release_sync_progress_lock( $state );
			return;
		}

		if ( (int) ( $state['synced'] ?? 0 ) <= 0 && (int) ( $state['downloaded'] ?? 0 ) <= 0 ) {
			$this->release_sync_progress_lock( $state );
			return;
		}

		$completed_at = time();

		$this->settings->update(
			[
				'last_sync'           => wp_date( 'Y-m-d H:i:s', $completed_at ),
				'last_sync_timestamp' => $completed_at,
			]
		);
		$state['last_sync_updated'] = true;
		$this->client->clear_cached_status_payload();
		$this->release_sync_progress_lock( $state );
	}

	private function resolve_last_sync_cutoff(): string {
		$timestamp = (int) $this->settings->get( 'last_sync_timestamp', 0 );
		if ( $timestamp > 0 ) {
			return (string) $timestamp;
		}

		return trim( (string) $this->settings->get( 'last_sync', '' ) );
	}

	private function create_unsync_progress_state( array $attachment_ids, string $scope_kind, string $scope_origin, bool $scope_action ): string {
		$token = sanitize_key( wp_generate_password( 32, false, false ) );
		if ( '' === $token ) {
			$token = md5( uniqid( 'smoothcc_unsync_', true ) );
		}

		$this->set_unsync_progress_state(
			$token,
			[
				'remaining_ids' => array_values( array_map( 'intval', $attachment_ids ) ),
				'total'         => count( $attachment_ids ),
				'processed'     => 0,
				'deleted'       => 0,
				'disabled'      => 0,
				'failed'        => 0,
				'errors'        => [],
				'status'        => 'pending',
				'scope_kind'    => sanitize_key( $scope_kind ),
				'scope_origin'  => sanitize_key( $scope_origin ),
				'scope_action'  => $scope_action,
			]
		);

		return $token;
	}

	private function create_restore_progress_state( array $attachment_ids, string $settings_saved_message ): string {
		$token = sanitize_key( wp_generate_password( 32, false, false ) );
		if ( '' === $token ) {
			$token = md5( uniqid( 'smoothcc_restore_', true ) );
		}

		$this->set_restore_progress_state(
			$token,
			[
				'remaining_ids'          => array_values( array_map( 'intval', $attachment_ids ) ),
				'total'                  => count( $attachment_ids ),
				'processed'              => 0,
				'restored'               => 0,
				'failed'                 => 0,
				'errors'                 => [],
				'status'                 => 'pending',
				'settings_saved_message' => $settings_saved_message,
			]
		);

		return $token;
	}

	private function build_sync_progress_response( array $state, bool $complete ): array {
		$total     = max( 0, (int) ( $state['total'] ?? 0 ) );
		$processed = max( 0, (int) ( $state['processed'] ?? 0 ) );
		$remaining = max( 0, $total - $processed );
		$progress  = $total > 0 ? min( 100, (int) floor( ( $processed / $total ) * 100 ) ) : 100;

		return [
			'complete'  => $complete,
			'status'    => (string) ( $state['status'] ?? 'pending' ),
			'total'     => $total,
			'remaining' => $remaining,
			'processed' => $processed,
			'progress'  => $progress,
			'synced'    => (int) ( $state['synced'] ?? 0 ),
			'downloaded' => (int) ( $state['downloaded'] ?? 0 ),
			'failed'    => (int) ( $state['failed'] ?? 0 ),
			'skipped'   => (int) ( $state['skipped'] ?? 0 ),
			'phase'     => (string) ( $state['phase'] ?? '' ),
			'errors'    => array_values( (array) ( $state['errors'] ?? [] ) ),
			'redirectUrl' => $complete ? $this->admin_page_url( 'smooth-cdn-connector--assets' ) : '',
		];
	}

	private function build_purge_progress_response( array $state, bool $complete ): array {
		$total     = max( 0, (int) ( $state['total'] ?? 0 ) );
		$processed = max( 0, (int) ( $state['processed'] ?? 0 ) );
		$remaining = max( 0, $total - $processed );
		$progress  = $total > 0 ? min( 100, (int) floor( ( $processed / $total ) * 100 ) ) : 100;

		return [
			'complete'  => $complete,
			'status'    => (string) ( $state['status'] ?? 'pending' ),
			'total'     => $total,
			'processed' => $processed,
			'remaining' => $remaining,
			'progress'  => $progress,
			'deleted'   => (int) ( $state['deleted'] ?? 0 ),
			'disabled'  => (int) ( $state['disabled'] ?? 0 ),
			'failed'    => (int) ( $state['failed'] ?? 0 ),
			'errors'    => array_values( (array) ( $state['errors'] ?? [] ) ),
			'redirectUrl' => $complete ? $this->admin_page_url( 'smooth-cdn-connector--settings' ) : '',
		];
	}

	private function build_unsync_progress_response( array $state, bool $complete ): array {
		$total     = max( 0, (int) ( $state['total'] ?? 0 ) );
		$processed = max( 0, (int) ( $state['processed'] ?? 0 ) );
		$remaining = max( 0, $total - $processed );
		$progress  = $total > 0 ? min( 100, (int) floor( ( $processed / $total ) * 100 ) ) : 100;

		return [
			'complete'   => $complete,
			'status'     => (string) ( $state['status'] ?? 'pending' ),
			'total'      => $total,
			'processed'  => $processed,
			'remaining'  => $remaining,
			'progress'   => $progress,
			'deleted'    => (int) ( $state['deleted'] ?? 0 ),
			'disabled'   => (int) ( $state['disabled'] ?? 0 ),
			'failed'     => (int) ( $state['failed'] ?? 0 ),
			'errors'     => array_values( (array) ( $state['errors'] ?? [] ) ),
			'redirectUrl'=> $complete ? $this->admin_page_url( 'smooth-cdn-connector--assets' ) : '',
		];
	}

	private function build_restore_progress_response( array $state, bool $complete ): array {
		$total     = max( 0, (int) ( $state['total'] ?? 0 ) );
		$processed = max( 0, (int) ( $state['processed'] ?? 0 ) );
		$remaining = max( 0, $total - $processed );
		$progress  = $total > 0 ? min( 100, (int) floor( ( $processed / $total ) * 100 ) ) : 100;

		return [
			'complete'    => $complete,
			'status'      => (string) ( $state['status'] ?? 'pending' ),
			'total'       => $total,
			'remaining'   => $remaining,
			'processed'   => $processed,
			'progress'    => $progress,
			'restored'    => (int) ( $state['restored'] ?? 0 ),
			'failed'      => (int) ( $state['failed'] ?? 0 ),
			'errors'      => array_values( (array) ( $state['errors'] ?? [] ) ),
			'redirectUrl' => $complete ? $this->admin_page_url( 'smooth-cdn-connector--settings' ) : '',
		];
	}

	private function maybe_flash_sync_progress_summary( array $state ): void {
		$scope_action = ! empty( $state['scope_action'] );
		$scope_kind   = sanitize_key( (string) ( $state['scope_kind'] ?? '' ) );
		$scope_origin = sanitize_key( (string) ( $state['scope_origin'] ?? '' ) );
		$message      = sprintf(
			/* translators: 1: upload count, 2: download count, 3: failed count, 4: skipped count */
			__( 'Sync summary finished. Uploaded files: %1$d, downloaded files: %2$d, failed: %3$d, skipped: %4$d.', 'smooth-cdn-connector' ),
			(int) ( $state['synced'] ?? 0 ),
			(int) ( $state['downloaded'] ?? 0 ),
			(int) ( $state['failed'] ?? 0 ),
			(int) ( $state['skipped'] ?? 0 )
		);

		if ( $scope_action ) {
			$message .= ' ' . $this->build_scope_future_sync_message( $scope_kind, $scope_origin, true );
		}

		$this->flash(
			empty( $state['failed'] ) ? 'success' : 'warning',
			$message
		);
	}

	private function maybe_flash_purge_progress_summary( array $state ): void {
		$this->flash(
			'success',
			sprintf(
				/* translators: 1: deleted count, 2: cleared count, 3: failed count */
				__( 'Purge finished. Deleted in CDN: %1$d, cleared locally: %2$d, failed: %3$d.', 'smooth-cdn-connector' ),
				(int) ( $state['deleted'] ?? 0 ),
				(int) ( $state['disabled'] ?? 0 ),
				(int) ( $state['failed'] ?? 0 )
			)
		);
	}

	private function maybe_flash_unsync_progress_summary( array $state ): void {
		$scope_action = ! empty( $state['scope_action'] );
		$scope_kind   = sanitize_key( (string) ( $state['scope_kind'] ?? '' ) );
		$scope_origin = sanitize_key( (string) ( $state['scope_origin'] ?? '' ) );
		$message      = sprintf(
			/* translators: 1: disabled count, 2: deleted count, 3: failed count */
			__( 'Unsync finished. Disabled: %1$d, deleted in CDN: %2$d, failed: %3$d.', 'smooth-cdn-connector' ),
			(int) ( $state['disabled'] ?? 0 ),
			(int) ( $state['deleted'] ?? 0 ),
			(int) ( $state['failed'] ?? 0 )
		);

		if ( $scope_action ) {
			$message .= ' ' . $this->build_scope_future_sync_message( $scope_kind, $scope_origin, false );
		}

		$this->flash(
			empty( $state['failed'] ) ? 'success' : 'warning',
			$message
		);
	}

	private function maybe_flash_restore_progress_summary( array $state ): void {
		$settings_saved_message = trim( (string) ( $state['settings_saved_message'] ?? __( 'Settings saved.', 'smooth-cdn-connector' ) ) );
		$message                = sprintf(
			/* translators: 1: settings saved message, 2: restored files count, 3: failed count */
			__( '%1$s Restored files: %2$d, failed: %3$d.', 'smooth-cdn-connector' ),
			$settings_saved_message,
			(int) ( $state['restored'] ?? 0 ),
			(int) ( $state['failed'] ?? 0 )
		);

		$this->flash(
			empty( $state['failed'] ) ? 'success' : 'warning',
			$message
		);
	}

	private function render_asset_scope_actions( Media_List_Table $table, string $return_page ): void {
		$attachment_ids = $table->get_all_item_ids();
		$encoded_ids    = implode( ',', array_map( 'intval', $attachment_ids ) );
		$scope_kind     = $table->get_asset_kind();
		$scope_origin   = $table->get_scope_origin_key();
		$default_sync   = $this->get_scope_sync_default( $scope_kind, $scope_origin );
		$sync_counts    = $table->get_syncable_item_counts();
		$is_enabled     = (int) ( $sync_counts['total'] ?? 0 ) > 0
			? (int) ( $sync_counts['enabled'] ?? 0 ) === (int) ( $sync_counts['total'] ?? 0 )
			: $default_sync;
		$action         = $is_enabled ? 'disable' : 'enable';
		$button_label   = $is_enabled ? __( 'Disable auto sync', 'smooth-cdn-connector' ) : __( 'Enable auto sync', 'smooth-cdn-connector' );
		$button_class   = $is_enabled ? 'button button-secondary' : 'button button-primary';
		$button_style   = $is_enabled ? 'color:#b32d2e;border-color:#b32d2e;' : '';
		?>
		<form method="post" style="margin:8px 0 12px;">
			<input type="hidden" name="page" value="<?php echo esc_attr( $return_page ); ?>">
			<input type="hidden" name="smoothcc_selected_attachment_ids" value="<?php echo esc_attr( $encoded_ids ); ?>">
			<input type="hidden" name="smoothcc_scope_policy_action" value="1">
			<input type="hidden" name="smoothcc_scope_kind" value="<?php echo esc_attr( $scope_kind ); ?>">
			<input type="hidden" name="smoothcc_scope_origin_key" value="<?php echo esc_attr( $scope_origin ); ?>">
			<?php wp_nonce_field( 'smoothcc_media_bulk_action', 'smoothcc_bulk_nonce' ); ?>
			<button type="submit" class="<?php echo esc_attr( $button_class ); ?>" name="smoothcc_syncable_action" value="<?php echo esc_attr( $action ); ?>"<?php echo '' !== $button_style ? ' style="' . esc_attr( $button_style ) . '"' : ''; ?>><?php echo esc_html( $button_label ); ?></button>
		</form>
		<?php
	}

	private function purge_connector_asset_state( array $attachment_ids = [] ): void {
		if ( empty( $attachment_ids ) ) {
			return;
		}

		$this->repository->set_syncable_bulk( $attachment_ids, false );
		$this->repository->reset_sync_state( $attachment_ids );
	}

	private function cancel_background_sync_for_purge( array $attachment_ids = [] ): void {
		$attachment_ids = array_values(
			array_filter(
				array_map( 'intval', $attachment_ids )
			)
		);

		if ( empty( $attachment_ids ) ) {
			$attachment_ids = array_map(
				static function ( array $item ): int {
					return (int) ( $item['attachment_id'] ?? 0 );
				},
				$this->repository->all()
			);
			$attachment_ids = array_values( array_filter( $attachment_ids ) );
		}

		$this->sync->cancel_active_sync_processes( $attachment_ids );
	}

	private function disable_connector_sync_for_purge(): void {
		$this->settings->update(
			[
				'auto_sync_enabled'            => false,
				'media_items_sync_enabled'     => false,
				'codebase_assets_sync_enabled' => false,
				'codebase_source_sync_defaults' => [],
			]
		);
		$this->sync->clear_schedule();
	}

	private function clear_connector_asset_cache(): void {
		$this->repository->clear();
		delete_option( 'scdn_cdn_connector_json_store' );
	}

	private function delete_cdn_assets_for_attachment_ids( array $attachment_ids ): array {
		$asset_targets = $this->repository->get_uploaded_asset_targets( $attachment_ids );

		if ( empty( $asset_targets ) ) {
			return [
				'attempted' => 0,
				'deleted'   => 0,
				'failed'    => 0,
			];
		}

		$delete = $this->client->delete_assets_bulk( $asset_targets );
		if ( empty( $delete['success'] ) ) {
			$deleted = (int) ( $delete['deleted'] ?? 0 );

			return [
				'attempted' => count( $asset_targets ),
				'deleted'   => $deleted,
				'failed'    => max( 0, count( $asset_targets ) - $deleted ),
			];
		}

		$deleted = (int) ( $delete['deleted'] ?? count( $asset_targets ) );

		return [
			'attempted' => count( $asset_targets ),
			'deleted'   => $deleted,
			'failed'    => max( 0, count( $asset_targets ) - $deleted ),
		];
	}

	private function get_scope_sync_default( string $scope_kind, string $scope_origin_key = '' ): bool {
		$scope_kind       = sanitize_key( $scope_kind );
		$scope_origin_key = sanitize_key( $scope_origin_key );

		if ( 'media_item' === $scope_kind ) {
			return $this->settings->get_bool( 'media_items_sync_enabled', true );
		}

		$source_defaults = $this->settings->get( 'codebase_source_sync_defaults', [] );
		$source_defaults = is_array( $source_defaults ) ? $source_defaults : [];

		if ( '' !== $scope_origin_key && array_key_exists( $scope_origin_key, $source_defaults ) ) {
			return ! empty( $source_defaults[ $scope_origin_key ] );
		}

		return $this->settings->get_bool( 'codebase_assets_sync_enabled', false );
	}

	private function persist_scope_sync_default( string $scope_kind, string $scope_origin_key, bool $syncable ): void {
		$scope_kind       = sanitize_key( $scope_kind );
		$scope_origin_key = sanitize_key( $scope_origin_key );

		if ( 'media_item' === $scope_kind ) {
			$this->settings->update(
				[
					'media_items_sync_enabled' => $syncable,
				]
			);
			return;
		}

		if ( 'enqueued_asset' !== $scope_kind || '' === $scope_origin_key ) {
			return;
		}

		$source_defaults                     = $this->settings->get( 'codebase_source_sync_defaults', [] );
		$source_defaults                     = is_array( $source_defaults ) ? $source_defaults : [];
		$source_defaults[ $scope_origin_key ] = $syncable;

		$this->settings->update(
			[
				'codebase_source_sync_defaults' => $source_defaults,
			]
		);
	}

	private function build_scope_sync_policy_message( string $scope_kind, string $scope_origin_key, bool $syncable, int $updated ): string {
		$scope_kind       = sanitize_key( $scope_kind );
		$scope_origin_key = sanitize_key( $scope_origin_key );
		$scope_label      = 'media_item' === $scope_kind
			? __( 'media items', 'smooth-cdn-connector' )
			: __( 'codebase assets from this source', 'smooth-cdn-connector' );

		if ( 'media_item' === $scope_kind ) {
			return $syncable
				? sprintf(
					/* translators: %d: updated asset count */
					__( 'Sync enabled for %d current media items. New media items will also sync by default.', 'smooth-cdn-connector' ),
					$updated
				)
				: sprintf(
					/* translators: %d: updated asset count */
					__( 'Sync disabled for %d current media items. New media items will stay unsynced by default.', 'smooth-cdn-connector' ),
					$updated
				);
		}

		return $syncable
			? sprintf(
				/* translators: 1: updated asset count, 2: scope label */
				__( 'Sync enabled for %1$d current %2$s. Newly detected assets from this source will also sync by default.', 'smooth-cdn-connector' ),
				$updated,
				$scope_label
			)
			: sprintf(
				/* translators: 1: updated asset count, 2: scope label */
				__( 'Sync disabled for %1$d current %2$s. Newly detected assets from this source will stay unsynced by default.', 'smooth-cdn-connector' ),
				$updated,
				$scope_label
			);
	}

	private function build_scope_future_sync_message( string $scope_kind, string $scope_origin_key, bool $syncable ): string {
		$scope_kind       = sanitize_key( $scope_kind );
		$scope_origin_key = sanitize_key( $scope_origin_key );

		if ( 'media_item' === $scope_kind ) {
			return $syncable
				? __( 'New media items will also sync by default.', 'smooth-cdn-connector' )
				: __( 'New media items will stay unsynced by default.', 'smooth-cdn-connector' );
		}

		if ( 'enqueued_asset' === $scope_kind && '' !== $scope_origin_key ) {
			return $syncable
				? __( 'Newly detected assets from this source will also sync by default.', 'smooth-cdn-connector' )
				: __( 'Newly detected assets from this source will stay unsynced by default.', 'smooth-cdn-connector' );
		}

		return '';
	}

	private function get_sync_progress_state( string $sync_token ): ?array {
		$sync_token = sanitize_key( $sync_token );
		if ( '' === $sync_token ) {
			return null;
		}

		$state = get_transient( $this->sync_progress_transient_key( $sync_token ) );

		return is_array( $state ) ? $state : null;
	}

	private function set_sync_progress_state( string $sync_token, array $state ): void {
		set_transient( $this->sync_progress_transient_key( $sync_token ), $state, 2 * HOUR_IN_SECONDS );
	}

	private function sync_progress_transient_key( string $sync_token ): string {
		return self::SYNC_PROGRESS_TRANSIENT_PREFIX . get_current_user_id() . '_' . sanitize_key( $sync_token );
	}

	private function get_purge_progress_state( string $purge_token ): ?array {
		$purge_token = sanitize_key( $purge_token );
		if ( '' === $purge_token ) {
			return null;
		}

		$state = get_transient( $this->purge_progress_transient_key( $purge_token ) );

		return is_array( $state ) ? $state : null;
	}

	private function set_purge_progress_state( string $purge_token, array $state ): void {
		set_transient( $this->purge_progress_transient_key( $purge_token ), $state, 2 * HOUR_IN_SECONDS );
	}

	private function purge_progress_transient_key( string $purge_token ): string {
		return self::PURGE_PROGRESS_TRANSIENT_PREFIX . get_current_user_id() . '_' . sanitize_key( $purge_token );
	}

	private function get_unsync_progress_state( string $unsync_token ): ?array {
		$unsync_token = sanitize_key( $unsync_token );
		if ( '' === $unsync_token ) {
			return null;
		}

		$state = get_transient( $this->unsync_progress_transient_key( $unsync_token ) );

		return is_array( $state ) ? $state : null;
	}

	private function set_unsync_progress_state( string $unsync_token, array $state ): void {
		set_transient( $this->unsync_progress_transient_key( $unsync_token ), $state, 2 * HOUR_IN_SECONDS );
	}

	private function unsync_progress_transient_key( string $unsync_token ): string {
		return self::UNSYNC_PROGRESS_TRANSIENT_PREFIX . get_current_user_id() . '_' . sanitize_key( $unsync_token );
	}

	private function get_restore_progress_state( string $restore_token ): ?array {
		$restore_token = sanitize_key( $restore_token );
		if ( '' === $restore_token ) {
			return null;
		}

		$state = get_transient( $this->restore_progress_transient_key( $restore_token ) );

		return is_array( $state ) ? $state : null;
	}

	private function get_orphaned_cdn_media_assets( array $assets ): array {
		return array_values(
			array_filter(
				$assets,
				function ( $asset ): bool {
					return is_array( $asset ) && $this->is_orphaned_cdn_media_asset( $asset );
				}
			)
		);
	}

	private function normalize_project_assets_payload( $payload ): array {
		if ( ! is_array( $payload ) ) {
			return [];
		}

		if ( isset( $payload['data'] ) && is_array( $payload['data'] ) ) {
			$payload = $payload['data'];
		} elseif ( isset( $payload['assets'] ) && is_array( $payload['assets'] ) ) {
			$payload = $payload['assets'];
		}

		return array_values(
			array_filter(
				$payload,
				static function ( $asset ): bool {
					return is_array( $asset );
				}
			)
		);
	}

	private function is_orphaned_cdn_media_asset( array $asset ): bool {
		if ( ! empty( $asset['parentAssetId'] ) || ! empty( $asset['protected'] ) ) {
			return false;
		}

		if ( ! $this->cdn_asset_has_wordpress_content_path( $asset ) ) {
			return false;
		}

		if ( $this->cdn_asset_belongs_to_synced_codebase_source( $asset ) ) {
			return false;
		}

		if ( $this->cdn_asset_was_restored_to_media_library( $asset ) ) {
			return false;
		}

		if ( $this->cdn_asset_belongs_to_existing_media_item( $asset ) ) {
			return false;
		}

		$relative_path = $this->build_relative_upload_path_from_cdn_asset( $asset );
		if ( '' === $relative_path ) {
			return false;
		}

		$existing = get_posts(
			[
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => '_wp_attached_file',
				'meta_value'     => $relative_path,
			]
		);

		if ( ! empty( $existing ) ) {
			return false;
		}

		$filename = wp_basename( $relative_path );
		$directory = trim( dirname( $relative_path ), './' );
		if ( '' === $filename ) {
			return false;
		}

		$attachments = get_posts(
			[
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => [
					[
						'key'     => '_wp_attachment_metadata',
						'value'   => '"' . $filename . '"',
						'compare' => 'LIKE',
					],
				],
			]
		);

		foreach ( $attachments as $attachment_id ) {
			$metadata = wp_get_attachment_metadata( (int) $attachment_id );
			if ( ! is_array( $metadata ) || trim( (string) ( $metadata['original_image'] ?? '' ) ) !== $filename ) {
				continue;
			}

			$attached_file      = get_post_meta( (int) $attachment_id, '_wp_attached_file', true );
			$attached_directory = is_string( $attached_file ) ? trim( dirname( $attached_file ), './' ) : '';
			if ( $directory === $attached_directory ) {
				return false;
			}
		}

		return true;
	}

	private function cdn_asset_has_wordpress_content_path( array $asset ): bool {
		$path     = strtolower( trim( (string) ( $asset['path'] ?? '' ), " \t\n\r\0\x0B/" ) );
		$filename = strtolower( trim( (string) ( $asset['fileName'] ?? '' ), " \t\n\r\0\x0B/" ) );
		$combined = '' === $filename ? $path : trim( $path . '/' . $filename, '/' );

		return 'wp-content' === $combined
			|| 0 === strpos( $combined, 'wp-content/' )
			|| false !== strpos( $combined, '/wp-content/' );
	}

	private function cdn_asset_belongs_to_synced_codebase_source( array $asset ): bool {
		$source_key = $this->resolve_cdn_asset_codebase_source_key( $asset );
		if ( '' === $source_key ) {
			return false;
		}

		return $this->get_scope_sync_default( 'enqueued_asset', $source_key );
	}

	private function resolve_cdn_asset_codebase_source_key( array $asset ): string {
		$path     = strtolower( trim( (string) ( $asset['path'] ?? '' ), " \t\n\r\0\x0B/" ) );
		$filename = strtolower( trim( (string) ( $asset['fileName'] ?? '' ), " \t\n\r\0\x0B/" ) );
		$combined = '' === $filename ? $path : trim( $path . '/' . $filename, '/' );
		$combined = trim( preg_replace( '#/+#', '/', $combined ) ?: $combined, '/' );

		if ( preg_match( '#(?:^|/)wp-content/themes/([^/]+)(?:/|$)#', $combined, $matches ) ) {
			$slug = sanitize_key( (string) ( $matches[1] ?? '' ) );

			return '' !== $slug ? 'theme_' . $slug : '';
		}

		if ( preg_match( '#(?:^|/)wp-content/plugins/([^/]+)(?:/|$)#', $combined, $matches ) ) {
			$slug = sanitize_key( (string) ( $matches[1] ?? '' ) );

			return '' !== $slug ? 'plugin_' . $slug : '';
		}

		return '';
	}

	private function cdn_asset_was_added_after_sync_cutoff( array $asset, string $cutoff ): bool {
		$cutoff_timestamp = $this->parse_datetime_timestamp( $cutoff, 'wp' );
		if ( $cutoff_timestamp <= 0 ) {
			return true;
		}

		$asset_timestamp = $this->resolve_cdn_asset_activity_timestamp( $asset );
		if ( $asset_timestamp <= 0 ) {
			return false;
		}

		return $asset_timestamp > ( $cutoff_timestamp - self::CDN_SYNC_CUTOFF_GRACE_SECONDS );
	}

	private function resolve_cdn_asset_activity_timestamp( array $asset ): int {
		foreach ( [ 'updatedAt', 'updated_at', 'modifiedAt', 'modified_at', 'createdAt', 'created_at', 'uploadedAt', 'uploaded_at' ] as $key ) {
			$value = trim( is_scalar( $asset[ $key ] ?? '' ) ? (string) $asset[ $key ] : '' );
			if ( '' === $value ) {
				continue;
			}

			$timestamp = $this->parse_datetime_timestamp( $value, 'auto' );
			if ( $timestamp > 0 ) {
				return $timestamp;
			}
		}

		return 0;
	}

	private function resolve_cdn_asset_created_timestamp( array $asset ): int {
		foreach ( [ 'createdAt', 'created_at', 'uploadedAt', 'uploaded_at' ] as $key ) {
			$value = trim( is_scalar( $asset[ $key ] ?? '' ) ? (string) $asset[ $key ] : '' );
			if ( '' === $value ) {
				continue;
			}

			$timestamp = $this->parse_datetime_timestamp( $value, 'auto' );
			if ( $timestamp > 0 ) {
				return $timestamp;
			}
		}

		return 0;
	}

	private function parse_datetime_timestamp( string $value, string $timezone_mode = 'auto' ): int {
		$value = trim( $value );
		if ( '' === $value || '0000-00-00 00:00:00' === $value ) {
			return 0;
		}

		if ( ctype_digit( $value ) ) {
			return (int) $value;
		}

		$has_timezone = 1 === preg_match( '/(?:Z|[+-]\d{2}:?\d{2})$/', $value );
		$timezone     = null;
		if ( 'wp' === $timezone_mode || ( 'auto' === $timezone_mode && ! $has_timezone ) ) {
			$timezone = wp_timezone();
		} elseif ( 'utc' === $timezone_mode ) {
			$timezone = new \DateTimeZone( 'UTC' );
		}

		try {
			$date = null === $timezone ? new \DateTimeImmutable( $value ) : new \DateTimeImmutable( $value, $timezone );

			return $date->getTimestamp();
		} catch ( \Exception $e ) {
			$timestamp = strtotime( $value );

			return false !== $timestamp ? (int) $timestamp : 0;
		}
	}

	private function cdn_asset_was_restored_to_media_library( array $asset ): bool {
		$asset_id = trim( (string) ( $asset['id'] ?? '' ) );
		if ( '' !== $asset_id && $this->attachment_meta_value_exists( '_smoothbundle_cdn_asset_id', $asset_id ) ) {
			return true;
		}

		$source_key = $this->build_cdn_asset_source_key( $asset );
		if ( '' !== $source_key && $this->attachment_meta_value_exists( '_smoothbundle_cdn_asset_source_key', $source_key ) ) {
			return true;
		}

		return false;
	}

	private function attachment_meta_value_exists( string $meta_key, string $meta_value ): bool {
		return $this->find_attachment_id_by_meta_value( $meta_key, $meta_value ) > 0;
	}

	private function find_attachment_id_by_meta_value( string $meta_key, string $meta_value ): int {
		$attachments = get_posts(
			[
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => $meta_key,
				'meta_value'     => $meta_value,
			]
		);

		return ! empty( $attachments ) ? (int) $attachments[0] : 0;
	}

	private function cdn_asset_belongs_to_existing_media_item( array $asset ): bool {
		$path     = $this->normalize_cdn_asset_directory_path( (string) ( $asset['path'] ?? '' ) );
		$filename = trim( (string) ( $asset['fileName'] ?? '' ) );
		if ( '' === $filename ) {
			return false;
		}

		foreach ( $this->repository->all() as $item ) {
			if (
				'media_item' !== sanitize_key( (string) ( $item['asset_kind'] ?? 'media_item' ) )
				|| (int) ( $item['attachment_id'] ?? 0 ) <= 0
				|| ! get_post( (int) $item['attachment_id'] ) instanceof \WP_Post
			) {
				continue;
			}

			$uploaded_targets = isset( $item['uploaded_targets'] ) && is_array( $item['uploaded_targets'] ) ? $item['uploaded_targets'] : [];
			foreach ( $uploaded_targets as $target ) {
				if ( ! is_array( $target ) ) {
					continue;
				}

				if (
					$this->normalize_cdn_asset_directory_path( (string) ( $target['path'] ?? '' ) ) === $path
					&& 0 === strcasecmp( trim( (string) ( $target['filename'] ?? '' ) ), $filename )
				) {
					return true;
				}
			}

			$item_path     = $this->normalize_cdn_asset_directory_path( (string) ( $item['upload_path'] ?? '' ) );
			$item_filename = trim( (string) ( $item['upload_filename'] ?? '' ) );
			if ( $this->is_scaled_image_filename( $item_filename ) ) {
				$metadata = wp_get_attachment_metadata( (int) ( $item['attachment_id'] ?? 0 ) );
				$source_filename = is_array( $metadata ) ? trim( (string) ( $metadata['original_image'] ?? '' ) ) : '';
				if ( '' !== $source_filename && ! $this->is_scaled_image_filename( $source_filename ) ) {
					$item_filename = $source_filename;
				}
			}
			if ( $item_path === $path && 0 === strcasecmp( $item_filename, $filename ) ) {
				return true;
			}
		}

		return false;
	}

	private function find_cdn_asset_by_id( array $assets, string $asset_id ): ?array {
		foreach ( $assets as $asset ) {
			if ( is_array( $asset ) && trim( (string) ( $asset['id'] ?? '' ) ) === $asset_id ) {
				return $asset;
			}
		}

		return null;
	}

	private function render_restore_asset_thumbnail( array $asset ): string {
		$filename   = trim( (string) ( $asset['fileName'] ?? '' ) );
		$public_url = $this->client->build_public_asset_url( (string) ( $asset['path'] ?? '' ), $filename );
		$box_style  = 'display:flex; align-items:center; justify-content:center; width:48px; height:48px; border:1px solid #c3c4c7; background:#f6f7f7; border-radius:2px; overflow:hidden;';

		if ( '' !== $public_url && $this->is_renderable_cdn_image_asset( $asset ) ) {
			return sprintf(
				'<span style="%1$s"><img src="%2$s" alt="%3$s" loading="lazy" decoding="async" style="display:block; max-width:48px; max-height:48px; width:auto; height:auto;"></span>',
				esc_attr( $box_style ),
				esc_url( $public_url ),
				esc_attr( $filename )
			);
		}

		return sprintf(
			'<span style="%1$s" aria-hidden="true"><span class="dashicons dashicons-media-default" style="color:#646970;"></span></span><span class="screen-reader-text">%2$s</span>',
			esc_attr( $box_style ),
			esc_html__( 'No thumbnail available', 'smooth-cdn-connector' )
		);
	}

	private function is_renderable_cdn_image_asset( array $asset ): bool {
		$filename     = trim( (string) ( $asset['fileName'] ?? '' ) );
		$content_type = strtolower( trim( (string) ( $asset['contentType'] ?? $asset['content_type'] ?? $asset['mimeType'] ?? $asset['mime_type'] ?? '' ) ) );

		if ( 0 === strpos( $content_type, 'image/' ) ) {
			return ! in_array( $content_type, [ 'image/heic', 'image/heif', 'image/tiff' ], true );
		}

		$extension = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );

		return in_array( $extension, [ 'avif', 'bmp', 'gif', 'ico', 'jpeg', 'jpg', 'png', 'svg', 'webp' ], true );
	}

	private function find_existing_attachment_id_for_cdn_asset( array $asset, string $relative_path ): int {
		$asset_id = trim( (string) ( $asset['id'] ?? '' ) );
		if ( '' !== $asset_id ) {
			$attachment_id = $this->find_attachment_id_by_meta_value( '_smoothbundle_cdn_asset_id', $asset_id );
			if ( $attachment_id > 0 ) {
				return $attachment_id;
			}
		}

		$source_key = $this->build_cdn_asset_source_key( $asset );
		if ( '' !== $source_key ) {
			$attachment_id = $this->find_attachment_id_by_meta_value( '_smoothbundle_cdn_asset_source_key', $source_key );
			if ( $attachment_id > 0 ) {
				return $attachment_id;
			}
		}

		$relative_path = trim( wp_normalize_path( $relative_path ), '/' );
		if ( '' !== $relative_path ) {
			$attachment_id = $this->find_attachment_id_by_meta_value( '_wp_attached_file', $relative_path );
			if ( $attachment_id > 0 ) {
				return $attachment_id;
			}
		}

		return 0;
	}

	private function mark_existing_attachment_as_restored_cdn_asset( int $attachment_id, array $asset ): array {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 ) {
			return [
				'success' => false,
				'message' => __( 'Existing Media Library item could not be resolved.', 'smooth-cdn-connector' ),
			];
		}

		$asset_id = sanitize_text_field( (string) ( $asset['id'] ?? '' ) );
		if ( '' !== $asset_id ) {
			update_post_meta( $attachment_id, '_smoothbundle_cdn_asset_id', $asset_id );
		}

		$source_key = $this->build_cdn_asset_source_key( $asset );
		if ( '' !== $source_key ) {
			update_post_meta( $attachment_id, '_smoothbundle_cdn_asset_source_key', $source_key );
		}

		$this->sync->refresh_media_index( [ $attachment_id ] );
		$indexed_item = $this->repository->find( $attachment_id );
		$indexed_item = is_array( $indexed_item ) ? $indexed_item : [];
		$path         = $this->normalize_cdn_asset_directory_path( (string) ( $asset['path'] ?? $indexed_item['upload_path'] ?? '' ) );
		$filename     = trim( (string) ( $asset['fileName'] ?? $indexed_item['upload_filename'] ?? '' ) );
		$public_url   = $this->client->build_public_asset_url( $path, $filename );

		$this->repository->upsert(
			$attachment_id,
			[
				'asset_kind'       => 'media_item',
				'local_offloaded'  => $this->cdn_restore_should_create_offloaded_attachment(),
				'is_protected'     => ! empty( $asset['protected'] ),
				'upload_path'      => $path,
				'upload_filename'  => $filename,
				'sync_status'      => 'uploaded',
				'asset_id'         => $asset_id,
				'public_url'       => $public_url,
				'uploaded_targets' => $this->build_original_uploaded_target_from_cdn_asset( $asset ),
				'last_synced_at'   => current_time( 'mysql' ),
				'last_synced_hash' => '',
				'last_error'       => '',
			]
		);

		return [
			'success' => true,
			'message' => __( 'Existing Media Library item already represents this Smooth Bundle asset.', 'smooth-cdn-connector' ),
		];
	}

	private function restore_cdn_asset_as_media_item( array $asset, bool $upload_image_variants = true, bool $force_asset_location_update = false ): array {
		$relative_path = $this->build_relative_upload_path_from_cdn_asset( $asset );
		$filename      = trim( (string) ( $asset['fileName'] ?? '' ) );
		$public_url    = $this->client->build_public_asset_url( (string) ( $asset['path'] ?? '' ), $filename );
		$uploads       = wp_upload_dir();
		$base_dir      = isset( $uploads['basedir'] ) ? wp_normalize_path( (string) $uploads['basedir'] ) : '';
		$local_path    = '' !== $base_dir && '' !== $relative_path ? wp_normalize_path( trailingslashit( $base_dir ) . $relative_path ) : '';

		if ( '' === $relative_path || '' === $filename || '' === $public_url || '' === $local_path ) {
			return [
				'success' => false,
				'message' => __( 'Could not determine the local restore path for this CDN asset.', 'smooth-cdn-connector' ),
			];
		}

		$existing_attachment_id = $this->find_existing_attachment_id_for_cdn_asset( $asset, $relative_path );
		if ( $existing_attachment_id > 0 ) {
			return $this->mark_existing_attachment_as_restored_cdn_asset( $existing_attachment_id, $asset );
		}

		$offload_mode = $this->cdn_restore_should_create_offloaded_attachment();

		if ( ! $offload_mode ) {
			$download = $this->client->download_asset_to_file(
				add_query_arg( 'original', '1', $public_url ),
				$local_path,
				! empty( $asset['protected'] )
			);

			if ( empty( $download['success'] ) ) {
				return [
					'success' => false,
					'message' => (string) ( $download['message'] ?? __( 'Could not restore asset from Smooth Bundle.', 'smooth-cdn-connector' ) ),
				];
			}
		}

		$filetype       = wp_check_filetype( $filename );
		$post_mime_type = trim( (string) ( $asset['contentType'] ?? '' ) );
		if ( false === strpos( $post_mime_type, '/' ) ) {
			$post_mime_type = (string) ( $filetype['type'] ?? '' );
		}

		$attachment_id = wp_insert_attachment(
			[
				'post_mime_type' => $post_mime_type,
				'post_title'     => sanitize_text_field( pathinfo( $filename, PATHINFO_FILENAME ) ),
				'post_content'   => '',
				'post_status'    => 'inherit',
			],
			$local_path
		);

		if ( is_wp_error( $attachment_id ) || $attachment_id <= 0 ) {
			return [
				'success' => false,
				'message' => $offload_mode
					? __( 'WordPress could not create the offloaded Media Library item.', 'smooth-cdn-connector' )
					: __( 'The file was downloaded, but WordPress could not create the Media Library item.', 'smooth-cdn-connector' ),
			];
		}

		update_post_meta( $attachment_id, '_wp_attached_file', $relative_path );
		update_post_meta( $attachment_id, '_smoothbundle_cdn_asset_id', sanitize_text_field( (string) ( $asset['id'] ?? '' ) ) );
		update_post_meta( $attachment_id, '_smoothbundle_cdn_asset_source_key', $this->build_cdn_asset_source_key( $asset ) );

		$variant_upload = [
			'success'          => true,
			'uploaded_targets' => [],
			'errors'           => [],
		];

		if ( ! $offload_mode ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
			add_filter( 'big_image_size_threshold', '__return_false', 999 );
			try {
				$metadata = wp_generate_attachment_metadata( $attachment_id, $local_path );
			} finally {
				remove_filter( 'big_image_size_threshold', '__return_false', 999 );
			}
			if ( is_array( $metadata ) ) {
				wp_update_attachment_metadata( $attachment_id, $metadata );
			}
		}

		$this->sync->refresh_media_index( [ $attachment_id ] );
		$indexed_item      = $this->repository->find( $attachment_id );
		$indexed_item      = is_array( $indexed_item ) ? $indexed_item : [];
		$indexed_item['is_protected'] = ! empty( $asset['protected'] );
		$original_cdn_path = $this->normalize_cdn_asset_directory_path( (string) ( $asset['path'] ?? '' ) );
		$original_filename = trim( (string) ( $asset['fileName'] ?? '' ) );
		$updated_cdn_path  = $this->normalize_cdn_asset_directory_path( (string) ( $indexed_item['upload_path'] ?? '' ) );
		$updated_filename  = trim( (string) ( $indexed_item['upload_filename'] ?? $filename ) );
		$asset_id          = sanitize_text_field( (string) ( $asset['id'] ?? '' ) );
		$indexed_item['upload_path'] = $updated_cdn_path;
		$indexed_item['upload_filename'] = $updated_filename;

		if ( $force_asset_location_update || $updated_cdn_path !== $original_cdn_path || $updated_filename !== $original_filename ) {
			$path_update = $this->client->update_asset_location( $asset_id, $updated_cdn_path, $updated_filename );
			if ( empty( $path_update['success'] ) ) {
				return [
					'success' => false,
					'message' => (string) ( $path_update['message'] ?? __( 'Asset was restored locally, but Smooth Bundle could not update its path.', 'smooth-cdn-connector' ) ),
				];
			}
		}

		$public_url        = $this->client->build_public_asset_url( $updated_cdn_path, $updated_filename );
		$asset['path']     = $updated_cdn_path;
		$asset['fileName'] = $updated_filename;
		update_post_meta( $attachment_id, '_smoothbundle_cdn_asset_source_key', $this->build_cdn_asset_source_key( $asset ) );
		$uploaded_targets  = $offload_mode ? $this->build_uploaded_targets_from_cdn_asset( $asset ) : $this->build_original_uploaded_target_from_cdn_asset( $asset );
		$variant_last_error = '';

		if ( $upload_image_variants && ! $offload_mode ) {
			$variant_upload = $this->sync->upload_generated_image_variants_for_restored_attachment(
				$attachment_id,
				sanitize_text_field( (string) ( $asset['id'] ?? '' ) ),
				$indexed_item
			);

			if ( ! empty( $variant_upload['uploaded_targets'] ) && is_array( $variant_upload['uploaded_targets'] ) ) {
				$uploaded_targets = array_values( array_merge( $uploaded_targets, $variant_upload['uploaded_targets'] ) );
			}

			if ( empty( $variant_upload['success'] ) && ! empty( $variant_upload['errors'] ) && is_array( $variant_upload['errors'] ) ) {
				$variant_last_error = implode( ' | ', array_values( array_unique( array_map( 'strval', $variant_upload['errors'] ) ) ) );
			}
		}

		$this->repository->upsert(
			$attachment_id,
			[
				'asset_kind'        => 'media_item',
				'local_offloaded'   => $offload_mode,
				'is_protected'      => ! empty( $asset['protected'] ),
				'upload_path'       => $updated_cdn_path,
				'upload_filename'   => $updated_filename,
				'sync_status'       => 'uploaded',
				'asset_id'          => $asset_id,
				'public_url'        => $public_url,
				'uploaded_targets'  => $uploaded_targets,
				'last_synced_at'    => current_time( 'mysql' ),
				'last_synced_hash'  => '',
				'last_error'        => $variant_last_error,
			]
		);

		return [
			'success' => true,
			'message' => $offload_mode
				? __( 'Asset added to the Media Library as an offloaded Smooth Bundle item.', 'smooth-cdn-connector' )
				: __( 'Asset restored from CDN and added back to the Media Library.', 'smooth-cdn-connector' ),
		];
	}

	private function cdn_restore_should_create_offloaded_attachment(): bool {
		return 'sync_rewrite_offload' === sanitize_key( (string) $this->settings->get( 'asset_mode', 'sync_only' ) );
	}

	private function build_uploaded_targets_from_cdn_asset( array $asset ): array {
		$targets  = [];
		$filename = trim( (string) ( $asset['fileName'] ?? '' ) );
		$path     = $this->normalize_cdn_asset_directory_path( (string) ( $asset['path'] ?? '' ) );

		if ( '' !== $filename ) {
			$targets[] = [
				'path'     => $path,
				'filename' => $filename,
				'asset_id' => sanitize_text_field( (string) ( $asset['id'] ?? '' ) ),
				'parent_asset_id' => '',
			];
		}

		foreach ( isset( $asset['variants'] ) && is_array( $asset['variants'] ) ? $asset['variants'] : [] as $variant ) {
			if ( ! is_array( $variant ) ) {
				continue;
			}

			$variant_filename = trim( (string) ( $variant['fileName'] ?? '' ) );
			if ( '' === $variant_filename ) {
				continue;
			}

			$targets[] = [
				'path'     => $this->normalize_cdn_asset_directory_path( (string) ( $variant['path'] ?? $path ) ),
				'filename' => $variant_filename,
				'asset_id' => sanitize_text_field( (string) ( $variant['id'] ?? '' ) ),
				'parent_asset_id' => sanitize_text_field( (string) ( $variant['parentAssetId'] ?? $variant['parent_asset_id'] ?? $asset['id'] ?? '' ) ),
			];
		}

		return $targets;
	}

	private function build_original_uploaded_target_from_cdn_asset( array $asset ): array {
		$filename = trim( (string) ( $asset['fileName'] ?? '' ) );
		if ( '' === $filename ) {
			return [];
		}

		return [
			[
				'path'            => $this->normalize_cdn_asset_directory_path( (string) ( $asset['path'] ?? '' ) ),
				'filename'        => $filename,
				'asset_id'        => sanitize_text_field( (string) ( $asset['id'] ?? '' ) ),
				'parent_asset_id' => '',
			],
		];
	}

	private function normalize_cdn_asset_directory_path( string $path ): string {
		$path = trim( wp_normalize_path( $path ) );
		if ( '' === $path || '/' === $path ) {
			return '/';
		}

		return preg_replace( '#/+#', '/', '/' . trim( $path, '/' ) . '/' ) ?: '/';
	}

	private function is_scaled_image_filename( string $filename ): bool {
		$filename = trim( wp_basename( $filename ) );
		if ( '' === $filename ) {
			return false;
		}

		return 1 === preg_match( '/-scaled\.[^.]+$/i', $filename );
	}

	private function build_relative_upload_path_from_cdn_asset( array $asset ): string {
		$filename = wp_basename( trim( (string) ( $asset['fileName'] ?? '' ) ) );

		if ( '' === $filename ) {
			return '';
		}

		$asset_path = wp_normalize_path( trim( (string) ( $asset['path'] ?? '' ) ) );
		$asset_path = trim( preg_replace( '#/+#', '/', $asset_path ) ?: $asset_path, '/' );
		$uploads    = wp_upload_dir();
		$baseurl    = isset( $uploads['baseurl'] ) ? trim( (string) $uploads['baseurl'] ) : '';
		$base_path  = '' !== $baseurl ? trim( (string) wp_parse_url( $baseurl, PHP_URL_PATH ), '/' ) : '';

		if ( '' !== $asset_path ) {
			if ( '' !== $base_path && ( $asset_path === $base_path || 0 === strpos( $asset_path . '/', $base_path . '/' ) ) ) {
				$asset_path = trim( substr( $asset_path, strlen( $base_path ) ), '/' );
			} elseif ( false !== strpos( $asset_path, 'wp-content/uploads/' ) ) {
				$asset_path = trim( substr( $asset_path, strpos( $asset_path, 'wp-content/uploads/' ) + strlen( 'wp-content/uploads/' ) ), '/' );
			}

			if ( '' !== $asset_path ) {
				return trim( $asset_path . '/' . $filename, '/' );
			}
		}

		$subdir  = isset( $uploads['subdir'] ) ? trim( (string) $uploads['subdir'], '/' ) : '';
		$basedir = isset( $uploads['basedir'] ) ? wp_normalize_path( (string) $uploads['basedir'] ) : '';
		$dir     = '' !== $basedir ? wp_normalize_path( trailingslashit( $basedir ) . $subdir ) : '';
		if ( '' !== $dir ) {
			$filename = $this->resolve_unique_restore_filename( $dir, $filename );
		}

		return '' === $subdir ? $filename : $subdir . '/' . $filename;
	}

	private function resolve_unique_restore_filename( string $directory, string $filename ): string {
		$directory = wp_normalize_path( $directory );
		$filename  = trim( $filename );

		if ( '' === $directory || '' === $filename ) {
			return $filename;
		}

		$extension = '';
		$name      = $filename;
		$dot       = strrpos( $filename, '.' );
		if ( false !== $dot ) {
			$extension = substr( $filename, $dot );
			$name      = substr( $filename, 0, $dot );
		}

		$candidate = $filename;
		$suffix    = 1;
		while ( file_exists( wp_normalize_path( trailingslashit( $directory ) . $candidate ) ) ) {
			$candidate = $name . '-' . $suffix . $extension;
			++$suffix;
		}

		return $candidate;
	}

	private function build_cdn_asset_source_key( array $asset ): string {
		$path     = strtolower( trim( (string) ( $asset['path'] ?? '' ), " \t\n\r\0\x0B/" ) );
		$filename = strtolower( trim( (string) ( $asset['fileName'] ?? '' ), " \t\n\r\0\x0B/" ) );

		if ( '' === $filename ) {
			return '';
		}

		return '' === $path ? $filename : $path . '/' . $filename;
	}

	private function set_restore_progress_state( string $restore_token, array $state ): void {
		set_transient( $this->restore_progress_transient_key( $restore_token ), $state, 2 * HOUR_IN_SECONDS );
	}

	private function restore_progress_transient_key( string $restore_token ): string {
		return self::RESTORE_PROGRESS_TRANSIENT_PREFIX . get_current_user_id() . '_' . sanitize_key( $restore_token );
	}

	private function auth_transient_key( string $session_key ): string {
		return self::AUTH_TRANSIENT_PREFIX . get_current_user_id() . '_' . sanitize_key( $session_key );
	}

	private function integration_session_option_key(): string {
		return self::INTEGRATION_SESSION_OPTION_PREFIX . get_current_user_id();
	}

	private function get_integration_session( string $state ) {
		if ( '' === $state ) {
			return false;
		}

		$session = get_option( $this->integration_session_option_key(), false );
		if ( ! is_array( $session ) ) {
			return false;
		}

		if ( (int) ( $session['expires_at'] ?? 0 ) <= time() ) {
			delete_option( $this->integration_session_option_key() );
			return false;
		}

		if ( ! hash_equals( (string) ( $session['state'] ?? '' ), $state ) ) {
			return false;
		}

		return $session;
	}

	private function flash( string $type, string $message ): void {
		set_transient(
			self::FLASH_TRANSIENT_PREFIX . get_current_user_id(),
			[
				'type'    => sanitize_key( $type ),
				'message' => $message,
			],
			5 * MINUTE_IN_SECONDS
		);
	}

	private function render_flash(): void {
		$key   = self::FLASH_TRANSIENT_PREFIX . get_current_user_id();
		$flash = get_transient( $key );

		if ( ! is_array( $flash ) || empty( $flash['message'] ) ) {
			return;
		}

		delete_transient( $key );

		$type = sanitize_key( (string) ( $flash['type'] ?? 'info' ) );
		if ( ! in_array( $type, [ 'error', 'warning', 'success', 'info' ], true ) ) {
			$type = 'info';
		}
		?>
		<div class="notice notice-<?php echo esc_attr( $type ); ?>"><p><?php echo esc_html( (string) $flash['message'] ); ?></p></div>
		<?php
	}

	private function render_active_sync_banner(): void {
		if ( ! $this->settings->is_connected() ) {
			return;
		}

		$data = $this->build_active_sync_banner_data();
		if ( empty( $data['active'] ) ) {
			return;
		}

		$progress = max( 0, min( 100, (int) ( $data['progress'] ?? 0 ) ) );
		?>
		<div
			id="smoothcc-active-sync-banner"
			data-active="1"
			class="card"
			style="display:flex; justify-content:space-between; align-items:center; gap:18px; flex-wrap:wrap; margin:22px 0 22px; max-width:unset; padding:20px 22px; border:2px solid #0086d1; background:#f0f6fc; box-sizing:border-box;"
		>
			<div style="flex:1 1 360px; min-width:260px;">
				<p style="margin:0 0 6px; font-size:20px; line-height:1.3;">
					<strong id="smoothcc-active-sync-title"><?php echo esc_html( (string) ( $data['title'] ?? __( 'Background sync is running', 'smooth-cdn-connector' ) ) ); ?></strong>
				</p>
				<p id="smoothcc-active-sync-message" style="margin:0 0 12px; font-size:15px; line-height:1.5;"><?php echo esc_html( (string) ( $data['message'] ?? '' ) ); ?></p>
				<div id="smoothcc-active-sync-progress-wrap"<?php echo empty( $data['hasProgress'] ) ? ' hidden' : ''; ?> style="max-width:560px; width:100%; background:#fff; border:1px solid #8ccef0; border-radius:4px; overflow:hidden;">
					<div id="smoothcc-active-sync-progress-bar" style="height:12px; width:<?php echo esc_attr( (string) $progress ); ?>%; background:#0086d1; transition:width .25s ease;"></div>
				</div>
				<p id="smoothcc-active-sync-details" class="description" style="margin:7px 0 0;"><?php echo esc_html( (string) ( $data['details'] ?? '' ) ); ?></p>
			</div>
			<?php if ( ! empty( $data['progressUrl'] ) ) : ?>
				<p style="margin:0;">
					<a id="smoothcc-active-sync-action" href="<?php echo esc_url( (string) $data['progressUrl'] ); ?>" class="button button-primary"><?php esc_html_e( 'View progress', 'smooth-cdn-connector' ); ?></a>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	private function build_active_sync_banner_data(): array {
		$lock = $this->sync->get_active_sync_lock();
		if ( ! is_array( $lock ) ) {
			return [ 'active' => false ];
		}

		$owner      = sanitize_key( (string) ( $lock['owner'] ?? '' ) );
		$source     = sanitize_key( (string) ( $lock['source'] ?? '' ) );
		$expires_at = (int) ( $lock['expires_at'] ?? 0 );
		$state      = null;
		$token      = '';

		if ( 0 === strpos( $owner, 'manual_' ) && 0 !== strpos( $owner, 'manual_direct_' ) ) {
			$token = sanitize_key( substr( $owner, strlen( 'manual_' ) ) );
			$state = '' !== $token ? $this->get_sync_progress_state( $token ) : null;
			if ( is_array( $state ) && 'complete' === (string) ( $state['status'] ?? '' ) ) {
				$this->sync->release_sync_lock( $owner );
				return [ 'active' => false ];
			}
		}

		$data = [
			'active'      => true,
			'title'       => __( 'Background sync is running', 'smooth-cdn-connector' ),
			'message'     => $this->get_active_sync_source_message( $source ),
			'details'     => '',
			'hasProgress' => false,
			'progress'    => 0,
			'progressUrl' => '',
		];

		if ( is_array( $state ) ) {
			$response            = $this->build_sync_progress_response( $state, 'complete' === (string) ( $state['status'] ?? '' ) );
			$data['hasProgress'] = true;
			$data['progress']    = (int) ( $response['progress'] ?? 0 );
			$data['message']     = $this->get_active_sync_phase_message( (string) ( $response['phase'] ?? '' ), (string) ( $response['status'] ?? '' ) );
			$data['details']     = sprintf(
				/* translators: 1: progress percent, 2: processed items, 3: total items */
				__( '%1$d%% complete. Processed %2$d of %3$d assets.', 'smooth-cdn-connector' ),
				(int) ( $response['progress'] ?? 0 ),
				(int) ( $response['processed'] ?? 0 ),
				(int) ( $response['total'] ?? 0 )
			);
			$data['progressUrl'] = add_query_arg(
				[
					'page'       => 'smooth-cdn-connector--sync-progress',
					'sync_token' => $token,
				],
				admin_url( 'admin.php' )
			);
		}

		return $data;
	}

	private function get_active_sync_source_message( string $source ): string {
		switch ( $source ) {
			case 'auto_sync':
				return __( 'Automatic asset sync is running in the background.', 'smooth-cdn-connector' );
			case 'attachment_upload':
				return __( 'A newly uploaded attachment is being synced in the background.', 'smooth-cdn-connector' );
			case 'manual_selection_sync':
				return __( 'Selected assets are being synced in the background.', 'smooth-cdn-connector' );
			case 'manual_sync':
				return __( 'Manual asset sync is running in the background.', 'smooth-cdn-connector' );
			default:
				return __( 'Asset sync is running in the background.', 'smooth-cdn-connector' );
		}
	}

	private function get_active_sync_phase_message( string $phase, string $status ): string {
		if ( 'pending' === $status || '' === $phase ) {
			return __( 'Preparing sync summary...', 'smooth-cdn-connector' );
		}

		if ( 'download' === $phase ) {
			return __( 'Downloading assets from Smooth Bundle...', 'smooth-cdn-connector' );
		}

		if ( 'upload' === $phase ) {
			return __( 'Uploading assets to Smooth Bundle...', 'smooth-cdn-connector' );
		}

		return __( 'Asset sync is running in the background.', 'smooth-cdn-connector' );
	}

	private function format_lock_expiration_duration_en( int $seconds ): string {
		if ( $seconds < MINUTE_IN_SECONDS ) {
			return 'less than a minute';
		}

		$minutes = (int) ceil( $seconds / MINUTE_IN_SECONDS );
		if ( $minutes < 60 ) {
			return 1 === $minutes ? '1 minute' : sprintf( '%d minutes', $minutes );
		}

		$hours = (int) ceil( $minutes / 60 );

		return 1 === $hours ? '1 hour' : sprintf( '%d hours', $hours );
	}

	private function build_api_error_payload( array $payload, string $fallback ): array {
		return [
			'message' => (string) ( $payload['message'] ?? $fallback ),
			'code'    => (int) ( $payload['code'] ?? 0 ),
			'details' => (string) ( $payload['details'] ?? '' ),
		];
	}

	private function build_project_label(): string {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$host = '' === $host ? 'wordpress-site' : preg_replace( '/^www\./', '', strtolower( $host ) );

		return 'cdn-connector-' . $host;
	}

	private function has_protected_assets(): bool {
		foreach ( $this->repository->all() as $item ) {
			if ( is_array( $item ) && ! empty( $item['is_protected'] ) ) {
				return true;
			}
		}

		return false;
	}

	private function collect_openable_asset_urls( array $item ): array {
		$urls        = [];
		$upload_path = trim( (string) ( $item['upload_path'] ?? '' ) );
		$filename    = trim( (string) ( $item['upload_filename'] ?? '' ) );
		$public_url  = esc_url_raw( trim( (string) ( $item['public_url'] ?? '' ) ) );

		if ( '' !== $filename ) {
			$urls[] = esc_url_raw( $this->client->build_public_asset_url( $upload_path, $filename ) );
		}

		if ( '' !== $public_url ) {
			$urls[] = $public_url;
		}

		$uploaded_targets = isset( $item['uploaded_targets'] ) && is_array( $item['uploaded_targets'] ) ? $item['uploaded_targets'] : [];
		foreach ( $uploaded_targets as $target ) {
			if ( ! is_array( $target ) ) {
				continue;
			}

			$target_path     = trim( (string) ( $target['path'] ?? '' ) );
			$target_filename = trim( (string) ( $target['filename'] ?? '' ) );
			if ( '' === $target_filename ) {
				continue;
			}

			$urls[] = esc_url_raw( $this->client->build_public_asset_url( $target_path, $target_filename ) );
		}

		return array_values( array_unique( array_filter( $urls ) ) );
	}

	private function render_auto_login_redirect_page( string $api_key, string $next_url, string $submit_label = '' ): void {
		$submit_label = '' !== $submit_label ? $submit_label : __( 'Continue', 'smooth-cdn-connector' );
		$logout_url   = 'https://smoothbundle.com/api/auth/logout';
		?>
		<!doctype html>
		<html>
		<head>
			<meta charset="utf-8">
			<title><?php esc_html_e( 'Opening Smooth Bundle...', 'smooth-cdn-connector' ); ?></title>
		</head>
		<body>
		<form id="smoothcc-protected-asset-auto-login" method="post" action="<?php echo esc_url( 'https://smoothbundle.com/api/auth/login/auto' ); ?>">
			<input type="hidden" name="api_key" value="<?php echo esc_attr( $api_key ); ?>">
			<input type="hidden" name="next" value="<?php echo esc_attr( $next_url ); ?>">
			<p><?php esc_html_e( 'If you are not redirected automatically, continue below.', 'smooth-cdn-connector' ); ?></p>
			<p><button type="submit"><?php echo esc_html( $submit_label ); ?></button></p>
		</form>
		<script>
			(function() {
				var form = document.getElementById('smoothcc-protected-asset-auto-login');
				var submitted = false;

				function submitLogin() {
					if (submitted || !form) {
						return;
					}

					submitted = true;
					form.submit();
				}

				try {
					fetch(<?php echo wp_json_encode( $logout_url ); ?>, {
						method: 'GET',
						mode: 'no-cors',
						credentials: 'include',
						cache: 'no-store'
					}).finally(function() {
						submitLogin();
					});
					window.setTimeout(submitLogin, 1200);
				} catch (error) {
					var image = new Image();
					image.onload = submitLogin;
					image.onerror = submitLogin;
					image.src = <?php echo wp_json_encode( add_query_arg( 'smoothcc_t', (string) time(), $logout_url ) ); ?>;
					window.setTimeout(submitLogin, 1200);
				}
			})();
		</script>
		</body>
		</html>
		<?php
		exit;
	}

	private function admin_page_url( string $page ): string {
		if ( ! $this->settings->is_connected() ) {
			$page = 'smooth-cdn-connector';
		}

		return add_query_arg( 'page', $page, admin_url( 'admin.php' ) );
	}

	private function wizard_step_url( string $step ): string {
		return add_query_arg(
			[
				'page'                  => 'smooth-cdn-connector',
				'smoothcc_wizard_step' => sanitize_key( $step ),
			],
			admin_url( 'admin.php' )
		);
	}

	private function account_connection_url( bool $wizard = false ): string {
		$url = add_query_arg( 'action', 'smoothcc_start_account_connection', admin_url( 'admin-post.php' ) );
		if ( $wizard ) {
			$url = add_query_arg( 'wizard', '1', $url );
		}

		return wp_nonce_url( $url, 'smoothcc_start_account_connection_action', 'smoothcc_nonce' );
	}

	private function guest_account_upgrade_url(): string {
		$url = add_query_arg( 'action', 'smoothcc_upgrade_guest_account', admin_url( 'admin-post.php' ) );

		return wp_nonce_url( $url, 'smoothcc_upgrade_guest_account_action', 'smoothcc_nonce' );
	}

	private function resolve_return_page( string $fallback ): string {
		$page = $this->read_post_key_param( 'return_page', $fallback );

		return '' !== $page ? $page : $fallback;
	}

	private function read_request_text_param( string $key, string $default = '' ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only admin request helper; values are unslashed and sanitized here.
		$value = isset( $_REQUEST[ $key ] ) ? wp_unslash( $_REQUEST[ $key ] ) : $default;

		return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : $default;
	}

	private function read_request_key_param( string $key, string $default = '' ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only admin request helper; values are unslashed and sanitized here.
		$value = isset( $_REQUEST[ $key ] ) ? wp_unslash( $_REQUEST[ $key ] ) : $default;

		return is_scalar( $value ) ? sanitize_key( (string) $value ) : $default;
	}

	private function read_post_key_param( string $key, string $default = '' ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- POST helper used by handlers that validate capability and nonce before mutation.
		$value = isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : $default;

		return is_scalar( $value ) ? sanitize_key( (string) $value ) : $default;
	}

	private function read_post_text_param( string $key, string $default = '' ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- POST helper used by handlers that validate capability and nonce before mutation.
		$value = isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : $default;

		return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : $default;
	}

	private function read_post_text_list_param( string $key ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- POST helper used by handlers that validate capability and nonce before mutation.
		$value = isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : [];
		if ( ! is_array( $value ) ) {
			return [];
		}

		return array_values(
			array_unique(
				array_filter(
					array_map(
						static function ( $item ): string {
							return is_scalar( $item ) ? sanitize_text_field( (string) $item ) : '';
						},
						$value
					)
				)
			)
		);
	}

	private function collect_item_asset_ids_for_direct_protection_update( array $item ): array {
		$asset_ids = [];

		if ( isset( $item['uploaded_targets'] ) && is_array( $item['uploaded_targets'] ) ) {
			foreach ( $item['uploaded_targets'] as $target ) {
				if ( ! is_array( $target ) ) {
					continue;
				}

				$asset_id = trim( (string) ( $target['asset_id'] ?? '' ) );
				if ( '' !== $asset_id ) {
					$asset_ids[] = $asset_id;
				}
			}
		}

		$primary_asset_id = trim( (string) ( $item['asset_id'] ?? '' ) );
		if ( '' !== $primary_asset_id ) {
			$asset_ids[] = $primary_asset_id;
		}

		return array_values( array_unique( array_filter( $asset_ids ) ) );
	}

	private function get_offloaded_media_attachment_ids(): array {
		$attachment_ids = [];

		foreach ( $this->repository->all() as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			if ( 'media_item' !== sanitize_key( (string) ( $item['asset_kind'] ?? 'media_item' ) ) ) {
				continue;
			}

			if ( empty( $item['local_offloaded'] ) ) {
				continue;
			}

			$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
			if ( $attachment_id > 0 ) {
				$attachment_ids[] = $attachment_id;
			}
		}

		return array_values( array_unique( $attachment_ids ) );
	}

	private function read_post_attachment_ids(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Bulk-action handler verifies nonce before collecting attachment IDs.
		$raw_ids = isset( $_POST['attachment_ids'] ) ? wp_unslash( $_POST['attachment_ids'] ) : [];
		if ( ! is_array( $raw_ids ) ) {
			return [];
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Bulk-action handler verifies nonce before collecting attachment IDs.
		$selected_attachment_ids = isset( $_POST['smoothcc_selected_attachment_ids'] ) ? wp_unslash( $_POST['smoothcc_selected_attachment_ids'] ) : '';
		$selected_attachment_ids = is_scalar( $selected_attachment_ids ) ? (string) $selected_attachment_ids : '';
		$extra_ids               = '' !== $selected_attachment_ids ? explode( ',', $selected_attachment_ids ) : [];

		return array_values(
			array_unique(
				array_filter(
					array_map( 'intval', array_merge( $raw_ids, $extra_ids ) ),
					static function ( int $attachment_id ): bool {
						return 0 !== $attachment_id;
					}
				)
			)
		);
	}

	private function has_post_flag( string $key ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- POST flag helper used only after request validation in action handlers.
		return isset( $_POST[ $key ] ) && '0' !== (string) wp_unslash( $_POST[ $key ] );
	}

	private function safe_redirect_to_external_url( string $url ): void {
		$url  = esc_url_raw( $url );
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$host = is_string( $host ) ? strtolower( trim( $host ) ) : '';

		if ( '' === $url || '' === $host ) {
			wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--settings' ) );
			exit;
		}

		$this->redirect_host = $host;
		add_filter( 'allowed_redirect_hosts', [ $this, 'filter_allowed_redirect_hosts' ] );
		wp_safe_redirect( $url );
		remove_filter( 'allowed_redirect_hosts', [ $this, 'filter_allowed_redirect_hosts' ] );
		$this->redirect_host = '';
		exit;
	}

	public function filter_allowed_redirect_hosts( array $hosts ): array {
		if ( '' !== $this->redirect_host ) {
			$hosts[] = $this->redirect_host;
		}

		return array_values( array_unique( $hosts ) );
	}

	private function assert_admin_request( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to perform this action.', 'smooth-cdn-connector' ) );
		}

		check_admin_referer( $action, 'smoothcc_nonce' );
	}

	private function assert_ajax_request(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'You are not allowed to perform this action.', 'smooth-cdn-connector' ) ], 403 );
		}

		check_ajax_referer( 'smoothcc_ajax_nonce', 'nonce' );
	}
}
