<?php

namespace SmoothCDN\CDNConnector;

defined( 'ABSPATH' ) || exit;

class Admin {
	private const AUTH_TRANSIENT_PREFIX = 'smoothcc_auth_pending_';
	private const FLASH_TRANSIENT_PREFIX = 'smoothcc_flash_';
	private const SYNC_PROGRESS_TRANSIENT_PREFIX = 'smoothcc_sync_progress_';
	private const UNSYNC_PROGRESS_TRANSIENT_PREFIX = 'smoothcc_unsync_progress_';
	private const PURGE_PROGRESS_TRANSIENT_PREFIX = 'smoothcc_purge_progress_';
	private const RESTORE_PROGRESS_TRANSIENT_PREFIX = 'smoothcc_restore_progress_';
	private const SYNC_PROGRESS_CHUNK_SIZE = 10;
	private const UNSYNC_PROGRESS_CHUNK_SIZE = 100;
	private const PURGE_PROGRESS_CHUNK_SIZE = 100;
	private const RESTORE_PROGRESS_CHUNK_SIZE = 100;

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
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_action( 'admin_init', [ $this, 'maybe_redirect_protected_pages' ] );
		add_action( 'admin_init', [ $this, 'maybe_handle_media_bulk_action' ] );

		add_action( 'admin_post_smoothcc_save_settings', [ $this, 'handle_save_settings' ] );
		add_action( 'admin_post_smoothcc_sync_media', [ $this, 'handle_sync_media' ] );
		add_action( 'admin_post_smoothcc_purge_data', [ $this, 'handle_purge_data' ] );
		add_action( 'admin_post_smoothcc_logout', [ $this, 'handle_logout' ] );
		add_action( 'admin_post_smoothcc_grant_access', [ $this, 'handle_grant_access' ] );
		add_action( 'admin_post_smoothcc_revoke_access', [ $this, 'handle_revoke_access' ] );
		add_action( 'admin_post_smoothcc_restore_cdn_asset', [ $this, 'handle_restore_cdn_asset' ] );

		add_action( 'wp_ajax_smoothcc_auth_start', [ $this, 'handle_auth_start' ] );
		add_action( 'wp_ajax_smoothcc_auth_poll', [ $this, 'handle_auth_poll' ] );
		add_action( 'wp_ajax_smoothcc_revoke_access', [ $this, 'handle_ajax_revoke_access' ] );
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
				__( 'Unused assets', 'smooth-cdn-connector' ),
				__( 'Unused assets', 'smooth-cdn-connector' ),
				'manage_options',
				'smooth-cdn-connector--unused-assets',
				[ $this, 'render_unused_assets_page' ]
			);

			if ( ! $this->settings->get_bool( 'delete_cdn_assets_with_media_items', false ) ) {
				add_submenu_page(
					'smooth-cdn-connector',
					__( 'Restore assets from CDN', 'smooth-cdn-connector' ),
					__( 'Restore assets', 'smooth-cdn-connector' ),
					'manage_options',
					'smooth-cdn-connector--restore-assets',
					[ $this, 'render_restore_assets_page' ]
				);
			}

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
		if ( ! in_array( $page, [ 'smooth-cdn-connector--assets', 'smooth-cdn-connector--accesses', 'smooth-cdn-connector--grant-access', 'smooth-cdn-connector--unused-assets', 'smooth-cdn-connector--restore-assets', 'smooth-cdn-connector--sync-progress', 'smooth-cdn-connector--purge-progress', 'smooth-cdn-connector--unsync-progress', 'smooth-cdn-connector--restore-progress' ], true ) ) {
			return;
		}

		$this->flash( 'error', __( 'Connect to Smooth CDN first.', 'smooth-cdn-connector' ) );
		wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--settings' ) );
		exit;
	}

	public function enqueue_assets( string $hook ): void {
		if ( false === strpos( $hook, 'smooth-cdn-connector' ) && 'upload.php' !== $hook ) {
			return;
		}

		wp_enqueue_script(
			'smooth-cdn-connector-admin',
			SMOOTH_CDN_CONNECTOR_URL . 'assets/js/admin.js',
			[],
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

	public function render_dashboard_page(): void {
		$options      = $this->settings->all();
		$is_connected = $this->settings->is_connected();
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
				<p><?php esc_html_e( 'Connect your WordPress media library with Smooth CDN and keep synced assets current from one admin flow.', 'smooth-cdn-connector' ); ?></p>
				<p style="margin-top:16px;">
					<?php if ( $is_connected ) : ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=smooth-cdn-connector--assets' ) ); ?>" class="button button-secondary button-large"><?php esc_html_e( 'Open Assets', 'smooth-cdn-connector' ); ?></a>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=smooth-cdn-connector--settings' ) ); ?>" class="button button-secondary button-large" style="margin-left:8px;"><?php esc_html_e( 'Settings', 'smooth-cdn-connector' ); ?></a>
					<?php else : ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=smooth-cdn-connector--settings' ) ); ?>" class="button button-primary button-large"><?php esc_html_e( 'Connect with Smooth CDN', 'smooth-cdn-connector' ); ?></a>
					<?php endif; ?>
				</p>
			</div>

			<div class="card" style="max-width: unset;">
				<h2 style="margin-top:0;"><?php esc_html_e( 'Connection Overview', 'smooth-cdn-connector' ); ?></h2>
				<?php $this->render_connection_summary_table( $options ); ?>
			</div>

			<div style="display:flex; flex-wrap:wrap; gap:16px;">
				<div class="card" style="width: calc((100% / 4) - 12px); min-width: 240px; box-sizing: border-box;">
					<h2><?php esc_html_e( 'Media Sync', 'smooth-cdn-connector' ); ?></h2>
					<p><?php esc_html_e( 'Sync WordPress attachments to Smooth CDN instead of generating API snapshot files.', 'smooth-cdn-connector' ); ?></p>
				</div>
				<div class="card" style="width: calc((100% / 4) - 12px); min-width: 240px; box-sizing: border-box;">
					<h2><?php esc_html_e( 'Serve assets from CDN', 'smooth-cdn-connector' ); ?></h2>
					<p><?php esc_html_e( 'Rewrite local media URLs to Smooth CDN public URLs so your site keeps serving the same assets from the edge.', 'smooth-cdn-connector' ); ?></p>
				</div>
				<div class="card" style="width: calc((100% / 4) - 12px); min-width: 240px; box-sizing: border-box;">
					<h2><?php esc_html_e( 'Offload', 'smooth-cdn-connector' ); ?></h2>
					<p><?php esc_html_e( 'Offload synced media from local storage and restore it back from Smooth CDN when you need to unsync an asset.', 'smooth-cdn-connector' ); ?></p>
				</div>
				<div class="card" style="width: calc((100% / 4) - 12px); min-width: 240px; box-sizing: border-box;">
					<h2><?php esc_html_e( 'Check unused assets', 'smooth-cdn-connector' ); ?></h2>
					<p><?php esc_html_e( 'Review synced assets that do not appear in recent usage logs, so you can spot candidates for cleanup or further verification.', 'smooth-cdn-connector' ); ?></p>
				</div>
			</div>

            <div class="card"
                 style="margin-top:20px; padding-top:16px; max-width: unset; border-left:6px solid #0086d1;">
                <h2 style="margin-top:0;"><?php esc_html_e( 'Powered by Smooth CDN', 'smooth-cdn-connector' ); ?></h2>
                <p><?php esc_html_e( 'Smooth CDN is a developer-first platform for globally distributing web assets.', 'smooth-cdn-connector' ); ?></p>
                <p>
                    <a href="https://smoothcdn.com" target="_blank" rel="noopener noreferrer"
                       class="button button-primary"><?php esc_html_e( 'Learn more about Smooth CDN', 'smooth-cdn-connector' ); ?></a>
                </p>
            </div>
		</div>
		<?php
	}

	public function render_media_page(): void {
		if ( ! $this->settings->is_connected() ) {
			$this->flash( 'error', __( 'Connect to Smooth CDN first.', 'smooth-cdn-connector' ) );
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
				<h1><?php esc_html_e( 'Assets', 'smooth-cdn-connector' ); ?></h1>
				<?php if ( ! $has_codebase_assets ) : ?>
					<div class="notice notice-info inline">
						<p><?php esc_html_e( 'No codebase JS/CSS assets were detected in the active theme or active plugins during scan.', 'smooth-cdn-connector' ); ?></p>
				</div>
			<?php endif; ?>

			<div style="display:flex; justify-content:space-between; align-items:flex-start; gap:16px; flex-wrap:wrap; margin-top:16px;">
				<h2 style="margin:0;"><?php esc_html_e( 'Media items', 'smooth-cdn-connector' ); ?></h2>
				<form method="get" style="margin:0; display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
					<input type="hidden" name="page" value="smooth-cdn-connector--assets">
					<label for="smoothcc-media-status-filter" class="screen-reader-text"><?php esc_html_e( 'Filter media items by sync status', 'smooth-cdn-connector' ); ?></label>
					<select id="smoothcc-media-status-filter" name="status_filter_media">
						<?php foreach ( $media_list_table->get_status_filter_options() as $status_value => $status_label ) : ?>
							<option value="<?php echo esc_attr( $status_value ); ?>" <?php selected( $media_list_table->get_current_status_filter(), $status_value ); ?>><?php echo esc_html( $status_label ); ?></option>
						<?php endforeach; ?>
					</select>
					<label for="smoothcc-media-mime-filter" class="screen-reader-text"><?php esc_html_e( 'Filter media items by MIME type', 'smooth-cdn-connector' ); ?></label>
					<select id="smoothcc-media-mime-filter" name="mime_filter_media">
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

			<div style="display:flex; justify-content:space-between; align-items:flex-start; gap:16px; flex-wrap:wrap; margin-top:24px;">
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

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:16px;">
				<?php wp_nonce_field( 'smoothcc_sync_media_action', 'smoothcc_nonce' ); ?>
				<input type="hidden" name="action" value="smoothcc_sync_media">
				<input type="hidden" name="return_page" value="smooth-cdn-connector--assets">
				<input type="hidden" name="async_sync" value="1">
				<?php submit_button( __( 'Trigger assets sync', 'smooth-cdn-connector' ), 'primary', '', false ); ?>
			</form>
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
			<h1><?php esc_html_e( 'Settings', 'smooth-cdn-connector' ); ?></h1>

			<h2><?php esc_html_e( 'Connection', 'smooth-cdn-connector' ); ?></h2>
			<?php $this->render_connection_summary_table( $options ); ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'smoothcc_save_settings_action', 'smoothcc_nonce' ); ?>
				<input type="hidden" name="action" value="smoothcc_save_settings">
				<input type="hidden" name="return_page" value="smooth-cdn-connector--settings">

				<table class="form-table" role="presentation">
					<tbody>
					<?php if ( ! $is_connected ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Connection mode', 'smooth-cdn-connector' ); ?></th>
							<td>
								<fieldset>
									<label><input type="radio" name="connection_mode" value="account" <?php checked( 'account', $mode ); ?>> <?php esc_html_e( 'Use existing Smooth CDN account', 'smooth-cdn-connector' ); ?></label><br>
									<label><input type="radio" name="connection_mode" value="guest" <?php checked( 'guest', $mode ); ?>> <?php esc_html_e( 'Guest mode', 'smooth-cdn-connector' ); ?></label>
								</fieldset>
							</td>
						</tr>
						<tr id="smoothcc-guest-privacy-row"<?php echo 'guest' === $mode ? '' : ' hidden'; ?>>
							<th scope="row"></th>
							<td>
								<label>
									<input type="checkbox" name="privacy_accepted" value="1"<?php disabled( 'guest' !== $mode ); ?>>
									<?php esc_html_e( 'I agree to the Terms of Service and acknowledge the Privacy Policy of Smooth CDN.', 'smooth-cdn-connector' ); ?>
								</label>
								<p><a href="https://smoothcdn.com/terms" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Terms of Service', 'smooth-cdn-connector' ); ?></a></p>
								<p><a href="https://smoothcdn.com/privacy" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy Policy', 'smooth-cdn-connector' ); ?></a></p>
							</td>
						</tr>
						<tr>
							<th scope="row"></th>
							<td>
								<button type="button" class="button button-primary" id="smoothcc-start-auth"<?php disabled( 'guest' === $mode ); ?>><?php esc_html_e( 'Connect to Smooth CDN', 'smooth-cdn-connector' ); ?></button>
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
								<p class="description"><?php esc_html_e( 'Cron action executes the same enabled-assets sync as the manual "Trigger assets sync" action.', 'smooth-cdn-connector' ); ?></p>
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
                                    <?php esc_html_e( 'Offload removes local media-library files after upload and restores them back from Smooth CDN during unsync.', 'smooth-cdn-connector' ); ?>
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
								<p class="description"><?php esc_html_e( 'When enabled, deleting a Media Library item also deletes its synced Smooth CDN assets.', 'smooth-cdn-connector' ); ?></p>
							</td>
						</tr>
						<?php if ( $is_connected ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Custom subdomain', 'smooth-cdn-connector' ); ?></th>
							<td>
								<input
									type="text"
									name="custom_subdomain"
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
										esc_html__( 'https://[custom-subdomain].smoothcdn.com', 'smooth-cdn-connector' )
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

            <?php if ( $is_connected ) : ?>
			    <h2><?php esc_html_e( 'Maintenance', 'smooth-cdn-connector' ); ?></h2>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:12px;">
                    <?php wp_nonce_field( 'smoothcc_logout_action', 'smoothcc_nonce' ); ?>
                    <input type="hidden" name="action" value="smoothcc_logout">
                    <input type="hidden" name="return_page" value="smooth-cdn-connector--settings">
                    <?php submit_button( __( 'Log out from Smooth CDN', 'smooth-cdn-connector' ), 'secondary', '', false ); ?>
                </form>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'This will remove synced assets from Smooth CDN and disable all local assets. Your connection and project will stay connected. Continue?', 'smooth-cdn-connector' ) ); ?>');">
                    <?php wp_nonce_field( 'smoothcc_purge_data_action', 'smoothcc_nonce' ); ?>
                    <input type="hidden" name="action" value="smoothcc_purge_data">
                    <input type="hidden" name="return_page" value="smooth-cdn-connector--settings">
                    <input type="hidden" name="async_purge" value="1">
                    <?php submit_button( __( 'Purge connector data', 'smooth-cdn-connector' ), 'delete', '', false ); ?>
                </form>
            <?php endif; ?>
		</div>
		<?php
	}

	public function render_unused_assets_page(): void {
		if ( ! $this->settings->is_connected() ) {
			$this->flash( 'error', __( 'Connect to Smooth CDN first.', 'smooth-cdn-connector' ) );
			wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--settings' ) );
			exit;
		}

		$options        = $this->settings->all();
		$usage_response = $this->client->get_daily_asset_usage();
		$usage_rows     = $this->build_unused_assets_rows( $usage_response );
		$list_table     = new Unused_Assets_List_Table(
			[
				'last_used_filter_query_arg' => 'last_used_filter',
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
			<h1><?php esc_html_e( 'Unused assets', 'smooth-cdn-connector' ); ?></h1>

			<?php if ( empty( $usage_response['success'] ) ) : ?>
				<div class="notice notice-error inline">
					<p><?php echo esc_html( (string) ( $usage_response['message'] ?? __( 'Could not load daily asset usage.', 'smooth-cdn-connector' ) ) ); ?></p>
				</div>
			<?php endif; ?>

			<form method="get" style="margin:16px 0 0; display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
				<input type="hidden" name="page" value="smooth-cdn-connector--unused-assets">
				<label for="smoothcc-unused-assets-last-used-filter" class="screen-reader-text"><?php esc_html_e( 'Filter assets by last used value', 'smooth-cdn-connector' ); ?></label>
				<select id="smoothcc-unused-assets-last-used-filter" name="last_used_filter">
					<?php foreach ( $list_table->get_last_used_filter_options() as $filter_value => $filter_label ) : ?>
						<option value="<?php echo esc_attr( $filter_value ); ?>" <?php selected( $list_table->get_current_last_used_filter(), $filter_value ); ?>><?php echo esc_html( $filter_label ); ?></option>
					<?php endforeach; ?>
				</select>
			</form>

			<form method="get">
				<input type="hidden" name="page" value="smooth-cdn-connector--unused-assets">
				<input type="hidden" name="last_used_filter" value="<?php echo esc_attr( $list_table->get_current_last_used_filter() ); ?>">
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
		<?php
	}

	public function render_restore_assets_page(): void {
		if ( $this->settings->get_bool( 'delete_cdn_assets_with_media_items', false ) ) {
			wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--assets' ) );
			exit;
		}

		$response = $this->client->get_project_assets();
		$assets   = ! empty( $response['success'] ) && isset( $response['data'] ) && is_array( $response['data'] )
			? $this->get_orphaned_cdn_media_assets( $response['data'] )
			: [];
		?>
		<div class="wrap">
			<?php $this->render_flash(); ?>
			<h1><?php esc_html_e( 'Restore assets from CDN', 'smooth-cdn-connector' ); ?></h1>
			<p><?php esc_html_e( 'Assets listed here still exist in Smooth CDN but no longer have a matching WordPress Media Library item.', 'smooth-cdn-connector' ); ?></p>
			<?php if ( empty( $response['success'] ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( (string) ( $response['message'] ?? __( 'Could not fetch project assets from Smooth CDN.', 'smooth-cdn-connector' ) ) ); ?></p></div>
			<?php elseif ( empty( $assets ) ) : ?>
				<p><?php esc_html_e( 'No restorable CDN assets found.', 'smooth-cdn-connector' ); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'File', 'smooth-cdn-connector' ); ?></th>
							<th><?php esc_html_e( 'Path', 'smooth-cdn-connector' ); ?></th>
							<th><?php esc_html_e( 'Action', 'smooth-cdn-connector' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $assets as $asset ) : ?>
							<tr>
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
		<?php
	}

	public function render_accesses_page(): void {
		if ( ! $this->settings->is_connected() ) {
			$this->flash( 'error', __( 'Connect to Smooth CDN first.', 'smooth-cdn-connector' ) );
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
			<h1><?php esc_html_e( 'Accesses', 'smooth-cdn-connector' ); ?></h1>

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
		<?php
	}

	public function render_grant_access_page(): void {
		if ( ! $this->settings->is_connected() ) {
			$this->flash( 'error', __( 'Connect to Smooth CDN first.', 'smooth-cdn-connector' ) );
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
			<h1><?php esc_html_e( 'Grant access', 'smooth-cdn-connector' ); ?></h1>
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
			$failed    = isset( $state['failed'] ) ? max( 0, (int) $state['failed'] ) : 0;
			$skipped   = isset( $state['skipped'] ) ? max( 0, (int) $state['skipped'] ) : 0;
			$errors    = isset( $state['errors'] ) && is_array( $state['errors'] ) ? $state['errors'] : [];
			$remaining = max( 0, $total - $processed );
			$progress  = $total > 0 ? min( 100, (int) floor( ( $processed / $total ) * 100 ) ) : 0;
			?>
			<div class="wrap">
				<h1><?php esc_html_e( 'Sync progress', 'smooth-cdn-connector' ); ?></h1>
				<p><?php esc_html_e( 'Media sync runs in chunks. Keep this page open until it finishes.', 'smooth-cdn-connector' ); ?></p>
				<div id="smoothcc-sync-progress-root" data-sync-token="<?php echo esc_attr( $sync_token ); ?>" data-media-url="<?php echo esc_url( $this->admin_page_url( 'smooth-cdn-connector--assets' ) ); ?>">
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
						<tr><td><strong><?php esc_html_e( 'Synced files', 'smooth-cdn-connector' ); ?></strong></td><td id="smoothcc-sync-synced"><?php echo esc_html( (string) $synced ); ?></td></tr>
						<tr><td><strong><?php esc_html_e( 'Failed', 'smooth-cdn-connector' ); ?></strong></td><td id="smoothcc-sync-failed"><?php echo esc_html( (string) $failed ); ?></td></tr>
						<tr><td><strong><?php esc_html_e( 'Skipped', 'smooth-cdn-connector' ); ?></strong></td><td id="smoothcc-sync-skipped"><?php echo esc_html( (string) $skipped ); ?></td></tr>
						</tbody>
					</table>
					<div id="smoothcc-sync-errors"<?php echo empty( $errors ) ? ' hidden' : ''; ?> style="margin-top:16px; max-width:720px;">
						<h3><?php esc_html_e( 'Skipped or failed items', 'smooth-cdn-connector' ); ?></h3>
						<ul id="smoothcc-sync-error-list">
							<?php foreach ( $errors as $message ) : ?>
								<li><?php echo esc_html( (string) $message ); ?></li>
							<?php endforeach; ?>
						</ul>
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
				<p><?php esc_html_e( 'Purge runs in chunks. It removes assets from Smooth CDN and disables all local assets while keeping your connection and project settings.', 'smooth-cdn-connector' ); ?></p>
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
						<tr><td><strong><?php esc_html_e( 'Disabled locally', 'smooth-cdn-connector' ); ?></strong></td><td id="smoothcc-purge-disabled"><?php echo esc_html( (string) $disabled ); ?></td></tr>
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
			<p><?php esc_html_e( 'Unsync removes selected assets from Smooth CDN in chunks and only then disables them locally.', 'smooth-cdn-connector' ); ?></p>
			<div id="smoothcc-unsync-progress-root" data-unsync-token="<?php echo esc_attr( $unsync_token ); ?>" data-assets-url="<?php echo esc_url( $this->admin_page_url( 'smooth-cdn-connector--assets' ) ); ?>">
				<p id="smoothcc-unsync-status"><?php esc_html_e( 'Starting unsync...', 'smooth-cdn-connector' ); ?></p>
				<div style="max-width:720px; width:100%; background:#f0f0f1; border:1px solid #dcdcde; border-radius:4px; overflow:hidden;">
					<div id="smoothcc-unsync-progress-bar" style="height:22px; width:<?php echo esc_attr( (string) $progress ); ?>%; background:#dba617; transition:width .25s ease;"></div>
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
			<p><?php esc_html_e( 'Offloaded media files are being restored from Smooth CDN in chunks. Keep this page open until it finishes.', 'smooth-cdn-connector' ); ?></p>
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
		<?php
	}

	private function render_connection_summary_table( array $options ): void {
		$is_connected       = $this->settings->is_connected();
		$user_plan          = trim( (string) ( $options['user_plan'] ?? '' ) );
		$assets_per_project = trim( (string) ( $options['assets_per_project'] ?? '' ) );
		$uploaded_count     = $this->repository->count_uploaded_assets();
		$status_payload     = [];
		$usage              = [];
		$requests_display   = '-';
		$bandwidth_display  = '-';

		if ( $is_connected ) {
			$status_response = $this->client->get_cached_status_payload();
			if ( ! empty( $status_response['success'] ) && isset( $status_response['data'] ) && is_array( $status_response['data'] ) ) {
				$status_payload = $status_response['data'];
			}
		}

		if ( isset( $status_payload['usage'] ) && is_array( $status_payload['usage'] ) ) {
			$usage = $status_payload['usage'];
		}

		$status_user_plan = $this->extract_user_plan_value( $status_payload );
		if ( '' !== $status_user_plan ) {
			$user_plan = $status_user_plan;
		}

		$status_assets_per_project = $this->extract_assets_per_project_value( $status_payload );
		if ( '' !== $status_assets_per_project ) {
			$assets_per_project = $status_assets_per_project;
		}

		$status_used_assets = $this->extract_used_assets_value(
			$status_payload,
			trim( (string) ( $options['project_id'] ?? '' ) )
		);
		if ( '' !== $status_used_assets ) {
			$uploaded_count = (int) $status_used_assets;
		}

		$requests_display            = $this->format_usage_metric( $usage['requests'] ?? null, $usage['maxRequests'] ?? null, false );
		$bandwidth_display           = $this->format_usage_metric( $usage['bandwidth'] ?? null, $usage['maxBandwidth'] ?? null, true );
		$uploaded_count_display      = number_format_i18n( $uploaded_count );
		$assets_per_project_display  = '' !== $assets_per_project && is_numeric( $assets_per_project )
			? number_format_i18n( (int) $assets_per_project )
			: ( '' !== $assets_per_project ? $assets_per_project : '-' );
		$assets_usage_display        = $uploaded_count_display . ' / ' . $assets_per_project_display;
		$plan_label                  = $this->map_user_plan_label( $user_plan );
		?>
		<table class="widefat striped">
			<tbody>
			<tr>
				<td><strong><?php esc_html_e( 'Status', 'smooth-cdn-connector' ); ?></strong></td>
				<td><?php echo esc_html( $is_connected ? __( 'Connected', 'smooth-cdn-connector' ) : __( 'Not connected', 'smooth-cdn-connector' ) ); ?></td>
			</tr>
			<?php if ( $is_connected ) : ?>
				<tr>
					<td><strong><?php esc_html_e( 'Project ID', 'smooth-cdn-connector' ); ?></strong></td>
					<td><?php echo esc_html( (string) ( $options['project_id'] ?? '' ) ); ?></td>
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
					<td><strong><?php esc_html_e( 'Max amount of assets', 'smooth-cdn-connector' ); ?></strong></td>
					<td><?php echo esc_html( $assets_usage_display ); ?></td>
				</tr>
			<?php endif; ?>
			</tbody>
		</table>
		<p class="description" style="margin-top:12px;">
			<?php esc_html_e( 'Quota for requests, bandwidth, and asset size depends on your selected Smooth CDN plan.', 'smooth-cdn-connector' ); ?>
			<a href="https://smoothcdn.com/cdn-connector#plan-comparison" target="_blank" rel="noopener noreferrer">
				<?php esc_html_e( 'More info and plan details', 'smooth-cdn-connector' ); ?>
			</a>
		</p>
		<?php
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

			$usage_row       = $this->resolve_unused_assets_usage_row_for_item( $item_asset_ids, $usage_by_asset );
			$primary_asset_id = (string) $item_asset_ids[0];
			$unused_assets[] = [
				'assetId'          => $primary_asset_id,
				'asset'            => $this->resolve_unused_assets_item_label( $item ),
				'updatedAt'        => $usage_row['updatedAt'] ?? $usage_row['updated_at'] ?? '',
				'date'             => $usage_row['date'] ?? '',
				'has_usage_record' => ! empty( $usage_row ),
			];
		}

		return $unused_assets;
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
			static function ( array $left, array $right ): int {
				$left_updated_at  = strtotime( (string) ( $left['updatedAt'] ?? $left['updated_at'] ?? '' ) );
				$right_updated_at = strtotime( (string) ( $right['updatedAt'] ?? $right['updated_at'] ?? '' ) );

				return (int) $right_updated_at <=> (int) $left_updated_at;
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
		}

		return null;
	}

	private function normalize_custom_subdomain_input( string $value ): string {
		$value = strtolower( trim( sanitize_text_field( $value ) ) );
		if ( '' === $value ) {
			return '';
		}

		$value = preg_replace( '#^https?://#', '', $value );
		$value = preg_replace( '#\.smoothcdn\.com/?$#', '', $value );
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

		return null === $normalized_plan || $normalized_plan <= 0;
	}

	private function build_default_asset_cdn_url( array $options, array $status_response ): string {
		return 'https://cdn.smoothcdn.com/[user]/[project]';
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
				$this->flash( 'success', $settings_saved_message );
				$token = $this->create_sync_progress_state( $attachment_ids );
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

	public function handle_sync_media(): void {
		$this->assert_admin_request( 'smoothcc_sync_media_action' );
		$return_page = $this->resolve_return_page( 'smooth-cdn-connector--assets' );

		if ( ! $this->settings->is_connected() ) {
			$this->flash( 'error', __( 'Connect to Smooth CDN first.', 'smooth-cdn-connector' ) );
			wp_safe_redirect( $this->admin_page_url( $return_page ) );
			exit;
		}

		$this->sync->refresh_asset_indexes();
		$attachment_ids = $this->sync->collect_syncable_media_ids();
		if ( empty( $attachment_ids ) ) {
			$this->flash( 'success', __( 'No enabled assets are ready for sync.', 'smooth-cdn-connector' ) );
			wp_safe_redirect( $this->admin_page_url( $return_page ) );
			exit;
		}

		if ( $this->has_post_flag( 'async_sync' ) ) {
			$token = $this->create_sync_progress_state( $attachment_ids );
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

		$summary = $this->sync->sync_syncable_media_items( 'manual_sync' );
			$this->flash(
			'success',
			sprintf(
				/* translators: 1: synced files count, 2: failed count, 3: skipped count */
				__( 'Sync finished. Synced files: %1$d, failed: %2$d, skipped: %3$d.', 'smooth-cdn-connector' ),
				(int) ( $summary['synced'] ?? 0 ),
				(int) ( $summary['failed'] ?? 0 ),
				(int) ( $summary['skipped'] ?? 0 )
			)
		);
		wp_safe_redirect( $this->admin_page_url( $return_page ) );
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
		$this->flash(
			empty( $delete_summary['failed'] ) ? 'success' : 'warning',
			empty( $delete_summary['failed'] )
				? __( 'Connector asset data purged. All assets are now disabled locally.', 'smooth-cdn-connector' )
				: sprintf(
					/* translators: %d: failed delete count */
					__( 'Connector asset data purged locally. Smooth CDN delete failed for %d files.', 'smooth-cdn-connector' ),
					(int) $delete_summary['failed']
				)
		);
		wp_safe_redirect( $this->admin_page_url( $return_page ) );
		exit;
	}

	public function handle_logout(): void {
		$this->assert_admin_request( 'smoothcc_logout_action' );
		$return_page = $this->resolve_return_page( 'smooth-cdn-connector--settings' );

		$this->settings->clear_shared_access_token();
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

		$this->flash( 'success', __( 'Logged out from Smooth CDN.', 'smooth-cdn-connector' ) );
		wp_safe_redirect( $this->admin_page_url( $return_page ) );
		exit;
	}

	public function handle_grant_access(): void {
		$this->assert_admin_request( 'smoothcc_grant_access_action' );
		$return_page = $this->resolve_return_page( 'smooth-cdn-connector--grant-access' );

		if ( ! $this->settings->is_connected() ) {
			$this->flash( 'error', __( 'Connect to Smooth CDN first.', 'smooth-cdn-connector' ) );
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
			$this->flash( 'error', __( 'Connect to Smooth CDN first.', 'smooth-cdn-connector' ) );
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

	public function handle_restore_cdn_asset(): void {
		$this->assert_admin_request( 'smoothcc_restore_cdn_asset_action' );

		if ( $this->settings->get_bool( 'delete_cdn_assets_with_media_items', false ) ) {
			$this->flash( 'error', __( 'Restore from CDN is available only when automatic CDN deletion is disabled.', 'smooth-cdn-connector' ) );
			wp_safe_redirect( $this->admin_page_url( 'smooth-cdn-connector--assets' ) );
			exit;
		}

		$asset_id = $this->read_post_text_param( 'asset_id' );
		$response = $this->client->get_project_assets();
		$assets   = ! empty( $response['success'] ) && isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [];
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

	public function handle_ajax_revoke_access(): void {
		$this->assert_ajax_request();

		if ( ! $this->settings->is_connected() ) {
			wp_send_json_error(
				[
					'message' => __( 'Connect to Smooth CDN first.', 'smooth-cdn-connector' ),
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

	public function maybe_handle_media_bulk_action(): void {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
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
										(string) ( $restore['errors'][ $attachment_id ] ?? __( 'Could not restore local media file from Smooth CDN.', 'smooth-cdn-connector' ) )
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
										? __( 'Protected flag removed and local media file restored from Smooth CDN.', 'smooth-cdn-connector' )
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
								(string) ( $restore['errors'][ $attachment_id ] ?? __( 'Could not restore local media file from Smooth CDN.', 'smooth-cdn-connector' ) )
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
						$this->repository->reset_sync_state( [ $attachment_id ] );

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
						$this->repository->reset_sync_state( [ $attachment_id ] );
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
		$updated  = empty( $attachment_ids ) ? 0 : $this->repository->set_syncable_bulk( $attachment_ids, $syncable );

		if ( $scope_action ) {
			$this->persist_scope_sync_default( $scope_kind, $scope_origin, $syncable );
		}

		if ( $syncable && ! empty( $attachment_ids ) ) {
			$this->repository->reset_sync_state( $attachment_ids );
			$token = $this->create_sync_progress_state( $attachment_ids, $scope_kind, $scope_origin, $scope_action );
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
			],
			15 * MINUTE_IN_SECONDS
		);

		wp_send_json_success(
			[
				'sessionKey'          => $session_key,
				'key_id'              => (string) ( $auth['key_id'] ?? '' ),
				'verification_url'    => (string) ( $auth['verification_url'] ?? '' ),
				'should_open_browser' => ! empty( $auth['should_open_browser'] ),
				'status'              => __( 'Waiting for Smooth CDN authentication…', 'smooth-cdn-connector' ),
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

		$this->flash( 'success', __( 'Connected to Smooth CDN.', 'smooth-cdn-connector' ) );

		wp_send_json_success(
			[
				'complete'    => true,
				'status'      => 'active',
				'redirectUrl' => $this->admin_page_url( 'smooth-cdn-connector--settings' ),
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

		$remaining_ids = isset( $state['remaining_ids'] ) && is_array( $state['remaining_ids'] ) ? array_values( $state['remaining_ids'] ) : [];
		if ( empty( $remaining_ids ) ) {
			$state['status'] = 'complete';
			$this->maybe_flash_sync_progress_summary( $state );
			$this->set_sync_progress_state( $sync_token, $state );
			wp_send_json_success( $this->build_sync_progress_response( $state, true ) );
		}

		$chunk_ids   = array_slice( $remaining_ids, 0, self::SYNC_PROGRESS_CHUNK_SIZE );
		$remaining   = array_slice( $remaining_ids, self::SYNC_PROGRESS_CHUNK_SIZE );
		$summary     = $this->sync->sync_selected_media_items( $chunk_ids, 'manual_sync' );
		$state['remaining_ids'] = $remaining;
		$state['processed']     += (int) ( $summary['processed'] ?? 0 );
		$state['synced']        += (int) ( $summary['synced'] ?? 0 );
		$state['failed']        += (int) ( $summary['failed'] ?? 0 );
		$state['skipped']       += (int) ( $summary['skipped'] ?? 0 );
		$state['errors']        = array_values( array_unique( array_merge( (array) ( $state['errors'] ?? [] ), array_values( (array) ( $summary['errors'] ?? [] ) ) ) ) );
		$state['status']        = empty( $state['remaining_ids'] ) ? 'complete' : 'running';

		if ( 'complete' === $state['status'] ) {
			$this->maybe_flash_sync_progress_summary( $state );
		}

		$this->set_sync_progress_state( $sync_token, $state );

		wp_send_json_success( $this->build_sync_progress_response( $state, 'complete' === $state['status'] ) );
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

		$remaining_ids = isset( $state['remaining_ids'] ) && is_array( $state['remaining_ids'] ) ? array_values( $state['remaining_ids'] ) : [];
		if ( empty( $remaining_ids ) ) {
			$state['status'] = 'complete';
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
			$state['errors'][] = (string) ( $delete['message'] ?? __( 'Could not purge Smooth CDN assets.', 'smooth-cdn-connector' ) );
		}

		$state['remaining_ids'] = $remaining;
		$state['status']        = empty( $remaining ) ? 'complete' : 'running';

		if ( 'complete' === $state['status'] ) {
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

		$chunk_ids             = array_slice( $remaining_ids, 0, self::UNSYNC_PROGRESS_CHUNK_SIZE );
		$remaining             = array_slice( $remaining_ids, self::UNSYNC_PROGRESS_CHUNK_SIZE );
		$restore              = $this->sync->restore_local_media_files_from_cdn( $chunk_ids );
		$failed_restore_ids   = isset( $restore['failed_ids'] ) && is_array( $restore['failed_ids'] ) ? array_values( array_map( 'intval', $restore['failed_ids'] ) ) : [];
		$successful_chunk_ids = array_values( array_diff( $chunk_ids, $failed_restore_ids ) );
		$asset_targets         = $this->repository->get_uploaded_asset_targets( $successful_chunk_ids );
		$delete_succeeded      = true;
		$delete_failed_message = '';
		$deleted_assets        = 0;

		if ( ! empty( $failed_restore_ids ) ) {
			$state['failed'] += count( $failed_restore_ids );

			$restore_errors = isset( $restore['errors'] ) && is_array( $restore['errors'] ) ? $restore['errors'] : [];
			foreach ( $failed_restore_ids as $failed_restore_id ) {
				$error_message = trim( (string) ( $restore_errors[ $failed_restore_id ] ?? __( 'Could not restore local media file from Smooth CDN.', 'smooth-cdn-connector' ) ) );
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
				$delete_failed_message = trim( (string) ( $delete['message'] ?? __( 'Could not delete assets from Smooth CDN.', 'smooth-cdn-connector' ) ) );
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
			$error_message = trim( (string) ( $errors[ $failed_id ] ?? __( 'Could not restore local media file from Smooth CDN.', 'smooth-cdn-connector' ) ) );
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

		$this->set_sync_progress_state(
			$token,
			[
				'remaining_ids' => array_values( array_map( 'intval', $attachment_ids ) ),
				'total'         => count( $attachment_ids ),
				'processed'     => 0,
				'synced'        => 0,
				'failed'        => 0,
				'skipped'       => 0,
				'errors'        => [],
				'status'        => 'pending',
				'scope_kind'    => sanitize_key( $scope_kind ),
				'scope_origin'  => sanitize_key( $scope_origin ),
				'scope_action'  => $scope_action,
			]
		);

		return $token;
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
			'failed'    => (int) ( $state['failed'] ?? 0 ),
			'skipped'   => (int) ( $state['skipped'] ?? 0 ),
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
			/* translators: 1: synced files count, 2: failed count, 3: skipped count */
			__( 'Sync finished. Synced files: %1$d, failed: %2$d, skipped: %3$d.', 'smooth-cdn-connector' ),
			(int) ( $state['synced'] ?? 0 ),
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
				/* translators: 1: deleted count, 2: disabled count, 3: failed count */
				__( 'Purge finished. Deleted in CDN: %1$d, disabled locally: %2$d, failed: %3$d.', 'smooth-cdn-connector' ),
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

	private function is_orphaned_cdn_media_asset( array $asset ): bool {
		if ( ! empty( $asset['parentAssetId'] ) ) {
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

	private function cdn_asset_belongs_to_existing_media_item( array $asset ): bool {
		$path     = trim( (string) ( $asset['path'] ?? '' ) );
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
					trim( (string) ( $target['path'] ?? '' ) ) === $path
					&& trim( (string) ( $target['filename'] ?? '' ) ) === $filename
				) {
					return true;
				}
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

	private function restore_cdn_asset_as_media_item( array $asset ): array {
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

		$download = $this->client->download_asset_to_file(
			add_query_arg( 'original', '1', $public_url ),
			$local_path,
			! empty( $asset['protected'] )
		);

		if ( empty( $download['success'] ) ) {
			return [
				'success' => false,
				'message' => (string) ( $download['message'] ?? __( 'Could not restore asset from Smooth CDN.', 'smooth-cdn-connector' ) ),
			];
		}

		foreach ( isset( $asset['variants'] ) && is_array( $asset['variants'] ) ? $asset['variants'] : [] as $variant ) {
			if ( ! is_array( $variant ) ) {
				continue;
			}

			$variant_filename = trim( (string) ( $variant['fileName'] ?? '' ) );
			$variant_url      = $this->client->build_public_asset_url( (string) ( $variant['path'] ?? $asset['path'] ?? '' ), $variant_filename );
			if ( '' === $variant_filename || '' === $variant_url ) {
				continue;
			}

			$variant_path = wp_normalize_path( trailingslashit( dirname( $local_path ) ) . $variant_filename );
			$variant_download = $this->client->download_asset_to_file(
				add_query_arg( 'original', '1', $variant_url ),
				$variant_path,
				! empty( $variant['protected'] ) || ! empty( $asset['protected'] )
			);

			if ( empty( $variant_download['success'] ) ) {
				return [
					'success' => false,
					'message' => (string) ( $variant_download['message'] ?? __( 'Could not restore one of the CDN asset variants.', 'smooth-cdn-connector' ) ),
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
				'message' => __( 'The file was downloaded, but WordPress could not create the Media Library item.', 'smooth-cdn-connector' ),
			];
		}

		update_post_meta( $attachment_id, '_wp_attached_file', $relative_path );

		require_once ABSPATH . 'wp-admin/includes/image.php';
		$metadata = wp_generate_attachment_metadata( $attachment_id, $local_path );
		if ( is_array( $metadata ) ) {
			wp_update_attachment_metadata( $attachment_id, $metadata );
		}

		$this->sync->refresh_media_index( [ $attachment_id ] );

		return [
			'success' => true,
			'message' => __( 'Asset restored from CDN and added back to the Media Library.', 'smooth-cdn-connector' ),
		];
	}

	private function build_relative_upload_path_from_cdn_asset( array $asset ): string {
		$path     = trim( (string) ( $asset['path'] ?? '' ), " \t\n\r\0\x0B/" );
		$filename = trim( (string) ( $asset['fileName'] ?? '' ) );

		if ( '' === $filename ) {
			return '';
		}

		$uploads        = wp_upload_dir();
		$uploads_baseurl = isset( $uploads['baseurl'] ) ? (string) $uploads['baseurl'] : '';
		$uploads_path    = wp_parse_url( $uploads_baseurl, PHP_URL_PATH );
		$uploads_path    = is_string( $uploads_path ) ? trim( $uploads_path, '/' ) : '';
		if ( '' !== $uploads_path && ( $path === $uploads_path || 0 === strpos( $path, $uploads_path . '/' ) ) ) {
			$path = ltrim( substr( $path, strlen( $uploads_path ) ), '/' );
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

	private function admin_page_url( string $page ): string {
		return add_query_arg( 'page', $page, admin_url( 'admin.php' ) );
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
