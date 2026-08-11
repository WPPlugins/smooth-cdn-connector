<?php

namespace SmoothCDN\CDNConnector;

defined( 'ABSPATH' ) || exit;

class Media_Repository {
	public const OPTION_KEY = 'scdn_cdn_connector_media_store';
	public const MEDIA_ITEM_META_KEY = '_smoothbundle_cdn_connector_media_item';

	private bool $media_items_migrated = false;

	public function all(): array {
		$this->maybe_migrate_media_items_to_postmeta();

		$items = array_merge(
			$this->load_option_items(),
			$this->load_media_item_meta_items()
		);

		$items = array_values(
			array_filter(
				$items,
				static function ( $item ): bool {
					return is_array( $item ) && ! empty( $item['attachment_id'] );
				}
			)
		);

		usort(
			$items,
			static function ( array $left, array $right ): int {
				$left_path  = (string) ( $left['relative_path'] ?? $left['title'] ?? '' );
				$right_path = (string) ( $right['relative_path'] ?? $right['title'] ?? '' );

				return strcasecmp( $left_path, $right_path );
			}
		);

		return $items;
	}

	public function find( int $attachment_id ): ?array {
		if ( 0 === $attachment_id ) {
			return null;
		}

		$this->maybe_migrate_media_items_to_postmeta();

		$item = $this->load_media_item_meta( $attachment_id );
		if ( is_array( $item ) ) {
			return $item;
		}

		foreach ( $this->load_option_items() as $item ) {
			if ( (int) ( $item['attachment_id'] ?? 0 ) === $attachment_id ) {
				return $item;
			}
		}

		return null;
	}

	public function find_enqueued_asset_by_path( string $relative_path, string $source_url = '' ): ?array {
		$relative_path     = wp_normalize_path( trim( $relative_path ) );
		$normalized_source = $this->normalize_source_url( $source_url );

		if ( '' === $relative_path && '' === $normalized_source ) {
			return null;
		}

		foreach ( $this->load_option_items() as $item ) {
			if ( sanitize_key( (string) ( $item['asset_kind'] ?? 'media_item' ) ) !== 'enqueued_asset' ) {
				continue;
			}

			$item_relative_path = wp_normalize_path( trim( (string) ( $item['relative_path'] ?? '' ) ) );
			$item_source_url    = $this->normalize_source_url( (string) ( $item['source_url'] ?? '' ) );

			if ( '' !== $relative_path && $item_relative_path === $relative_path ) {
				return $item;
			}

			if ( '' !== $normalized_source && $item_source_url === $normalized_source ) {
				return $item;
			}
		}

		return null;
	}

	public function find_enqueued_asset_by_source_url( string $source_url, string $source_scope = '' ): ?array {
		$normalized_source = $this->normalize_source_url( $source_url );
		$source_scope      = sanitize_key( $source_scope );

		if ( '' === $normalized_source ) {
			return null;
		}

		foreach ( $this->load_option_items() as $item ) {
			if ( sanitize_key( (string) ( $item['asset_kind'] ?? 'media_item' ) ) !== 'enqueued_asset' ) {
				continue;
			}

			if ( '' !== $source_scope && sanitize_key( (string) ( $item['source_scope'] ?? '' ) ) !== $source_scope ) {
				continue;
			}

			$item_source_url = $this->normalize_source_url( (string) ( $item['source_url'] ?? '' ) );
			if ( '' !== $item_source_url && $item_source_url === $normalized_source ) {
				return $item;
			}
		}

		return null;
	}

	public function find_by_ids( array $attachment_ids ): array {
		$normalized = [];
		foreach ( $attachment_ids as $attachment_id ) {
			$attachment_id = (int) $attachment_id;
			if ( 0 !== $attachment_id ) {
				$normalized[ $attachment_id ] = true;
			}
		}

		if ( empty( $normalized ) ) {
			return [];
		}

		$items = [];
		foreach ( array_keys( $normalized ) as $attachment_id ) {
			$item = $this->find( (int) $attachment_id );
			if ( is_array( $item ) ) {
				$items[] = $item;
			}
		}

		return $items;
	}

	public function find_by_source_origin_key( string $source_origin_key, string $asset_kind = '' ): array {
		$source_origin_key = sanitize_key( $source_origin_key );
		$asset_kind        = sanitize_key( $asset_kind );

		if ( '' === $source_origin_key ) {
			return [];
		}

		return array_values(
			array_filter(
				$this->all(),
				static function ( array $item ) use ( $source_origin_key, $asset_kind ): bool {
					if ( '' !== $asset_kind && sanitize_key( (string) ( $item['asset_kind'] ?? 'media_item' ) ) !== $asset_kind ) {
						return false;
					}

					return sanitize_key( (string) ( $item['source_origin_key'] ?? '' ) ) === $source_origin_key;
				}
			)
		);
	}

	public function find_ids_by_source_origin_key( string $source_origin_key, string $asset_kind = '' ): array {
		$ids = [];

		foreach ( $this->find_by_source_origin_key( $source_origin_key, $asset_kind ) as $item ) {
			$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
			if ( 0 !== $attachment_id ) {
				$ids[] = $attachment_id;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	public function upsert( int $attachment_id, array $payload ): void {
		$this->upsert_bulk(
			[
				$attachment_id => $payload,
			]
		);
	}

	public function upsert_bulk( array $entries ): void {
		if ( empty( $entries ) ) {
			return;
		}

		$this->maybe_migrate_media_items_to_postmeta();

		$option_items = $this->load_option_items();
		$index_by_id  = $this->index_items_by_attachment_id( $option_items );
		$now          = current_time( 'mysql' );

		foreach ( $entries as $attachment_id => $payload ) {
			$attachment_id = (int) $attachment_id;
			if ( 0 === $attachment_id || ! is_array( $payload ) ) {
				continue;
			}

			$asset_kind = sanitize_key( (string) ( $payload['asset_kind'] ?? ( $attachment_id > 0 ? 'media_item' : 'enqueued_asset' ) ) );
			if ( 'media_item' === $asset_kind && $attachment_id > 0 ) {
				$existing = $this->load_media_item_meta( $attachment_id );
				$item     = $this->normalize_item( $attachment_id, $payload, is_array( $existing ) ? $existing : [], $now );
				update_post_meta( $attachment_id, self::MEDIA_ITEM_META_KEY, $item );
				continue;
			}

			$existing = isset( $index_by_id[ $attachment_id ] ) ? $option_items[ $index_by_id[ $attachment_id ] ] : [];
			$item     = $this->normalize_item( $attachment_id, $payload, $existing, $now );
			$item['asset_kind'] = '' !== $asset_kind ? $asset_kind : 'enqueued_asset';

			if ( isset( $index_by_id[ $attachment_id ] ) ) {
				$option_items[ $index_by_id[ $attachment_id ] ] = $item;
			} else {
				$option_items[]                  = $item;
				$index_by_id[ $attachment_id ] = count( $option_items ) - 1;
			}
		}

		$this->save_option_items( $option_items );
	}

	public function remove( int $attachment_id ): void {
		if ( 0 === $attachment_id ) {
			return;
		}

		if ( $attachment_id > 0 ) {
			delete_post_meta( $attachment_id, self::MEDIA_ITEM_META_KEY );
			return;
		}

		$this->save_option_items(
			array_values(
				array_filter(
					$this->load_option_items(),
					static function ( array $item ) use ( $attachment_id ): bool {
						return (int) ( $item['attachment_id'] ?? 0 ) !== $attachment_id;
					}
				)
			)
		);
	}

	public function set_syncable( int $attachment_id, bool $syncable ): void {
		$this->set_syncable_bulk( [ $attachment_id ], $syncable );
	}

	public function set_syncable_bulk( array $attachment_ids, bool $syncable ): int {
		$normalized = $this->normalize_id_map( $attachment_ids );
		if ( empty( $normalized ) ) {
			return 0;
		}

		return $this->update_items(
			static function ( array $item ) use ( $normalized, $syncable ): ?array {
				$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
				if ( ! isset( $normalized[ $attachment_id ] ) ) {
					return null;
				}

				$item['syncable']   = $syncable;
				$item['updated_at'] = current_time( 'mysql' );

				return $item;
			}
		);
	}

	public function set_protected_bulk( array $attachment_ids, bool $is_protected ): int {
		$normalized = $this->normalize_id_map( $attachment_ids );
		if ( empty( $normalized ) ) {
			return 0;
		}

		return $this->update_items(
			static function ( array $item ) use ( $normalized, $is_protected ): ?array {
				$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
				if ( ! isset( $normalized[ $attachment_id ] ) ) {
					return null;
				}

				$item['is_protected'] = $is_protected;
				$item['updated_at']   = current_time( 'mysql' );

				return $item;
			}
		);
	}

	public function count_uploaded_assets(): int {
		$count = 0;

		foreach ( $this->all() as $item ) {
			if ( '' !== trim( (string) ( $item['asset_id'] ?? '' ) ) ) {
				++$count;
			}
		}

		return $count;
	}

	public function get_uploaded_asset_map( array $attachment_ids = [] ): array {
		$items = empty( $attachment_ids ) ? $this->all() : $this->find_by_ids( $attachment_ids );
		$map   = [];

		foreach ( $items as $item ) {
			$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
			$asset_id      = trim( (string) ( $item['asset_id'] ?? '' ) );

			if ( 0 === $attachment_id || '' === $asset_id ) {
				continue;
			}

			$map[ $attachment_id ] = $asset_id;
		}

		return $map;
	}

	public function get_uploaded_asset_targets( array $attachment_ids = [] ): array {
		$items   = empty( $attachment_ids ) ? $this->all() : $this->find_by_ids( $attachment_ids );
		$targets = [];

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$asset_id   = trim( (string) ( $item['asset_id'] ?? '' ) );
			$public_url = trim( (string) ( $item['public_url'] ?? '' ) );
			$status     = trim( (string) ( $item['sync_status'] ?? '' ) );
			$target_set = isset( $item['uploaded_targets'] ) && is_array( $item['uploaded_targets'] ) ? $item['uploaded_targets'] : [];

			if ( '' === $asset_id && '' === $public_url && 'uploaded' !== $status && empty( $target_set ) ) {
				continue;
			}

			if ( ! empty( $target_set ) ) {
				foreach ( $target_set as $target ) {
					if ( ! is_array( $target ) ) {
						continue;
					}

					$path     = $this->normalize_cdn_asset_directory_path( (string) ( $target['path'] ?? '' ) );
					$filename = trim( (string) ( $target['filename'] ?? '' ) );
					if ( '' === $filename ) {
						continue;
					}

					$targets[ $path . '|' . $filename ] = [
						'path'     => $path,
						'filename' => $filename,
					];
				}

				continue;
			}

			$target = $this->build_uploaded_asset_target( $item );
			if ( ! is_array( $target ) ) {
				continue;
			}

			$targets[ $target['path'] . '|' . $target['filename'] ] = $target;

			foreach ( $this->build_attachment_image_size_targets( $item ) as $variant_target ) {
				$targets[ $variant_target['path'] . '|' . $variant_target['filename'] ] = $variant_target;
			}
		}

		return array_values( $targets );
	}

	public function reset_sync_state( array $attachment_ids = [], bool $preserve_offloaded_uploads = false ): void {
		$normalized = $this->normalize_id_map( $attachment_ids );

		$this->update_items(
			static function ( array $item ) use ( $normalized, $preserve_offloaded_uploads ): ?array {
				$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
				if ( ! empty( $normalized ) && ! isset( $normalized[ $attachment_id ] ) ) {
					return null;
				}

				if ( $preserve_offloaded_uploads && ! empty( $item['local_offloaded'] ) && 'media_item' === sanitize_key( (string) ( $item['asset_kind'] ?? 'media_item' ) ) ) {
					$item['sync_status'] = ! empty( $item['syncable'] ) ? 'uploaded' : 'not_selected';
					$item['last_error']  = '';
					$item['updated_at']  = current_time( 'mysql' );

					return $item;
				}

				$item['sync_status']      = ! empty( $item['syncable'] ) ? 'pending' : 'not_selected';
				$item['asset_id']         = '';
				$item['local_offloaded']  = false;
				$item['public_url']       = '';
				$item['uploaded_targets'] = [];
				$item['last_synced_at']   = '';
				$item['last_synced_hash'] = '';
				$item['last_error']       = '';
				$item['updated_at']       = current_time( 'mysql' );

				return $item;
			}
		);
	}

	public function remove_by_asset_kind( string $asset_kind ): void {
		$asset_kind = sanitize_key( $asset_kind );
		if ( '' === $asset_kind ) {
			return;
		}

		if ( 'media_item' === $asset_kind ) {
			$this->delete_all_media_item_meta();
			return;
		}

		$this->save_option_items(
			array_values(
				array_filter(
					$this->load_option_items(),
					static function ( array $item ) use ( $asset_kind ): bool {
						return sanitize_key( (string) ( $item['asset_kind'] ?? 'media_item' ) ) !== $asset_kind;
					}
				)
			)
		);
	}

	public function remove_missing_by_asset_kind( string $asset_kind, array $attachment_ids_to_keep, string $source_scope = '' ): void {
		$asset_kind = sanitize_key( $asset_kind );
		if ( '' === $asset_kind ) {
			return;
		}

		$source_scope = sanitize_key( $source_scope );
		$keep_map     = $this->normalize_id_map( $attachment_ids_to_keep );

		if ( 'media_item' === $asset_kind ) {
			foreach ( $this->load_media_item_meta_items() as $item ) {
				$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
				if ( 0 !== $attachment_id && ! isset( $keep_map[ $attachment_id ] ) ) {
					delete_post_meta( $attachment_id, self::MEDIA_ITEM_META_KEY );
				}
			}
			return;
		}

		$this->save_option_items(
			array_values(
				array_filter(
					$this->load_option_items(),
					static function ( array $item ) use ( $asset_kind, $keep_map, $source_scope ): bool {
						$item_asset_kind = sanitize_key( (string) ( $item['asset_kind'] ?? 'media_item' ) );
						$item_id         = (int) ( $item['attachment_id'] ?? 0 );
						$item_scope      = sanitize_key( (string) ( $item['source_scope'] ?? '' ) );

						if ( $asset_kind !== $item_asset_kind ) {
							return true;
						}

						if ( '' !== $source_scope && $source_scope !== $item_scope ) {
							return true;
						}

						return isset( $keep_map[ $item_id ] );
					}
				)
			)
		);
	}

	public function disable_unsynced_items( string $asset_kind = '' ): int {
		$asset_kind = sanitize_key( $asset_kind );

		return $this->update_items(
			static function ( array $item ) use ( $asset_kind ): ?array {
				if ( '' !== $asset_kind && $asset_kind !== sanitize_key( (string) ( $item['asset_kind'] ?? 'media_item' ) ) ) {
					return null;
				}

				$status   = (string) ( $item['sync_status'] ?? '' );
				$asset_id = trim( (string) ( $item['asset_id'] ?? '' ) );

				if ( 'uploaded' === $status && '' !== $asset_id ) {
					return null;
				}

				if ( empty( $item['syncable'] ) && 'not_selected' === $status ) {
					return null;
				}

				$item['syncable']    = false;
				$item['sync_status'] = 'not_selected';
				$item['updated_at']  = current_time( 'mysql' );

				return $item;
			}
		);
	}

	public function enable_unsynced_items( string $asset_kind = '' ): int {
		$asset_kind = sanitize_key( $asset_kind );

		return $this->update_items(
			static function ( array $item ) use ( $asset_kind ): ?array {
				if ( '' !== $asset_kind && $asset_kind !== sanitize_key( (string) ( $item['asset_kind'] ?? 'media_item' ) ) ) {
					return null;
				}

				$status = (string) ( $item['sync_status'] ?? '' );

				if ( ! empty( $item['syncable'] ) && 'not_selected' !== $status ) {
					return null;
				}

				$item['syncable']    = true;
				$item['sync_status'] = 'not_selected' === $status ? 'pending' : $status;
				$item['updated_at']  = current_time( 'mysql' );

				return $item;
			}
		);
	}

	public function clear(): void {
		delete_option( self::OPTION_KEY );
		$this->delete_all_media_item_meta();
	}

	private function update_items( callable $callback ): int {
		$this->maybe_migrate_media_items_to_postmeta();

		$updated      = 0;
		$option_items = [];

		foreach ( $this->load_option_items() as $item ) {
			$new_item = $callback( $item );
			if ( is_array( $new_item ) ) {
				$item = $new_item;
				++$updated;
			}
			$option_items[] = $item;
		}
		$this->save_option_items( $option_items );

		foreach ( $this->load_media_item_meta_items() as $item ) {
			$new_item = $callback( $item );
			if ( ! is_array( $new_item ) ) {
				continue;
			}

			$attachment_id = (int) ( $new_item['attachment_id'] ?? 0 );
			if ( $attachment_id <= 0 ) {
				continue;
			}

			update_post_meta( $attachment_id, self::MEDIA_ITEM_META_KEY, $new_item );
			++$updated;
		}

		return $updated;
	}

	private function maybe_migrate_media_items_to_postmeta(): void {
		if ( $this->media_items_migrated ) {
			return;
		}
		$this->media_items_migrated = true;

		$stored = get_option( self::OPTION_KEY, [] );
		if ( ! is_array( $stored ) || empty( $stored ) ) {
			return;
		}

		$remaining = [];
		$changed   = false;

		foreach ( $stored as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
			$asset_kind    = sanitize_key( (string) ( $item['asset_kind'] ?? 'media_item' ) );
			if ( $attachment_id > 0 && 'media_item' === $asset_kind ) {
				$item['attachment_id'] = $attachment_id;
				$item['asset_kind']    = 'media_item';
				update_post_meta( $attachment_id, self::MEDIA_ITEM_META_KEY, $item );
				$changed = true;
				continue;
			}

			$remaining[] = $item;
		}

		if ( $changed ) {
			$this->save_option_items( $remaining );
		}
	}

	private function load_option_items(): array {
		$items = get_option( self::OPTION_KEY, [] );
		if ( ! is_array( $items ) ) {
			return [];
		}

		return array_values(
			array_filter(
				$items,
				static function ( $item ): bool {
					return is_array( $item )
						&& ! empty( $item['attachment_id'] )
						&& sanitize_key( (string) ( $item['asset_kind'] ?? 'media_item' ) ) !== 'media_item';
				}
			)
		);
	}

	private function save_option_items( array $items ): void {
		$items = array_values(
			array_filter(
				$items,
				static function ( $item ): bool {
					return is_array( $item )
						&& ! empty( $item['attachment_id'] )
						&& sanitize_key( (string) ( $item['asset_kind'] ?? 'media_item' ) ) !== 'media_item';
				}
			)
		);

		if ( empty( $items ) ) {
			delete_option( self::OPTION_KEY );
			return;
		}

		update_option( self::OPTION_KEY, $items, false );
	}

	private function load_media_item_meta_items(): array {
		$attachment_ids = get_posts(
			[
				'post_type'              => 'attachment',
				'post_status'            => 'any',
				'posts_per_page'         => -1,
				'fields'                 => 'ids',
				'meta_key'               => self::MEDIA_ITEM_META_KEY,
				'no_found_rows'          => true,
				'update_post_meta_cache' => true,
				'update_post_term_cache' => false,
			]
		);

		if ( ! is_array( $attachment_ids ) || empty( $attachment_ids ) ) {
			return [];
		}

		$items = [];
		foreach ( $attachment_ids as $attachment_id ) {
			$item = $this->load_media_item_meta( (int) $attachment_id );
			if ( is_array( $item ) ) {
				$items[] = $item;
			}
		}

		return $items;
	}

	private function load_media_item_meta( int $attachment_id ): ?array {
		if ( $attachment_id <= 0 ) {
			return null;
		}

		$item = get_post_meta( $attachment_id, self::MEDIA_ITEM_META_KEY, true );
		if ( ! is_array( $item ) ) {
			return null;
		}

		$item['attachment_id'] = $attachment_id;
		$item['asset_kind']    = 'media_item';

		return $item;
	}

	private function delete_all_media_item_meta(): void {
		global $wpdb;

		delete_metadata( 'post', 0, self::MEDIA_ITEM_META_KEY, '', true );

		if ( isset( $wpdb ) ) {
			wp_cache_delete( 'last_changed', 'posts' );
		}
	}

	private function normalize_item( int $attachment_id, array $payload, array $existing, string $now ): array {
		$item = array_merge(
			[
				'attachment_id'        => $attachment_id,
				'asset_kind'           => $attachment_id > 0 ? 'media_item' : 'enqueued_asset',
				'source_handle'        => '',
				'source_scope'         => '',
				'source_origin_key'    => '',
				'source_origin_type'   => '',
				'source_origin_label'  => '',
				'title'                => '',
				'mime_type'            => '',
				'relative_path'        => '',
				'local_file_path'      => '',
				'local_offloaded'      => false,
				'upload_path'          => '',
				'upload_filename'      => '',
				'file_size'            => 0,
				'is_protected'         => false,
				'syncable'             => true,
				'sync_status'          => 'pending',
				'asset_id'             => '',
				'public_url'           => '',
				'uploaded_targets'     => [],
				'last_synced_at'       => '',
				'last_synced_hash'     => '',
				'file_hash_cache'      => [],
				'last_error'           => '',
				'updated_at'           => $now,
			],
			$existing,
			$payload
		);

		$item['attachment_id']    = $attachment_id;
		$item['is_protected']     = array_key_exists( 'is_protected', $item ) ? ! empty( $item['is_protected'] ) : false;
		$item['local_offloaded']  = array_key_exists( 'local_offloaded', $item ) ? ! empty( $item['local_offloaded'] ) : false;
		$item['syncable']         = array_key_exists( 'syncable', $item ) ? ! empty( $item['syncable'] ) : true;
		$item['uploaded_targets'] = isset( $item['uploaded_targets'] ) && is_array( $item['uploaded_targets'] ) ? array_values( $item['uploaded_targets'] ) : [];
		$item['file_hash_cache']  = isset( $item['file_hash_cache'] ) && is_array( $item['file_hash_cache'] ) ? $item['file_hash_cache'] : [];
		$item['updated_at']       = $now;

		return $item;
	}

	private function index_items_by_attachment_id( array $items ): array {
		$index_by_id = [];

		foreach ( $items as $index => $item ) {
			$item_id = (int) ( $item['attachment_id'] ?? 0 );
			if ( 0 !== $item_id ) {
				$index_by_id[ $item_id ] = $index;
			}
		}

		return $index_by_id;
	}

	private function normalize_id_map( array $attachment_ids ): array {
		$normalized = [];

		foreach ( $attachment_ids as $attachment_id ) {
			$attachment_id = (int) $attachment_id;
			if ( 0 !== $attachment_id ) {
				$normalized[ $attachment_id ] = true;
			}
		}

		return $normalized;
	}

	private function build_uploaded_asset_target( array $item ): ?array {
		$path          = $this->normalize_cdn_asset_directory_path( (string) ( $item['upload_path'] ?? '' ) );
		$filename      = trim( (string) ( $item['upload_filename'] ?? '' ) );
		$relative_path = wp_normalize_path( trim( (string) ( $item['relative_path'] ?? '' ) ) );

		if ( '' === $filename && '' !== $relative_path ) {
			$filename = wp_basename( $relative_path );
		}

		if ( '' === $path && '' !== $relative_path ) {
			$relative_directory = wp_normalize_path( dirname( $relative_path ) );
			$path               = '.' === $relative_directory ? '/' : $this->normalize_cdn_asset_directory_path( $relative_directory );
		}

		if ( '' === $filename ) {
			return null;
		}
		if ( $this->is_scaled_image_filename( $filename ) ) {
			return null;
		}

		return [
			'path'     => $path,
			'filename' => $filename,
		];
	}

	private function build_attachment_image_size_targets( array $item ): array {
		$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
		if ( $attachment_id <= 0 || ! wp_attachment_is_image( $attachment_id ) ) {
			return [];
		}

		$metadata = wp_get_attachment_metadata( $attachment_id );
		if ( ! is_array( $metadata ) || empty( $metadata['sizes'] ) || ! is_array( $metadata['sizes'] ) ) {
			return [];
		}

		$targets     = [];
		$upload_path = $this->normalize_cdn_asset_directory_path( (string) ( $item['upload_path'] ?? '' ) );

		foreach ( $metadata['sizes'] as $size_meta ) {
			if ( ! is_array( $size_meta ) ) {
				continue;
			}

			$filename = trim( (string) ( $size_meta['file'] ?? '' ) );
			if ( '' === $filename ) {
				continue;
			}
			if ( $this->is_scaled_image_filename( $filename ) ) {
				continue;
			}

			$targets[] = [
				'path'     => $upload_path,
				'filename' => $filename,
			];
		}

		return $targets;
	}

	private function normalize_source_url( string $source_url ): string {
		$normalized = strtolower( trim( $source_url ) );
		$normalized = strtok( $normalized, '?' );

		return is_string( $normalized ) ? $normalized : '';
	}

	private function normalize_cdn_asset_directory_path( string $path ): string {
		$path = trim( wp_normalize_path( $path ) );
		if ( '' === $path || '/' === $path ) {
			return '/';
		}

		return preg_replace( '#/+#', '/', '/' . trim( $path, '/' ) . '/' ) ?: '/';
	}

	private function is_scaled_image_filename( string $filename ): bool {
		$filename = trim( wp_basename( $filename ) );
		if ( '' === $filename ) {
			return false;
		}

		return 1 === preg_match( '/-scaled\.[^.]+$/i', $filename );
	}
}
