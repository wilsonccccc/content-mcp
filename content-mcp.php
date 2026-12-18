<?php
/**
 * Plugin Name: Content MCP
 * Description: Read and edit WordPress posts and pages over MCP with OAuth.
 * Version: 1.0.0
 * Requires PHP: 8.5
 * Requires at least: 6.2
 * Author: Ciprian Popescu
 * Author URI: https://getbutterfly.com/
 * License: GNU General Public License v3 or later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: content-mcp
 *
 * Copyright (C) 2026 Ciprian Popescu (getbutterfly@gmail.com)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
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
