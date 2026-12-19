# Build a WordPress MCP plugin from scratch
[![Indexed on TensorBlock MCP Index](https://mcp-index.tensorblock.co/v1/servers/github-wolffe-content-mcp-6e8e07ec/badge.svg)](https://www.tensorblock.co/mcp/servers/github-wolffe-content-mcp-6e8e07ec)


Build an MCP server for WordPress posts and pages. Start with eight editing tools, then choose whether connected clients can publish, move items to Trash, restore drafts or permanently delete content. Configure access to custom fields, categories, tags and featured images.

The plugin is called **Content MCP**. It runs in PHP on your site. Your MCP client supplies the AI model and sends structured requests. WordPress authenticates the user and decides which changes are allowed. You do not need a model API key in WordPress, Composer packages or a separate server process.

| Action | Posts | Pages |
| --- | --- | --- |
| Find editable items | `list_posts` | `list_pages` |
| Read one item with its raw body | `get_post` | `get_page` |
| Create a draft | `create_post` | `create_page` |
| Change an existing item | `update_post` | `update_page` |
| Publish immediately | `publish_post` | `publish_page` |
| Return to draft | `draft_post` | `draft_page` |
| Move to Trash | `trash_post` | `trash_page` |
| Restore as a draft | `restore_post` | `restore_page` |
| Permanently delete from Trash | `delete_post` | `delete_page` |
| Find category and tag IDs | `terms_post` | `terms_page` |

The first four pairs are available once you connect. The remaining tools appear only when enabled. The create, get and update tools also handle optional fields. The plugin uses your site’s existing taxonomies. Most sites assign categories and tags to posts only.

> **Start on staging.** This example accepts raw HTML, including scripts. Only connect trusted clients and use test content. Keep live edits disabled while you learn. Anyone with a valid grant can use the tools within the connected account’s permissions.

## 01 / Set up the project

Use an HTTPS WordPress site with working permalinks. This build declares WordPress 6.2+ and PHP 8.5+. Use InnoDB for the content, metadata, taxonomy and comment tables and enable revisions for both content types. You need administrator access for setup and an MCP client that supports remote HTTP, OAuth with PKCE and dynamic client registration.

Create this folder under `wp-content/plugins/`. Each **Full file** panel below contains the entire file to save at that path. Copy the file once, including its opening PHP tag. The short examples outside the panels explain the code or show requests. Finish all eight files before activating the plugin.

```text
content-mcp/
├── content-mcp.php
├── includes/
│   ├── mcp-admin.php
│   ├── fields.php
│   ├── tools.php
│   ├── save.php
│   ├── mcp-oauth.php
│   └── mcp.php
└── uninstall.php
```

The ZIP also includes `LICENSE.txt` with the full [GNU GPL v3 text](https://www.gnu.org/licenses/gpl-3.0.txt).

Already have the completed ZIP? Upload it on staging and jump to step 8 to run the exercises. Use steps 2–7 to trace each request.

## 02 / Register the plugin

Create `content-mcp.php`. WordPress reads the plugin header to identify your plugin. The two constants give the other files the plugin path and server version. The entry point loads the router, which loads the rest of the code.

The [activation hook](https://developer.wordpress.org/reference/functions/register_activation_hook/) prepares storage. The [Settings menu callback](https://developer.wordpress.org/reference/functions/add_options_page/) renders the form only for users who can manage options. Keep the route loader outside the admin callback so requests from an MCP client also reach it.


<details>
<summary>Full file · content-mcp.php</summary>

```php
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
```

</details>

**Check your work.** Run `php -l content-mcp.php` in the plugin folder. You can lint each file as you add it without loading WordPress.

## 03 / Add settings and storage

Create `includes/mcp-admin.php`. Begin with two switches, both off. **Enable MCP connector** makes the endpoints available. **Allow updates to published posts and pages** permits confirmed edits to content whose status is `publish`. The first switch alone still lets an authorised user create and edit drafts.

### Configure the optional permissions

In **Settings → Content MCP → Advanced settings**, choose only the actions your clients need. They are off by default. These settings apply to all connected accounts, subject to their own WordPress capabilities. There are separate switches for publishing, reverting to draft, trashing, restoring, permanent deletion, assigning categories and tags, managing featured images, and reading, writing or deleting custom fields.

Adding a permission or enabling live edits revokes existing grants. If your installation previously used a list of selected fields, turn the custom field switches back on and save to authorise broader access. Reconnect and review the consent screen. After removing access, refresh the client’s tool list. The server checks its current settings on each call even if the client kept an older schema.

The install function uses WordPress’s table prefix and creates three tables. Trace the data for one connection through them.

| Table suffix | What it holds |
| --- | --- |
| `wpcmcp_clients` | Client ID, display name, approved callbacks and request counters |
| `wpcmcp_grants` | User, client, resource, callback, PKCE challenge, token hashes and expiry times |
| `wpcmcp_audit` | Time, user, client, tool, content ID and outcome |

The form posts to `admin-post.php`. The save handler checks the administrator capability and nonce, validates redirect URLs and checks HTTPS and database readiness. Disabling the connector in the form revokes its grants. The daily cleanup job removes expired grants and audit entries older than 90 days.


<details>
<summary>Full file · includes/mcp-admin.php</summary>

```php
<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

add_action( 'admin_init', 'wpcmcp_install' );
add_action( 'admin_post_wpcmcp_settings', 'wpcmcp_save_settings' );
add_action( 'wpcmcp_cleanup', 'wpcmcp_cleanup' );
register_deactivation_hook( WPCMCP_PLUGIN_FILE, 'wpcmcp_deactivate' );

const WPCMCP_CODEX_CALLBACK = 'http://127.0.0.1:34819/callback';

function wpcmcp_permissions() {
    return array(
        'publish' => 'Publish drafts and pending items',
        'draft' => 'Revert content to draft',
        'trash' => 'Move content to Trash',
        'restore' => 'Restore from Trash as a draft',
        'delete' => 'Permanently delete items already in Trash',
        'terms' => 'Look up and assign existing categories and tags',
        'featured_image' => 'Set or remove featured images',
        'read_meta' => 'Read custom fields',
        'edit_meta' => 'Add or update custom fields',
        'delete_meta' => 'Delete custom fields',
        'protected_meta' => 'Include protected custom fields (administrators only)',
        'complex_meta' => 'Include arrays, objects and repeated custom fields',
    );
}

function wpcmcp_settings() {
    $settings = get_option( 'wpcmcp_settings', array() );
    // A grant for selected keys did not authorise access to every field.
    if ( isset( $settings['meta_keys'] ) ) {
        $settings['read_meta'] = $settings['edit_meta'] = $settings['delete_meta'] = false;
        unset( $settings['meta_keys'] );
    }
    return $settings + array(
        'enabled' => false, 'published' => false,
        'callbacks' => array(
            'https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback',
            'https://chatgpt.com/connector_platform_oauth_redirect', WPCMCP_CODEX_CALLBACK,
        ),
    ) + array_fill_keys( array_keys( wpcmcp_permissions() ), false );
}

function wpcmcp_install() {
    global $wpdb;
    if ( '1' !== get_option( 'wpcmcp_schema' ) ) {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $prefix = $wpdb->prefix . 'wpcmcp_';
        $collate = $wpdb->get_charset_collate();
        $schemas = array(
            'clients' => "id char(32) NOT NULL,
                name varchar(120) NOT NULL,
                callbacks text NOT NULL,
                created bigint unsigned NOT NULL,
                window_id bigint unsigned NOT NULL DEFAULT 0,
                requests int unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY  (id)",
            'grants' => "id char(32) NOT NULL,
                client char(32) NOT NULL,
                user_id bigint unsigned NOT NULL,
                resource text NOT NULL,
                callback text NOT NULL,
                challenge char(43) NOT NULL,
                code_hash char(64) DEFAULT NULL,
                access_hash char(64) DEFAULT NULL,
                refresh_hash char(64) DEFAULT NULL,
                access_until bigint unsigned NOT NULL DEFAULT 0,
                expires bigint unsigned NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY code_hash (code_hash),
                UNIQUE KEY access_hash (access_hash),
                KEY client (client),
                KEY user_id (user_id),
                KEY expires (expires)",
            'audit' => "id bigint unsigned NOT NULL AUTO_INCREMENT,
                created datetime NOT NULL,
                user_id bigint unsigned NOT NULL,
                client char(32) NOT NULL,
                tool varchar(20) NOT NULL,
                content_id bigint unsigned NOT NULL,
                result varchar(48) NOT NULL,
                PRIMARY KEY  (id),
                KEY created (created)",
        );
        foreach ( $schemas as $name => $columns ) {
            $table = $prefix . $name;
            dbDelta( "CREATE TABLE $table (\n$columns\n) ENGINE=InnoDB $collate;" );
            if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { return; }
        }
        update_option( 'wpcmcp_schema', '1', false );
    }
    if ( ! wp_next_scheduled( 'wpcmcp_cleanup' ) ) {
        wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'wpcmcp_cleanup' );
    }
}

function wpcmcp_deactivate() {
    wp_clear_scheduled_hook( 'wpcmcp_cleanup' );
}

function wpcmcp_cleanup() {
    global $wpdb;
    $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}wpcmcp_grants WHERE expires <= %d", time() ) );
    $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}wpcmcp_audit WHERE created < %s", gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS ) ) );
    $wpdb->query( $wpdb->prepare( "DELETE c FROM {$wpdb->prefix}wpcmcp_clients c LEFT JOIN {$wpdb->prefix}wpcmcp_grants g ON c.id=g.client WHERE g.id IS NULL AND c.created < %d", time() - 90 * DAY_IN_SECONDS ) );
}

add_action( 'admin_head-settings_page_content-mcp', static function () {
    ?>
    <style>
        .wpcmcp-panel {
            max-width: 880px;
            margin: 20px 0;
            padding-inline: 20px;
            background: #fff;
            border: 1px solid #c3c4c7;
            border-radius: 4px;
            box-shadow: 0 1px 1px rgba(0,0,0,.04);
            overflow-wrap: anywhere;
        }
        .wpcmcp-panel > summary {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-inline: -20px;
            padding: 16px 20px;
            border-radius: inherit;
            color: #1d2327;
            font-size: 14px;
            font-weight: 600;
            line-height: 1.5;
            cursor: pointer;
            list-style: none;
        }
        .wpcmcp-panel > summary::-webkit-details-marker { display: none; }
        .wpcmcp-panel > summary:hover { background: #f6f7f7; }
        .wpcmcp-panel > summary:focus-visible { outline: 2px solid var(--wp-admin-theme-color, #2271b1); outline-offset: -2px; }
        .wpcmcp-panel > summary .dashicons { color: #50575e; }
        .wpcmcp-panel > summary::after {
            content: "";
            flex: 0 0 8px;
            height: 8px;
            margin-inline-start: auto;
            margin-inline-end: 4px;
            border: solid currentColor;
            border-width: 0 2px 2px 0;
            transform: translateY(-2px) rotate(45deg);
        }
        .wpcmcp-panel[open] { padding-bottom: 20px; }
        .wpcmcp-panel[open] > summary { border-bottom: 1px solid #dcdcde; border-radius: 4px 4px 0 0; margin-bottom: 16px; }
        .wpcmcp-panel[open] > summary::after { transform: translateY(2px) rotate(225deg); }
        .wpcmcp-panel fieldset { min-width: 0; margin: 20px 0; }
        .wpcmcp-panel textarea { margin-top: 6px; width: 100%; }
        .wpcmcp-panel .description { max-width: 80ch; margin: 8px 0 0; }
        .wpcmcp-panel .widefat { margin: 16px 0 0; min-width: 560px; }
        .wpcmcp-log { overflow-x: auto; }
    </style>
    <?php
} );

function wpcmcp_settings_section() {
    global $wpdb;
    $settings = wpcmcp_settings();
    $ready = '1' === get_option( 'wpcmcp_schema' );
    ?>
    <h2 id="wpcmcp-mcp"><?php esc_html_e( 'MCP connector', 'content-mcp' ); ?></h2>
    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
        <input type="hidden" name="action" value="wpcmcp_settings">
        <?php wp_nonce_field( 'wpcmcp_settings' ); ?>
        <p><label><input type="checkbox" name="enabled" value="1" <?php checked( $settings['enabled'] ); ?>> <?php esc_html_e( 'Enable MCP connector', 'content-mcp' ); ?></label></p>
        <p><?php esc_html_e( 'Add this MCP server URL in Claude, ChatGPT or Codex, then connect with your WordPress account.', 'content-mcp' ); ?>
        <code><?php echo esc_html( wpcmcp_url() ); ?></code></p>
        <details class="wpcmcp-panel">
            <summary><span class="dashicons dashicons-admin-settings" aria-hidden="true"></span><?php esc_html_e( 'Advanced settings', 'content-mcp' ); ?></summary>
            <p><label><input type="checkbox" name="published" value="1" <?php checked( $settings['published'] ); ?>> <?php esc_html_e( 'Allow updates to published posts and pages', 'content-mcp' ); ?></label></p>
            <fieldset>
                <legend><strong><?php esc_html_e( 'Additional permissions', 'content-mcp' ); ?></strong></legend>
                <?php foreach ( wpcmcp_permissions() as $key => $label ) { ?>
                    <p><label><input type="checkbox" name="permissions[<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( $settings[ $key ] ); ?> /> <?php echo esc_html( $label ); ?></label></p>
                <?php } ?>
                <p class="description"><?php esc_html_e( 'Protected and complex access extend the read, edit and delete permissions above. Check for private data before enabling them. Adding permissions disconnects existing clients for fresh consent.', 'content-mcp' ); ?></p>
                <p class="description"><?php esc_html_e( 'Reverting or trashing published content also requires published updates. The client supplies confirmation flags. Require human approval for write calls in the client.', 'content-mcp' ); ?></p>
            </fieldset>
            <label><?php esc_html_e( 'Allowed redirect URLs (one per line)', 'content-mcp' ); ?><br>
            <textarea name="callbacks" rows="4" class="large-text"><?php echo esc_textarea( implode( "\n", $settings['callbacks'] ) ); ?></textarea></label>
            <p class="description"><?php esc_html_e( 'If ChatGPT shows a connection-specific redirect URL, add it exactly as displayed. For local Codex, set oauth.callback_port to 34819 for this MCP server.', 'content-mcp' ); ?></p>
        </details>
        <?php submit_button( __( 'Save connector settings', 'content-mcp' ), 'secondary', 'save' ); ?>
    </form>
    <?php
    if ( ! $ready ) {
        echo '<p>' . esc_html__( 'Connector database tables are unavailable. Check WordPress database permissions.', 'content-mcp' ) . '</p>';
        return;
    }
    $clients = $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT c.id,c.name,g.user_id FROM {$wpdb->prefix}wpcmcp_clients c JOIN {$wpdb->prefix}wpcmcp_grants g ON g.client=c.id WHERE g.refresh_hash IS NOT NULL AND g.expires>%d ORDER BY c.name,g.user_id", time() ) );
    ?>
    <details class="wpcmcp-panel">
        <summary><span class="dashicons dashicons-list-view" aria-hidden="true"></span><?php esc_html_e( 'Connected clients and audit log', 'content-mcp' ); ?></summary>
    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
        <input type="hidden" name="action" value="wpcmcp_settings">
        <?php wp_nonce_field( 'wpcmcp_settings' ); ?>
        <?php foreach ( $clients as $client ) {
            $user = get_userdata( $client->user_id ); ?>
            <p><?php echo esc_html( $client->name . ' — ' . ( $user ? $user->user_login : $client->user_id ) ); ?>
            <button class="button" name="revoke" value="<?php echo esc_attr( $client->id . '/' . $client->user_id ); ?>"><?php esc_html_e( 'Revoke', 'content-mcp' ); ?></button></p>
        <?php } ?>
        <button class="button" name="revoke" value="all"><?php esc_html_e( 'Revoke all', 'content-mcp' ); ?></button>
    </form>
    <?php
    $page = max( 1, absint( $_GET['mcp_log_page'] ?? 1 ) );
    $rows = $wpdb->get_results( $wpdb->prepare( "SELECT a.*,c.name FROM {$wpdb->prefix}wpcmcp_audit a LEFT JOIN {$wpdb->prefix}wpcmcp_clients c ON a.client=c.id ORDER BY a.id DESC LIMIT 26 OFFSET %d", ( $page - 1 ) * 25 ) );
    echo '<div class="wpcmcp-log"><table class="widefat striped"><thead><tr>';
    foreach ( array( __( 'Time (UTC)', 'content-mcp' ), __( 'User ID', 'content-mcp' ), __( 'Client', 'content-mcp' ), __( 'Tool', 'content-mcp' ), __( 'Content ID', 'content-mcp' ), __( 'Result', 'content-mcp' ) ) as $label ) {
        echo '<th>' . esc_html( $label ) . '</th>';
    }
    echo '</tr></thead><tbody>';
    foreach ( array_slice( $rows, 0, 25 ) as $row ) {
        echo '<tr>';
        foreach ( array( $row->created, $row->user_id, $row->name ?? $row->client, $row->tool, $row->content_id, $row->result ) as $cell ) {
            echo '<td>' . esc_html( $cell ) . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
    if ( $page > 1 ) { echo '<a href="' . esc_url( add_query_arg( 'mcp_log_page', $page - 1 ) . '#wpcmcp-mcp' ) . '">' . esc_html__( 'Newer entries', 'content-mcp' ) . '</a> '; }
    if ( count( $rows ) > 25 ) { echo '<a href="' . esc_url( add_query_arg( 'mcp_log_page', $page + 1 ) . '#wpcmcp-mcp' ) . '">' . esc_html__( 'Older entries', 'content-mcp' ) . '</a>'; }
    echo '</details>';
}

function wpcmcp_save_settings() {
    global $wpdb;
    if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'Administrator access required.', 'content-mcp' ) ); }
    check_admin_referer( 'wpcmcp_settings' );
    $table = $wpdb->prefix . 'wpcmcp_grants';
    $revoke = $_POST['revoke'] ?? '';
    if ( 'all' === $revoke ) {
        $wpdb->query( "DELETE FROM $table" );
    } elseif ( is_string( $revoke ) && preg_match( '~^([a-f0-9]{32})/([1-9][0-9]*)$~D', $revoke, $match ) ) {
        $wpdb->delete( $table, array( 'client' => $match[1], 'user_id' => $match[2] ) );
    } elseif ( isset( $_POST['save'] ) && is_string( $_POST['callbacks'] ?? null ) ) {
        $callbacks = preg_split( '/\R/', trim( wp_unslash( $_POST['callbacks'] ) ), -1, PREG_SPLIT_NO_EMPTY );
        $callbacks = array_values( array_unique( array_map( 'trim', $callbacks ) ) );
        foreach ( $callbacks as $url ) {
            if ( WPCMCP_CODEX_CALLBACK === $url ) { continue; }
            $parts = wp_parse_url( $url );
            if ( ! filter_var( $url, FILTER_VALIDATE_URL ) || 'https' !== ( $parts['scheme'] ?? '' ) || isset( $parts['fragment'] ) || isset( $parts['user'] ) ) {
                wp_die( esc_html__( 'Use a complete HTTPS URL or the listed local Codex callback on each line.', 'content-mcp' ) );
            }
        }
        if ( isset( $_POST['enabled'] ) && ( ! is_ssl() || '1' !== get_option( 'wpcmcp_schema' ) ) ) {
            wp_die( esc_html__( 'HTTPS and the connector database tables are required.', 'content-mcp' ) );
        }
        $old = wpcmcp_settings();
        $next = array( 'enabled' => isset( $_POST['enabled'] ), 'published' => isset( $_POST['published'] ), 'callbacks' => $callbacks );
        $expanded = $next['published'] && ! $old['published'];
        foreach ( wpcmcp_permissions() as $key => $label ) {
            $next[ $key ] = '1' === ( $_POST['permissions'][ $key ] ?? '' );
            $expanded = $expanded || ( $next[ $key ] && ! $old[ $key ] );
        }
        if ( ( ! $next['enabled'] || $expanded ) && false === $wpdb->query( "DELETE FROM $table" ) ) {
            wp_die( esc_html__( 'Could not revoke existing grants. Settings were not changed.', 'content-mcp' ) );
        }
        update_option( 'wpcmcp_settings', $next, false );
    }
    wp_safe_redirect( admin_url( 'options-general.php?page=content-mcp' ) );
    exit;
}
```

</details>

**Check your work.** Follow the hidden action field in the form to its matching `admin_post_wpcmcp_settings` hook. Then find the defaults in `wpcmcp_settings()`. All permission switches should be false.

## 04 / Define the MCP tools

### Read and write optional fields

Create `includes/fields.php`. The plugin first checks the site settings and the item’s WordPress permissions. The field helpers support the following inputs.

| Field | How to use it |
| --- | --- |
| `meta` | Supply one value per field name. Enable complex fields for lists and objects. Omitted keys stay unchanged. Reading, editing and deleting have independent switches. |
| `meta_multi` | Supply an object mapping field names to complete, nonempty lists of separate metadata rows. |
| `delete_meta` | Supply a list of field names on update, plus `confirm_delete_meta: true`. A key cannot be set and removed in the same request. |
| `featured_image_id` | Supply an accessible Media Library image ID. Use 0 to remove the featured image. |
| `category_ids` | Replace assigned categories with existing numeric IDs. An empty list resets a post to the default category. |
| `tag_ids` | Replace assigned tags with existing numeric IDs. An empty list removes all tags. |

The connector [discovers existing keys](https://developer.wordpress.org/reference/functions/get_post_custom_keys/) and accepts new keys without a per-field list. Use the exact name and case. Start by choosing the read, edit and delete operations you need, then decide which extra fields those operations can reach.

| Optional setting | What it adds |
| --- | --- |
| **Include protected custom fields** | For accounts with `manage_options`, include protected metadata such as `_yoast_wpseo_title`, `_yoast_wpseo_metadesc` and `_wpca_video_script`. |
| **Include arrays, objects and repeated custom fields** | Accept JSON arrays and objects, return structured values and allow several rows with one key through `meta_multi`. |

Both switches start off. A protected array needs both. Enabling either revokes existing grants so clients can review the new access. These switches extend the basic operations you have enabled. To read a protected field, enable reading and protected access. To change it, also enable editing.

**Review private data first.** [WordPress treats underscore-prefixed fields as protected by default](https://developer.wordpress.org/reference/functions/is_protected_meta/). The plugin grants an administrator access to otherwise unregistered protected keys only during its [metadata permission check](https://developer.wordpress.org/reference/functions/map_meta_cap/). Existing field authorisation filters still apply. The plugin excludes common credential-like protected names and reserves WordPress internals. Name checks cannot detect every secret. Any permitted value can be sent to a connected client.

Editing locks and last-editor IDs are read-only. Use `featured_image_id` for image changes. Raw `_thumbnail_id` is read-only with featured images enabled. For pages, `_wp_page_template` accepts `default` or a template registered by the active theme. A plugin that denies access to a particular key can still prevent an edit.

**One array or several rows?** Put a field under `meta` when its value is one list or object. Use `meta_multi` for multiple database rows sharing the same name. The plugin updates rows [by their metadata ID](https://developer.wordpress.org/reference/functions/update_metadata_by_mid/) in order and appends any new rows. Send the entire desired list. Returning to one row moves the field back under `meta` on the next read. Use `delete_meta` to remove every row for a key. Dropping rows requires delete access and `confirm_delete_meta: true`.

Send native JSON. WordPress handles [storage and serialisation](https://developer.wordpress.org/reference/functions/update_post_meta/). Existing serialised arrays appear as structured values. Raw PHP serialisation strings and PHP class instances other than plain data objects are unsupported. JSON objects become associative PHP arrays, so an empty object or a map with sequential numeric keys can come back as a list. Top-level numbers come back as strings, true as `"1"` and false as an empty string. Omit a key to leave it untouched.

**Advanced Custom Fields (ACF).** When ACF is active, top-level repeaters, galleries and relationships in matching field groups use ACF’s [unformatted values](https://www.advancedcustomfields.com/resources/get_field/) and [field-key updates](https://www.advancedcustomfields.com/resources/update_field/). Supply the top-level field name under `meta`. For galleries and relationships send a list of accessible image or post IDs. For repeaters send the full list of row objects, using the subfield names or field keys defined by your group. Use delete permission and confirmation to reduce the repeater row count. The connector leaves internal row counters and field references to ACF. Test your own field groups, validation rules and save hooks on staging.

`get_post` and `get_page` include permitted fields. The server also requires permission to edit each key before returning its value. When a taxonomy is available, use `terms_post` or `terms_page` with `{"taxonomy":"category","search":"Dublin"}` or `{"taxonomy":"post_tag"}` to look up IDs. Each search returns up to 100 matches. The plugin [assigns existing terms](https://developer.wordpress.org/reference/functions/wp_set_object_terms/) and uses [featured images](https://developer.wordpress.org/reference/functions/set_post_thumbnail/) already in your library.

<details>
<summary>Full file · includes/fields.php</summary>

```php
<?php
defined( 'ABSPATH' ) || exit;

// WordPress denies unregistered protected keys by default. Scope the administrator's
// opt-in to a single capability check and never override a field owner's auth filter.
function wpcmcp_meta_allowed( $id, $type, $key, $cap, $settings, $reading = false ) {
    if ( ! is_string( $key ) || ! $key || $key !== trim( $key ) || str_contains( $key, "\0" ) ) {
        return false;
    }
    if ( ! str_starts_with( $key, '_' ) && ! is_protected_meta( $key, 'post' ) ) {
        return current_user_can( $cap, $id, $key );
    }
    if ( ! $settings['protected_meta'] || ! current_user_can( 'manage_options' ) ) {
        return false;
    }
    $lower = strtolower( $key );
    if ( preg_match( '/(?:^|[_-])(?:password|passwd|secret|token|api[_-]?key|private[_-]?key|credentials?)(?:$|[_-])/', $lower ) ) {
        return false;
    }
    if ( '_thumbnail_id' === $lower ) {
        if ( ! $reading || ! $settings['featured_image'] ) { return false; }
    } elseif ( in_array( $lower, array( '_edit_lock', '_edit_last' ), true ) ) {
        if ( ! $reading ) { return false; }
    } elseif ( '_wp_page_template' === $lower ) {
        if ( 'page' !== $type || '_wp_page_template' !== $key ) { return false; }
    } elseif ( preg_match( '/^_(wp_|oembed_|pingme$|encloseme$)/', $lower ) ) {
        return false;
    }

    $hook = "auth_post_meta_{$key}";
    if ( has_filter( $hook ) || has_filter( "{$hook}_for_{$type}" ) ) {
        return current_user_can( $cap, $id, $key );
    }
    $allow = static fn( $allowed, $name, $post_id ) => $allowed || ( $name === $key && (int) $post_id === (int) $id );
    add_filter( $hook, $allow, 10, 3 );
    try {
        return current_user_can( $cap, $id, $key );
    } finally {
        remove_filter( $hook, $allow, 10 );
    }
}

// One WordPress row can itself contain an array. Keep that separate from repeated rows.
function wpcmcp_meta_value( $value, $complex, $depth = 0 ) {
    if ( is_scalar( $value ) && ! is_serialized( $value ) ) {
        return $depth ? $value : (string) $value;
    }
    if ( $depth && null === $value ) {
        return null;
    }
    if ( ! $complex || $depth >= 24 || ( ! is_array( $value ) && ! $value instanceof stdClass ) ) {
        return new WP_Error( 'invalid_meta', 'Use plain values or enable complex fields and supply JSON. PHP serialization is not accepted.' );
    }
    $result = array();
    foreach ( $value as $name => $part ) {
        $part = wpcmcp_meta_value( $part, true, $depth + 1 );
        if ( is_wp_error( $part ) ) {
            return $part;
        }
        $result[ $name ] = $part;
    }
    return $result;
}

function wpcmcp_meta_rows( $values, $complex ) {
    if ( ! is_array( $values ) || ! array_is_list( $values ) || ( ! $complex && count( $values ) > 1 ) ) {
        return new WP_Error( 'invalid_meta', 'Repeated rows require complex fields and a JSON list.' );
    }
    foreach ( $values as $i => $value ) {
        $values[ $i ] = wpcmcp_meta_value( $value, $complex );
        if ( is_wp_error( $values[ $i ] ) ) {
            return $values[ $i ];
        }
    }
    return $values;
}

// ACF stores repeaters across several keys. Let ACF maintain row counts and references.
function wpcmcp_acf_fields( $id ) {
    $fields = array();
    if ( function_exists( 'acf_get_field_groups' ) ) {
        foreach ( acf_get_field_groups( array( 'post_id' => $id ) ) as $group ) {
            foreach ( acf_get_fields( $group ) ?: array() as $field ) {
                if ( in_array( $field['type'], array( 'repeater', 'gallery', 'relationship' ), true ) ) {
                    $fields[ $field['name'] ] = $field;
                }
            }
        }
    }
    return $fields;
}

function wpcmcp_acf_internal( $key, $fields ) {
    foreach ( $fields as $name => $field ) {
        if ( '_' . $name === $key || ( 'repeater' === $field['type'] && preg_match( '/^_?' . preg_quote( $name, '/' ) . '_[0-9]+_/', $key ) ) ) {
            return true;
        }
    }
    return false;
}

function wpcmcp_save_acf( $id, $field, $rows ) {
    if ( ! $rows ) {
        delete_field( $field['key'], $id );
        return ! metadata_exists( 'post', $id, $field['name'] );
    }
    $list = $rows[0];
    if ( ! is_array( $list ) || ! array_is_list( $list ) ) {
        return false;
    }
    $subfields = $field['sub_fields'] ?? array();
    $names = array_merge( array_column( $subfields, 'key' ), array_column( $subfields, 'name' ) );
    foreach ( $list as $entry ) {
        if ( 'repeater' === $field['type'] ) {
            if ( ! is_array( $entry ) || array_is_list( $entry ) || ( $names && array_diff( array_keys( $entry ), $names ) ) ) {
                return false;
            }
        } elseif ( ( ! is_int( $entry ) && ! is_string( $entry ) ) || ! ctype_digit( (string) $entry )
            || (int) $entry < 1 || ! get_post( (int) $entry )
            || ! current_user_can( 'read_post', (int) $entry )
            || ( 'gallery' === $field['type'] && ! wp_attachment_is_image( (int) $entry ) ) ) {
            return false;
        }
    }
    $before = get_field( $field['key'], $id, false );
    if ( $before === $list ) { return true; }
    $saved = update_field( $field['key'], $list, $id );
    // An unchanged repeater count can return false even when subfields changed.
    $after = get_field( $field['key'], $id, false ) ?: array();
    if ( ! is_array( $after ) || count( $after ) !== count( $list ) ) { return false; }
    if ( 'repeater' !== $field['type'] ) {
        return array_map( 'intval', $after ) === array_map( 'intval', $list );
    }
    return $saved || $after === $list || $after !== $before;
}

const WPCMCP_TAXONOMIES = array( 'category_ids' => 'category', 'tag_ids' => 'post_tag' );

function wpcmcp_taxonomies( $type ) {
    $available = array();
    foreach ( WPCMCP_TAXONOMIES as $field => $taxonomy ) {
        if ( is_object_in_taxonomy( $type, $taxonomy ) && current_user_can( get_taxonomy( $taxonomy )->cap->assign_terms ) ) {
            $available[ $field ] = $taxonomy;
        }
    }
    return $available;
}

function wpcmcp_read_fields( $item ) {
    $settings = wpcmcp_settings();
    $fields = array();
    if ( $settings['read_meta'] ) {
        $meta = $multi = array();
        $acf = wpcmcp_acf_fields( $item->ID );
        foreach ( get_post_custom_keys( $item->ID ) ?? array() as $key ) {
            $key = (string) $key;
            if ( ! wpcmcp_meta_allowed( $item->ID, $item->post_type, $key, 'edit_post_meta', $settings, true )
                || wpcmcp_acf_internal( $key, $acf ) || ( isset( $acf[ $key ] ) && ! $settings['complex_meta'] ) ) {
                continue;
            }
            $values = isset( $acf[ $key ] )
                ? array( get_field( $acf[ $key ]['key'], $item->ID, false ) ?: array() )
                : get_post_meta( $item->ID, $key, false );
            $values = wpcmcp_meta_rows( $values, $settings['complex_meta'] );
            if ( is_wp_error( $values ) || ! $values ) {
                continue;
            }
            if ( count( $values ) > 1 ) {
                $multi[ $key ] = $values;
            } else {
                $meta[ $key ] = $values[0];
            }
        }
        $fields['meta'] = (object) $meta;
        if ( $settings['complex_meta'] ) {
            $fields['meta_multi'] = (object) $multi;
        }
    }
    if ( $settings['featured_image'] ) {
        $fields['featured_image_id'] = (int) get_post_thumbnail_id( $item->ID );
    }
    if ( $settings['terms'] ) {
        foreach ( wpcmcp_taxonomies( $item->post_type ) as $field => $taxonomy ) {
            $ids = wp_get_object_terms( $item->ID, $taxonomy, array( 'fields' => 'ids' ) );
            if ( ! is_wp_error( $ids ) ) {
                $fields[ $field ] = array_map( 'intval', $ids );
            }
        }
    }
    return $fields;
}

function wpcmcp_store_rows( $id, $key, $before, $rows ) {
    global $wpdb;
    // Lock matching rows in metadata order. Reject case aliases on case-insensitive databases.
    $stored = $wpdb->get_results( $wpdb->prepare(
        "SELECT meta_id, meta_key FROM $wpdb->postmeta WHERE post_id=%d AND meta_key=%s ORDER BY meta_id FOR UPDATE",
        $id, $key
    ) );
    if ( $wpdb->last_error || count( $stored ) !== count( $before ) ) {
        return false;
    }
    foreach ( $stored as $row ) {
        if ( $row->meta_key !== $key ) { return false; }
    }
    if ( ! $rows ) {
        return ! $before || ( delete_post_meta( $id, wp_slash( $key ) ) && ! metadata_exists( 'post', $id, $key ) );
    }
    foreach ( $rows as $i => $value ) {
        if ( ! isset( $stored[ $i ] ) ) {
            add_post_meta( $id, wp_slash( $key ), wp_slash( $value ) );
        } elseif ( $value !== $before[ $i ] ) {
            // The by-ID API takes unslashed values and changes just one row.
            update_metadata_by_mid( 'post', $stored[ $i ]->meta_id, $value );
        }
    }
    foreach ( array_slice( $stored, count( $rows ) ) as $extra ) {
        delete_metadata_by_mid( 'post', $extra->meta_id );
    }
    return wpcmcp_meta_rows( get_post_meta( $id, $key, false ), true ) === $rows;
}

function wpcmcp_apply_meta( $id, $type, $args, $settings ) {
    $meta = (array) ( $args['meta'] ?? array() );
    $multi = (array) ( $args['meta_multi'] ?? array() );
    $remove = $args['delete_meta'] ?? array();
    if ( ! $meta && ! $multi && ! $remove ) {
        return true;
    }
    $keys = array_map( 'strval', array_merge( array_keys( $meta ), array_keys( $multi ), $remove ) );
    if ( ( ( $meta || $multi ) && ! $settings['edit_meta'] ) || ( $multi && ! $settings['complex_meta'] )
        || count( $keys ) !== count( array_unique( $keys ) ) ) {
        return new WP_Error( 'invalid_meta', 'Enable the required permissions and supply each field only once.' );
    }
    $acf = wpcmcp_acf_fields( $id );
    foreach ( $keys as $key ) {
        $delete = in_array( $key, $remove, true );
        $exists = metadata_exists( 'post', $id, $key );
        $cap = $delete ? 'delete_post_meta' : ( $exists ? 'edit_post_meta' : 'add_post_meta' );
        if ( ! wpcmcp_meta_allowed( $id, $type, $key, $cap, $settings ) || wpcmcp_acf_internal( $key, $acf ) ) {
            return new WP_Error( 'forbidden_meta', 'This custom field cannot be changed.' );
        }
        $old = $exists ? get_post_meta( $id, $key, false ) : array();
        $repeated = array_key_exists( $key, $multi );
        if ( ! $delete && ! $repeated && count( $old ) > 1 ) {
            return new WP_Error( 'repeated_meta', 'Use meta_multi to replace multiple rows.' );
        }
        $before = wpcmcp_meta_rows( $old, $settings['complex_meta'] );
        $values = $delete ? array() : ( $repeated ? $multi[ $key ] : array( $meta[ $key ] ) );
        $rows = wpcmcp_meta_rows( $values, $settings['complex_meta'] );
        if ( is_wp_error( $before ) || is_wp_error( $rows ) || ( ! $delete && ! $rows ) ) {
            return new WP_Error( 'invalid_meta', 'Check the field format and complex field permission. Send JSON, not PHP serialization.' );
        }
        $shrinks_repeater = ( $acf[ $key ]['type'] ?? '' ) === 'repeater' && is_array( $rows[0] ?? null )
            && count( $rows[0] ) < (int) ( $before[0] ?? 0 );
        if ( $delete || $shrinks_repeater || count( $rows ) < count( $before ) ) {
            if ( ! $settings['delete_meta'] || true !== ( $args['confirm_delete_meta'] ?? false )
                || ( ! $delete && ! wpcmcp_meta_allowed( $id, $type, $key, 'delete_post_meta', $settings ) ) ) {
                return new WP_Error( 'confirm_delete_meta', 'Removing rows requires deletion permission and confirm_delete_meta=true.' );
            }
        }
        if ( $exists && count( $rows ) > count( $before ) && ! wpcmcp_meta_allowed( $id, $type, $key, 'add_post_meta', $settings ) ) {
            return new WP_Error( 'forbidden_meta', 'Cannot add rows for this field.' );
        }
        if ( '_wp_page_template' === $key && ! $delete && ( $repeated || ! wpcmcp_valid_template( $rows[0] ) ) ) {
            return new WP_Error( 'invalid_template', 'Choose one valid page template.' );
        }
        if ( isset( $acf[ $key ] ) ) {
            $saved = $settings['complex_meta'] && ! $repeated && wpcmcp_save_acf( $id, $acf[ $key ], $rows );
        } else {
            $saved = wpcmcp_store_rows( $id, $key, $before, $rows );
        }
        if ( ! $saved ) {
            return new WP_Error( 'meta_failed', 'WordPress rejected or changed a custom field.' );
        }
    }
    return true;
}

function wpcmcp_valid_template( $template ) {
    return is_string( $template ) && ( 'default' === $template || array_key_exists( $template, wp_get_theme()->get_page_templates( null, 'page' ) ) );
}

function wpcmcp_apply_fields( $id, $type, $args ) {
    $settings = wpcmcp_settings();
    $result = wpcmcp_apply_meta( $id, $type, $args, $settings );
    if ( is_wp_error( $result ) ) {
        return $result;
    }

    if ( isset( $args['featured_image_id'] ) ) {
        $image = $args['featured_image_id'];
        if ( ! $settings['featured_image'] || ( $image && ( 'attachment' !== get_post_type( $image )
            || 'trash' === get_post( $image )->post_status || ! wp_attachment_is_image( $image ) || ! current_user_can( 'read_post', $image ) ) ) ) {
            return new WP_Error( 'invalid_image', 'Choose an accessible image in the Media Library.' );
        }
        if ( $image ) {
            set_post_thumbnail( $id, $image );
        } else {
            delete_post_thumbnail( $id );
        }
        if ( (int) get_post_thumbnail_id( $id ) !== $image ) {
            return new WP_Error( 'thumbnail_failed', 'Could not update the featured image.' );
        }
    }

    $assignments = array_intersect_key( $args, WPCMCP_TAXONOMIES );
    $taxonomies = $assignments && $settings['terms'] ? wpcmcp_taxonomies( $type ) : array();
    foreach ( $assignments as $field => $ids ) {
        $taxonomy = $taxonomies[ $field ] ?? '';
        if ( ! $taxonomy ) {
            return new WP_Error( 'forbidden_terms', 'Cannot assign this taxonomy.' );
        }
        if ( 'category' === $taxonomy && 'post' === $type && ! $ids ) {
            $ids = array( (int) get_option( 'default_category' ) );
        }
        foreach ( $ids as $term_id ) {
            if ( ! is_int( $term_id ) || $term_id < 1 || ! term_exists( $term_id, $taxonomy ) || ! current_user_can( 'assign_term', $term_id ) ) {
                return new WP_Error( 'invalid_term', 'Choose existing term IDs you may assign.' );
            }
        }
        $result = wp_set_object_terms( $id, $ids, $taxonomy, false );
        if ( is_wp_error( $result ) || count( $result ) !== count( $ids ) ) {
            return new WP_Error( 'terms_failed', 'Could not replace the assigned terms.' );
        }
    }
    return true;
}
```

</details>

### Register tools and validate calls

Create `includes/tools.php`. Each [MCP tool](https://modelcontextprotocol.io/specification/2025-11-25/server/tools) needs a name, a description and a JSON input schema. The loop in `wpcmcp_tools()` generates four base tools for each WordPress content type and conditionally adds the optional actions. The schemas tell the client what to send. The PHP handler enforces those rules again.

For example, the client can send `{"id":42,"title":"New headline"}` to `update_post`. The plugin derives the type from the registered tool name. It rejects a supplied `post_type`, a string ID and any unknown field. Calling `update_post` with a page ID also fails.

**Read the permission checks in order.** The connector requires `unfiltered_html` plus at least one of `edit_posts` or `edit_pages`. Each tool checks the matching type capability. For an existing item, [current_user_can](https://developer.wordpress.org/reference/functions/current_user_can/) checks `edit_post` against its actual ID. WordPress maps this check for pages as well as posts. A search result is filtered through the same check before it reaches the client.


<details>
<summary>Full file · includes/tools.php</summary>

```php
<?php
defined( 'ABSPATH' ) || exit;

const WPCMCP_EDITABLE_STATUSES = array( 'draft', 'pending', 'publish', 'private', 'future' );

function wpcmcp_tools() {
    $settings = wpcmcp_settings();
    $id   = array( 'type' => 'integer', 'minimum' => 1 );
    $text = array( 'type' => 'string' );
    $bool = array( 'type' => 'boolean' );
    $fields = array(
        'title' => $text,
        'slug' => $text,
        'content_html' => $text + array( 'description' => 'Full replacement body. Omit to keep existing content.' ),
        'wrap_in_html_block' => $bool + array( 'default' => true, 'description' => 'Set false for serialized WordPress blocks.' ),
    );
    $filters = array(
        'search' => $text,
        'status' => $text + array( 'enum' => WPCMCP_EDITABLE_STATUSES ),
        'per_page' => $id + array( 'maximum' => 100 ),
    );
    if ( $settings['restore'] || $settings['delete'] ) {
        $filters['status']['enum'][] = 'trash';
    }
    if ( $settings['edit_meta'] ) {
        $value = array( 'type' => array( 'string', 'number', 'boolean' ) );
        if ( $settings['complex_meta'] ) {
            $value['type'][] = 'array';
            $value['type'][] = 'object';
            $fields['meta_multi'] = array(
                'type' => 'object', 'minProperties' => 1,
                'description' => 'Each key replaces all its separate metadata rows. Send the complete list. Shortening it requires confirm_delete_meta.',
                'additionalProperties' => array( 'type' => 'array', 'minItems' => 1, 'items' => $value ),
            );
        }
        $fields['meta'] = array(
            'type' => 'object', 'minProperties' => 1,
            'description' => 'One value per custom field. Send structured data as JSON, never PHP serialization.',
            'additionalProperties' => $value,
        );
    }
    if ( $settings['featured_image'] ) {
        $fields['featured_image_id'] = array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Media Library image ID. Zero removes the image.' );
    }
    $actions = array(
        'publish' => 'Publish a draft or pending item immediately.',
        'draft' => 'Move an existing item back to draft.',
        'trash' => 'Move an item to Trash.',
        'restore' => 'Restore a trashed item as a draft.',
        'delete' => 'Permanently delete an item already in Trash. This cannot be undone.',
    );
    $tools = array();
    foreach ( array( 'post', 'page' ) as $type ) {
        $editable = $fields;
        $taxonomies = $settings['terms'] ? wpcmcp_taxonomies( $type ) : array();
        foreach ( $taxonomies as $field => $taxonomy ) {
            $editable[ $field ] = array(
                'type' => 'array', 'items' => $id, 'uniqueItems' => true, 'maxItems' => 100,
                'description' => 'Replace assignments with these existing IDs. Empty clears or resets posts to the default category.',
            );
        }
        $create = $editable;
        if ( 'page' === $type ) {
            $create['parent_id'] = $id;
            $create['page_template'] = $text;
        }
        $update = array( 'id' => $id ) + $editable + array( 'confirm_published' => $bool );
        if ( $settings['delete_meta'] ) {
            $update['delete_meta'] = array( 'type' => 'array', 'minItems' => 1, 'uniqueItems' => true, 'items' => $text + array( 'minLength' => 1 ) );
            $update['confirm_delete_meta'] = $bool;
        }
        $specs = array(
            "list_{$type}s" => array( "Search editable {$type}s.", $filters, array() ),
            "get_$type" => array( "Read a $type with its raw body.", array( 'id' => $id ), array( 'id' ) ),
            "create_$type" => array( "Create a draft $type.", $create, array( 'title', 'content_html' ) ),
            "update_$type" => array( "Edit a $type and preserve its status. Ask for approval before confirming a live edit.", $update, array( 'id' ) ),
        );
        if ( $taxonomies ) {
            $specs[ "terms_$type" ] = array(
                "Look up category or tag IDs for a $type.",
                array( 'taxonomy' => $text + array( 'enum' => array_values( $taxonomies ) ), 'search' => $text ), array( 'taxonomy' ),
            );
        }
        foreach ( $actions as $action => $description ) {
            if ( ! $settings[ $action ] || ( 'trash' === $action && ! EMPTY_TRASH_DAYS ) ) {
                continue;
            }
            $props = array( 'id' => $id, "confirm_$action" => $bool );
            if ( 'draft' === $action || 'trash' === $action ) {
                $props['confirm_published'] = $bool + array( 'description' => 'Also required for a published item.' );
            }
            $specs[ "{$action}_$type" ] = array( "$description Ask the user before confirming.", $props, array( 'id', "confirm_$action" ) );
        }
        foreach ( $specs as $name => list( $description, $properties, $required ) ) {
            $tools[ $name ] = array(
                'name' => $name, 'description' => $description,
                'inputSchema' => array(
                    'type' => 'object', 'properties' => $properties,
                    'required' => $required, 'additionalProperties' => false,
                ),
            );
        }
    }
    return $tools;
}

function wpcmcp_can_edit( $post, $type ) {
    return $post && $post->post_type === $type
        && in_array( $post->post_status, WPCMCP_EDITABLE_STATUSES, true )
        && current_user_can( 'edit_post', $post->ID );
}

function wpcmcp_info( $post ) {
    return array(
        'id' => (int) $post->ID, 'type' => $post->post_type, 'title' => $post->post_title,
        'status' => $post->post_status, 'slug' => $post->post_name,
        'modified' => $post->post_modified, 'link' => get_permalink( $post ),
    );
}

function wpcmcp_content_tool( $tool, $args ) {
    if ( ! wpcmcp_user_allowed( get_current_user_id() ) ) {
        return new WP_Error( 'forbidden', 'Tool unavailable.' );
    }
    // Only names from our own registry reach this point.
    list( $action, $type ) = explode( '_', $tool['name'] );
    if ( 'list' === $action ) {
        $type = rtrim( $type, 's' );
    }
    if ( ! current_user_can( get_post_type_object( $type )->cap->edit_posts ) ) {
        return new WP_Error( 'forbidden', 'You cannot edit this content type.' );
    }

    $schema = $tool['inputSchema'];
    foreach ( $args as $key => $value ) {
        // WordPress accepts some coercions. A JSON string "true" must never confirm an edit.
        if ( gettype( $value ) !== ( $schema['properties'][ $key ]['type'] ?? '' ) ) {
            return new WP_Error( 'invalid_arguments', 'Unknown argument or wrong type.' );
        }
    }
    $valid = rest_validate_value_from_schema( $args, $schema, 'arguments' );
    if ( is_wp_error( $valid ) ) {
        return new WP_Error( 'invalid_arguments', 'Check required arguments, limits and allowed values.' );
    }

    if ( 'terms' === $action ) {
        $terms = get_terms( array( 'taxonomy' => $args['taxonomy'], 'search' => $args['search'] ?? '', 'hide_empty' => false, 'number' => 100 ) );
        if ( is_wp_error( $terms ) ) {
            return $terms;
        }
        $out = array();
        foreach ( $terms as $term ) {
            if ( current_user_can( 'assign_term', $term->term_id ) ) {
                $out[] = array( 'id' => (int) $term->term_id, 'name' => $term->name );
            }
        }
        return $out;
    }
    if ( 'list' === $action ) {
        $items = get_posts( array(
            'post_type' => $type, 'post_status' => $args['status'] ?? 'any',
            's' => $args['search'] ?? '', 'numberposts' => $args['per_page'] ?? 20,
            'orderby' => 'modified', 'order' => 'DESC', 'perm' => 'readable',
        ) );
        $trash = 'trash' === ( $args['status'] ?? '' );
        $visible = array_filter( $items, static fn( $item ) => $trash
            ? wpcmcp_can_manage_trash( $item, $type ) : wpcmcp_can_edit( $item, $type ) );
        return array_values( array_map( 'wpcmcp_info', $visible ) );
    }
    if ( 'get' === $action ) {
        $item = get_post( $args['id'] );
        if ( ! wpcmcp_can_edit( $item, $type ) ) {
            return new WP_Error( 'unavailable', 'Item unavailable.' );
        }
        return wpcmcp_info( $item ) + wpcmcp_read_fields( $item ) + array(
            'content' => $item->post_content, 'preview_link' => get_preview_post_link( $item ),
        );
    }

    if ( ! in_array( $action, array( 'create', 'update' ), true ) && true !== ( $args[ "confirm_$action" ] ?? false ) ) {
        return new WP_Error( 'confirmation_required', "Pass confirm_$action=true only after approval." );
    }
    if ( isset( $args['delete_meta'] ) && true !== ( $args['confirm_delete_meta'] ?? false ) ) {
        return new WP_Error( 'confirm_delete_meta', 'Confirm custom field deletion before updating.' );
    }
    if ( isset( $args['content_html'] ) && strlen( $args['content_html'] ) > 2 * MB_IN_BYTES ) {
        return new WP_Error( 'content_too_large', 'Content exceeds 2 MiB.' );
    }
    if ( 'update' === $action && ! array_diff( array_keys( $args ), array( 'id', 'confirm_published', 'confirm_delete_meta', 'wrap_in_html_block' ) ) ) {
        return new WP_Error( 'empty_update', 'Supply at least one field to update.' );
    }
    if ( isset( $args['parent_id'] ) && ! wpcmcp_can_edit( get_post( $args['parent_id'] ), 'page' ) ) {
        return new WP_Error( 'invalid_parent', 'Parent page unavailable.' );
    }
    if ( isset( $args['page_template'] ) && ! wpcmcp_valid_template( $args['page_template'] ) ) {
        return new WP_Error( 'invalid_template', 'Unknown page template.' );
    }
    return wpcmcp_save( $type, $args, $action );
}
```

</details>

**Try predicting the result.** A user who can edit posts but lacks page permissions can see the names of all eight base tools. A request to `get_page` fails before it reads the page. A valid tool name alone grants no access.

## 05 / Save drafts and update existing content

Create `includes/save.php`. The simplest way to understand this file is to follow the ID. Creation tools accept no ID and always set `post_status` to `draft`. An update requires a positive ID. The plugin locks that row, verifies its type and checks user permissions and publication status before writing.

The main decision fits in one line of PHP.

```php
$saved = $id ? wp_update_post( wp_slash( $fields ), true ) : wp_insert_post( wp_slash( $fields ), true );
```

[wp_insert_post](https://developer.wordpress.org/reference/functions/wp_insert_post/) creates the draft. [wp_update_post](https://developer.wordpress.org/reference/functions/wp_update_post/) merges supplied fields into an existing item. The second argument asks WordPress to return a useful error object if saving fails.

### What changes in each request?

| Input | Effect |
| --- | --- |
| `title` or `slug` alone | Update that field and leave the body untouched |
| `content_html` | Replace the entire body, up to 2 MiB. An empty string requests an empty body |
| `wrap_in_html_block` omitted or true | Wrap the new HTML in one WordPress Custom HTML block |
| `wrap_in_html_block: false` | Store the supplied body directly. Use this for existing block markup |
| `parent_id` or `page_template` | Set a parent or template when creating a page |
| `status` | Reject the input. Use the dedicated lifecycle tools for status changes and deletion |

**Protect live edits.** A published item requires both the site option and the JSON boolean `confirm_published: true`. The client supplies that flag. It cannot prove a person clicked Approve. Configure your client to ask before write calls. Approved changes to published content go live immediately. Scheduled and private content keep their existing status and do not use the published-only check.

### Keep status changes separate

Use the following arguments for the matching post or page tool. The example uses item 42. A confirmation must be the JSON boolean true. Sending the string "true" fails. For a published item, moving to draft or Trash also requires the published-content setting and `confirm_published: true`.

| Tool pair | Example arguments | Result |
| --- | --- | --- |
| `publish_post` / `publish_page` | `{"id":42,"confirm_publish":true}` | Publish a draft or pending item immediately using the current date. The account must have publishing permission. |
| `draft_post` / `draft_page` | `{"id":42,"confirm_draft":true,"confirm_published":true}` | Return to draft. A live item will disappear from public view. |
| `trash_post` / `trash_page` | `{"id":42,"confirm_trash":true}` | Move a draft to Trash. The plugin omits this tool if WordPress Trash is disabled. |
| `restore_post` / `restore_page` | `{"id":42,"confirm_restore":true}` | Restore a trashed item as a draft, even if it used to be public. |
| `delete_post` / `delete_page` | `{"id":42,"confirm_delete":true}` | Permanently remove a trashed item and its revisions. This cannot be undone. |

Use `list_posts` or `list_pages` with `{"status":"trash"}` when restore or deletion is enabled. Confirm the type, title and ID before any action. Native [Trash](https://developer.wordpress.org/reference/functions/wp_trash_post/), [restore](https://developer.wordpress.org/reference/functions/wp_untrash_post/) and [permanent deletion](https://developer.wordpress.org/reference/functions/wp_delete_post/) are distinct operations. All three require edit and delete access to the item. WordPress may automatically empty Trash on its own schedule.

**Preserve the previous version.** The plugin calls [wp_save_post_revision](https://developer.wordpress.org/reference/functions/wp_save_post_revision/) before editing. A temporary filter forces a snapshot even when the previous revision matches. After saving, the code verifies the prior title and body, the new body, the type and the status. Any failed check rolls back the database transaction. A revision covers the title and body here. Record the previous slug, status, custom fields, terms and featured image ID separately. Revisions alone cannot reliably restore those values or recover a permanently deleted item.


<details>
<summary>Full file · includes/save.php</summary>

```php
<?php
defined( 'ABSPATH' ) || exit;

function wpcmcp_snapshot( $id ) {
    // Capture the current version even when it matches the last revision.
    $check = static fn( $compare, $last, $post ) => $id === $post->ID ? false : $compare;
    add_filter( 'wp_save_post_revision_check_for_changes', $check, PHP_INT_MAX, 3 );
    try {
        return wp_save_post_revision( $id );
    } finally {
        remove_filter( 'wp_save_post_revision_check_for_changes', $check, PHP_INT_MAX );
    }
}

function wpcmcp_can_manage_trash( $item, $type ) {
    return $item && $item->post_type === $type && 'trash' === $item->post_status
        && current_user_can( 'edit_post', $item->ID ) && current_user_can( 'delete_post', $item->ID );
}

// Called only after locking the row and checking the selected tool's confirmation.
function wpcmcp_trash_action( $action, $item, $type ) {
    global $wpdb;
    $id = (int) $item->ID;
    if ( 'trash' === $action ) {
        // With Trash disabled WordPress would permanently delete instead.
        if ( ! EMPTY_TRASH_DAYS || ! current_user_can( 'delete_post', $id ) ) {
            return new WP_Error( 'trash_unavailable', 'Trash is disabled or not permitted.' );
        }
        $result = wp_trash_post( $id );
        $expected = 'trash';
    } elseif ( 'restore' === $action ) {
        $as_draft = static fn( $status, $target ) => (int) $target === $id ? 'draft' : $status;
        add_filter( 'wp_untrash_post_status', $as_draft, PHP_INT_MAX, 2 );
        try {
            $result = wp_untrash_post( $id );
        } finally {
            remove_filter( 'wp_untrash_post_status', $as_draft, PHP_INT_MAX );
        }
        $expected = 'draft';
    } elseif ( 'delete' === $action && 'trash' === $item->post_status ) {
        $result = wp_delete_post( $id, true );
        $expected = 'deleted';
    } else {
        return new WP_Error( 'invalid_action', 'Invalid trash action.' );
    }
    $row = $wpdb->get_row( $wpdb->prepare( "SELECT post_status, post_type FROM $wpdb->posts WHERE ID=%d", $id ) );
    $matches = 'deleted' === $expected ? ! $row : ( $row && $row->post_type === $type && $row->post_status === $expected );
    if ( ! $result || is_wp_error( $result ) || $wpdb->last_error || ! $matches ) {
        return new WP_Error( 'action_failed', 'WordPress did not apply the requested action.' );
    }
    return array( 'id' => $id, 'type' => $type, 'status' => $expected );
}

function wpcmcp_save( $type, $args, $action ) {
    global $wpdb;
    $trash_action = in_array( $action, array( 'trash', 'delete', 'restore' ), true );
    $tables = array( $wpdb->posts, $wpdb->postmeta );
    if ( isset( $args['category_ids'] ) || isset( $args['tag_ids'] ) || $trash_action ) {
        $tables[] = $wpdb->term_relationships;
        $tables[] = $wpdb->term_taxonomy;
    }
    if ( $trash_action ) {
        $tables[] = $wpdb->comments;
        $tables[] = $wpdb->commentmeta;
    }
    $placeholders = implode( ',', array_fill( 0, count( $tables ), '%s' ) );
    $engines = $wpdb->get_col( $wpdb->prepare(
        "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($placeholders)",
        $tables
    ) );
    if ( count( $tables ) !== count( $engines ) || array_diff( $engines, array( 'InnoDB' ) )
        || false === $wpdb->query( 'START TRANSACTION' ) ) {
        return new WP_Error( 'transaction_unavailable', 'The affected WordPress tables must use InnoDB.' );
    }

    $id = $args['id'] ?? 0;
    $revision = 0;
    $committed = false;
    $before = null;
    $hook = "wp_{$type}_revisions_to_keep";
    $retain = static fn( $limit, $post ) => $id === $post->ID && 1 === $limit ? 2 : $limit;

    try {
        $fields = array( 'post_type' => $type, 'post_status' => 'draft' );
        if ( $id ) {
            // Lock first so the type and publication status cannot change between check and save.
            $before = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $wpdb->posts WHERE ID=%d FOR UPDATE", $id ) );
            if ( $before ) {
                clean_post_cache( new WP_Post( $before ) );
            }
            $trashed = in_array( $action, array( 'restore', 'delete' ), true );
            $allowed = $trashed ? wpcmcp_can_manage_trash( $before, $type ) : wpcmcp_can_edit( $before, $type );
            if ( ! $allowed ) {
                return new WP_Error( 'unavailable', 'Item unavailable.' );
            }
            if ( 'publish' === $before->post_status
                && ( ! wpcmcp_settings()['published'] || true !== ( $args['confirm_published'] ?? false ) ) ) {
                return new WP_Error( 'published_confirmation_required', 'Enable live edits and pass confirm_published=true.' );
            }
            if ( $trash_action ) {
                $out = wpcmcp_trash_action( $action, $before, $type );
                if ( is_wp_error( $out ) ) {
                    return $out;
                }
                $committed = false !== $wpdb->query( 'COMMIT' );
                return $committed ? $out : new WP_Error( 'save_failed', 'Could not commit the action.' );
            }
            if ( 'publish' === $action && ( ! in_array( $before->post_status, array( 'draft', 'pending' ), true )
                || ! current_user_can( get_post_type_object( $type )->cap->publish_posts ) ) ) {
                return new WP_Error( 'cannot_publish', 'Only authorised users can publish a draft or pending item.' );
            }
            if ( 'draft' === $action && 'draft' === $before->post_status ) {
                return new WP_Error( 'already_draft', 'The item is already a draft.' );
            }
            if ( ! wp_revisions_enabled( new WP_Post( $before ) ) ) {
                return new WP_Error( 'revisions_disabled', 'Enable revisions before editing.' );
            }
            add_filter( $hook, $retain, PHP_INT_MAX, 2 );
            $revision = wpcmcp_snapshot( $id );
            if ( ! is_numeric( $revision ) || ! $revision ) {
                return new WP_Error( 'revision_failed', 'Could not save the previous revision.' );
            }
            $fields = array( 'ID' => $id, 'post_status' => $before->post_status );
            if ( 'publish' === $action ) {
                $fields['post_status'] = 'publish';
                $fields['post_date'] = current_time( 'mysql' );
                $fields['post_date_gmt'] = current_time( 'mysql', true );
                $fields['edit_date'] = true;
            } elseif ( 'draft' === $action ) {
                $fields['post_status'] = 'draft';
            }
        } elseif ( ! current_user_can( get_post_type_object( $type )->cap->create_posts ) ) {
            return new WP_Error( 'forbidden', 'Cannot create this content type.' );
        }

        foreach ( array( 'title' => 'post_title', 'slug' => 'post_name', 'parent_id' => 'post_parent', 'page_template' => 'page_template' ) as $key => $field ) {
            if ( isset( $args[ $key ] ) ) {
                $fields[ $field ] = $args[ $key ];
            }
        }
        $expected = $before->post_content ?? '';
        if ( isset( $args['content_html'] ) ) {
            $expected = $args['content_html'];
            if ( $args['wrap_in_html_block'] ?? true ) {
                $expected = "<!-- wp:html -->\n" . $expected . "\n<!-- /wp:html -->";
            }
            $fields['post_content'] = $expected;
        }

        $saved = $id ? wp_update_post( wp_slash( $fields ), true ) : wp_insert_post( wp_slash( $fields ), true );
        if ( ! $saved || is_wp_error( $saved ) ) {
            return new WP_Error( 'save_failed', 'WordPress could not save the item.' );
        }
        $id = (int) $saved;
        $extra = wpcmcp_apply_fields( $id, $type, $args );
        if ( is_wp_error( $extra ) ) {
            return $extra;
        }
        $stored = $wpdb->get_row( $wpdb->prepare(
            "SELECT post_type, post_content, post_status FROM $wpdb->posts WHERE ID=%d", $id
        ) );
        if ( ! $stored || $stored->post_type !== $type || $stored->post_status !== $fields['post_status']
            || $stored->post_content !== $expected ) {
            return new WP_Error( 'integrity_failed', 'The stored type, status or body changed. Rolling back.' );
        }
        if ( $before ) {
            $prior = $wpdb->get_row( $wpdb->prepare(
                "SELECT post_content, post_title FROM $wpdb->posts WHERE ID=%d AND post_type='revision' AND post_parent=%d",
                $revision, $id
            ) );
            if ( ! $prior || $prior->post_title !== $before->post_title || $prior->post_content !== $before->post_content ) {
                return new WP_Error( 'revision_failed', 'Could not verify the previous revision.' );
            }
        }
        $committed = false !== $wpdb->query( 'COMMIT' );
        if ( ! $committed ) {
            return new WP_Error( 'save_failed', 'Could not commit the edit.' );
        }
    } finally {
        remove_filter( $hook, $retain, PHP_INT_MAX );
        if ( ! $committed ) {
            $wpdb->query( 'ROLLBACK' );
            foreach ( array_filter( array( $id, is_numeric( $revision ) ? $revision : 0 ) ) as $stale ) {
                wp_cache_delete( $stale, 'posts' );
                wp_cache_delete( $stale, 'post_meta' );
            }
            if ( $id ) {
                clean_object_term_cache( $id, $type );
            }
            wp_cache_set_posts_last_changed();
        }
    }
    return array(
        'id' => $id, 'type' => $type, 'status' => $stored->post_status,
        'revision_id' => $revision, 'edit_link' => get_edit_post_link( $id, 'raw' ),
        'preview_link' => get_preview_post_link( $id ),
    );
}
```

</details>

**Know the limits.** A database transaction cannot recall email, webhooks or other external effects fired by save hooks. The row lock protects the save itself. Another editor can still make changes between the client’s read and its next write. Fetch a fresh copy just before replacing a body.

## 06 / Connect a WordPress account with OAuth

Create `includes/mcp-oauth.php`. The [MCP authorization flow](https://modelcontextprotocol.io/specification/2025-11-25/basic/authorization) lets someone sign in on the WordPress site. The MCP client receives tokens and never needs the user’s WordPress password.

1. **Register.** The client provides its callback URLs. Accept only exact matches from the administrator’s allowlist. The display name comes from the client, so check the return domain on the consent screen.
2. **Authorise.** WordPress signs the user in, checks their capabilities and asks for consent to the `content` scope. The server stores a hash of a single-use code for 60 seconds along with the client, callback, resource and PKCE challenge.
3. **Exchange.** The client proves it initiated the request by presenting the PKCE verifier. The server checks its SHA-256 challenge before issuing a one-hour access token and a rotating refresh token.
4. **Authenticate each call.** The client sends an Authorization bearer header. The plugin checks the token hash, expiry, target resource, redirect allowlist and current permissions. It then sets the WordPress user for the request.
5. **Revoke.** A disconnected client loses its grant. Refresh credentials expire after 180 days without use. Reusing an old refresh token invalidates that grant.


<details>
<summary>Full file · includes/mcp-oauth.php</summary>

```php
<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

function wpcmcp_client( $id ) {
    global $wpdb;
    if ( ! is_string( $id ) || ! preg_match( '/^[a-f0-9]{32}$/D', $id ) ) { return null; }
    return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpcmcp_clients WHERE id=%s", $id ) );
}

function wpcmcp_register( $data ) {
    global $wpdb;
    $callbacks = $data['redirect_uris'] ?? null;
    if ( ! is_array( $callbacks ) || ! array_is_list( $callbacks ) || ! $callbacks || count( $callbacks ) > 20 ) {
        wpcmcp_error( 'invalid_redirect_uri' );
    }
    $allowed = wpcmcp_settings()['callbacks'];
    foreach ( $callbacks as $callback ) {
        if ( ! in_array( $callback, $allowed, true ) ) { wpcmcp_error( 'invalid_redirect_uri' ); }
    }
    $grants = $data['grant_types'] ?? array( 'authorization_code', 'refresh_token' );
    if ( 'none' !== ( $data['token_endpoint_auth_method'] ?? 'none' ) || ! is_array( $grants ) ||
        ! in_array( 'authorization_code', $grants, true ) || array_filter( $grants, static fn( $g ) => ! in_array( $g, array( 'authorization_code', 'refresh_token' ), true ) ) ||
        array( 'code' ) !== ( $data['response_types'] ?? array( 'code' ) ) || ! is_string( $data['client_name'] ?? '' ) ) {
        wpcmcp_error( 'invalid_client_metadata' );
    }
    $name = wp_html_excerpt( sanitize_text_field( $data['client_name'] ?? 'MCP client' ), 120 );
    $id = bin2hex( random_bytes( 16 ) );
    if ( ! $wpdb->insert( $wpdb->prefix . 'wpcmcp_clients', array( 'id' => $id, 'name' => $name, 'created' => time(), 'callbacks' => wp_json_encode( $callbacks ) ) ) ) { wpcmcp_error( 'server_error', 500 ); }
    wp_send_json( array( 'client_id' => $id, 'client_name' => $name, 'redirect_uris' => $callbacks, 'grant_types' => array( 'authorization_code', 'refresh_token' ), 'response_types' => array( 'code' ), 'token_endpoint_auth_method' => 'none' ), 201 );
}

function wpcmcp_user_allowed( $id ) {
    return $id && ( user_can( $id, 'edit_posts' ) || user_can( $id, 'edit_pages' ) ) && user_can( $id, 'unfiltered_html' );
}

function wpcmcp_revoke_user( $id ) {
    global $wpdb;
    if ( get_option( 'wpcmcp_schema' ) ) {
        $wpdb->delete( $wpdb->prefix . 'wpcmcp_grants', array( 'user_id' => $id ) );
    }
}

function wpcmcp_check_cap_change( $meta_id, $user_id, $key ) {
    global $wpdb;
    if ( $key === $wpdb->prefix . 'capabilities' ) {
        clean_user_cache( $user_id );
        if ( ! wpcmcp_user_allowed( $user_id ) ) { wpcmcp_revoke_user( $user_id ); }
    }
}
add_action( 'updated_user_meta', 'wpcmcp_check_cap_change', 10, 3 );
add_action( 'deleted_user_meta', 'wpcmcp_check_cap_change', 10, 3 );
add_action( 'deleted_user', 'wpcmcp_revoke_user' );

// Role definitions can change independently of individual user metadata.
add_action( 'updated_option', static function ( $option ) {
    global $wpdb;
    if ( $wpdb->prefix . 'user_roles' !== $option || ! get_option( 'wpcmcp_schema' ) ) { return; }
    $site_id = get_current_blog_id();
    add_action( 'shutdown', static function () use ( $site_id ) {
        global $wpdb;
        $switched = get_current_blog_id() !== $site_id;
        if ( $switched ) { switch_to_blog( $site_id ); }
        foreach ( $wpdb->get_col( "SELECT DISTINCT user_id FROM {$wpdb->prefix}wpcmcp_grants" ) as $user_id ) {
            if ( ! wpcmcp_user_allowed( $user_id ) ) { wpcmcp_revoke_user( $user_id ); }
        }
        if ( $switched ) { restore_current_blog(); }
    } );
} );

function wpcmcp_authorize() {
    global $wpdb;
    $args = wp_unslash( $_GET );
    $client = wpcmcp_client( $args['client_id'] ?? '' );
    $uri = $args['redirect_uri'] ?? '';
    if ( ! $client || ! in_array( $uri, wpcmcp_settings()['callbacks'], true ) || ! in_array( $uri, json_decode( $client->callbacks, true ), true ) ) {
        wpcmcp_error( 'invalid_request' );
    }
    // Only redirect after exact registered and currently allowed URI checks.
    $state = $args['state'] ?? null;
    if ( isset( $state ) && ! is_string( $state ) ) { wpcmcp_error( 'invalid_request' ); }
    $finish = static function ( $result ) use ( $uri, $state ) {
        $result['iss'] = untrailingslashit( home_url() );
        if ( null !== $state ) { $result['state'] = $state; }
        wp_redirect( $uri . ( str_contains( $uri, '?' ) ? '&' : '?' ) . http_build_query( $result, '', '&', PHP_QUERY_RFC3986 ), 303 );
        exit;
    };
    $challenge = $args['code_challenge'] ?? '';
    if ( 'code' !== ( $args['response_type'] ?? '' ) ) { $finish( array( 'error' => 'unsupported_response_type' ) ); }
    if ( 'S256' !== ( $args['code_challenge_method'] ?? '' ) || ! is_string( $challenge ) || ! preg_match( '/^[A-Za-z0-9_-]{43}$/D', $challenge ) ) { $finish( array( 'error' => 'invalid_request' ) ); }
    if ( isset( $args['resource'] ) && wpcmcp_url() !== $args['resource'] ) { $finish( array( 'error' => 'invalid_target' ) ); }
    if ( 'content' !== ( $args['scope'] ?? 'content' ) ) { $finish( array( 'error' => 'invalid_scope' ) ); }

    $fields = array_intersect_key( $args, array_flip( array( 'client_id', 'redirect_uri', 'response_type', 'code_challenge_method', 'code_challenge', 'state', 'scope', 'resource' ) ) );
    $url = wpcmcp_url( 'oauth/authorize' );
    $url .= ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $fields, '', '&', PHP_QUERY_RFC3986 );
    if ( ! is_user_logged_in() ) {
        wp_safe_redirect( wp_login_url( $url ) );
        exit;
    }
    if ( ! wpcmcp_user_allowed( get_current_user_id() ) ) { $finish( array( 'error' => 'access_denied' ) ); }
    $action = 'wpcmcp_consent_' . hash( 'sha256', $url );
    if ( 'POST' === $_SERVER['REQUEST_METHOD'] ) {
        check_admin_referer( $action );
        if ( 'approve' !== ( $_POST['decision'] ?? '' ) ) { $finish( array( 'error' => 'access_denied' ) ); }
        $code = bin2hex( random_bytes( 32 ) );
        $saved = $wpdb->insert( $wpdb->prefix . 'wpcmcp_grants', array(
            'id' => bin2hex( random_bytes( 16 ) ), 'client' => $client->id, 'user_id' => get_current_user_id(),
            'resource' => wpcmcp_url(), 'callback' => $uri, 'challenge' => $challenge,
            'code_hash' => hash( 'sha256', $code ), 'expires' => time() + 60,
        ) );
        $finish( $saved ? array( 'code' => $code ) : array( 'error' => 'server_error' ) );
    }
    send_frame_options_header();
    header( 'Referrer-Policy: no-referrer' );
    header( 'Content-Type: text/html; charset=UTF-8' );
    ?>
    <!doctype html><html <?php language_attributes(); ?>><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php esc_html_e( 'Connect to WordPress', 'content-mcp' ); ?></title>
    <main><h1><?php echo esc_html( $client->name ); ?></h1>
    <p><?php esc_html_e( 'Allow this client to read and edit posts and pages and create drafts using your WordPress permissions? HTML may contain scripts. The client can change live content when published edits are enabled and the request confirms the change.', 'content-mcp' ); ?></p>
    <?php
    $settings = wpcmcp_settings();
    $labels = wpcmcp_permissions();
    $permissions = array_keys( array_filter( array_intersect_key( $settings, $labels ) ) );
    if ( $permissions ) {
        echo '<p><strong>' . esc_html__( 'Additional access requested', 'content-mcp' ) . '</strong></p><ul>';
        foreach ( $permissions as $permission ) {
            echo '<li>' . esc_html( $labels[ $permission ] ) . '</li>';
        }
        echo '</ul>';
    }
    // The client chooses its own name, so show where the sign-in goes; approve only if you started it there.
    $return_host = (string) wp_parse_url( $uri, PHP_URL_HOST );
    $return_port = wp_parse_url( $uri, PHP_URL_PORT );
    ?>
    <p><?php
    printf(
        /* translators: %s: host name the browser returns to, e.g. chatgpt.com */
        esc_html__( 'After you choose, you will return to %s. Approve only if you started this connection there yourself.', 'content-mcp' ),
        '<strong>' . esc_html( $return_host . ( $return_port ? ':' . $return_port : '' ) ) . '</strong>'
    );
    ?></p>
    <form method="post" action="<?php echo esc_url( $url ); ?>"><?php wp_nonce_field( $action, '_wpnonce', false ); ?>
    <button name="decision" value="approve"><?php esc_html_e( 'Approve', 'content-mcp' ); ?></button>
    <button name="decision" value="deny"><?php esc_html_e( 'Deny', 'content-mcp' ); ?></button></form></main></html>
    <?php
    exit;
}

// An authenticated grant ID lets us recognize spent refresh tokens without retaining token history.
function wpcmcp_refresh_token( $grant_id ) {
    $payload = $grant_id . '.' . bin2hex( random_bytes( 32 ) );
    return $payload . '.' . hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
}

function wpcmcp_grant_allowed( $grant ) {
    if ( ! wpcmcp_user_allowed( $grant->user_id ) ) {
        wpcmcp_revoke_user( $grant->user_id );
        return false;
    }
    return $grant->resource === wpcmcp_url() && in_array( $grant->callback, wpcmcp_settings()['callbacks'], true );
}

function wpcmcp_exchange( $args ) {
    global $wpdb;
    $table = $wpdb->prefix . 'wpcmcp_grants';
    $type = $args['grant_type'] ?? '';
    $client = wpcmcp_client( $args['client_id'] ?? '' );
    if ( ! $client ) { wpcmcp_error( 'invalid_client' ); }
    if ( isset( $args['resource'] ) && wpcmcp_url() !== $args['resource'] ) { wpcmcp_error( 'invalid_target' ); }
    if ( isset( $args['scope'] ) && 'content' !== $args['scope'] ) { wpcmcp_error( 'invalid_scope' ); }
    if ( 'authorization_code' === $type ) {
        $code = $args['code'] ?? '';
        $verifier = $args['code_verifier'] ?? '';
        if ( ! is_string( $code ) || ! is_string( $verifier ) || ! preg_match( '/^[A-Za-z0-9._~-]{43,128}$/D', $verifier ) ) { wpcmcp_error( 'invalid_grant' ); }
        $column = 'code_hash';
        $digest = hash( 'sha256', $code );
        $grant = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE code_hash=%s AND client=%s", $digest, $client->id ) );
        $challenge = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
        if ( ! $grant || ! hash_equals( $grant->challenge, $challenge ) || $grant->callback !== ( $args['redirect_uri'] ?? '' ) ) { wpcmcp_error( 'invalid_grant' ); }
    } elseif ( 'refresh_token' === $type ) {
        $token = $args['refresh_token'] ?? '';
        if ( ! is_string( $token ) || ! preg_match( '/^([a-f0-9]{32})\.([a-f0-9]{64})\.([a-f0-9]{64})$/D', $token, $parts ) ||
            ! hash_equals( hash_hmac( 'sha256', $parts[1] . '.' . $parts[2], wp_salt( 'auth' ) ), $parts[3] ) ) { wpcmcp_error( 'invalid_grant' ); }
        $column = 'refresh_hash';
        $digest = hash( 'sha256', $token );
        $grant = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id=%s AND client=%s", $parts[1], $client->id ) );
        if ( ! $grant ) { wpcmcp_error( 'invalid_grant' ); }
        if ( ! hash_equals( (string) $grant->refresh_hash, $digest ) ) {
            $wpdb->delete( $table, array( 'id' => $grant->id ) );
            wpcmcp_error( 'invalid_grant' );
        }
    } else {
        wpcmcp_error( 'unsupported_grant_type' );
    }
    if ( ! wpcmcp_grant_allowed( $grant ) ) { wpcmcp_error( 'invalid_grant' ); }
    $access = bin2hex( random_bytes( 32 ) );
    $refresh = wpcmcp_refresh_token( $grant->id );
    $now = time();
    $updated = $wpdb->query( $wpdb->prepare( "UPDATE $table SET code_hash=NULL, access_hash=%s, refresh_hash=%s, access_until=%d, expires=%d WHERE id=%s AND $column=%s AND expires>%d",
        hash( 'sha256', $access ), hash( 'sha256', $refresh ), $now + HOUR_IN_SECONDS, $now + 180 * DAY_IN_SECONDS, $grant->id, $digest, $now ) );
    if ( 1 !== $updated ) {
        if ( 0 === $updated && 'refresh_token' === $type ) { $wpdb->delete( $table, array( 'id' => $grant->id ) ); }
        wpcmcp_error( false === $updated ? 'server_error' : 'invalid_grant', false === $updated ? 500 : 400 );
    }
    wp_send_json( array( 'access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => HOUR_IN_SECONDS, 'refresh_token' => $refresh, 'scope' => 'content' ) );
}

function wpcmcp_bearer() {
    global $wpdb;
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if ( '' === $header ) { $header = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''; }
    if ( preg_match( '/^Bearer ([a-f0-9]{64})$/iD', $header, $match ) ) {
        $grant = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpcmcp_grants WHERE access_hash=%s AND access_until>%d", hash( 'sha256', $match[1] ), time() ) );
        if ( $grant && wpcmcp_grant_allowed( $grant ) ) {
            wp_set_current_user( (int) $grant->user_id );
            return $grant;
        }
    }
    header( 'WWW-Authenticate: Bearer resource_metadata="' . wpcmcp_metadata_url() . '"' );
    wpcmcp_error( 'invalid_token', 401 );
}
```

</details>

**Check your work.** The registration, consent and token functions must agree on the same callback. The discovery documents and the token response must agree on the `content` scope.

## 07 / Route MCP traffic and handle uninstall

Create `includes/mcp.php`. This is the file the entry point loads. It includes the five supporting files and hooks into `parse_request` before the normal REST response handling. The MCP endpoint accepts JSON-RPC requests over [Streamable HTTP](https://modelcontextprotocol.io/specification/2025-11-25/basic/transports). This implementation uses JSON responses and declines a standalone GET stream with HTTP 405.

For a site at the domain root with pretty permalinks, these are the paths.

| Path | Purpose |
| --- | --- |
| `/.well-known/oauth-protected-resource` | Identify the resource and authorization server |
| `/.well-known/oauth-authorization-server` | Advertise registration, consent and token URLs |
| `/wp-json/content-mcp/v1/oauth/register` | Register a client |
| `/wp-json/content-mcp/v1/oauth/authorize` | Sign in and approve |
| `/wp-json/content-mcp/v1/oauth/token` | Exchange a code or refresh a token |
| `/wp-json/content-mcp/v1/mcp` | Handle the MCP conversation |

Follow the switch in `wpcmcp_rpc()`. The client sends `initialize`, then `notifications/initialized`, then `tools/list`. The server responds to `tools/call` by validating the name, invoking the handler, logging the outcome and returning text content. For this build the preferred protocol revision is `2025-11-25`.


<details>
<summary>Full file · includes/mcp.php</summary>

```php
<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/mcp-admin.php';
require_once __DIR__ . '/mcp-oauth.php';
require_once __DIR__ . '/fields.php';
require_once __DIR__ . '/tools.php';
require_once __DIR__ . '/save.php';

// Handle just these wire endpoints before REST cookie authentication or JSON re-encoding.
add_action( 'parse_request', 'wpcmcp_route', 1 );

function wpcmcp_url( $route = 'mcp' ) {
    return rest_url( 'content-mcp/v1/' . $route );
}

function wpcmcp_metadata_url() {
    return home_url( '/.well-known/oauth-protected-resource' );
}

function wpcmcp_error( $code, $status = 400 ) {
    wp_send_json( array( 'error' => $code ), $status );
}

function wpcmcp_method( $allowed ) {
    if ( ! in_array( $_SERVER['REQUEST_METHOD'], $allowed, true ) ) {
        header( 'Allow: ' . implode( ', ', $allowed ) );
        wpcmcp_error( 'method_not_allowed', 405 );
    }
}

function wpcmcp_route( $wp ) {
    $route = $wp->query_vars['rest_route'] ?? '';
    $path = wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH );
    $home_path = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
    $protected = $home_path . '/.well-known/oauth-protected-resource';
    $authorization = $home_path . '/.well-known/oauth-authorization-server';
    $suffix = '/' . rest_get_url_prefix() . '/content-mcp/v1/mcp';
    $resource_doc = in_array( $path, array( $protected, $protected . $suffix ), true );
    $issuer_doc = in_array( $path, array( $authorization, $authorization . $suffix ), true );
    if ( ! $resource_doc && ! $issuer_doc && ! in_array( $route, array( '/content-mcp/v1/mcp', '/content-mcp/v1/oauth/register', '/content-mcp/v1/oauth/authorize', '/content-mcp/v1/oauth/token' ), true ) ) { return; }
    nocache_headers();
    header( 'Cache-Control: no-store, private, max-age=0' );
    header( 'Referrer-Policy: no-referrer' );
    if ( ! wpcmcp_settings()['enabled'] ) { wpcmcp_error( 'not_found', 404 ); }
    if ( ! is_ssl() ) { wpcmcp_error( 'https_required', 403 ); }
    if ( $resource_doc || $issuer_doc ) {
        wpcmcp_method( array( 'GET' ) );
        $issuer = untrailingslashit( home_url() );
        if ( $resource_doc ) {
            wp_send_json( array( 'resource' => wpcmcp_url(), 'authorization_servers' => array( $issuer ), 'scopes_supported' => array( 'content' ), 'bearer_methods_supported' => array( 'header' ) ) );
        }
        wp_send_json( array(
            'issuer' => $issuer, 'authorization_endpoint' => wpcmcp_url( 'oauth/authorize' ), 'token_endpoint' => wpcmcp_url( 'oauth/token' ),
            'authorization_response_iss_parameter_supported' => true,
            'registration_endpoint' => wpcmcp_url( 'oauth/register' ), 'response_types_supported' => array( 'code' ),
            'grant_types_supported' => array( 'authorization_code', 'refresh_token' ), 'code_challenge_methods_supported' => array( 'S256' ),
            'token_endpoint_auth_methods_supported' => array( 'none' ), 'scopes_supported' => array( 'content' ),
        ) );
    }
    if ( '/content-mcp/v1/oauth/authorize' === $route ) {
        wpcmcp_method( array( 'GET', 'POST' ) );
        wpcmcp_authorize();
    }
    if ( '/content-mcp/v1/oauth/token' === $route ) {
        wpcmcp_method( array( 'POST' ) );
        wpcmcp_exchange( wp_unslash( $_POST ) );
    }
    if ( '/content-mcp/v1/oauth/register' === $route ) {
        wpcmcp_method( array( 'POST' ) );
        $key = 'wpcmcp_dcr_' . md5( $_SERVER['REMOTE_ADDR'] ?? '' );
        $count = (int) get_transient( $key );
        if ( $count >= 20 ) { header( 'Retry-After: 60' ); wpcmcp_error( 'rate_limited', 429 ); }
        set_transient( $key, $count + 1, MINUTE_IN_SECONDS );
        $body = file_get_contents( 'php://input', false, null, 0, 16385 );
        if ( strlen( $body ) > 16384 ) { wpcmcp_error( 'request_too_large', 413 ); }
        $data = json_decode( $body, true );
        if ( ! is_array( $data ) ) { wpcmcp_error( 'invalid_client_metadata' ); }
        wpcmcp_register( $data );
    }
    wpcmcp_method( array( 'POST' ) );
    $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
    if ( null !== $origin ) {
        $site = wp_parse_url( home_url() );
        $allowed = 'https://' . $site['host'] . ( isset( $site['port'] ) ? ':' . $site['port'] : '' );
        if ( $origin !== $allowed ) { wpcmcp_error( 'invalid_origin', 403 ); }
    }
    $grant = wpcmcp_bearer();
    if ( 'application/json' !== strtolower( trim( explode( ';', $_SERVER['CONTENT_TYPE'] ?? '' )[0] ) ) ) { wpcmcp_error( 'unsupported_media_type', 415 ); }
    $versions = array( '2025-11-25', '2025-06-18', '2025-03-26' );
    $version = $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? '2025-03-26';
    if ( ! in_array( $version, $versions, true ) ) { wpcmcp_error( 'unsupported_protocol_version' ); }
    // A JSON escape can represent one byte of ASCII as six bytes on the wire.
    $limit = 12 * MB_IN_BYTES + 65536;
    $body = file_get_contents( 'php://input', false, null, 0, $limit + 1 );
    if ( strlen( $body ) > $limit ) { wpcmcp_error( 'request_too_large', 413 ); }
    $message = json_decode( $body, false, 32 );
    $parse_error = json_last_error();
    $batch = is_array( $message ) && $message && '2025-03-26' === $version;
    $cost = $batch ? count( $message ) : 1;
    global $wpdb;
    $minute = intdiv( time(), 60 );
    $allowed = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}wpcmcp_clients SET requests=IF(window_id=%d,requests,0)+%d, window_id=%d WHERE id=%s AND IF(window_id=%d,requests,0)+%d<=60", $minute, $cost, $minute, $grant->client, $minute, $cost ) );
    if ( false === $allowed ) { wpcmcp_error( 'server_error', 500 ); }
    if ( ! $allowed ) { header( 'Retry-After: ' . ( 60 - time() % 60 ) ); wpcmcp_error( 'rate_limited', 429 ); }
    if ( JSON_ERROR_NONE !== $parse_error ) { wp_send_json( wpcmcp_rpc_error( null, -32700, 'Parse error' ), 400 ); }
    $responses = array();
    foreach ( $batch ? $message : array( $message ) as $item ) {
        $response = wpcmcp_rpc( $item, $versions, $grant );
        if ( null !== $response ) { $responses[] = $response; }
    }
    if ( ! $responses ) { status_header( 202 ); exit; }
    wp_send_json( $batch ? $responses : $responses[0] );
}

function wpcmcp_rpc_error( $id, $code, $message ) {
    return array( 'jsonrpc' => '2.0', 'id' => $id, 'error' => array( 'code' => $code, 'message' => $message ) );
}

function wpcmcp_rpc( $request, $versions, $grant ) {
    global $wpdb;
    if ( ! is_object( $request ) || '2.0' !== ( $request->jsonrpc ?? '' ) || ! is_string( $request->method ?? null ) ||
        ( property_exists( $request, 'id' ) && ! is_int( $request->id ) && ! is_string( $request->id ) ) ) {
        return wpcmcp_rpc_error( null, -32600, 'Invalid request' );
    }
    if ( ! property_exists( $request, 'id' ) ) { return null; }
    $id = $request->id;
    $params = $request->params ?? new stdClass();
    if ( ! is_object( $params ) ) { return wpcmcp_rpc_error( $id, -32602, 'Invalid params' ); }
    switch ( $request->method ) {
        case 'initialize':
            if ( ! is_string( $params->protocolVersion ?? null ) || ! is_object( $params->capabilities ?? null ) || ! is_object( $params->clientInfo ?? null ) ) {
                return wpcmcp_rpc_error( $id, -32602, 'Invalid initialization parameters' );
            }
            $result = array(
                'protocolVersion' => in_array( $params->protocolVersion, $versions, true ) ? $params->protocolVersion : $versions[0],
                'capabilities' => array( 'tools' => new stdClass() ), 'serverInfo' => array( 'name' => 'Content MCP', 'version' => WPCMCP_VERSION ),
            );
            break;
        case 'ping':
            $result = new stdClass();
            break;
        case 'tools/list':
            $result = array( 'tools' => array_values( wpcmcp_tools() ) );
            break;
        case 'tools/call':
            $name = $params->name ?? null;
            $args = $params->arguments ?? new stdClass();
            $tool = is_string( $name ) ? ( wpcmcp_tools()[ $name ] ?? null ) : null;
            if ( ! $tool || ! is_object( $args ) ) {
                return wpcmcp_rpc_error( $id, -32602, 'Unknown tool or invalid arguments' );
            }
            $out = wpcmcp_content_tool( $tool, (array) $args );
            $error = is_wp_error( $out );
            $content_id = ! $error && isset( $out['id'] ) ? $out['id'] : ( is_int( $args->id ?? null ) ? max( 0, $args->id ) : 0 );
            $wpdb->insert( $wpdb->prefix . 'wpcmcp_audit', array(
                'created' => gmdate( 'Y-m-d H:i:s' ), 'user_id' => $grant->user_id, 'client' => $grant->client,
                'tool' => $name, 'content_id' => $content_id, 'result' => $error ? $out->get_error_code() : 'ok',
            ) );
            $result = array( 'content' => array( array( 'type' => 'text', 'text' => $error ? $out->get_error_message() : wp_json_encode( $out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) ), 'isError' => $error );
            break;
        default:
            return wpcmcp_rpc_error( $id, -32601, 'Method not found' );
    }
    return array( 'jsonrpc' => '2.0', 'id' => $id, 'result' => $result );
}
```

</details>

Finally, create `uninstall.php` at the plugin root. Deactivating stops the cleanup schedule. Deleting the plugin through WordPress removes its own tables, settings and registration counters. Posts and pages remain in WordPress. To revoke access before deactivation, first disable the connector in its settings and save.


<details>
<summary>Full file · uninstall.php</summary>

```php
<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) { exit; }

function wpcmcp_uninstall_site() {
    global $wpdb;
    wp_clear_scheduled_hook( 'wpcmcp_cleanup' );
    foreach ( array( 'grants', 'clients', 'audit' ) as $suffix ) {
        $wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}wpcmcp_$suffix" );
    }
    delete_option( 'wpcmcp_settings' );
    delete_option( 'wpcmcp_schema' );
    $wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->options WHERE option_name LIKE %s OR option_name LIKE %s",
        $wpdb->esc_like( '_transient_wpcmcp_dcr_' ) . '%', $wpdb->esc_like( '_transient_timeout_wpcmcp_dcr_' ) . '%' ) );
}

if ( is_multisite() ) {
    $offset = 0;
    do {
        $sites = get_sites( array( 'fields' => 'ids', 'number' => 100, 'offset' => $offset ) );
        foreach ( $sites as $site ) {
            switch_to_blog( $site );
            wpcmcp_uninstall_site();
            restore_current_blog();
        }
        $offset += count( $sites );
    } while ( count( $sites ) === 100 );
} else {
    wpcmcp_uninstall_site();
}
```

</details>

**Check your work.** Confirm all eight filenames match the tree in step 1. ZIP the whole `content-mcp` folder if you want to install it through the WordPress uploader.

## 08 / Activate and connect

1. Activate **Content MCP** in Plugins. In **Settings → Content MCP**, copy the displayed server URL. Keep the published-content option off.
2. Before enabling the connector, run the first command below against your own staging host. Expect HTTP 404. Enable the connector, save, then repeat. Expect HTTP 401 with a `WWW-Authenticate` header pointing to the resource metadata. This is the expected challenge without a token.
3. Run the two discovery requests. Both should return JSON. Confirm that `resource` equals the copied URL and the authorization server points to your site.
4. In a compatible MCP client, add a remote HTTP server using the copied URL. Choose OAuth with dynamic registration. Verify the callback in **Advanced settings → Allowed redirect URLs**, sign in and review the return domain before approving.
5. Ask the client to list the available tools. Check for the first eight names and the additional actions you enabled.

```sh
curl -i -X POST https://example.com/wp-json/content-mcp/v1/mcp
curl -i https://example.com/.well-known/oauth-protected-resource
curl -i https://example.com/.well-known/oauth-authorization-server
```

These unauthenticated checks require no secrets. Replace example.com with your host. In Windows PowerShell, use `curl.exe`. Configure your web server to route the two discovery paths to WordPress, preserve the Authorization header and bypass full-page caches for MCP and OAuth. Only one service should own the root discovery URLs.

## 09 / Test edits and permissions

Run these exercises on disposable items. You can use the prompts directly in the connected client. The JSON shows the request body your client sends after authentication and initialization. Substitute real IDs from the creation responses.

### Exercise A · Change a post headline

> Create a draft post titled “Winter opening hours” with one paragraph saying “We open at nine.” Return its ID and preview link. Leave it in draft.

Ask the client to read the new draft with `get_post`. Then ask it to change only the headline to “December opening hours”. A title-only edit should look like this.

```json
{
  "jsonrpc": "2.0",
  "id": 10,
  "method": "tools/call",
  "params": {
    "name": "update_post",
    "arguments": {
      "id": 42,
      "title": "December opening hours"
    }
  }
}
```

The outer ID pairs a request with its response. The inner ID identifies the WordPress post. Check the returned `revision_id`, open the post under **Posts → All Posts** and compare the earlier revision. The new title should appear above the original paragraph. The status should still be Draft.

### Exercise B · Replace a page body

> Create a draft page titled “Contact the team”. Use one paragraph with the text “Call us on weekdays.” Return its ID. Read the page back, then replace the body with one native WordPress paragraph saying “Call us Monday to Friday.” Keep the title and draft status.

For native blocks, pass the block comments and set the wrapping option to false. Otherwise the server encloses the submitted markup in a Custom HTML block.

```json
{
  "jsonrpc": "2.0",
  "id": 11,
  "method": "tools/call",
  "params": {
    "name": "update_page",
    "arguments": {
      "id": 57,
      "content_html": "<!-- wp:paragraph --><p>Call us Monday to Friday.</p><!-- /wp:paragraph -->",
      "wrap_in_html_block": false
    }
  }
}
```

Open **Pages → All Pages** and check that the block editor recognises the paragraph. On a real multi-block page, first call `get_page`, edit the returned `content`, then send the entire updated body in `content_html`. Sending only one paragraph replaces everything else.

### Exercise C · Check the published-content guard

Manually publish a disposable **staging** item in WordPress. Ask the client to change its title while the site option is off. Expect a tool error. Now turn on **Allow updates to published posts and pages**, save and reconnect. A request without confirmation should still fail. After reviewing the exact change, use the matching update tool with these arguments, replacing 57 with the test ID.

```json
{
  "id": 57,
  "title": "Contact our team",
  "confirm_published": true
}
```

Verify the new title on the staging front end, then turn the published-content option off. In **Connected clients and audit log**, check the failed and successful calls. To test recovery, restore the previous title and body from the WordPress Revisions screen. Revoke the client and confirm it needs a new grant.

### Exercise D · Edit a property post

Enable field reading and editing, terms and featured images, then save and reconnect. The following request creates or updates the two custom fields automatically. Use your own draft ID, existing category and tag IDs, and a valid attachment ID. Read the current values first. The arrays replace the entire set of assignments.

```json
{
  "jsonrpc": "2.0",
  "id": 12,
  "method": "tools/call",
  "params": {
    "name": "update_post",
    "arguments": {
      "id": 42,
      "meta": { "property_price": 450000, "property_bedrooms": 3 },
      "category_ids": [7],
      "tag_ids": [9, 12],
      "featured_image_id": 81
    }
  }
}
```

Read the draft back with `get_post`. Verify its headline and body are unchanged and its optional fields match. Add another public field in WordPress and verify it appears automatically on the next read. To remove a field on the test draft, enable field deletion, reconnect and call `update_post` with `{"id":42,"delete_meta":["property_bedrooms"],"confirm_delete_meta":true}`.

### Exercise E · Test the lifecycle on disposable content

On staging, enable the lifecycle permissions and published updates, then reconnect. Create a disposable draft, publish it, revert it to draft and move it to Trash. Look up the trashed ID, restore it, then check it returned as a draft. Try the same sequence with a page. Check the audit log after each action. Only test permanent deletion on a disposable item you have deliberately moved back into Trash. Disable any permissions you no longer need.

### Exercise F · Update protected and structured data

On an administrator account, enable read and edit access, then turn on protected and complex fields. Save, reconnect and fetch a disposable draft with `get_post` or `get_page`. Use its ID below. Confirm the two example field names `features` and `nearby_stop` are safe to change. Check that the SEO plugin on your site permits its fields to be edited.

```json
{
  "jsonrpc": "2.0",
  "id": 13,
  "method": "tools/call",
  "params": {
    "name": "update_post",
    "arguments": {
      "id": 42,
      "meta": {
        "_yoast_wpseo_title": "Two-bedroom home in Dublin",
        "_yoast_wpseo_metadesc": "View the floor plan and arrange a viewing.",
        "_wpca_video_script": "Here is this week's property update.",
        "features": ["Garden", "Garage"],
        "floor_area": { "amount": 95, "unit": "sqm" }
      },
      "meta_multi": { "nearby_stop": ["Station", "Library"] }
    }
  }
}
```

Read the draft again. Expect one array in `meta.features`, an object in `meta.floor_area` and two separate values in `meta_multi.nearby_stop`. Try shortening `nearby_stop` without confirmation and verify that the call fails. Back up your previous field values separately before making any live changes.

## 10 / Diagnose a failed request

| Symptom | First check |
| --- | --- |
| Discovery returns HTML or 404 | Confirm HTTPS, site routing, enabled setting and ownership of the discovery paths. |
| HTTP 401 repeats after sign-in | Check that the host forwards the bearer header and the resource URL matches the saved grant. |
| Approval denied | Check the exact callback, the required edit capability and `unfiltered_html`. This last permission is commonly restricted on multisite. |
| A tool returns `isError: true` | Read its text and find the corresponding result in the audit log. A successful HTTP exchange can still contain a refused edit. |
| `unavailable` | Verify the ID, post type, status and the connected user’s permission to edit that item. |
| `revision_failed` or `revisions_disabled` | Enable revisions, check retention settings and check plugins that filter saves. |
| `integrity_failed` | Compare the submitted block markup with any server-side filters or transformations. |
| HTTP 429 | Wait for the next rate window. The server allows 60 operations per client per minute. |

**Before production use**, test consent, token refresh, revocation, capabilities, the editing exercises and recovery on your own staging configuration. The included sample is intended for learning and staging. Its checks cannot establish compatibility with every host, client or plugin.
