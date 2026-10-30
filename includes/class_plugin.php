<?php

namespace SmoothCDN\CDNConnector;

defined( 'ABSPATH' ) || exit;

class Plugin {
	private Settings $settings;
	private Media_Repository $repository;
	private Smooth_CDN_Client $client;
	private Media_Sync $sync;
	private Admin $admin;

	public function __construct() {
		$this->settings   = new Settings();
		$this->repository = new Media_Repository();
		$this->client     = new Smooth_CDN_Client( $this->settings );
		$this->sync       = new Media_Sync( $this->settings, $this->repository, $this->client );
		$this->admin      = new Admin( $this->settings, $this->sync, $this->client, $this->repository );
	}

	public function boot(): void {
		$this->sync->hooks();
		( new Upload_Limits( $this->settings ) )->hooks();
		add_action( 'smoothcc_expire_chunk_upload', static function ( $key, $path ) {
			if ( is_string( $path ) && dirname( $path ) === rtrim( get_temp_dir(), "/" ) && str_starts_with( basename( $path ), "smoothcc-" ) && is_file( $path ) ) unlink( $path );
			delete_transient( $key );
		}, 10, 2 );
		$this->admin->hooks();

		add_action( 'init', [ $this, 'maybe_prepare_plugin_connection' ], 4 );
		add_action( 'init', [ $this, 'maybe_initialize_sync_defaults' ], 5 );
		add_action( 'init', [ $this, 'maybe_enable_auto_sync_defaults' ], 6 );
		add_action( 'init', [ $this, 'maybe_manage_sync_schedule' ] );
		add_action( 'admin_init', [ $this, 'maybe_redirect_after_activation' ] );
	}

	public function maybe_initialize_sync_defaults(): void {
		if ( $this->settings->get_bool( 'sync_defaults_initialized', false ) ) {
			return;
		}

		$update_payload = [
			'sync_defaults_initialized' => true,
		];

		if ( ! $this->settings->has_explicit_sync_selection_defaults() ) {
			$update_payload['media_items_sync_enabled']      = true;
			$update_payload['codebase_assets_sync_enabled']  = false;
			$update_payload['codebase_source_sync_defaults'] = [];
		}

		$this->settings->update( $update_payload );
	}

	public function maybe_enable_auto_sync_defaults(): void {
		if ( ! get_option( 'scdn_cdn_connector_codebase_auto_sync_default_corrected', false ) ) {
			$this->settings->update(
				[
					'codebase_assets_sync_enabled' => false,
				]
			);
			$this->repository->disable_unsynced_items( 'enqueued_asset' );

			update_option( 'scdn_cdn_connector_codebase_auto_sync_default_corrected', true, false );
		}

		if ( get_option( 'scdn_cdn_connector_auto_sync_defaults_enabled_migrated', false ) ) {
			return;
		}

		$this->settings->update(
			[
				'auto_sync_enabled'            => true,
				'media_items_sync_enabled'     => true,
				'codebase_assets_sync_enabled' => false,
			]
		);
		$this->repository->enable_unsynced_items( 'media_item' );
		$this->repository->disable_unsynced_items( 'enqueued_asset' );

		update_option( 'scdn_cdn_connector_auto_sync_defaults_enabled_migrated', true, false );
	}

	public function maybe_manage_sync_schedule(): void {
		$this->sync->maybe_schedule_auto_sync();
	}

	public function maybe_prepare_plugin_connection(): void {
		$this->settings->maybe_migrate_access_token_to_plugin_auth();
	}

	public function maybe_redirect_after_activation(): void {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) || wp_doing_ajax() ) {
			return;
		}

		if ( ! get_option( 'scdn_cdn_connector_do_activation_redirect', false ) ) {
			return;
		}

		delete_option( 'scdn_cdn_connector_do_activation_redirect' );
		wp_safe_redirect( admin_url( 'admin.php?page=smooth-cdn-connector' ) );
		exit;
	}

	public static function activate(): void {
		$settings = new Settings();
		$stored   = get_option( Settings::OPTION_KEY, [] );
		$stored   = is_array( $stored ) ? $stored : [];
		$options  = array_merge( $settings->defaults(), $stored );

		update_option( Settings::OPTION_KEY, $options, false );
		update_option( Media_Repository::OPTION_KEY, get_option( Media_Repository::OPTION_KEY, [] ), false );
		update_option( 'scdn_cdn_connector_do_activation_redirect', true, false );
	}

	public static function deactivate(): void {
		$sync = new Media_Sync( new Settings(), new Media_Repository(), new Smooth_CDN_Client( new Settings() ) );
		$sync->clear_schedule();
	}
}
