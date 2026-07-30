<?php

namespace SmoothCDN\CDNConnector;

use WP_List_Table;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class Collaborators_List_Table extends WP_List_Table {
	private array $all_items = [];
	private string $page_query_arg = 'paged_collaborators';
	private string $page_slug = 'smooth-cdn-connector--collaborators';
	private int $per_page = 20;

	public function __construct( array $args = [] ) {
		parent::__construct(
			[
				'singular' => 'collaborator',
				'plural'   => 'collaborators',
				'ajax'     => false,
			]
		);

		$this->page_query_arg = isset( $args['page_query_arg'] ) ? sanitize_key( (string) $args['page_query_arg'] ) : 'paged_collaborators';
		$this->page_slug      = isset( $args['page_slug'] ) ? sanitize_key( (string) $args['page_slug'] ) : 'smooth-cdn-connector--collaborators';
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
			'email'       => __( 'Email', 'smooth-cdn-connector' ),
			'permissions' => __( 'Permissions', 'smooth-cdn-connector' ),
			'updated'     => __( 'Updated', 'smooth-cdn-connector' ),
			'created'     => __( 'Created', 'smooth-cdn-connector' ),
			'actions'     => __( 'Actions', 'smooth-cdn-connector' ),
		];
	}

	protected function get_sortable_columns(): array {
		return [
			'email'   => [ 'email', true ],
			'updated' => [ 'updated', false ],
			'created' => [ 'created', false ],
		];
	}

	protected function get_bulk_actions(): array {
		return [];
	}

	public function no_items(): void {
		esc_html_e( 'No collaborators found.', 'smooth-cdn-connector' );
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
			case 'permissions':
				return esc_html( (string) ( $item['permissions_label'] ?? '' ) );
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

		$collaborator_id = $this->resolve_collaborator_id( $item );
		$email           = $this->resolve_email( $item );

		return [
			'id'                  => $collaborator_id,
			'email'               => '' !== $email ? $email : __( 'Unknown email', 'smooth-cdn-connector' ),
			'permissions_label'   => $this->build_permissions_label( $item ),
			'updated_label'       => $this->format_datetime_or_fallback( $this->resolve_datetime_value( $item, [ 'updatedAt', 'updated_at' ] ), '-' ),
			'updated_timestamp'   => $this->parse_datetime( $this->resolve_datetime_value( $item, [ 'updatedAt', 'updated_at' ] ) ),
			'created_label'       => $this->format_datetime_or_fallback( $this->resolve_datetime_value( $item, [ 'createdAt', 'created_at' ] ), '-' ),
			'created_timestamp'   => $this->parse_datetime( $this->resolve_datetime_value( $item, [ 'createdAt', 'created_at' ] ) ),
			'actions_html'        => $this->build_actions_html( $collaborator_id ),
		];
	}

	private function build_permissions_label( array $item ): string {
		$permissions = [];

		if ( ! empty( $item['canManageAllFiles'] ) || ! empty( $item['can_manage_all_files'] ) || ! empty( $item['canEditProject'] ) || ! empty( $item['can_edit_project'] ) ) {
			$permissions[] = __( 'manage all files', 'smooth-cdn-connector' );
		}

		if ( ! empty( $item['canManageProtected'] ) || ! empty( $item['can_manage_protected'] ) || ! empty( $item['canReadProtected'] ) || ! empty( $item['can_read_protected'] ) ) {
			$permissions[] = __( 'protected files', 'smooth-cdn-connector' );
		}

		return empty( $permissions ) ? __( '- file writes only -', 'smooth-cdn-connector' ) : implode( ', ', $permissions );
	}

	private function resolve_collaborator_id( array $item ): string {
		foreach ( [ 'id', 'collaboratorId', 'collaborator_id', 'uuid' ] as $key ) {
			$value = trim( is_scalar( $item[ $key ] ?? '' ) ? (string) $item[ $key ] : '' );
			if ( '' !== $value ) {
				return $value;
			}
		}

		return '';
	}

	private function resolve_email( array $item ): string {
		foreach ( [ 'email', 'userEmail', 'user_email' ] as $key ) {
			$value = trim( is_scalar( $item[ $key ] ?? '' ) ? (string) $item[ $key ] : '' );
			if ( '' !== $value ) {
				return $value;
			}
		}

		return '';
	}

	private function build_actions_html( string $collaborator_id ): string {
		if ( '' === $collaborator_id ) {
			return '';
		}

		$edit_url = add_query_arg(
			[
				'page'            => $this->page_slug,
				'smoothcc_action' => 'edit',
				'collaborator_id' => rawurlencode( $collaborator_id ),
			],
			admin_url( 'admin.php' )
		);

		$remove_form  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline;">';
		$remove_form .= wp_nonce_field( 'smoothcc_remove_collaborator_action', 'smoothcc_nonce', true, false );
		$remove_form .= '<input type="hidden" name="action" value="smoothcc_remove_collaborator">';
		$remove_form .= '<input type="hidden" name="return_page" value="' . esc_attr( $this->page_slug ) . '">';
		$remove_form .= '<input type="hidden" name="collaborator_id" value="' . esc_attr( $collaborator_id ) . '">';
		$remove_form .= '<button type="submit" class="button button-small" style="border-color:#b32d2e; color:#b32d2e; background:transparent;" onclick="return confirm(\'' . esc_js( __( 'Remove this collaborator?', 'smooth-cdn-connector' ) ) . '\');">' . esc_html__( 'Remove', 'smooth-cdn-connector' ) . '</button>';
		$remove_form .= '</form>';

		return '<a class="button button-small" href="' . esc_url( $edit_url ) . '">' . esc_html__( 'Edit', 'smooth-cdn-connector' ) . '</a> ' . $remove_form;
	}

	private function resolve_datetime_value( array $item, array $keys ): string {
		foreach ( $keys as $key ) {
			$value = trim( is_scalar( $item[ $key ] ?? '' ) ? (string) $item[ $key ] : '' );
			if ( '' !== $value ) {
				return $value;
			}
		}

		return '';
	}

	private function format_datetime_or_fallback( string $value, string $fallback ): string {
		$timestamp = $this->parse_datetime( $value );
		if ( $timestamp <= 0 ) {
			return $fallback;
		}

		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}

	private function parse_datetime( string $value ): int {
		if ( '' === $value ) {
			return 0;
		}

		$timestamp = strtotime( $value );

		return false === $timestamp ? 0 : (int) $timestamp;
	}

	private function read_request_key_param( string $key, string $default = '' ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only list table sorting helper.
		$value = isset( $_REQUEST[ $key ] ) ? wp_unslash( $_REQUEST[ $key ] ) : $default;

		return is_scalar( $value ) ? sanitize_key( (string) $value ) : $default;
	}

	private function read_request_int_param( string $key, int $default = 0 ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only list table pagination helper.
		$value = isset( $_REQUEST[ $key ] ) ? wp_unslash( $_REQUEST[ $key ] ) : $default;

		return is_scalar( $value ) ? max( 0, (int) $value ) : $default;
	}
}
