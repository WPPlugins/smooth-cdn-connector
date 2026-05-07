<?php

namespace SmoothCDN\CDNConnector;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( __NAMESPACE__ . '\\scdn_cdn_connector_array_get' ) ) {
	function scdn_cdn_connector_array_get( array $data, string $key, $default = null ) {
		return array_key_exists( $key, $data ) ? $data[ $key ] : $default;
	}
}
