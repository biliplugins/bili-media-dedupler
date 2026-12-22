<?php
/**
 * Remove the plugin's data. Media files are never deleted.
 *
 * @package Bili_Media_Dedupler
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Remove the data of the current site.
 *
 * @return void
 */
function bilimd_uninstall_site() {
	global $wpdb;

	foreach ( array( 'bilimd_settings', 'bilimd_db_version', 'bilimd_queue_token' ) as $option ) {
		delete_option( $option );
	}
	foreach ( array( 'bilimd_file_hash', 'bilimd_trash', 'bilimd_content_backup' ) as $meta_key ) {
		delete_post_meta_by_key( $meta_key );
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- One-time cleanup of the plugin's own index and queue rows; no API covers them once the plugin is inactive.
	if ( $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE table_schema = DATABASE() AND table_name = %s AND index_name = %s', $wpdb->postmeta, 'bilimd_meta_key_value' ) ) ) {
		$wpdb->query( "DROP INDEX bilimd_meta_key_value ON {$wpdb->postmeta}" );
	}

	$table = $wpdb->prefix . 'actionscheduler_groups';
	if ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
		$groups = $wpdb->esc_like( 'bilimd_' ) . '%';
		$wpdb->query( $wpdb->prepare( "DELETE l FROM {$wpdb->prefix}actionscheduler_logs l INNER JOIN {$wpdb->prefix}actionscheduler_actions a ON a.action_id = l.action_id INNER JOIN {$wpdb->prefix}actionscheduler_groups g ON g.group_id = a.group_id WHERE g.slug LIKE %s", $groups ) );
		$wpdb->query( $wpdb->prepare( "DELETE a FROM {$wpdb->prefix}actionscheduler_actions a INNER JOIN {$wpdb->prefix}actionscheduler_groups g ON g.group_id = a.group_id WHERE g.slug LIKE %s", $groups ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}actionscheduler_groups WHERE slug LIKE %s", $groups ) );
	}
	// phpcs:enable
}

if ( is_multisite() ) {
	$bilimd_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $bilimd_site_ids as $bilimd_site_id ) {
		switch_to_blog( $bilimd_site_id );
		bilimd_uninstall_site();
		restore_current_blog();
	}
} else {
	bilimd_uninstall_site();
}

foreach ( array( 'bilimd_duplicates_per_page', 'managemedia_page_bili-media-dedupler-duplicatescolumnshidden' ) as $bilimd_meta_key ) {
	delete_metadata( 'user', 0, $bilimd_meta_key, '', true );
}
