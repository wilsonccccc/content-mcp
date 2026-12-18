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
