<?php
/**
 * Remove the plugin's settings and database index. Post meta, task history and media files are kept.
 *
 * @package Bili_Media_Dedupler
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Clean up the current site.
 *
 * @return void
 */
function bilimd_uninstall_site() {
	global $wpdb;

	// Without the version option, a reinstall creates the index again.
	foreach ( array( 'bilimd_settings', 'bilimd_db_version', 'bilimd_queue_token' ) as $option ) {
		delete_option( $option );
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- One-time cleanup of the plugin's own index; WordPress has no API for it.
	if ( $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE table_schema = DATABASE() AND table_name = %s AND index_name = %s', $wpdb->postmeta, 'bilimd_meta_key_value' ) ) ) {
		$wpdb->query( "DROP INDEX bilimd_meta_key_value ON {$wpdb->postmeta}" );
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
