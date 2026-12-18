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
