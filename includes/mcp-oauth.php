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
