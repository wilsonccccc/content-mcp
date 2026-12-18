<?php
/**
 * Plugin Name: Content MCP
 * Description: Read and edit WordPress posts and pages over MCP with OAuth.
 * Version: 1.0.0
 * Requires PHP: 8.5
 * Requires at least: 6.2
 * License: GPL-2.0-or-later
 * Text Domain: content-mcp
 */

defined( 'ABSPATH' ) || exit;

define( 'WPCMCP_PLUGIN_FILE', __FILE__ );
define( 'WPCMCP_VERSION', '1.0.0' );

require_once __DIR__ . '/includes/mcp.php';
register_activation_hook( __FILE__, 'wpcmcp_install' );

add_action( 'admin_menu', static function () {
    add_options_page( 'Content MCP', 'Content MCP', 'manage_options', 'content-mcp', static function () {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Administrator access required.', 'content-mcp' ) );
        }
        echo '<div class="wrap"><h1>Content MCP</h1>';
        wpcmcp_settings_section();
        echo '</div>';
    } );
} );
