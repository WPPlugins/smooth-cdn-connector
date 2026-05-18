<?php

namespace SmoothCDN\CDNConnector;

use WP_List_Table;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class Accesses_List_Table extends WP_List_Table {
	private array $all_items = [];
	private string $page_query_arg = 'paged_accesses';
	private string $page_slug = 'smooth-cdn-connector--accesses';
	private int $per_page = 20;

	public function __construct( array $args = [] ) {
		parent::__construct(
			[
				'singular' => 'access',
				'plural'   => 'accesses',
				'ajax'     => false,
			]
		);

		$this->page_query_arg = isset( $args['page_query_arg'] ) ? sanitize_key( (string) $args['page_query_arg'] ) : 'paged_accesses';
		$this->page_slug      = isset( $args['page_slug'] ) ? sanitize_key( (string) $args['page_slug'] ) : 'smooth-cdn-connector--accesses';
		$this->per_page       = isset( $args['per_page'] ) ? max( 1, (int) $args['per_page'] ) : 20;
	}

	public function set_items( array $items ): void {
		$this->all_items = array_values(
			array_filter(
				array_map( [ $this, 'normalize_item' ], $items ),
				static function ( $item ): bool {
					return is_array( $item );
				}
			)
		);
	}

	public function get_columns(): array {
		return [
			'email'      => __( 'Email', 'smooth-cdn-connector' ),
			'assets'     => __( 'Assets', 'smooth-cdn-connector' ),
			'expiration' => __( 'Expiration', 'smooth-cdn-connector' ),
			'updated'    => __( 'Updated', 'smooth-cdn-connector' ),
			'created'    => __( 'Created', 'smooth-cdn-connector' ),
			'actions'    => __( 'Actions', 'smooth-cdn-connector' ),
		];
	}

	protected function get_sortable_columns(): array {
		return [
			'email'      => [ 'email', true ],
			'assets'     => [ 'assets', false ],
			'expiration' => [ 'expiration', false ],
			'updated'    => [ 'updated', false ],
			'created'    => [ 'created', false ],
		];
	}

	protected function get_bulk_actions(): array {
		return [];
	}

	public function no_items(): void {
		esc_html_e( 'No accesses found.', 'smooth-cdn-connector' );
	}

	public function prepare_items(): void {
		$items = $this->sort_items( $this->all_items );

		$total_items  = count( $items );
		$current_page = $this->get_pagenum();
		$total_pages  = max( 1, (int) ceil( $total_items / $this->per_page ) );

		if ( $current_page > $total_pages ) {
			$current_page = $total_pages;
		}

		$offset      = max( 0, ( $current_page - 1 ) * $this->per_page );
		$this->items = array_slice( $items, $offset, $this->per_page );

		$this->set_pagination_args(
			[
				'total_items' => $total_items,
				'per_page'    => $this->per_page,
				'total_pages' => $total_pages,
			]
		);

		$this->_column_headers = [ $this->get_columns(), [], $this->get_sortable_columns() ];
	}

	public function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'email':
				return esc_html( (string) ( $item['email'] ?? '' ) );
			case 'assets':
				return esc_html( (string) ( $item['assets_label'] ?? '' ) );
			case 'expiration':
				return esc_html( (string) ( $item['expiration_label'] ?? '' ) );
			case 'updated':
				return esc_html( (string) ( $item['updated_label'] ?? '' ) );
			case 'created':
				return esc_html( (string) ( $item['created_label'] ?? '' ) );
			case 'actions':
				return (string) ( $item['actions_html'] ?? '' );
			default:
				return '';
		}
	}

	protected function pagination( $which ) {
		add_filter( 'removable_query_args', [ $this, 'filter_removable_query_args' ] );
		parent::pagination( $which );
		remove_filter( 'removable_query_args', [ $this, 'filter_removable_query_args' ] );
	}

	public function filter_removable_query_args( array $args ): array {
		$args[] = $this->page_query_arg;
		return array_values( array_unique( $args ) );
	}

	public function get_pagenum() {
		$page_number = $this->read_request_int_param( $this->page_query_arg, 0 );

		if ( $page_number < 1 ) {
			$page_number = 1;
		}

		return $page_number;
	}

	private function sort_items( array $items ): array {
		$orderby = $this->read_request_key_param( 'orderby', 'email' );
		$order   = strtolower( $this->read_request_key_param( 'order', 'asc' ) );
		$order   = in_array( $order, [ 'asc', 'desc' ], true ) ? $order : 'asc';

		usort(
			$items,
			static function ( array $left, array $right ) use ( $orderby, $order ): int {
				switch ( $orderby ) {
					case 'assets':
						$left_value  = strtolower( (string) ( $left['assets_sort'] ?? '' ) );
						$right_value = strtolower( (string) ( $right['assets_sort'] ?? '' ) );
						break;
					case 'expiration':
						$left_value  = (int) ( $left['expiration_timestamp'] ?? 0 );
						$right_value = (int) ( $right['expiration_timestamp'] ?? 0 );
						break;
					case 'updated':
						$left_value  = (int) ( $left['updated_timestamp'] ?? 0 );
						$right_value = (int) ( $right['updated_timestamp'] ?? 0 );
						break;
					case 'created':
						$left_value  = (int) ( $left['created_timestamp'] ?? 0 );
						$right_value = (int) ( $right['created_timestamp'] ?? 0 );
						break;
					case 'email':
					default:
						$left_value  = strtolower( (string) ( $left['email'] ?? '' ) );
						$right_value = strtolower( (string) ( $right['email'] ?? '' ) );
						break;
				}

				if ( $left_value === $right_value ) {
					return 0;
				}

				$result = $left_value <=> $right_value;

				return 'desc' === $order ? -$result : $result;
			}
		);

		return $items;
	}

	private function normalize_item( $item ): ?array {
		if ( ! is_array( $item ) ) {
			return null;
		}

		$email          = $this->resolve_email( $item );
		$all_assets     = $this->grants_all_assets( $item );
		$assets         = $this->resolve_assets( $item );
		$assets_summary = $all_assets ? __( 'All', 'smooth-cdn-connector' ) : $this->summarize_assets( $assets );
		$access_id      = $this->resolve_access_id( $item );

		return [
			'email'                => '' !== $email ? $email : __( 'Unknown email', 'smooth-cdn-connector' ),
			'assets_label'         => $assets_summary,
			'assets_sort'          => $all_assets ? __( 'All', 'smooth-cdn-connector' ) : ( ! empty( $assets ) ? implode( ', ', $assets ) : '' ),
			'expiration_label'     => $this->format_datetime_or_fallback( $this->resolve_datetime_value( $item, [ 'expiresAt', 'expires_at', 'expiration', 'expireAt', 'expire_at' ] ), __( '- no expiry', 'smooth-cdn-connector' ) ),
			'expiration_timestamp' => $this->parse_datetime( $this->resolve_datetime_value( $item, [ 'expiresAt', 'expires_at', 'expiration', 'expireAt', 'expire_at' ] ) ),
			'updated_label'        => $this->format_datetime_or_fallback( $this->resolve_datetime_value( $item, [ 'updatedAt', 'updated_at' ] ), '-' ),
			'updated_timestamp'    => $this->parse_datetime( $this->resolve_datetime_value( $item, [ 'updatedAt', 'updated_at' ] ) ),
			'created_label'        => $this->format_datetime_or_fallback( $this->resolve_datetime_value( $item, [ 'createdAt', 'created_at' ] ), '-' ),
			'created_timestamp'    => $this->parse_datetime( $this->resolve_datetime_value( $item, [ 'createdAt', 'created_at' ] ) ),
			'actions_html'         => $this->build_actions_html( $access_id ),
		];
	}

	private function resolve_access_id( array $item ): string {
		$candidates = [
			$item['id'] ?? '',
			$item['accessId'] ?? '',
			$item['access_id'] ?? '',
			$item['uuid'] ?? '',
		];

		foreach ( $candidates as $candidate ) {
			$value = trim( is_scalar( $candidate ) ? (string) $candidate : '' );
			if ( '' !== $value ) {
				return $value;
			}
		}

		return '';
	}

	private function build_actions_html( string $access_id ): string {
		$access_id = trim( $access_id );
		if ( '' === $access_id ) {
			return '';
		}

		return sprintf(
			'<button type="button" class="button smoothcc-revoke-access" style="border-color:#b32d2e; color:#b32d2e; background:transparent;" data-access-id="%1$s" data-confirm-message="%2$s" data-loading-label="%3$s" onclick="if (window.smoothccRevokeAccess) { window.smoothccRevokeAccess(this); } return false;">%4$s</button>',
			esc_attr( $access_id ),
			esc_attr__( 'Are you sure you want to revoke this access?', 'smooth-cdn-connector' ),
			esc_attr__( 'Revoking...', 'smooth-cdn-connector' ),
			esc_html__( 'Revoke', 'smooth-cdn-connector' )
		);
	}

	private function resolve_email( array $item ): string {
		$candidates = [
			$item['email'] ?? '',
			$item['userEmail'] ?? '',
			$item['user_email'] ?? '',
		];

		if ( isset( $item['user'] ) && is_array( $item['user'] ) ) {
			$candidates[] = $item['user']['email'] ?? '';
		}

		foreach ( $candidates as $candidate ) {
			$value = trim( is_scalar( $candidate ) ? (string) $candidate : '' );
			if ( '' !== $value ) {
				return $value;
			}
		}

		return '';
	}

	private function resolve_assets( array $item ): array {
		$assets = [];

		foreach ( [ 'assets', 'grantedAssets', 'granted_assets', 'assetPaths', 'asset_paths' ] as $key ) {
			if ( ! isset( $item[ $key ] ) || ! is_array( $item[ $key ] ) ) {
				continue;
			}

			foreach ( $item[ $key ] as $asset ) {
				if ( is_scalar( $asset ) ) {
					$value = $this->shorten_asset_label( trim( (string) $asset ) );
				} elseif ( is_array( $asset ) ) {
					$value = $this->shorten_asset_label( trim( (string) ( $asset['path'] ?? $asset['asset'] ?? $asset['name'] ?? $asset['file'] ?? '' ) ) );
				} else {
					$value = '';
				}

				if ( '' !== $value ) {
					$assets[] = $value;
				}
			}
		}

		return array_values( array_unique( $assets ) );
	}

	private function grants_all_assets( array $item ): bool {
		foreach ( [ 'assets', 'grantedAssets', 'granted_assets', 'assetPaths', 'asset_paths' ] as $key ) {
			if ( array_key_exists( $key, $item ) && true === $item[ $key ] ) {
				return true;
			}
		}

		return false;
	}

	private function shorten_asset_label( string $value ): string {
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}

		$path = wp_parse_url( $value, PHP_URL_PATH );
		$path = is_string( $path ) ? $path : $value;
		$path = trim( wp_normalize_path( $path ) );
		if ( '' === $path ) {
			return $value;
		}

		$basename = wp_basename( $path );
		if ( '' !== $basename && '.' !== $basename ) {
			return $basename;
		}

		return ltrim( $path, '/' );
	}

	private function summarize_assets( array $assets ): string {
		if ( empty( $assets ) ) {
			return '-';
		}

		$visible_assets = array_slice( $assets, 0, 3 );
		$remaining      = count( $assets ) - count( $visible_assets );
		$summary        = implode( ', ', $visible_assets );

		if ( $remaining <= 0 ) {
			return $summary;
		}

		return sprintf(
			/* translators: 1: visible assets list, 2: hidden assets count */
			__( '%1$s and %2$d more assets', 'smooth-cdn-connector' ),
			$summary,
			$remaining
		);
	}

	private function resolve_datetime_value( array $item, array $keys ): string {
		foreach ( $keys as $key ) {
			$candidate = $item[ $key ] ?? '';
			$value     = trim( is_scalar( $candidate ) ? (string) $candidate : '' );
			if ( '' !== $value ) {
				return $value;
			}
		}

		return '';
	}

	private function format_datetime_or_fallback( string $value, string $fallback ): string {
		if ( '' === $value ) {
			return $fallback;
		}

		$timestamp = strtotime( $value );
		if ( false === $timestamp ) {
			return $value;
		}

		return wp_date( 'Y-m-d H:i:s', $timestamp );
	}

	private function parse_datetime( string $value ): int {
		if ( '' === $value ) {
			return 0;
		}

		$timestamp = strtotime( $value );

		return false === $timestamp ? 0 : (int) $timestamp;
	}

	private function read_request_key_param( string $key, string $default = '' ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list-table parameter lookup.
		if ( ! isset( $_REQUEST[ $key ] ) ) {
			return $default;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only list-table parameter; value is unslashed and sanitized here.
		return sanitize_key( wp_unslash( (string) $_REQUEST[ $key ] ) );
	}

	private function read_request_int_param( string $key, int $default = 0 ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list-table parameter lookup.
		if ( ! isset( $_REQUEST[ $key ] ) ) {
			return $default;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only list-table parameter; value is unslashed and cast here.
		return (int) wp_unslash( $_REQUEST[ $key ] );
	}
}
