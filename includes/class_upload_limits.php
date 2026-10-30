<?php

namespace SmoothCDN\CDNConnector;

defined( 'ABSPATH' ) || exit;

/** Keep native Media Library uploads aligned with the connected account. */
class Upload_Limits {
	private Settings $settings;
	public function __construct( Settings $settings ) { $this->settings = $settings; }

	public function hooks(): void {
		add_filter( 'upload_size_limit', [ $this, 'maximum_size' ], 100 );
		add_filter( 'wp_handle_upload_prefilter', [ $this, 'validate_file' ] );
		add_filter( 'wp_handle_sideload_prefilter', [ $this, 'validate_file' ] );
		add_filter( 'plupload_default_settings', [ $this, 'plupload_settings' ] );
		add_filter( 'plupload_init', [ $this, 'legacy_plupload_settings' ] );
		add_filter( 'plupload_default_params', [ $this, 'plupload_params' ] );
		add_action( 'load-async-upload.php', [ $this, 'upload_chunk' ], 0 );
		add_action( 'wp_ajax_upload-attachment', [ $this, 'upload_chunk' ], 0 );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_validation' ] );
		add_action( 'wp_enqueue_media', [ $this, 'enqueue_validation' ] );
	}

	public function limits(): array {
		$plan = strtolower( trim( (string) $this->settings->get( 'user_plan', 'free' ) ) );
		$id = is_numeric( $plan ) ? (int) $plan : ( [ 'free' => 0, 'starter' => 1, 'pro' => 2, 'enterprise' => 3 ][ $plan ] ?? 0 );
		$id = max( 0, min( 3, $id ) );
		return [ 'image' => [ 10, 50, 50, 100 ][ $id ] * MB_IN_BYTES,
			'audio' => [ 50, 100, 100, 100 ][ $id ] * MB_IN_BYTES,
			'video' => [ 50, 250, 500, 1024 ][ $id ] * MB_IN_BYTES,
			'other' => [ 100, 500, 1024, 5120 ][ $id ] * MB_IN_BYTES ];
	}

	private function file_types(): array {
		return [
			'image' => [ 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'ico', 'bmp', 'tif', 'tiff', 'heic', 'heif', 'jxl' ],
			'audio' => [ 'wav', 'aiff', 'aif', 'flac', 'mp3', 'ogg', 'oga', 'm4a', 'aac', 'opus', 'wma', 'alac', 'mid', 'midi' ],
			'video' => [ 'mp4', 'm4v', 'mov', 'webm', 'mkv', 'avi', 'mpeg', 'mpg', 'ogv', '3gp', '3g2', 'wmv', 'flv', 'm2ts', 'mts', 'vob' ],
		];
	}

	public function file_limit( string $name ): int {
		$extension = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		$limits = $this->limits();
		foreach ( $this->file_types() as $type => $extensions ) {
			if ( in_array( $extension, $extensions, true ) ) return $limits[ $type ];
		}
		return $limits['other'];
	}

	private function limit_message( int $bytes ): string {
		return sprintf( __( 'This file exceeds your Smooth Bundle limit of %s for this file type.', 'smooth-cdn-connector' ), size_format( $bytes ) );
	}

	public function enqueue_validation(): void {
		if ( ! $this->settings->is_connected() || PHP_INT_SIZE < 8 ) return;
		$script = 'assets/js/upload-limits.js';
		wp_enqueue_script( 'smoothcc-upload-limits', SMOOTH_CDN_CONNECTOR_URL . $script, [ 'plupload' ], (string) filemtime( SMOOTH_CDN_CONNECTOR_PATH . $script ), true );
	}

	public function maximum_size( $size ): int {
		if ( ! $this->settings->is_connected() || PHP_INT_SIZE < 8 ) return (int) $size;
		$maximum = max( $this->limits() );
		if ( is_multisite() && ! get_site_option( 'upload_space_check_disabled' ) ) $maximum = min( $maximum, get_upload_space_available() );
		return (int) $maximum;
	}

	public function validate_file( array $file ): array {
		if ( $this->settings->is_connected() && (int) ( $file['size'] ?? 0 ) > $this->file_limit( (string) ( $file['name'] ?? '' ) ) ) {
			$file['error'] = $this->limit_message( $this->file_limit( $file['name'] ) );
		}
		return $file;
	}

	private function chunk_size(): int {
		$upload = wp_convert_hr_to_bytes( ini_get( 'upload_max_filesize' ) );
		$post = wp_convert_hr_to_bytes( ini_get( 'post_max_size' ) );
		return max( 1024, min( 8 * MB_IN_BYTES, $upload > 0 ? (int) floor( $upload / 2 ) : 8 * MB_IN_BYTES, $post > 0 ? (int) floor( $post / 2 ) : 8 * MB_IN_BYTES ) );
	}

	public function legacy_plupload_settings( array $settings ): array {
		return $this->plupload_settings( $settings, true );
	}

	public function plupload_params( array $params ): array {
		if ( $this->settings->is_connected() && PHP_INT_SIZE >= 8 ) {
			$params['sbundle_upload_session'] = wp_generate_uuid4();
		}
		return $params;
	}

	public function plupload_settings( array $settings, bool $legacy = false ): array {
		if ( ! $this->settings->is_connected() || PHP_INT_SIZE < 8 ) return $settings;
		// The classic uploader expects an attachment ID from async-upload.php;
		// wp.media expects JSON from the AJAX upload-attachment action.
		if ( ! $legacy ) {
			$settings['url'] = admin_url( 'admin-ajax.php' );
			$settings['multipart_params']['action'] = 'upload-attachment';
		}
		$settings['chunk_size'] = $this->chunk_size() . 'b';
		$settings['max_retries'] = 2;
		$settings['filters']['max_file_size'] = $this->maximum_size( 0 ) . 'b';
		$limits = $this->limits();
		$rules = [ 'types' => [], 'default' => [ 'size' => $limits['other'], 'message' => $this->limit_message( $limits['other'] ) ] ];
		foreach ( $this->file_types() as $type => $extensions ) {
			$rules['types'][] = [ 'extensions' => $extensions, 'size' => $limits[ $type ], 'message' => $this->limit_message( $limits[ $type ] ) ];
		}
		// Run the per-type filter first so its specific message wins over the generic WP maximum.
		$settings['filters'] = [ 'smoothbundle_limits' => $rules ] + $settings['filters'];
		$settings['multipart_params'] = $this->plupload_params( $settings['multipart_params'] ?? [] );
		return $settings;
	}


	private function send_attachment( int $id ): void {
		if ( 'upload-attachment' === ( $_REQUEST['action'] ?? '' ) ) {
			wp_send_json_success( wp_prepare_attachment_for_js( $id ) );
		}
		header( 'Content-Type: text/plain; charset=' . get_option( 'blog_charset' ) );
		if ( ! empty( $_REQUEST['short'] ) ) {
			echo $id;
		} else {
			$type = sanitize_key( (string) ( $_REQUEST['type'] ?? 'file' ) );
			echo apply_filters( "async_upload_{$type}", $id );
		}
		exit;
	}

	private function upload_error( array $data, int $status = 200 ): void {
		if ( 'upload-attachment' === ( $_REQUEST['action'] ?? '' ) ) {
			wp_send_json_error( $data, $status );
		}
		status_header( $status );
		header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
		wp_admin_notice( esc_html( $data['message'] ), [ 'type' => 'error', 'additional_classes' => [ 'error-div' ] ] );
		exit;
	}

	public function upload_chunk(): void {
		if ( ! $this->settings->is_connected() || empty( $_REQUEST['sbundle_upload_session'] ) || (int) ( $_REQUEST['chunks'] ?? 0 ) < 2 ) return;
		check_ajax_referer( 'media-form' );
		$post_id = absint( $_REQUEST['post_id'] ?? 0 );
		if ( ! current_user_can( 'upload_files' ) || ( $post_id && ! current_user_can( 'edit_post', $post_id ) ) ) $this->upload_error( [ 'message' => 'You cannot upload files here.' ], 403 );
		$file = $_FILES['async-upload'] ?? [];
		$name = sanitize_file_name( wp_unslash( (string) ( $_REQUEST['name'] ?? $file['name'] ?? '' ) ) );
		$chunk = filter_var( $_REQUEST['chunk'] ?? null, FILTER_VALIDATE_INT );
		$chunks = filter_var( $_REQUEST['chunks'] ?? null, FILTER_VALIDATE_INT );
		if ( false === $chunk || false === $chunks || $chunk < 0 || $chunks < 2 || $chunk >= $chunks || $chunks > 100000 || ! $name || ! empty( $file['error'] ) || ! is_uploaded_file( $file['tmp_name'] ?? '' ) || (int) $file['size'] > $this->chunk_size() ) $this->upload_error( [ 'message' => 'Invalid upload part.' ], 400 );
		// Keep WP's file-type policy: files stored on the WP host must remain safe to serve.
		$type = wp_check_filetype( $name, get_allowed_mime_types() );
		if ( ! $type['type'] ) $this->upload_error( [ 'message' => 'This file type is not allowed by WordPress.' ], 400 );
		$key = 'smoothcc_chunk_' . hash( 'sha256', get_current_user_id() . '|' . (string) $_REQUEST['sbundle_upload_session'] . '|' . $name );
		$state = get_transient( $key );
		if ( is_array( $state ) && ! empty( $state['error'] ) ) $this->upload_error( [ 'code' => 'smoothbundle_file_size_limit', 'message' => $state['error'] ], 413 );
		if ( is_array( $state ) && ! empty( $state['attachment_id'] ) ) $this->send_attachment( (int) $state['attachment_id'] );
		if ( ! is_array( $state ) ) {
			if ( 0 !== $chunk ) $this->upload_error( [ 'message' => 'Upload session expired. Retry the file.' ], 409 );
			$temp = tempnam( get_temp_dir(), 'smoothcc-' );
			if ( ! $temp ) $this->upload_error( [ 'message' => 'Cannot create upload file.' ], 500 );
			$state = [ 'path' => $temp, 'next' => 0, 'size' => 0, 'chunks' => $chunks ];
			set_transient( $key, $state, DAY_IN_SECONDS );
			wp_schedule_single_event( time() + DAY_IN_SECONDS, 'smoothcc_expire_chunk_upload', [ $key, $temp ] );
		}
		$handle = fopen( $state['path'], 'c+b' );
		if ( ! $handle || ! flock( $handle, LOCK_EX ) ) $this->upload_error( [ 'message' => 'Cannot lock upload.' ], 409 );
		$state = get_transient( $key );
		if ( is_array( $state ) && ! empty( $state['error'] ) ) { fclose( $handle ); $this->upload_error( [ 'code' => 'smoothbundle_file_size_limit', 'message' => $state['error'] ], 413 ); }
		if ( is_array( $state ) && ! empty( $state['attachment_id'] ) ) { fclose( $handle ); $this->send_attachment( (int) $state['attachment_id'] ); }
		if ( ! is_array( $state ) || $chunks !== $state['chunks'] || $chunk > $state['next'] ) { fclose( $handle ); $this->upload_error( [ 'message' => 'Unexpected upload part.' ], 409 ); }
		if ( $chunk === $state['next'] ) {
			$next_size = $state['size'] + (int) $file['size'];
			if ( $next_size > min( $this->file_limit( $name ), $this->maximum_size( 0 ) ) ) {
				$message = $this->limit_message( min( $this->file_limit( $name ), $this->maximum_size( 0 ) ) );
				fclose( $handle ); unlink( $state['path'] );
				// Keep the terminal result for Plupload retries instead of reporting an expired session.
				set_transient( $key, [ 'error' => $message ], 10 * MINUTE_IN_SECONDS );
				$this->upload_error( [ 'code' => 'smoothbundle_file_size_limit', 'message' => $message ], 413 );
			}
			fseek( $handle, $state['size'] );
			$source = fopen( $file['tmp_name'], 'rb' );
			$copied = $source ? stream_copy_to_stream( $source, $handle ) : false;
			if ( is_resource( $source ) ) fclose( $source );
			if ( $copied !== (int) $file['size'] ) { ftruncate( $handle, $state['size'] ); fclose( $handle ); $this->upload_error( [ 'message' => 'Could not save upload part.' ], 500 ); }
			$state['next']++; $state['size'] = $next_size;
			set_transient( $key, $state, DAY_IN_SECONDS );
		}
		if ( $state['next'] < $chunks ) { fclose( $handle ); wp_send_json_success( [ 'chunk' => $chunk ] ); }
		$checked = wp_check_filetype_and_ext( $state['path'], $name );
		if ( ! $checked['type'] || ! $checked['ext'] ) { fclose( $handle ); unlink( $state['path'] ); delete_transient( $key ); $this->upload_error( [ 'message' => 'Invalid file contents.' ], 400 ); }
		$attachment = media_handle_sideload( [ 'name' => $name, 'tmp_name' => $state['path'], 'type' => $checked['type'], 'size' => $state['size'], 'error' => 0 ], $post_id );
		if ( ! is_wp_error( $attachment ) ) { $state['attachment_id'] = $attachment; set_transient( $key, $state, 10 * MINUTE_IN_SECONDS ); } else { delete_transient( $key ); }
		fclose( $handle );
		if ( is_file( $state['path'] ) ) unlink( $state['path'] );
		if ( is_wp_error( $attachment ) ) $this->upload_error( [ 'message' => $attachment->get_error_message(), 'filename' => $name ] );
		$this->send_attachment( (int) $attachment );
	}
}
