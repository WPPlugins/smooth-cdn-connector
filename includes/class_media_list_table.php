<?php

namespace SmoothCDN\CDNConnector;

use WP_List_Table;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class Media_List_Table extends WP_List_Table {
	private Smooth_CDN_Client $client;
	private array $all_items = [];
	private array $filtered_items = [];
	private string $asset_mode = 'sync_only';
	private string $asset_kind = '';
	private string $scope_origin_key = '';
	private string $scope_label = '';
	private string $search = '';
	private string $status_filter = 'all';
	private string $mime_filter = 'all';
	private string $search_query_arg = 's';
	private string $status_filter_query_arg = 'status_filter';
	private string $mime_filter_query_arg = 'mime_filter';
	private string $page_query_arg = 'paged';
	private string $search_box_id = 'smoothcc-assets-search';
	private string $page_slug = 'smooth-cdn-connector--assets';
	private string $no_items_label = 'No assets found.';
	private string $selection_storage_key = 'smoothcc-assets';
	private int $per_page = 20;

	public function __construct( Smooth_CDN_Client $client, array $args = [] ) {
		parent::__construct(
			[
				'singular' => 'asset',
				'plural'   => 'assets',
				'ajax'     => false,
			]
		);

		$this->client                  = $client;
		$this->asset_mode              = isset( $args['asset_mode'] ) ? sanitize_key( (string) $args['asset_mode'] ) : 'sync_only';
		$this->asset_kind              = isset( $args['asset_kind'] ) ? sanitize_key( (string) $args['asset_kind'] ) : '';
		$this->scope_origin_key        = isset( $args['scope_origin_key'] ) ? sanitize_key( (string) $args['scope_origin_key'] ) : '';
		$this->scope_label             = isset( $args['scope_label'] ) && is_string( $args['scope_label'] ) ? $args['scope_label'] : '';
		$this->search_query_arg        = isset( $args['search_query_arg'] ) ? sanitize_key( (string) $args['search_query_arg'] ) : 's';
		$this->status_filter_query_arg = isset( $args['status_filter_query_arg'] ) ? sanitize_key( (string) $args['status_filter_query_arg'] ) : 'status_filter';
		$this->mime_filter_query_arg   = isset( $args['mime_filter_query_arg'] ) ? sanitize_key( (string) $args['mime_filter_query_arg'] ) : 'mime_filter';
		$this->page_query_arg          = isset( $args['page_query_arg'] ) ? sanitize_key( (string) $args['page_query_arg'] ) : 'paged';
		$this->search_box_id           = isset( $args['search_box_id'] ) ? sanitize_key( (string) $args['search_box_id'] ) : 'smoothcc-assets-search';
		$this->page_slug               = isset( $args['page_slug'] ) ? sanitize_key( (string) $args['page_slug'] ) : 'smooth-cdn-connector--assets';
		$this->no_items_label          = isset( $args['no_items_label'] ) && is_string( $args['no_items_label'] ) ? $args['no_items_label'] : 'No assets found.';
		$this->selection_storage_key   = isset( $args['selection_storage_key'] ) ? sanitize_key( (string) $args['selection_storage_key'] ) : 'smoothcc-assets';
		$this->per_page                = isset( $args['per_page'] ) ? max( 1, (int) $args['per_page'] ) : 20;
		$this->search                  = $this->read_request_text_param( $this->search_query_arg );
		$this->status_filter           = $this->read_request_key_param( $this->status_filter_query_arg, 'all' );
		$this->mime_filter             = $this->read_request_text_param( $this->mime_filter_query_arg, 'all' );
		if ( ! in_array( $this->status_filter, [ 'all', 'uploaded', 'pending', 'upload_failed', 'unsupported', 'not_selected' ], true ) ) {
			$this->status_filter = 'all';
		}

		if ( ! in_array( $this->asset_mode, [ 'sync_only', 'sync_rewrite_urls', 'sync_rewrite_offload' ], true ) ) {
			$this->asset_mode = 'sync_only';
		}
	}

	public function set_items( array $items ): void {
		$this->all_items = array_values(
			array_filter(
				$items,
				static function ( $item ): bool {
					return is_array( $item );
				}
			)
		);
	}

	public function get_current_status_filter(): string {
		return $this->status_filter;
	}

	public function get_status_filter_options(): array {
		$labels  = $this->get_status_filter_labels();
		$options = [
			'all' => $labels['all'],
		];

		foreach ( $this->get_scoped_status_counts() as $status => $count ) {
			if ( $count <= 0 || 'all' === $status || ! isset( $labels[ $status ] ) ) {
				continue;
			}

			$options[ $status ] = $labels[ $status ];
		}

		return $options;
	}

	public function get_current_mime_filter(): string {
		return $this->mime_filter;
	}

	public function get_mime_filter_options(): array {
		$options = [
			'all' => __( 'All MIME types', 'smooth-cdn-connector' ),
		];

		foreach ( $this->all_items as $item ) {
			if ( ! $this->item_matches_scope( $item ) ) {
				continue;
			}

			$mime_type = trim( (string) ( $item['mime_type'] ?? '' ) );
			if ( '' === $mime_type ) {
				continue;
			}

			$options[ $mime_type ] = $mime_type;
		}

		ksort( $options, SORT_NATURAL | SORT_FLAG_CASE );

		return $options;
	}

	public function get_columns(): array {
		$columns = [
			'title'       => __( 'Asset', 'smooth-cdn-connector' ),
			'mime_type'   => __( 'MIME', 'smooth-cdn-connector' ),
			'sync_status' => __( 'Sync status', 'smooth-cdn-connector' ),
			'updated_at'  => __( 'Updated', 'smooth-cdn-connector' ),
			'actions'     => __( 'Actions', 'smooth-cdn-connector' ),
		];

		if ( '' === $this->asset_kind ) {
			$columns = array_merge(
				[
					'title'      => $columns['title'],
					'asset_type' => __( 'Type', 'smooth-cdn-connector' ),
				],
				array_diff_key( $columns, [ 'title' => true ] )
			);
		}

		return $columns;
	}

	protected function get_sortable_columns(): array {
		$columns = [
			'title'       => [ 'title', true ],
			'mime_type'   => [ 'mime_type', false ],
			'sync_status' => [ 'sync_status', false ],
			'updated_at'  => [ 'updated_at', false ],
		];

		if ( '' === $this->asset_kind ) {
			$columns['asset_type'] = [ 'asset_type', false ];
		}

		return $columns;
	}

	protected function get_bulk_actions(): array {
		return [];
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
		$counts = $this->get_scoped_status_counts();

		$views = [];
		foreach ( $this->get_status_filter_options() as $status => $label ) {
			$url = add_query_arg(
				[
					'page'                                => $this->page_slug,
					$this->status_filter_query_arg        => $status,
					$this->mime_filter_query_arg          => $this->mime_filter,
					$this->search_query_arg               => $this->search,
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

	public function no_items(): void {
		echo esc_html( $this->no_items_label );
	}

	public function prepare_items(): void {
		if ( 'all' !== $this->status_filter && ! isset( $this->get_status_filter_options()[ $this->status_filter ] ) ) {
			$this->status_filter = 'all';
		}

		$items = $this->filter_items( $this->all_items );
		$items = $this->sort_items( $items );
		$this->filtered_items = $items;
		$total_items  = count( $items );
		$current_page = $this->get_pagenum();
		$total_pages  = max( 1, (int) ceil( $total_items / $this->per_page ) );

		if ( $current_page > $total_pages ) {
			$current_page = $total_pages;
		}

		$offset = max( 0, ( $current_page - 1 ) * $this->per_page );
		$items  = array_slice( $items, $offset, $this->per_page );

		$this->items = $items;
		$this->set_pagination_args(
			[
				'total_items' => $total_items,
				'per_page'    => $this->per_page,
				'total_pages' => $total_pages,
			]
		);

		$this->_column_headers = [ $this->get_columns(), [], $this->get_sortable_columns() ];
	}

	public function column_title( $item ): string {
		$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
		$asset_kind    = sanitize_key( (string) ( $item['asset_kind'] ?? 'media_item' ) );
		$title         = trim( (string) ( $item['title'] ?? '' ) );
		$relative_path = trim( (string) ( $item['relative_path'] ?? '' ) );
		$is_protected  = ! empty( $item['is_protected'] );

		if ( '' === $title ) {
			$title = $relative_path;
		}

		$edit_url = '';
		if ( 'media_item' === $asset_kind && $attachment_id > 0 ) {
			$edit_link = get_edit_post_link( $attachment_id );
			$edit_url  = is_string( $edit_link ) ? trim( $edit_link ) : '';
		}

		ob_start();
		?>
        <div style="display: flex; flex-direction: row; column-gap: 0px;">
        <?php if ( $is_protected ) : ?>
				<span style="display:inline-flex; width:14px; height:14px; margin-right:4px; vertical-align:middle;" aria-hidden="true">
					<span style="display:inline-flex; width:14px; height:14px; margin-right:0px; margin-left: -4px; vertical-align:middle;">
                        <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-lock-icon lucide-lock"><rect width="18" height="11" x="3" y="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
                    </span>
				</span>
			<?php endif; ?>
            <strong>
                <?php if ( '' !== $edit_url ) : ?>
                    <a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $title ); ?></a>
                <?php else : ?>
                    <?php echo esc_html( $title ); ?>
                <?php endif; ?>
            </strong>
        </div>
		<?php

		return (string) ob_get_clean();
	}

	public function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'asset_type':
				return esc_html( 'enqueued_asset' === (string) ( $item['asset_kind'] ?? '' ) ? __( 'Codebase', 'smooth-cdn-connector' ) : __( 'Media', 'smooth-cdn-connector' ) );
			case 'mime_type':
				return esc_html( (string) ( $item['mime_type'] ?? '' ) );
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

	private function render_actions_column( array $item ): string {
		$actions       = [];
		$tail_actions  = [];
		$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
		$sync_status   = $this->get_effective_sync_status( $item );

		if ( 'unsupported' === $sync_status ) {
			return '&mdash;';
		}

		$public_url    = $this->resolve_item_public_url( $item );
		$upload_path   = (string) ( $item['upload_path'] ?? '' );
		$upload_file   = (string) ( $item['upload_filename'] ?? '' );

		if ( 0 !== $attachment_id ) {
			if ( ! empty( $item['syncable'] ) ) {
				$actions[] = sprintf(
					'<button type="submit" class="button button-secondary button-small" name="smoothcc_single_action" value="%1$d:disable" style="color:#b32d2e;border-color:#b32d2e;">%2$s</button>',
					$attachment_id,
					esc_html__( 'Unsync', 'smooth-cdn-connector' )
				);
			} else {
				$actions[] = sprintf(
					'<button type="submit" class="button button-primary button-small" name="smoothcc_single_action" value="%1$d:enable">%2$s</button>',
					$attachment_id,
					esc_html__( 'Sync', 'smooth-cdn-connector' )
				);
			}

					if ( 'uploaded' === $sync_status ) {
						$is_protected          = ! empty( $item['is_protected'] );
						$show_protected_action = $is_protected || 'sync_only' !== $this->asset_mode;

						if ( $show_protected_action ) {
							$protected_action = $is_protected ? 'unprotect' : 'protect';
							$protected_label  = $is_protected
								? __( 'Unprotect', 'smooth-cdn-connector' )
								: (
									'sync_rewrite_urls' === $this->asset_mode
										? __( 'Protect and offload', 'smooth-cdn-connector' )
										: __( 'Protect', 'smooth-cdn-connector' )
								);
							$tail_actions[] = sprintf(
								'<button type="submit" class="button button-small" name="smoothcc_single_action" value="%1$d:%2$s">%3$s</button>',
								$attachment_id,
								esc_attr( $protected_action ),
								esc_html( $protected_label )
							);
						}
					}
				}

		if ( 'uploaded' === $sync_status && '' !== $public_url ) {
			$image_variant_actions = $this->render_uploaded_image_variant_actions( $item );
			if ( '' !== $image_variant_actions ) {
				$actions[] = $image_variant_actions;
			} else {
				if ( empty( $item['is_protected'] ) ) {
					$actions[] = sprintf(
						'<a class="button button-small" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
						esc_url( $public_url ),
						esc_html__( 'Show file in CDN', 'smooth-cdn-connector' )
					);
				} else {
					$actions[] = $this->render_protected_open_link( $attachment_id, $public_url );
				}
				$actions[] = sprintf(
					'<button type="button" class="button button-small smoothcc-copy-url" data-copy-url="%1$s" data-copy-label="%2$s" data-copied-label="%3$s">%2$s</button>',
					esc_attr( $public_url ),
					esc_attr__( 'Copy', 'smooth-cdn-connector' ),
					esc_attr__( 'Copied', 'smooth-cdn-connector' )
				);
			}
		}

		$actions = array_merge( $actions, $tail_actions );

		return empty( $actions ) ? '&mdash;' : implode( ' ', $actions );
	}

	private function render_uploaded_image_variant_actions( array $item ): string {
		$variants = $this->get_uploaded_image_variants( $item );
		if ( count( $variants ) <= 1 ) {
			return '';
		}

		ob_start();
		?>
		<details>
			<summary>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d: number of synced sizes */
						_n( '%d synced size', '%d synced sizes', count( $variants ), 'smooth-cdn-connector' ),
						count( $variants )
					)
				);
				?>
			</summary>
			<ul>
				<?php foreach ( $variants as $variant ) : ?>
					<li>
						<code><?php echo esc_html( (string) ( $variant['label'] ?? '' ) ); ?></code>
						<?php if ( empty( $item['is_protected'] ) ) : ?>
							<a class="button button-small" href="<?php echo esc_url( (string) ( $variant['url'] ?? '' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Show file in CDN', 'smooth-cdn-connector' ); ?></a>
						<?php else : ?>
							<?php echo wp_kses( $this->render_protected_open_link( $attachment_id, (string) ( $variant['url'] ?? '' ) ), $this->allowed_protected_open_link_html() ); ?>
						<?php endif; ?>
						<button type="button" class="button button-small smoothcc-copy-url" data-copy-url="<?php echo esc_attr( (string) ( $variant['url'] ?? '' ) ); ?>" data-copy-label="<?php echo esc_attr__( 'Copy', 'smooth-cdn-connector' ); ?>" data-copied-label="<?php echo esc_attr__( 'Copied', 'smooth-cdn-connector' ); ?>"><?php esc_html_e( 'Copy', 'smooth-cdn-connector' ); ?></button>
					</li>
				<?php endforeach; ?>
			</ul>
		</details>
		<?php

		return (string) ob_get_clean();
	}

	private function render_protected_open_link( int $attachment_id, string $asset_url ): string {
		$asset_url = esc_url_raw( trim( $asset_url ) );
		if ( $attachment_id <= 0 || '' === $asset_url ) {
			return '';
		}

		$url = add_query_arg(
			[
				'action'        => 'smoothcc_open_protected_asset',
				'attachment_id' => $attachment_id,
				'asset_url'     => $asset_url,
			],
			admin_url( 'admin-post.php' )
		);

		$url = wp_nonce_url( $url, 'smoothcc_open_protected_asset_action', 'smoothcc_nonce' );

		return sprintf(
			'<a class="button button-small" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
			esc_url( $url ),
			esc_html__( 'Show file in CDN', 'smooth-cdn-connector' )
		);
	}

	private function allowed_protected_open_link_html(): array {
		return [
			'a' => [
				'class'  => true,
				'href'   => true,
				'target' => true,
				'rel'    => true,
			],
		];
	}

	private function get_uploaded_image_variants( array $item ): array {
		$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
		if ( $attachment_id <= 0 || ! wp_attachment_is_image( $attachment_id ) ) {
			return [];
		}

		$variants        = [];
		$upload_path     = trim( (string) ( $item['upload_path'] ?? '' ) );
		$uploaded_targets = isset( $item['uploaded_targets'] ) && is_array( $item['uploaded_targets'] ) ? $item['uploaded_targets'] : [];

		if ( empty( $uploaded_targets ) ) {
			$upload_filename = trim( (string) ( $item['upload_filename'] ?? '' ) );
			if ( '' !== $upload_filename ) {
				$uploaded_targets[] = [
					'path'     => $upload_path,
					'filename' => $upload_filename,
				];
			}
		}

		$labels_by_filename = $this->get_image_variant_labels_by_filename( $attachment_id, $item );

		foreach ( $uploaded_targets as $target ) {
			if ( ! is_array( $target ) ) {
				continue;
			}

			$target_path = trim( (string) ( $target['path'] ?? '' ) );
			$filename    = trim( (string) ( $target['filename'] ?? '' ) );
			if ( '' === $filename ) {
				continue;
			}

			$url = $this->client->build_public_asset_url( $target_path, $filename );
			if ( '' === $url ) {
				continue;
			}

			$label = isset( $labels_by_filename[ $filename ] ) ? (string) $labels_by_filename[ $filename ] : $filename;
			$variants[ $filename ] = [
				'label' => $label,
				'url'   => $url,
			];
		}

		return array_values( $variants );
	}

	private function get_image_variant_labels_by_filename( int $attachment_id, array $item ): array {
		$labels          = [];
		$upload_filename = trim( (string) ( $item['upload_filename'] ?? '' ) );

		if ( '' !== $upload_filename ) {
			$labels[ $upload_filename ] = __( 'original', 'smooth-cdn-connector' );
		}

		$metadata = wp_get_attachment_metadata( $attachment_id );
		if ( ! is_array( $metadata ) || empty( $metadata['sizes'] ) || ! is_array( $metadata['sizes'] ) ) {
			return $labels;
		}

		foreach ( $metadata['sizes'] as $size_key => $size_meta ) {
			if ( ! is_array( $size_meta ) ) {
				continue;
			}

			$filename = trim( (string) ( $size_meta['file'] ?? '' ) );
			if ( '' === $filename ) {
				continue;
			}

			$labels[ $filename ] = sanitize_key( (string) $size_key );
		}

		return $labels;
	}

	private function render_status_column( array $item ): string {
		$status         = $this->get_effective_sync_status( $item );
		$status_label   = $this->format_status_label( $status );
		$last_error     = trim( (string) ( $item['last_error'] ?? '' ) );
		$details        = [];

		if ( in_array( $status, [ 'upload_failed', 'unsupported' ], true ) && '' !== $last_error ) {
			$details[] = $last_error;
		}

		ob_start();
		?>
		<strong><?php echo esc_html( $status_label ); ?></strong>
		<?php foreach ( $details as $detail ) : ?>
			<div class="description"><?php echo esc_html( $detail ); ?></div>
		<?php endforeach; ?>
		<?php

		return (string) ob_get_clean();
	}

	private function filter_items( array $items ): array {
		$items = array_values(
			array_filter(
				$items,
				function ( array $item ): bool {
					if ( ! $this->item_matches_scope( $item ) ) {
						return false;
					}

					if ( 'all' !== $this->status_filter && $this->get_effective_sync_status( $item ) !== $this->status_filter ) {
						return false;
					}

					$item_mime_type = trim( (string) ( $item['mime_type'] ?? '' ) );
					if ( 'all' !== $this->mime_filter && $item_mime_type !== $this->mime_filter ) {
						return false;
					}

					if ( '' === $this->search ) {
						return true;
					}

					$haystack = implode(
						' ',
						[
							(string) ( $item['title'] ?? '' ),
							(string) ( $item['relative_path'] ?? '' ),
							(string) ( $item['mime_type'] ?? '' ),
							$this->get_effective_sync_status( $item ),
						]
					);

					return false !== stripos( $haystack, $this->search );
				}
			)
		);

		return $items;
	}

	private function item_matches_scope( array $item ): bool {
		if ( '' !== $this->asset_kind && sanitize_key( (string) ( $item['asset_kind'] ?? '' ) ) !== $this->asset_kind ) {
			return false;
		}

		if ( '' !== $this->scope_origin_key && sanitize_key( (string) ( $item['source_origin_key'] ?? '' ) ) !== $this->scope_origin_key ) {
			return false;
		}

		return true;
	}

	private function sort_items( array $items ): array {
		$sortable = [
			'title'       => 'title',
			'asset_type'  => 'asset_kind',
			'mime_type'   => 'mime_type',
			'sync_status' => 'sync_status',
			'updated_at'  => 'updated_at',
		];

		$orderby = $this->read_request_key_param( 'orderby', 'updated_at' );
		$order   = strtoupper( $this->read_request_key_param( 'order', 'DESC' ) );
		if ( ! isset( $sortable[ $orderby ] ) ) {
			$orderby = 'updated_at';
		}
		if ( ! in_array( $order, [ 'ASC', 'DESC' ], true ) ) {
			$order = 'DESC';
		}

		$key = $sortable[ $orderby ];

		usort(
			$items,
			function ( array $left, array $right ) use ( $key, $order ): int {
				$left_value  = 'sync_status' === $key ? $this->get_effective_sync_status( $left ) : ( $left[ $key ] ?? '' );
				$right_value = 'sync_status' === $key ? $this->get_effective_sync_status( $right ) : ( $right[ $key ] ?? '' );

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

		if ( 'not_selected' === $status ) {
			return $status;
		}

		$asset_id       = trim( (string) ( $item['asset_id'] ?? '' ) );
		$public_url     = trim( (string) ( $item['public_url'] ?? '' ) );
		$last_synced_at = trim( (string) ( $item['last_synced_at'] ?? '' ) );
		$last_hash      = trim( (string) ( $item['last_synced_hash'] ?? '' ) );
		$uploaded_targets = isset( $item['uploaded_targets'] ) && is_array( $item['uploaded_targets'] ) ? $item['uploaded_targets'] : [];

		if ( '' !== $asset_id || '' !== $public_url || '' !== $last_synced_at || '' !== $last_hash || ! empty( $uploaded_targets ) ) {
			return 'uploaded';
		}

		return '' !== $status ? $status : 'pending';
	}

	private function format_status_label( string $status ): string {
		$labels = [
			'uploaded'      => __( 'Uploaded', 'smooth-cdn-connector' ),
			'pending'       => __( 'Pending', 'smooth-cdn-connector' ),
			'upload_failed' => __( 'Failed', 'smooth-cdn-connector' ),
			'unsupported'   => __( 'Unsupported', 'smooth-cdn-connector' ),
			'not_selected'  => __( 'Disabled', 'smooth-cdn-connector' ),
		];

		return isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
	}

	private function resolve_item_public_url( array $item ): string {
		$public_url  = trim( (string) ( $item['public_url'] ?? '' ) );
		$upload_path = (string) ( $item['upload_path'] ?? '' );
		$upload_file = trim( (string) ( $item['upload_filename'] ?? '' ) );

		if ( '' !== $upload_file ) {
			$rebuilt_public_url = $this->client->build_public_asset_url( $upload_path, $upload_file );
			if ( '' !== $rebuilt_public_url ) {
				return $rebuilt_public_url;
			}
		}

		if ( '' !== $public_url ) {
			return $public_url;
		}

		return '' !== $upload_file ? $this->client->build_public_asset_url( $upload_path, $upload_file ) : '';
	}

	private function get_status_filter_labels(): array {
		return [
			'all'           => __( 'All', 'smooth-cdn-connector' ),
			'uploaded'      => __( 'Uploaded', 'smooth-cdn-connector' ),
			'pending'       => __( 'Pending', 'smooth-cdn-connector' ),
			'upload_failed' => __( 'Failed', 'smooth-cdn-connector' ),
			'unsupported'   => __( 'Unsupported', 'smooth-cdn-connector' ),
			'not_selected'  => __( 'Disabled', 'smooth-cdn-connector' ),
		];
	}

	private function get_scoped_status_counts(): array {
		$counts = [
			'all'           => 0,
			'uploaded'      => 0,
			'pending'       => 0,
			'upload_failed' => 0,
			'unsupported'   => 0,
			'not_selected'  => 0,
		];

		foreach ( $this->all_items as $item ) {
			if ( ! is_array( $item ) || ! $this->item_matches_scope( $item ) ) {
				continue;
			}

			++$counts['all'];
			$status = $this->get_effective_sync_status( $item );
			if ( isset( $counts[ $status ] ) ) {
				++$counts[ $status ];
			}
		}

		return $counts;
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

	private function read_request_int_param( string $key, int $default = 1 ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only list-table pagination parameter; value is unslashed and cast here.
		$value = isset( $_GET[ $key ] ) ? wp_unslash( $_GET[ $key ] ) : $default;

		return is_scalar( $value ) ? max( 1, (int) $value ) : $default;
	}

	public function get_pagenum(): int {
		return $this->read_request_int_param( $this->page_query_arg, 1 );
	}

	protected function pagination( $which ): void {
		$total_items = isset( $this->_pagination_args['total_items'] ) ? (int) $this->_pagination_args['total_items'] : 0;
		$total_pages = isset( $this->_pagination_args['total_pages'] ) ? (int) $this->_pagination_args['total_pages'] : 0;
		$current     = $this->get_pagenum();

		if ( $total_pages <= 1 ) {
			if ( 'top' === $which ) {
				printf(
					'<div class="tablenav-pages one-page"><span class="displaying-num">%s</span></div>',
					/* translators: %s: formatted number of items */
					esc_html( sprintf( _n( '%s item', '%s items', $total_items, 'smooth-cdn-connector' ), number_format_i18n( $total_items ) ) )
				);
			}

			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination URL builder for the current admin list table.
		$base_args = isset( $_GET ) && is_array( $_GET ) ? wp_unslash( $_GET ) : [];
		unset( $base_args[ $this->page_query_arg ] );

		$base_args['page'] = $this->page_slug;

		$build_page_url = function ( int $page ) use ( $base_args ): string {
			$args = [];

			foreach ( $base_args as $key => $value ) {
				if ( is_array( $value ) ) {
					continue;
				}

				$args[ sanitize_key( (string) $key ) ] = sanitize_text_field( (string) $value );
			}

			$args[ $this->page_query_arg ] = max( 1, $page );

			return add_query_arg( $args, admin_url( 'admin.php' ) );
		};

		$disable_first = $current <= 1 ? ' disabled' : '';
		$disable_last  = $current >= $total_pages ? ' disabled' : '';
		?>
		<div class="tablenav-pages">
			<?php /* translators: %s: formatted number of items */ ?>
			<span class="displaying-num"><?php echo esc_html( sprintf( _n( '%s item', '%s items', $total_items, 'smooth-cdn-connector' ), number_format_i18n( $total_items ) ) ); ?></span>
			<span class="pagination-links">
				<a class="first-page button<?php echo esc_attr( $disable_first ); ?>" href="<?php echo esc_url( $current <= 1 ? '#' : $build_page_url( 1 ) ); ?>"><span class="screen-reader-text"><?php esc_html_e( 'First page', 'smooth-cdn-connector' ); ?></span><span aria-hidden="true">&laquo;</span></a>
				<a class="prev-page button<?php echo esc_attr( $disable_first ); ?>" href="<?php echo esc_url( $current <= 1 ? '#' : $build_page_url( $current - 1 ) ); ?>"><span class="screen-reader-text"><?php esc_html_e( 'Previous page', 'smooth-cdn-connector' ); ?></span><span aria-hidden="true">&lsaquo;</span></a>
				<?php /* translators: 1: current page number, 2: total pages */ ?>
				<span class="paging-input"><?php echo esc_html( sprintf( __( '%1$d of %2$d', 'smooth-cdn-connector' ), $current, $total_pages ) ); ?></span>
				<a class="next-page button<?php echo esc_attr( $disable_last ); ?>" href="<?php echo esc_url( $current >= $total_pages ? '#' : $build_page_url( $current + 1 ) ); ?>"><span class="screen-reader-text"><?php esc_html_e( 'Next page', 'smooth-cdn-connector' ); ?></span><span aria-hidden="true">&rsaquo;</span></a>
				<a class="last-page button<?php echo esc_attr( $disable_last ); ?>" href="<?php echo esc_url( $current >= $total_pages ? '#' : $build_page_url( $total_pages ) ); ?>"><span class="screen-reader-text"><?php esc_html_e( 'Last page', 'smooth-cdn-connector' ); ?></span><span aria-hidden="true">&raquo;</span></a>
			</span>
		</div>
		<?php
	}

	public function get_search_box_id(): string {
		return $this->search_box_id;
	}

	public function get_search_query_arg(): string {
		return $this->search_query_arg;
	}

	public function get_prepared_item_count(): int {
		return count( $this->items );
	}

	public function get_selection_storage_key(): string {
		return $this->selection_storage_key;
	}

	public function get_asset_kind(): string {
		return $this->asset_kind;
	}

	public function get_scope_origin_key(): string {
		return $this->scope_origin_key;
	}

	public function get_scope_label(): string {
		return $this->scope_label;
	}

	public function get_all_item_ids(): array {
		$ids = [];

		foreach ( $this->all_items as $item ) {
			if ( ! $this->item_matches_scope( $item ) ) {
				continue;
			}

			$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
			if ( 0 !== $attachment_id ) {
				$ids[] = $attachment_id;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	public function get_filtered_item_ids(): array {
		$ids = [];

		foreach ( $this->filtered_items as $item ) {
			$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
			if ( 0 !== $attachment_id ) {
				$ids[] = $attachment_id;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	public function get_syncable_item_counts(): array {
		$total   = 0;
		$enabled = 0;

		foreach ( $this->all_items as $item ) {
			if ( ! $this->item_matches_scope( $item ) ) {
				continue;
			}

			++$total;

			if ( ! empty( $item['syncable'] ) ) {
				++$enabled;
			}
		}

		return [
			'total'   => $total,
			'enabled' => $enabled,
		];
	}
}
