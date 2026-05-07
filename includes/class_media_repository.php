<?php

namespace SmoothCDN\CDNConnector;

defined( 'ABSPATH' ) || exit;

class Media_Repository {
	public const OPTION_KEY = 'scdn_cdn_connector_media_store';

	public function all(): array {
		$items = get_option( self::OPTION_KEY, [] );
		if ( ! is_array( $items ) ) {
			return [];
		}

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
		foreach ( $this->all() as $item ) {
			if ( (int) ( $item['attachment_id'] ?? 0 ) === $attachment_id ) {
				return $item;
			}
		}

		return null;
	}

	public function find_enqueued_asset_by_path( string $relative_path, string $source_url = '' ): ?array {
		$relative_path      = wp_normalize_path( trim( $relative_path ) );
		$normalized_source  = $this->normalize_source_url( $source_url );

		if ( '' === $relative_path && '' === $normalized_source ) {
			return null;
		}

		foreach ( $this->all() as $item ) {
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

		foreach ( $this->all() as $item ) {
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

		return array_values(
			array_filter(
				$this->all(),
				static function ( array $item ) use ( $normalized ): bool {
					return isset( $normalized[ (int) ( $item['attachment_id'] ?? 0 ) ] );
				}
			)
		);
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

		$items        = $this->all();
		$index_by_id  = [];
		$now          = current_time( 'mysql' );

		foreach ( $items as $index => $item ) {
			$item_id = (int) ( $item['attachment_id'] ?? 0 );
			if ( 0 !== $item_id ) {
				$index_by_id[ $item_id ] = $index;
			}
		}

		foreach ( $entries as $attachment_id => $payload ) {
			$attachment_id = (int) $attachment_id;
			if ( 0 === $attachment_id || ! is_array( $payload ) ) {
				continue;
			}

			$existing = isset( $index_by_id[ $attachment_id ] ) ? $items[ $index_by_id[ $attachment_id ] ] : [];
			$item     = array_merge(
				[
					'attachment_id'   => $attachment_id,
					'asset_kind'      => 'media_item',
					'source_handle'   => '',
					'source_scope'    => '',
					'source_origin_key'   => '',
					'source_origin_type'  => '',
					'source_origin_label' => '',
					'title'           => '',
					'mime_type'       => '',
					'relative_path'   => '',
					'local_file_path' => '',
					'local_offloaded' => false,
					'upload_path'     => '',
					'upload_filename' => '',
					'file_size'       => 0,
					'is_protected'    => false,
					'syncable'        => true,
					'sync_status'     => 'pending',
					'asset_id'        => '',
					'public_url'      => '',
					'uploaded_targets'=> [],
					'last_synced_at'  => '',
					'last_synced_hash'=> '',
					'last_error'      => '',
					'updated_at'      => $now,
				],
				$existing,
				$payload
			);

			$item['attachment_id'] = $attachment_id;
			$item['is_protected']  = array_key_exists( 'is_protected', $item ) ? ! empty( $item['is_protected'] ) : false;
			$item['local_offloaded'] = array_key_exists( 'local_offloaded', $item ) ? ! empty( $item['local_offloaded'] ) : false;
			$item['syncable']      = array_key_exists( 'syncable', $item ) ? ! empty( $item['syncable'] ) : true;
			$item['updated_at']    = $now;

			if ( isset( $index_by_id[ $attachment_id ] ) ) {
				$items[ $index_by_id[ $attachment_id ] ] = $item;
			} else {
				$items[]                       = $item;
				$index_by_id[ $attachment_id ] = count( $items ) - 1;
			}
		}

		update_option( self::OPTION_KEY, array_values( $items ), false );
	}

	public function remove( int $attachment_id ): void {
		if ( 0 === $attachment_id ) {
			return;
		}

		$items = array_values(
			array_filter(
				$this->all(),
				static function ( array $item ) use ( $attachment_id ): bool {
					return (int) ( $item['attachment_id'] ?? 0 ) !== $attachment_id;
				}
			)
		);

		update_option( self::OPTION_KEY, $items, false );
	}

	public function set_syncable( int $attachment_id, bool $syncable ): void {
		$this->set_syncable_bulk( [ $attachment_id ], $syncable );
	}

	public function set_syncable_bulk( array $attachment_ids, bool $syncable ): int {
		$normalized = [];
		foreach ( $attachment_ids as $attachment_id ) {
			$attachment_id = (int) $attachment_id;
			if ( 0 !== $attachment_id ) {
				$normalized[ $attachment_id ] = true;
			}
		}

		if ( empty( $normalized ) ) {
			return 0;
		}

		$items   = $this->all();
		$updated = 0;

		foreach ( $items as &$item ) {
			$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
			if ( ! isset( $normalized[ $attachment_id ] ) ) {
				continue;
			}

			$item['syncable']   = $syncable;
			$item['updated_at'] = current_time( 'mysql' );
			++$updated;
		}
		unset( $item );

		update_option( self::OPTION_KEY, $items, false );

		return $updated;
	}

	public function set_protected_bulk( array $attachment_ids, bool $is_protected ): int {
		$normalized = [];
		foreach ( $attachment_ids as $attachment_id ) {
			$attachment_id = (int) $attachment_id;
			if ( 0 !== $attachment_id ) {
				$normalized[ $attachment_id ] = true;
			}
		}

		if ( empty( $normalized ) ) {
			return 0;
		}

		$items   = $this->all();
		$updated = 0;

		foreach ( $items as &$item ) {
			$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
			if ( ! isset( $normalized[ $attachment_id ] ) ) {
				continue;
			}

			$item['is_protected'] = $is_protected;
			$item['updated_at']   = current_time( 'mysql' );
			++$updated;
		}
		unset( $item );

		update_option( self::OPTION_KEY, $items, false );

		return $updated;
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

					$path     = trim( (string) ( $target['path'] ?? '' ) );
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

	public function reset_sync_state( array $attachment_ids = [] ): void {
		$normalized = [];
		foreach ( $attachment_ids as $attachment_id ) {
			$attachment_id = (int) $attachment_id;
			if ( 0 !== $attachment_id ) {
				$normalized[ $attachment_id ] = true;
			}
		}

		$items = $this->all();
		foreach ( $items as &$item ) {
			$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
			if ( ! empty( $normalized ) && ! isset( $normalized[ $attachment_id ] ) ) {
				continue;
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
		}
		unset( $item );

		update_option( self::OPTION_KEY, $items, false );
	}

	private function build_uploaded_asset_target( array $item ): ?array {
		$path         = trim( (string) ( $item['upload_path'] ?? '' ) );
		$filename     = trim( (string) ( $item['upload_filename'] ?? '' ) );
		$relative_path = wp_normalize_path( trim( (string) ( $item['relative_path'] ?? '' ) ) );

		if ( '' === $filename && '' !== $relative_path ) {
			$filename = wp_basename( $relative_path );
		}

		if ( '' === $path && '' !== $relative_path ) {
			$relative_directory = wp_normalize_path( dirname( $relative_path ) );
			$path               = '.' === $relative_directory ? '' : trim( $relative_directory, '/' );
		}

		if ( '' === $filename ) {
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
		$upload_path = trim( (string) ( $item['upload_path'] ?? '' ) );

		foreach ( $metadata['sizes'] as $size_meta ) {
			if ( ! is_array( $size_meta ) ) {
				continue;
			}

			$filename = trim( (string) ( $size_meta['file'] ?? '' ) );
			if ( '' === $filename ) {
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

	public function remove_by_asset_kind( string $asset_kind ): void {
		$asset_kind = sanitize_key( $asset_kind );
		if ( '' === $asset_kind ) {
			return;
		}

		$items = array_values(
			array_filter(
				$this->all(),
				static function ( array $item ) use ( $asset_kind ): bool {
					return sanitize_key( (string) ( $item['asset_kind'] ?? 'media_item' ) ) !== $asset_kind;
				}
			)
		);

		update_option( self::OPTION_KEY, $items, false );
	}

	public function remove_missing_by_asset_kind( string $asset_kind, array $attachment_ids_to_keep, string $source_scope = '' ): void {
		$asset_kind = sanitize_key( $asset_kind );
		if ( '' === $asset_kind ) {
			return;
		}

		$source_scope = sanitize_key( $source_scope );

		$keep_map = [];
		foreach ( $attachment_ids_to_keep as $attachment_id ) {
			$attachment_id = (int) $attachment_id;
			if ( 0 !== $attachment_id ) {
				$keep_map[ $attachment_id ] = true;
			}
		}

		$items = array_values(
			array_filter(
				$this->all(),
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
		);

		update_option( self::OPTION_KEY, $items, false );
	}

	public function disable_unsynced_items(): int {
		$items   = $this->all();
		$updated = 0;

		foreach ( $items as &$item ) {
			$status   = (string) ( $item['sync_status'] ?? '' );
			$asset_id = trim( (string) ( $item['asset_id'] ?? '' ) );

			if ( 'uploaded' === $status && '' !== $asset_id ) {
				continue;
			}

			if ( empty( $item['syncable'] ) && 'not_selected' === $status ) {
				continue;
			}

			$item['syncable']   = false;
			$item['sync_status'] = 'not_selected';
			$item['updated_at'] = current_time( 'mysql' );
			++$updated;
		}
		unset( $item );

		update_option( self::OPTION_KEY, $items, false );

		return $updated;
	}
}
