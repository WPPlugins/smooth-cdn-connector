<?php

namespace SmoothCDN\CDNConnector;

class Settings {
	public const OPTION_KEY = 'scdn_cdn_connector_settings';
	private const LEGACY_OPTION_KEY = 'scdn_api_accelerator_settings';
	private const AUTH_OPTION_KEY = 'smoothbundle_cdn_connector_auth';
	private const AUTH_MIGRATION_OPTION_KEY = 'smoothbundle_cdn_connector_auth_migrated';
	private const LEGACY_SHARED_AUTH_OPTION_KEYS = [ 'smoothbundle_auth', 'smoothcdn_auth' ];
	private const AUTH_API_KEY_FIELD = 'api_key';

	public function defaults(): array {
		return [
			'connection_mode'              => '',
			'access_token'                 => '',
			'project_id'                   => '',
			'project_name'                 => '',
			'project_slug'                 => '',
			'user_slug'                    => '',
			'custom_domain' => '',
			'custom_subdomain'             => '',
			'connected'                    => false,
			'user_plan'                    => '',
			'user_id'                      => '',
			'user_email'                   => '',
			'account_storage'              => '',
			'assets_per_project'           => '',
			'protected_assets'             => false,
			'auto_sync_enabled'            => true,
			'auto_sync_frequency'          => 'hourly',
			'asset_mode'                   => 'sync_only',
			'delete_cdn_assets_with_media_items' => false,
			'media_items_sync_enabled'     => true,
			'codebase_assets_sync_enabled' => false,
			'codebase_source_sync_defaults'=> [],
			'sync_defaults_initialized'    => false,
			'last_sync'                    => '',
			'last_sync_timestamp'          => 0,
			'last_auto_sync'               => '',
			'last_auto_sync_timestamp'     => 0,
		];
	}

	public function all(): array {
		$data = $this->local_all();

		$auth_token = $this->get_plugin_access_token();
		if ( '' === $auth_token ) {
			$legacy_token = trim( (string) ( $data['access_token'] ?? '' ) );
			if ( '' !== $legacy_token ) {
				$auth_token = $legacy_token;
			}
		}

		$data['access_token'] = $auth_token;

		return $data;
	}

	public function maybe_migrate_access_token_to_plugin_auth(): void {
		$data         = $this->local_all();
		$legacy_token = trim( (string) ( $data['access_token'] ?? '' ) );
		$auth_token   = $this->get_plugin_access_token();

		if ( get_option( self::AUTH_MIGRATION_OPTION_KEY, false ) ) {
			return;
		}

		if ( '' === $auth_token ) {
			$candidate = '' !== $legacy_token ? $legacy_token : $this->get_legacy_shared_access_token();
			if ( '' !== $candidate ) {
				$this->set_plugin_access_token( $candidate );
			}
		}

		update_option( self::AUTH_MIGRATION_OPTION_KEY, true, false );

		if ( '' === $legacy_token ) {
			return;
		}

		$data['access_token'] = '';
		update_option( self::OPTION_KEY, $data, false );
	}

	public function get_access_token(): string {
		return trim( (string) $this->get( 'access_token', '' ) );
	}

	public function clear_access_token(): bool {
		return $this->set_plugin_access_token( '' );
	}

	public function get( string $key, $default = null ) {
		$data = $this->all();

		return scdn_cdn_connector_array_get( $data, $key, $default );
	}

	public function get_bool( string $key, bool $default = false ): bool {
		return (bool) $this->get( $key, $default );
	}

	public function set( string $key, $value ): bool {
		if ( ! array_key_exists( $key, $this->defaults() ) ) {
			return false;
		}

		$data = $this->local_all();

		if ( 'access_token' === $key ) {
			$this->set_plugin_access_token( (string) $value );
			$data['access_token'] = '';

			return update_option( self::OPTION_KEY, $data, false );
		}

		$data[ $key ] = $value;

		return update_option( self::OPTION_KEY, $data, false );
	}

	public function update( array $payload ): bool {
		$defaults = $this->defaults();
		$payload  = array_intersect_key( $payload, $defaults );

		if ( array_key_exists( 'access_token', $payload ) ) {
			$this->set_plugin_access_token( (string) $payload['access_token'] );
			unset( $payload['access_token'] );
		}

		$data = array_merge( $this->local_all(), $payload );
		$data['access_token'] = '';

		return update_option( self::OPTION_KEY, $data, false );
	}

	public function is_connected(): bool {
		return '' !== $this->get_access_token()
			&& $this->get_bool( 'connected', false )
			&& '' !== trim( (string) $this->get( 'project_id', '' ) );
	}

	public function is_paid(): bool {
		$plan = strtolower( trim( (string) $this->get( 'user_plan', '' ) ) );

		return is_numeric( $plan ) ? (int) $plan > 0 : in_array( $plan, [ 'starter', 'pro', 'paid', 'plus', 'business', 'enterprise' ], true );
	}

	private function local_all(): array {
		$stored   = get_option( self::OPTION_KEY, null );
		$defaults = $this->defaults();

		if ( ! is_array( $stored ) ) {
			$stored = $this->migrate_legacy_settings();
		}

		if ( ! is_array( $stored ) ) {
			$stored = [];
		}

		if ( isset( $stored['auto_scan_sync_frequency'] ) && ! isset( $stored['auto_sync_frequency'] ) ) {
			$stored['auto_sync_frequency'] = sanitize_key( (string) $stored['auto_scan_sync_frequency'] );
		}

		$stored['asset_mode'] = sanitize_key( (string) ( $stored['asset_mode'] ?? 'sync_only' ) );
		if ( ! in_array( $stored['asset_mode'], [ 'sync_only', 'sync_rewrite_urls', 'sync_rewrite_offload' ], true ) ) {
			$stored['asset_mode'] = 'sync_only';
		}

		if ( isset( $stored['codebase_source_sync_defaults'] ) && is_array( $stored['codebase_source_sync_defaults'] ) ) {
			$stored['codebase_source_sync_defaults'] = $this->sanitize_codebase_source_sync_defaults( $stored['codebase_source_sync_defaults'] );
		} else {
			$stored['codebase_source_sync_defaults'] = [];
		}

		$stored = array_intersect_key( $stored, $defaults );

		return array_merge( $defaults, $stored );
	}

	private function migrate_legacy_settings(): array {
		$legacy = get_option( self::LEGACY_OPTION_KEY, [] );
		if ( ! is_array( $legacy ) ) {
			return [];
		}

		$migrated = [
			'connection_mode'              => sanitize_key( (string) ( $legacy['connection_mode'] ?? '' ) ),
			'access_token'                 => (string) ( $legacy['access_token'] ?? '' ),
			'project_id'                   => sanitize_text_field( (string) ( $legacy['project_id'] ?? '' ) ),
			'project_slug'                 => sanitize_title( (string) ( $legacy['project_slug'] ?? '' ) ),
			'user_slug'                    => sanitize_title( (string) ( $legacy['user_slug'] ?? '' ) ),
			'custom_subdomain'             => sanitize_text_field( (string) ( $legacy['custom_subdomain'] ?? '' ) ),
			'connected'                    => ! empty( $legacy['connected'] ),
			'user_plan'                    => sanitize_text_field( (string) ( $legacy['user_plan'] ?? $legacy['plan'] ?? '' ) ),
			'user_id'                      => sanitize_text_field( (string) ( $legacy['user_id'] ?? '' ) ),
			'account_storage'              => sanitize_text_field( (string) ( $legacy['account_storage'] ?? '' ) ),
			'assets_per_project'           => sanitize_text_field( (string) ( $legacy['assets_per_project'] ?? '' ) ),
			'protected_assets'             => ! empty( $legacy['protected_assets'] ),
			'auto_sync_enabled'            => true,
			'auto_sync_frequency'          => sanitize_key( (string) ( $legacy['auto_scan_sync_frequency'] ?? 'hourly' ) ),
			'asset_mode'                   => 'sync_only',
			'delete_cdn_assets_with_media_items' => false,
			'media_items_sync_enabled'     => true,
			'codebase_assets_sync_enabled' => false,
			'codebase_source_sync_defaults'=> [],
			'sync_defaults_initialized'    => false,
			'last_sync'                    => sanitize_text_field( (string) ( $legacy['last_sync'] ?? '' ) ),
			'last_sync_timestamp'          => 0,
			'last_auto_sync'               => '',
			'last_auto_sync_timestamp'     => 0,
		];

		update_option( self::OPTION_KEY, array_merge( $this->defaults(), $migrated ), false );

		return $migrated;
	}

	private function get_plugin_access_token(): string {
		return $this->get_access_token_from_auth_option( self::AUTH_OPTION_KEY );
	}

	private function get_legacy_shared_access_token(): string {
		foreach ( self::LEGACY_SHARED_AUTH_OPTION_KEYS as $option_key ) {
			$token = $this->get_access_token_from_auth_option( $option_key );
			if ( '' !== $token ) {
				return $token;
			}
		}

		return '';
	}

	private function set_plugin_access_token( string $token ): bool {
		$token = trim( $token );

		if ( '' === $token ) {
			return delete_option( self::AUTH_OPTION_KEY );
		}

		return update_option(
			self::AUTH_OPTION_KEY,
			[
				self::AUTH_API_KEY_FIELD => $token,
				'updated_at'             => current_time( 'mysql' ),
			],
			false
		);
	}

	private function get_access_token_from_auth_option( string $option_key ): string {
		$stored = get_option( $option_key, [] );

		if ( is_string( $stored ) ) {
			return trim( sanitize_text_field( $stored ) );
		}

		if ( ! is_array( $stored ) ) {
			return '';
		}

		return trim( sanitize_text_field( (string) ( $stored[ self::AUTH_API_KEY_FIELD ] ?? '' ) ) );
	}

	private function sanitize_codebase_source_sync_defaults( array $defaults ): array {
		$sanitized = [];

		foreach ( $defaults as $source_key => $enabled ) {
			$source_key = sanitize_key( (string) $source_key );
			if ( '' === $source_key ) {
				continue;
			}

			$sanitized[ $source_key ] = ! empty( $enabled );
		}

		return $sanitized;
	}

	public function has_explicit_sync_selection_defaults(): bool {
		$stored = get_option( self::OPTION_KEY, null );
		if ( ! is_array( $stored ) ) {
			return false;
		}

		if ( array_key_exists( 'media_items_sync_enabled', $stored ) || array_key_exists( 'codebase_assets_sync_enabled', $stored ) ) {
			return true;
		}

		return ! empty( $stored['codebase_source_sync_defaults'] ) && is_array( $stored['codebase_source_sync_defaults'] );
	}
}
