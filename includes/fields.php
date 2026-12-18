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
