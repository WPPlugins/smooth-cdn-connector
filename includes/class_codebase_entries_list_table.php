<?php

namespace SmoothCDN\CDNConnector;

use WP_List_Table;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class Codebase_Entries_List_Table extends WP_List_Table {
	private array $all_items = [];
	private array $display_items = [];
	private array $source_defaults = [];
	private bool $default_syncable = false;
	private string $search = '';
	private string $status_filter = 'all';
	private string $search_query_arg = 's_codebase';
	private string $status_filter_query_arg = 'status_filter_codebase';
	private string $search_box_id = 'smoothcc-codebase-entries-search';
	private string $page_slug = 'smooth-cdn-connector--assets';

	public function __construct( array $args = [] ) {
		parent::__construct(
			[
				'singular' => 'codebase_entry',
				'plural'   => 'codebase_entries',
				'ajax'     => false,
			]
		);

		$this->source_defaults         = isset( $args['source_defaults'] ) && is_array( $args['source_defaults'] ) ? $args['source_defaults'] : [];
		$this->default_syncable        = ! empty( $args['default_syncable'] );
		$this->search_query_arg        = isset( $args['search_query_arg'] ) ? sanitize_key( (string) $args['search_query_arg'] ) : 's_codebase';
		$this->status_filter_query_arg = isset( $args['status_filter_query_arg'] ) ? sanitize_key( (string) $args['status_filter_query_arg'] ) : 'status_filter_codebase';
		$this->search_box_id           = isset( $args['search_box_id'] ) ? sanitize_key( (string) $args['search_box_id'] ) : 'smoothcc-codebase-entries-search';
		$this->page_slug               = isset( $args['page_slug'] ) ? sanitize_key( (string) $args['page_slug'] ) : 'smooth-cdn-connector--assets';
		$this->search                  = $this->read_request_text_param( $this->search_query_arg );
		$this->status_filter           = $this->read_request_key_param( $this->status_filter_query_arg, 'all' );

		if ( ! in_array( $this->status_filter, [ 'all', 'uploaded', 'pending', 'upload_failed', 'unsupported', 'not_selected', 'mixed' ], true ) ) {
			$this->status_filter = 'all';
		}
	}

	public function set_items( array $items ): void {
		$this->all_items = array_values(
			array_filter(
				$items,
				static function ( $item ): bool {
					return is_array( $item ) && 'enqueued_asset' === sanitize_key( (string) ( $item['asset_kind'] ?? '' ) );
				}
			)
		);
		$this->display_items = $this->build_display_items( $this->all_items );
	}

	public function get_columns(): array {
		return [
			'entry'       => __( 'Entry', 'smooth-cdn-connector' ),
			'sync_status' => __( 'Sync status', 'smooth-cdn-connector' ),
			'updated_at'  => __( 'Updated', 'smooth-cdn-connector' ),
			'actions'     => __( 'Actions', 'smooth-cdn-connector' ),
		];
	}

	protected function get_sortable_columns(): array {
		return [
			'entry'       => [ 'entry', true ],
			'sync_status' => [ 'status', false ],
			'updated_at'  => [ 'updated_at', false ],
		];
	}

	protected function get_bulk_actions(): array {
		return [];
	}

	public function no_items(): void {
		if ( '' !== $this->search ) {
			esc_html_e( 'No codebase entries match your search.', 'smooth-cdn-connector' );
			return;
		}

		if ( 'all' !== $this->status_filter ) {
			esc_html_e( 'No codebase entries match the selected status.', 'smooth-cdn-connector' );
			return;
		}

		esc_html_e( 'No codebase assets found.', 'smooth-cdn-connector' );
	}

	public function search_box( $text, $input_id ): void {
		if ( '' === $this->search && ! $this->has_items() ) {
			return;
		}

		$input_id = $input_id . '-search-input';
		?>
		<p class="search-box">
			<label class="screen-reader-text" for="<?php echo esc_attr( $input_id ); ?>"><?php echo esc_html( $text ); ?>:</label>
			<input type="search" id="<?php echo esc_attr( $input_id ); ?>" name="<?php echo esc_attr( $this->search_query_arg ); ?>" value="<?php echo esc_attr( $this->search ); ?>">
			<?php submit_button( $text, '', '', false, [ 'id' => 'search-submit' ] ); ?>
		</p>
		<?php
	}

	protected function get_views(): array {
		$counts = [
			'all'           => count( $this->display_items ),
			'uploaded'      => 0,
			'pending'       => 0,
			'upload_failed' => 0,
			'unsupported'   => 0,
			'not_selected'  => 0,
			'mixed'         => 0,
		];

		foreach ( $this->display_items as $item ) {
			$status = sanitize_key( (string) ( $item['status'] ?? '' ) );
			if ( isset( $counts[ $status ] ) ) {
				++$counts[ $status ];
			}
		}

		$labels = [
			'all'           => __( 'All', 'smooth-cdn-connector' ),
			'uploaded'      => __( 'Uploaded', 'smooth-cdn-connector' ),
			'pending'       => __( 'Pending', 'smooth-cdn-connector' ),
			'upload_failed' => __( 'Failed', 'smooth-cdn-connector' ),
			'unsupported'   => __( 'Unsupported', 'smooth-cdn-connector' ),
			'not_selected'  => __( 'Disabled', 'smooth-cdn-connector' ),
			'mixed'         => __( 'Mixed', 'smooth-cdn-connector' ),
		];

		$views = [];

		foreach ( $labels as $status => $label ) {
			$url = add_query_arg(
				[
					'page'                         => $this->page_slug,
					$this->status_filter_query_arg => $status,
					$this->search_query_arg        => $this->search,
				],
				admin_url( 'admin.php' )
			);

			$views[ $status ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%s)</span></a>',
				esc_url( $url ),
				$status === $this->status_filter ? ' class="current"' : '',
				esc_html( $label ),
				esc_html( number_format_i18n( (int) ( $counts[ $status ] ?? 0 ) ) )
			);
		}

		return $views;
	}

	public function prepare_items(): void {
		$items = $this->filter_items( $this->display_items );
		$items = $this->sort_items( $items );

		$this->items = $items;
		$this->set_pagination_args(
			[
				'total_items' => count( $items ),
				'per_page'    => max( 1, count( $items ) ),
				'total_pages' => empty( $items ) ? 0 : 1,
			]
		);

		$this->_column_headers = [ $this->get_columns(), [], $this->get_sortable_columns() ];
	}

	public function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'sync_status':
				return $this->render_status_column( (array) $item );
			case 'updated_at':
				return esc_html( (string) ( $item['updated_at'] ?? '' ) );
			case 'actions':
				return $this->render_actions_column( (array) $item );
			default:
				return '';
		}
	}

	public function column_entry( $item ): string {
		$label         = trim( (string) ( $item['entry'] ?? '' ) );
		$total_assets  = max( 0, (int) ( $item['detected_assets_count'] ?? 0 ) );
		$css_assets    = max( 0, (int) ( $item['css_assets_count'] ?? 0 ) );
		$js_assets     = max( 0, (int) ( $item['js_assets_count'] ?? 0 ) );

		ob_start();
		?>
		<strong><?php echo esc_html( $label ); ?></strong>
		<div class="description">
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: total detected assets, 2: css count, 3: js count */
					__( 'Detected assets: %1$d (CSS: %2$d, JS: %3$d)', 'smooth-cdn-connector' ),
					$total_assets,
					$css_assets,
					$js_assets
				)
			);
			?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	public function get_search_box_id(): string {
		return $this->search_box_id;
	}

	public function get_prepared_item_count(): int {
		return count( $this->items );
	}

	private function build_display_items( array $items ): array {
		$grouped = [];

		foreach ( $items as $item ) {
			$source_key   = sanitize_key( (string) ( $item['source_origin_key'] ?? '' ) );
			$source_label = trim( (string) ( $item['source_origin_label'] ?? '' ) );

			if ( '' === $source_key ) {
				$source_key = 'codebase';
			}

			if ( '' === $source_label ) {
				$source_label = __( 'Codebase', 'smooth-cdn-connector' );
			}

			if ( ! isset( $grouped[ $source_key ] ) ) {
				$grouped[ $source_key ] = [
					'source_origin_key'   => $source_key,
					'entry'               => $source_label,
					'items'               => [],
					'scope_default_sync'  => array_key_exists( $source_key, $this->source_defaults )
						? ! empty( $this->source_defaults[ $source_key ] )
						: $this->default_syncable,
				];
			}

			$grouped[ $source_key ]['items'][] = $item;
		}

		foreach ( $grouped as $source_key => $group ) {
			$grouped[ $source_key ] = $this->build_group_display_item( $group );
		}

		return array_values( $grouped );
	}

	private function build_group_display_item( array $group ): array {
		$items             = isset( $group['items'] ) && is_array( $group['items'] ) ? $group['items'] : [];
		$total_assets      = count( $items );
		$css_assets        = 0;
		$js_assets         = 0;
		$enabled_count     = 0;
		$updated_at_values = [];
		$status_counts     = [
			'uploaded'      => 0,
			'pending'       => 0,
			'upload_failed' => 0,
			'unsupported'   => 0,
			'not_selected'  => 0,
		];

		foreach ( $items as $item ) {
			$scope = sanitize_key( (string) ( $item['source_scope'] ?? '' ) );
			if ( 'style' === $scope ) {
				++$css_assets;
			} elseif ( 'script' === $scope ) {
				++$js_assets;
			}

			if ( ! empty( $item['syncable'] ) ) {
				++$enabled_count;
			}

			$status = $this->get_effective_sync_status( $item );
			if ( isset( $status_counts[ $status ] ) ) {
				++$status_counts[ $status ];
			}

			$updated_at = trim( (string) ( $item['updated_at'] ?? '' ) );
			if ( '' !== $updated_at ) {
				$updated_at_values[] = $updated_at;
			}
		}

		sort( $updated_at_values );

		return [
			'source_origin_key'   => sanitize_key( (string) ( $group['source_origin_key'] ?? '' ) ),
			'entry'               => (string) ( $group['entry'] ?? __( 'Codebase', 'smooth-cdn-connector' ) ),
			'items'               => $items,
			'detected_assets_count' => $total_assets,
			'css_assets_count'    => $css_assets,
			'js_assets_count'     => $js_assets,
			'enabled_assets_count' => $enabled_count,
			'status'              => $this->resolve_group_status( $status_counts, $total_assets ),
			'sync'                => $this->resolve_group_sync_state( $enabled_count, $total_assets ),
			'scope_default_sync'  => ! empty( $group['scope_default_sync'] ),
			'updated_at'          => ! empty( $updated_at_values ) ? end( $updated_at_values ) : '',
		];
	}

	private function resolve_group_status( array $status_counts, int $total_assets ): string {
		if ( $total_assets <= 0 ) {
			return 'pending';
		}

		if ( $total_assets === (int) ( $status_counts['not_selected'] ?? 0 ) ) {
			return 'not_selected';
		}

		if ( $total_assets === (int) ( $status_counts['uploaded'] ?? 0 ) ) {
			return 'uploaded';
		}

		if ( $total_assets === (int) ( $status_counts['pending'] ?? 0 ) ) {
			return 'pending';
		}

		if ( $total_assets === (int) ( $status_counts['upload_failed'] ?? 0 ) ) {
			return 'upload_failed';
		}

		if ( $total_assets === (int) ( $status_counts['unsupported'] ?? 0 ) ) {
			return 'unsupported';
		}

		return 'mixed';
	}

	private function resolve_group_sync_state( int $enabled_count, int $total_assets ): string {
		if ( $total_assets <= 0 || 0 === $enabled_count ) {
			return 'not_selected';
		}

		if ( $enabled_count === $total_assets ) {
			return 'enabled';
		}

		return 'mixed';
	}

	private function render_status_column( array $item ): string {
		$status = sanitize_key( (string) ( $item['status'] ?? 'pending' ) );
		$labels = [
			'uploaded'      => __( 'Uploaded', 'smooth-cdn-connector' ),
			'pending'       => __( 'Pending', 'smooth-cdn-connector' ),
			'upload_failed' => __( 'Failed', 'smooth-cdn-connector' ),
			'unsupported'   => __( 'Unsupported', 'smooth-cdn-connector' ),
			'not_selected'  => __( 'Disabled', 'smooth-cdn-connector' ),
			'mixed'         => __( 'Mixed', 'smooth-cdn-connector' ),
		];
		$sync_state = sanitize_key( (string) ( $item['sync'] ?? 'not_selected' ) );
		$sync_labels = [
			'enabled'      => __( 'Enabled', 'smooth-cdn-connector' ),
			'not_selected' => __( 'Disabled', 'smooth-cdn-connector' ),
			'mixed'        => __( 'Mixed', 'smooth-cdn-connector' ),
		];

		ob_start();
		?>
		<strong><?php echo esc_html( $labels[ $status ] ?? ucfirst( $status ) ); ?></strong>
		<div class="description"><?php echo esc_html( $sync_labels[ $sync_state ] ?? ucfirst( $sync_state ) ); ?></div>
		<?php

		return (string) ob_get_clean();
	}

	private function render_actions_column( array $item ): string {
		$source_key = sanitize_key( (string) ( $item['source_origin_key'] ?? '' ) );
		if ( '' === $source_key ) {
			return '&mdash;';
		}

		if ( 'unsupported' === sanitize_key( (string) ( $item['status'] ?? '' ) ) ) {
			return '&mdash;';
		}

		$is_enabled = 'enabled' === sanitize_key( (string) ( $item['sync'] ?? '' ) );
		if ( ! $is_enabled && empty( $item['items'] ) ) {
			$is_enabled = ! empty( $item['scope_default_sync'] );
		}

		$action     = $is_enabled ? 'disable' : 'enable';
		$label      = $is_enabled ? __( 'Unsync', 'smooth-cdn-connector' ) : __( 'Sync', 'smooth-cdn-connector' );
		$class_name = $is_enabled ? 'button button-secondary button-small' : 'button button-primary button-small';
		$style      = $is_enabled ? 'color:#b32d2e;border-color:#b32d2e;' : '';

		return sprintf(
			'<button type="submit" class="%1$s" name="smoothcc_codebase_entry_action" value="%2$s:%3$s"%4$s>%5$s</button>',
			esc_attr( $class_name ),
			esc_attr( $source_key ),
			esc_attr( $action ),
			'' !== $style ? ' style="' . esc_attr( $style ) . '"' : '',
			esc_html( $label )
		);
	}

	private function filter_items( array $items ): array {
		$items = array_values(
			array_filter(
				$items,
				function ( array $item ): bool {
					if ( 'all' !== $this->status_filter && sanitize_key( (string) ( $item['status'] ?? '' ) ) !== $this->status_filter ) {
						return false;
					}

					if ( '' === $this->search ) {
						return true;
					}

					$haystacks = [
						(string) ( $item['entry'] ?? '' ),
						(string) ( $item['status'] ?? '' ),
						(string) ( $item['sync'] ?? '' ),
					];

					foreach ( (array) ( $item['items'] ?? [] ) as $group_item ) {
						$haystacks[] = (string) ( $group_item['relative_path'] ?? '' );
						$haystacks[] = (string) ( $group_item['title'] ?? '' );
					}

					return false !== stripos( implode( ' ', $haystacks ), $this->search );
				}
			)
		);

		return $items;
	}

	private function sort_items( array $items ): array {
		$sortable = [
			'entry'      => 'entry',
			'status'     => 'status',
			'sync'       => 'sync',
			'updated_at' => 'updated_at',
		];

		$requested_orderby = $this->read_request_key_param( 'orderby', '' );
		$requested_order   = strtoupper( $this->read_request_key_param( 'order', '' ) );
		$orderby           = '' !== $requested_orderby ? $requested_orderby : 'entry';
		$order             = '' !== $requested_order ? $requested_order : ( '' !== $requested_orderby ? 'ASC' : 'ASC' );

		if ( ! isset( $sortable[ $orderby ] ) ) {
			$orderby = 'entry';
		}

		if ( ! in_array( $order, [ 'ASC', 'DESC' ], true ) ) {
			$order = 'ASC';
		}

		$key = $sortable[ $orderby ];

		usort(
			$items,
			static function ( array $left, array $right ) use ( $key, $order ): int {
				$left_value  = $left[ $key ] ?? '';
				$right_value = $right[ $key ] ?? '';

				if ( is_numeric( $left_value ) && is_numeric( $right_value ) ) {
					$result = (int) $left_value <=> (int) $right_value;
				} else {
					$result = strcasecmp( (string) $left_value, (string) $right_value );
				}

				return 'DESC' === $order ? -$result : $result;
			}
		);

		return $items;
	}

	private function get_effective_sync_status( array $item ): string {
		$status = trim( (string) ( $item['sync_status'] ?? '' ) );
		if ( 'unsupported' === $status ) {
			return 'unsupported';
		}

		if ( empty( $item['syncable'] ) ) {
			return 'not_selected';
		}

		if ( in_array( $status, [ 'upload_failed', 'not_selected' ], true ) ) {
			return $status;
		}

		$asset_id       = trim( (string) ( $item['asset_id'] ?? '' ) );
		$public_url     = trim( (string) ( $item['public_url'] ?? '' ) );
		$last_synced_at = trim( (string) ( $item['last_synced_at'] ?? '' ) );
		$last_hash      = trim( (string) ( $item['last_synced_hash'] ?? '' ) );

		if ( '' !== $asset_id || '' !== $public_url || '' !== $last_synced_at || '' !== $last_hash ) {
			return 'uploaded';
		}

		return '' !== $status ? $status : 'pending';
	}

	private function read_request_text_param( string $key, string $default = '' ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only list-table filter parameter; value is unslashed and sanitized here.
		$value = isset( $_GET[ $key ] ) ? wp_unslash( $_GET[ $key ] ) : $default;

		return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : $default;
	}

	private function read_request_key_param( string $key, string $default = '' ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only list-table filter parameter; value is unslashed and sanitized here.
		$value = isset( $_GET[ $key ] ) ? wp_unslash( $_GET[ $key ] ) : $default;

		return is_scalar( $value ) ? sanitize_key( (string) $value ) : $default;
	}
}
