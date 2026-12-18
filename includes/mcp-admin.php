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
