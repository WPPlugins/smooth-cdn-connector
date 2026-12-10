<?php

namespace SmoothCDN\CDNConnector;

defined( 'ABSPATH' ) || exit;

use WP_Error;

class Smooth_CDN_Client {
	private const API_BASE_URL = 'https://api.smoothbundle.com';
	private const API_HOST = 'api.smoothbundle.com';
	private const AUTH_API_BASE_URL = 'https://smoothbundle.com/api';
	private const AUTH_API_HOST = 'smoothbundle.com';
	private const CDN_UPLOAD_URL = 'https://api.smoothbundle.com/upload/bulk';
	private const CDN_UPLOAD_HOST = 'api.smoothbundle.com';
	private const PUBLIC_CDN_HOST = 'cdn.smoothbundle.com';
	private const BULK_UPLOAD_CHUNK_SIZE = 10;
	private const BULK_UPLOAD_CHUNK_BYTES = 100000000;
	private const MAX_UPLOAD_PARALLEL_REQUESTS = 3;
	private const PLAYGROUND_UPLOAD_TIMEOUT = 60;
	private const VARIANT_UPLOAD_CHUNK_SIZE = 10;
	private const VARIANT_UPLOAD_CHUNK_BYTES = 100000000;
	private const MAX_SYNC_UPLOAD_SECONDS = 45;
	private const BULK_DELETE_CHUNK_SIZE = 3;
	private const BULK_UPDATE_CHUNK_SIZE = 10;
	private const BULK_DELETE_MAX_ATTEMPTS = 4;
	private const BULK_DELETE_RETRY_BASE_DELAY_US = 250000;
	private const STATUS_CACHE_TTL = 600;
	private const STATUS_CACHE_TRANSIENT_PREFIX = 'smoothcc_status_payload_';
	private const ARCHIVE_UPLOAD_EXTENSIONS = [
		'zip',
		'7z',
		'rar',
		'tar',
		'gz',
		'tgz',
		'bz2',
		'xz',
	];
	private const SUPPORTED_UPLOAD_EXTENSIONS = [
		'js',
		'mjs',
		'css',
		'woff2',
		'woff',
		'ttf',
		'otf',
		'png',
		'jpg',
		'jpeg',
		'webp',
		'avif',
		'svg',
		'pdf',
		'md',
		'doc',
		'docx',
		'xls',
		'xlsx',
		'ppt',
		'pptx',
		'odt',
		'ods',
		'odp',
		'json',
		'txt',
		'mp3',
		'ogg',
		'wav',
		'mp4',
		'm4v',
		'mov',
		'webm',
		'mkv',
		'wmv',
		'flv',
		'ogv',
		'avi',
		'3gp',
		'3g2',
		'mpg',
		'mpeg',
		'zip',
		'7z',
		'rar',
		'tar',
		'gz',
		'tgz',
		'bz2',
		'xz',
	];

	private Settings $settings;
	private ?array $project_assets_cache = null;

	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	public function start_cli_auth( bool $guest, bool $privacy_accepted, string $label ): array {
		if ( $guest && ! $privacy_accepted ) {
			return [
				'success' => false,
				'message' => __( 'You must accept Smooth Bundle Privacy Policy for guest mode.', 'smooth-cdn-connector' ),
			];
		}

		$payload = [
			'label' => $label,
		];

		if ( $guest ) {
			$payload['guest'] = true;
			$payload['name']  = trim( (string) get_bloginfo( 'name' ) );
			$payload['url']   = home_url( '/' );
		}

		$response = $this->request_json( 'POST', '/api/auth/cli', $payload );
		if ( empty( $response['success'] ) ) {
			return $response;
		}

		$data = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [];
		$key_id = (string) ( $data['key_id'] ?? '' );
		$url    = (string) ( $data['verification_url'] ?? '' );

		if ( '' === $key_id ) {
			return [
				'success' => false,
				'message' => __( 'Invalid authentication response from Smooth Bundle.', 'smooth-cdn-connector' ),
			];
		}

		if ( ! $guest && '' === $url ) {
			return [
				'success' => false,
				'message' => __( 'Verification URL is missing in authentication response.', 'smooth-cdn-connector' ),
			];
		}

		return [
			'success'             => true,
			'key_id'              => $key_id,
			'verification_url'    => $url,
			'should_open_browser' => ! $guest,
		];
	}

	public function poll_cli_auth( string $key_id ): array {
		$response = $this->request_json(
			'POST',
			'/api/auth/cli/poll',
			[
				'keyId' => $key_id,
			]
		);

		if ( empty( $response['success'] ) ) {
			return $response;
		}

		$data = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [];

		return [
			'success' => true,
			'status'  => (string) ( $data['status'] ?? '' ),
			'api_key' => (string) ( $data['api_key'] ?? '' ),
			'data'    => $data,
		];
	}

	public function activate_cli_token( string $api_key, string $mode ): array {
		$api_key = trim( $api_key );
		if ( '' === $api_key ) {
			return [
				'success' => false,
				'message' => __( 'API key is empty.', 'smooth-cdn-connector' ),
			];
		}

		$status_response = $this->request_json(
			'GET',
			'/api/status',
			[],
			[
				'Authorization' => 'Bearer ' . $api_key,
			]
		);

		if ( empty( $status_response['success'] ) ) {
			return [
				'success' => false,
				'message' => (string) ( $status_response['message'] ?? __( 'Could not fetch account metadata from Smooth Bundle.', 'smooth-cdn-connector' ) ),
			];
		}

		$status_data = isset( $status_response['data'] ) && is_array( $status_response['data'] ) ? $status_response['data'] : [];
		if ( isset( $status_data['data'] ) && is_array( $status_data['data'] ) ) {
			$status_data = $status_data['data'];
		}
		$this->sync_custom_domain_from_payload( $status_data );

		$requested_project_name = $this->build_project_name_from_domain();
		$project_request = [
			'name'          => $requested_project_name,
			'type'          => 'cdn_connector',
			'blockBots'     => false,
			'blockHeadless' => false,
			'failIfExist'   => false,
		];

		$project_response = $this->request_json(
			'POST',
			'/api/projects',
			$project_request,
			[
				'Authorization' => 'Bearer ' . $api_key,
			]
		);

		if ( empty( $project_response['success'] ) ) {
			return [
				'success' => false,
				'message' => (string) ( $project_response['message'] ?? __( 'Could not create Smooth Bundle project.', 'smooth-cdn-connector' ) ),
			];
		}

		$project_data = isset( $project_response['data'] ) && is_array( $project_response['data'] ) ? $project_response['data'] : [];
		if ( isset( $project_data['data'] ) && is_array( $project_data['data'] ) ) {
			$project_data = $project_data['data'];
		}
		$this->sync_custom_domain_from_payload( $project_data );

		$project_id = $this->extract_project_id( $project_data );
		if ( '' === $project_id ) {
			return [
				'success' => false,
				'message' => __( 'Project created but project identifier is missing in Smooth Bundle response.', 'smooth-cdn-connector' ),
			];
		}
		$project_name = $this->extract_project_name_from_payload( $project_data, $status_data );
		if ( '' === $project_name ) {
			$project_name = $requested_project_name;
		}

		$this->settings->update(
			[
				'connection_mode'    => in_array( $mode, [ 'account', 'guest' ], true ) ? $mode : 'account',
				'access_token'       => $api_key,
				'project_id'         => $project_id,
				'project_name'       => $project_name,
				'project_slug'       => $this->extract_project_slug_from_payload( $project_data, $status_data ),
				'user_slug'          => $this->extract_public_user_slug_from_status( $status_data ),
				'custom_domain' => $this->normalize_custom_domain( $project_data['customDomain'] ?? $project_data['project']['customDomain'] ?? '' ),
				'custom_subdomain'   => $this->extract_custom_subdomain( $project_data, $status_data ),
				'user_plan'          => $this->extract_user_plan( $status_data ),
				'user_id'            => $this->extract_user_id( $status_data ),
				'user_email'         => $this->extract_user_email( $status_data ),
				'account_storage'    => $this->extract_account_storage( $status_data ),
				'assets_per_project' => $this->extract_assets_per_project( $status_data ),
				'connected'          => true,
			]
		);

		return [
			'success'    => true,
			'message'    => __( 'Login successful.', 'smooth-cdn-connector' ),
			'project_id' => $project_id,
		];
	}

	public function activate_integration_token( string $api_key, string $project_id, string $mode ): array {
		$api_key    = trim( $api_key );
		$project_id = sanitize_text_field( trim( $project_id ) );
		if ( '' === $api_key || '' === $project_id ) {
			return [
				'success' => false,
				'message' => __( 'API key or project ID is empty.', 'smooth-cdn-connector' ),
			];
		}

		$headers = [
			'Authorization' => 'Bearer ' . $api_key,
		];

		$status_response = $this->request_json( 'GET', '/api/status', [], $headers );
		if ( empty( $status_response['success'] ) ) {
			return [
				'success' => false,
				'message' => (string) ( $status_response['message'] ?? __( 'Could not verify API key with Smooth Bundle.', 'smooth-cdn-connector' ) ),
			];
		}

		$status_data = isset( $status_response['data'] ) && is_array( $status_response['data'] ) ? $status_response['data'] : [];
		if ( isset( $status_data['data'] ) && is_array( $status_data['data'] ) ) {
			$status_data = $status_data['data'];
		}
		$this->sync_custom_domain_from_payload( $status_data );

		$project_response = $this->request_json(
			'GET',
			sprintf( '/api/projects/%s', rawurlencode( $project_id ) ),
			[],
			$headers
		);

		if ( empty( $project_response['success'] ) ) {
			return [
				'success' => false,
				'message' => (string) ( $project_response['message'] ?? __( 'Could not fetch Smooth Bundle project.', 'smooth-cdn-connector' ) ),
			];
		}

		$project_data = isset( $project_response['data'] ) && is_array( $project_response['data'] ) ? $project_response['data'] : [];
		if ( isset( $project_data['data'] ) && is_array( $project_data['data'] ) ) {
			$project_data = $project_data['data'];
		}
		$this->sync_custom_domain_from_payload( $project_data );

		$verified_project_id = $this->extract_project_id( $project_data );
		if ( '' === $verified_project_id || $verified_project_id !== $project_id ) {
			return [
				'success' => false,
				'message' => __( 'Smooth Bundle project verification failed.', 'smooth-cdn-connector' ),
			];
		}

		if ( 'cdn_connector' !== $this->extract_project_type( $project_data ) ) {
			return [
				'success' => false,
				'message' => __( 'Selected Smooth Bundle project is not a CDN Connector project.', 'smooth-cdn-connector' ),
			];
		}

		$this->settings->update(
			[
				'connection_mode'    => in_array( $mode, [ 'account', 'guest' ], true ) ? $mode : 'account',
				'access_token'       => $api_key,
				'project_id'         => $project_id,
				'project_name'       => $this->extract_project_name_from_payload( $project_data, $status_data ),
				'project_slug'       => $this->extract_project_slug_from_payload( $project_data, $status_data ),
				'user_slug'          => $this->extract_public_user_slug_from_status( $status_data ),
				'custom_domain' => $this->normalize_custom_domain( $project_data['customDomain'] ?? $project_data['project']['customDomain'] ?? '' ),
				'custom_subdomain'   => $this->extract_custom_subdomain( $project_data, $status_data ),
				'user_plan'          => $this->extract_user_plan( $status_data ),
				'user_id'            => $this->extract_user_id( $status_data ),
				'user_email'         => $this->extract_user_email( $status_data ),
				'account_storage'    => $this->extract_account_storage( $status_data ),
				'assets_per_project' => $this->extract_assets_per_project( $status_data ),
				'connected'          => true,
			]
		);

		return [
			'success'    => true,
			'message'    => __( 'Login successful.', 'smooth-cdn-connector' ),
			'project_id' => $project_id,
		];
	}

	public function get_cached_status_payload(): array {
		if ( ! $this->settings->is_connected() ) {
			return [
				'success' => false,
				'message' => __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ),
			];
		}

		$cache_key = $this->status_cache_transient_key();
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) && isset( $cached['success'] ) ) {
			if ( ! empty( $cached['success'] ) && isset( $cached['data'] ) && is_array( $cached['data'] ) ) {
				$this->maybe_update_account_state_from_status( $cached['data'] );
				return [
					'success' => true,
					'cached'  => true,
					'data'    => $cached['data'],
				];
			}

			return [
				'success' => false,
				'cached'  => true,
				'message' => (string) ( $cached['message'] ?? __( 'Could not fetch account metadata from Smooth Bundle.', 'smooth-cdn-connector' ) ),
				'code'    => isset( $cached['code'] ) ? (int) $cached['code'] : 0,
				'details' => (string) ( $cached['details'] ?? '' ),
				'data'    => isset( $cached['data'] ) && is_array( $cached['data'] ) ? $cached['data'] : [],
			];
		}

		$api_key = $this->settings->get_access_token();
		if ( '' === $api_key ) {
			return [
				'success' => false,
				'message' => __( 'API key is missing.', 'smooth-cdn-connector' ),
			];
		}

		$status_response = $this->request_json(
			'GET',
			'/api/status',
			[],
			[
				'Authorization' => 'Bearer ' . $api_key,
			]
		);

		if ( empty( $status_response['success'] ) ) {
			$error_payload = [
				'success' => false,
				'message' => (string) ( $status_response['message'] ?? __( 'Could not fetch account metadata from Smooth Bundle.', 'smooth-cdn-connector' ) ),
				'code'    => isset( $status_response['code'] ) ? (int) $status_response['code'] : 0,
				'details' => (string) ( $status_response['details'] ?? '' ),
				'data'    => isset( $status_response['data'] ) && is_array( $status_response['data'] ) ? $status_response['data'] : [],
			];

			set_transient( $cache_key, $error_payload, self::STATUS_CACHE_TTL );

			return $error_payload;
		}

		$status_data = $status_response['data'] ?? [];
		if ( isset( $status_data['data'] ) && is_array( $status_data['data'] ) ) {
			$status_data = $status_data['data'];
		}
		$this->sync_custom_domain_from_payload( $status_data );

		set_transient(
			$cache_key,
			[
				'success'    => true,
				'data'       => $status_data,
				'fetched_at' => time(),
			],
			self::STATUS_CACHE_TTL
		);

		$this->maybe_update_account_state_from_status( $status_data );

		return [
			'success' => true,
			'cached'  => false,
			'data'    => $status_data,
		];
	}

	public function clear_cached_status_payload(): void {
		delete_transient( $this->status_cache_transient_key() );
	}

	public function refresh_project_metadata(): array {
		if ( ! $this->settings->is_connected() ) {
			return [
				'success' => false,
				'message' => __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ),
			];
		}

		$project_id = trim( (string) $this->settings->get( 'project_id', '' ) );
		if ( '' === $project_id ) {
			return [
				'success' => false,
				'message' => __( 'Project ID is missing.', 'smooth-cdn-connector' ),
			];
		}

		$api_key = $this->settings->get_access_token();
		if ( '' === $api_key ) {
			return [
				'success' => false,
				'message' => __( 'API key is missing.', 'smooth-cdn-connector' ),
			];
		}

		$response = $this->request_json(
			'GET',
			sprintf( '/api/projects/%s', rawurlencode( $project_id ) ),
			[],
			[
				'Authorization' => 'Bearer ' . $api_key,
			]
		);

		if ( empty( $response['success'] ) ) {
			return [
				'success' => false,
				'message' => (string) ( $response['message'] ?? __( 'Could not fetch Smooth Bundle project.', 'smooth-cdn-connector' ) ),
				'code'    => isset( $response['code'] ) ? (int) $response['code'] : 0,
				'details' => (string) ( $response['details'] ?? '' ),
				'data'    => isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [],
			];
		}

		$project_data = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [];
		if ( isset( $project_data['data'] ) && is_array( $project_data['data'] ) ) {
			$project_data = $project_data['data'];
		}
		$this->sync_custom_domain_from_payload( $project_data );

		$updates      = [];
		$project_name = $this->extract_project_name_from_payload( $project_data, [] );
		if ( '' !== $project_name ) {
			$updates['project_name'] = $project_name;
		}

		$project_slug = $this->extract_project_slug_from_payload( $project_data, [] );
		if ( '' !== $project_slug ) {
			$updates['project_slug'] = $project_slug;
		}

		$custom_subdomain = $this->extract_custom_subdomain( $project_data, [] );
		if ( '' !== $custom_subdomain || '' !== trim( (string) $this->settings->get( 'custom_subdomain', '' ) ) ) {
			$updates['custom_subdomain'] = $custom_subdomain;
		}

		if ( ! empty( $updates ) ) {
			$this->settings->update( $updates );
		}

		return [
			'success' => true,
			'data'    => $project_data,
			'updates' => $updates,
		];
	}

	public function get_supported_upload_extensions(): array {
		return [ '*' ]; // All file types can be stored; optimization is format-specific.
	}

	public function is_supported_upload_file( string $filename ): bool {
		return trim( $filename ) !== "" && basename( $filename ) === $filename;
	}

	public function build_unsupported_file_type_message( string $filename ): string {
		return __( 'Invalid file name.', 'smooth-cdn-connector' );
	}

	private function is_archive_upload_extension( string $extension ): bool {
		return '' !== $extension && in_array( strtolower( $extension ), self::ARCHIVE_UPLOAD_EXTENSIONS, true );
	}

	private function has_paid_plan(): bool {
		$user_plan = trim( (string) $this->settings->get( 'user_plan', '' ) );
		if ( '' === $user_plan ) {
			return false;
		}

		if ( is_numeric( $user_plan ) ) {
			return (int) $user_plan > 0;
		}

		switch ( strtolower( $user_plan ) ) {
			case 'free':
				return false;
			default:
				return true;
		}
	}

	private function normalize_plan_value( string $plan ): ?int {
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

	public function update_project_custom_subdomain( string $custom_subdomain ): array {
		if ( ! $this->settings->is_connected() ) {
			return [
				'success' => false,
				'message' => __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ),
			];
		}

		$project_id = trim( (string) $this->settings->get( 'project_id', '' ) );
		if ( '' === $project_id ) {
			return [
				'success' => false,
				'message' => __( 'Project ID is missing.', 'smooth-cdn-connector' ),
			];
		}

		$api_key = $this->settings->get_access_token();
		if ( '' === $api_key ) {
			return [
				'success' => false,
				'message' => __( 'API key is missing.', 'smooth-cdn-connector' ),
			];
		}

		$custom_subdomain = $this->normalize_custom_subdomain( $custom_subdomain );

		$response = $this->request_json(
			'PATCH',
			sprintf( '/api/projects/%s', rawurlencode( $project_id ) ),
			[
				'customSubdomain' => $custom_subdomain,
				'clearCustomSubdomain' => '' === $custom_subdomain,
			],
			[
				'Authorization' => 'Bearer ' . $api_key,
			]
		);

		if ( empty( $response['success'] ) ) {
			return [
				'success' => false,
				'message' => (string) ( $response['message'] ?? __( 'Could not update project custom subdomain.', 'smooth-cdn-connector' ) ),
				'code'    => isset( $response['code'] ) ? (int) $response['code'] : 0,
				'details' => (string) ( $response['details'] ?? '' ),
				'data'    => isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [],
			];
		}

		$project_data = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [];
		if ( isset( $project_data['data'] ) && is_array( $project_data['data'] ) ) {
			$project_data = $project_data['data'];
		}
		$this->sync_custom_domain_from_payload( $project_data );

		$resolved_custom_subdomain = $this->extract_custom_subdomain( $project_data, [] );
		$updates                   = [
			'custom_domain' => $this->normalize_custom_domain( $project_data['customDomain'] ?? $project_data['project']['customDomain'] ?? '' ),
			'custom_subdomain' => '' !== $resolved_custom_subdomain ? $resolved_custom_subdomain : $custom_subdomain,
		];
		$project_slug              = $this->extract_project_slug_from_payload( $project_data, [] );
		if ( '' !== $project_slug ) {
			$updates['project_slug'] = $project_slug;
		}

		$this->settings->update( $updates );
		$this->clear_cached_status_payload();

		return [
			'success'          => true,
			'custom_subdomain' => (string) $updates['custom_subdomain'],
			'data'             => $project_data,
		];
	}

	public function get_connected_project_id(): string {
		return trim( (string) $this->settings->get( 'project_id', '' ) );
	}

	public function get_daily_asset_usage(): array {
		if ( ! $this->settings->is_connected() ) {
			return [
				'success' => false,
				'message' => __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ),
				'data'    => [],
			];
		}

		$token = trim( (string) $this->settings->get_access_token() );
		if ( '' === $token ) {
			return [
				'success' => false,
				'message' => __( 'API key is missing.', 'smooth-cdn-connector' ),
				'data'    => [],
			];
		}

		$project_id = trim( (string) $this->settings->get( 'project_id', '' ) );
		if ( '' === $project_id ) {
			return [
				'success' => false,
				'message' => __( 'Project ID is missing.', 'smooth-cdn-connector' ),
				'data'    => [],
			];
		}

		$response = $this->request_json(
			'GET',
			add_query_arg(
				[
					'project_id' => $project_id,
				],
				'/usage/assets/daily'
			),
			[],
			[
				'Authorization' => 'Bearer ' . $token,
			]
		);

		if ( empty( $response['success'] ) ) {
			return [
				'success' => false,
				'message' => (string) ( $response['message'] ?? __( 'Could not fetch daily asset usage from Smooth Bundle.', 'smooth-cdn-connector' ) ),
				'code'    => isset( $response['code'] ) ? (int) $response['code'] : 0,
				'details' => (string) ( $response['details'] ?? '' ),
				'data'    => isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [],
			];
		}

		$data = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [];

		return [
			'success' => true,
			'data'    => $data,
		];
	}

	public function get_project_assets(): array {
		if ( ! $this->settings->is_connected() ) {
			return [
				'success' => false,
				'message' => __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ),
				'data'    => [],
			];
		}

		$token      = trim( (string) $this->settings->get_access_token() );
		$project_id = trim( (string) $this->settings->get( 'project_id', '' ) );

		if ( '' === $token || '' === $project_id ) {
			return [
				'success' => false,
				'message' => '' === $token ? __( 'API key is missing.', 'smooth-cdn-connector' ) : __( 'Project ID is missing.', 'smooth-cdn-connector' ),
				'data'    => [],
			];
		}

		$response = $this->request_json(
			'GET',
			sprintf( '/projects/%s/assets', rawurlencode( $project_id ) ),
			[],
			[
				'Authorization' => 'Bearer ' . $token,
			]
		);

		if ( empty( $response['success'] ) ) {
			return [
				'success' => false,
				'message' => (string) ( $response['message'] ?? __( 'Could not fetch project assets from Smooth Bundle.', 'smooth-cdn-connector' ) ),
				'code'    => isset( $response['code'] ) ? (int) $response['code'] : 0,
				'details' => (string) ( $response['details'] ?? '' ),
				'data'    => isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [],
			];
		}

		return [
			'success' => true,
			'data'    => isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [],
		];
	}

	public function get_project_accesses(): array {
		if ( ! $this->settings->is_connected() ) {
			return [
				'success' => false,
				'message' => __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ),
				'data'    => [],
			];
		}

		$token = trim( (string) $this->settings->get_access_token() );
		if ( '' === $token ) {
			return [
				'success' => false,
				'message' => __( 'API key is missing.', 'smooth-cdn-connector' ),
				'data'    => [],
			];
		}

		$project_id = trim( (string) $this->settings->get( 'project_id', '' ) );
		if ( '' === $project_id ) {
			return [
				'success' => false,
				'message' => __( 'Project ID is missing.', 'smooth-cdn-connector' ),
				'data'    => [],
			];
		}

		$response = $this->request_json(
			'GET',
			sprintf( '/projects/%s/accesses', rawurlencode( $project_id ) ),
			[],
			[
				'Authorization' => 'Bearer ' . $token,
			]
		);

		if ( empty( $response['success'] ) ) {
			return [
				'success' => false,
				'message' => (string) ( $response['message'] ?? __( 'Could not fetch project accesses from Smooth Bundle.', 'smooth-cdn-connector' ) ),
				'code'    => isset( $response['code'] ) ? (int) $response['code'] : 0,
				'details' => (string) ( $response['details'] ?? '' ),
				'data'    => isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [],
			];
		}

		return [
			'success' => true,
			'data'    => isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [],
		];
	}

	public function get_project_collaborators(): array {
		if ( ! $this->settings->is_connected() ) {
			return [
				'success' => false,
				'message' => __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ),
				'data'    => [],
			];
		}

		$token      = trim( (string) $this->settings->get_access_token() );
		$project_id = trim( (string) $this->settings->get( 'project_id', '' ) );

		if ( '' === $token || '' === $project_id ) {
			return [
				'success' => false,
				'message' => '' === $token ? __( 'API key is missing.', 'smooth-cdn-connector' ) : __( 'Project ID is missing.', 'smooth-cdn-connector' ),
				'data'    => [],
			];
		}

		$response = $this->request_json(
			'GET',
			sprintf( '/projects/%s/collaborators', rawurlencode( $project_id ) ),
			[],
			[
				'Authorization' => 'Bearer ' . $token,
			]
		);

		if ( empty( $response['success'] ) ) {
			return [
				'success' => false,
				'message' => (string) ( $response['message'] ?? __( 'Could not fetch project collaborators from Smooth Bundle.', 'smooth-cdn-connector' ) ),
				'code'    => isset( $response['code'] ) ? (int) $response['code'] : 0,
				'details' => (string) ( $response['details'] ?? '' ),
				'data'    => isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [],
			];
		}

		return [
			'success' => true,
			'data'    => isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [],
		];
	}

	public function save_project_collaborator( string $email, array $permissions, string $collaborator_id = '' ): array {
		if ( ! $this->settings->is_connected() ) {
			return [
				'success' => false,
				'message' => __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ),
			];
		}

		$token      = trim( (string) $this->settings->get_access_token() );
		$project_id = trim( (string) $this->settings->get( 'project_id', '' ) );

		if ( '' === $token || '' === $project_id ) {
			return [
				'success' => false,
				'message' => '' === $token ? __( 'API key is missing.', 'smooth-cdn-connector' ) : __( 'Project ID is missing.', 'smooth-cdn-connector' ),
			];
		}

		$payload = [
			'canManageAllFiles'  => ! empty( $permissions['canManageAllFiles'] ),
			'canManageProtected' => ! empty( $permissions['canManageProtected'] ),
		];

		$method = '' === $collaborator_id ? 'POST' : 'PATCH';
		$path   = '' === $collaborator_id
			? sprintf( '/projects/%s/collaborators', rawurlencode( $project_id ) )
			: sprintf( '/projects/%s/collaborators/%s', rawurlencode( $project_id ), rawurlencode( $collaborator_id ) );

		if ( '' === $collaborator_id ) {
			$payload['email'] = $email;
		}

		$response = $this->request_json(
			$method,
			$path,
			$payload,
			[
				'Authorization' => 'Bearer ' . $token,
			]
		);

		if ( empty( $response['success'] ) ) {
			return [
				'success' => false,
				'message' => (string) ( $response['message'] ?? __( 'Could not save collaborator.', 'smooth-cdn-connector' ) ),
				'details' => (string) ( $response['details'] ?? '' ),
				'data'    => isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [],
			];
		}

		return [
			'success' => true,
			'data'    => isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [],
		];
	}

	public function remove_project_collaborator( string $collaborator_id ): array {
		if ( ! $this->settings->is_connected() ) {
			return [
				'success' => false,
				'message' => __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ),
			];
		}

		$token      = trim( (string) $this->settings->get_access_token() );
		$project_id = trim( (string) $this->settings->get( 'project_id', '' ) );
		$collaborator_id = trim( $collaborator_id );

		if ( '' === $token || '' === $project_id || '' === $collaborator_id ) {
			return [
				'success' => false,
				'message' => __( 'Missing collaborator data.', 'smooth-cdn-connector' ),
			];
		}

		$response = $this->request_json(
			'DELETE',
			sprintf( '/projects/%s/collaborators/%s', rawurlencode( $project_id ), rawurlencode( $collaborator_id ) ),
			[],
			[
				'Authorization' => 'Bearer ' . $token,
			]
		);

		if ( empty( $response['success'] ) ) {
			return [
				'success' => false,
				'message' => (string) ( $response['message'] ?? __( 'Could not remove collaborator.', 'smooth-cdn-connector' ) ),
				'details' => (string) ( $response['details'] ?? '' ),
			];
		}

		return [
			'success' => true,
			'data'    => isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [],
		];
	}

	public function grant_project_access( string $email, $assets, ?string $expires_at = null ): array {
		if ( ! $this->settings->is_connected() ) {
			return [
				'success' => false,
				'message' => __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ),
			];
		}

		$token = trim( (string) $this->settings->get_access_token() );
		if ( '' === $token ) {
			return [
				'success' => false,
				'message' => __( 'API key is missing.', 'smooth-cdn-connector' ),
			];
		}

		$project_id = trim( (string) $this->settings->get( 'project_id', '' ) );
		if ( '' === $project_id ) {
			return [
				'success' => false,
				'message' => __( 'Project ID is missing.', 'smooth-cdn-connector' ),
			];
		}

		if ( true === $assets ) {
			$normalized_assets = true;
		} elseif ( is_array( $assets ) ) {
			$normalized_assets = array_values( array_unique( array_filter( array_map( 'strval', $assets ) ) ) );
		} else {
			$normalized_assets = true;
		}

		$payload = [
			'email'     => $email,
			'assets'    => $normalized_assets,
			'expiresAt' => null,
		];

		if ( null !== $expires_at && '' !== trim( $expires_at ) ) {
			$payload['expiresAt'] = $expires_at;
		}

		$response = $this->request_json(
			'POST',
			sprintf( '/projects/%s/accesses/grant', rawurlencode( $project_id ) ),
			$payload,
			[
				'Authorization' => 'Bearer ' . $token,
			]
		);

		if ( empty( $response['success'] ) ) {
			return [
				'success' => false,
				'message' => (string) ( $response['message'] ?? __( 'Could not grant project access.', 'smooth-cdn-connector' ) ),
				'code'    => isset( $response['code'] ) ? (int) $response['code'] : 0,
				'details' => (string) ( $response['details'] ?? '' ),
				'data'    => isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [],
			];
		}

		return [
			'success' => true,
			'data'    => isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [],
		];
	}

	public function revoke_project_access( string $access_id ): array {
		if ( ! $this->settings->is_connected() ) {
			return [
				'success' => false,
				'message' => __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ),
			];
		}

		$token = trim( (string) $this->settings->get_access_token() );
		if ( '' === $token ) {
			return [
				'success' => false,
				'message' => __( 'API key is missing.', 'smooth-cdn-connector' ),
			];
		}

		$project_id = trim( (string) $this->settings->get( 'project_id', '' ) );
		if ( '' === $project_id ) {
			return [
				'success' => false,
				'message' => __( 'Project ID is missing.', 'smooth-cdn-connector' ),
			];
		}

		$access_id = trim( $access_id );
		if ( '' === $access_id ) {
			return [
				'success' => false,
				'message' => __( 'Access ID is missing.', 'smooth-cdn-connector' ),
			];
		}

		$response = $this->request_json(
			'POST',
			sprintf( '/projects/%s/accesses/%s/revoke', rawurlencode( $project_id ), rawurlencode( $access_id ) ),
			[],
			[
				'Authorization' => 'Bearer ' . $token,
			]
		);

		if ( empty( $response['success'] ) ) {
			return [
				'success' => false,
				'message' => (string) ( $response['message'] ?? __( 'Could not revoke project access.', 'smooth-cdn-connector' ) ),
				'code'    => isset( $response['code'] ) ? (int) $response['code'] : 0,
				'details' => (string) ( $response['details'] ?? '' ),
				'data'    => isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [],
			];
		}

		return [
			'success' => true,
			'data'    => isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [],
		];
	}

	public function delete_assets_bulk( array $assets ): array {
		if ( ! $this->settings->is_connected() ) {
			return [
				'success' => false,
				'message' => __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ),
			];
		}

		$project_id = trim( (string) $this->settings->get( 'project_id', '' ) );
		if ( '' === $project_id ) {
			return [
				'success' => false,
				'message' => __( 'Project ID is missing.', 'smooth-cdn-connector' ),
			];
		}

		$token = trim( (string) $this->settings->get_access_token() );
		if ( '' === $token ) {
			return [
				'success' => false,
				'message' => __( 'API key is missing.', 'smooth-cdn-connector' ),
			];
		}

		$normalized_assets = [];
		foreach ( $assets as $asset ) {
			if ( ! is_array( $asset ) ) {
				continue;
			}

			$path     = trim( (string) ( $asset['path'] ?? '' ) );
			$filename = trim( (string) ( $asset['filename'] ?? '' ) );
			if ( '' === $filename ) {
				continue;
			}

			$normalized_assets[ $path . '|' . $filename ] = [
				'path'     => $path,
				'filename' => $filename,
			];
		}

		if ( empty( $normalized_assets ) ) {
			return [
				'success' => true,
				'deleted' => 0,
				'data'    => [],
			];
		}

		$deleted_count = 0;
		$responses     = [];
		$chunks        = array_chunk( array_values( $normalized_assets ), self::BULK_DELETE_CHUNK_SIZE );

		foreach ( $chunks as $asset_chunk ) {
			$response = $this->request_bulk_asset_delete_chunk( $project_id, $asset_chunk, $token );

			if ( empty( $response['success'] ) ) {
				$error_message = trim( (string) ( $response['message'] ?? '' ) );
				$error_details = trim( (string) ( $response['details'] ?? '' ) );
				$error_text    = strtolower( $error_message . ' ' . $error_details );

				if ( false !== strpos( $error_text, 'asset not found' ) ) {
					$deleted_count += count( $asset_chunk );
					if ( isset( $response['data'] ) && is_array( $response['data'] ) ) {
						$responses[] = $response['data'];
					}
					continue;
				}

				return [
					'success' => false,
					'message' => (string) ( $response['message'] ?? __( 'Could not delete assets from Smooth Bundle.', 'smooth-cdn-connector' ) ),
					'details' => (string) ( $response['details'] ?? '' ),
					'deleted' => $deleted_count,
					'data'    => $responses,
				];
			}

			$deleted_count += count( $asset_chunk );
			if ( isset( $response['data'] ) && is_array( $response['data'] ) ) {
				$responses[] = $response['data'];
			}
		}

		return [
			'success' => true,
			'deleted' => $deleted_count,
			'data'    => $responses,
		];
	}

	private function request_bulk_asset_delete_chunk( string $project_id, array $asset_chunk, string $token ): array {
		$attempt  = 0;
		$response = [];

		do {
			++$attempt;
			$response = $this->request_json(
				'DELETE',
				sprintf( '/api/projects/%s/assets/bulk', rawurlencode( $project_id ) ),
				[
					'assets' => $asset_chunk,
				],
				[
					'Authorization' => 'Bearer ' . $token,
				]
			);

			if ( ! empty( $response['success'] ) || ! $this->is_concurrent_object_rate_limit_response( $response ) || $attempt >= self::BULK_DELETE_MAX_ATTEMPTS ) {
				return $response;
			}

			usleep( self::BULK_DELETE_RETRY_BASE_DELAY_US * $attempt );
		} while ( true );
	}

	private function is_concurrent_object_rate_limit_response( array $response ): bool {
		$message = strtolower(
			trim(
				(string) ( $response['message'] ?? '' )
				. ' '
				. (string) ( $response['details'] ?? '' )
				. ' '
				. (string) ( $response['error'] ?? '' )
			)
		);

		return false !== strpos( $message, 'reduce your concurrent request rate for the same object' )
			|| false !== strpos( $message, '10058' );
	}

	public function update_assets_protection_bulk( array $asset_ids, bool $is_protected ): array {
		if ( ! $this->settings->is_connected() ) {
			return [
				'success' => false,
				'message' => __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ),
			];
		}

		$project_id = trim( (string) $this->settings->get( 'project_id', '' ) );
		if ( '' === $project_id ) {
			return [
				'success' => false,
				'message' => __( 'Project ID is missing.', 'smooth-cdn-connector' ),
			];
		}

		$token = trim( (string) $this->settings->get_access_token() );
		if ( '' === $token ) {
			return [
				'success' => false,
				'message' => __( 'API key is missing.', 'smooth-cdn-connector' ),
			];
		}

		$normalized_asset_ids = array_values(
			array_filter(
				array_unique(
					array_map(
						static function ( $asset_id ): string {
							return trim( is_scalar( $asset_id ) ? (string) $asset_id : '' );
						},
						$asset_ids
					)
				)
			)
		);

		if ( empty( $normalized_asset_ids ) ) {
			return [
				'success' => false,
				'message' => __( 'Asset ID is missing.', 'smooth-cdn-connector' ),
			];
		}

		$updated_count = 0;
		$responses     = [];
		$chunks        = array_chunk( $normalized_asset_ids, self::BULK_UPDATE_CHUNK_SIZE );

		foreach ( $chunks as $asset_id_chunk ) {
			$response = $this->request_json(
				'PATCH',
				sprintf( '/api/projects/%s/assets/bulk', rawurlencode( $project_id ) ),
				[
					'asset_ids' => array_values( $asset_id_chunk ),
					'protected' => $is_protected,
				],
				[
					'Authorization' => 'Bearer ' . $token,
				]
			);

			if ( empty( $response['success'] ) ) {
				return [
					'success' => false,
					'message' => (string) ( $response['message'] ?? __( 'Could not update asset protection in Smooth Bundle.', 'smooth-cdn-connector' ) ),
					'details' => (string) ( $response['details'] ?? '' ),
					'updated' => $updated_count,
					'data'    => $responses,
				];
			}

			$updated_count += count( $asset_id_chunk );
			if ( isset( $response['data'] ) && is_array( $response['data'] ) ) {
				$responses[] = $response['data'];
			}
		}

		return [
			'success' => true,
			'updated' => $updated_count,
			'data'    => $responses,
		];
	}

	public function update_asset_location( string $asset_id, string $path, string $filename = '' ): array {
		if ( ! $this->settings->is_connected() ) {
			return [
				'success' => false,
				'message' => __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ),
			];
		}

		$asset_id   = trim( $asset_id );
		$path       = $this->normalize_cdn_asset_path( $path );
		$filename   = trim( $filename );
		$project_id = trim( (string) $this->settings->get( 'project_id', '' ) );
		$token      = trim( (string) $this->settings->get_access_token() );

		if ( '' === $asset_id || '' === $project_id || '' === $token ) {
			return [
				'success' => false,
				'message' => __( 'Asset ID, project ID, or API key is missing.', 'smooth-cdn-connector' ),
			];
		}

		$payload = [
			'path' => $path,
		];
		if ( '' !== $filename ) {
			$payload['fileName'] = $filename;
		}

		$request_path = sprintf( '/projects/%s/assets/%s', rawurlencode( $project_id ), rawurlencode( $asset_id ) );
		$response = $this->request_json(
			'PATCH',
			$request_path,
			$payload,
			[
				'Authorization' => 'Bearer ' . $token,
			]
		);

		if ( empty( $response['success'] ) ) {
			return [
				'success' => false,
				'message' => (string) ( $response['message'] ?? __( 'Could not update asset path in Smooth Bundle.', 'smooth-cdn-connector' ) ),
				'details' => (string) ( $response['details'] ?? '' ),
				'data'    => isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [],
			];
		}

		return [
			'success' => true,
			'data'    => isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [],
		];
	}

	public function upload_media_assets_bulk( array $assets ): array {
		$started_at = microtime( true );

		if ( ! $this->settings->is_connected() ) {
			return [
				'success' => false,
				'message' => __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ),
				'results' => [],
			];
		}

		$results    = [];
		$project_id = trim( (string) $this->settings->get( 'project_id', '' ) );
		$token      = $this->settings->get_access_token();
		$headers    = $this->apply_local_host_header_if_needed(
			[
				'Authorization' => 'Bearer ' . $token,
			],
			self::CDN_UPLOAD_URL,
			self::CDN_UPLOAD_HOST
		);

		$normalized_assets = [];
		foreach ( $assets as $asset ) {
			if ( ! is_array( $asset ) ) {
				continue;
			}

			$asset_key  = isset( $asset['id'] ) ? (string) $asset['id'] : '';
			$file_path  = isset( $asset['file_path'] ) ? trim( (string) $asset['file_path'] ) : '';
			$path       = isset( $asset['path'] ) ? $this->normalize_cdn_asset_path( (string) $asset['path'] ) : '/';
			$filename   = isset( $asset['filename'] ) ? (string) $asset['filename'] : '';
			$mime_type  = isset( $asset['mime_type'] ) ? (string) $asset['mime_type'] : 'application/octet-stream';
			$protected  = ! empty( $asset['protected'] );
			$root_asset_key   = isset( $asset['root_asset_key'] ) ? trim( (string) $asset['root_asset_key'] ) : '';
			$parent_asset_key = isset( $asset['parent_asset_key'] ) ? trim( (string) $asset['parent_asset_key'] ) : '';
			$is_original      = ! isset( $asset['is_original'] ) || ! empty( $asset['is_original'] );

			if ( '' === $asset_key || '' === $file_path || ! is_file( $file_path ) || '' === $filename ) {
				$results[ $asset_key ] = [
					'success' => false,
					'message' => __( 'Media file is missing or invalid.', 'smooth-cdn-connector' ),
				];
				continue;
			}

			$normalized_assets[] = [
				'id'        => $asset_key,
				'path'      => $path,
				'filename'  => $filename,
				'file_path' => $file_path,
				'mime_type' => $mime_type,
				'protected' => $protected,
				'root_asset_key'   => '' !== $root_asset_key ? $root_asset_key : $asset_key,
				'parent_asset_key' => $parent_asset_key,
				'is_original'      => $is_original,
				'skip_variants'    => true,
			];
		}

		if ( empty( $normalized_assets ) ) {
			return [
				'success' => true,
				'results' => $results,
			];
		}

		$grouped_assets = [];
		foreach ( $normalized_assets as $asset ) {
			$path      = $this->normalize_cdn_asset_path( (string) ( $asset['path'] ?? '' ) );
			$protected = ! empty( $asset['protected'] );
			$group_key = ( $protected ? '1|' : '0|' ) . $path;

			if ( ! isset( $grouped_assets[ $group_key ] ) ) {
				$grouped_assets[ $group_key ] = [
					'path'      => $path,
					'protected' => $protected,
					'assets'    => [],
				];
			}

			$grouped_assets[ $group_key ]['assets'][] = $asset;
		}

		foreach ( $grouped_assets as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}

			$path           = trim( (string) ( $group['path'] ?? '' ) );
			$path_protected = ! empty( $group['protected'] );
			$path_assets    = isset( $group['assets'] ) && is_array( $group['assets'] ) ? $group['assets'] : [];
			$families       = $this->group_media_upload_assets_by_root( $path_assets );
			$chunks         = $this->chunk_media_upload_families_by_original_size( array_values( $families ), self::BULK_UPLOAD_CHUNK_SIZE, self::BULK_UPLOAD_CHUNK_BYTES );

			$pending_family_requests = [];
			foreach ( $chunks as $chunk_families ) {
				$families_to_upload = [];
				$chunk_assets       = [];

				foreach ( $chunk_families as $family ) {
					if ( ! is_array( $family ) ) {
						continue;
					}

					$original_asset = isset( $family['original'] ) && is_array( $family['original'] ) ? $family['original'] : null;
					$family_variants = isset( $family['variants'] ) && is_array( $family['variants'] ) ? $family['variants'] : [];

					if ( ! is_array( $original_asset ) ) {
						foreach ( $family_variants as $variant_asset ) {
							if ( ! is_array( $variant_asset ) ) {
								continue;
							}

							$variant_key = trim( (string) ( $variant_asset['id'] ?? '' ) );
							if ( '' === $variant_key ) {
								continue;
							}

							$results[ $variant_key ] = [
								'success' => false,
								'message' => __( 'Original media asset is missing, so size variants could not be uploaded.', 'smooth-cdn-connector' ),
							];
						}

						continue;
					}

					$families_to_upload[] = [
						'original' => $original_asset,
						'variants' => $family_variants,
					];
					$chunk_assets[] = $original_asset;
					foreach ( $family_variants as $family_variant ) {
						if ( is_array( $family_variant ) ) {
							$chunk_assets[] = $family_variant;
						}
					}
				}

				if ( $this->upload_time_budget_exceeded( $started_at ) ) {
					$results = array_replace( $results, $this->build_upload_time_budget_results( $chunk_assets ) );
					continue;
				}

				if ( ! empty( $families_to_upload ) ) {
					$prepared_request = $this->build_prepared_media_asset_families_upload_request( $project_id, $path, $path_protected, $families_to_upload, $headers );
					$results          = array_replace( $results, isset( $prepared_request['results'] ) && is_array( $prepared_request['results'] ) ? $prepared_request['results'] : [] );

					if ( ! empty( $prepared_request['request'] ) && ! empty( $prepared_request['assets'] ) ) {
						$pending_family_requests[] = $prepared_request;
					}

					if ( count( $pending_family_requests ) >= $this->upload_request_batch_size() ) {
						$results = array_replace( $results, $this->execute_prepared_media_upload_requests( $pending_family_requests ) );
						$pending_family_requests = [];
					}
				}
			}

			if ( ! empty( $pending_family_requests ) ) {
				$results = array_replace( $results, $this->execute_prepared_media_upload_requests( $pending_family_requests ) );
			}
		}

		return [
			'success' => true,
			'results' => $results,
		];
	}

	public function upload_media_asset_variants_bulk( array $assets ): array {
		$started_at = microtime( true );

		if ( ! $this->settings->is_connected() ) {
			return [
				'success' => false,
				'message' => __( 'Connect to Smooth Bundle first.', 'smooth-cdn-connector' ),
				'results' => [],
			];
		}

		$results    = [];
		$project_id = trim( (string) $this->settings->get( 'project_id', '' ) );
		$token      = $this->settings->get_access_token();
		$headers    = $this->apply_local_host_header_if_needed(
			[
				'Authorization' => 'Bearer ' . $token,
			],
			self::CDN_UPLOAD_URL,
			self::CDN_UPLOAD_HOST
		);

		$normalized_assets = [];
		foreach ( $assets as $asset ) {
			if ( ! is_array( $asset ) ) {
				continue;
			}

			$asset_key       = isset( $asset['id'] ) ? trim( (string) $asset['id'] ) : '';
			$file_path       = isset( $asset['file_path'] ) ? trim( (string) $asset['file_path'] ) : '';
			$filename        = isset( $asset['filename'] ) ? trim( (string) $asset['filename'] ) : '';
			$parent_asset_id = isset( $asset['parent_asset_id'] ) ? trim( (string) $asset['parent_asset_id'] ) : '';

			if ( '' === $asset_key || '' === $file_path || ! is_file( $file_path ) || '' === $filename || '' === $parent_asset_id ) {
				$results[ $asset_key ] = [
					'success' => false,
					'message' => __( 'Media variant is missing, invalid, or has no parent CDN asset.', 'smooth-cdn-connector' ),
				];
				continue;
			}

			$normalized_assets[] = [
				'id'              => $asset_key,
				'path'            => isset( $asset['path'] ) ? $this->normalize_cdn_asset_path( (string) $asset['path'] ) : '/',
				'filename'        => $filename,
				'file_path'       => $file_path,
				'mime_type'       => isset( $asset['mime_type'] ) ? (string) $asset['mime_type'] : 'application/octet-stream',
				'protected'       => ! empty( $asset['protected'] ),
				'parent_asset_id' => $parent_asset_id,
			];
		}

		if ( empty( $normalized_assets ) ) {
			return [
				'success' => true,
				'results' => $results,
			];
		}

		$grouped_assets = [];
		foreach ( $normalized_assets as $asset ) {
			$path      = $this->normalize_cdn_asset_path( (string) ( $asset['path'] ?? '' ) );
			$protected = ! empty( $asset['protected'] );
			$group_key = ( $protected ? '1|' : '0|' ) . $path;

			if ( ! isset( $grouped_assets[ $group_key ] ) ) {
				$grouped_assets[ $group_key ] = [
					'path'      => $path,
					'protected' => $protected,
					'assets'    => [],
				];
			}

			$grouped_assets[ $group_key ]['assets'][] = $asset;
		}

		foreach ( $grouped_assets as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}

			$path           = trim( (string) ( $group['path'] ?? '' ) );
			$path_protected = ! empty( $group['protected'] );
			$path_assets    = isset( $group['assets'] ) && is_array( $group['assets'] ) ? $group['assets'] : [];

			$pending_variant_requests = [];
			foreach ( $this->chunk_upload_assets_by_size( $path_assets, self::VARIANT_UPLOAD_CHUNK_SIZE, self::VARIANT_UPLOAD_CHUNK_BYTES ) as $variant_upload_chunk ) {
				if ( $this->upload_time_budget_exceeded( $started_at ) ) {
					$results = array_replace( $results, $this->build_upload_time_budget_results( $variant_upload_chunk ) );
					continue;
				}

				$prepared_request = $this->build_prepared_media_assets_upload_request( $project_id, $path, $path_protected, $variant_upload_chunk, $headers );
				$results          = array_replace( $results, isset( $prepared_request['results'] ) && is_array( $prepared_request['results'] ) ? $prepared_request['results'] : [] );

				if ( ! empty( $prepared_request['request'] ) && ! empty( $prepared_request['assets'] ) ) {
					$pending_variant_requests[] = $prepared_request;
				}

				if ( count( $pending_variant_requests ) >= $this->upload_request_batch_size() ) {
					$results = array_replace( $results, $this->execute_prepared_media_upload_requests( $pending_variant_requests ) );
					$pending_variant_requests = [];
				}
			}

			if ( ! empty( $pending_variant_requests ) ) {
				$results = array_replace( $results, $this->execute_prepared_media_upload_requests( $pending_variant_requests ) );
			}
		}

		return [
			'success' => true,
			'results' => $results,
		];
	}

	public function build_public_asset_url( string $path, string $filename ): string {
		$filename = trim( $filename );
		if ( '' === $filename ) {
			return '';
		}

		$custom_domain = $this->normalize_custom_domain( $this->settings->get( 'custom_domain', '' ) );
		if ( '' !== $custom_domain ) {
			return 'https://' . $custom_domain . $this->encode_path_for_public_url( $path ) . '/' . $this->encode_filename_for_public_url( $filename );
		}

		$custom_subdomain = $this->normalize_custom_subdomain( $this->settings->get( 'custom_subdomain', '' ) );
		if ( '' !== $custom_subdomain ) {
			return sprintf(
				'https://%s.smoothbundle.com%s/%s',
				rawurlencode( $custom_subdomain ),
				$this->encode_path_for_public_url( $path ),
				$this->encode_filename_for_public_url( $filename )
			);
		}

		$user_slug    = trim( (string) $this->settings->get( 'user_slug', '' ) );
		$project_slug = trim( (string) $this->settings->get( 'project_slug', '' ) );

		if ( '' === $user_slug || '' === $project_slug ) {
			return '';
		}

		return sprintf(
			'https://%s/%s/%s%s/%s',
			rtrim( self::PUBLIC_CDN_HOST, '/' ),
			rawurlencode( $user_slug ),
			rawurlencode( $project_slug ),
			$this->encode_path_for_public_url( $path ),
			$this->encode_filename_for_public_url( $filename )
		);
	}

	public function download_asset_to_file( string $url, string $local_file_path, bool $is_protected = false ): array {
		$url             = trim( $url );
		$local_file_path = wp_normalize_path( trim( $local_file_path ) );

		if ( '' === $url || '' === $local_file_path ) {
			return [
				'success' => false,
				'message' => __( 'Asset URL or local file path is missing.', 'smooth-cdn-connector' ),
			];
		}

		$directory = wp_normalize_path( dirname( $local_file_path ) );
		if ( '' === $directory || '.' === $directory ) {
			return [
				'success' => false,
				'message' => __( 'Could not determine local restore directory.', 'smooth-cdn-connector' ),
			];
		}

		if ( ! is_dir( $directory ) && ! wp_mkdir_p( $directory ) ) {
			return [
				'success' => false,
				'message' => __( 'Could not create local restore directory.', 'smooth-cdn-connector' ),
				'details' => $directory,
			];
		}

		$headers = [];
		if ( $is_protected ) {
			$token = trim( (string) $this->settings->get_access_token() );
			if ( '' === $token ) {
				return [
					'success' => false,
					'message' => __( 'API key is missing.', 'smooth-cdn-connector' ),
				];
			}

			$headers['Authorization'] = 'Bearer ' . $token;
		}

		$response = $this->request_binary( $url, $headers );

		if ( empty( $response['success'] ) ) {
			return $response;
		}

		$bytes_written = file_put_contents( $local_file_path, (string) ( $response['body'] ?? '' ) );
		if ( false === $bytes_written ) {
			return [
				'success' => false,
				'message' => __( 'Could not write restored asset to the local filesystem.', 'smooth-cdn-connector' ),
				'details' => $local_file_path,
			];
		}

		clearstatcache( true, $local_file_path );

		return [
			'success' => true,
			'bytes'   => (int) $bytes_written,
			'path'    => $local_file_path,
		];
	}

	private function request_json( string $method, string $path, array $payload = [], array $headers = [] ): array {
		if ( 0 === strpos( $path, 'http://' ) || 0 === strpos( $path, 'https://' ) ) {
			$url  = $path;
			$host = is_string( wp_parse_url( $url, PHP_URL_HOST ) ) ? (string) wp_parse_url( $url, PHP_URL_HOST ) : self::API_HOST;
		} else {
			$is_auth  = $this->is_auth_api_path( $path );
			$base_url = $is_auth ? self::AUTH_API_BASE_URL : self::API_BASE_URL;
			$host     = $is_auth ? self::AUTH_API_HOST : self::API_HOST;
			$base_url = rtrim( $base_url, '/' );
			$path     = '/' . ltrim( $path, '/' );

			if ( '/api' === substr( $base_url, -4 ) && 0 === strpos( $path, '/api/' ) ) {
				$path = substr( $path, 4 );
			} elseif ( ! $is_auth && 0 === strpos( $path, '/api/' ) ) {
				$path = substr( $path, 4 );
			}

			$url = $base_url . $path;
		}

		$headers = $this->apply_local_host_header_if_needed( $headers, $url, $host );
		$args = [
			'method'  => strtoupper( $method ),
			'timeout' => 20,
			'headers' => array_merge(
				[
					'Accept'     => 'application/json',
					'User-Agent' => $this->build_http_user_agent(),
				],
				$headers
			),
		];

		if ( ! empty( $payload ) ) {
			$args['body']                    = wp_json_encode( $payload );
			$args['headers']['Content-Type'] = 'application/json';
		}

		$response = wp_remote_request( $url, $args );

		if ( $response instanceof WP_Error ) {
			return [
				'success' => false,
				'message' => __( 'Smooth Bundle request failed.', 'smooth-cdn-connector' ),
				'code'    => 0,
				'data'    => [],
				'details' => $response->get_error_message(),
			];
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );
		$data = is_array( $data ) ? $data : [];

		if ( $code < 200 || $code >= 300 ) {
			return [
				'success' => false,
				'message' => $this->extract_http_error_message_from_payload( $data, __( 'Smooth Bundle request failed.', 'smooth-cdn-connector' ) ),
				'code'    => $code,
				'data'    => $data,
				'details' => $this->response_body_snippet( $body ),
			];
		}

		return [
			'success' => true,
			'code'    => $code,
			'data'    => $data,
		];
	}

	private function request_multipart( string $method, string $url, array $fields, array $headers = [] ): array {
		$payload  = $this->build_multipart_request_payload( $fields, $headers );
		$response = $this->request_upload_http(
			$url,
			[
				'method'  => strtoupper( $method ),
				'timeout' => defined( 'USE_FETCH_FOR_REQUESTS' ) && USE_FETCH_FOR_REQUESTS ? self::PLAYGROUND_UPLOAD_TIMEOUT : 30,
				'headers' => (array) ( $payload['headers'] ?? [] ),
				'body'    => (string) ( $payload['body'] ?? '' ),
			]
		);

		if ( $response instanceof WP_Error ) {
			return [
				'success' => false,
				'message' => __( 'Smooth Bundle upload failed.', 'smooth-cdn-connector' ),
				'code'    => 0,
				'data'    => [],
				'details' => $this->upload_transport_error_details( $response->get_error_message() ),
			];
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );
		$data = is_array( $data ) ? $data : [];

		if ( $code < 200 || $code >= 300 ) {
			return [
				'success' => false,
				'message' => $this->extract_http_error_message_from_payload( $data, __( 'Smooth Bundle upload failed.', 'smooth-cdn-connector' ) ),
				'code'    => $code,
				'data'    => $data,
				'details' => $this->response_body_snippet( $body ),
			];
		}

		return [
			'success' => true,
			'code'    => $code,
			'data'    => $data,
		];
	}

	private function request_upload_http( string $url, array $args ) {
		if ( ! defined( 'USE_FETCH_FOR_REQUESTS' ) || ! USE_FETCH_FOR_REQUESTS ) {
			return wp_remote_request( $url, $args );
		}

		$curl_transport = class_exists( '\WpOrg\Requests\Transport\Curl' )
			? '\WpOrg\Requests\Transport\Curl'
			: ( class_exists( '\Requests_Transport_cURL' ) ? '\Requests_Transport_cURL' : '' );
		if ( '' === $curl_transport || ! $curl_transport::test( [ 'ssl' => true ] ) ) {
			return wp_remote_request( $url, $args );
		}

		// Trust the certificate configured by Playground for its internal TCP/TLS bridge.
		// WordPress otherwise supplies its own CA bundle, which cannot verify that bridge.
		$ca_bundle = (string) ini_get( 'curl.cainfo' );
		if ( '' !== $ca_bundle && is_readable( $ca_bundle ) ) {
			$args['sslcertificates'] = $ca_bundle;
		}

		// Playground's Fetch transport JSON-encodes the body, which breaks binary uploads.
		// Select cURL after Playground's hook, retaining WordPress HTTP policy and filters.
		$select_transport = static function ( $request_url, $headers, $body, $method, &$options ) use ( $url, $args, $curl_transport ): void {
			if (
				$url === $request_url && $args['method'] === $method && $args['body'] === $body
				&& 'Wp_Http_Fetch' === ( $options['transport'] ?? null )
			) {
				$options['transport'] = $curl_transport;
			}
		};

		add_action( 'requests-requests.before_request', $select_transport, PHP_INT_MAX, 5 );
		try {
			return wp_remote_request( $url, $args );
		} finally {
			remove_action( 'requests-requests.before_request', $select_transport, PHP_INT_MAX );
		}
	}

	private function request_multipart_multiple( array $requests ): array {
		// Playground selects its Fetch/Dummy transport through WordPress HTTP hooks.
		// Calling Requests directly bypasses those hooks, including disabled networking.
		if ( defined( 'USE_FETCH_FOR_REQUESTS' ) ) {
			return $this->request_multipart_multiple_sequential( $requests );
		}

		if ( count( $requests ) <= 1 ) {
			$responses = [];
			foreach ( $requests as $request_key => $request ) {
				if ( ! is_array( $request ) ) {
					continue;
				}

				$responses[ $request_key ] = $this->request_multipart(
					(string) ( $request['method'] ?? 'POST' ),
					(string) ( $request['url'] ?? self::CDN_UPLOAD_URL ),
					isset( $request['fields'] ) && is_array( $request['fields'] ) ? $request['fields'] : [],
					isset( $request['headers'] ) && is_array( $request['headers'] ) ? $request['headers'] : []
				);
			}

			return $responses;
		}

		$requests_class = class_exists( '\WpOrg\Requests\Requests' )
			? '\WpOrg\Requests\Requests'
			: ( class_exists( '\Requests' ) ? '\Requests' : '' );

		if ( '' === $requests_class ) {
			return $this->request_multipart_multiple_sequential( $requests );
		}

		$prepared_requests = [];
		foreach ( $requests as $request_key => $request ) {
			if ( ! is_array( $request ) ) {
				continue;
			}

			$payload = $this->build_multipart_request_payload(
				isset( $request['fields'] ) && is_array( $request['fields'] ) ? $request['fields'] : [],
				isset( $request['headers'] ) && is_array( $request['headers'] ) ? $request['headers'] : []
			);

			$prepared_requests[ $request_key ] = [
				'url'     => (string) ( $request['url'] ?? self::CDN_UPLOAD_URL ),
				'headers' => (array) ( $payload['headers'] ?? [] ),
				'data'    => (string) ( $payload['body'] ?? '' ),
				'type'    => strtoupper( (string) ( $request['method'] ?? 'POST' ) ),
				'options' => [
					'timeout' => 30,
				],
			];
		}

		if ( empty( $prepared_requests ) ) {
			return [];
		}

		try {
			$raw_responses = $requests_class::request_multiple( $prepared_requests );
		} catch ( \Throwable $e ) {
			return $this->request_multipart_multiple_sequential( $requests );
		}

		$responses = [];
		foreach ( $prepared_requests as $request_key => $request ) {
			$responses[ $request_key ] = $this->normalize_requests_multipart_response( $raw_responses[ $request_key ] ?? null );
		}

		return $responses;
	}

	private function request_multipart_multiple_sequential( array $requests ): array {
		$responses = [];

		foreach ( $requests as $request_key => $request ) {
			if ( ! is_array( $request ) ) {
				continue;
			}

			$responses[ $request_key ] = $this->request_multipart(
				(string) ( $request['method'] ?? 'POST' ),
				(string) ( $request['url'] ?? self::CDN_UPLOAD_URL ),
				isset( $request['fields'] ) && is_array( $request['fields'] ) ? $request['fields'] : [],
				isset( $request['headers'] ) && is_array( $request['headers'] ) ? $request['headers'] : []
			);
		}

		return $responses;
	}

	private function normalize_requests_multipart_response( $response ): array {
		if ( $response instanceof WP_Error ) {
			return [
				'success' => false,
				'message' => __( 'Smooth Bundle upload failed.', 'smooth-cdn-connector' ),
				'code'    => 0,
				'data'    => [],
				'details' => $this->upload_transport_error_details( $response->get_error_message() ),
			];
		}

		if ( $response instanceof \Throwable ) {
			return [
				'success' => false,
				'message' => __( 'Smooth Bundle upload failed.', 'smooth-cdn-connector' ),
				'code'    => 0,
				'data'    => [],
				'details' => $this->upload_transport_error_details( $response->getMessage() ),
			];
		}

		if ( ! is_object( $response ) ) {
			return [
				'success' => false,
				'message' => __( 'Smooth Bundle upload failed.', 'smooth-cdn-connector' ),
				'code'    => 0,
				'data'    => [],
				'details' => __( 'Upload response was empty.', 'smooth-cdn-connector' ),
			];
		}

		$code = isset( $response->status_code ) ? (int) $response->status_code : 0;
		$body = isset( $response->body ) ? (string) $response->body : '';
		$data = json_decode( $body, true );
		$data = is_array( $data ) ? $data : [];

		if ( $code < 200 || $code >= 300 ) {
			return [
				'success' => false,
				'message' => $this->extract_http_error_message_from_payload( $data, __( 'Smooth Bundle upload failed.', 'smooth-cdn-connector' ) ),
				'code'    => $code,
				'data'    => $data,
				'details' => $this->response_body_snippet( $body ),
			];
		}

		return [
			'success' => true,
			'code'    => $code,
			'data'    => $data,
		];
	}

	private function upload_transport_error_details( string $details ): string {
		if (
			defined( 'USE_FETCH_FOR_REQUESTS' ) && USE_FETCH_FOR_REQUESTS
			&& false !== strpos( $details, 'Missing header/body separator' )
		) {
			return __( 'WordPress Playground could not send this upload. Its Fetch transport may fail when encoding binary file contents as JSON. Try syncing this file on a standard WordPress installation.', 'smooth-cdn-connector' ) . ' | ' . $details;
		}

		return $details;
	}

	private function request_binary( string $url, array $headers = [] ): array {
		$host    = is_string( wp_parse_url( $url, PHP_URL_HOST ) ) ? (string) wp_parse_url( $url, PHP_URL_HOST ) : self::PUBLIC_CDN_HOST;
		$headers = $this->apply_local_host_header_if_needed( $headers, $url, $host );
		$response = wp_remote_request(
			$url,
			[
				'method'  => 'GET',
				'timeout' => 30,
				'headers' => array_merge(
					[
						'Accept'     => '*/*',
						'User-Agent' => $this->build_http_user_agent(),
						'Sec-CH-UA'  => '"Smooth CDN Connector";v="1", "WordPress";v="1"',
						'Sec-CH-UA-Platform' => '"WordPress"',
					],
					$headers
				),
			]
		);

		if ( $response instanceof WP_Error ) {
			return [
				'success' => false,
				'message' => __( 'Could not download asset from Smooth Bundle.', 'smooth-cdn-connector' ),
				'code'    => 0,
				'details' => $response->get_error_message(),
			];
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );

		if ( $code < 200 || $code >= 300 ) {
			return [
				'success' => false,
				'message' => __( 'Could not download asset from Smooth Bundle.', 'smooth-cdn-connector' ),
				'code'    => $code,
				'details' => $this->response_body_snippet( $body ),
			];
		}

		return [
			'success' => true,
			'code'    => $code,
			'body'    => $body,
		];
	}

	private function build_multipart_request_payload( array $fields, array $headers = [] ): array {
		$boundary = '----smoothcc' . wp_generate_password( 20, false, false );
		$body     = '';

		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) || empty( $field['name'] ) ) {
				continue;
			}

			$body .= "--{$boundary}\r\n";
			$body .= 'Content-Disposition: form-data; name="' . (string) $field['name'] . '"';

			if ( isset( $field['filename'] ) ) {
				$body .= '; filename="' . (string) $field['filename'] . "\"\r\n";
				$body .= 'Content-Type: ' . (string) ( $field['type'] ?? 'application/octet-stream' ) . "\r\n\r\n";
				$body .= (string) ( $field['contents'] ?? '' ) . "\r\n";
				continue;
			}

			$body .= "\r\n\r\n" . (string) ( $field['contents'] ?? '' ) . "\r\n";
		}

		$body .= "--{$boundary}--\r\n";

		return [
			'headers' => array_merge(
				[
					'Accept'       => 'application/json',
					'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
					'User-Agent'   => $this->build_http_user_agent(),
				],
				$headers
			),
			'body' => $body,
		];
	}

	private function build_http_user_agent(): string {
		$version = defined( 'SMOOTH_CDN_CONNECTOR_VERSION' ) ? (string) SMOOTH_CDN_CONNECTOR_VERSION : 'dev';
		$home    = trim( (string) home_url( '/' ) );

		return sprintf( 'Smooth-CDN-Connector/%s; %s', $version, $home );
	}

	private function build_project_name_from_domain(): string {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$host = '' === $host ? 'wordpress-site' : preg_replace( '/^www\./', '', strtolower( $host ) );

		return sprintf( 'CDN Connector - %s', $host );
	}

	private function extract_project_id( array $project_data ): string {
		$candidates = [
			$project_data['id'] ?? '',
			$project_data['project_id'] ?? '',
			$project_data['projectId'] ?? '',
			$project_data['uuid'] ?? '',
		];

		if ( isset( $project_data['project'] ) && is_array( $project_data['project'] ) ) {
			$candidates[] = $project_data['project']['id'] ?? '';
			$candidates[] = $project_data['project']['project_id'] ?? '';
			$candidates[] = $project_data['project']['projectId'] ?? '';
			$candidates[] = $project_data['project']['uuid'] ?? '';
		}

		foreach ( $candidates as $candidate ) {
			if ( is_scalar( $candidate ) && '' !== trim( (string) $candidate ) ) {
				return sanitize_text_field( (string) $candidate );
			}
		}

		return '';
	}

	private function extract_project_type( array $project_data ): string {
		$candidates = [
			$project_data['type'] ?? '',
			$project_data['project_type'] ?? '',
			$project_data['projectType'] ?? '',
		];

		if ( isset( $project_data['project'] ) && is_array( $project_data['project'] ) ) {
			$candidates[] = $project_data['project']['type'] ?? '';
			$candidates[] = $project_data['project']['project_type'] ?? '';
			$candidates[] = $project_data['project']['projectType'] ?? '';
		}

		foreach ( $candidates as $candidate ) {
			if ( is_scalar( $candidate ) ) {
				$type = sanitize_key( (string) $candidate );
				if ( '' !== $type ) {
					return $type;
				}
			}
		}

		return '';
	}

	private function extract_project_slug_from_payload( array $project_data, array $status_data = [] ): string {
		$candidates = [
			$project_data['slug'] ?? '',
			$project_data['project_slug'] ?? '',
			$status_data['project_slug'] ?? '',
		];

		if ( isset( $project_data['project'] ) && is_array( $project_data['project'] ) ) {
			$candidates[] = $project_data['project']['slug'] ?? '';
			$candidates[] = $project_data['project']['project_slug'] ?? '';
		}

		if ( isset( $status_data['project'] ) && is_array( $status_data['project'] ) ) {
			$candidates[] = $status_data['project']['slug'] ?? '';
			$candidates[] = $status_data['project']['project_slug'] ?? '';
		}

		if ( isset( $status_data['currentProject'] ) && is_array( $status_data['currentProject'] ) ) {
			$candidates[] = $status_data['currentProject']['slug'] ?? '';
		}

		foreach ( $candidates as $candidate ) {
			$slug = $this->normalize_public_slug( $candidate );
			if ( '' !== $slug ) {
				return $slug;
			}
		}

		return '';
	}

	private function extract_project_name_from_payload( array $project_data, array $status_data = [] ): string {
		$candidates = [
			$project_data['name'] ?? '',
			$project_data['project_name'] ?? '',
			$project_data['projectName'] ?? '',
			$status_data['project_name'] ?? '',
			$status_data['projectName'] ?? '',
		];

		if ( isset( $project_data['project'] ) && is_array( $project_data['project'] ) ) {
			$candidates[] = $project_data['project']['name'] ?? '';
			$candidates[] = $project_data['project']['project_name'] ?? '';
			$candidates[] = $project_data['project']['projectName'] ?? '';
		}

		if ( isset( $status_data['project'] ) && is_array( $status_data['project'] ) ) {
			$candidates[] = $status_data['project']['name'] ?? '';
			$candidates[] = $status_data['project']['project_name'] ?? '';
			$candidates[] = $status_data['project']['projectName'] ?? '';
		}

		if ( isset( $status_data['currentProject'] ) && is_array( $status_data['currentProject'] ) ) {
			$candidates[] = $status_data['currentProject']['name'] ?? '';
			$candidates[] = $status_data['currentProject']['project_name'] ?? '';
			$candidates[] = $status_data['currentProject']['projectName'] ?? '';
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

	private function extract_public_user_slug_from_status( array $status_data ): string {
		$candidates = [
			$status_data['user_slug'] ?? '',
			$status_data['slug'] ?? '',
			$status_data['username'] ?? '',
			$status_data['handle'] ?? '',
		];

		if ( isset( $status_data['user'] ) && is_array( $status_data['user'] ) ) {
			$candidates[] = $status_data['user']['slug'] ?? '';
			$candidates[] = $status_data['user']['username'] ?? '';
			$candidates[] = $status_data['user']['handle'] ?? '';
			$candidates[] = $status_data['user']['user_slug'] ?? '';
		}

		foreach ( $candidates as $candidate ) {
			$slug = $this->normalize_public_slug( $candidate );
			if ( '' !== $slug ) {
				return $slug;
			}
		}

		return '';
	}

	private function extract_custom_subdomain( array $project_data = [], array $status_data = [] ): string {
		$candidates = [
			$project_data['customSubdomain'] ?? '',
			$project_data['custom_subdomain'] ?? '',
			$status_data['customSubdomain'] ?? '',
			$status_data['custom_subdomain'] ?? '',
		];

		if ( isset( $project_data['project'] ) && is_array( $project_data['project'] ) ) {
			$candidates[] = $project_data['project']['customSubdomain'] ?? '';
			$candidates[] = $project_data['project']['custom_subdomain'] ?? '';
		}

		foreach ( $candidates as $candidate ) {
			$custom_subdomain = $this->normalize_custom_subdomain( $candidate );
			if ( '' !== $custom_subdomain ) {
				return $custom_subdomain;
			}
		}

		return '';
	}

	private function normalize_custom_subdomain( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$raw = strtolower( trim( sanitize_text_field( (string) $value ) ) );
		if ( '' === $raw ) {
			return '';
		}

		$raw = preg_replace( '#^https?://#', '', $raw );
		$raw = preg_replace( '#\.smoothbundle\.com/?$#', '', $raw );
		$raw = trim( (string) $raw, " \t\n\r\0\x0B./" );
		if ( '' === $raw ) {
			return '';
		}

		$normalized = preg_replace( '/[^a-z0-9-]+/', '-', $raw );
		$normalized = trim( (string) $normalized, '-' );
		if ( '' === $normalized ) {
			return '';
		}

		return substr( $normalized, 0, 63 );
	}

	private function extract_user_plan( array $status_data ): string {
		$candidates = [
			$status_data['plan'] ?? '',
		];

		if ( isset( $status_data['user'] ) && is_array( $status_data['user'] ) ) {
			$candidates[] = $status_data['user']['plan'] ?? '';
		}

		foreach ( $candidates as $candidate ) {
			if ( is_numeric( $candidate ) ) {
				return [ -1 => 'guest', 0 => 'free', 1 => 'starter', 2 => 'pro', 3 => 'enterprise' ][ (int) $candidate ] ?? (string) (int) $candidate;
			}

			if ( is_scalar( $candidate ) ) {
				$value = strtolower( trim( (string) $candidate ) );
				if ( '' !== $value ) {
					return $value;
				}
			}
		}

		return '';
	}

	private function extract_user_id( array $status_data ): string {
		$candidates = [
			$status_data['user_id'] ?? '',
			$status_data['id'] ?? '',
		];

		if ( isset( $status_data['user'] ) && is_array( $status_data['user'] ) ) {
			$candidates[] = $status_data['user']['id'] ?? '';
			$candidates[] = $status_data['user']['user_id'] ?? '';
		}

		foreach ( $candidates as $candidate ) {
			if ( is_scalar( $candidate ) ) {
				$value = trim( (string) $candidate );
				if ( '' !== $value ) {
					return sanitize_text_field( $value );
				}
			}
		}

		return '';
	}

	private function extract_user_email( array $status_data ): string {
		$candidates = [
			$status_data['email'] ?? '',
			$status_data['user_email'] ?? '',
			$status_data['userEmail'] ?? '',
		];

		if ( isset( $status_data['user'] ) && is_array( $status_data['user'] ) ) {
			$candidates[] = $status_data['user']['email'] ?? '';
			$candidates[] = $status_data['user']['user_email'] ?? '';
			$candidates[] = $status_data['user']['userEmail'] ?? '';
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

	private function extract_assets_per_project( array $status_data ): string {
		$candidates = [
			$status_data['assetsPerProject'] ?? '',
			$status_data['assets_per_project'] ?? '',
		];

		if ( isset( $status_data['limits'] ) && is_array( $status_data['limits'] ) ) {
			$candidates[] = $status_data['limits']['assetsPerProject'] ?? '';
			$candidates[] = $status_data['limits']['assets_per_project'] ?? '';
		}

		foreach ( $candidates as $candidate ) {
			if ( is_scalar( $candidate ) ) {
				$value = trim( (string) $candidate );
				if ( '' !== $value ) {
					return sanitize_text_field( $value );
				}
			}
		}

		return '';
	}

	private function extract_account_storage( array $status_data ): string {
		$candidates = [
			$status_data['accountStorage'] ?? '',
			$status_data['account_storage'] ?? '',
			$status_data['storage'] ?? '',
			$status_data['storageLimit'] ?? '',
			$status_data['storage_limit'] ?? '',
			$status_data['maxStorage'] ?? '',
			$status_data['max_storage'] ?? '',
		];

		if ( isset( $status_data['limits'] ) && is_array( $status_data['limits'] ) ) {
			$candidates[] = $status_data['limits']['accountStorage'] ?? '';
			$candidates[] = $status_data['limits']['account_storage'] ?? '';
			$candidates[] = $status_data['limits']['storage'] ?? '';
			$candidates[] = $status_data['limits']['storageLimit'] ?? '';
			$candidates[] = $status_data['limits']['storage_limit'] ?? '';
			$candidates[] = $status_data['limits']['maxStorage'] ?? '';
			$candidates[] = $status_data['limits']['max_storage'] ?? '';
		}

		if ( isset( $status_data['usage'] ) && is_array( $status_data['usage'] ) ) {
			$candidates[] = $status_data['usage']['accountStorage'] ?? '';
			$candidates[] = $status_data['usage']['account_storage'] ?? '';
			$candidates[] = $status_data['usage']['maxStorage'] ?? '';
			$candidates[] = $status_data['usage']['max_storage'] ?? '';
			$candidates[] = $status_data['usage']['storageLimit'] ?? '';
			$candidates[] = $status_data['usage']['storage_limit'] ?? '';
		}

		if ( isset( $status_data['user'] ) && is_array( $status_data['user'] ) ) {
			$candidates[] = $status_data['user']['accountStorage'] ?? '';
			$candidates[] = $status_data['user']['account_storage'] ?? '';
			$candidates[] = $status_data['user']['storageLimit'] ?? '';
			$candidates[] = $status_data['user']['storage_limit'] ?? '';
			$candidates[] = $status_data['user']['maxStorage'] ?? '';
			$candidates[] = $status_data['user']['max_storage'] ?? '';
		}

		foreach ( $candidates as $candidate ) {
			if ( is_scalar( $candidate ) ) {
				$value = trim( (string) $candidate );
				if ( '' !== $value ) {
					return sanitize_text_field( $value );
				}
			}
		}

		return '';
	}

	private function extract_asset_id_from_upload_payload( array $data ): string {
		$candidates = [
			$data['id'] ?? '',
			$data['_id'] ?? '',
			$data['asset_id'] ?? '',
			$data['assetId'] ?? '',
			$data['uuid'] ?? '',
		];

		if ( isset( $data['asset'] ) && is_array( $data['asset'] ) ) {
			$candidates[] = $data['asset']['id'] ?? '';
			$candidates[] = $data['asset']['_id'] ?? '';
			$candidates[] = $data['asset']['asset_id'] ?? '';
			$candidates[] = $data['asset']['assetId'] ?? '';
			$candidates[] = $data['asset']['uuid'] ?? '';
		}

		if ( isset( $data['data'] ) && is_array( $data['data'] ) ) {
			$candidates[] = $data['data']['id'] ?? '';
			$candidates[] = $data['data']['_id'] ?? '';
			$candidates[] = $data['data']['asset_id'] ?? '';
			$candidates[] = $data['data']['assetId'] ?? '';
			$candidates[] = $data['data']['uuid'] ?? '';

			if ( isset( $data['data']['asset'] ) && is_array( $data['data']['asset'] ) ) {
				$candidates[] = $data['data']['asset']['id'] ?? '';
				$candidates[] = $data['data']['asset']['_id'] ?? '';
				$candidates[] = $data['data']['asset']['asset_id'] ?? '';
				$candidates[] = $data['data']['asset']['assetId'] ?? '';
				$candidates[] = $data['data']['asset']['uuid'] ?? '';
			}
		}

		if ( isset( $data['response'] ) && is_array( $data['response'] ) ) {
			$candidates[] = $data['response']['id'] ?? '';
			$candidates[] = $data['response']['_id'] ?? '';
			$candidates[] = $data['response']['asset_id'] ?? '';
			$candidates[] = $data['response']['assetId'] ?? '';
			$candidates[] = $data['response']['uuid'] ?? '';

			if ( isset( $data['response']['asset'] ) && is_array( $data['response']['asset'] ) ) {
				$candidates[] = $data['response']['asset']['id'] ?? '';
				$candidates[] = $data['response']['asset']['_id'] ?? '';
				$candidates[] = $data['response']['asset']['asset_id'] ?? '';
				$candidates[] = $data['response']['asset']['assetId'] ?? '';
				$candidates[] = $data['response']['asset']['uuid'] ?? '';
			}

			if ( isset( $data['response']['data'] ) && is_array( $data['response']['data'] ) ) {
				$candidates[] = $data['response']['data']['id'] ?? '';
				$candidates[] = $data['response']['data']['_id'] ?? '';
				$candidates[] = $data['response']['data']['asset_id'] ?? '';
				$candidates[] = $data['response']['data']['assetId'] ?? '';
				$candidates[] = $data['response']['data']['uuid'] ?? '';

				if ( isset( $data['response']['data']['asset'] ) && is_array( $data['response']['data']['asset'] ) ) {
					$candidates[] = $data['response']['data']['asset']['id'] ?? '';
					$candidates[] = $data['response']['data']['asset']['_id'] ?? '';
					$candidates[] = $data['response']['data']['asset']['asset_id'] ?? '';
					$candidates[] = $data['response']['data']['asset']['assetId'] ?? '';
					$candidates[] = $data['response']['data']['asset']['uuid'] ?? '';
				}
			}
		}

		foreach ( $candidates as $candidate ) {
			if ( is_scalar( $candidate ) && '' !== trim( (string) $candidate ) ) {
				return sanitize_text_field( (string) $candidate );
			}
		}

		return '';
	}

	private function upload_large_media_asset( string $project_id, string $path, bool $protected, array $asset, array $headers ): array {
		$file_path = $asset['file_path'];
		$size = filesize( $file_path );
		$part_size = 8 * 1024 * 1024;
		$key = 'smoothcc_upload_' . hash( 'sha256', wp_json_encode( [ $project_id, $path, $protected, $asset['filename'], $asset['parent_asset_id'] ?? '', $file_path, $size, filemtime( $file_path ) ] ) );
		$session = get_transient( $key );
		$started_at = microtime( true );
		$stream = null;
		$request = function ( string $endpoint, $body, bool $binary = false ) use ( $headers ): array {
			$response = $this->request_upload_http( self::API_BASE_URL . '/upload/multipart/' . $endpoint, [
				'method' => 'POST', 'timeout' => 60,
				'headers' => array_merge( $headers, [ 'Content-Type' => $binary ? 'application/octet-stream' : 'application/json' ] ),
				'body' => $binary ? $body : wp_json_encode( $body ),
			] );
			if ( is_wp_error( $response ) ) throw new \RuntimeException( $response->get_error_message() );
			$payload = json_decode( wp_remote_retrieve_body( $response ), true );
			$status = wp_remote_retrieve_response_code( $response );
			if ( $status < 200 || $status >= 300 || ! is_array( $payload ) || ! empty( $payload['error'] ) ) {
				throw new \RuntimeException( is_string( $payload['error'] ?? null ) ? $payload['error'] : 'Large file upload failed.' );
			}
			return $payload;
		};
		try {
			if ( ! is_array( $session ) || empty( $session['token'] ) ) {
				$session = $request( 'init', [
					'projectId' => $project_id, 'fileName' => $asset['filename'], 'fileSize' => $size,
					'contentType' => $asset['mime_type'] ?? 'application/octet-stream',
					'path' => $path, 'protected' => $protected, 'optimized' => 0, 'skipVariants' => true,
					'parentAssetId' => $asset['parent_asset_id'] ?? null,
				] );
				if ( empty( $session['token'] ) ) throw new \RuntimeException( 'Upload session missing.' );
				$session['parts'] = [];
				set_transient( $key, $session, 23 * HOUR_IN_SECONDS );
			}
			$stream = fopen( $file_path, 'rb' );
			if ( false === $stream ) throw new \RuntimeException( 'Cannot open media file.' );
			$offset = count( $session['parts'] ) * $part_size;
			if ( 0 !== fseek( $stream, min( $offset, $size ) ) ) throw new \RuntimeException( 'Cannot seek media file.' );
			while ( $offset < $size ) {
				$length = min( $part_size, $size - $offset );
				$bytes = '';
				while ( strlen( $bytes ) < $length ) {
					$chunk = fread( $stream, $length - strlen( $bytes ) );
					if ( false === $chunk || '' === $chunk ) throw new \RuntimeException( 'Media file changed during upload.' );
					$bytes .= $chunk;
				}
				$part = $request( 'part?token=' . rawurlencode( $session['token'] ) . '&partNumber=' . ( count( $session['parts'] ) + 1 ), $bytes, true );
				if ( empty( $part['etag'] ) ) throw new \RuntimeException( 'Upload part missing ETag.' );
				$session['parts'][] = [ 'partNumber' => $part['partNumber'], 'etag' => $part['etag'] ];
				$offset += $length;
				set_transient( $key, $session, 23 * HOUR_IN_SECONDS );
				if ( microtime( true ) - $started_at > 20 && $offset < $size ) {
					return [
						'success' => false,
						'pending' => true,
						'message' => __( 'Large file upload is continuing in the next sync request.', 'smooth-cdn-connector' ),
					];
				}
			}
			$hash = hash_file( 'sha256', $file_path );
			if ( false === $hash ) throw new \RuntimeException( 'Cannot hash media file.' );
			$payload = $request( 'complete', [ 'token' => $session['token'], 'parts' => $session['parts'], 'sha256' => $hash ] );
			$asset_id = $this->extract_asset_id_from_upload_payload( $payload );
			if ( '' === $asset_id ) throw new \RuntimeException( 'Upload completed without an asset identifier.' );
			delete_transient( $key );
			return [ 'success' => true, 'message' => 'Media uploaded successfully.', 'data' => [
				'asset_id' => $asset_id, 'public_url' => $this->build_public_asset_url( $path, $asset['filename'] ),
			] ];
		} catch ( \Throwable $error ) {
			if ( ! empty( $session['token'] ) ) {
				try { $request( 'abort', [ 'token' => $session['token'] ] ); } catch ( \Throwable $ignored ) {}
			}
			delete_transient( $key );
			return [ 'success' => false, 'message' => $error->getMessage() ];
		} finally {
			if ( is_resource( $stream ) ) fclose( $stream );
		}
	}

	private function prepare_media_upload_chunk( array $chunk, string $project_id, string $path, bool $protected, array $headers ): array {
		$prepared_assets = [];
		$results         = [];

		foreach ( $chunk as $asset ) {
			if ( ! is_array( $asset ) ) {
				continue;
			}

			$asset_key = isset( $asset['id'] ) ? (string) $asset['id'] : '';
			$file_path = isset( $asset['file_path'] ) ? trim( (string) $asset['file_path'] ) : '';

			if ( '' === $asset_key || '' === $file_path || ! is_file( $file_path ) ) {
				if ( '' !== $asset_key ) {
					$results[ $asset_key ] = [
						'success' => false,
						'message' => __( 'Media file is missing or invalid.', 'smooth-cdn-connector' ),
					];
				}
				continue;
			}

			if ( filesize( $file_path ) >= 90 * 1024 * 1024 ) {
				$results[ $asset_key ] = $this->upload_large_media_asset( $project_id, $path, $protected, $asset, $headers );
				continue;
			}
			$contents = file_get_contents( $file_path );
			if ( false === $contents ) {
				$results[ $asset_key ] = [
					'success' => false,
					'message' => __( 'Could not read local media file.', 'smooth-cdn-connector' ),
				];
				continue;
			}

			$asset['contents'] = $contents;
			$prepared_assets[] = $asset;
		}

		return [
			'assets'  => $prepared_assets,
			'results' => $results,
		];
	}

	private function build_bulk_media_upload_fields( string $project_id, string $path, bool $protected, array $assets ): array {
		$fields = [
			[
				'name'     => 'projectId',
				'contents' => $project_id,
			],
			[
				'name'     => 'path',
				'contents' => $path,
			],
			[
				'name'     => 'protected',
				'contents' => $protected ? '1' : '0',
			],
			[
				'name'     => 'force',
				'contents' => '0',
			],
			[
				'name'     => 'skipVariants',
				'contents' => '1',
			],
		];

		foreach ( $assets as $asset ) {
			if ( ! is_array( $asset ) ) {
				continue;
			}

			$parent_asset_id = trim( (string) ( $asset['parent_asset_id'] ?? '' ) );

			$fields[] = [
				'name'     => 'parent_asset_id',
				'contents' => $parent_asset_id,
			];

			$fields[] = [
				'name'     => 'assets',
				'filename' => (string) ( $asset['filename'] ?? 'asset.bin' ),
				'type'     => (string) ( $asset['mime_type'] ?? 'application/octet-stream' ),
				'contents' => (string) ( $asset['contents'] ?? '' ),
			];
		}

		return $fields;
	}

	private function build_bulk_media_upload_family_fields( string $project_id, string $path, bool $protected, array $families ): array {
		$fields = [
			[
				'name'     => 'projectId',
				'contents' => $project_id,
			],
			[
				'name'     => 'path',
				'contents' => $path,
			],
			[
				'name'     => 'protected',
				'contents' => $protected ? '1' : '0',
			],
			[
				'name'     => 'force',
				'contents' => '0',
			],
			[
				'name'     => 'skipVariants',
				'contents' => '1',
			],
		];

		$asset_index = 0;
		foreach ( $families as $family ) {
			if ( ! is_array( $family ) ) {
				continue;
			}

			$original = isset( $family['original'] ) && is_array( $family['original'] ) ? $family['original'] : [];
			if ( empty( $original ) ) {
				continue;
			}

			$fields[] = [
				'name'     => 'assets',
				'filename' => (string) ( $original['filename'] ?? 'asset.bin' ),
				'type'     => (string) ( $original['mime_type'] ?? 'application/octet-stream' ),
				'contents' => (string) ( $original['contents'] ?? '' ),
			];

			$variants = isset( $family['variants'] ) && is_array( $family['variants'] ) ? $family['variants'] : [];
			foreach ( $variants as $variant ) {
				if ( ! is_array( $variant ) ) {
					continue;
				}

				$fields[] = [
					'name'     => 'variants[' . $asset_index . ']',
					'filename' => (string) ( $variant['filename'] ?? 'variant.bin' ),
					'type'     => (string) ( $variant['mime_type'] ?? 'application/octet-stream' ),
					'contents' => (string) ( $variant['contents'] ?? '' ),
				];
			}

			++$asset_index;
		}

		return $fields;
	}

	private function group_media_upload_assets_by_root( array $assets ): array {
		$families = [];

		foreach ( $assets as $asset ) {
			if ( ! is_array( $asset ) ) {
				continue;
			}

			$asset_key        = trim( (string) ( $asset['id'] ?? '' ) );
			$root_asset_key   = trim( (string) ( $asset['root_asset_key'] ?? '' ) );
			$parent_asset_key = trim( (string) ( $asset['parent_asset_key'] ?? '' ) );
			$family_key       = '' !== $root_asset_key ? $root_asset_key : $asset_key;

			if ( '' === $family_key ) {
				continue;
			}

			if ( ! isset( $families[ $family_key ] ) ) {
				$families[ $family_key ] = [
					'root_asset_key' => $family_key,
					'original'       => null,
					'variants'       => [],
				];
			}

			if ( '' === $parent_asset_key || $family_key === $asset_key ) {
				$families[ $family_key ]['original'] = $asset;
				continue;
			}

			$families[ $family_key ]['variants'][] = $asset;
		}

		return $families;
	}

	private function chunk_media_upload_families_by_original_size( array $families, int $max_items, int $max_bytes ): array {
		$chunks        = [];
		$current_chunk = [];
		$current_bytes = 0;
		$max_items     = max( 1, $max_items );
		$max_bytes     = max( 1, $max_bytes );

		foreach ( $families as $family ) {
			if ( ! is_array( $family ) ) {
				continue;
			}

			$file_size = $this->count_media_upload_family_bytes( $family );

			if (
				! empty( $current_chunk )
				&& (
					count( $current_chunk ) >= $max_items
					|| ( $current_bytes + $file_size ) > $max_bytes
				)
			) {
				$chunks[]      = $current_chunk;
				$current_chunk = [];
				$current_bytes = 0;
			}

			$current_chunk[] = $family;
			$current_bytes += max( 0, $file_size );
		}

		if ( ! empty( $current_chunk ) ) {
			$chunks[] = $current_chunk;
		}

		return $chunks;
	}

	private function count_media_upload_family_bytes( array $family ): int {
		$bytes  = 0;
		$assets = [];

		if ( isset( $family['original'] ) && is_array( $family['original'] ) ) {
			$assets[] = $family['original'];
		}

		$variants = isset( $family['variants'] ) && is_array( $family['variants'] ) ? $family['variants'] : [];
		foreach ( $variants as $variant ) {
			if ( is_array( $variant ) ) {
				$assets[] = $variant;
			}
		}

		foreach ( $assets as $asset ) {
			$file_path = isset( $asset['file_path'] ) ? trim( (string) $asset['file_path'] ) : '';
			if ( '' === $file_path || ! is_file( $file_path ) ) {
				continue;
			}

			$bytes += max( 0, (int) filesize( $file_path ) );
		}

		return $bytes;
	}

	private function chunk_upload_assets_by_size( array $assets, int $max_items, int $max_bytes ): array {
		$chunks        = [];
		$current_chunk = [];
		$current_bytes = 0;
		$max_items     = max( 1, $max_items );
		$max_bytes     = max( 1, $max_bytes );

		foreach ( $assets as $asset ) {
			if ( ! is_array( $asset ) ) {
				continue;
			}

			$file_path = isset( $asset['file_path'] ) ? trim( (string) $asset['file_path'] ) : '';
			$file_size = '' !== $file_path && is_file( $file_path ) ? (int) filesize( $file_path ) : 0;

			if (
				! empty( $current_chunk )
				&& (
					count( $current_chunk ) >= $max_items
					|| ( $current_bytes + $file_size ) > $max_bytes
				)
			) {
				$chunks[]      = $current_chunk;
				$current_chunk = [];
				$current_bytes = 0;
			}

			$current_chunk[] = $asset;
			$current_bytes += max( 0, $file_size );
		}

		if ( ! empty( $current_chunk ) ) {
			$chunks[] = $current_chunk;
		}

		return $chunks;
	}

	private function upload_media_assets_request_chunk( string $project_id, string $path, bool $protected, array $assets, array $headers ): array {
		$prepared_request = $this->build_prepared_media_assets_upload_request( $project_id, $path, $protected, $assets, $headers );
		$results          = isset( $prepared_request['results'] ) && is_array( $prepared_request['results'] ) ? $prepared_request['results'] : [];

		if ( empty( $prepared_request['request'] ) || empty( $prepared_request['assets'] ) ) {
			return $results;
		}

		$response = $this->request_multipart(
			(string) ( $prepared_request['request']['method'] ?? 'POST' ),
			(string) ( $prepared_request['request']['url'] ?? self::CDN_UPLOAD_URL ),
			isset( $prepared_request['request']['fields'] ) && is_array( $prepared_request['request']['fields'] ) ? $prepared_request['request']['fields'] : [],
			isset( $prepared_request['request']['headers'] ) && is_array( $prepared_request['request']['headers'] ) ? $prepared_request['request']['headers'] : []
		);

		return array_replace( $results, $this->finalize_prepared_media_upload_request( $prepared_request, $response ) );
	}

	private function upload_media_asset_families_request_chunk( string $project_id, string $path, bool $protected, array $families, array $headers ): array {
		$prepared_request = $this->build_prepared_media_asset_families_upload_request( $project_id, $path, $protected, $families, $headers );
		$results          = isset( $prepared_request['results'] ) && is_array( $prepared_request['results'] ) ? $prepared_request['results'] : [];

		if ( empty( $prepared_request['request'] ) || empty( $prepared_request['assets'] ) ) {
			return $results;
		}

		$response = $this->request_multipart(
			(string) ( $prepared_request['request']['method'] ?? 'POST' ),
			(string) ( $prepared_request['request']['url'] ?? self::CDN_UPLOAD_URL ),
			isset( $prepared_request['request']['fields'] ) && is_array( $prepared_request['request']['fields'] ) ? $prepared_request['request']['fields'] : [],
			isset( $prepared_request['request']['headers'] ) && is_array( $prepared_request['request']['headers'] ) ? $prepared_request['request']['headers'] : []
		);

		return array_replace( $results, $this->finalize_prepared_media_upload_request( $prepared_request, $response ) );
	}

	private function build_prepared_media_assets_upload_request( string $project_id, string $path, bool $protected, array $assets, array $headers ): array {
		$size = static fn( array $asset ): int => is_file( $asset['file_path'] ?? '' ) ? (int) filesize( $asset['file_path'] ) : 0;
		if ( count( $assets ) > 1 && array_sum( array_map( $size, $assets ) ) >= 90 * 1024 * 1024 ) {
			$results = []; $chunk = []; $bytes = 0;
			foreach ( $assets as $asset ) {
				if ( $chunk && $bytes + $size( $asset ) >= 90 * 1024 * 1024 ) {
					$results = array_replace( $results, $this->upload_media_assets_request_chunk( $project_id, $path, $protected, $chunk, $headers ) );
					$chunk = []; $bytes = 0;
				}
				$chunk[] = $asset; $bytes += $size( $asset );
			}
			if ( $chunk ) $results = array_replace( $results, $this->upload_media_assets_request_chunk( $project_id, $path, $protected, $chunk, $headers ) );
			return [ 'results' => $results, 'assets' => [], 'request' => [], 'path' => $path ];
		}
		$prepared_chunk = $this->prepare_media_upload_chunk( $assets, $project_id, $path, $protected, $headers );
		$results        = isset( $prepared_chunk['results'] ) && is_array( $prepared_chunk['results'] ) ? $prepared_chunk['results'] : [];
		$prepared_assets = isset( $prepared_chunk['assets'] ) && is_array( $prepared_chunk['assets'] ) ? $prepared_chunk['assets'] : [];

		if ( empty( $prepared_assets ) ) {
			return [
				'results' => $results,
				'assets'  => [],
				'request' => [],
				'path'    => $path,
			];
		}

		return [
			'results' => $results,
			'assets'  => $prepared_assets,
			'request' => [
				'method'  => 'POST',
				'url'     => self::CDN_UPLOAD_URL,
				'fields'  => $this->build_bulk_media_upload_fields( $project_id, $path, $protected, $prepared_assets ),
				'headers' => $headers,
			],
			'path'    => $path,
		];
	}

	private function build_prepared_media_asset_families_upload_request( string $project_id, string $path, bool $protected, array $families, array $headers ): array {
		$family_size = static function ( array $family ): int {
			$size = 0;
			foreach ( array_merge( [ $family['original'] ?? [] ], $family['variants'] ?? [] ) as $asset ) {
				if ( is_file( $asset['file_path'] ?? '' ) ) $size += (int) filesize( $asset['file_path'] );
			}
			return $size;
		};
		if ( array_sum( array_map( $family_size, $families ) ) >= 90 * 1024 * 1024 ) {
			$results = [];
			foreach ( $families as $family ) {
				if ( $family_size( $family ) < 90 * 1024 * 1024 ) {
					$results = array_replace( $results, $this->upload_media_asset_families_request_chunk( $project_id, $path, $protected, [ $family ], $headers ) );
					continue;
				}
				$original = $family['original'];
				$uploaded = $this->upload_media_assets_request_chunk( $project_id, $path, $protected, [ $original ], $headers );
				$results = array_replace( $results, $uploaded );
				$parent = $uploaded[ (string) $original['id'] ] ?? [];
				if ( ! empty( $parent['success'] ) && ! empty( $parent['data']['asset_id'] ) ) {
					$variants = $family['variants'] ?? [];
					foreach ( $variants as &$variant ) $variant['parent_asset_id'] = $parent['data']['asset_id'];
					unset( $variant );
					$results = array_replace( $results, $this->upload_media_assets_request_chunk( $project_id, $path, $protected, $variants, $headers ) );
				} elseif ( ! empty( $parent['pending'] ) ) {
					// Variants wait for the original's remote ID; they have not failed.
					foreach ( $family['variants'] ?? [] as $variant ) {
						$results[ (string) $variant['id'] ] = $parent;
					}
				}
			}
			return [ 'results' => $results, 'assets' => [], 'request' => [], 'path' => $path ];
		}
		$prepared_families = [];
		$prepared_assets   = [];
		$results           = [];

		foreach ( $families as $family ) {
			if ( ! is_array( $family ) ) {
				continue;
			}

			$original = isset( $family['original'] ) && is_array( $family['original'] ) ? $family['original'] : [];
			if ( empty( $original ) ) {
				continue;
			}

			$prepared_original = $this->prepare_media_upload_chunk( [ $original ], $project_id, $path, $protected, $headers );
			$results           = array_replace( $results, isset( $prepared_original['results'] ) && is_array( $prepared_original['results'] ) ? $prepared_original['results'] : [] );
			$original_assets   = isset( $prepared_original['assets'] ) && is_array( $prepared_original['assets'] ) ? $prepared_original['assets'] : [];
			$original_asset    = ! empty( $original_assets[0] ) && is_array( $original_assets[0] ) ? $original_assets[0] : null;
			if ( ! is_array( $original_asset ) ) {
				$result = $results[ (string) ( $original['id'] ?? '' ) ] ?? [];
				if ( ! empty( $result['success'] ) && ! empty( $family['variants'] ) ) {
					$variants = $family['variants'];
					foreach ( $variants as &$variant ) $variant['parent_asset_id'] = $result['data']['asset_id'];
					unset( $variant );
					$results = array_replace( $results, $this->upload_media_assets_request_chunk( $project_id, $path, $protected, $variants, $headers ) );
				}
				continue;
			}

			$variants         = isset( $family['variants'] ) && is_array( $family['variants'] ) ? $family['variants'] : [];
			$prepared_variant = $this->prepare_media_upload_chunk( $variants, $project_id, $path, $protected, $headers );
			$results          = array_replace( $results, isset( $prepared_variant['results'] ) && is_array( $prepared_variant['results'] ) ? $prepared_variant['results'] : [] );
			$variant_assets   = isset( $prepared_variant['assets'] ) && is_array( $prepared_variant['assets'] ) ? $prepared_variant['assets'] : [];

			$prepared_families[] = [
				'original' => $original_asset,
				'variants' => $variant_assets,
			];
			$prepared_assets[] = $original_asset;
			foreach ( $variant_assets as $variant_asset ) {
				if ( is_array( $variant_asset ) ) {
					$prepared_assets[] = $variant_asset;
				}
			}
		}

		if ( empty( $prepared_families ) || empty( $prepared_assets ) ) {
			return [
				'results' => $results,
				'assets'  => [],
				'request' => [],
				'path'    => $path,
			];
		}

		return [
			'results' => $results,
			'assets'  => $prepared_assets,
			'request' => [
				'method'  => 'POST',
				'url'     => self::CDN_UPLOAD_URL,
				'fields'  => $this->build_bulk_media_upload_family_fields( $project_id, $path, $protected, $prepared_families ),
				'headers' => $headers,
			],
			'path'    => $path,
		];
	}

	private function finalize_prepared_media_upload_request( array $prepared_request, array $response ): array {
		$prepared_assets = isset( $prepared_request['assets'] ) && is_array( $prepared_request['assets'] ) ? $prepared_request['assets'] : [];
		$path            = isset( $prepared_request['path'] ) ? (string) $prepared_request['path'] : '/';
		$results         = [];

		$payload             = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : $response;
		$asset_ids_by_key    = $this->extract_bulk_media_asset_ids_from_upload_payload( $payload, $prepared_assets );
		$asset_errors_by_key = $this->extract_bulk_media_asset_errors_from_upload_payload( $payload, $prepared_assets );

		if ( empty( $response['success'] ) && empty( $asset_ids_by_key ) && ! $this->payload_mentions_existing_asset_conflict( $payload ) ) {
			foreach ( $prepared_assets as $chunk_asset ) {
				$asset_key = (string) ( $chunk_asset['id'] ?? '' );
				if ( '' === $asset_key ) {
					continue;
				}

				$results[ $asset_key ] = [
					'success' => false,
					'message' => (string) ( $response['message'] ?? __( 'Could not upload media item to Smooth Bundle.', 'smooth-cdn-connector' ) ),
					'details' => (string) ( $response['details'] ?? '' ),
				];
			}

			return $results;
		}

		foreach ( $prepared_assets as $chunk_asset ) {
			$asset_key = (string) ( $chunk_asset['id'] ?? '' );
			if ( '' === $asset_key ) {
				continue;
			}

			$asset_id = (string) ( $asset_ids_by_key[ $asset_key ] ?? '' );
			if ( '' === $asset_id ) {
				$error_payload = isset( $asset_errors_by_key[ $asset_key ] ) && is_array( $asset_errors_by_key[ $asset_key ] )
					? $asset_errors_by_key[ $asset_key ]
					: [];

				if ( $this->payload_mentions_existing_asset_conflict( $error_payload ) || $this->payload_mentions_existing_asset_conflict( $payload ) ) {
					$asset_id = $this->extract_asset_id_from_upload_payload( $error_payload );
					if ( '' === $asset_id && isset( $error_payload['row'] ) && is_array( $error_payload['row'] ) ) {
						$asset_id = $this->extract_asset_id_from_upload_payload( $error_payload['row'] );
					}
				}

				if ( '' === $asset_id && ( $this->payload_mentions_existing_asset_conflict( $error_payload ) || $this->payload_mentions_existing_asset_conflict( $payload ) ) ) {
					$asset_id = $this->find_existing_project_asset_id_by_upload_location(
						(string) ( $chunk_asset['path'] ?? $path ),
						(string) ( $chunk_asset['filename'] ?? '' )
					);
					if ( '' !== $asset_id ) {
						$results[ $asset_key ] = [
							'success' => true,
							'message' => __( 'Media already exists in Smooth Bundle.', 'smooth-cdn-connector' ),
							'data'    => [
								'asset_id'   => $asset_id,
								'public_url' => $this->build_public_asset_url( $path, (string) ( $chunk_asset['filename'] ?? '' ) ),
							],
						];
						continue;
					}
				}

				$results[ $asset_key ] = [
					'success' => false,
					'message' => (string) ( $error_payload['message'] ?? __( 'Media uploaded but could not read asset identifier from bulk upload response.', 'smooth-cdn-connector' ) ),
					'details' => (string) ( $error_payload['details'] ?? $this->response_body_snippet( wp_json_encode( $payload ) ) ),
				];
				continue;
			}

			$results[ $asset_key ] = [
				'success' => true,
				'message' => __( 'Media uploaded successfully or already exists in Smooth Bundle.', 'smooth-cdn-connector' ),
				'data'    => [
					'asset_id'   => $asset_id,
					'public_url' => $this->build_public_asset_url( $path, (string) ( $chunk_asset['filename'] ?? '' ) ),
				],
			];
		}

		return $results;
	}

	private function payload_mentions_existing_asset_conflict( array $payload ): bool {
		$status = isset( $payload['status'] ) && is_numeric( $payload['status'] ) ? (int) $payload['status'] : 0;
		if ( 409 === $status ) {
			return true;
		}

		foreach ( [ 'error', 'message', 'details' ] as $key ) {
			$value = isset( $payload[ $key ] ) && is_scalar( $payload[ $key ] ) ? strtolower( (string) $payload[ $key ] ) : '';
			if ( false !== strpos( $value, 'already exists' ) || false !== strpos( $value, 'already exist' ) ) {
				return true;
			}
		}

		foreach ( $payload as $value ) {
			if ( is_array( $value ) && $this->payload_mentions_existing_asset_conflict( $value ) ) {
				return true;
			}
		}

		return false;
	}

	private function find_existing_project_asset_id_by_upload_location( string $path, string $filename ): string {
		$location_key = $this->build_asset_upload_location_key( $path, $filename );
		if ( '' === $location_key ) {
			return '';
		}

		foreach ( $this->get_cached_project_assets_for_upload_lookup() as $asset ) {
			if ( ! is_array( $asset ) ) {
				continue;
			}

			$asset_location_key = $this->build_asset_upload_location_key(
				$this->extract_project_asset_path( $asset ),
				$this->extract_project_asset_filename( $asset )
			);
			if ( $location_key !== $asset_location_key ) {
				continue;
			}

			return $this->extract_asset_id_from_upload_payload( $asset );
		}

		return '';
	}

	private function get_cached_project_assets_for_upload_lookup(): array {
		if ( null !== $this->project_assets_cache ) {
			return $this->project_assets_cache;
		}

		$response = $this->get_project_assets();
		if ( empty( $response['success'] ) ) {
			$this->project_assets_cache = [];

			return $this->project_assets_cache;
		}

		$this->project_assets_cache = $this->normalize_project_assets_payload_for_upload_lookup( $response['data'] ?? [] );

		return $this->project_assets_cache;
	}

	private function normalize_project_assets_payload_for_upload_lookup( $payload ): array {
		if ( ! is_array( $payload ) ) {
			return [];
		}

		if ( isset( $payload['data'] ) && is_array( $payload['data'] ) ) {
			return $this->normalize_project_assets_payload_for_upload_lookup( $payload['data'] );
		}

		foreach ( [ 'assets', 'items', 'results', 'rows' ] as $key ) {
			if ( isset( $payload[ $key ] ) && is_array( $payload[ $key ] ) ) {
				return $this->normalize_project_assets_payload_for_upload_lookup( $payload[ $key ] );
			}
		}

		$assets = [];
		foreach ( $payload as $value ) {
			if ( is_array( $value ) ) {
				$assets[] = $value;
			}
		}

		return $assets;
	}

	private function extract_project_asset_path( array $asset ): string {
		foreach ( [ 'path', 'directory', 'folder' ] as $key ) {
			$value = isset( $asset[ $key ] ) && is_scalar( $asset[ $key ] ) ? trim( (string) $asset[ $key ] ) : '';
			if ( '' !== $value ) {
				return $value;
			}
		}

		return '';
	}

	private function extract_project_asset_filename( array $asset ): string {
		foreach ( [ 'fileName', 'filename', 'file_name', 'name', 'slug' ] as $key ) {
			$value = isset( $asset[ $key ] ) && is_scalar( $asset[ $key ] ) ? trim( (string) $asset[ $key ] ) : '';
			if ( '' !== $value ) {
				return $value;
			}
		}

		return '';
	}

	private function execute_prepared_media_upload_requests( array $prepared_requests ): array {
		$requests = [];
		$contexts = [];
		$results  = [];

		foreach ( $prepared_requests as $index => $prepared_request ) {
			if ( ! is_array( $prepared_request ) ) {
				continue;
			}

			$results = array_replace( $results, isset( $prepared_request['results'] ) && is_array( $prepared_request['results'] ) ? $prepared_request['results'] : [] );

			if ( empty( $prepared_request['request'] ) || empty( $prepared_request['assets'] ) ) {
				continue;
			}

			$requests[ $index ] = $prepared_request['request'];
			$contexts[ $index ] = $prepared_request;
		}

		if ( empty( $requests ) ) {
			return $results;
		}

		$responses = $this->request_multipart_multiple( $requests );

		foreach ( $contexts as $index => $prepared_request ) {
			$response = isset( $responses[ $index ] ) && is_array( $responses[ $index ] )
				? $responses[ $index ]
				: [
					'success' => false,
					'message' => __( 'Smooth Bundle upload failed.', 'smooth-cdn-connector' ),
					'details' => __( 'Upload response was missing.', 'smooth-cdn-connector' ),
				];

			$results = array_replace( $results, $this->finalize_prepared_media_upload_request( $prepared_request, $response ) );
		}

		return $results;
	}

	private function upload_request_batch_size(): int {
		// Playground sends uploads sequentially. Check the time budget after each one.
		return defined( 'USE_FETCH_FOR_REQUESTS' ) ? 1 : self::MAX_UPLOAD_PARALLEL_REQUESTS;
	}

	private function upload_time_budget_exceeded( float $started_at ): bool {
		return microtime( true ) - $started_at >= self::MAX_SYNC_UPLOAD_SECONDS;
	}

	private function build_upload_time_budget_results( array $assets ): array {
		$results = [];

		foreach ( $assets as $asset ) {
			if ( ! is_array( $asset ) ) {
				continue;
			}

			$asset_key = trim( (string) ( $asset['id'] ?? '' ) );
			if ( '' === $asset_key ) {
				continue;
			}

			$results[ $asset_key ] = [
				'success' => false,
				'message' => __( 'Upload stopped before the WordPress request timed out. Run sync again to continue with the remaining variants.', 'smooth-cdn-connector' ),
				'details' => __( 'The current WordPress request reached the connector upload time budget.', 'smooth-cdn-connector' ),
			];
		}

		return $results;
	}

	private function extract_bulk_media_asset_ids_from_upload_payload( array $payload, array $chunk ): array {
		$asset_ids_by_key = $this->extract_bulk_media_asset_ids_from_payload_rows( $payload, $chunk );

		if ( isset( $payload['data'] ) && is_array( $payload['data'] ) ) {
			$asset_ids_by_key = array_replace(
				$asset_ids_by_key,
				$this->extract_bulk_media_asset_ids_from_payload_rows( $payload['data'], $chunk )
			);
		}

		return $asset_ids_by_key;
	}

	private function extract_bulk_media_asset_errors_from_upload_payload( array $payload, array $chunk ): array {
		$errors_by_key = $this->extract_bulk_media_asset_errors_from_payload_rows( $payload, $chunk );

		if ( isset( $payload['data'] ) && is_array( $payload['data'] ) ) {
			$errors_by_key = array_replace(
				$errors_by_key,
				$this->extract_bulk_media_asset_errors_from_payload_rows( $payload['data'], $chunk )
			);
		}

		return $errors_by_key;
	}

	private function extract_bulk_media_asset_ids_from_payload_rows( array $payload, array $chunk ): array {
		$rows                   = $this->extract_bulk_upload_rows_from_payload( $payload );
		$asset_keys_by_index    = $this->build_asset_keys_by_upload_index( $chunk );
		$asset_keys_by_location = [];
		$asset_keys_by_file     = [];
		$all_asset_keys         = [];
		$remaining_keys         = [];

		foreach ( $chunk as $chunk_asset ) {
			if ( ! is_array( $chunk_asset ) ) {
				continue;
			}

			$asset_key = trim( (string) ( $chunk_asset['id'] ?? '' ) );
			if ( '' === $asset_key ) {
				continue;
			}

			$all_asset_keys[] = $asset_key;
			$remaining_keys[] = $asset_key;

			$location_key = $this->build_asset_upload_location_key(
				(string) ( $chunk_asset['path'] ?? '' ),
				(string) ( $chunk_asset['filename'] ?? '' )
			);
			if ( '' !== $location_key ) {
				if ( ! isset( $asset_keys_by_location[ $location_key ] ) ) {
					$asset_keys_by_location[ $location_key ] = [];
				}

				$asset_keys_by_location[ $location_key ][] = $asset_key;
			}

			$filename_key = $this->normalize_upload_filename_key( (string) ( $chunk_asset['filename'] ?? '' ) );
			if ( '' === $filename_key ) {
				continue;
			}

			if ( ! isset( $asset_keys_by_file[ $filename_key ] ) ) {
				$asset_keys_by_file[ $filename_key ] = [];
			}

			$asset_keys_by_file[ $filename_key ][] = $asset_key;
		}

		$result = [];
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$asset_id = $this->extract_asset_id_from_upload_payload( $row );
			if ( '' === $asset_id ) {
				continue;
			}

			$asset_key = $this->resolve_chunk_asset_key_for_upload_row( $row, $all_asset_keys, $asset_keys_by_index, $asset_keys_by_location, $asset_keys_by_file, $remaining_keys );
			if ( '' === $asset_key ) {
				continue;
			}

			$result[ $asset_key ] = $asset_id;
		}

		if ( count( $remaining_keys ) === 1 ) {
			$fallback_asset_id = $this->extract_asset_id_from_upload_payload( $payload );
			$fallback_key      = (string) reset( $remaining_keys );

			if ( '' !== $fallback_asset_id && '' !== $fallback_key && ! isset( $result[ $fallback_key ] ) ) {
				$result[ $fallback_key ] = $fallback_asset_id;
			}
		}

		return $result;
	}

	private function extract_bulk_media_asset_errors_from_payload_rows( array $payload, array $chunk ): array {
		$rows                   = $this->extract_bulk_upload_rows_from_payload( $payload );
		$asset_keys_by_index    = $this->build_asset_keys_by_upload_index( $chunk );
		$asset_keys_by_location = [];
		$asset_keys_by_file     = [];
		$all_asset_keys         = [];
		$remaining_keys         = [];

		foreach ( $chunk as $chunk_asset ) {
			if ( ! is_array( $chunk_asset ) ) {
				continue;
			}

			$asset_key = trim( (string) ( $chunk_asset['id'] ?? '' ) );
			if ( '' === $asset_key ) {
				continue;
			}

			$all_asset_keys[] = $asset_key;
			$remaining_keys[] = $asset_key;

			$location_key = $this->build_asset_upload_location_key(
				(string) ( $chunk_asset['path'] ?? '' ),
				(string) ( $chunk_asset['filename'] ?? '' )
			);
			if ( '' !== $location_key ) {
				if ( ! isset( $asset_keys_by_location[ $location_key ] ) ) {
					$asset_keys_by_location[ $location_key ] = [];
				}

				$asset_keys_by_location[ $location_key ][] = $asset_key;
			}

			$filename_key = $this->normalize_upload_filename_key( (string) ( $chunk_asset['filename'] ?? '' ) );
			if ( '' === $filename_key ) {
				continue;
			}

			if ( ! isset( $asset_keys_by_file[ $filename_key ] ) ) {
				$asset_keys_by_file[ $filename_key ] = [];
			}

			$asset_keys_by_file[ $filename_key ][] = $asset_key;
		}

		$result = [];
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! $this->is_failed_upload_row( $row ) ) {
				continue;
			}

			$error_message = $this->extract_failed_upload_row_message( $row );
			if ( '' === $error_message ) {
				continue;
			}

			$asset_key = $this->resolve_chunk_asset_key_for_upload_row( $row, $all_asset_keys, $asset_keys_by_index, $asset_keys_by_location, $asset_keys_by_file, $remaining_keys );
			if ( '' === $asset_key ) {
				continue;
			}

			$result[ $asset_key ] = [
				'message' => $error_message,
				'details' => '',
				'row'     => $row,
			];
		}

		return $result;
	}

	private function extract_bulk_upload_rows_from_payload( array $payload ): array {
		$rows = [];

		if ( $this->is_list_array( $payload ) ) {
			foreach ( $payload as $row ) {
				if ( is_array( $row ) ) {
					$rows[] = $row;
					$rows   = array_merge( $rows, $this->extract_nested_bulk_upload_variant_rows( $row ) );
				} elseif ( is_scalar( $row ) && '' !== trim( (string) $row ) ) {
					$rows[] = [
						'id' => trim( (string) $row ),
					];
				}
			}
		}

		foreach ( [ 'assets', 'items', 'results', 'uploaded', 'files', 'data', 'assetIds', 'asset_ids', 'ids' ] as $key ) {
			if ( ! isset( $payload[ $key ] ) || ! is_array( $payload[ $key ] ) ) {
				continue;
			}

			$value = $payload[ $key ];

			if ( $this->is_list_array( $value ) ) {
				foreach ( $value as $row ) {
					if ( is_array( $row ) ) {
						$rows[] = $row;
						$rows   = array_merge( $rows, $this->extract_nested_bulk_upload_variant_rows( $row ) );
					} elseif ( is_scalar( $row ) && '' !== trim( (string) $row ) ) {
						$rows[] = [
							'id' => trim( (string) $row ),
						];
					}
				}

				continue;
			}

			foreach ( $value as $map_key => $map_value ) {
				if ( is_array( $map_value ) ) {
					$row = $map_value;
					if ( is_string( $map_key ) && '' !== trim( $map_key ) && empty( $row['filename'] ) && empty( $row['fileName'] ) ) {
						$row['filename'] = trim( $map_key );
					}

					$rows[] = $row;
					$rows   = array_merge( $rows, $this->extract_nested_bulk_upload_variant_rows( $row ) );
					continue;
				}

				if ( is_scalar( $map_value ) && '' !== trim( (string) $map_value ) ) {
					$row = [
						'id' => trim( (string) $map_value ),
					];

					if ( is_string( $map_key ) && '' !== trim( $map_key ) ) {
						$row['filename'] = trim( $map_key );
					}

					$rows[] = $row;
				}
			}

			if ( '' !== $this->extract_asset_id_from_upload_payload( $value ) ) {
				$rows[] = $value;
			}
		}

		if ( isset( $payload['asset'] ) && is_array( $payload['asset'] ) ) {
			$rows[] = $payload['asset'];
		}

		$rows = array_merge( $rows, $this->extract_nested_bulk_upload_variant_rows( $payload ) );

		if ( empty( $rows ) && '' !== $this->extract_asset_id_from_upload_payload( $payload ) ) {
			$rows[] = $payload;
		}

		return $rows;
	}

	private function build_asset_keys_by_upload_index( array $chunk ): array {
		$asset_keys_by_index = [];
		$index               = 0;

		foreach ( $chunk as $chunk_asset ) {
			if ( ! is_array( $chunk_asset ) ) {
				continue;
			}

			$asset_key = trim( (string) ( $chunk_asset['id'] ?? '' ) );
			if ( '' === $asset_key ) {
				continue;
			}

			$asset_keys_by_index[ $index ] = $asset_key;
			++$index;
		}

		return $asset_keys_by_index;
	}

	private function extract_nested_bulk_upload_variant_rows( array $payload ): array {
		$rows = [];

		foreach ( [ 'variants', 'variantAssets', 'variant_assets', 'children', 'childAssets', 'child_assets' ] as $key ) {
			if ( ! isset( $payload[ $key ] ) || ! is_array( $payload[ $key ] ) ) {
				continue;
			}

			foreach ( $payload[ $key ] as $value ) {
				if ( is_array( $value ) ) {
					$rows[] = $value;
					$rows   = array_merge( $rows, $this->extract_nested_bulk_upload_variant_rows( $value ) );
				}
			}
		}

		foreach ( [ 'asset', 'response', 'data' ] as $key ) {
			if ( isset( $payload[ $key ] ) && is_array( $payload[ $key ] ) ) {
				$rows = array_merge( $rows, $this->extract_nested_bulk_upload_variant_rows( $payload[ $key ] ) );
			}
		}

		return $rows;
	}

	private function resolve_chunk_asset_key_for_upload_row( array $row, array $all_asset_keys, array $asset_keys_by_index, array &$asset_keys_by_location, array &$asset_keys_by_file, array &$remaining_keys ): string {
		$asset_key_candidate = isset( $row['id'] ) && is_scalar( $row['id'] ) ? trim( (string) $row['id'] ) : '';
		if ( '' !== $asset_key_candidate && in_array( $asset_key_candidate, $all_asset_keys, true ) ) {
			$this->remove_asset_key_from_remaining_list( $remaining_keys, $asset_key_candidate );

			return $asset_key_candidate;
		}

		$row_index = $this->extract_upload_row_index( $row );
		if ( null !== $row_index && isset( $asset_keys_by_index[ $row_index ] ) ) {
			$asset_key = (string) $asset_keys_by_index[ $row_index ];
			if ( '' !== $asset_key && in_array( $asset_key, $remaining_keys, true ) ) {
				$this->remove_asset_key_from_remaining_list( $remaining_keys, $asset_key );

				return $asset_key;
			}
		}

		$location_key = $this->extract_upload_row_location_key( $row );
		if ( '' !== $location_key && ! empty( $asset_keys_by_location[ $location_key ] ) ) {
			$asset_key = array_shift( $asset_keys_by_location[ $location_key ] );
			if ( is_string( $asset_key ) && '' !== $asset_key ) {
				$this->remove_asset_key_from_remaining_list( $remaining_keys, $asset_key );

				return $asset_key;
			}
		}

		$filename_key = $this->extract_upload_row_filename_key( $row );
		if ( '' !== $filename_key && ! empty( $asset_keys_by_file[ $filename_key ] ) ) {
			$asset_key = array_shift( $asset_keys_by_file[ $filename_key ] );
			if ( is_string( $asset_key ) && '' !== $asset_key ) {
				$this->remove_asset_key_from_remaining_list( $remaining_keys, $asset_key );

				return $asset_key;
			}
		}

		if ( ! empty( $remaining_keys ) ) {
			$next_key = array_shift( $remaining_keys );

			return is_string( $next_key ) ? $next_key : '';
		}

		return '';
	}

	private function extract_upload_row_index( array $row ): ?int {
		foreach ( [ 'index', 'assetIndex', 'asset_index', 'fileIndex', 'file_index' ] as $key ) {
			if ( isset( $row[ $key ] ) && is_numeric( $row[ $key ] ) ) {
				$index = (int) $row[ $key ];

				return $index >= 0 ? $index : null;
			}
		}

		return null;
	}

	private function extract_upload_row_location_key( array $row ): string {
		$path_candidates = [
			$row['path'] ?? '',
		];
		$filename_candidates = [
			$row['variant'] ?? '',
			$row['file'] ?? '',
			$row['file_name'] ?? '',
			$row['fileName'] ?? '',
			$row['filename'] ?? '',
			$row['name'] ?? '',
			$row['slug'] ?? '',
		];

		if ( isset( $row['asset'] ) && is_array( $row['asset'] ) ) {
			$filename_candidates[] = $row['asset']['variant'] ?? '';
			$path_candidates[] = $row['asset']['path'] ?? '';
			$filename_candidates[] = $row['asset']['file'] ?? '';
			$filename_candidates[] = $row['asset']['file_name'] ?? '';
			$filename_candidates[] = $row['asset']['fileName'] ?? '';
			$filename_candidates[] = $row['asset']['filename'] ?? '';
			$filename_candidates[] = $row['asset']['name'] ?? '';
			$filename_candidates[] = $row['asset']['slug'] ?? '';
		}

		if ( isset( $row['response'] ) && is_array( $row['response'] ) ) {
			$path_candidates[] = $row['response']['path'] ?? '';
			$filename_candidates[] = $row['response']['variant'] ?? '';
			$filename_candidates[] = $row['response']['file'] ?? '';
			$filename_candidates[] = $row['response']['file_name'] ?? '';
			$filename_candidates[] = $row['response']['fileName'] ?? '';
			$filename_candidates[] = $row['response']['filename'] ?? '';
			$filename_candidates[] = $row['response']['name'] ?? '';
			$filename_candidates[] = $row['response']['slug'] ?? '';

			if ( isset( $row['response']['asset'] ) && is_array( $row['response']['asset'] ) ) {
				$path_candidates[] = $row['response']['asset']['path'] ?? '';
				$filename_candidates[] = $row['response']['asset']['variant'] ?? '';
				$filename_candidates[] = $row['response']['asset']['file'] ?? '';
				$filename_candidates[] = $row['response']['asset']['file_name'] ?? '';
				$filename_candidates[] = $row['response']['asset']['fileName'] ?? '';
				$filename_candidates[] = $row['response']['asset']['filename'] ?? '';
				$filename_candidates[] = $row['response']['asset']['name'] ?? '';
				$filename_candidates[] = $row['response']['asset']['slug'] ?? '';
			}

			if ( isset( $row['response']['data'] ) && is_array( $row['response']['data'] ) ) {
				$path_candidates[] = $row['response']['data']['path'] ?? '';
				$filename_candidates[] = $row['response']['data']['variant'] ?? '';
				$filename_candidates[] = $row['response']['data']['file'] ?? '';
				$filename_candidates[] = $row['response']['data']['file_name'] ?? '';
				$filename_candidates[] = $row['response']['data']['fileName'] ?? '';
				$filename_candidates[] = $row['response']['data']['filename'] ?? '';
				$filename_candidates[] = $row['response']['data']['name'] ?? '';
				$filename_candidates[] = $row['response']['data']['slug'] ?? '';

				if ( isset( $row['response']['data']['asset'] ) && is_array( $row['response']['data']['asset'] ) ) {
					$path_candidates[] = $row['response']['data']['asset']['path'] ?? '';
					$filename_candidates[] = $row['response']['data']['asset']['variant'] ?? '';
					$filename_candidates[] = $row['response']['data']['asset']['file'] ?? '';
					$filename_candidates[] = $row['response']['data']['asset']['file_name'] ?? '';
					$filename_candidates[] = $row['response']['data']['asset']['fileName'] ?? '';
					$filename_candidates[] = $row['response']['data']['asset']['filename'] ?? '';
					$filename_candidates[] = $row['response']['data']['asset']['name'] ?? '';
					$filename_candidates[] = $row['response']['data']['asset']['slug'] ?? '';
				}
			}
		}

		foreach ( $path_candidates as $path_candidate ) {
			foreach ( $filename_candidates as $filename_candidate ) {
				if ( ! is_scalar( $path_candidate ) || ! is_scalar( $filename_candidate ) ) {
					continue;
				}

				$location_key = $this->build_asset_upload_location_key( (string) $path_candidate, (string) $filename_candidate );
				if ( '' !== $location_key ) {
					return $location_key;
				}
			}
		}

		return '';
	}

	private function extract_upload_row_filename_key( array $row ): string {
		$candidates = [
			$row['variant'] ?? '',
			$row['file'] ?? '',
			$row['file_name'] ?? '',
			$row['fileName'] ?? '',
			$row['filename'] ?? '',
			$row['name'] ?? '',
			$row['slug'] ?? '',
			$row['path'] ?? '',
		];

		if ( isset( $row['asset'] ) && is_array( $row['asset'] ) ) {
			$candidates[] = $row['asset']['variant'] ?? '';
			$candidates[] = $row['asset']['file'] ?? '';
			$candidates[] = $row['asset']['file_name'] ?? '';
			$candidates[] = $row['asset']['fileName'] ?? '';
			$candidates[] = $row['asset']['filename'] ?? '';
			$candidates[] = $row['asset']['name'] ?? '';
			$candidates[] = $row['asset']['slug'] ?? '';
			$candidates[] = $row['asset']['path'] ?? '';
		}

		if ( isset( $row['response'] ) && is_array( $row['response'] ) ) {
			$candidates[] = $row['response']['variant'] ?? '';
			$candidates[] = $row['response']['file'] ?? '';
			$candidates[] = $row['response']['file_name'] ?? '';
			$candidates[] = $row['response']['fileName'] ?? '';
			$candidates[] = $row['response']['filename'] ?? '';
			$candidates[] = $row['response']['name'] ?? '';
			$candidates[] = $row['response']['slug'] ?? '';
			$candidates[] = $row['response']['path'] ?? '';

			if ( isset( $row['response']['asset'] ) && is_array( $row['response']['asset'] ) ) {
				$candidates[] = $row['response']['asset']['variant'] ?? '';
				$candidates[] = $row['response']['asset']['file'] ?? '';
				$candidates[] = $row['response']['asset']['file_name'] ?? '';
				$candidates[] = $row['response']['asset']['fileName'] ?? '';
				$candidates[] = $row['response']['asset']['filename'] ?? '';
				$candidates[] = $row['response']['asset']['name'] ?? '';
				$candidates[] = $row['response']['asset']['slug'] ?? '';
				$candidates[] = $row['response']['asset']['path'] ?? '';
			}

			if ( isset( $row['response']['data'] ) && is_array( $row['response']['data'] ) ) {
				$candidates[] = $row['response']['data']['variant'] ?? '';
				$candidates[] = $row['response']['data']['file'] ?? '';
				$candidates[] = $row['response']['data']['file_name'] ?? '';
				$candidates[] = $row['response']['data']['fileName'] ?? '';
				$candidates[] = $row['response']['data']['filename'] ?? '';
				$candidates[] = $row['response']['data']['name'] ?? '';
				$candidates[] = $row['response']['data']['slug'] ?? '';
				$candidates[] = $row['response']['data']['path'] ?? '';

				if ( isset( $row['response']['data']['asset'] ) && is_array( $row['response']['data']['asset'] ) ) {
					$candidates[] = $row['response']['data']['asset']['variant'] ?? '';
					$candidates[] = $row['response']['data']['asset']['file'] ?? '';
					$candidates[] = $row['response']['data']['asset']['file_name'] ?? '';
					$candidates[] = $row['response']['data']['asset']['fileName'] ?? '';
					$candidates[] = $row['response']['data']['asset']['filename'] ?? '';
					$candidates[] = $row['response']['data']['asset']['name'] ?? '';
					$candidates[] = $row['response']['data']['asset']['slug'] ?? '';
					$candidates[] = $row['response']['data']['asset']['path'] ?? '';
				}
			}
		}

		foreach ( $candidates as $candidate ) {
			if ( ! is_scalar( $candidate ) ) {
				continue;
			}

			$normalized = $this->normalize_upload_filename_key( (string) $candidate );
			if ( '' !== $normalized ) {
				return $normalized;
			}
		}

		return '';
	}

	private function build_asset_upload_location_key( string $path, string $filename ): string {
		$filename_key = $this->normalize_upload_filename_key( $filename );
		if ( '' === $filename_key ) {
			return '';
		}

		$path = trim( str_replace( '\\', '/', $path ) );
		if ( '' !== $path && $filename_key === $this->normalize_upload_filename_key( $path ) ) {
			$path = dirname( $path );
		}

		$path = trim( $path, '/' );
		$path = '.' === $path ? '' : strtolower( $path );

		return $path . '|' . $filename_key;
	}

	private function normalize_upload_filename_key( string $filename ): string {
		$filename = trim( str_replace( '\\', '/', $filename ) );
		if ( '' === $filename ) {
			return '';
		}

		$filename = basename( $filename );
		$filename = trim( $filename );

		if ( '' === $filename ) {
			return '';
		}

		return strtolower( $filename );
	}

	private function is_failed_upload_row( array $row ): bool {
		$status = isset( $row['status'] ) && is_numeric( $row['status'] ) ? (int) $row['status'] : 0;
		if ( $status >= 400 ) {
			return true;
		}

		if ( array_key_exists( 'success', $row ) && empty( $row['success'] ) ) {
			return true;
		}

		if ( isset( $row['response'] ) && is_array( $row['response'] ) ) {
			$response = $row['response'];
			if ( array_key_exists( 'success', $response ) && empty( $response['success'] ) ) {
				return true;
			}

			if ( '' !== $this->extract_failed_upload_row_message( $response ) ) {
				return true;
			}
		}

		return false;
	}

	private function extract_failed_upload_row_message( array $row ): string {
		$candidates = [
			$row['error'] ?? '',
			$row['message'] ?? '',
			$row['details'] ?? '',
			$row['errors'] ?? '',
		];

		if ( isset( $row['data'] ) && is_array( $row['data'] ) ) {
			$candidates[] = $row['data']['error'] ?? '';
			$candidates[] = $row['data']['message'] ?? '';
			$candidates[] = $row['data']['details'] ?? '';
			$candidates[] = $row['data']['errors'] ?? '';
		}

		if ( isset( $row['response'] ) && is_array( $row['response'] ) ) {
			$candidates[] = $row['response']['error'] ?? '';
			$candidates[] = $row['response']['message'] ?? '';
			$candidates[] = $row['response']['details'] ?? '';
			$candidates[] = $row['response']['errors'] ?? '';

			if ( isset( $row['response']['data'] ) && is_array( $row['response']['data'] ) ) {
				$candidates[] = $row['response']['data']['error'] ?? '';
				$candidates[] = $row['response']['data']['message'] ?? '';
				$candidates[] = $row['response']['data']['details'] ?? '';
				$candidates[] = $row['response']['data']['errors'] ?? '';
			}
		}

		foreach ( $candidates as $candidate ) {
			$message = $this->stringify_error_message_candidate( $candidate );
			if ( '' !== $message ) {
				return $message;
			}
		}

		return '';
	}

	private function remove_asset_key_from_remaining_list( array &$remaining_keys, string $asset_key ): void {
		foreach ( $remaining_keys as $index => $remaining_key ) {
			if ( ! is_string( $remaining_key ) || $remaining_key !== $asset_key ) {
				continue;
			}

			unset( $remaining_keys[ $index ] );
			$remaining_keys = array_values( $remaining_keys );

			return;
		}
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

	private function extract_http_error_message_from_payload( array $payload, string $fallback ): string {
		$candidates = [
			$payload['message'] ?? '',
			$payload['error'] ?? '',
			$payload['details'] ?? '',
			$payload['errors'] ?? '',
		];

		if ( isset( $payload['data'] ) && is_array( $payload['data'] ) ) {
			$candidates[] = $payload['data']['message'] ?? '';
			$candidates[] = $payload['data']['error'] ?? '';
			$candidates[] = $payload['data']['details'] ?? '';
			$candidates[] = $payload['data']['errors'] ?? '';
		}

		foreach ( $candidates as $candidate ) {
			$message = $this->stringify_error_message_candidate( $candidate );
			if ( '' !== $message ) {
				return $message;
			}
		}

		return $fallback;
	}

	private function stringify_error_message_candidate( $candidate ): string {
		if ( is_scalar( $candidate ) ) {
			return trim( sanitize_text_field( (string) $candidate ) );
		}

		if ( ! is_array( $candidate ) ) {
			return '';
		}

		$messages = [];
		foreach ( $candidate as $value ) {
			if ( is_scalar( $value ) ) {
				$message = trim( sanitize_text_field( (string) $value ) );
				if ( '' !== $message ) {
					$messages[] = $message;
				}
				continue;
			}

			if ( ! is_array( $value ) ) {
				continue;
			}

			foreach ( [ 'message', 'error', 'details' ] as $key ) {
				if ( ! isset( $value[ $key ] ) || ! is_scalar( $value[ $key ] ) ) {
					continue;
				}

				$message = trim( sanitize_text_field( (string) $value[ $key ] ) );
				if ( '' !== $message ) {
					$messages[] = $message;
					break;
				}
			}
		}

		return implode( ' | ', array_values( array_unique( $messages ) ) );
	}

	private function normalize_public_slug( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$raw = trim( sanitize_text_field( (string) $value ) );
		if ( '' === $raw ) {
			return '';
		}

		return sanitize_title( $raw );
	}

	private function response_body_snippet( string $body ): string {
		$body = trim( wp_strip_all_tags( $body ) );
		if ( '' === $body ) {
			return '';
		}

		return function_exists( 'mb_substr' ) ? mb_substr( $body, 0, 300 ) : substr( $body, 0, 300 );
	}

	private function status_cache_transient_key(): string {
		$project_id = trim( (string) $this->settings->get( 'project_id', '' ) );
		$token      = $this->settings->get_access_token();

		return self::STATUS_CACHE_TRANSIENT_PREFIX . md5( $project_id . '|' . $token );
	}

	private function maybe_update_account_state_from_status( array $status_data ): void {
		$this->sync_custom_domain_from_payload( $status_data );
		$updates = [];

		$project_slug = $this->extract_project_slug_from_payload( [], $status_data );
		if ( '' !== $project_slug && $project_slug !== trim( (string) $this->settings->get( 'project_slug', '' ) ) ) {
			$updates['project_slug'] = $project_slug;
		}

		$project_name = $this->extract_project_name_from_payload( [], $status_data );
		if ( '' !== $project_name && $project_name !== trim( (string) $this->settings->get( 'project_name', '' ) ) ) {
			$updates['project_name'] = $project_name;
		}

		$user_slug = $this->extract_public_user_slug_from_status( $status_data );
		if ( '' !== $user_slug && $user_slug !== trim( (string) $this->settings->get( 'user_slug', '' ) ) ) {
			$updates['user_slug'] = $user_slug;
		}

		$custom_subdomain = $this->extract_custom_subdomain( [], $status_data );
		if ( '' !== $custom_subdomain && $custom_subdomain !== trim( (string) $this->settings->get( 'custom_subdomain', '' ) ) ) {
			$updates['custom_subdomain'] = $custom_subdomain;
		}

		$user_plan = $this->extract_user_plan( $status_data );
		if ( '' !== $user_plan && $user_plan !== trim( (string) $this->settings->get( 'user_plan', '' ) ) ) {
			$updates['user_plan'] = $user_plan;
		}
		if ( '' !== $user_plan ) {
			$normalized_plan = $this->normalize_plan_value( $user_plan );
			if ( null !== $normalized_plan ) {
				$connection_mode = -1 === $normalized_plan ? 'guest' : 'account';
				if ( $connection_mode !== sanitize_key( (string) $this->settings->get( 'connection_mode', '' ) ) ) {
					$updates['connection_mode'] = $connection_mode;
				}
			}
		}

		$user_id = $this->extract_user_id( $status_data );
		if ( '' !== $user_id && $user_id !== trim( (string) $this->settings->get( 'user_id', '' ) ) ) {
			$updates['user_id'] = $user_id;
		}

		$user_email = $this->extract_user_email( $status_data );
		if ( '' !== $user_email && $user_email !== trim( (string) $this->settings->get( 'user_email', '' ) ) ) {
			$updates['user_email'] = $user_email;
		}

		$account_storage = $this->extract_account_storage( $status_data );
		if ( '' !== $account_storage && $account_storage !== trim( (string) $this->settings->get( 'account_storage', '' ) ) ) {
			$updates['account_storage'] = $account_storage;
		}

		$assets_per_project = $this->extract_assets_per_project( $status_data );
		if ( '' !== $assets_per_project && $assets_per_project !== trim( (string) $this->settings->get( 'assets_per_project', '' ) ) ) {
			$updates['assets_per_project'] = $assets_per_project;
		}

		if ( ! empty( $updates ) ) {
			$this->settings->update( $updates );
		}
	}

	private function is_auth_api_path( string $path ): bool {
		$path = '/' . ltrim( trim( $path ), '/' );

		return 0 === strpos( $path, '/api/auth/' ) || 0 === strpos( $path, '/auth/' );
	}

	private function apply_local_host_header_if_needed( array $headers, string $url, string $host ): array {
		$target_host = wp_parse_url( $url, PHP_URL_HOST );
		$target_host = is_string( $target_host ) ? strtolower( trim( $target_host ) ) : '';

		if ( '' === $target_host || ! in_array( $target_host, [ 'localhost', '127.0.0.1', '::1' ], true ) ) {
			return $headers;
		}

		$headers['Host'] = $host;

		return $headers;
	}

	private function encode_path_for_public_url( string $path ): string {
		$segments = array_filter(
			explode( '/', trim( $path ) ),
			static function ( string $segment ): bool {
				return '' !== $segment;
			}
		);

		if ( empty( $segments ) ) {
			return '';
		}

		return '/' . implode(
			'/',
			array_map(
				static function ( string $segment ): string {
					return rawurlencode( rawurldecode( $segment ) );
				},
				$segments
			)
		);
	}

	private function encode_filename_for_public_url( string $filename ): string {
		return rawurlencode( rawurldecode( trim( $filename ) ) );
	}

	public static function strip_playground_scope( string $path ): string {
		// Playground's leading routing segment belongs to the session, not the asset.
		// Decode only the scope delimiter; preserve encoded characters in real paths.
		return preg_replace( '#^/?scope(?::|%3a|%253a)[^/]+(?:/|$)#i', '', $path ) ?? $path;
	}

	private function normalize_cdn_asset_path( string $path ): string {
		$path = self::strip_playground_scope( trim( wp_normalize_path( $path ) ) );

		if ( '' === $path || '/' === $path ) {
			return '/';
		}

		$path = '/' . trim( $path, '/' ) . '/';

		return preg_replace( '#/+#', '/', $path ) ?: '/';
	}
	// Only consume the active hostname advertised by the authenticated project API.
	private function normalize_custom_domain( $value ): string {
		$hostname = strtolower( rtrim( trim( (string) $value ), '.' ) );
		if ( strlen( $hostname ) > 253 || false === strpos( $hostname, '.' ) ||
			! preg_match( '/[a-z]/', substr( strrchr( $hostname, '.' ), 1 ) ) ||
			preg_match( '/(^|\.)(smoothbundle\.com|smoothcdn\.com)$/', $hostname ) ||
			preg_match( '/\.(localhost|local|internal|test|invalid|example)$/', $hostname ) ) {
			return '';
		}
		foreach ( explode( '.', $hostname ) as $label ) {
			if ( ! preg_match( '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $label ) ) return '';
		}
		return $hostname;
	}

	private function sync_custom_domain_from_payload( array $payload ): void {
		$project_id = (string) $this->settings->get( 'project_id', '' );
		$project = $payload['project'] ?? $payload['currentProject'] ?? $payload;
		if ( isset( $payload['projects'] ) && is_array( $payload['projects'] ) ) {
			$project = [ 'id' => $project_id, 'customDomain' => '' ];
			foreach ( $payload['projects'] as $candidate ) {
				if ( (string) ( $candidate['id'] ?? '' ) === $project_id ) { $project = $candidate; break; }
			}
		}
		if ( '' === $project_id || ! is_array( $project ) || (string) ( $project['id'] ?? '' ) !== $project_id ) return;
		// Explicitly clear a removed or inactive binding; never fall back to the saved domain.
		$this->settings->update( [ 'custom_domain' => $this->normalize_custom_domain( $project['customDomain'] ?? '' ) ] );
	}

}
