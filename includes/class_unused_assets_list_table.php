<?php

namespace SmoothCDN\CDNConnector;

use WP_List_Table;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class Unused_Assets_List_Table extends WP_List_Table {
	private array $all_items = [];
	private string $last_used_filter = 'all';
	private string $last_used_filter_query_arg = 'last_used_filter';
	private string $page_query_arg = 'paged_unused_assets';
	private string $page_slug = 'smooth-cdn-connector--unused-assets';
	private int $per_page = 20;

	public function __construct( array $args = [] ) {
		parent::__construct(
			[
				'singular' => 'unused_asset',
				'plural'   => 'unused_assets',
				'ajax'     => false,
			]
		);

		$this->last_used_filter_query_arg = isset( $args['last_used_filter_query_arg'] ) ? sanitize_key( (string) $args['last_used_filter_query_arg'] ) : 'last_used_filter';
		$this->page_query_arg             = isset( $args['page_query_arg'] ) ? sanitize_key( (string) $args['page_query_arg'] ) : 'paged_unused_assets';
		$this->page_slug                  = isset( $args['page_slug'] ) ? sanitize_key( (string) $args['page_slug'] ) : 'smooth-cdn-connector--unused-assets';
		$this->per_page                   = isset( $args['per_page'] ) ? max( 1, (int) $args['per_page'] ) : 20;
		$this->last_used_filter           = $this->read_request_key_param( $this->last_used_filter_query_arg, 'all' );

		if ( ! in_array( $this->last_used_filter, [ 'all', 'never' ], true ) ) {
			$this->last_used_filter = 'all';
		}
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
			'asset'     => __( 'Asset', 'smooth-cdn-connector' ),
			'last_used' => __( 'Last used', 'smooth-cdn-connector' ),
		];
	}

	protected function get_sortable_columns(): array {
		return [
			'asset'     => [ 'asset', false ],
			'last_used' => [ 'last_used', true ],
		];
	}

	protected function get_bulk_actions(): array {
		return [];
	}

	public function no_items(): void {
		if ( 'never' === $this->last_used_filter ) {
			esc_html_e( 'No assets match the selected filter.', 'smooth-cdn-connector' );
			return;
		}

		esc_html_e( 'No assets found.', 'smooth-cdn-connector' );
	}

	public function prepare_items(): void {
		$items = $this->filter_items( $this->all_items );
		$items = $this->sort_items( $items );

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
			case 'asset':
				return esc_html( (string) ( $item['asset'] ?? '' ) );
			case 'last_used':
				return esc_html( (string) ( $item['last_used_label'] ?? '' ) );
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

	public function get_current_last_used_filter(): string {
		return $this->last_used_filter;
	}

	public function get_last_used_filter_options(): array {
		return [
			'all'   => __( 'Used anytime', 'smooth-cdn-connector' ),
			'never' => __( 'Never used', 'smooth-cdn-connector' ),
		];
	}

	public function get_pagenum() {
		$page_number = $this->read_request_int_param( $this->page_query_arg, 0 );

		if ( $page_number < 1 ) {
			$page_number = 1;
		}

		return $page_number;
	}

	private function filter_items( array $items ): array {
		return array_values(
			array_filter(
				$items,
				function ( array $item ): bool {
					if ( 'never' === $this->last_used_filter && ! empty( $item['has_usage'] ) ) {
						return false;
					}

					return true;
				}
			)
		);
	}

	private function sort_items( array $items ): array {
		$orderby = $this->read_request_key_param( 'orderby', 'last_used' );
		$order   = strtolower( $this->read_request_key_param( 'order', 'asc' ) );
		$order   = in_array( $order, [ 'asc', 'desc' ], true ) ? $order : 'asc';

		usort(
			$items,
			static function ( array $left, array $right ) use ( $orderby, $order ): int {
				if ( 'last_used' === $orderby ) {
					$left_value  = (int) ( $left['last_used_timestamp'] ?? 0 );
					$right_value = (int) ( $right['last_used_timestamp'] ?? 0 );
				} else {
					$left_value  = strtolower( (string) ( $left['asset'] ?? '' ) );
					$right_value = strtolower( (string) ( $right['asset'] ?? '' ) );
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

		$asset = $this->resolve_asset_label( $item );
		if ( '' === $asset ) {
			$asset = __( 'Unknown asset', 'smooth-cdn-connector' );
		}

		$updated_at        = trim( (string) ( $item['updatedAt'] ?? $item['updated_at'] ?? $item['date'] ?? '' ) );
		$last_used_string  = $this->format_last_used( $updated_at );
		$has_usage_record  = array_key_exists( 'has_usage_record', $item )
			? ! empty( $item['has_usage_record'] )
			: '' !== trim( (string) ( $item['assetId'] ?? $item['asset_id'] ?? '' ) ) && '' !== $updated_at;

		return [
			'asset'               => $asset,
			'last_used_label'     => $has_usage_record ? $last_used_string : __( 'never', 'smooth-cdn-connector' ),
			'last_used_timestamp' => $has_usage_record ? (int) strtotime( $updated_at ) : 0,
			'has_usage'           => $has_usage_record,
		];
	}

	private function resolve_asset_label( array $item ): string {
		$candidates = [
			$item['asset'] ?? '',
			$item['fileName'] ?? '',
			$item['file_name'] ?? '',
			$item['assetName'] ?? '',
			$item['asset_name'] ?? '',
			$item['assetId'] ?? '',
			$item['asset_id'] ?? '',
		];

		foreach ( $candidates as $candidate ) {
			$value = trim( is_scalar( $candidate ) ? (string) $candidate : '' );
			if ( '' !== $value ) {
				return $value;
			}
		}

		return '';
	}

	private function format_last_used( string $value ): string {
		if ( '' === $value ) {
			return '';
		}

		$timestamp = strtotime( $value );
		if ( false === $timestamp ) {
			return $value;
		}

		return wp_date( 'Y-m-d H:i:s', $timestamp );
	}

	private function read_request_key_param( string $key, string $default = '' ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list-table filter parameter lookup.
		if ( ! isset( $_REQUEST[ $key ] ) ) {
			return $default;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only list-table filter parameter; value is unslashed and sanitized here.
		return sanitize_key( wp_unslash( (string) $_REQUEST[ $key ] ) );
	}

	private function read_request_int_param( string $key, int $default = 0 ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list-table pagination parameter lookup.
		if ( ! isset( $_REQUEST[ $key ] ) ) {
			return $default;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only list-table pagination parameter; value is unslashed and cast here.
		return (int) wp_unslash( $_REQUEST[ $key ] );
	}
}
