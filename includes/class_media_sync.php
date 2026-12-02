<?php

namespace SmoothCDN\CDNConnector;

defined( 'ABSPATH' ) || exit;

class Media_Sync {
	public const CRON_HOOK = 'scdn_cdn_connector_sync_event';
	public const IMMEDIATE_SELECTED_SYNC_HOOK = 'scdn_cdn_connector_immediate_selected_sync_event';
	public const AUTO_SYNC_BATCH_HOOK = 'scdn_cdn_connector_auto_sync_batch_event';
	private const IMMEDIATE_SELECTED_SYNC_TRANSIENT_PREFIX = 'smoothcc_immediate_selected_sync_';
	private const ATTACHMENT_QUEUE_TRANSIENT_PREFIX = 'smoothcc_attachment_sync_queued_';
	private const ATTACHMENT_METADATA_SYNC_TRANSIENT_PREFIX = 'smoothcc_attachment_metadata_sync_';
	private const ATTACHMENT_METADATA_SYNC_DELAY = 5;
	private const AUTO_SYNC_STATE_TRANSIENT_KEY = 'smoothcc_auto_sync_state';
	private const AUTO_SYNC_BATCH_SIZE = 3;
	private const AUTO_SYNC_CODEBASE_BATCH_SIZE = 30;
	private const AUTO_SYNC_BATCH_BYTES = 100000000;
	private const AUTO_SYNC_BATCH_DELAY = 5;
	private const SYNC_LOCK_OPTION = 'smoothcc_sync_process_lock';
	private const SYNC_CANCELLED_TRANSIENT_PREFIX = 'smoothcc_sync_cancelled_';
	private const SYNC_LOCK_TTL = 5 * MINUTE_IN_SECONDS;
	private const ASSET_KIND_MEDIA_ITEM = 'media_item';
	private const ASSET_KIND_ENQUEUED_ASSET = 'enqueued_asset';
	private const AUTO_SYNC_RECURRENCES = [ 'hourly', 'daily', 'weekly' ];
	private const CDN_SYNC_CUTOFF_GRACE_SECONDS = 300;

	private Settings $settings;
	private Media_Repository $repository;
	private Smooth_CDN_Client $client;
	private bool $suspend_url_rewrite = false;

	public function __construct( Settings $settings, Media_Repository $repository, Smooth_CDN_Client $client ) {
		$this->settings   = $settings;
		$this->repository = $repository;
		$this->client     = $client;
	}

	public function hooks(): void {
		add_action( self::CRON_HOOK, [ $this, 'run_scheduled_sync' ] );
		add_action( self::IMMEDIATE_SELECTED_SYNC_HOOK, [ $this, 'run_immediate_selected_sync_event' ], 10, 1 );
		add_action( self::AUTO_SYNC_BATCH_HOOK, [ $this, 'run_scheduled_sync_batch' ], 10, 1 );
		add_action( 'add_attachment', [ $this, 'handle_attachment_upload' ] );
		add_filter( 'wp_generate_attachment_metadata', [ $this, 'handle_attachment_metadata_generated' ], 20, 2 );
		add_filter( 'wp_update_attachment_metadata', [ $this, 'handle_attachment_metadata_updated' ], 20, 2 );
		add_action( 'delete_attachment', [ $this, 'handle_attachment_delete' ] );
		add_action( 'wp_print_scripts', [ $this, 'capture_frontend_enqueued_scripts' ], 999 );
		add_action( 'wp_print_styles', [ $this, 'capture_frontend_enqueued_styles' ], 999 );
		add_filter( 'cron_schedules', [ $this, 'register_cron_schedules' ] );
		add_filter( 'wp_get_attachment_url', [ $this, 'filter_attachment_url' ], 20, 2 );
		add_filter( 'wp_get_attachment_image_src', [ $this, 'filter_attachment_image_src' ], 20, 4 );
		add_filter( 'wp_calculate_image_srcset', [ $this, 'filter_attachment_srcset' ], 20, 5 );
		add_filter( 'wp_prepare_attachment_for_js', [ $this, 'filter_admin_attachment_response' ], 20, 3 );
		add_filter( 'wp_get_attachment_image_attributes', [ $this, 'filter_attachment_image_attributes' ], 20, 3 );
		add_filter( 'media_row_actions', [ $this, 'filter_media_row_actions' ], 20, 3 );
		add_filter( 'render_block', [ $this, 'filter_rendered_block_content' ], 20, 2 );
		add_filter( 'render_block', [ $this, 'filter_rendered_block_content' ], 9999, 2 );
		add_filter( 'render_block_core/post-featured-image', [ $this, 'filter_rendered_content' ], 9999, 1 );
		add_filter( 'the_content', [ $this, 'filter_rendered_content' ], 20 );
		add_filter( 'wp_get_attachment_image', [ $this, 'filter_attachment_image_html' ], 20, 5 );
		add_filter( 'post_thumbnail_html', [ $this, 'filter_post_thumbnail_html' ], 20, 5 );
		add_filter( 'smooth_cdn_connector_rewrite_html', [ $this, 'filter_public_rewrite_html' ], 10, 1 );
		add_filter( 'script_loader_src', [ $this, 'filter_script_loader_src' ], 20, 2 );
		add_filter( 'style_loader_src', [ $this, 'filter_style_loader_src' ], 20, 2 );
	}

	public function clear_legacy_scheduled_sync(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	public function maybe_schedule_auto_sync(): void {
		if ( ! $this->can_run_auto_sync() ) {
			$this->clear_legacy_scheduled_sync();
			wp_clear_scheduled_hook( self::AUTO_SYNC_BATCH_HOOK );
			delete_transient( self::AUTO_SYNC_STATE_TRANSIENT_KEY );
			return;
		}

		$recurrence = $this->resolve_auto_sync_recurrence();
		$next       = wp_next_scheduled( self::CRON_HOOK );
		$reschedule = false;

		if ( false !== $next && function_exists( 'wp_get_scheduled_event' ) ) {
			$event = wp_get_scheduled_event( self::CRON_HOOK );
			if ( is_object( $event ) ) {
				$current_recurrence = isset( $event->schedule ) ? (string) $event->schedule : '';
				if ( '' === $current_recurrence || $current_recurrence !== $recurrence ) {
					$reschedule = true;
				}
			}
		}

		if ( $reschedule ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
			$next = false;
		}

		if ( false === $next ) {
			wp_schedule_event( time() + 300, $recurrence, self::CRON_HOOK );
		}
	}

	public function get_auto_sync_schedule_details(): array {
		$next           = wp_next_scheduled( self::CRON_HOOK );
		$last_timestamp = (int) $this->settings->get( 'last_auto_sync_timestamp', 0 );

		if ( $last_timestamp <= 0 ) {
			$last_sync = trim( (string) $this->settings->get( 'last_auto_sync', '' ) );
			if ( '' !== $last_sync ) {
				$parsed = strtotime( $last_sync );
				if ( false !== $parsed ) {
					$last_timestamp = (int) $parsed;
				}
			}
		}

		return [
			'enabled'                 => $this->can_run_auto_sync(),
			'recurrence'              => $this->resolve_auto_sync_recurrence(),
			'scheduled'               => false !== $next,
			'next_timestamp'          => false !== $next ? (int) $next : 0,
			'last_executed_timestamp' => $last_timestamp,
		];
	}

	public function clear_schedule(): void {
		$this->clear_legacy_scheduled_sync();
		wp_clear_scheduled_hook( self::IMMEDIATE_SELECTED_SYNC_HOOK );
		wp_clear_scheduled_hook( self::AUTO_SYNC_BATCH_HOOK );
		delete_transient( self::AUTO_SYNC_STATE_TRANSIENT_KEY );
	}

	public function capture_frontend_enqueued_scripts(): void {
		$this->refresh_enqueued_asset_index( 'scripts', false );
	}

	public function capture_frontend_enqueued_styles(): void {
		$this->refresh_enqueued_asset_index( 'styles', false );
	}

	public function run_scheduled_sync(): void {
		if ( ! $this->can_run_auto_sync() ) {
			delete_transient( self::AUTO_SYNC_STATE_TRANSIENT_KEY );
			return;
		}

		$this->mark_auto_sync_executed();

		$state = $this->get_auto_sync_state();
		if ( ! is_array( $state ) || empty( $state['remaining_ids'] ) ) {
			$state = $this->create_auto_sync_state();
		}

		if ( empty( $state['remaining_ids'] ) ) {
			delete_transient( self::AUTO_SYNC_STATE_TRANSIENT_KEY );
			return;
		}

		$this->process_auto_sync_batch( $state );
	}

	public function run_scheduled_sync_batch( $token ): void {
		if ( ! $this->can_run_auto_sync() ) {
			delete_transient( self::AUTO_SYNC_STATE_TRANSIENT_KEY );
			return;
		}

		$token = sanitize_key( (string) $token );
		$state = $this->get_auto_sync_state();
		if ( ! is_array( $state ) || $token !== sanitize_key( (string) ( $state['token'] ?? '' ) ) ) {
			return;
		}

		if ( empty( $state['remaining_ids'] ) ) {
			delete_transient( self::AUTO_SYNC_STATE_TRANSIENT_KEY );
			return;
		}

		$this->process_auto_sync_batch( $state );
	}

	public function filter_attachment_url( string $url, int $attachment_id ): string {
		if ( $this->suspend_url_rewrite || ! $this->should_rewrite_urls() || $attachment_id <= 0 ) {
			return $url;
		}

		$item = $this->repository->find( $attachment_id );
		if ( ! $this->is_rewriteable_asset_item( $item ) ) {
			return $url;
		}

		$public_url = $this->resolve_asset_public_url( $item );
		if ( '' === $public_url ) {
			return $url;
		}

		return $this->append_original_asset_query_args( $url, $public_url );
	}

	public function filter_attachment_srcset( array $sources, array $size_array, string $image_src, array $image_meta, int $attachment_id ): array {
		if ( $this->suspend_url_rewrite || ! $this->should_rewrite_urls() || $attachment_id <= 0 || empty( $sources ) ) {
			return $sources;
		}

		$item = $this->repository->find( $attachment_id );
		if ( ! $this->is_rewriteable_asset_item( $item ) ) {
			return $sources;
		}

		foreach ( $sources as $width => $source ) {
			if ( ! is_array( $source ) ) {
				continue;
			}

			$source_url = isset( $source['url'] ) ? trim( (string) $source['url'] ) : '';
			if ( '' === $source_url ) {
				continue;
			}

			$rewritten_url = $this->resolve_media_item_public_url_for_source_url( $item, $source_url );
			if ( '' === $rewritten_url ) {
				continue;
			}

			$sources[ $width ]['url'] = $this->append_original_asset_query_args( $source_url, $rewritten_url );
		}

		return $sources;
	}

	public function filter_attachment_image_src( $image, int $attachment_id, $size, bool $icon ) {
		if ( $attachment_id <= 0 ) {
			return $image;
		}

		if ( ! $this->settings->is_connected() ) {
			return $image;
		}

		$item = $this->repository->find( $attachment_id );
		if ( $this->is_admin_protected_media_item( $item ) ) {
			return [
				$this->get_lock_image_url(),
				is_array( $image ) ? (int) ( $image[1] ?? 48 ) : 48,
				is_array( $image ) ? (int) ( $image[2] ?? 48 ) : 48,
				false,
			];
		}

		if ( $icon || ! $this->should_rewrite_urls() || $this->suspend_url_rewrite || ! $this->is_rewriteable_asset_item( $item ) || ! wp_attachment_is_image( $attachment_id ) || ! is_array( $image ) || empty( $image[0] ) || ! is_string( $image[0] ) ) {
			return $image;
		}

		$rewritten_url = $this->resolve_media_item_public_url_for_source_url( $item, $image[0] );
		if ( '' === $rewritten_url ) {
			return $image;
		}

		$rewritten_url = $this->append_original_asset_query_args( $image[0], $rewritten_url );
		$image[0]     = is_admin() ? $this->maybe_append_admin_image_query_arg( $rewritten_url, $attachment_id ) : $rewritten_url;

		return $image;
	}

	public function filter_admin_attachment_response( array $response, \WP_Post $attachment, array $meta ): array {
		if ( ! is_admin() || empty( $attachment->ID ) ) {
			return $response;
		}

		if ( ! $this->settings->is_connected() ) {
			return $response;
		}

		$attachment_id = (int) $attachment->ID;
		$item          = $this->repository->find( $attachment_id );
		if ( ! $this->is_admin_protected_media_item( $item ) ) {
			if ( $this->should_rewrite_urls() && ! $this->suspend_url_rewrite && $this->is_rewriteable_asset_item( $item ) ) {
				if ( isset( $response['url'] ) && is_string( $response['url'] ) && '' !== trim( $response['url'] ) ) {
						$public_url = $this->resolve_media_item_public_url_for_source_url( $item, $response['url'] );
						if ( '' !== $public_url ) {
							$response['url'] = $this->maybe_append_admin_image_query_arg(
								$this->append_original_asset_query_args( $response['url'], $public_url ),
								$attachment_id
							);
						}
					}

				if ( wp_attachment_is_image( $attachment_id ) ) {
					if ( isset( $response['sizes'] ) && is_array( $response['sizes'] ) ) {
						foreach ( $response['sizes'] as $size_key => $size_data ) {
							if ( ! is_array( $size_data ) || empty( $size_data['url'] ) || ! is_string( $size_data['url'] ) ) {
								continue;
							}

							$public_url = $this->resolve_media_item_public_url_for_source_url( $item, $size_data['url'] );
							if ( '' === $public_url ) {
								continue;
							}

							$response['sizes'][ $size_key ]['url'] = $this->maybe_append_admin_image_query_arg(
								$this->append_original_asset_query_args( $size_data['url'], $public_url ),
								$attachment_id
							);
						}
					}

					if ( isset( $response['thumb'] ) && is_string( $response['thumb'] ) && '' !== trim( $response['thumb'] ) ) {
						$public_url = $this->resolve_media_item_public_url_for_source_url( $item, $response['thumb'] );
						if ( '' !== $public_url ) {
							$response['thumb'] = $this->maybe_append_admin_image_query_arg(
								$this->append_original_asset_query_args( $response['thumb'], $public_url ),
								$attachment_id
							);
						}
					}
				}
			}

			return $response;
		}

		$lock_url = $this->get_lock_image_url();

		if ( isset( $response['icon'] ) ) {
			$response['icon'] = $lock_url;
		}

		if ( isset( $response['url'] ) ) {
			$response['url'] = $lock_url;
		}

		if ( isset( $response['sizes'] ) && is_array( $response['sizes'] ) ) {
			foreach ( $response['sizes'] as $size_key => $size_data ) {
				if ( ! is_array( $size_data ) ) {
					continue;
				}

				$response['sizes'][ $size_key ]['url'] = $lock_url;
			}
		}

		if ( isset( $response['thumb'] ) ) {
			$response['thumb'] = $lock_url;
		}

		return $response;
	}

	public function filter_media_row_actions( array $actions, \WP_Post $post, bool $detached = false ): array {
		if ( ! is_admin() || 'attachment' !== $post->post_type ) {
			return $actions;
		}

		if ( ! $this->settings->is_connected() ) {
			return $actions;
		}

		$item = $this->repository->find( (int) $post->ID );
		if ( ! $this->is_rewriteable_asset_item( $item ) ) {
			return $actions;
		}

		$public_url = $this->resolve_asset_public_url( $item );
		if ( '' === $public_url ) {
			return $actions;
		}

		$url = $public_url;
		if ( $this->is_admin_protected_media_item( $item ) ) {
			$url = add_query_arg(
				[
					'action'        => 'smoothcc_open_protected_asset',
					'attachment_id' => (int) $post->ID,
					'asset_url'     => $public_url,
				],
				admin_url( 'admin-post.php' )
			);
			$url = wp_nonce_url( $url, 'smoothcc_open_protected_asset_action', 'smoothcc_nonce' );
		}

		$actions['download'] = sprintf(
			'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
			esc_url( $url ),
			esc_html__( 'Show file in CDN', 'smooth-cdn-connector' )
		);

		return $actions;
	}

	public function filter_attachment_image_attributes( array $attr, $attachment, $size ): array {
		if ( ! is_object( $attachment ) || empty( $attachment->ID ) ) {
			return $attr;
		}

		if ( ! $this->settings->is_connected() ) {
			return $attr;
		}

		$item = $this->repository->find( (int) $attachment->ID );

		if ( $this->is_admin_protected_media_item( $item ) ) {
			$attr['src'] = $this->get_lock_image_url();
			unset( $attr['srcset'], $attr['sizes'] );

			return $attr;
		}

		if ( is_admin() && ! wp_attachment_is_image( (int) $attachment->ID ) ) {
			return $attr;
		}

		if ( $this->suspend_url_rewrite || ! $this->should_rewrite_urls() ) {
			return $attr;
		}

		if ( ! $this->is_rewriteable_asset_item( $item ) ) {
			return $attr;
		}

		if ( ! empty( $attr['src'] ) && is_string( $attr['src'] ) ) {
			$rewritten_src = $this->resolve_media_item_public_url_for_source_url( $item, $attr['src'] );
			if ( '' !== $rewritten_src ) {
				$attr['src'] = $this->append_original_asset_query_args( $attr['src'], $rewritten_src );
			}
		}

		if ( ! empty( $attr['srcset'] ) && is_string( $attr['srcset'] ) ) {
			$attr['srcset'] = $this->rewrite_srcset_attribute_value( $attr['srcset'] );
		}

		return $attr;
	}

	public function filter_rendered_block_content( string $block_content, array $block ): string {
		if ( '' === $block_content || ! $this->should_rewrite_urls() ) {
			return $block_content;
		}

		return $this->rewrite_html_asset_urls( $block_content );
	}

	public function filter_rendered_content( string $content ): string {
		if ( '' === $content || ! $this->should_rewrite_urls() ) {
			return $content;
		}

		return $this->rewrite_html_asset_urls( $content );
	}

	public function filter_attachment_image_html( string $html, int $attachment_id, $size, bool $icon, $attr ): string {
		if ( '' === $html || $icon || $attachment_id <= 0 || ! $this->should_rewrite_urls() ) {
			return $html;
		}

		return $this->rewrite_html_asset_urls( $html );
	}

	public function filter_post_thumbnail_html( string $html, int $post_id, int $post_thumbnail_id, $size, $attr ): string {
		if ( '' === $html || $post_thumbnail_id <= 0 || ! $this->should_rewrite_urls() ) {
			return $html;
		}

		return $this->rewrite_html_asset_urls( $html );
	}

	public function filter_public_rewrite_html( string $html ): string {
		if ( '' === $html || ! $this->should_rewrite_urls() ) {
			return $html;
		}

		return $this->rewrite_html_asset_urls( $html );
	}

	public function filter_script_loader_src( string $src, string $handle ): string {
		return $this->filter_enqueued_asset_url( $src, $handle, 'script' );
	}

	public function filter_style_loader_src( string $src, string $handle ): string {
		return $this->filter_enqueued_asset_url( $src, $handle, 'style' );
	}

	public function register_cron_schedules( array $schedules ): array {
		if ( ! isset( $schedules['weekly'] ) ) {
			$schedules['weekly'] = [
				'interval' => 7 * DAY_IN_SECONDS,
				'display'  => __( 'Once Weekly', 'smooth-cdn-connector' ),
			];
		}

		return $schedules;
	}

	public function handle_attachment_upload( $attachment_id ): void {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 ) {
			return;
		}

		$this->refresh_media_index( [ $attachment_id ] );
		$item = $this->repository->find( $attachment_id );
		if ( ! is_array( $item ) || empty( $item['syncable'] ) ) {
			return;
		}

		if ( $this->should_wait_for_attachment_metadata_before_sync( $attachment_id ) ) {
			return;
		}

		$this->queue_immediate_selected_sync( [ $attachment_id ], 'attachment_upload' );
	}

	public function handle_attachment_metadata_generated( array $metadata, int $attachment_id ): array {
		return $this->handle_attachment_metadata_change( $metadata, $attachment_id );
	}

	public function handle_attachment_metadata_updated( array $metadata, int $attachment_id ): array {
		return $this->handle_attachment_metadata_change( $metadata, $attachment_id );
	}

	private function handle_attachment_metadata_change( array $metadata, int $attachment_id ): array {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 ) {
			return $metadata;
		}

		$this->refresh_media_index( [ $attachment_id ] );
		$item = $this->repository->find( $attachment_id );
		if ( ! is_array( $item ) || empty( $item['syncable'] ) ) {
			return $metadata;
		}

		$this->queue_debounced_attachment_metadata_sync( $attachment_id, $metadata );

		return $metadata;
	}

	private function should_wait_for_attachment_metadata_before_sync( int $attachment_id ): bool {
		if ( $attachment_id <= 0 || ! wp_attachment_is_image( $attachment_id ) ) {
			return false;
		}

		return 'image/svg+xml' !== strtolower( (string) get_post_mime_type( $attachment_id ) );
	}

	public function handle_attachment_delete( $attachment_id ): void {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 ) {
			return;
		}

		$item          = $this->repository->find( $attachment_id );
		$asset_targets = $this->repository->get_uploaded_asset_targets( [ $attachment_id ] );
		$should_delete_cdn_assets = is_array( $item )
			&& $this->settings->get_bool( 'delete_cdn_assets_with_media_items', false )
			&& ! empty( $asset_targets )
			&& (
				$this->is_uploaded_media_item_offloaded_locally( $item )
				|| 'uploaded' === $this->resolve_existing_sync_status( $item )
			);

		// Offloaded media items no longer exist locally, so deleting the attachment
		// must also remove their remote CDN copies to avoid orphaned assets.
		if ( $should_delete_cdn_assets ) {
			$this->client->delete_assets_bulk( $asset_targets );
		}

		$this->repository->remove( $attachment_id );
	}

	public function refresh_asset_indexes( array $attachment_ids = [], bool $prefer_filesystem_scan = false ): array {
		$items                    = [];
		$refresh_media            = empty( $attachment_ids );
		$refresh_enqueued         = empty( $attachment_ids );
		$refresh_codebase_by_scan = $prefer_filesystem_scan;

		foreach ( $attachment_ids as $attachment_id ) {
			$attachment_id = (int) $attachment_id;
			if ( $attachment_id > 0 ) {
				$refresh_media = true;
			} elseif ( $attachment_id < 0 ) {
				$refresh_enqueued         = true;
				$refresh_codebase_by_scan = true;
			}
		}

		if ( $refresh_media ) {
			$items = array_replace( $items, $this->refresh_media_index( $attachment_ids ) );
		}

		if ( $refresh_enqueued ) {
			$items = array_replace( $items, $this->refresh_enqueued_asset_index( '', $refresh_codebase_by_scan ) );
		}

		return $items;
	}

	public function refresh_media_index( array $attachment_ids = [] ): array {
		$query_args = [
			'post_type'              => 'attachment',
			'post_status'            => 'inherit',
			'posts_per_page'         => -1,
			'orderby'                => 'title',
			'order'                  => 'ASC',
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		];

		if ( ! empty( $attachment_ids ) ) {
			$query_args['post__in'] = array_values(
				array_filter(
					array_map( 'intval', $attachment_ids ),
					static function ( int $attachment_id ): bool {
						return $attachment_id > 0;
					}
				)
			);
		}

		$ids = get_posts( $query_args );
		if ( ! is_array( $ids ) ) {
			return [];
		}

		$entries = [];

		foreach ( $ids as $attachment_id ) {
			$attachment_id = (int) $attachment_id;
			if ( $attachment_id <= 0 ) {
				continue;
			}

			$attachment = get_post( $attachment_id );
			if ( ! $attachment instanceof \WP_Post ) {
				continue;
			}

			$relative_path = get_post_meta( $attachment_id, '_wp_attached_file', true );
			$relative_path = is_string( $relative_path ) ? trim( $relative_path ) : '';
			$file_path     = get_attached_file( $attachment_id );
			$file_path     = is_string( $file_path ) ? trim( $file_path ) : '';

			if ( '' === $relative_path || '' === $file_path ) {
				continue;
			}

			$existing   = $this->repository->find( $attachment_id );
			$source_url = $this->build_attachment_source_url_from_relative_path( $relative_path );
			$pathinfo   = pathinfo( $relative_path );
			$filename   = isset( $pathinfo['basename'] ) ? (string) $pathinfo['basename'] : '';
			$path       = $this->build_upload_directory_from_relative_path( $relative_path );

			if ( '' === $filename ) {
				continue;
			}

			$entries[ $attachment_id ] = [
				'asset_kind'      => self::ASSET_KIND_MEDIA_ITEM,
				'title'           => get_the_title( $attachment_id ),
				'mime_type'       => get_post_mime_type( $attachment_id ) ?: '',
				'relative_path'   => $relative_path,
				'local_file_path' => $file_path,
				'local_offloaded' => is_array( $existing ) && ! empty( $existing['local_offloaded'] ) && ! is_file( $file_path ),
				'upload_path'     => $path,
				'upload_filename' => $filename,
				'file_size'       => is_file( $file_path ) ? (int) filesize( $file_path ) : 0,
				'source_url'      => $source_url,
				'syncable'        => is_array( $existing ) && array_key_exists( 'syncable', $existing )
					? ! empty( $existing['syncable'] )
					: $this->get_default_syncable_for_asset( self::ASSET_KIND_MEDIA_ITEM ),
				'sync_status'     => $this->resolve_sync_status_for_file( $existing, $filename ),
			];

			if ( ! $this->client->is_supported_upload_file( $filename ) ) {
				$entries[ $attachment_id ] = array_merge(
					$entries[ $attachment_id ],
					$this->build_unsupported_sync_state( $filename )
				);
			}
		}

		if ( ! empty( $entries ) ) {
			$this->repository->upsert_bulk( $entries );
		}

		return $this->repository->find_by_ids( array_keys( $entries ) );
	}

	public function refresh_enqueued_asset_index( string $scope = '', bool $prefer_filesystem_scan = true ): array {
		$entries = [];
		$scope   = sanitize_key( $scope );
		$scan_filesystem = $prefer_filesystem_scan || is_admin() || wp_doing_cron();

		if ( $scan_filesystem ) {
			$entries = $this->collect_codebase_assets_from_filesystem( $scope );
		} else {
			if ( '' === $scope || 'scripts' === $scope ) {
				$scripts = function_exists( 'wp_scripts' ) ? wp_scripts() : null;
				$entries = array_replace( $entries, $this->collect_enqueued_assets_from_dependencies( $scripts, 'script' ) );
			}

			if ( '' === $scope || 'styles' === $scope ) {
				$styles  = function_exists( 'wp_styles' ) ? wp_styles() : null;
				$entries = array_replace( $entries, $this->collect_enqueued_assets_from_dependencies( $styles, 'style' ) );
			}
		}

		if ( $scan_filesystem ) {
			$this->repository->remove_missing_by_asset_kind(
				self::ASSET_KIND_ENQUEUED_ASSET,
				array_keys( $entries ),
				$this->normalize_enqueued_scope_for_cleanup( $scope )
			);
		}

		if ( empty( $entries ) ) {
			return [];
		}

		$this->repository->upsert_bulk( $entries );

		return $this->repository->find_by_ids( array_keys( $entries ) );
	}

	public function collect_syncable_media_ids(): array {
		$ids = [];

		foreach ( $this->repository->all() as $item ) {
			$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
			$asset_kind    = sanitize_key( (string) ( $item['asset_kind'] ?? self::ASSET_KIND_MEDIA_ITEM ) );

			if ( 0 === $attachment_id || empty( $item['syncable'] ) || ! in_array( $asset_kind, [ self::ASSET_KIND_MEDIA_ITEM, self::ASSET_KIND_ENQUEUED_ASSET ], true ) ) {
				continue;
			}

			if ( 'unsupported' === sanitize_key( (string) ( $item['sync_status'] ?? '' ) ) ) {
				continue;
			}

			$ids[ $attachment_id ] = true;
		}

		return array_keys( $ids );
	}

	public function sync_syncable_media_items( string $trigger = 'manual_sync' ): array {
		return $this->run_enabled_assets_sync( $trigger );
	}

	public function build_sync_plan_summary( array $attachment_ids = [], string $trigger = 'manual_sync' ): array {
		$summary = [
			'processed'        => 0,
			'synced'           => 0,
			'downloaded'       => 0,
			'failed'           => 0,
			'skipped'          => 0,
			'errors'           => [],
			'assets_to_upload' => [],
			'assets_to_download' => [],
			'assets_skipped'   => [],
			'last_sync_cutoff' => $this->resolve_sync_plan_last_sync_cutoff(),
			'trigger'          => sanitize_key( $trigger ),
		];

		if ( ! $this->settings->is_connected() ) {
			return $summary;
		}

		$this->refresh_asset_indexes( $attachment_ids );

		$local_items = empty( $attachment_ids )
			? $this->repository->all()
			: $this->repository->find_by_ids( $attachment_ids );
		$local_items = $this->filter_sync_plan_local_items( $local_items );

		$cdn_response = $this->client->get_project_assets();
		if ( empty( $cdn_response['success'] ) ) {
			$summary['failed'] = 1;
			$summary['errors'][] = trim( (string) ( $cdn_response['message'] ?? __( 'Could not fetch Smooth Bundle assets.', 'smooth-cdn-connector' ) ) );
			return $summary;
		}

		$cdn_assets     = $this->normalize_project_assets_payload( isset( $cdn_response['data'] ) && is_array( $cdn_response['data'] ) ? $cdn_response['data'] : [] );
		$cdn_assets_by_key = [];

		foreach ( $cdn_assets as $asset ) {
			if ( ! is_array( $asset ) || ! empty( $asset['parentAssetId'] ) || ! empty( $asset['parent_asset_id'] ) ) {
				continue;
			}

			$key = $this->build_cdn_asset_location_key( $asset );
			if ( '' === $key ) {
				continue;
			}

			if ( ! isset( $cdn_assets_by_key[ $key ] ) || $this->resolve_cdn_asset_updated_timestamp( $asset ) > $this->resolve_cdn_asset_updated_timestamp( $cdn_assets_by_key[ $key ] ) ) {
				$cdn_assets_by_key[ $key ] = $asset;
			}
		}

		$local_keys = [];
		foreach ( $local_items as $item ) {
			$item_keys = $this->build_local_item_location_keys( $item );
			if ( empty( $item_keys ) ) {
				continue;
			}

			foreach ( $item_keys as $item_key ) {
				$local_keys[ $item_key ] = true;
			}

			$matched_cdn_key = '';
			foreach ( $item_keys as $item_key ) {
				if ( isset( $cdn_assets_by_key[ $item_key ] ) ) {
					$matched_cdn_key = $item_key;
					break;
				}
			}

			$summary['processed']++;

			// A CDN match does not mean local offload is complete. Keep this item
			// in the execution queue without fabricating a new synced hash here.
			if ( $this->should_offload_media_item( $item ) && $this->has_local_media_files_to_offload( $item ) ) {
				$summary['assets_to_upload'][] = $this->build_sync_plan_local_row( $item, __( 'Local media files still need to be offloaded.', 'smooth-cdn-connector' ) );
				continue;
			}

			if ( '' === $matched_cdn_key ) {
				$summary['assets_to_upload'][] = $this->build_sync_plan_local_row( $item, __( 'Missing in Smooth Bundle.', 'smooth-cdn-connector' ) );
				continue;
			}

			$cdn_asset     = $cdn_assets_by_key[ $matched_cdn_key ];
			$cdn_is_newer  = $this->cdn_timestamp_is_after_cutoff( $this->resolve_cdn_asset_updated_timestamp( $cdn_asset ), (string) $summary['last_sync_cutoff'] );
			$local_is_newer = $this->timestamp_is_after_cutoff( $this->resolve_local_item_updated_timestamp( $item ), (string) $summary['last_sync_cutoff'] );

			if ( $cdn_is_newer ) {
				$this->mark_local_item_as_uploaded_from_cdn_match( $item, $cdn_asset );
				$summary['assets_skipped'][] = $this->build_sync_plan_combined_row( $item, $cdn_asset, __( 'Same path and filename exists in Smooth Bundle and was updated after last sync.', 'smooth-cdn-connector' ) );
				continue;
			}

			if ( $local_is_newer ) {
				$summary['assets_to_upload'][] = $this->build_sync_plan_local_row( $item, __( 'Local asset changed after last sync.', 'smooth-cdn-connector' ) );
				continue;
			}

			$this->mark_local_item_as_uploaded_from_cdn_match( $item, $cdn_asset );
			$summary['assets_skipped'][] = $this->build_sync_plan_combined_row( $item, $cdn_asset, __( 'Already present on both sides.', 'smooth-cdn-connector' ) );
		}

		foreach ( $cdn_assets_by_key as $key => $asset ) {
			if ( isset( $local_keys[ $key ] ) ) {
				continue;
			}

			$summary['processed']++;
			$cdn_is_newer = $this->cdn_timestamp_is_after_cutoff( $this->resolve_cdn_asset_updated_timestamp( $asset ), (string) $summary['last_sync_cutoff'] );
			if ( $cdn_is_newer ) {
				$summary['assets_to_download'][] = $this->build_sync_plan_cdn_row( $asset, __( 'Missing locally and updated in Smooth Bundle after last sync.', 'smooth-cdn-connector' ) );
				continue;
			}

			$summary['assets_skipped'][] = $this->build_sync_plan_cdn_row( $asset, __( 'Missing locally, but older than last sync.', 'smooth-cdn-connector' ) );
		}

		$summary['synced']     = count( $summary['assets_to_upload'] );
		$summary['downloaded'] = count( $summary['assets_to_download'] );
		$summary['skipped']    = count( $summary['assets_skipped'] );

		return $summary;
	}

	public function queue_immediate_selected_sync( array $attachment_ids, string $trigger = 'manual_selection_sync', int $delay = 5, bool $force_offload = false ): bool {
		$normalized_ids = array_values(
			array_filter(
				array_map( 'intval', $attachment_ids ),
				static function ( int $attachment_id ): bool {
					return 0 !== $attachment_id;
				}
			)
		);
		$normalized_ids = array_values( array_unique( $normalized_ids ) );

		if ( empty( $normalized_ids ) ) {
			return false;
		}

		$queued_ids = [];

		foreach ( $normalized_ids as $attachment_id ) {
			if ( $this->is_attachment_sync_queued( $attachment_id ) ) {
				continue;
			}

			$this->mark_attachment_sync_queued( $attachment_id );
			$queued_ids[] = $attachment_id;
		}

		if ( empty( $queued_ids ) ) {
			return false;
		}

		$token = sanitize_key( wp_generate_password( 32, false, false ) );
		if ( '' === $token ) {
			$token = md5( uniqid( 'smoothcc_immediate_selected_sync_', true ) );
		}

		set_transient(
			$this->immediate_selected_sync_transient_key( $token ),
			[
				'attachment_ids' => $queued_ids,
				'trigger'        => sanitize_key( $trigger ),
				'force_offload'  => $force_offload,
			],
			15 * MINUTE_IN_SECONDS
		);

		return (bool) wp_schedule_single_event( time() + max( 1, $delay ), self::IMMEDIATE_SELECTED_SYNC_HOOK, [ $token ] );
	}

	public function acquire_sync_lock( string $owner, string $source, int $ttl = self::SYNC_LOCK_TTL ): bool {
		$owner  = sanitize_key( $owner );
		$source = sanitize_key( $source );
		if ( '' === $owner ) {
			return false;
		}

		if ( $this->is_sync_owner_cancelled( $owner ) ) {
			return false;
		}

		$now  = time();
		$lock = get_option( self::SYNC_LOCK_OPTION, [] );
		if ( is_array( $lock ) ) {
			$expires_at = (int) ( $lock['expires_at'] ?? 0 );
			$lock_owner = sanitize_key( (string) ( $lock['owner'] ?? '' ) );
			if ( $expires_at > $now && $lock_owner !== $owner ) {
				return false;
			}

			if ( $expires_at <= $now ) {
				delete_option( self::SYNC_LOCK_OPTION );
			}
		}

		$payload = [
			'owner'      => $owner,
			'source'     => '' !== $source ? $source : 'sync',
			'started_at' => $now,
			'expires_at' => $now + max( MINUTE_IN_SECONDS, $ttl ),
		];

		if ( add_option( self::SYNC_LOCK_OPTION, $payload, '', 'no' ) ) {
			return true;
		}

		$lock = $this->get_active_sync_lock( false );
		if ( is_array( $lock ) && $owner === sanitize_key( (string) ( $lock['owner'] ?? '' ) ) ) {
			update_option( self::SYNC_LOCK_OPTION, array_merge( $lock, $payload ), false );
			return true;
		}

		return false;
	}

	public function refresh_sync_lock( string $owner, int $ttl = self::SYNC_LOCK_TTL ): bool {
		$owner = sanitize_key( $owner );
		if ( '' === $owner ) {
			return false;
		}

		if ( $this->is_sync_owner_cancelled( $owner ) ) {
			return false;
		}

		$lock = $this->get_active_sync_lock();
		if ( ! is_array( $lock ) || $owner !== sanitize_key( (string) ( $lock['owner'] ?? '' ) ) ) {
			return false;
		}

		$lock['expires_at'] = time() + max( MINUTE_IN_SECONDS, $ttl );
		update_option( self::SYNC_LOCK_OPTION, $lock, false );

		return true;
	}

	public function cancel_active_sync_processes( array $attachment_ids = [] ): void {
		$lock = $this->get_active_sync_lock();
		if ( is_array( $lock ) ) {
			$owner = sanitize_key( (string) ( $lock['owner'] ?? '' ) );
			if ( '' !== $owner ) {
				set_transient( $this->sync_cancelled_transient_key( $owner ), 1, self::SYNC_LOCK_TTL );
				$this->release_sync_lock( $owner );
			}
		}

		wp_clear_scheduled_hook( self::IMMEDIATE_SELECTED_SYNC_HOOK );
		wp_clear_scheduled_hook( self::AUTO_SYNC_BATCH_HOOK );
		delete_transient( self::AUTO_SYNC_STATE_TRANSIENT_KEY );
		$this->clear_queued_attachment_syncs( $attachment_ids );
	}

	public function is_sync_owner_cancelled( string $owner ): bool {
		$owner = sanitize_key( $owner );
		if ( '' === $owner ) {
			return false;
		}

		return false !== get_transient( $this->sync_cancelled_transient_key( $owner ) );
	}

	public function clear_queued_attachment_syncs( array $attachment_ids ): void {
		foreach ( array_unique( array_map( 'intval', $attachment_ids ) ) as $attachment_id ) {
			if ( $attachment_id > 0 ) {
				$this->clear_attachment_sync_queued( $attachment_id );
			}
		}
	}

	public function release_sync_lock( string $owner ): void {
		$owner = sanitize_key( $owner );
		if ( '' === $owner ) {
			return;
		}

		$lock = get_option( self::SYNC_LOCK_OPTION, [] );
		if ( ! is_array( $lock ) || $owner !== sanitize_key( (string) ( $lock['owner'] ?? '' ) ) ) {
			return;
		}

		delete_option( self::SYNC_LOCK_OPTION );
	}

	public function get_active_sync_lock( bool $drop_expired = true ): ?array {
		$lock = get_option( self::SYNC_LOCK_OPTION, [] );
		if ( ! is_array( $lock ) || empty( $lock['owner'] ) ) {
			return null;
		}

		if ( (int) ( $lock['expires_at'] ?? 0 ) <= time() ) {
			if ( $drop_expired ) {
				delete_option( self::SYNC_LOCK_OPTION );
			}

			return null;
		}

		return $lock;
	}

	public function run_immediate_selected_sync_event( $token ): void {
		$token = sanitize_key( (string) $token );
		if ( '' === $token ) {
			return;
		}

		$payload = get_transient( $this->immediate_selected_sync_transient_key( $token ) );
		delete_transient( $this->immediate_selected_sync_transient_key( $token ) );

		if ( ! is_array( $payload ) ) {
			return;
		}

		$attachment_ids = isset( $payload['attachment_ids'] ) && is_array( $payload['attachment_ids'] ) ? $payload['attachment_ids'] : [];
		$trigger        = isset( $payload['trigger'] ) && is_string( $payload['trigger'] ) ? $payload['trigger'] : 'manual_selection_sync';
		$metadata_sync  = ! empty( $payload['metadata_sync'] );
		$lock_owner     = 'immediate_' . $token;

		if ( ! $this->acquire_sync_lock( $lock_owner, $trigger ) ) {
			set_transient( $this->immediate_selected_sync_transient_key( $token ), $payload, 15 * MINUTE_IN_SECONDS );
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::IMMEDIATE_SELECTED_SYNC_HOOK, [ $token ] );
			return;
		}

		$pending_ids = [];
		try {
			$summary = $this->sync_selected_media_items( $attachment_ids, $trigger, ! empty( $payload['force_offload'] ) );
			if ( ! $this->is_sync_owner_cancelled( $lock_owner ) ) {
				$pending_ids = array_values( array_intersect( $attachment_ids, $summary['pending_ids'] ?? [] ) );
			}
			if ( ! empty( $pending_ids ) ) {
				$payload['attachment_ids'] = $pending_ids;
				set_transient( $this->immediate_selected_sync_transient_key( $token ), $payload, 15 * MINUTE_IN_SECONDS );
				foreach ( $pending_ids as $attachment_id ) {
					$this->mark_attachment_sync_queued( (int) $attachment_id );
				}
				if ( ! wp_schedule_single_event( time() + self::AUTO_SYNC_BATCH_DELAY, self::IMMEDIATE_SELECTED_SYNC_HOOK, [ $token ] ) ) {
					delete_transient( $this->immediate_selected_sync_transient_key( $token ) );
					foreach ( $pending_ids as $attachment_id ) {
						$this->repository->upsert( (int) $attachment_id, [
							'sync_status' => 'upload_failed',
							'last_error'  => __( 'Could not schedule the next upload part. Run sync again to resume.', 'smooth-cdn-connector' ),
						] );
					}
					$pending_ids = [];
				}
			}
		} finally {
			$this->release_sync_lock( $lock_owner );
			foreach ( $attachment_ids as $attachment_id ) {
				if ( in_array( $attachment_id, $pending_ids, true ) ) {
					continue;
				}
				$this->clear_attachment_sync_queued( (int) $attachment_id );
				if ( $metadata_sync ) {
					delete_transient( $this->attachment_metadata_sync_transient_key( (int) $attachment_id ) );
				}
			}
		}
	}

	public function sync_selected_media_items( array $attachment_ids, string $trigger = 'manual_sync', bool $force_offload = false ): array {
		$summary = [
			'processed'   => 0,
			'synced'      => 0,
			'failed'      => 0,
			'skipped'     => 0,
			'errors'      => [],
			'pending_ids' => [],
		];

		if ( ! $this->settings->is_connected() ) {
			return $summary;
		}

		$active_lock = $this->get_active_sync_lock( false );
		$sync_owner  = is_array( $active_lock ) ? sanitize_key( (string) ( $active_lock['owner'] ?? '' ) ) : '';
		if ( '' !== $sync_owner && $this->is_sync_owner_cancelled( $sync_owner ) ) {
			$summary['skipped'] = count( $attachment_ids );
			return $summary;
		}

		$attachment_ids = array_values(
			array_filter(
				array_map( 'intval', $attachment_ids ),
				static function ( int $attachment_id ): bool {
					return 0 !== $attachment_id;
				}
			)
		);

		if ( empty( $attachment_ids ) ) {
			return $summary;
		}

		$this->refresh_asset_indexes( $attachment_ids );
		$items                = $this->repository->find_by_ids( $attachment_ids );
		$assets_to_sync       = [];
		$assets_by_attachment = [];

		foreach ( $items as $item ) {
			if ( '' !== $sync_owner && $this->is_sync_owner_cancelled( $sync_owner ) ) {
				$summary['skipped'] += count( $items ) - (int) $summary['processed'];
				return $summary;
			}

			$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
			$asset_kind    = sanitize_key( (string) ( $item['asset_kind'] ?? self::ASSET_KIND_MEDIA_ITEM ) );
			if ( 0 === $attachment_id || ! in_array( $asset_kind, [ self::ASSET_KIND_MEDIA_ITEM, self::ASSET_KIND_ENQUEUED_ASSET ], true ) ) {
				continue;
			}

			++$summary['processed'];

			if ( empty( $item['syncable'] ) ) {
				++$summary['skipped'];
				continue;
			}

			$upload_filename = trim( (string) ( $item['upload_filename'] ?? '' ) );
			if ( '' !== $upload_filename && ! $this->client->is_supported_upload_file( $upload_filename ) ) {
				++$summary['skipped'];
				$summary['errors'][ $attachment_id ] = $this->client->build_unsupported_file_type_message( $upload_filename );
				$this->repository->upsert(
					$attachment_id,
					$this->build_unsupported_sync_state( $upload_filename )
				);
				continue;
			}

			if (
				$this->is_uploaded_media_item_offloaded_locally( $item )
				|| $this->is_protected_media_item_offloaded_locally( $item )
			) {
				$this->repository->upsert(
					$attachment_id,
					[
						'local_offloaded' => true,
						'last_error'      => '',
					]
				);
				++$summary['skipped'];
				continue;
			}

			$attachment_assets = $this->build_sync_assets_for_item( $item );
			if ( empty( $attachment_assets ) ) {
				if ( $this->is_missing_local_media_item_already_uploaded( $item ) ) {
					$this->repository->upsert(
						$attachment_id,
						[
							'sync_status'     => ! empty( $item['syncable'] ) ? 'uploaded' : 'not_selected',
							'local_offloaded' => true,
							'file_size'       => 0,
							'last_error'      => '',
						]
					);
					++$summary['skipped'];
					continue;
				}

				++$summary['failed'];
				$summary['errors'][ $attachment_id ] = __( 'Local asset file is missing.', 'smooth-cdn-connector' );
				$this->repository->upsert(
					$attachment_id,
					[
						'sync_status' => 'upload_failed',
						'last_error'  => $summary['errors'][ $attachment_id ],
					]
				);
				continue;
			}

			$bundle_hash = $this->build_sync_asset_bundle_hash( $attachment_assets );

			if (
				'uploaded' === $this->resolve_existing_sync_status( $item )
				&& '' !== $bundle_hash
				&& $bundle_hash === (string) ( $item['last_synced_hash'] ?? '' )
			) {
					if (
						$this->should_offload_media_item( $item, $force_offload )
						&& ! $this->is_uploaded_media_item_offloaded_locally( $item )
					) {
						$offload_result = $this->offload_media_item_after_success( $item, $attachment_assets, $force_offload );

					if ( empty( $offload_result['success'] ) ) {
						++$summary['failed'];
						$summary['errors'][ $attachment_id ] = (string) ( $offload_result['message'] ?? __( 'Asset uploaded but local offload failed.', 'smooth-cdn-connector' ) );
						$offload_details = trim( (string) ( $offload_result['details'] ?? '' ) );
						if ( '' !== $offload_details ) {
							$summary['errors'][ $attachment_id ] .= ' | ' . $offload_details;
						}
						$this->repository->upsert(
							$attachment_id,
							[
								'sync_status' => 'upload_failed',
								'last_error'  => $summary['errors'][ $attachment_id ],
							]
						);
						continue;
					}

					$this->repository->upsert(
						$attachment_id,
						[
							'local_offloaded' => ! empty( $offload_result['offloaded'] ),
							'file_size'       => ! empty( $offload_result['offloaded'] ) ? 0 : (int) ( $item['file_size'] ?? 0 ),
							'last_error'      => '',
						]
					);
				}

				++$summary['skipped'];
				continue;
			}

			$assets_by_attachment[ $attachment_id ] = [
				'item'   => $item,
				'assets' => $attachment_assets,
				'hash'   => $bundle_hash,
			];

			$assets_to_sync = array_merge( $assets_to_sync, $attachment_assets );
		}

		if ( empty( $assets_to_sync ) ) {
			return $summary;
		}

		if ( '' !== $sync_owner && $this->is_sync_owner_cancelled( $sync_owner ) ) {
			$summary['skipped'] += count( $assets_by_attachment );
			return $summary;
		}

		$upload  = $this->client->upload_media_assets_bulk( $assets_to_sync );
		$results = isset( $upload['results'] ) && is_array( $upload['results'] ) ? $upload['results'] : [];

		foreach ( $assets_by_attachment as $attachment_id => $attachment_context ) {
			$attachment_assets = isset( $attachment_context['assets'] ) && is_array( $attachment_context['assets'] ) ? $attachment_context['assets'] : [];
			if ( empty( $attachment_assets ) ) {
				continue;
			}

			$all_success        = true;
			$error_messages     = [];
			$uploaded_targets   = [];
			$successful_assets  = 0;
			$failed_assets      = 0;
			$pending_assets     = 0;
			$primary_asset_id = '';
			$primary_public_url = '';

			foreach ( $attachment_assets as $asset ) {
				$asset_key = isset( $asset['id'] ) ? (string) $asset['id'] : '';
				$result    = isset( $results[ $asset_key ] ) && is_array( $results[ $asset_key ] ) ? $results[ $asset_key ] : [];

				if ( ! empty( $result['success'] ) ) {
					$path      = trim( (string) ( $asset['path'] ?? '' ) );
					$filename  = trim( (string) ( $asset['filename'] ?? '' ) );
					$parent_asset_key = trim( (string) ( $asset['parent_asset_key'] ?? '' ) );
					$target_asset_id  = (string) ( $result['data']['asset_id'] ?? '' );
					$target_parent_asset_id = '';
					$public_url = trim( (string) ( $result['data']['public_url'] ?? '' ) );

					if ( '' === $public_url ) {
						$public_url = $this->client->build_public_asset_url( $path, $filename );
					}

					if ( '' !== $parent_asset_key && isset( $results[ $parent_asset_key ]['data']['asset_id'] ) ) {
						$target_parent_asset_id = (string) $results[ $parent_asset_key ]['data']['asset_id'];
					}

					if ( '' !== $filename ) {
						$uploaded_targets[ $path . '|' . $filename ] = [
							'path'            => $path,
							'filename'        => $filename,
							'asset_id'        => $target_asset_id,
							'parent_asset_id' => $target_parent_asset_id,
						];
					}

					if ( '' === $primary_public_url || 'original' === (string) ( $asset['variant_key'] ?? '' ) ) {
						$primary_public_url = $public_url;
						$primary_asset_id   = (string) ( $result['data']['asset_id'] ?? '' );
					}

					++$successful_assets;

					continue;
				}

				$all_success = false;
				if ( ! empty( $result['pending'] ) ) {
					++$pending_assets;
					continue;
				}
				++$failed_assets;
				$error_message = (string) ( $result['message'] ?? __( 'Could not upload asset to Smooth Bundle.', 'smooth-cdn-connector' ) );
				$error_details = trim( (string) ( $result['details'] ?? '' ) );
				if ( '' !== $error_details ) {
					$error_message .= ' | ' . $error_details;
				}
				$error_messages[] = $error_message;
			}

			if ( $pending_assets > 0 && 0 === $failed_assets ) {
				$summary['pending_ids'][] = $attachment_id;
				--$summary['processed'];
				$this->repository->upsert(
					$attachment_id,
					[
						'sync_status'      => 'pending',
						'last_synced_hash' => '',
						'last_error'       => '',
					]
				);
				continue;
			}

			if ( $all_success ) {
				$summary['synced'] += max( 0, $successful_assets );

					$offload_result = $this->offload_media_item_after_success(
						isset( $attachment_context['item'] ) && is_array( $attachment_context['item'] )
							? $attachment_context['item']
							: [],
						$attachment_assets,
						$force_offload
					);
				if ( empty( $offload_result['success'] ) ) {
					++$summary['failed'];
					$summary['errors'][ $attachment_id ] = (string) ( $offload_result['message'] ?? __( 'Asset uploaded but local offload failed.', 'smooth-cdn-connector' ) );
					$offload_details = trim( (string) ( $offload_result['details'] ?? '' ) );
					if ( '' !== $offload_details ) {
						$summary['errors'][ $attachment_id ] .= ' | ' . $offload_details;
					}
					$this->repository->upsert(
						$attachment_id,
						[
							'sync_status'      => 'upload_failed',
							'asset_id'         => $primary_asset_id,
							'public_url'       => $primary_public_url,
							'uploaded_targets' => array_values( $uploaded_targets ),
							'last_synced_hash' => '',
							'last_error'       => $summary['errors'][ $attachment_id ],
						]
					);
					continue;
				}

				$this->repository->upsert(
					$attachment_id,
					[
						'sync_status'      => 'uploaded',
						'asset_id'         => $primary_asset_id,
						'local_offloaded'  => ! empty( $offload_result['offloaded'] ),
						'public_url'       => $primary_public_url,
						'uploaded_targets' => array_values( $uploaded_targets ),
						'last_synced_at'   => current_time( 'mysql' ),
						'file_size'        => ! empty( $offload_result['offloaded'] ) ? 0 : (int) ( $attachment_context['item']['file_size'] ?? 0 ),
						'last_synced_hash' => (string) ( $attachment_context['hash'] ?? '' ),
						'last_error'       => '',
					]
				);
				continue;
			}

			if ( '' !== $primary_asset_id ) {
				$summary['synced'] += max( 0, $successful_assets );
				$error_message = ! empty( $error_messages )
					? implode( ' | ', array_values( array_unique( $error_messages ) ) )
					: __( 'Some generated variants could not be uploaded to Smooth Bundle.', 'smooth-cdn-connector' );
				$summary['errors'][ $attachment_id ] = $error_message;
				$this->repository->upsert(
					$attachment_id,
					[
						'sync_status'      => 'uploaded',
						'asset_id'         => $primary_asset_id,
						'local_offloaded'  => false,
						'public_url'       => $primary_public_url,
						'uploaded_targets' => array_values( $uploaded_targets ),
						'last_synced_at'   => current_time( 'mysql' ),
						'file_size'        => (int) ( $attachment_context['item']['file_size'] ?? 0 ),
						'last_synced_hash' => (string) ( $attachment_context['hash'] ?? '' ),
						'last_error'       => $error_message,
					]
				);
				continue;
			}

			$summary['synced'] += max( 0, $successful_assets );
			$summary['failed'] += max( 1, $failed_assets );
			$summary['errors'][ $attachment_id ] = ! empty( $error_messages )
				? implode( ' | ', array_values( array_unique( $error_messages ) ) )
				: __( 'Could not upload asset to Smooth Bundle.', 'smooth-cdn-connector' );
			$this->repository->upsert(
				$attachment_id,
				[
					'sync_status'      => 'upload_failed',
					'asset_id'         => $primary_asset_id,
					'public_url'       => $primary_public_url,
					'uploaded_targets' => array_values( $uploaded_targets ),
					'last_synced_hash' => '',
					'last_error'       => $summary['errors'][ $attachment_id ],
				]
			);
		}

		if ( $summary['synced'] > 0 ) {
			$sync_timestamp = time();
			$this->settings->update(
				[
					'last_sync'           => wp_date( 'Y-m-d H:i:s', $sync_timestamp ),
					'last_sync_timestamp' => $sync_timestamp,
				]
			);
		}

		return $summary;
	}

	public function get_wordpress_image_variants(): array {
		if ( function_exists( 'wp_get_registered_image_subsizes' ) ) {
			$sizes = wp_get_registered_image_subsizes();
		} else {
			$sizes = [];
			foreach ( get_intermediate_image_sizes() as $size_name ) {
				$size_name = sanitize_key( (string) $size_name );
				if ( '' === $size_name ) {
					continue;
				}

				$sizes[ $size_name ] = [
					'width'  => (int) get_option( $size_name . '_size_w' ),
					'height' => (int) get_option( $size_name . '_size_h' ),
					'crop'   => (bool) get_option( $size_name . '_crop' ),
				];
			}
		}

		$variants = [];
		foreach ( $sizes as $size_name => $size ) {
			if ( ! is_array( $size ) ) {
				continue;
			}

			$variant_name = sanitize_key( (string) $size_name );
			$width        = max( 0, (int) ( $size['width'] ?? 0 ) );
			if ( '' === $variant_name || $width < 1 ) {
				continue;
			}

			$variants[ $variant_name ] = $width;
		}

		return $variants;
	}

	public function upload_generated_image_variants_for_restored_attachment( int $attachment_id, string $parent_asset_id, array $item = [] ): array {
		$parent_asset_id = trim( $parent_asset_id );
		if ( $attachment_id <= 0 || '' === $parent_asset_id || ! wp_attachment_is_image( $attachment_id ) ) {
			return [
				'success'          => true,
				'uploaded_targets' => [],
				'errors'           => [],
			];
		}

		if ( empty( $item ) ) {
			$item = $this->repository->find( $attachment_id );
			$item = is_array( $item ) ? $item : [];
		}

		$assets         = $this->build_media_attachment_assets( $attachment_id, $item );
		$variant_assets = [];
		foreach ( $assets as $asset ) {
			if ( ! is_array( $asset ) || ! empty( $asset['is_original'] ) ) {
				continue;
			}

			$variant_key = trim( (string) ( $asset['variant_key'] ?? '' ) );
			if ( 0 !== strpos( $variant_key, 'size:' ) ) {
				continue;
			}

			$asset['parent_asset_id'] = $parent_asset_id;
			$variant_assets[]         = $asset;
		}
		$variant_assets = $this->dedupe_sync_assets_by_location( $variant_assets );

		if ( empty( $variant_assets ) ) {
			return [
				'success'          => true,
				'uploaded_targets' => [],
				'errors'           => [],
			];
		}

		$upload  = $this->client->upload_media_asset_variants_bulk( $variant_assets );
		$results = isset( $upload['results'] ) && is_array( $upload['results'] ) ? $upload['results'] : [];
		$targets = [];
		$errors  = [];

		foreach ( $variant_assets as $asset ) {
			$asset_key = trim( (string) ( $asset['id'] ?? '' ) );
			$result    = isset( $results[ $asset_key ] ) && is_array( $results[ $asset_key ] ) ? $results[ $asset_key ] : [];

			if ( empty( $result['success'] ) ) {
				$message = trim( (string) ( $result['message'] ?? __( 'Could not upload generated image variant to Smooth Bundle.', 'smooth-cdn-connector' ) ) );
				$details = trim( (string) ( $result['details'] ?? '' ) );
				if ( '' !== $details ) {
					$message .= ' | ' . $details;
				}
				if ( '' !== $message ) {
					$errors[] = $message;
				}
				continue;
			}

			$filename = trim( (string) ( $asset['filename'] ?? '' ) );
			if ( '' === $filename ) {
				continue;
			}

			$targets[] = [
				'path'            => $this->normalize_cdn_asset_directory_path( (string) ( $asset['path'] ?? '' ) ),
				'filename'        => $filename,
				'asset_id'        => sanitize_text_field( (string) ( $result['data']['asset_id'] ?? '' ) ),
				'parent_asset_id' => sanitize_text_field( $parent_asset_id ),
			];
		}

		return [
			'success'          => empty( $errors ),
			'uploaded_targets' => $targets,
			'errors'           => array_values( array_unique( $errors ) ),
		];
	}

	private function filter_sync_plan_local_items( array $items ): array {
		$filtered = [];

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || empty( $item['syncable'] ) ) {
				continue;
			}

			$asset_kind = sanitize_key( (string) ( $item['asset_kind'] ?? self::ASSET_KIND_MEDIA_ITEM ) );
			if ( ! in_array( $asset_kind, [ self::ASSET_KIND_MEDIA_ITEM, self::ASSET_KIND_ENQUEUED_ASSET ], true ) ) {
				continue;
			}

			if ( 'unsupported' === sanitize_key( (string) ( $item['sync_status'] ?? '' ) ) ) {
				continue;
			}

			if ( empty( $this->build_local_item_location_keys( $item ) ) ) {
				continue;
			}

			$filtered[] = $item;
		}

		return $filtered;
	}

	private function mark_local_item_as_uploaded_from_cdn_match( array $item, array $cdn_asset ): void {
		$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
		if ( 0 === $attachment_id ) {
			return;
		}

		$asset_id = $this->extract_cdn_asset_id( $cdn_asset );
		$filename = $this->extract_cdn_asset_filename( $cdn_asset );
		$path     = $this->normalize_cdn_asset_directory_path( $this->extract_cdn_asset_path( $cdn_asset ) );
		if ( '' === $asset_id || '' === $filename ) {
			return;
		}

		$bundle_hash = trim( (string) ( $item['last_synced_hash'] ?? '' ) );
		if ( '' === $bundle_hash ) {
			$assets = $this->build_sync_assets_for_item( $item );
			if ( ! empty( $assets ) ) {
				$bundle_hash = $this->build_sync_asset_bundle_hash( $assets );
			}
		}

		$this->repository->upsert(
			$attachment_id,
			[
				'sync_status'      => 'uploaded',
				'asset_id'         => $asset_id,
				'public_url'       => $this->client->build_public_asset_url( $path, $filename ),
				'uploaded_targets' => [
					[
						'path'      => $path,
						'filename'  => $filename,
						'asset_id'  => $asset_id,
					],
				],
				'last_synced_at'   => current_time( 'mysql' ),
				'last_synced_hash' => $bundle_hash,
				'last_error'       => '',
			]
		);
	}

	private function resolve_sync_plan_last_sync_cutoff(): string {
		if ( $this->repository->count_uploaded_assets() <= 0 ) {
			return '';
		}

		$timestamp = (int) $this->settings->get( 'last_sync_timestamp', 0 );
		if ( $timestamp > 0 ) {
			return (string) $timestamp;
		}

		return trim( (string) $this->settings->get( 'last_sync', '' ) );
	}

	private function normalize_project_assets_payload( array $payload ): array {
		if ( isset( $payload['data'] ) && is_array( $payload['data'] ) ) {
			return $this->normalize_project_assets_payload( $payload['data'] );
		}

		foreach ( [ 'assets', 'items', 'results', 'rows' ] as $key ) {
			if ( isset( $payload[ $key ] ) && is_array( $payload[ $key ] ) ) {
				return $this->normalize_project_assets_payload( $payload[ $key ] );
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

	private function build_local_item_location_key( array $item ): string {
		$path     = trim( (string) ( $item['upload_path'] ?? '' ), " \t\n\r\0\x0B/" );
		$filename = trim( (string) ( $item['upload_filename'] ?? '' ) );

		if ( '' === $filename ) {
			$relative_path = wp_normalize_path( trim( (string) ( $item['relative_path'] ?? '' ) ) );
			$filename      = wp_basename( $relative_path );
			$path          = trim( dirname( $relative_path ), './' );
		}

		if ( $this->is_scaled_image_filename( $filename ) ) {
			$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
			$metadata      = $attachment_id > 0 ? wp_get_attachment_metadata( $attachment_id ) : [];
			$source_filename = is_array( $metadata ) ? trim( (string) ( $metadata['original_image'] ?? '' ) ) : '';
			if ( '' === $source_filename || $this->is_scaled_image_filename( $source_filename ) ) {
				return '';
			}

			$filename = $source_filename;
		}

		return $this->build_location_key( $path, $filename );
	}

	private function build_local_item_location_keys( array $item ): array {
		$keys        = [];
		$primary_key = $this->build_local_item_location_key( $item );

		if ( '' !== $primary_key ) {
			$keys[] = $primary_key;
		}

		$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
		if ( $attachment_id > 0 ) {
			$source_key = trim( (string) get_post_meta( $attachment_id, '_smoothbundle_cdn_asset_source_key', true ) );
			if ( '' !== $source_key ) {
				$source_path = dirname( $source_key );
				$keys[]      = $this->build_location_key( '.' === $source_path ? '' : $source_path, wp_basename( $source_key ) );
			}
		}

		$uploaded_targets = isset( $item['uploaded_targets'] ) && is_array( $item['uploaded_targets'] ) ? $item['uploaded_targets'] : [];
		foreach ( $uploaded_targets as $target ) {
			if ( ! is_array( $target ) ) {
				continue;
			}

			$key = $this->build_location_key(
				trim( (string) ( $target['path'] ?? '' ), " \t\n\r\0\x0B/" ),
				trim( (string) ( $target['filename'] ?? '' ) )
			);

			if ( '' !== $key && ! $this->is_scaled_image_filename( (string) ( $target['filename'] ?? '' ) ) ) {
				$keys[] = $key;
			}
		}

		return array_values( array_unique( $keys ) );
	}

	private function build_cdn_asset_location_key( array $asset ): string {
		$path     = $this->extract_cdn_asset_path( $asset );
		$filename = $this->extract_cdn_asset_filename( $asset );

		return $this->build_location_key( $path, $filename );
	}

	private function extract_cdn_asset_id( array $asset ): string {
		foreach ( [ 'id', '_id', 'asset_id', 'assetId', 'uuid' ] as $key ) {
			if ( ! is_scalar( $asset[ $key ] ?? null ) ) {
				continue;
			}

			$value = trim( (string) $asset[ $key ] );
			if ( '' !== $value ) {
				return sanitize_text_field( $value );
			}
		}

		return '';
	}

	private function build_location_key( string $path, string $filename ): string {
		$filename = strtolower( trim( $filename ) );
		$path     = strtolower( trim( wp_normalize_path( $path ), " \t\n\r\0\x0B/" ) );

		if ( '' === $filename ) {
			return '';
		}

		return '' === $path ? $filename : $path . '/' . $filename;
	}

	private function extract_cdn_asset_path( array $asset ): string {
		foreach ( [ 'path', 'folder', 'directory' ] as $key ) {
			if ( ! is_scalar( $asset[ $key ] ?? null ) ) {
				continue;
			}

			$value = trim( (string) $asset[ $key ], " \t\n\r\0\x0B/" );
			if ( '' !== $value ) {
				return wp_normalize_path( $value );
			}
		}

		$url_path = '';
		foreach ( [ 'url', 'publicUrl', 'public_url' ] as $key ) {
			if ( ! is_scalar( $asset[ $key ] ?? null ) ) {
				continue;
			}

			$parsed_path = wp_parse_url( (string) $asset[ $key ], PHP_URL_PATH );
			if ( is_string( $parsed_path ) && '' !== trim( $parsed_path, '/' ) ) {
				$url_path = trim( $parsed_path, '/' );
				break;
			}
		}

		if ( '' === $url_path ) {
			return '';
		}

		$filename = $this->extract_cdn_asset_filename( $asset );
		if ( '' !== $filename && substr( $url_path, -strlen( $filename ) ) === $filename ) {
			$url_path = trim( substr( $url_path, 0, -strlen( $filename ) ), '/' );
		}

		return wp_normalize_path( $url_path );
	}

	private function extract_cdn_asset_filename( array $asset ): string {
		foreach ( [ 'fileName', 'filename', 'file_name', 'name', 'basename' ] as $key ) {
			if ( ! is_scalar( $asset[ $key ] ?? null ) ) {
				continue;
			}

			$value = trim( (string) $asset[ $key ] );
			if ( '' !== $value ) {
				return wp_basename( $value );
			}
		}

		foreach ( [ 'url', 'publicUrl', 'public_url' ] as $key ) {
			if ( ! is_scalar( $asset[ $key ] ?? null ) ) {
				continue;
			}

			$parsed_path = wp_parse_url( (string) $asset[ $key ], PHP_URL_PATH );
			if ( is_string( $parsed_path ) && '' !== trim( $parsed_path ) ) {
				return wp_basename( $parsed_path );
			}
		}

		return '';
	}

	private function resolve_local_item_updated_timestamp( array $item ): int {
		$file_path = trim( (string) ( $item['local_file_path'] ?? '' ) );
		if ( '' !== $file_path && is_file( $file_path ) ) {
			return (int) filemtime( $file_path );
		}

		$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
		if ( $attachment_id > 0 ) {
			$post = get_post( $attachment_id );
			if ( $post instanceof \WP_Post ) {
				foreach ( [ 'post_modified_gmt', 'post_modified' ] as $key ) {
					$value = trim( (string) ( $post->{$key} ?? '' ) );
					if ( '' === $value || '0000-00-00 00:00:00' === $value ) {
						continue;
					}

					$timestamp = $this->parse_datetime_timestamp( $value, 'post_modified_gmt' === $key ? 'utc' : 'wp' );
					if ( $timestamp > 0 ) {
						return $timestamp;
					}
				}
			}
		}

		foreach ( [ 'last_synced_at' ] as $key ) {
			$value = trim( is_scalar( $item[ $key ] ?? '' ) ? (string) $item[ $key ] : '' );
			if ( '' === $value ) {
				continue;
			}

			$timestamp = $this->parse_datetime_timestamp( $value, 'wp' );
			if ( $timestamp > 0 ) {
				return $timestamp;
			}
		}

		return 0;
	}

	private function resolve_cdn_asset_updated_timestamp( array $asset ): int {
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

	private function timestamp_is_after_cutoff( int $timestamp, string $cutoff ): bool {
		if ( $timestamp <= 0 ) {
			return false;
		}

		$cutoff_timestamp = $this->parse_datetime_timestamp( $cutoff, 'wp' );
		if ( $cutoff_timestamp <= 0 ) {
			return true;
		}

		return $timestamp > $cutoff_timestamp;
	}

	private function cdn_timestamp_is_after_cutoff( int $timestamp, string $cutoff ): bool {
		if ( $timestamp <= 0 ) {
			return false;
		}

		$cutoff_timestamp = $this->parse_datetime_timestamp( $cutoff, 'wp' );
		if ( $cutoff_timestamp <= 0 ) {
			return true;
		}

		return $timestamp > ( $cutoff_timestamp - self::CDN_SYNC_CUTOFF_GRACE_SECONDS );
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

	private function build_sync_plan_local_row( array $item, string $reason ): array {
		$filename = trim( (string) ( $item['upload_filename'] ?? wp_basename( (string) ( $item['relative_path'] ?? '' ) ) ) );
		if ( $this->is_scaled_image_filename( $filename ) ) {
			$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
			$metadata      = $attachment_id > 0 ? wp_get_attachment_metadata( $attachment_id ) : [];
			$source_filename = is_array( $metadata ) ? trim( (string) ( $metadata['original_image'] ?? '' ) ) : '';
			if ( '' !== $source_filename && ! $this->is_scaled_image_filename( $source_filename ) ) {
				$filename = $source_filename;
			}
		}

		return [
			'path'          => trim( (string) ( $item['upload_path'] ?? '' ), " \t\n\r\0\x0B/" ),
			'filename'      => $filename,
			'attachment_id' => (int) ( $item['attachment_id'] ?? 0 ),
			'updated_at'    => trim( (string) ( $item['updated_at'] ?? '' ) ),
			'reason'        => $reason,
		];
	}

	private function build_sync_plan_cdn_row( array $asset, string $reason ): array {
		return [
			'path'       => $this->extract_cdn_asset_path( $asset ),
			'filename'   => $this->extract_cdn_asset_filename( $asset ),
			'asset_id'   => trim( (string) ( $asset['id'] ?? $asset['asset_id'] ?? '' ) ),
			'updated_at' => $this->format_sync_plan_timestamp( $this->resolve_cdn_asset_updated_timestamp( $asset ) ),
			'reason'     => $reason,
			'cdn_asset'  => $asset,
		];
	}

	private function build_sync_plan_combined_row( array $item, array $asset, string $reason ): array {
		$row = $this->build_sync_plan_local_row( $item, $reason );
		$row['asset_id']       = trim( (string) ( $asset['id'] ?? $asset['asset_id'] ?? '' ) );
		$row['cdn_updated_at'] = $this->format_sync_plan_timestamp( $this->resolve_cdn_asset_updated_timestamp( $asset ) );

		return $row;
	}

	private function format_sync_plan_timestamp( int $timestamp ): string {
		if ( $timestamp <= 0 ) {
			return '';
		}

		return gmdate( 'Y-m-d H:i:s', $timestamp );
	}

	public function restore_local_media_files_from_cdn( array $attachment_ids ): array {
		$summary = [
			'eligible_ids'   => [],
			'failed_ids'     => [],
			'restored_files' => 0,
			'errors'         => [],
		];

		$items = $this->repository->find_by_ids( $attachment_ids );

		foreach ( $items as $item ) {
			$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
			if ( $attachment_id <= 0 ) {
				continue;
			}

			$asset_kind = sanitize_key( (string) ( $item['asset_kind'] ?? self::ASSET_KIND_MEDIA_ITEM ) );
			if ( self::ASSET_KIND_MEDIA_ITEM !== $asset_kind ) {
				$summary['eligible_ids'][] = $attachment_id;
				continue;
			}

			if ( 'uploaded' !== $this->resolve_existing_sync_status( $item ) ) {
				$summary['eligible_ids'][] = $attachment_id;
				continue;
			}

			$targets = $this->build_media_restore_targets( $item );
			$requires_restore = $this->media_item_requires_local_restore( $item, $targets );
			if ( empty( $targets ) ) {
				if ( $requires_restore ) {
					$summary['failed_ids'][]             = $attachment_id;
					$summary['errors'][ $attachment_id ] = __( 'Could not determine how to restore the local media file from Smooth Bundle.', 'smooth-cdn-connector' );
					continue;
				}

				$summary['eligible_ids'][] = $attachment_id;
				continue;
			}

			if ( ! $requires_restore ) {
				$summary['eligible_ids'][] = $attachment_id;
				continue;
			}

			$item_errors  = [];
			$item_success = true;

			foreach ( $targets as $target ) {
				$target_url      = trim( (string) ( $target['url'] ?? '' ) );
				$target_file_path = wp_normalize_path( trim( (string) ( $target['local_file_path'] ?? '' ) ) );

				if ( '' === $target_url || '' === $target_file_path ) {
					$item_success = false;
					$item_errors[] = __( 'Could not determine a restore target for the local media file.', 'smooth-cdn-connector' );
					continue;
				}

				if ( is_file( $target_file_path ) ) {
					continue;
				}

				$download = $this->client->download_asset_to_file(
					$target_url,
					$target_file_path,
					! empty( $item['is_protected'] )
				);

				if ( empty( $download['success'] ) ) {
					$item_success = false;
					$error_message = trim( (string) ( $download['message'] ?? __( 'Could not restore local media file from Smooth Bundle.', 'smooth-cdn-connector' ) ) );
					$error_details = trim( (string) ( $download['details'] ?? '' ) );
					if ( '' !== $error_details ) {
						$error_message .= ' | ' . $error_details;
					}
					$item_errors[] = $error_message;
					continue;
				}

				++$summary['restored_files'];
			}

			if ( $item_success ) {
				$this->repository->upsert(
					$attachment_id,
					[
						'local_offloaded' => false,
						'file_size'       => $this->resolve_local_file_size_after_restore( $item ),
					]
				);
				$summary['eligible_ids'][] = $attachment_id;
				continue;
			}

			$summary['failed_ids'][]           = $attachment_id;
			$summary['errors'][ $attachment_id ] = implode( ' | ', array_values( array_unique( array_filter( $item_errors ) ) ) );
		}

		return $summary;
	}

	private function build_sync_assets_for_item( array $item ): array {
		$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
		$asset_kind    = sanitize_key( (string) ( $item['asset_kind'] ?? self::ASSET_KIND_MEDIA_ITEM ) );

		if ( self::ASSET_KIND_MEDIA_ITEM === $asset_kind ) {
			return $this->build_media_attachment_assets( $attachment_id, $item );
		}

		$file_path = trim( (string) ( $item['local_file_path'] ?? '' ) );
		if ( '' === $file_path || ! is_file( $file_path ) ) {
			return [];
		}

		$file_hash_cache = $this->normalize_file_hash_cache( isset( $item['file_hash_cache'] ) && is_array( $item['file_hash_cache'] ) ? $item['file_hash_cache'] : [] );
		$asset = $this->build_sync_asset_payload(
			(string) $attachment_id,
			(string) ( $item['upload_path'] ?? '' ),
			(string) ( $item['upload_filename'] ?? basename( $file_path ) ),
			$file_path,
			(string) ( $item['mime_type'] ?? 'application/octet-stream' ),
			'original',
			! empty( $item['is_protected'] ),
			(string) $attachment_id,
			'',
			$file_hash_cache
		);
		$this->persist_file_hash_cache_if_changed( $attachment_id, $item, $file_hash_cache );

		return is_array( $asset ) ? [ $asset ] : [];
	}

	private function build_media_attachment_assets( int $attachment_id, array $item ): array {
		if ( $attachment_id <= 0 ) {
			return [];
		}

		$file_path = trim( (string) ( $item['local_file_path'] ?? '' ) );
		if ( '' === $file_path ) {
			$file_path = get_attached_file( $attachment_id );
			$file_path = is_string( $file_path ) ? trim( $file_path ) : '';
		}

		if ( '' === $file_path || ! is_file( $file_path ) ) {
			return [];
		}

		$assets         = [];
		$base_mime_type = trim( (string) ( $item['mime_type'] ?? 'application/octet-stream' ) );
		$file_hash_cache = $this->normalize_file_hash_cache( isset( $item['file_hash_cache'] ) && is_array( $item['file_hash_cache'] ) ? $item['file_hash_cache'] : [] );
		$metadata       = wp_get_attachment_metadata( $attachment_id );
		$metadata       = is_array( $metadata ) ? $metadata : [];
		$original_directory = wp_normalize_path( dirname( $file_path ) );
		$base_upload_path   = (string) ( $item['upload_path'] ?? '' );

		$original_image_filename = trim( (string) ( $metadata['original_image'] ?? '' ) );
		$original_image_path     = '' !== $original_image_filename
			? wp_normalize_path( trailingslashit( $original_directory ) . $original_image_filename )
			: '';
		$has_source_original     = '' !== $original_image_path
			&& is_file( $original_image_path )
			&& wp_normalize_path( $original_image_path ) !== wp_normalize_path( $file_path );
		$root_asset_key          = $has_source_original ? $attachment_id . '|source_original' : $attachment_id . '|original';

		if ( $has_source_original ) {
			$source_original_asset = $this->build_sync_asset_payload(
				$root_asset_key,
				$base_upload_path,
				$original_image_filename,
				$original_image_path,
				$base_mime_type,
				'source_original',
				! empty( $item['is_protected'] ),
				$root_asset_key,
				'',
				$file_hash_cache
			);

			if ( is_array( $source_original_asset ) ) {
				$assets[] = $source_original_asset;
			}
		}

		$has_root_asset    = ! empty( $assets );
		$primary_asset_key = $attachment_id . '|original';
		$primary_filename  = (string) ( $item['upload_filename'] ?? basename( $file_path ) );
		$primary_asset     = null;
		if ( ! $this->is_scaled_image_filename( $primary_filename ) ) {
			$primary_asset = $this->build_sync_asset_payload(
				$primary_asset_key,
				$base_upload_path,
				$primary_filename,
				$file_path,
				$base_mime_type,
				'original',
				! empty( $item['is_protected'] ),
				$root_asset_key,
				$has_source_original ? $root_asset_key : '',
				$file_hash_cache
			);
		}

		if ( is_array( $primary_asset ) ) {
			$assets[] = $primary_asset;
			$has_root_asset = true;
		}

		if ( 'image/svg+xml' === strtolower( $base_mime_type ) ) {
			$this->persist_file_hash_cache_if_changed( $attachment_id, $item, $file_hash_cache );
			return $assets;
		}

		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			$this->persist_file_hash_cache_if_changed( $attachment_id, $item, $file_hash_cache );
			return $assets;
		}

		$metadata = $this->maybe_regenerate_missing_image_subsizes( $attachment_id, $file_path, $metadata );

		if ( empty( $metadata['sizes'] ) || ! is_array( $metadata['sizes'] ) ) {
			$this->persist_file_hash_cache_if_changed( $attachment_id, $item, $file_hash_cache );
			return $assets;
		}

		if ( ! $has_root_asset ) {
			$this->persist_file_hash_cache_if_changed( $attachment_id, $item, $file_hash_cache );
			return $assets;
		}

		foreach ( $metadata['sizes'] as $size_key => $size_meta ) {
			if ( ! is_array( $size_meta ) ) {
				continue;
			}

			$size_filename = trim( (string) ( $size_meta['file'] ?? '' ) );
			if ( '' === $size_filename ) {
				continue;
			}
			if ( $this->is_scaled_image_filename( $size_filename ) ) {
				continue;
			}

			$size_file_path = wp_normalize_path( trailingslashit( $original_directory ) . $size_filename );
			if ( ! is_file( $size_file_path ) ) {
				continue;
			}

			$size_mime_type = trim( (string) ( $size_meta['mime-type'] ?? '' ) );
			if ( '' === $size_mime_type ) {
				$filetype       = wp_check_filetype( $size_filename );
				$size_mime_type = ! empty( $filetype['type'] ) ? (string) $filetype['type'] : $base_mime_type;
			}

			$variant_asset = $this->build_sync_asset_payload(
				$attachment_id . '|size:' . sanitize_key( (string) $size_key ),
				$base_upload_path,
				$size_filename,
				$size_file_path,
				$size_mime_type,
				'size:' . sanitize_key( (string) $size_key ),
				! empty( $item['is_protected'] ),
				$root_asset_key,
				$root_asset_key,
				$file_hash_cache
			);

			if ( is_array( $variant_asset ) ) {
				$assets[] = $variant_asset;
			}
		}

		$this->persist_file_hash_cache_if_changed( $attachment_id, $item, $file_hash_cache );

		return $this->dedupe_sync_assets_by_location( $assets );
	}

	private function maybe_regenerate_missing_image_subsizes( int $attachment_id, string $file_path, array $metadata ): array {
		if ( $attachment_id <= 0 || '' === $file_path || ! is_file( $file_path ) || ! wp_attachment_is_image( $attachment_id ) ) {
			return $metadata;
		}

		// WordPress probes original_image, not the retained -scaled attachment.
		// After offload that original can be absent while the scaled copy remains.
		if ( ! empty( $metadata['original_image'] ) ) {
			$original_path = wp_get_original_image_path( $attachment_id );
			if ( ! is_string( $original_path ) || ! is_file( $original_path ) || ! is_readable( $original_path ) ) {
				return $metadata;
			}
		}

		$original_directory = wp_normalize_path( dirname( $file_path ) );
		$sizes              = isset( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ? $metadata['sizes'] : [];
		$has_missing_file   = false;

		if ( ! function_exists( 'wp_update_image_subsizes' ) || ! function_exists( 'wp_get_missing_image_subsizes' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		if ( ! function_exists( 'wp_update_image_subsizes' ) || ! function_exists( 'wp_get_missing_image_subsizes' ) ) {
			return $metadata;
		}

		foreach ( $sizes as $size_meta ) {
			if ( ! is_array( $size_meta ) ) {
				continue;
			}

			$size_filename = trim( (string) ( $size_meta['file'] ?? '' ) );
			if ( '' === $size_filename || $this->is_scaled_image_filename( $size_filename ) ) {
				continue;
			}

			if ( ! is_file( wp_normalize_path( trailingslashit( $original_directory ) . $size_filename ) ) ) {
				$has_missing_file = true;
				break;
			}
		}

		$missing_sizes    = wp_get_missing_image_subsizes( $attachment_id );
		$has_missing_size = ! empty( $missing_sizes ) && is_array( $missing_sizes );

		if ( ! $has_missing_file && ! $has_missing_size ) {
			return $metadata;
		}

		if ( $has_missing_file && ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
			foreach ( $metadata['sizes'] as $size_key => $size_meta ) {
				if ( ! is_array( $size_meta ) ) {
					continue;
				}

				$size_filename = trim( (string) ( $size_meta['file'] ?? '' ) );
				if ( '' === $size_filename || $this->is_scaled_image_filename( $size_filename ) ) {
					continue;
				}

				if ( ! is_file( wp_normalize_path( trailingslashit( $original_directory ) . $size_filename ) ) ) {
					unset( $metadata['sizes'][ $size_key ] );
				}
			}

			wp_update_attachment_metadata( $attachment_id, $metadata );
		}

		wp_update_image_subsizes( $attachment_id );

		$updated_metadata = wp_get_attachment_metadata( $attachment_id );

		return is_array( $updated_metadata ) ? $updated_metadata : $metadata;
	}

	private function build_sync_asset_payload( string $asset_key, string $path, string $filename, string $file_path, string $mime_type, string $variant_key, bool $is_protected, string $root_asset_key, string $parent_asset_key, array &$file_hash_cache ): ?array {
		$asset_key = trim( $asset_key );
		$filename  = trim( $filename );
		$file_path = trim( $file_path );
		$mime_type = trim( $mime_type );
		$path      = $this->normalize_cdn_asset_directory_path( Smooth_CDN_Client::strip_playground_scope( $path ) );
		$root_asset_key   = trim( $root_asset_key );
		$parent_asset_key = trim( $parent_asset_key );

		if ( '' === $asset_key || '' === $filename || '' === $file_path || ! is_file( $file_path ) ) {
			return null;
		}

		$file_hash = $this->get_file_hash_with_cache( $file_path, $file_hash_cache );

		return [
			'id'          => $asset_key,
			'path'        => $path,
			'filename'    => $filename,
			'file_path'   => $file_path,
			'mime_type'   => '' !== $mime_type ? $mime_type : 'application/octet-stream',
			'protected'   => $is_protected,
			'hash'        => is_string( $file_hash ) ? $file_hash : '',
			'variant_key' => $variant_key,
			'root_asset_key'   => '' !== $root_asset_key ? $root_asset_key : $asset_key,
			'parent_asset_key' => $parent_asset_key,
			'is_original'      => '' === $parent_asset_key,
		];
	}

	private function get_file_hash_with_cache( string $file_path, array &$file_hash_cache ): string {
		$file_path = wp_normalize_path( trim( $file_path ) );
		if ( '' === $file_path || ! is_file( $file_path ) ) {
			return '';
		}

		$file_size = (int) filesize( $file_path );
		$file_mtime = (int) filemtime( $file_path );
		$cached = isset( $file_hash_cache[ $file_path ] ) && is_array( $file_hash_cache[ $file_path ] ) ? $file_hash_cache[ $file_path ] : [];

		if (
			$file_size === (int) ( $cached['size'] ?? -1 )
			&& $file_mtime === (int) ( $cached['mtime'] ?? -1 )
			&& '' !== trim( (string) ( $cached['hash'] ?? '' ) )
		) {
			return trim( (string) $cached['hash'] );
		}

		$file_hash = md5_file( $file_path );
		$file_hash = is_string( $file_hash ) ? $file_hash : '';

		$file_hash_cache[ $file_path ] = [
			'size'  => $file_size,
			'mtime' => $file_mtime,
			'hash'  => $file_hash,
		];

		return $file_hash;
	}

	private function normalize_file_hash_cache( array $file_hash_cache ): array {
		$normalized = [];

		foreach ( $file_hash_cache as $file_path => $cache_entry ) {
			$file_path = wp_normalize_path( trim( (string) $file_path ) );
			if ( '' === $file_path || ! is_array( $cache_entry ) ) {
				continue;
			}

			$file_hash = trim( (string) ( $cache_entry['hash'] ?? '' ) );
			if ( '' === $file_hash ) {
				continue;
			}

			$normalized[ $file_path ] = [
				'size'  => max( 0, (int) ( $cache_entry['size'] ?? 0 ) ),
				'mtime' => max( 0, (int) ( $cache_entry['mtime'] ?? 0 ) ),
				'hash'  => $file_hash,
			];
		}

		return $normalized;
	}

	private function persist_file_hash_cache_if_changed( int $attachment_id, array $item, array $file_hash_cache ): void {
		if ( 0 === $attachment_id ) {
			return;
		}

		$normalized_cache = $this->normalize_file_hash_cache( $file_hash_cache );
		$existing_cache   = $this->normalize_file_hash_cache( isset( $item['file_hash_cache'] ) && is_array( $item['file_hash_cache'] ) ? $item['file_hash_cache'] : [] );

		if ( wp_json_encode( $normalized_cache ) === wp_json_encode( $existing_cache ) ) {
			return;
		}

		$this->repository->upsert(
			$attachment_id,
			[
				'file_hash_cache' => $normalized_cache,
			]
		);
	}

	private function dedupe_sync_assets_by_location( array $assets ): array {
		$deduped = [];
		$seen    = [];

		foreach ( $assets as $asset ) {
			if ( ! is_array( $asset ) ) {
				continue;
			}

			$path             = $this->normalize_cdn_asset_directory_path( (string) ( $asset['path'] ?? '' ) );
			$filename         = strtolower( trim( (string) ( $asset['filename'] ?? '' ) ) );
			$parent_asset_key = trim( (string) ( $asset['parent_asset_key'] ?? $asset['parent_asset_id'] ?? '' ) );
			$protected        = ! empty( $asset['protected'] ) ? '1' : '0';
			$key              = $protected . '|' . $parent_asset_key . '|' . strtolower( $path ) . '|' . $filename;

			if ( '' === $filename || isset( $seen[ $key ] ) ) {
				continue;
			}

			$asset['path'] = $path;
			$seen[ $key ]  = true;
			$deduped[]     = $asset;
		}

		return $deduped;
	}

	private function normalize_cdn_asset_directory_path( string $path ): string {
		$path = trim( wp_normalize_path( $path ) );
		if ( '' === $path || '/' === $path ) {
			return '/';
		}

		return preg_replace( '#/+#', '/', '/' . trim( $path, '/' ) . '/' ) ?: '/';
	}

	private function build_sync_asset_bundle_hash( array $assets ): string {
		$parts = [];

		foreach ( $assets as $asset ) {
			if ( ! is_array( $asset ) ) {
				continue;
			}

			$parts[] = (string) ( $asset['variant_key'] ?? $asset['id'] ?? '' ) . ':' . (string) ( $asset['hash'] ?? '' ) . ':' . ( ! empty( $asset['protected'] ) ? '1' : '0' );
		}

		$parts = array_values( array_filter( $parts ) );
		if ( empty( $parts ) ) {
			return '';
		}

		sort( $parts );

		return md5( wp_json_encode( $parts ) ?: implode( '|', $parts ) );
	}

	private function offload_media_item_after_success( array $item, array $attachment_assets, bool $force_offload = false ): array {
		if ( ! $this->should_offload_media_item( $item, $force_offload ) ) {
			return [
				'success'   => true,
				'offloaded' => false,
			];
		}

		$file_paths = [];

		foreach ( $attachment_assets as $asset ) {
			if ( ! is_array( $asset ) ) {
				continue;
			}

			$file_path = wp_normalize_path( trim( (string) ( $asset['file_path'] ?? '' ) ) );
			if ( '' === $file_path ) {
				continue;
			}

			$file_paths[ $file_path ] = $file_path;
		}

		if ( empty( $file_paths ) ) {
			return [
				'success'   => true,
				'offloaded' => false,
			];
		}

		$failed_paths = [];

		foreach ( $file_paths as $file_path ) {
			if ( ! is_file( $file_path ) ) {
				continue;
			}

			wp_delete_file( $file_path );
			clearstatcache( true, $file_path );

			if ( is_file( $file_path ) ) {
				// Fallback for attachment types where wp_delete_file() does not remove the file.
				$this->delete_file_with_wp_filesystem( $file_path );
				clearstatcache( true, $file_path );
			}

			// wp_delete_file() returned void before WordPress 6.7. The disk is
			// authoritative on both native PHP and Playground's filesystem.
			if ( file_exists( $file_path ) ) {
				$failed_paths[] = $file_path;
			}
		}

		if ( ! empty( $failed_paths ) ) {
			return [
				'success'   => false,
				'offloaded' => false,
				'message'   => __( 'Asset uploaded but local media offload could not remove one or more files.', 'smooth-cdn-connector' ),
				'details'   => implode( ', ', $failed_paths ),
			];
		}

		return [
			'success'   => true,
			'offloaded' => true,
		];
	}

	private function has_local_media_files_to_offload( array $item ): bool {
		$file_path = trim( (string) ( $item['local_file_path'] ?? '' ) );
		if ( '' === $file_path ) {
			return false;
		}

		$metadata = wp_get_attachment_metadata( (int) ( $item['attachment_id'] ?? 0 ) );
		$metadata = is_array( $metadata ) ? $metadata : [];
		$filenames = [ wp_basename( $file_path ), (string) ( $metadata['original_image'] ?? '' ) ];
		foreach ( (array) ( $metadata['sizes'] ?? [] ) as $size ) {
			if ( is_array( $size ) ) {
				$filenames[] = (string) ( $size['file'] ?? '' );
			}
		}

		foreach ( $filenames as $filename ) {
			// Scaled copies are intentionally neither uploaded nor offloaded.
			if ( '' !== $filename && ! $this->is_scaled_image_filename( $filename ) && is_file( trailingslashit( dirname( $file_path ) ) . $filename ) ) {
				return true;
			}
		}

		return false;
	}

	private function should_offload_media_item( array $item, bool $force_offload = false ): bool {
		return (int) ( $item['attachment_id'] ?? 0 ) > 0
			&& sanitize_key( (string) ( $item['asset_kind'] ?? self::ASSET_KIND_MEDIA_ITEM ) ) === self::ASSET_KIND_MEDIA_ITEM
			&& (
				$force_offload
				|| 'sync_rewrite_offload' === $this->get_asset_mode()
			);
	}

	private function delete_file_with_wp_filesystem( string $file_path ): bool {
		$file_path = wp_normalize_path( trim( $file_path ) );
		if ( '' === $file_path ) {
			return false;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';

		global $wp_filesystem;

		if ( ! $wp_filesystem instanceof \WP_Filesystem_Base && ! WP_Filesystem() ) {
			return false;
		}

		return $wp_filesystem instanceof \WP_Filesystem_Base
			&& $wp_filesystem->exists( $file_path )
			&& $wp_filesystem->delete( $file_path, false, 'f' );
	}

	private function is_uploaded_media_item_offloaded_locally( array $item ): bool {
		if ( sanitize_key( (string) ( $item['asset_kind'] ?? self::ASSET_KIND_MEDIA_ITEM ) ) !== self::ASSET_KIND_MEDIA_ITEM ) {
			return false;
		}

		if ( 'uploaded' !== $this->resolve_existing_sync_status( $item ) && ! $this->has_uploaded_media_reference( $item ) ) {
			return false;
		}

		if ( 'sync_rewrite_offload' !== $this->get_asset_mode() && empty( $item['local_offloaded'] ) ) {
			return false;
		}

		$file_path = wp_normalize_path( trim( (string) ( $item['local_file_path'] ?? '' ) ) );
		if ( '' === $file_path ) {
			$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
			if ( $attachment_id > 0 ) {
				$fallback_file_path = get_attached_file( $attachment_id );
				$file_path          = is_string( $fallback_file_path ) ? wp_normalize_path( trim( $fallback_file_path ) ) : '';
			}
		}

		return '' === $file_path || ! is_file( $file_path );
	}

	private function is_missing_local_media_item_already_uploaded( array $item ): bool {
		if ( sanitize_key( (string) ( $item['asset_kind'] ?? self::ASSET_KIND_MEDIA_ITEM ) ) !== self::ASSET_KIND_MEDIA_ITEM ) {
			return false;
		}

		if ( ! $this->has_uploaded_media_reference( $item ) ) {
			return false;
		}

		$file_path = wp_normalize_path( trim( (string) ( $item['local_file_path'] ?? '' ) ) );
		if ( '' === $file_path ) {
			$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
			if ( $attachment_id > 0 ) {
				$fallback_file_path = get_attached_file( $attachment_id );
				$file_path          = is_string( $fallback_file_path ) ? wp_normalize_path( trim( $fallback_file_path ) ) : '';
			}
		}

		return '' === $file_path || ! is_file( $file_path );
	}

	private function has_uploaded_media_reference( array $item ): bool {
		if ( sanitize_key( (string) ( $item['asset_kind'] ?? self::ASSET_KIND_MEDIA_ITEM ) ) !== self::ASSET_KIND_MEDIA_ITEM ) {
			return false;
		}

		$uploaded_targets = isset( $item['uploaded_targets'] ) && is_array( $item['uploaded_targets'] ) ? $item['uploaded_targets'] : [];

		return '' !== trim( (string) ( $item['asset_id'] ?? '' ) )
			|| '' !== trim( (string) ( $item['public_url'] ?? '' ) )
			|| '' !== trim( (string) ( $item['last_synced_at'] ?? '' ) )
			|| '' !== trim( (string) ( $item['last_synced_hash'] ?? '' ) )
			|| ! empty( $uploaded_targets );
	}

	private function is_protected_media_item_offloaded_locally( array $item ): bool {
		if (
			sanitize_key( (string) ( $item['asset_kind'] ?? self::ASSET_KIND_MEDIA_ITEM ) ) !== self::ASSET_KIND_MEDIA_ITEM
			|| empty( $item['is_protected'] )
			|| empty( $item['local_offloaded'] )
		) {
			return false;
		}

		$file_path = wp_normalize_path( trim( (string) ( $item['local_file_path'] ?? '' ) ) );
		if ( '' === $file_path ) {
			$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
			if ( $attachment_id > 0 ) {
				$fallback_file_path = get_attached_file( $attachment_id );
				$file_path          = is_string( $fallback_file_path ) ? wp_normalize_path( trim( $fallback_file_path ) ) : '';
			}
		}

		return '' === $file_path || ! is_file( $file_path );
	}

	private function build_media_restore_targets( array $item ): array {
		$attachment_id   = (int) ( $item['attachment_id'] ?? 0 );
		$base_file_path  = wp_normalize_path( trim( (string) ( $item['local_file_path'] ?? '' ) ) );
		$restore_targets = [];

		if ( '' === $base_file_path && $attachment_id > 0 ) {
			$base_file_path = wp_normalize_path( trim( (string) get_attached_file( $attachment_id ) ) );
		}

		$original_filename = trim( (string) ( $item['upload_filename'] ?? '' ) );
		$original_url      = '' !== $original_filename
			? $this->resolve_asset_public_url( $item, $original_filename )
			: $this->resolve_asset_public_url( $item );

		if ( '' !== $base_file_path && '' !== $original_url ) {
			$restore_targets[ $base_file_path ] = [
				'local_file_path' => $base_file_path,
				'url'             => $this->append_restore_original_query_arg( $original_url ),
			];
		}

		$base_directory = '' !== $base_file_path ? wp_normalize_path( dirname( $base_file_path ) ) : '';
		foreach ( $this->build_media_variant_restore_filenames( $item ) as $filename ) {
			if ( '' === $base_directory || '' === $filename ) {
				continue;
			}

			$variant_path = wp_normalize_path( trailingslashit( $base_directory ) . $filename );
			$variant_url  = $this->resolve_asset_public_url( $item, $filename );

			if ( '' === $variant_url ) {
				continue;
			}

			$restore_targets[ $variant_path ] = [
				'local_file_path' => $variant_path,
				'url'             => $this->append_restore_original_query_arg( $variant_url ),
			];
		}

		return array_values( $restore_targets );
	}

	private function append_restore_original_query_arg( string $url ): string {
		return add_query_arg( 'original', '1', $url );
	}

	private function build_media_variant_restore_filenames( array $item ): array {
		$filenames           = [];
		$original_filename   = trim( (string) ( $item['upload_filename'] ?? '' ) );
		$uploaded_targets    = isset( $item['uploaded_targets'] ) && is_array( $item['uploaded_targets'] ) ? $item['uploaded_targets'] : [];

		foreach ( $uploaded_targets as $target ) {
			if ( ! is_array( $target ) ) {
				continue;
			}

			$filename = trim( (string) ( $target['filename'] ?? '' ) );
			if ( '' === $filename || $filename === $original_filename || $this->is_scaled_image_filename( $filename ) ) {
				continue;
			}

			$filenames[ $filename ] = $filename;
		}

		if ( ! empty( $filenames ) ) {
			return array_values( $filenames );
		}

		$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
		if ( $attachment_id <= 0 || ! wp_attachment_is_image( $attachment_id ) ) {
			return [];
		}

		$metadata = wp_get_attachment_metadata( $attachment_id );
		if ( ! is_array( $metadata ) || empty( $metadata['sizes'] ) || ! is_array( $metadata['sizes'] ) ) {
			return [];
		}

		foreach ( $metadata['sizes'] as $size_meta ) {
			if ( ! is_array( $size_meta ) ) {
				continue;
			}

			$filename = trim( (string) ( $size_meta['file'] ?? '' ) );
			if ( '' === $filename || $filename === $original_filename || $this->is_scaled_image_filename( $filename ) ) {
				continue;
			}

			$filenames[ $filename ] = $filename;
		}

		return array_values( $filenames );
	}

	private function media_restore_targets_need_download( array $targets ): bool {
		foreach ( $targets as $target ) {
			if ( ! is_array( $target ) ) {
				continue;
			}

			$file_path = wp_normalize_path( trim( (string) ( $target['local_file_path'] ?? '' ) ) );
			if ( '' !== $file_path && ! is_file( $file_path ) ) {
				return true;
			}
		}

		return false;
	}

	private function media_item_requires_local_restore( array $item, array $targets ): bool {
		if ( ! empty( $item['local_offloaded'] ) ) {
			return true;
		}

		$file_path = wp_normalize_path( trim( (string) ( $item['local_file_path'] ?? '' ) ) );
		if ( '' !== $file_path && ! is_file( $file_path ) ) {
			return true;
		}

		return $this->media_restore_targets_need_download( $targets );
	}

	private function resolve_local_file_size_after_restore( array $item ): int {
		$file_path = wp_normalize_path( trim( (string) ( $item['local_file_path'] ?? '' ) ) );

		if ( '' === $file_path ) {
			return 0;
		}

		return is_file( $file_path ) ? (int) filesize( $file_path ) : 0;
	}

	private function collect_enqueued_assets_from_dependencies( $dependencies, string $scope ): array {
		if ( ! is_object( $dependencies ) || ! isset( $dependencies->queue ) || ! is_array( $dependencies->queue ) ) {
			return [];
		}

		$scope    = sanitize_key( $scope );
		$entries  = [];
		$base_url = isset( $dependencies->base_url ) && is_string( $dependencies->base_url ) ? $dependencies->base_url : home_url( '/' );

		foreach ( $dependencies->queue as $handle ) {
			$handle = is_scalar( $handle ) ? sanitize_key( (string) $handle ) : '';
			if ( '' === $handle || ! isset( $dependencies->registered[ $handle ] ) || ! is_object( $dependencies->registered[ $handle ] ) ) {
				continue;
			}

			$registered = $dependencies->registered[ $handle ];
			$src        = isset( $registered->src ) && is_string( $registered->src ) ? trim( $registered->src ) : '';

			if ( '' === $src || 0 === strpos( $src, 'data:' ) ) {
				continue;
			}

			$source_url = $this->resolve_dependency_source_url( $src, $base_url );
			if ( '' === $source_url ) {
				continue;
			}

			$file_path = $this->resolve_local_file_path_from_url( $source_url );
			if ( '' === $file_path || ! is_file( $file_path ) ) {
				continue;
			}

			$url_path = wp_parse_url( $source_url, PHP_URL_PATH );
			$url_path = is_string( $url_path ) ? trim( $url_path ) : '';
			if ( '' === $url_path ) {
				continue;
			}

			$relative_path = ltrim( Smooth_CDN_Client::strip_playground_scope( $url_path ), '/' );
			$pathinfo      = pathinfo( $relative_path );
			$filename      = isset( $pathinfo['basename'] ) ? (string) $pathinfo['basename'] : '';
			$directory     = $this->extract_upload_directory_from_url_path( $url_path );

			if ( '' === $relative_path || '' === $filename ) {
				continue;
			}

			$asset_id = $this->build_enqueued_asset_identifier( $scope, $handle, $source_url );
			$existing = $this->repository->find( $asset_id );
			if ( ! is_array( $existing ) ) {
				$existing = $this->repository->find_enqueued_asset_by_path( $relative_path, $source_url );
			}

			$file_hash_cache = $this->normalize_file_hash_cache( isset( $existing['file_hash_cache'] ) && is_array( $existing['file_hash_cache'] ) ? $existing['file_hash_cache'] : [] );
			$current_hash    = $this->build_codebase_asset_bundle_hash( $file_path, ! empty( $existing['is_protected'] ), $file_hash_cache );

			$entries[ $asset_id ] = [
				'asset_kind'      => self::ASSET_KIND_ENQUEUED_ASSET,
				'source_handle'   => $handle,
				'source_scope'    => $scope,
				'title'           => $handle,
				'mime_type'       => $this->detect_asset_mime_type( $file_path, $scope ),
				'relative_path'   => $relative_path,
				'local_file_path' => $file_path,
				'upload_path'     => $directory,
				'upload_filename' => $filename,
				'file_size'       => (int) filesize( $file_path ),
				'source_url'      => $source_url,
				'last_seen_hash'  => $current_hash,
				'file_hash_cache' => $file_hash_cache,
				'syncable'        => is_array( $existing ) && array_key_exists( 'syncable', $existing )
					? ! empty( $existing['syncable'] )
					: $this->get_default_syncable_for_asset( self::ASSET_KIND_ENQUEUED_ASSET ),
				'sync_status'     => $this->resolve_sync_status_for_file_hash( $existing, $filename, $current_hash ),
			];

			if ( ! $this->client->is_supported_upload_file( $filename ) ) {
				$entries[ $asset_id ] = array_merge(
					$entries[ $asset_id ],
					$this->build_unsupported_sync_state( $filename )
				);
			}
		}

		return $entries;
	}

	private function collect_codebase_assets_from_filesystem( string $scope = '' ): array {
		$scope      = sanitize_key( $scope );
		$extensions = [];

		if ( '' === $scope || 'scripts' === $scope ) {
			$extensions['js'] = 'script';
		}

		if ( '' === $scope || 'styles' === $scope ) {
			$extensions['css'] = 'style';
		}

		if ( empty( $extensions ) ) {
			return [];
		}

		$entries     = [];
		$directories = $this->discover_codebase_asset_directories();

		foreach ( $directories as $source ) {
			if ( ! is_array( $source ) ) {
				continue;
			}

			$directory = isset( $source['path'] ) ? wp_normalize_path( trim( (string) $source['path'] ) ) : '';
			if ( '' === $directory || ! is_dir( $directory ) ) {
				continue;
			}

			$source_key   = isset( $source['key'] ) ? sanitize_key( (string) $source['key'] ) : md5( $directory );
			$source_type  = isset( $source['type'] ) ? sanitize_key( (string) $source['type'] ) : 'codebase';
			$source_label = isset( $source['label'] ) ? trim( (string) $source['label'] ) : __( 'Codebase', 'smooth-cdn-connector' );

			foreach ( $this->find_codebase_asset_files( $directory, array_keys( $extensions ) ) as $file_path ) {
				$file_path = wp_normalize_path( $file_path );
				$extension = strtolower( pathinfo( $file_path, PATHINFO_EXTENSION ) );
				$file_scope = isset( $extensions[ $extension ] ) ? $extensions[ $extension ] : '';

				if ( '' === $file_scope ) {
					continue;
				}

				$source_url = $this->build_local_asset_url_from_path( $file_path );
				if ( '' === $source_url ) {
					continue;
				}

				$url_path = wp_parse_url( $source_url, PHP_URL_PATH );
				$url_path = is_string( $url_path ) ? trim( $url_path ) : '';
				if ( '' === $url_path ) {
					continue;
				}

				$relative_path = ltrim( Smooth_CDN_Client::strip_playground_scope( $url_path ), '/' );
				$filename      = basename( $file_path );
				$directory     = $this->extract_upload_directory_from_url_path( $url_path );

				if ( '' === $filename || '' === $relative_path ) {
					continue;
				}

				$asset_id = $this->build_enqueued_asset_identifier( $file_scope, $relative_path, $source_url );
				$existing = $this->repository->find( $asset_id );
				if ( ! is_array( $existing ) ) {
					$existing = $this->repository->find_enqueued_asset_by_path( $relative_path, $source_url );
				}

				$file_hash_cache = $this->normalize_file_hash_cache( isset( $existing['file_hash_cache'] ) && is_array( $existing['file_hash_cache'] ) ? $existing['file_hash_cache'] : [] );
				$current_hash    = $this->build_codebase_asset_bundle_hash( $file_path, ! empty( $existing['is_protected'] ), $file_hash_cache );

				$entries[ $asset_id ] = [
					'asset_kind'      => self::ASSET_KIND_ENQUEUED_ASSET,
					'source_handle'      => $relative_path,
					'source_scope'       => $file_scope,
					'source_origin_key'   => $source_key,
					'source_origin_type'  => $source_type,
					'source_origin_label' => $source_label,
					'title'              => $relative_path,
					'mime_type'          => $this->detect_asset_mime_type( $file_path, $file_scope ),
					'relative_path'      => $relative_path,
					'local_file_path'    => $file_path,
					'upload_path'        => $directory,
					'upload_filename'    => $filename,
					'file_size'          => (int) filesize( $file_path ),
					'source_url'         => $source_url,
					'last_seen_hash'     => $current_hash,
					'file_hash_cache'    => $file_hash_cache,
					'syncable'           => is_array( $existing ) && array_key_exists( 'syncable', $existing )
						? ! empty( $existing['syncable'] )
						: $this->get_default_syncable_for_asset( self::ASSET_KIND_ENQUEUED_ASSET, $source_key ),
					'sync_status'        => $this->resolve_sync_status_for_file_hash( $existing, $filename, $current_hash ),
				];

				if ( ! $this->client->is_supported_upload_file( $filename ) ) {
					$entries[ $asset_id ] = array_merge(
						$entries[ $asset_id ],
						$this->build_unsupported_sync_state( $filename )
					);
				}
			}
		}

		return $entries;
	}

	private function resolve_dependency_source_url( string $src, string $base_url ): string {
		$src      = trim( $src );
		$base_url = trim( $base_url );

		if ( '' === $src ) {
			return '';
		}

		if ( 0 === strpos( $src, '//' ) ) {
			$scheme = is_ssl() ? 'https:' : 'http:';

			return $scheme . $src;
		}

		if ( preg_match( '#^https?://#i', $src ) ) {
			return $src;
		}

		if ( '/' === substr( $src, 0, 1 ) ) {
			return home_url( $src );
		}

		return trailingslashit( $base_url ) . ltrim( $src, '/' );
	}

	private function discover_codebase_asset_directories(): array {
		$directories = [];

		$stylesheet_directory = function_exists( 'get_stylesheet_directory' ) ? trim( (string) get_stylesheet_directory() ) : '';
		$stylesheet_name      = function_exists( 'wp_get_theme' ) ? trim( (string) wp_get_theme()->get( 'Name' ) ) : '';
		if ( '' !== $stylesheet_directory ) {
			$normalized = wp_normalize_path( $stylesheet_directory );
			$theme_label = __( 'Theme', 'smooth-cdn-connector' );
			if ( '' !== $stylesheet_name ) {
				/* translators: %s: theme name */
				$theme_label = sprintf( __( 'Theme: %s', 'smooth-cdn-connector' ), $stylesheet_name );
			}

			$directories[ $normalized ] = [
				'path'  => $normalized,
				'key'   => 'theme_' . sanitize_key( basename( $normalized ) ),
				'type'  => 'theme',
				'label' => $theme_label,
			];
		}

		$template_directory = function_exists( 'get_template_directory' ) ? trim( (string) get_template_directory() ) : '';
		if ( '' !== $template_directory ) {
			$normalized = wp_normalize_path( $template_directory );
			if ( ! isset( $directories[ $normalized ] ) ) {
				$template_label = function_exists( 'wp_get_theme' ) ? trim( (string) wp_get_theme( basename( $normalized ) )->get( 'Name' ) ) : '';
				$theme_label = __( 'Theme', 'smooth-cdn-connector' );
				if ( '' !== $template_label ) {
					/* translators: %s: theme name */
					$theme_label = sprintf( __( 'Theme: %s', 'smooth-cdn-connector' ), $template_label );
				}

				$directories[ $normalized ] = [
					'path'  => $normalized,
					'key'   => 'theme_' . sanitize_key( basename( $normalized ) ),
					'type'  => 'theme',
					'label' => $theme_label,
				];
			}
		}

		$plugin_names = [];
		if ( function_exists( 'get_plugins' ) ) {
			foreach ( get_plugins() as $plugin_file => $plugin_data ) {
				$plugin_names[ $plugin_file ] = isset( $plugin_data['Name'] ) ? trim( (string) $plugin_data['Name'] ) : '';
			}
		}

		$active_plugins = (array) get_option( 'active_plugins', [] );
		foreach ( $active_plugins as $plugin_file ) {
			if ( ! is_string( $plugin_file ) || '' === $plugin_file ) {
				continue;
			}

			$plugin_directory = trailingslashit( WP_PLUGIN_DIR ) . dirname( $plugin_file );
			$plugin_directory = wp_normalize_path( $plugin_directory );
			if ( ! is_dir( $plugin_directory ) ) {
				continue;
			}

			$plugin_slug  = dirname( $plugin_file );
			$plugin_name  = isset( $plugin_names[ $plugin_file ] ) ? trim( (string) $plugin_names[ $plugin_file ] ) : '';
			$plugin_label = '' !== $plugin_name ? $plugin_name : basename( $plugin_slug );

			$directories[ $plugin_directory ] = [
				'path'  => $plugin_directory,
				'key'   => 'plugin_' . sanitize_key( basename( $plugin_slug ) ),
				'type'  => 'plugin',
				/* translators: %s: plugin name */
				'label' => sprintf( __( 'Plugin: %s', 'smooth-cdn-connector' ), $plugin_label ),
			];
		}

		return array_values( $directories );
	}

	private function find_codebase_asset_files( string $directory, array $extensions ): array {
		$extensions = array_values(
			array_filter(
				array_map(
					static function ( $extension ): string {
						return is_scalar( $extension ) ? strtolower( trim( (string) $extension ) ) : '';
					},
					$extensions
				)
			)
		);

		if ( empty( $extensions ) || ! is_dir( $directory ) ) {
			return [];
		}

		$files    = [];
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator(
				$directory,
				\FilesystemIterator::SKIP_DOTS | \FilesystemIterator::FOLLOW_SYMLINKS
			)
		);

		foreach ( $iterator as $file_info ) {
			if ( ! $file_info instanceof \SplFileInfo || ! $file_info->isFile() ) {
				continue;
			}

			$file_path = wp_normalize_path( $file_info->getPathname() );
			if ( $this->should_skip_codebase_asset_file( $file_path ) ) {
				continue;
			}

			$extension = strtolower( pathinfo( $file_path, PATHINFO_EXTENSION ) );
			if ( ! in_array( $extension, $extensions, true ) ) {
				continue;
			}

			$files[ $file_path ] = $file_path;
		}

		return array_values( $files );
	}

	private function should_skip_codebase_asset_file( string $file_path ): bool {
		$normalized = '/' . trim( strtolower( str_replace( '\\', '/', $file_path ) ), '/' ) . '/';
		$blocked    = [
			'/node_modules/',
			'/.git/',
			'/vendor/',
			'/tests/',
			'/test/',
			'/languages/',
			'/src/',
			'/cypress/',
			'/coverage/',
			'/storybook-static/',
		];

		foreach ( $blocked as $segment ) {
			if ( false !== strpos( $normalized, $segment ) ) {
				return true;
			}
		}

		return false;
	}

	private function build_local_asset_url_from_path( string $file_path ): string {
		$file_path = wp_normalize_path( trim( $file_path ) );
		if ( '' === $file_path ) {
			return '';
		}

		$prefixes = [
			wp_normalize_path( trailingslashit( WP_PLUGIN_DIR ) ) => trailingslashit( plugins_url() ),
			wp_normalize_path( trailingslashit( WPMU_PLUGIN_DIR ) ) => trailingslashit( WPMU_PLUGIN_URL ),
			wp_normalize_path( trailingslashit( WP_CONTENT_DIR ) ) => trailingslashit( content_url() ),
			wp_normalize_path( trailingslashit( ABSPATH ) ) => trailingslashit( site_url() ),
		];

		foreach ( $prefixes as $path_prefix => $url_prefix ) {
			if ( '' === $path_prefix || 0 !== strpos( $file_path, $path_prefix ) ) {
				continue;
			}

			$relative = ltrim( substr( $file_path, strlen( $path_prefix ) ), '/' );

			return $url_prefix . str_replace( '%2F', '/', rawurlencode( $relative ) );
		}

		return '';
	}

	private function resolve_local_file_path_from_url( string $url ): string {
		$url = trim( $url );
		if ( '' === $url ) {
			return '';
		}

		$mappings = [];
		$uploads  = wp_upload_dir();

		if ( isset( $uploads['baseurl'], $uploads['basedir'] ) ) {
			$mappings[] = [
				'url' => trailingslashit( (string) $uploads['baseurl'] ),
				'dir' => trailingslashit( (string) $uploads['basedir'] ),
			];
		}

		$mappings[] = [
			'url' => trailingslashit( content_url() ),
			'dir' => trailingslashit( WP_CONTENT_DIR ),
		];
		$mappings[] = [
			'url' => trailingslashit( plugins_url() ),
			'dir' => trailingslashit( WP_PLUGIN_DIR ),
		];
		$mappings[] = [
			'url' => trailingslashit( includes_url() ),
			'dir' => trailingslashit( ABSPATH . WPINC ),
		];
		$mappings[] = [
			'url' => trailingslashit( site_url() ),
			'dir' => trailingslashit( ABSPATH ),
		];
		$mappings[] = [
			'url' => trailingslashit( home_url() ),
			'dir' => trailingslashit( ABSPATH ),
		];

		foreach ( $mappings as $mapping ) {
			$mapping_url = isset( $mapping['url'] ) ? trim( (string) $mapping['url'] ) : '';
			$mapping_dir = isset( $mapping['dir'] ) ? trim( (string) $mapping['dir'] ) : '';

			if ( '' === $mapping_url || '' === $mapping_dir || 0 !== strpos( $url, $mapping_url ) ) {
				continue;
			}

			$relative  = ltrim( substr( $url, strlen( $mapping_url ) ), '/' );
			$file_path = wp_normalize_path( trailingslashit( $mapping_dir ) . $relative );

			if ( is_file( $file_path ) ) {
				return $file_path;
			}
		}

		return '';
	}

	private function build_enqueued_asset_identifier( string $scope, string $handle, string $source_url ): int {
		$scope           = sanitize_key( $scope );
		$normalized_path = wp_parse_url( $source_url, PHP_URL_PATH );
		$normalized_path = is_string( $normalized_path ) ? wp_normalize_path( ltrim( strtolower( trim( $normalized_path ) ), '/' ) ) : '';
		$normalized_path = Smooth_CDN_Client::strip_playground_scope( $normalized_path );
		$normalized_handle = wp_normalize_path( strtolower( trim( $handle ) ) );
		$key               = $scope . '|' . ( '' !== $normalized_path ? $normalized_path : $normalized_handle );

		if ( '|' === $key ) {
			$normalized_url = strtok( strtolower( trim( $source_url ) ), '?' );
			$key            = is_string( $normalized_url ) ? $normalized_url : '';
		}

		$identifier     = (int) sprintf( '%u', crc32( $key ) );

		if ( $identifier <= 0 ) {
			$identifier = 1;
		}

		return 0 - $identifier;
	}

	private function detect_asset_mime_type( string $file_path, string $scope ): string {
		$scope     = sanitize_key( $scope );
		$file_path = trim( $file_path );
		$extension = strtolower( pathinfo( $file_path, PATHINFO_EXTENSION ) );

		if ( 'css' === $extension || 'style' === $scope ) {
			return 'text/css';
		}

		if ( 'js' === $extension || 'script' === $scope ) {
			return 'application/javascript';
		}

		$filetype = wp_check_filetype( $file_path );
		if ( ! empty( $filetype['type'] ) ) {
			return (string) $filetype['type'];
		}

		if ( function_exists( 'mime_content_type' ) ) {
			$detected = mime_content_type( $file_path );
			if ( is_string( $detected ) && '' !== $detected ) {
				return $detected;
			}
		}

		return 'application/octet-stream';
	}

	private function get_default_syncable_for_asset( string $asset_kind, string $source_origin_key = '' ): bool {
		$asset_kind = sanitize_key( $asset_kind );

		if ( self::ASSET_KIND_MEDIA_ITEM === $asset_kind ) {
			return $this->settings->get_bool( 'media_items_sync_enabled', true );
		}

		$source_origin_key = sanitize_key( $source_origin_key );
		$source_defaults   = $this->settings->get( 'codebase_source_sync_defaults', [] );
		$source_defaults   = is_array( $source_defaults ) ? $source_defaults : [];

		if ( '' !== $source_origin_key && array_key_exists( $source_origin_key, $source_defaults ) ) {
			return ! empty( $source_defaults[ $source_origin_key ] );
		}

		return $this->settings->get_bool( 'codebase_assets_sync_enabled', false );
	}

	private function resolve_existing_sync_status( $existing, bool $preserve_unsupported = true ): string {
		if ( ! is_array( $existing ) ) {
			return 'pending';
		}

		$sync_status = trim( (string) ( $existing['sync_status'] ?? '' ) );
		if ( 'unsupported' === $sync_status ) $sync_status = 'pending';
		if ( 'not_selected' === $sync_status || ( $preserve_unsupported && 'unsupported' === $sync_status ) ) {
			return $sync_status;
		}

		$asset_id       = trim( (string) ( $existing['asset_id'] ?? '' ) );
		$public_url     = trim( (string) ( $existing['public_url'] ?? '' ) );
		$last_synced_at = trim( (string) ( $existing['last_synced_at'] ?? '' ) );
		$last_hash      = trim( (string) ( $existing['last_synced_hash'] ?? '' ) );
		$uploaded_targets = isset( $existing['uploaded_targets'] ) && is_array( $existing['uploaded_targets'] ) ? $existing['uploaded_targets'] : [];

		// Re-upload existing scoped copies to the stable location before offloading.
		// Already offloaded files keep their remote references so they remain restorable.
		if ( is_file( (string) ( $existing['local_file_path'] ?? '' ) ) ) {
			foreach ( $uploaded_targets as $target ) {
				$target_path = trim( (string) ( $target['path'] ?? '' ) );
				if ( Smooth_CDN_Client::strip_playground_scope( $target_path ) !== $target_path ) {
					return 'pending';
				}
			}
		}

		if ( '' !== $asset_id || '' !== $public_url || '' !== $last_synced_at || '' !== $last_hash || ! empty( $uploaded_targets ) ) {
			return 'uploaded';
		}

		return '' !== $sync_status ? $sync_status : 'pending';
	}

	private function resolve_sync_status_for_file( $existing, string $filename ): string {
		if ( ! $this->client->is_supported_upload_file( $filename ) ) {
			return 'unsupported';
		}

		return $this->resolve_existing_sync_status( $existing, false );
	}

	private function resolve_sync_status_for_file_hash( $existing, string $filename, string $current_hash ): string {
		$status = $this->resolve_sync_status_for_file( $existing, $filename );
		if ( 'uploaded' !== $status || ! is_array( $existing ) ) {
			return $status;
		}

		$last_synced_hash = trim( (string) ( $existing['last_synced_hash'] ?? '' ) );
		if ( '' === $current_hash || '' === $last_synced_hash ) {
			return $status;
		}

		return hash_equals( $last_synced_hash, $current_hash ) ? $status : 'pending';
	}

	private function build_codebase_asset_bundle_hash( string $file_path, bool $is_protected, array &$file_hash_cache ): string {
		$file_hash = $this->get_file_hash_with_cache( $file_path, $file_hash_cache );
		if ( '' === $file_hash ) {
			return '';
		}

		return $this->build_sync_asset_bundle_hash(
			[
				[
					'variant_key' => 'original',
					'hash'        => $file_hash,
					'protected'   => $is_protected,
				],
			]
		);
	}

	private function build_unsupported_sync_state( string $filename ): array {
		return [
			'sync_status'      => 'unsupported',
			'asset_id'         => '',
			'public_url'       => '',
			'uploaded_targets' => [],
			'last_synced_at'   => '',
			'last_synced_hash' => '',
			'last_error'       => $this->client->build_unsupported_file_type_message( $filename ),
		];
	}

	private function should_rewrite_urls(): bool {
		return $this->settings->is_connected()
			&& in_array( $this->get_asset_mode(), [ 'sync_rewrite_urls', 'sync_rewrite_offload' ], true );
	}

	private function get_asset_mode(): string {
		$asset_mode = sanitize_key( (string) $this->settings->get( 'asset_mode', 'sync_only' ) );

		return in_array( $asset_mode, [ 'sync_only', 'sync_rewrite_urls', 'sync_rewrite_offload' ], true )
			? $asset_mode
			: 'sync_only';
	}

	private function get_attachment_source_url( int $attachment_id ): string {
		if ( $attachment_id <= 0 ) {
			return '';
		}

		$previous_state              = $this->suspend_url_rewrite;
		$this->suspend_url_rewrite   = true;
		$attachment_source_url       = wp_get_attachment_url( $attachment_id );
		$this->suspend_url_rewrite   = $previous_state;

		return is_string( $attachment_source_url ) ? trim( $attachment_source_url ) : '';
	}

	private function build_attachment_source_url_from_relative_path( string $relative_path ): string {
		$relative_path = wp_normalize_path( trim( $relative_path ) );
		if ( '' === $relative_path ) {
			return '';
		}

		$uploads = wp_get_upload_dir();
		$baseurl = isset( $uploads['baseurl'] ) ? untrailingslashit( (string) $uploads['baseurl'] ) : '';
		if ( '' === $baseurl ) {
			return '';
		}

		return $baseurl . '/' . str_replace( '%2F', '/', rawurlencode( ltrim( $relative_path, '/' ) ) );
	}

	private function build_upload_directory_from_relative_path( string $relative_path ): string {
		$relative_path = wp_normalize_path( trim( $relative_path ) );
		if ( '' === $relative_path ) {
			return '';
		}

		$uploads = wp_get_upload_dir();
		$baseurl = isset( $uploads['baseurl'] ) ? (string) $uploads['baseurl'] : '';
		$basepath = is_string( wp_parse_url( $baseurl, PHP_URL_PATH ) ) ? wp_normalize_path( (string) wp_parse_url( $baseurl, PHP_URL_PATH ) ) : '';
		$basepath = '' !== $basepath ? trim( $basepath, '/' ) : 'wp-content/uploads';
		$basepath = Smooth_CDN_Client::strip_playground_scope( $basepath );

		$relative_directory = wp_normalize_path( dirname( $relative_path ) );
		if ( '.' === $relative_directory || '' === $relative_directory ) {
			return $basepath;
		}

		return trim( trailingslashit( $basepath ) . trim( $relative_directory, '/' ), '/' );
	}

	private function filter_enqueued_asset_url( string $src, string $handle, string $scope ): string {
		if ( $this->suspend_url_rewrite || ! $this->should_rewrite_urls() ) {
			return $src;
		}

		$scope = sanitize_key( $scope );
		$src   = trim( $src );

		if ( '' === $src ) {
			return $src;
		}

		$item = $this->repository->find_enqueued_asset_by_source_url( $src, $scope );
		if ( ! is_array( $item ) && '' !== trim( $handle ) ) {
			$item = $this->find_enqueued_asset_by_handle( $handle, $scope );
		}

		if ( ! $this->is_rewriteable_asset_item( $item ) ) {
			return $src;
		}

		$public_url = $this->resolve_asset_public_url( $item );
		if ( '' === $public_url ) {
			return $src;
		}

		return $this->append_original_asset_query_args( $src, $public_url );
	}

	private function find_enqueued_asset_by_handle( string $handle, string $scope ): ?array {
		$handle = trim( $handle );
		$scope  = sanitize_key( $scope );

		if ( '' === $handle ) {
			return null;
		}

		foreach ( $this->repository->all() as $item ) {
			if ( sanitize_key( (string) ( $item['asset_kind'] ?? self::ASSET_KIND_MEDIA_ITEM ) ) !== self::ASSET_KIND_ENQUEUED_ASSET ) {
				continue;
			}

			if ( '' !== $scope && sanitize_key( (string) ( $item['source_scope'] ?? '' ) ) !== $scope ) {
				continue;
			}

			if ( trim( (string) ( $item['source_handle'] ?? '' ) ) === $handle ) {
				return $item;
			}
		}

		return null;
	}

	private function is_rewriteable_asset_item( $item ): bool {
		if ( ! is_array( $item ) || empty( $item['syncable'] ) ) {
			return false;
		}

		return 'uploaded' === $this->resolve_existing_sync_status( $item );
	}

	private function resolve_asset_public_url( array $item, string $filename = '' ): string {
		$resolved_filename = '' !== trim( $filename ) ? trim( $filename ) : trim( (string) ( $item['upload_filename'] ?? '' ) );
		if ( '' !== $resolved_filename ) {
			$target_url = $this->resolve_uploaded_target_public_url( $item, $resolved_filename );
			if ( '' !== $target_url ) {
				return $target_url;
			}

			if ( $this->is_scaled_image_filename( $resolved_filename ) ) {
				$original_url = $this->resolve_scaled_image_original_public_url( $item, $resolved_filename );
				if ( '' !== $original_url ) {
					return $original_url;
				}
			}

			$rebuilt_public_url = $this->client->build_public_asset_url(
				(string) ( $item['upload_path'] ?? '' ),
				$resolved_filename
			);
			if ( '' !== $rebuilt_public_url ) {
				return $rebuilt_public_url;
			}
		}

		$public_url = trim( (string) ( $item['public_url'] ?? '' ) );
		if ( '' !== $public_url && '' === $filename ) {
			return $public_url;
		}

		if ( '' === $resolved_filename ) {
			return '';
		}

		return $this->client->build_public_asset_url(
			(string) ( $item['upload_path'] ?? '' ),
			$resolved_filename
		);
	}

	private function resolve_uploaded_target_public_url( array $item, string $filename ): string {
		$filename = trim( $filename );
		if ( '' === $filename ) {
			return '';
		}

		$uploaded_targets = isset( $item['uploaded_targets'] ) && is_array( $item['uploaded_targets'] ) ? $item['uploaded_targets'] : [];
		foreach ( $uploaded_targets as $target ) {
			if ( ! is_array( $target ) ) {
				continue;
			}

			$target_filename = trim( (string) ( $target['filename'] ?? '' ) );
			if ( 0 !== strcasecmp( $target_filename, $filename ) ) {
				continue;
			}

			return $this->client->build_public_asset_url(
				(string) ( $target['path'] ?? $item['upload_path'] ?? '' ),
				$target_filename
			);
		}

		return '';
	}

	private function resolve_scaled_image_original_public_url( array $item, string $scaled_filename ): string {
		$original_filename = $this->resolve_original_filename_for_scaled_media_item( $item, $scaled_filename );
		if ( '' !== $original_filename ) {
			$target_url = $this->resolve_uploaded_target_public_url( $item, $original_filename );
			if ( '' !== $target_url ) {
				return $target_url;
			}
		}

		$public_url = trim( (string) ( $item['public_url'] ?? '' ) );
		if ( '' !== $public_url ) {
			return $public_url;
		}

		if ( '' === $original_filename ) {
			return '';
		}

		return $this->client->build_public_asset_url(
			(string) ( $item['upload_path'] ?? '' ),
			$original_filename
		);
	}

	private function resolve_original_filename_for_scaled_media_item( array $item, string $scaled_filename ): string {
		$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
		if ( $attachment_id > 0 ) {
			$metadata = wp_get_attachment_metadata( $attachment_id );
			if ( is_array( $metadata ) ) {
				$original_image = trim( (string) ( $metadata['original_image'] ?? '' ) );
				if ( '' !== $original_image ) {
					return $original_image;
				}
			}
		}

		$derived = preg_replace( '/-scaled(\.[^.]+)$/i', '$1', trim( $scaled_filename ) );

		return is_string( $derived ) ? trim( $derived ) : '';
	}

	private function is_admin_protected_media_item( $item ): bool {
		return is_admin()
			&& is_array( $item )
			&& sanitize_key( (string) ( $item['asset_kind'] ?? self::ASSET_KIND_MEDIA_ITEM ) ) === self::ASSET_KIND_MEDIA_ITEM
			&& ! empty( $item['is_protected'] );
	}

	private function get_lock_image_url(): string {
		return SMOOTH_CDN_CONNECTOR_URL . 'assets/images/lock.svg';
	}

	private function resolve_media_item_public_url_for_source_url( array $item, string $source_url ): string {
		if ( ! is_array( $item ) ) {
			return '';
		}

		$filename = $this->extract_filename_from_asset_url( $source_url );
		if ( '' === $filename ) {
			return $this->resolve_asset_public_url( $item );
		}

		return $this->resolve_asset_public_url( $item, $filename );
	}

	private function append_original_asset_query_args( string $original_url, string $target_url ): string {
		$original_query = wp_parse_url( $original_url, PHP_URL_QUERY );
		$fragment       = wp_parse_url( $original_url, PHP_URL_FRAGMENT );
		$query_args     = [];

		if ( is_string( $original_query ) && '' !== $original_query ) {
			parse_str( $original_query, $query_args );
		}

		if ( ! empty( $query_args ) ) {
			$target_url = add_query_arg( $query_args, $target_url );
		}

		if ( is_string( $fragment ) && '' !== $fragment ) {
			$target_url .= '#' . $fragment;
		}

		return $target_url;
	}

	private function maybe_append_admin_image_query_arg( string $url, int $attachment_id ): string {
		if (
			! is_admin()
			|| 'sync_rewrite_offload' !== $this->get_asset_mode()
			|| $attachment_id <= 0
			|| ! wp_attachment_is_image( $attachment_id )
			|| ! $this->is_media_preview_request()
		) {
			return $url;
		}

		return add_query_arg( 'no-usage-logs', '1', $url );
	}

	private function is_media_preview_request(): bool {
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? trim( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) ) : '';
		$request_basename = '';

		if ( '' !== $request_uri ) {
			$request_path     = (string) wp_parse_url( $request_uri, PHP_URL_PATH );
			$request_basename = strtolower( wp_basename( $request_path ) );
		}

		if ( in_array( $request_basename, [ 'upload.php', 'media.php' ], true ) ) {
			return true;
		}

		if ( 'post.php' === $request_basename && $this->is_attachment_edit_request() ) {
			return true;
		}

		if ( function_exists( 'get_current_screen' ) ) {
			$screen = get_current_screen();
			if ( is_object( $screen ) ) {
				$screen_base = isset( $screen->base ) ? sanitize_key( (string) $screen->base ) : '';
				$screen_id   = isset( $screen->id ) ? sanitize_key( (string) $screen->id ) : '';
				$screen_post_type = isset( $screen->post_type ) ? sanitize_key( (string) $screen->post_type ) : '';

				if (
					in_array( $screen_base, [ 'upload', 'media' ], true )
					|| in_array( $screen_id, [ 'upload', 'media' ], true )
					|| ( 'post' === $screen_base && 'attachment' === $screen_post_type )
				) {
					return true;
				}
			}
		}

		if ( wp_doing_ajax() ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only referer check used only to detect admin media preview context.
			$referer = wp_get_referer();
			if ( is_string( $referer ) && '' !== $referer ) {
				$referer_path     = (string) wp_parse_url( $referer, PHP_URL_PATH );
				$referer_basename = strtolower( wp_basename( $referer_path ) );

				if ( in_array( $referer_basename, [ 'upload.php', 'media.php' ], true ) ) {
					return true;
				}

				if ( 'post.php' === $referer_basename && $this->is_attachment_edit_request_from_url( $referer ) ) {
					return true;
				}
			}
		}

		return false;
	}

	private function is_attachment_edit_request(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check for the current admin screen context.
		$post_id = isset( $_GET['post'] ) ? absint( wp_unslash( $_GET['post'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check for the current admin screen context.
		$action  = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';

		return $post_id > 0
			&& 'edit' === $action
			&& 'attachment' === get_post_type( $post_id );
	}

	private function is_attachment_edit_request_from_url( string $url ): bool {
		$query   = (string) wp_parse_url( $url, PHP_URL_QUERY );
		$params  = [];

		if ( '' !== $query ) {
			parse_str( $query, $params );
		}

		$post_id = isset( $params['post'] ) ? absint( $params['post'] ) : 0;
		$action  = isset( $params['action'] ) ? sanitize_key( (string) $params['action'] ) : '';

		return $post_id > 0
			&& 'edit' === $action
			&& 'attachment' === get_post_type( $post_id );
	}

	private function rewrite_html_asset_urls( string $html ): string {
		if ( '' === trim( $html ) || ! class_exists( '\DOMDocument' ) ) {
			return $html;
		}

		libxml_use_internal_errors( true );
		$document = new \DOMDocument();
		$loaded   = $document->loadHTML(
			'<?xml encoding="utf-8" ?><div id="smoothcc-rewrite-root">' . $html . '</div>',
			LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
		);
		libxml_clear_errors();

		if ( ! $loaded ) {
			return $html;
		}

		$xpath = new \DOMXPath( $document );
		foreach ( $xpath->query( '//*[@src or @href or @srcset]' ) as $node ) {
			if ( ! $node instanceof \DOMElement ) {
				continue;
			}

			foreach ( [ 'src', 'href' ] as $attribute ) {
				if ( ! $node->hasAttribute( $attribute ) ) {
					continue;
				}

				$original_value = $node->getAttribute( $attribute );
				$rewritten      = $this->rewrite_single_asset_url( $original_value );
				if ( '' !== $rewritten && $rewritten !== $original_value ) {
					$node->setAttribute( $attribute, $rewritten );
				}
			}

			if ( $node->hasAttribute( 'srcset' ) ) {
				$node->setAttribute( 'srcset', $this->rewrite_srcset_attribute_value( $node->getAttribute( 'srcset' ) ) );
			}
		}

		$root = $document->getElementById( 'smoothcc-rewrite-root' );
		if ( ! $root ) {
			return $html;
		}

		$output = '';
		foreach ( $root->childNodes as $child ) {
			$output .= $document->saveHTML( $child );
		}

		return '' !== $output ? $output : $html;
	}

	private function rewrite_srcset_attribute_value( string $srcset ): string {
		$srcset = trim( $srcset );
		if ( '' === $srcset ) {
			return $srcset;
		}

		$parts = array_map( 'trim', explode( ',', $srcset ) );
		$rewritten_parts = [];

		foreach ( $parts as $part ) {
			if ( '' === $part ) {
				continue;
			}

			$segments    = preg_split( '/\s+/', $part, 2 );
			$source_url  = isset( $segments[0] ) ? trim( (string) $segments[0] ) : '';
			$descriptor  = isset( $segments[1] ) ? trim( (string) $segments[1] ) : '';
			$rewritten   = $this->rewrite_single_asset_url( $source_url );

			if ( '' === $rewritten ) {
				$rewritten = $source_url;
			}

			$rewritten_parts[] = '' !== $descriptor ? $rewritten . ' ' . $descriptor : $rewritten;
		}

		return implode( ', ', $rewritten_parts );
	}

	private function rewrite_single_asset_url( string $url ): string {
		$url = trim( $url );
		if ( '' === $url ) {
			return $url;
		}

		$item = $this->find_media_item_for_source_url( $url );
		if ( ! $this->is_rewriteable_asset_item( $item ) ) {
			return $url;
		}

		$public_url = $this->resolve_media_item_public_url_for_source_url( $item, $url );
		if ( '' === $public_url ) {
			return $url;
		}

		return $this->append_original_asset_query_args( $url, $public_url );
	}

	private function find_media_item_for_source_url( string $source_url ): ?array {
		$source_url = trim( $source_url );
		if ( '' === $source_url ) {
			return null;
		}

		$attachment_id = attachment_url_to_postid( $source_url );
		if ( $attachment_id > 0 ) {
			$item = $this->repository->find( $attachment_id );
			if ( is_array( $item ) ) {
				return $item;
			}
		}

		$relative_path = $this->extract_relative_upload_path_from_url( $source_url );
		$filename      = $this->extract_filename_from_asset_url( $source_url );
		if ( '' === $relative_path || '' === $filename ) {
			return null;
		}

		foreach ( $this->repository->all() as $item ) {
			if ( sanitize_key( (string) ( $item['asset_kind'] ?? self::ASSET_KIND_MEDIA_ITEM ) ) !== self::ASSET_KIND_MEDIA_ITEM ) {
				continue;
			}

			$item_relative_path = wp_normalize_path( trim( (string) ( $item['relative_path'] ?? '' ) ) );
			if ( $item_relative_path === $relative_path ) {
				return $item;
			}

			if ( $this->media_item_has_variant_filename( $item, $filename ) ) {
				$item_directory = wp_normalize_path( dirname( $item_relative_path ) );
				$url_directory  = wp_normalize_path( dirname( $relative_path ) );

				if ( '.' === $item_directory ) {
					$item_directory = '';
				}

				if ( '.' === $url_directory ) {
					$url_directory = '';
				}

				if ( $item_directory === $url_directory ) {
					return $item;
				}
			}
		}

		return null;
	}

	private function media_item_has_variant_filename( array $item, string $filename ): bool {
		$filename = trim( $filename );
		if ( '' === $filename ) {
			return false;
		}

		if ( $filename === trim( (string) ( $item['upload_filename'] ?? '' ) ) ) {
			return ! $this->is_scaled_image_filename( $filename );
		}

		$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
		if ( $attachment_id <= 0 ) {
			return false;
		}

		$metadata = wp_get_attachment_metadata( $attachment_id );
		if ( ! is_array( $metadata ) || empty( $metadata['sizes'] ) || ! is_array( $metadata['sizes'] ) ) {
			return false;
		}

		foreach ( $metadata['sizes'] as $size_meta ) {
			if ( ! is_array( $size_meta ) ) {
				continue;
			}

			if ( $filename === trim( (string) ( $size_meta['file'] ?? '' ) ) && ! $this->is_scaled_image_filename( $filename ) ) {
				return true;
			}
		}

		return false;
	}

	private function is_scaled_image_filename( string $filename ): bool {
		$filename = trim( wp_basename( $filename ) );
		if ( '' === $filename ) {
			return false;
		}

		return 1 === preg_match( '/-scaled\.[^.]+$/i', $filename );
	}

	private function extract_relative_upload_path_from_url( string $url ): string {
		$path = wp_parse_url( $url, PHP_URL_PATH );
		$path = is_string( $path ) ? wp_normalize_path( trim( $path ) ) : '';
		if ( '' === $path ) {
			return '';
		}

		$uploads = wp_get_upload_dir();
		$baseurl = isset( $uploads['baseurl'] ) ? (string) $uploads['baseurl'] : '';
		$basedir = isset( $uploads['basedir'] ) ? (string) $uploads['basedir'] : '';
		$basepath = is_string( wp_parse_url( $baseurl, PHP_URL_PATH ) ) ? wp_normalize_path( (string) wp_parse_url( $baseurl, PHP_URL_PATH ) ) : '';

		if ( '' !== $basepath && 0 === strpos( $path, $basepath ) ) {
			return ltrim( substr( $path, strlen( $basepath ) ), '/' );
		}

		if ( '' !== $basedir ) {
			$uploads_subdir = wp_normalize_path( trim( str_replace( wp_normalize_path( ABSPATH ), '', wp_normalize_path( $basedir ) ), '/' ) );
			if ( '' !== $uploads_subdir && false !== strpos( $path, '/' . $uploads_subdir . '/' ) ) {
				return ltrim( substr( $path, strpos( $path, '/' . $uploads_subdir . '/' ) + strlen( '/' . $uploads_subdir . '/' ) ), '/' );
			}
		}

		return ltrim( $path, '/' );
	}

	private function extract_filename_from_asset_url( string $url ): string {
		$path = wp_parse_url( $url, PHP_URL_PATH );
		$path = is_string( $path ) ? trim( $path ) : '';

		return '' !== $path ? wp_basename( $path ) : '';
	}

	private function extract_upload_directory_from_url_path( string $url_path ): string {
		$url_path = trim( str_replace( '\\', '/', $url_path ) );
		$url_path = Smooth_CDN_Client::strip_playground_scope( $url_path );
		if ( '' === $url_path ) {
			return '';
		}

		$directory = dirname( $url_path );
		if ( '.' === $directory || '/' === $directory ) {
			return '';
		}

		return trim( $directory, '/' );
	}

	private function immediate_selected_sync_transient_key( string $token ): string {
		return self::IMMEDIATE_SELECTED_SYNC_TRANSIENT_PREFIX . $token;
	}

	private function sync_cancelled_transient_key( string $owner ): string {
		return self::SYNC_CANCELLED_TRANSIENT_PREFIX . sanitize_key( $owner );
	}

	private function attachment_queue_transient_key( int $attachment_id ): string {
		return self::ATTACHMENT_QUEUE_TRANSIENT_PREFIX . $attachment_id;
	}

	private function attachment_metadata_sync_transient_key( int $attachment_id ): string {
		return self::ATTACHMENT_METADATA_SYNC_TRANSIENT_PREFIX . $attachment_id;
	}

	private function can_run_auto_sync(): bool {
		return $this->settings->is_connected() && $this->settings->get_bool( 'auto_sync_enabled', true );
	}

	private function mark_auto_sync_executed(): void {
		$timestamp = time();
		$this->settings->update(
			[
				'last_auto_sync'           => wp_date( 'Y-m-d H:i:s', $timestamp ),
				'last_auto_sync_timestamp' => $timestamp,
			]
		);
	}

	private function get_auto_sync_state(): ?array {
		$state = get_transient( self::AUTO_SYNC_STATE_TRANSIENT_KEY );

		return is_array( $state ) ? $state : null;
	}

	private function set_auto_sync_state( array $state ): void {
		set_transient( self::AUTO_SYNC_STATE_TRANSIENT_KEY, $state, 2 * HOUR_IN_SECONDS );
	}

	private function create_auto_sync_state(): array {
		$this->refresh_asset_indexes();

		$attachment_ids = $this->collect_syncable_media_ids();
		$token          = sanitize_key( wp_generate_password( 32, false, false ) );
		if ( '' === $token ) {
			$token = md5( uniqid( 'smoothcc_auto_sync_', true ) );
		}

		$state = [
			'token'         => $token,
			'remaining_ids' => array_values( array_map( 'intval', $attachment_ids ) ),
			'total'         => count( $attachment_ids ),
			'processed'     => 0,
			'synced'        => 0,
			'failed'        => 0,
			'skipped'       => 0,
			'errors'        => [],
			'started_at'    => time(),
		];

		$this->set_auto_sync_state( $state );

		return $state;
	}

	private function process_auto_sync_batch( array $state ): void {
		$remaining_ids = isset( $state['remaining_ids'] ) && is_array( $state['remaining_ids'] ) ? array_values( array_map( 'intval', $state['remaining_ids'] ) ) : [];
		if ( empty( $remaining_ids ) ) {
			delete_transient( self::AUTO_SYNC_STATE_TRANSIENT_KEY );
			return;
		}

		$token      = sanitize_key( (string) ( $state['token'] ?? '' ) );
		$lock_owner = 'auto_' . ( '' !== $token ? $token : md5( uniqid( 'smoothcc_auto_sync_', true ) ) );
		if ( ! $this->acquire_sync_lock( $lock_owner, 'auto_sync' ) ) {
			$this->schedule_next_auto_sync_batch( $token, MINUTE_IN_SECONDS );
			return;
		}

		$batch_ids = $this->select_auto_sync_batch_ids( $remaining_ids );
		if ( empty( $batch_ids ) ) {
			$batch_ids = [ (int) reset( $remaining_ids ) ];
		}

		$batch_map = array_fill_keys( array_map( 'intval', $batch_ids ), true );
		$state['remaining_ids'] = array_values(
			array_filter(
				$remaining_ids,
				static function ( int $attachment_id ) use ( $batch_map ): bool {
					return ! isset( $batch_map[ $attachment_id ] );
				}
			)
		);
		$this->set_auto_sync_state( $state );

		try {
			$summary = $this->sync_selected_media_items( $batch_ids, 'auto_sync' );
		} catch ( \Throwable $e ) {
			$summary = [
				'processed' => count( $batch_ids ),
				'synced'    => 0,
				'failed'    => count( $batch_ids ),
				'skipped'   => 0,
				'errors'    => [ $e->getMessage() ],
			];
		} finally {
			$this->release_sync_lock( $lock_owner );
		}

		if ( $this->is_sync_owner_cancelled( $lock_owner ) ) {
			return;
		}

		$pending_ids = array_values( array_intersect( $batch_ids, $summary['pending_ids'] ?? [] ) );
		$state['remaining_ids'] = array_values( array_unique( array_merge( $pending_ids, $state['remaining_ids'] ) ) );
		$state['processed'] += count( $batch_ids ) - count( $pending_ids );
		$state['synced']    += (int) ( $summary['synced'] ?? 0 );
		$state['failed']    += (int) ( $summary['failed'] ?? 0 );
		$state['skipped']   += (int) ( $summary['skipped'] ?? 0 );
		$state['errors']    = array_values( array_unique( array_merge( (array) ( $state['errors'] ?? [] ), array_values( (array) ( $summary['errors'] ?? [] ) ) ) ) );

		if ( empty( $state['remaining_ids'] ) ) {
			delete_transient( self::AUTO_SYNC_STATE_TRANSIENT_KEY );
			return;
		}

		$this->set_auto_sync_state( $state );
		$this->schedule_next_auto_sync_batch( $token, self::AUTO_SYNC_BATCH_DELAY );
	}

	private function select_auto_sync_batch_ids( array $attachment_ids ): array {
		$chunk            = [];
		$bytes            = 0;
		$chunk_asset_kind = '';
		$items            = $this->repository->find_by_ids( $attachment_ids );
		$items_by_id = [];

		foreach ( $items as $item ) {
			$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
			if ( 0 !== $attachment_id ) {
				$items_by_id[ $attachment_id ] = $item;
			}
		}

		foreach ( $attachment_ids as $attachment_id ) {
			$attachment_id = (int) $attachment_id;
			if ( 0 === $attachment_id ) {
				continue;
			}

			$item      = isset( $items_by_id[ $attachment_id ] ) && is_array( $items_by_id[ $attachment_id ] ) ? $items_by_id[ $attachment_id ] : [];
			$asset_kind = sanitize_key( (string) ( $item['asset_kind'] ?? self::ASSET_KIND_MEDIA_ITEM ) );
			$asset_kind = self::ASSET_KIND_ENQUEUED_ASSET === $asset_kind ? self::ASSET_KIND_ENQUEUED_ASSET : self::ASSET_KIND_MEDIA_ITEM;
			$file_path = trim( (string) ( $item['local_file_path'] ?? '' ) );
			$file_size = '' !== $file_path && is_file( $file_path ) ? (int) filesize( $file_path ) : (int) ( $item['file_size'] ?? 0 );
			$max_items = self::ASSET_KIND_ENQUEUED_ASSET === $asset_kind ? self::AUTO_SYNC_CODEBASE_BATCH_SIZE : self::AUTO_SYNC_BATCH_SIZE;
			// Keep background batches consistent with manual sync in Playground.
			if ( defined( 'USE_FETCH_FOR_REQUESTS' ) && USE_FETCH_FOR_REQUESTS ) {
				$max_items = 1;
			}

			if (
				! empty( $chunk )
				&& (
					$asset_kind !== $chunk_asset_kind
					|| count( $chunk ) >= $max_items
					|| ( $bytes + $file_size ) > self::AUTO_SYNC_BATCH_BYTES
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

	private function schedule_next_auto_sync_batch( string $token, int $delay ): void {
		$token = sanitize_key( $token );
		if ( '' === $token ) {
			return;
		}

		if ( false !== wp_next_scheduled( self::AUTO_SYNC_BATCH_HOOK, [ $token ] ) ) {
			return;
		}

		wp_schedule_single_event( time() + max( 1, $delay ), self::AUTO_SYNC_BATCH_HOOK, [ $token ] );
	}

	private function queue_debounced_attachment_metadata_sync( int $attachment_id, array $metadata ): bool {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 ) {
			return false;
		}

		$token         = 'metadata_' . $attachment_id;
		$payload_key   = $this->immediate_selected_sync_transient_key( $token );
		$metadata_key  = $this->attachment_metadata_sync_transient_key( $attachment_id );
		$metadata_hash = md5( wp_json_encode( $metadata ) ?: '' );

		$next_scheduled = wp_next_scheduled( self::IMMEDIATE_SELECTED_SYNC_HOOK, [ $token ] );
		if ( false !== $next_scheduled && get_transient( $metadata_key ) === $metadata_hash ) {
			return true;
		}

		if ( false !== $next_scheduled ) {
			wp_unschedule_event( $next_scheduled, self::IMMEDIATE_SELECTED_SYNC_HOOK, [ $token ] );
		}
		set_transient( $metadata_key, $metadata_hash, 15 * MINUTE_IN_SECONDS );
		set_transient(
			$payload_key,
			[
				'attachment_ids' => [ $attachment_id ],
				'trigger'        => 'attachment_upload',
				'metadata_sync'  => true,
				'metadata_hash'  => $metadata_hash,
			],
			15 * MINUTE_IN_SECONDS
		);
		$this->mark_attachment_sync_queued( $attachment_id );

		return (bool) wp_schedule_single_event( time() + self::ATTACHMENT_METADATA_SYNC_DELAY, self::IMMEDIATE_SELECTED_SYNC_HOOK, [ $token ] );
	}

	private function is_attachment_sync_queued( int $attachment_id ): bool {
		return false !== get_transient( $this->attachment_queue_transient_key( $attachment_id ) );
	}

	private function mark_attachment_sync_queued( int $attachment_id ): void {
		set_transient( $this->attachment_queue_transient_key( $attachment_id ), 1, 15 * MINUTE_IN_SECONDS );
	}

	private function clear_attachment_sync_queued( int $attachment_id ): void {
		delete_transient( $this->attachment_queue_transient_key( $attachment_id ) );
	}

	private function normalize_enqueued_scope_for_cleanup( string $scope ): string {
		$scope = sanitize_key( $scope );

		if ( 'scripts' === $scope ) {
			return 'script';
		}

		if ( 'styles' === $scope ) {
			return 'style';
		}

		return $scope;
	}

	private function resolve_auto_sync_recurrence(): string {
		$recurrence = sanitize_key( (string) $this->settings->get( 'auto_sync_frequency', 'hourly' ) );

		if ( ! in_array( $recurrence, self::AUTO_SYNC_RECURRENCES, true ) ) {
			$recurrence = 'hourly';
		}

		$schedules = wp_get_schedules();
		if ( ! is_array( $schedules ) || ! isset( $schedules[ $recurrence ] ) ) {
			return 'hourly';
		}

		return $recurrence;
	}

	private function run_enabled_assets_sync( string $trigger = 'manual_sync' ): array {
		$this->refresh_asset_indexes();

		$attachment_ids = $this->collect_syncable_media_ids();
		if ( empty( $attachment_ids ) ) {
			return [
				'processed' => 0,
				'synced'    => 0,
				'failed'    => 0,
				'skipped'   => 0,
				'errors'    => [],
			];
		}

		$summary = $this->sync_selected_media_items( $attachment_ids, $trigger );
		if ( ! empty( $summary['pending_ids'] ) ) {
			$this->queue_immediate_selected_sync( $summary['pending_ids'], $trigger );
		}

		return $summary;
	}
}
