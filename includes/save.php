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
