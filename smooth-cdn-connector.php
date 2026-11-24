<?php
/*
 * Plugin Name:         Smooth CDN Connector
 * Plugin URI:          https://smoothbundle.com/cdn-connector
 * Description:         Connect your WordPress media library with Smooth Bundle and keep synced assets up to date.
 * Requires at least:   6.0
 * Requires PHP:        7.4
 * Author:              Smooth Bundle
 * Author URI:          https://smoothbundle.com
 * License:             GPL v2 or later
 * Text Domain:         smooth-cdn-connector
 *
 * Version:             1.5.11
 */

namespace SmoothCDN\CDNConnector;

defined( 'ABSPATH' ) || exit;

define( 'SMOOTH_CDN_CONNECTOR_PATH', plugin_dir_path( __FILE__ ) );
define( 'SMOOTH_CDN_CONNECTOR_URL', plugin_dir_url( __FILE__ ) );
define( 'SMOOTH_CDN_CONNECTOR_VERSION', '1.5.11' );
define( 'SMOOTH_CDN_CONNECTOR_TEXTDOMAIN', 'smooth-cdn-connector' );
define( 'SMOOTH_CDN_CONNECTOR_NONCE', 'smooth_cdn_connector_nonce' );

require __DIR__ . '/includes/autoload.php';

register_activation_hook( __FILE__, [ Plugin::class, 'activate' ] );
register_deactivation_hook( __FILE__, [ Plugin::class, 'deactivate' ] );

( new Plugin() )->boot();
