<?php
/**
 * Media deduplication: scan, find, remove, trash, restore and permanent delete.
 *
 * @package Bili_Media_Dedupler
 */

namespace BiliPlugins\MediaDedupler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The deduplication feature.
 */
class Dedupler {

	/**
	 * Attachment meta key holding the file's SHA-256 hash; '' marks a file that was missing when scanned.
	 */
	const HASH_META_KEY = 'bilimd_file_hash';

	/**
	 * Attachment meta key marking an item in the plugin trash.
	 */
	const TRASH_META_KEY = 'bilimd_trash';

	/**
	 * Post meta key recording which trashed attachments changed the post's content or featured image.
	 */
	const BACKUP_META_KEY = 'bilimd_content_backup';

	/**
	 * Object cache group.
	 */
	const CACHE_GROUP = 'bilimd_duplicates';

	/**
	 * REST namespace.
	 */
	const REST_NAMESPACE = 'bili-media-dedupler/v1';

	/**
	 * Setting holding the exclusion keywords.
	 */
	const EXCLUDE_SETTING = 'exclude_keywords';

	/**
	 * WooCommerce product gallery meta key.
	 */
	const GALLERY_META_KEY = '_product_image_gallery';

	/**
	 * Database index on postmeta used by the duplicate queries.
	 */
	const INDEX_NAME = 'bilimd_meta_key_value';

	/**
	 * Option holding the installed database version.
	 */
	const DB_VERSION_OPTION = 'bilimd_db_version';

	/**
	 * Current database version.
	 */
	const DB_VERSION = 1;

	/**
	 * Action Scheduler hook and group of each background job.
	 */
	const SCAN_HOOK    = 'bilimd_index_media';
	const SCAN_GROUP   = 'bilimd_index_media';
	const REMOVE_HOOK  = 'bilimd_process_deduplicate';
	const REMOVE_GROUP = 'bilimd_remove_duplicates';
	const DELETE_HOOK  = 'bilimd_delete_trashed_media';
	const DELETE_GROUP = 'bilimd_delete_trashed';

	/**
	 * Attachments hashed per batch by WP-CLI.
	 */
	const SCAN_BATCH = 50;

	/**
	 * Posts and postmeta rows read per batch while replacing references.
	 */
	const POST_BATCH = 100;
	const META_BATCH = 200;

	/**
	 * Post meta keys whose value is an attachment ID.
	 *
	 * @var string[]
	 */
	const MEDIA_META_KEYS = array(
		'_thumbnail_id',
		'thumbnail_id',
		'image_id',
		'_image_id',
		'media_id',
		'_media_id',
		'attachment_id',
		'_attachment_id',
	);

	/**
	 * Block attributes and nested meta keys whose value is an attachment ID or a list of them.
	 *
	 * @var string[]
	 */
	const MEDIA_ATTRIBUTES = array(
		'id',
		'ids',
		'mediaId',
		'mediaIds',
		'mediaID',
		'media_id',
		'media_ids',
		'imageId',
		'imageIds',
		'imageID',
		'image_id',
		'image_ids',
		'attachmentId',
		'attachmentIds',
		'attachment_id',
		'attachment_ids',
		'thumbnailId',
		'thumbnail_id',
		'_thumbnail_id',
		'backgroundId',
		'backgroundMediaId',
		'backgroundImageId',
		'posterId',
	);

	/*
	 * Setup.
	 */

	/**
	 * Add the feature's hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'admin_init', array( self::class, 'maybe_upgrade' ) );
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
		add_action( 'cli_init', array( self::class, 'register_commands' ) );

		// Hash files as they are saved, while they are still on this server.
		add_action( 'add_attachment', array( self::class, 'hash_on_save' ) );
		add_action( 'edit_attachment', array( self::class, 'hash_on_save' ) );

		add_filter( 'bilimd_exclusion_sql', array( self::class, 'filter_exclusion_sql' ), 10, 2 );
		add_filter( 'bilimd_attachment_excluded', array( self::class, 'filter_attachment_excluded' ), 10, 2 );

		add_action( self::SCAN_HOOK, array( self::class, 'process_scan' ) );
		add_action( self::REMOVE_HOOK, array( self::class, 'process_duplicate' ) );
		add_action( self::DELETE_HOOK, array( self::class, 'process_trashed' ) );
		foreach ( array( self::SCAN_GROUP, self::REMOVE_GROUP, self::DELETE_GROUP ) as $group ) {
			Utils::register_queue( $group );
		}

		if ( class_exists( 'WooCommerce' ) || defined( 'WC_VERSION' ) ) {
			add_filter( 'bilimd_affected_posts_ids', array( self::class, 'replace_in_product_galleries' ), 10, 3 );
			add_action( 'bilimd_restore_media_references', array( self::class, 'restore_product_galleries' ), 10, 3 );
		}

		// Bili Plugins Media Offload, when it is active: protect this plugin's records and hash restored files.
		add_filter( 'bilimo_protected_meta_keys', array( self::class, 'filter_offload_protected_meta_keys' ) );
		add_action( 'bilimo_local_files_restored', array( self::class, 'refresh_hash' ) );
	}

	/**
	 * Activation: create the database index.
	 *
	 * @return void
	 */
	public static function activate(): void {
		if ( ! defined( 'BLP_MLM_VERSION' ) ) {
			self::maybe_upgrade();
		}
	}

	/**
	 * Deactivation: cancel this plugin's waiting background tasks.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		foreach ( array( self::SCAN_GROUP, self::REMOVE_GROUP, self::DELETE_GROUP ) as $group ) {
			Utils::clear_queue( $group );
		}
	}

	/**
	 * Create the database index once per database version; safe on every admin_init.
	 *
	 * @return void
	 */
	public static function maybe_upgrade(): void {
		if ( (int) get_option( self::DB_VERSION_OPTION, 0 ) < self::DB_VERSION ) {
			self::create_index();
			update_option( self::DB_VERSION_OPTION, self::DB_VERSION, true );
		}
	}

	/**
	 * Create the postmeta index used by the duplicate queries.
	 *
	 * @return void
	 */
	private static function create_index(): void {
		global $wpdb;

		$exists = (int) self::query(
			'get_var',
			'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE table_schema = DATABASE() AND table_name = %s AND index_name = %s',
			array( $wpdb->postmeta, self::INDEX_NAME )
		);
		if ( 0 === $exists ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Without this index the duplicate queries scan the whole table; uninstall.php removes it.
			$wpdb->query( "CREATE INDEX bilimd_meta_key_value ON {$wpdb->postmeta} (meta_key(32), meta_value(64))" );
		}
	}

	/**
	 * Prepare and run a query built from this class's own SQL fragments.
	 *
	 * @param string $method wpdb method: get_var, get_col or get_results.
	 * @param string $sql    SQL with a placeholder for every value.
	 * @param array  $params Placeholder values, in order.
	 * @return mixed
	 */
	private static function query( string $method, string $sql, array $params ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared here: $sql holds only fixed fragments and table names, and every value is a placeholder.
		return $wpdb->$method( $wpdb->prepare( $sql, $params ) );
	}

	/**
	 * Run a query() and keep its result for an hour; every change to the duplicates flushes the group.
	 *
	 * @param string $method wpdb method.
	 * @param string $sql    SQL with a placeholder for every value.
	 * @param array  $params Placeholder values, in order.
	 * @return mixed
	 */
	private static function cached_query( string $method, string $sql, array $params ) {
		$cache_key = 'bilimd_' . md5( $method . $sql . wp_json_encode( $params ) );
		$result    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( false === $result ) {
			$result = self::query( $method, $sql, $params );
			wp_cache_set( $cache_key, $result, self::CACHE_GROUP, HOUR_IN_SECONDS );
		}

		return $result;
	}

	/**
	 * Forget cached duplicate lists and counts.
	 *
	 * @return void
	 */
	private static function flush_cache(): void {
		wp_cache_flush_group( self::CACHE_GROUP );
	}

	/*
	 * Exclusion: media whose URL contains a keyword is left out.
	 */

	/**
	 * `bilimd_exclusion_sql`: leave media whose guid holds a keyword out.
	 *
	 * @param array  $exclude `sql` and `params` so far.
	 * @param string $column  Column holding the attachment's guid.
	 * @return array{sql: string, params: array}
	 */
	public static function filter_exclusion_sql( array $exclude, string $column ): array {
		global $wpdb;

		foreach ( self::get_keywords() as $keyword ) {
			$exclude['sql']     .= " AND {$column} NOT LIKE %s";
			$exclude['params'][] = '%' . $wpdb->esc_like( $keyword ) . '%';
		}

		return $exclude;
	}


	/**
	 * `bilimd_attachment_excluded`: whether an attachment's guid holds a keyword.
	 *
	 * @param bool $excluded      Value so far.
	 * @param int  $attachment_id Attachment ID.
	 * @return bool
	 */
	public static function filter_attachment_excluded( bool $excluded, int $attachment_id ): bool {
		$guid = (string) get_post_field( 'guid', $attachment_id, 'raw' );
		foreach ( self::get_keywords() as $keyword ) {
			$excluded = $excluded || false !== stripos( $guid, $keyword );
		}

		return $excluded;
	}


	/**
	 * SQL fragment and values leaving excluded media out.
	 *
	 * @param string $column Column holding the attachment's guid.
	 * @return array{sql: string, params: array}
	 */
	private static function get_exclusion_sql( string $column ): array {
		/**
		 * Filters the SQL that leaves excluded media out of every query.
		 *
		 * @since 1.0.0
		 *
		 * @param array  $exclude `sql` (starting with AND) and `params` for its placeholders.
		 * @param string $column  Column holding the attachment's guid.
		 */
		return apply_filters(
			'bilimd_exclusion_sql',
			array(
				'sql'    => '',
				'params' => array(),
			),
			$column
		);
	}

	/**
	 * The saved exclusion keywords.
	 *
	 * @return string[]
	 */
	private static function get_keywords(): array {
		return array_filter( array_map( 'strval', (array) Utils::get_settings()[ self::EXCLUDE_SETTING ] ), 'strlen' );
	}


	/**
	 * Clean and save the exclusion keywords.
	 *
	 * @param array $raw Keywords.
	 * @return void
	 */
	public static function save_keywords( array $raw ): void {
		$keywords = array();
		foreach ( $raw as $keyword ) {
			// Not sanitize_text_field(): it removes %20 and the like, which file URLs may contain.
			$keywords[] = is_scalar( $keyword ) ? trim( wp_strip_all_tags( wp_check_invalid_utf8( (string) $keyword ), true ) ) : '';
		}

		Utils::update_setting( self::EXCLUDE_SETTING, array_values( array_unique( array_filter( $keywords, 'strlen' ) ) ) );
		self::flush_cache();
	}

	/**
	 * Whether an attachment is excluded.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	private static function is_attachment_excluded( int $attachment_id ): bool {
		/**
		 * Filters whether an attachment is excluded.
		 *
		 * @since 1.0.0
		 *
		 * @param bool $excluded      Whether it is excluded.
		 * @param int  $attachment_id Attachment ID.
		 */
		return (bool) apply_filters( 'bilimd_attachment_excluded', false, $attachment_id );
	}

	/*
	 * Scan: hash every file.
	 */

	/**
	 * `add_attachment` / `edit_attachment`: hash the attachment's file.
	 *
	 * Skipped when the file is not on this server, so an edit never replaces a good hash with an empty one.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return void
	 */
	public static function hash_on_save( $attachment_id ): void {
		$attachment_id = (int) $attachment_id;
		if ( ! $attachment_id || self::is_attachment_excluded( $attachment_id ) ) {
			return;
		}

		$file_path = get_attached_file( $attachment_id );
		if ( ! is_string( $file_path ) || '' === $file_path || ! is_file( $file_path ) ) {
			return;
		}

		self::hash_attachment( $attachment_id );
	}

	/**
	 * Whether a stored value is a real file hash, not the '' missing-file marker.
	 *
	 * @param string $hash Stored hash.
	 * @return bool
	 */
	private static function is_valid_hash( string $hash ): bool {
		return 1 === preg_match( '/^[0-9a-f]{64}$/', $hash );
	}

	/**
	 * `bilimo_local_files_restored`: hash an attachment that has no valid hash yet; a valid one is kept.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return void
	 */
	public static function refresh_hash( int $attachment_id ): void {
		if ( ! self::is_valid_hash( (string) get_post_meta( $attachment_id, self::HASH_META_KEY, true ) ) ) {
			self::hash_on_save( $attachment_id );
		}
	}

	/**
	 * Hash an attachment's file and store the hash.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{hash: string, size: int}|false False when the file is missing or can't be read.
	 */
	private static function hash_attachment( int $attachment_id ) {
		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			return false;
		}

		$path    = (string) get_attached_file( $attachment_id );
		$missing = '' === $path || ! is_file( $path );
		$hash    = ! $missing && is_readable( $path ) ? hash_file( 'sha256', $path ) : false;
		$size    = false !== $hash ? filesize( $path ) : false;
		if ( false === $hash || false === $size ) {
			// A missing file is marked '' (scanned, never a duplicate), but never loses the hash taken while it was here.
			if ( $missing && ! self::is_valid_hash( (string) get_post_meta( $attachment_id, self::HASH_META_KEY, true ) ) ) {
				update_post_meta( $attachment_id, self::HASH_META_KEY, '' );
			}

			/**
			 * Fires when an attachment could not be hashed.
			 *
			 * @since 1.0.0
			 *
			 * @param int $attachment_id Attachment ID.
			 */
			do_action( 'bilimd_hash_attachment_failed', $attachment_id );

			return false;
		}

		$result = array(
			'hash' => $hash,
			'size' => (int) $size,
		);
		update_post_meta( $attachment_id, self::HASH_META_KEY, $hash );

		/**
		 * Fires after an attachment was hashed.
		 *
		 * @since 1.0.0
		 *
		 * @param int   $attachment_id Attachment ID.
		 * @param array $result        `hash` and `size` in bytes.
		 */
		do_action( 'bilimd_attachment_hashed', $attachment_id, $result );

		return $result;
	}


	/**
	 * Queue every attachment that was never scanned.
	 *
	 * @return bool Whether anything was queued.
	 */
	private static function start_scan(): bool {
		Utils::clear_queue( self::SCAN_GROUP );

		/**
		 * Filters the attachments about to be scanned.
		 *
		 * @since 1.0.0
		 *
		 * @param int[] $media_ids Attachment IDs.
		 */
		$media_ids = (array) apply_filters( 'bilimd_index_media_ids', self::get_unscanned_attachments( PHP_INT_MAX ) );
		foreach ( $media_ids as $media_id ) {
			Utils::add_to_queue( self::SCAN_GROUP, self::SCAN_HOOK, array( 'media_id' => (int) $media_id ) );
		}
		if ( $media_ids ) {
			Utils::start_queue( self::SCAN_GROUP );
		}

		return ! empty( $media_ids );
	}


	/**
	 * Scan worker: hash one attachment.
	 *
	 * @param int $media_id Attachment ID.
	 * @return void
	 * @throws \Exception When it can't be hashed, so Action Scheduler marks the action as failed.
	 */
	public static function process_scan( $media_id ): void {
		if ( ! self::hash_attachment( absint( $media_id ) ) ) {
			throw new \Exception( esc_html( sprintf( 'Something went wrong hashing media ID: %d', $media_id ) ) );
		}

		// Leave the server some room between files.
		usleep( 100000 );
	}


	/**
	 * Scan the next attachments right away, for WP-CLI.
	 *
	 * @return array{processed: int, remaining: int}
	 */
	private static function scan_batch(): array {
		$processed = 0;
		foreach ( self::get_unscanned_attachments( self::SCAN_BATCH ) as $attachment_id ) {
			$processed += false !== self::hash_attachment( $attachment_id ) ? 1 : 0;
		}
		$remaining = max( 0, self::get_total_attachments() - self::get_scanned_attachments() );

		/**
		 * Fires after WP-CLI scanned a batch of attachments.
		 *
		 * @since 1.0.0
		 *
		 * @param int  $processed   Attachments scanned.
		 * @param int  $remaining   Attachments left.
		 * @param bool $is_complete Whether nothing is left.
		 */
		do_action( 'bilimd_batch_processed', $processed, $remaining, 0 === $remaining );

		return array(
			'processed' => $processed,
			'remaining' => $remaining,
		);
	}


	/**
	 * Attachments that were never scanned.
	 *
	 * @param int $limit Maximum number of IDs.
	 * @return int[]
	 */
	private static function get_unscanned_attachments( int $limit ): array {
		global $wpdb;

		$exclude = self::get_exclusion_sql( 'p.guid' );
		$sql     = "SELECT p.ID FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = %s
			WHERE p.post_type = 'attachment' AND p.post_status = 'inherit' AND pm.post_id IS NULL {$exclude['sql']}
			ORDER BY p.ID ASC
			LIMIT %d";

		return array_map( 'intval', (array) self::query( 'get_col', $sql, array_merge( array( self::HASH_META_KEY ), $exclude['params'], array( $limit ) ) ) );
	}

	/**
	 * Number of attachments.
	 *
	 * @return int
	 */
	private static function get_total_attachments(): int {
		global $wpdb;

		$exclude = self::get_exclusion_sql( 'p.guid' );
		$sql     = "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE p.post_type = %s AND p.post_status = 'inherit' {$exclude['sql']}";

		return (int) self::query( 'get_var', $sql, array_merge( array( 'attachment' ), $exclude['params'] ) );
	}

	/**
	 * Number of scanned attachments.
	 *
	 * @return int
	 */
	private static function get_scanned_attachments(): int {
		global $wpdb;

		$exclude = self::get_exclusion_sql( 'p.guid' );
		$sql     = "SELECT COUNT(*) FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = %s
			WHERE p.post_type = 'attachment' AND p.post_status = 'inherit' {$exclude['sql']}";

		return (int) self::query( 'get_var', $sql, array_merge( array( self::HASH_META_KEY ), $exclude['params'] ) );
	}

	/**
	 * Scan, duplicate and trash numbers for the dashboard.
	 *
	 * @return array<string, int>
	 */
	public static function get_status(): array {
		return array(
			'total'                => self::get_total_attachments(),
			'media_in_queue'       => Utils::get_pending_count( self::SCAN_GROUP ),
			'indexed'              => self::get_scanned_attachments(),
			'total_duplicates'     => self::count_removable_duplicates(),
			'total_duplicate_size' => self::get_total_duplicate_size(),
			'duplicates_in_queue'  => Utils::get_pending_count( self::REMOVE_GROUP ),
			'total_trashed'        => self::count_trashed_attachments(),
		);
	}

	/*
	 * Find duplicates.
	 */

	/**
	 * FROM and WHERE of the duplicate queries: untrashed attachments sharing a hash.
	 *
	 * @param bool   $skip_original Leave out the original (lowest ID) of each group.
	 * @param string $search        Title search term.
	 * @return array{sql: string, params: array}
	 */
	private static function get_duplicates_sql( bool $skip_original, string $search = '' ): array {
		global $wpdb;

		$inner = self::get_exclusion_sql( 'p_i.guid' );
		$outer = self::get_exclusion_sql( 'p.guid' );
		$sql   = "FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = %s
			INNER JOIN (
				SELECT pm_i.meta_value AS hash, MIN(pm_i.post_id) AS original_id
				FROM {$wpdb->postmeta} pm_i
				INNER JOIN {$wpdb->posts} p_i ON p_i.ID = pm_i.post_id
				LEFT JOIN {$wpdb->postmeta} pm_ti ON pm_ti.post_id = pm_i.post_id AND pm_ti.meta_key = %s
				WHERE pm_i.meta_key = %s
					AND pm_i.meta_value <> ''
					AND p_i.post_type = 'attachment'
					AND p_i.post_status = 'inherit'
					AND pm_ti.meta_id IS NULL
					{$inner['sql']}
				GROUP BY pm_i.meta_value
				HAVING COUNT(*) > 1
			) AS dup_groups ON pm.meta_value = dup_groups.hash
			LEFT JOIN {$wpdb->postmeta} pm_trash ON p.ID = pm_trash.post_id AND pm_trash.meta_key = %s
			WHERE p.post_type = 'attachment'
				AND p.post_status = 'inherit'
				AND pm_trash.meta_id IS NULL
				{$outer['sql']}";

		$params = array_merge( array( self::HASH_META_KEY, self::TRASH_META_KEY, self::HASH_META_KEY ), $inner['params'], array( self::TRASH_META_KEY ), $outer['params'] );
		if ( $skip_original ) {
			$sql .= ' AND p.ID <> dup_groups.original_id';
		}
		if ( '' !== $search ) {
			$sql     .= ' AND p.post_title LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $search ) . '%';
		}

		return array(
			'sql'    => $sql,
			'params' => $params,
		);
	}

	/**
	 * One page of duplicates, each group's original included, ordered by hash.
	 *
	 * @param int    $limit  Maximum number of rows.
	 * @param int    $offset Offset.
	 * @param string $search Title search term.
	 * @return object[] Rows with ID, post_title, post_author, post_date and file_hash.
	 */
	public static function get_duplicate_attachments( int $limit, int $offset, string $search = '' ): array {
		$from = self::get_duplicates_sql( false, $search );
		$sql  = "SELECT p.ID, p.post_title, p.post_author, p.post_date, pm.meta_value AS file_hash {$from['sql']} ORDER BY pm.meta_value ASC, p.ID ASC LIMIT %d OFFSET %d";

		return (array) self::cached_query( 'get_results', $sql, array_merge( $from['params'], array( max( 1, $limit ), max( 0, $offset ) ) ) );
	}

	/**
	 * Number of duplicates, each group's original included.
	 *
	 * @param string $search Title search term.
	 * @return int
	 */
	public static function count_duplicate_attachments( string $search = '' ): int {
		$from = self::get_duplicates_sql( false, $search );

		return (int) self::cached_query( 'get_var', "SELECT COUNT(*) {$from['sql']}", $from['params'] );
	}

	/**
	 * IDs of every duplicate that can be removed: all but each group's original.
	 *
	 * @return int[]
	 */
	private static function get_removable_duplicates(): array {
		$from = self::get_duplicates_sql( true );

		return array_map( 'intval', (array) self::query( 'get_col', "SELECT p.ID {$from['sql']} ORDER BY p.ID ASC", $from['params'] ) );
	}

	/**
	 * Number of duplicates that can be removed.
	 *
	 * @return int
	 */
	private static function count_removable_duplicates(): int {
		$from = self::get_duplicates_sql( true );

		return (int) self::cached_query( 'get_var', "SELECT COUNT(*) {$from['sql']}", $from['params'] );
	}

	/**
	 * Number of groups of duplicates.
	 *
	 * @return int
	 */
	private static function count_duplicate_hashes(): int {
		$from = self::get_duplicates_sql( false );

		return (int) self::query( 'get_var', "SELECT COUNT(DISTINCT pm.meta_value) {$from['sql']}", $from['params'] );
	}

	/**
	 * Disk size of the duplicates that can be removed, every image size included.
	 *
	 * @return int Bytes.
	 */
	private static function get_total_duplicate_size(): int {
		global $wpdb;

		$total = 0;
		foreach ( array_chunk( self::get_removable_duplicates(), 200 ) as $ids ) {
			$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$rows         = (array) self::query( 'get_col', "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attachment_metadata' AND post_id IN ({$placeholders})", $ids );
			foreach ( $rows as $row ) {
				$metadata = Utils::unserialize_data( (string) $row );
				if ( ! is_array( $metadata ) ) {
					continue;
				}

				$total += (int) ( $metadata['filesize'] ?? 0 );
				foreach ( (array) ( $metadata['sizes'] ?? array() ) as $size ) {
					$total += (int) ( $size['filesize'] ?? 0 );
				}
			}
		}

		return $total;
	}

	/**
	 * The attachment kept in place of a duplicate: the lowest other ID with the same hash, not trashed.
	 *
	 * @param int $attachment_id Duplicate's attachment ID.
	 * @return int 0 when there is none.
	 */
	private static function get_original_attachment_id( int $attachment_id ): int {
		global $wpdb;

		$exclude = self::get_exclusion_sql( 'p.guid' );
		$sql     = "SELECT p.ID
			FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = %s
			LEFT JOIN {$wpdb->postmeta} pm_trash ON p.ID = pm_trash.post_id AND pm_trash.meta_key = %s
			WHERE pm.meta_value <> ''
				AND pm.meta_value = (
					SELECT pm_src.meta_value
					FROM {$wpdb->postmeta} pm_src
					WHERE pm_src.post_id = %d AND pm_src.meta_key = %s
					LIMIT 1
				)
				AND p.ID <> %d
				AND p.post_type = 'attachment'
				AND p.post_status = 'inherit'
				AND pm_trash.meta_id IS NULL
				{$exclude['sql']}
			ORDER BY p.ID ASC
			LIMIT 1";

		return (int) self::query( 'get_var', $sql, array_merge( array( self::HASH_META_KEY, self::TRASH_META_KEY, $attachment_id, self::HASH_META_KEY, $attachment_id ), $exclude['params'] ) );
	}

	/*
	 * Remove duplicates: point every reference at the original, then move the duplicate to the plugin trash.
	 */

	/**
	 * Queue every duplicate for removal.
	 *
	 * @return int Number of duplicates queued.
	 */
	private static function start_removal(): int {
		Utils::clear_queue( self::REMOVE_GROUP );

		$ids = self::get_removable_duplicates();
		foreach ( $ids as $media_id ) {
			Utils::add_to_queue( self::REMOVE_GROUP, self::REMOVE_HOOK, array( 'media_id' => $media_id ), 10 );
		}
		if ( $ids ) {
			Utils::start_queue( self::REMOVE_GROUP );
		}

		return count( $ids );
	}

	/**
	 * Removal worker: trash one duplicate.
	 *
	 * @param int $media_id Attachment ID.
	 * @return void
	 */
	public static function process_duplicate( $media_id ): void {
		self::trash_attachment( absint( $media_id ) );
	}

	/**
	 * Point every reference to a duplicate at its original, then move it to the plugin trash.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool False when it is not an attachment.
	 */
	public static function trash_attachment( int $attachment_id ): bool {
		if ( ! $attachment_id || 'attachment' !== get_post_type( $attachment_id ) ) {
			return false;
		}
		if ( self::is_trashed( $attachment_id ) ) {
			return true;
		}

		$affected_post_ids = array();
		$canonical_id      = self::get_original_attachment_id( $attachment_id );
		if ( $canonical_id > 0 ) {
			$url_pairs         = self::get_variant_url_pairs( $attachment_id, $canonical_id );
			$affected_post_ids = array_merge(
				self::replace_in_posts( $attachment_id, $canonical_id, $url_pairs ),
				self::replace_in_meta( $attachment_id, $canonical_id, $url_pairs )
			);

			/**
			 * Filters the posts changed while replacing a duplicate; restoring it changes them back.
			 *
			 * @since 1.0.0
			 *
			 * @param int[] $affected_post_ids Post IDs.
			 * @param int   $canonical_id      Attachment kept.
			 * @param int   $attachment_id     Duplicate being removed.
			 */
			$affected_post_ids = apply_filters( 'bilimd_affected_posts_ids', $affected_post_ids, $canonical_id, $attachment_id );
		}

		$trashed = (bool) update_post_meta(
			$attachment_id,
			self::TRASH_META_KEY,
			array(
				'trashed_at'        => time(),
				'trashed_by'        => get_current_user_id(),
				'canonical_id'      => $canonical_id,
				'affected_post_ids' => wp_parse_id_list( $affected_post_ids ),
			)
		);
		self::flush_cache();

		return $trashed;
	}

	/**
	 * Local URL of an attachment's full file and each size, straight from the stored data, so no URL filter changes them.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, string> Size name (`full` for the original) => URL.
	 */
	private static function get_local_variant_urls( int $attachment_id ): array {
		$file    = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$uploads = wp_get_upload_dir();
		$url     = '';

		// The same three path forms wp_get_attachment_url() handles.
		if ( '' !== $file && false === $uploads['error'] ) {
			$legacy = strpos( $file, 'wp-content/uploads' );
			if ( 0 === strpos( $file, $uploads['basedir'] ) ) {
				$url = str_replace( $uploads['basedir'], $uploads['baseurl'], $file );
			} elseif ( false !== $legacy ) {
				$url = $uploads['baseurl'] . '/' . ltrim( substr( $file, $legacy + strlen( 'wp-content/uploads' ) ), '/' );
			} else {
				$url = $uploads['baseurl'] . '/' . $file;
			}
		}
		if ( '' === $url ) {
			$url = (string) get_post_field( 'guid', $attachment_id, 'raw' );
		}
		if ( '' === $url ) {
			return array();
		}
		if ( is_ssl() && ! is_admin() ) {
			$url = set_url_scheme( $url );
		}

		$urls     = array( 'full' => $url );
		$base     = trailingslashit( dirname( $url ) );
		$metadata = wp_get_attachment_metadata( $attachment_id, true );
		foreach ( (array) ( $metadata['sizes'] ?? array() ) as $size_name => $size ) {
			if ( ! empty( $size['file'] ) && is_string( $size['file'] ) ) {
				$urls[ (string) $size_name ] = $base . ltrim( $size['file'], '/' );
			}
		}

		return $urls;
	}

	/**
	 * URLs of an attachment as written into stored content: local, unless another plugin moved its files.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return array<string, string> Size name => URL.
	 */
	private static function get_stored_variant_urls( int $attachment_id ): array {
		$local = self::get_local_variant_urls( $attachment_id );

		/**
		 * Filters the URLs written into content that is pointed at an attachment.
		 *
		 * A plugin that moved the attachment's files elsewhere returns their new URLs here.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, string> $urls_by_size  Size name => URL. Defaults to the local URLs.
		 * @param int                   $attachment_id Attachment post ID.
		 * @param array<string, string> $local_by_size Size name => local URL.
		 */
		$urls = apply_filters( 'bilimd_attachment_stored_variant_urls', $local, $attachment_id, $local );

		return is_array( $urls ) && ! empty( $urls ) ? $urls : $local;
	}

	/**
	 * Every URL form of an attachment that may appear in stored content.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return array<int, array<string, string>> List of size name => URL maps.
	 */
	private static function get_matchable_variant_urls( int $attachment_id ): array {
		$local = self::get_local_variant_urls( $attachment_id );

		/**
		 * Filters the sets of URLs by which content may reference an attachment.
		 *
		 * A plugin that writes other URLs for the attachment into content adds its own map.
		 *
		 * @since 1.0.0
		 *
		 * @param array<int, array<string, string>> $sets          List of size name => URL maps. Defaults to the local URLs.
		 * @param int                               $attachment_id Attachment post ID.
		 * @param array<string, string>             $local_by_size Size name => local URL.
		 */
		$sets = apply_filters( 'bilimd_attachment_variant_url_sets', array( $local ), $attachment_id, $local );

		return array_values( array_filter( is_array( $sets ) ? $sets : array( $local ), 'is_array' ) );
	}

	/**
	 * Pairs pointing every known URL of one attachment at the same size, else the full size, of another.
	 *
	 * @param int $from_id Source attachment ID.
	 * @param int $to_id   Target attachment ID.
	 * @return array<string, string>
	 */
	private static function get_variant_url_pairs( int $from_id, int $to_id ): array {
		$to_by_size  = self::get_stored_variant_urls( $to_id );
		$to_fallback = $to_by_size['full'] ?? '';
		if ( '' === $to_fallback ) {
			return array();
		}

		$pairs = array();
		foreach ( self::get_matchable_variant_urls( $from_id ) as $from_by_size ) {
			foreach ( $from_by_size as $size => $from_url ) {
				if ( ! is_string( $from_url ) || '' === $from_url ) {
					continue;
				}
				$to_url = isset( $to_by_size[ $size ] ) ? $to_by_size[ $size ] : $to_fallback;
				if ( ! is_string( $to_url ) || '' === $to_url || $from_url === $to_url ) {
					continue;
				}
				$pairs[ $from_url ] = $to_url;
			}
		}

		return $pairs;
	}

	/**
	 * Replace URLs in a string, longest first, so one URL never changes the start of a longer one.
	 *
	 * @param string                $content Content.
	 * @param array<string, string> $pairs   Old URL => new URL.
	 * @return string
	 */
	private static function replace_urls( string $content, array $pairs ): string {
		if ( empty( $pairs ) || '' === $content ) {
			return $content;
		}

		uksort(
			$pairs,
			static function ( $a, $b ) {
				return strlen( (string) $b ) <=> strlen( (string) $a );
			}
		);

		return str_replace( array_keys( $pairs ), array_values( $pairs ), $content );
	}

	/**
	 * Keys under which a number is an attachment ID; no other matching number is ever changed.
	 *
	 * @param string $context `meta` for post meta keys, `attribute` for block attributes and nested meta keys.
	 * @return string[]
	 */
	private static function get_media_id_keys( string $context ): array {
		/**
		 * Filters the keys whose value is an attachment ID, or a list of them, that removing duplicates may change.
		 *
		 * @since 1.0.0
		 *
		 * @param string[] $keys    Keys.
		 * @param string   $context `meta` for post meta keys, `attribute` for block attributes and nested meta keys.
		 */
		$keys = (array) apply_filters( 'bilimd_media_id_keys', 'meta' === $context ? self::MEDIA_META_KEYS : self::MEDIA_ATTRIBUTES, $context );

		return array_values( array_unique( array_filter( array_map( 'strval', $keys ), 'strlen' ) ) );
	}

	/**
	 * Replace a duplicate's ID and URLs in the content of every post, page, synced pattern, template and menu using it.
	 *
	 * @param int                   $from_id   Duplicate's attachment ID.
	 * @param int                   $to_id     Attachment kept.
	 * @param array<string, string> $url_pairs Old URL => new URL.
	 * @return int[] IDs of the posts changed.
	 */
	private static function replace_in_posts( int $from_id, int $to_id, array $url_pairs ): array {
		global $wpdb;

		$likes = array();
		foreach ( array_merge( array_keys( $url_pairs ), array( 'wp-image-' . $from_id, 'attachment_' . $from_id ) ) as $pattern ) {
			$likes[] = '%' . $wpdb->esc_like( (string) $pattern ) . '%';
		}
		$post_types = array_values( array_unique( array_merge( get_post_types( array( 'public' => true ) ), array( 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation' ) ) ) );
		$types_sql  = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
		$likes_sql  = implode( ' OR ', array_fill( 0, count( $likes ), 'post_content LIKE %s' ) );
		$sql        = "SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_type IN ({$types_sql}) AND post_status NOT IN ('trash','auto-draft','inherit') AND ({$likes_sql}) ORDER BY ID ASC LIMIT %d";

		$changed = array();
		$last_id = 0;
		do {
			$post_ids = array_map( 'intval', (array) self::query( 'get_col', $sql, array_merge( array( $last_id ), $post_types, $likes, array( self::POST_BATCH ) ) ) );
			foreach ( $post_ids as $post_id ) {
				$content = (string) get_post_field( 'post_content', $post_id, 'raw' );
				$updated = self::replace_in_content( $content, $from_id, $to_id, $url_pairs );
				if ( $updated !== $content ) {
					self::record_post_backup( $post_id, $from_id, 'content' );
					self::save_post_content( $post_id, $updated );
					$changed[] = $post_id;
				}
			}

			// Each batch starts after the last post read, so a post that can't be changed never stops the rest or repeats.
			$previous_id = $last_id;
			$last_id     = $post_ids ? end( $post_ids ) : $last_id;
		} while ( $last_id > $previous_id );

		return $changed;
	}

	/**
	 * Replace one attachment by another in post content, block-aware.
	 *
	 * @param string                $content   Post content.
	 * @param int                   $from_id   Attachment ID to replace.
	 * @param int                   $to_id     Attachment ID to use.
	 * @param array<string, string> $url_pairs Old URL => new URL.
	 * @return string
	 */
	private static function replace_in_content( string $content, int $from_id, int $to_id, array $url_pairs ): string {
		if ( has_blocks( $content ) ) {
			$updated = false;
			$blocks  = self::replace_in_blocks( parse_blocks( $content ), $from_id, $to_id, $url_pairs, $updated );

			return $updated ? serialize_blocks( $blocks ) : $content;
		}

		$replaced = preg_replace( '/(ids=["\']|id=["\']attachment_|wp-image-)(' . $from_id . ')(["\'\s>]|$)/', '${1}' . $to_id . '${3}', $content );

		return self::replace_urls( is_string( $replaced ) ? $replaced : $content, $url_pairs );
	}

	/**
	 * Replace one attachment by another in block attributes and HTML, inner blocks included.
	 *
	 * @param array                 $blocks    Blocks from parse_blocks().
	 * @param int                   $from_id   Attachment ID to replace.
	 * @param int                   $to_id     Attachment ID to use.
	 * @param array<string, string> $url_pairs Old URL => new URL.
	 * @param bool                  $updated   Set to true when anything changed.
	 * @return array
	 */
	private static function replace_in_blocks( array $blocks, int $from_id, int $to_id, array $url_pairs, bool &$updated ): array {
		// Only whole `id`, `ids` and `data-id` names count, so `data-product-id="5"` is left alone.
		$id_pattern = '/(wp-image-|attachment_|(?<![\w-])(?:data-)?ids?=["\']|(?<![\w-])ids?[:=])(' . $from_id . ')(["\'\s,}]|$)/';
		$replace    = static function ( $html ) use ( $id_pattern, $to_id, $url_pairs, &$updated ) {
			if ( ! is_string( $html ) || '' === $html ) {
				return $html;
			}
			$new     = (string) preg_replace( $id_pattern, '${1}' . $to_id . '${3}', self::replace_urls( $html, $url_pairs ) );
			$updated = $updated || $new !== $html;

			return $new;
		};

		foreach ( $blocks as &$block ) {
			if ( ! empty( $block['attrs'] ) && self::replace_in_value( $block['attrs'], $from_id, $to_id, $url_pairs, false ) ) {
				$updated = true;
			}
			$block['innerHTML']    = $replace( $block['innerHTML'] ?? '' );
			$block['innerContent'] = array_map( $replace, $block['innerContent'] ?? array() );
			if ( ! empty( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = self::replace_in_blocks( $block['innerBlocks'], $from_id, $to_id, $url_pairs, $updated );
			}
		}

		return $blocks;
	}

	/**
	 * Replace a duplicate's URLs in all post meta, and its ID in post meta known to hold attachment IDs.
	 *
	 * @param int                   $from_id   Duplicate's attachment ID.
	 * @param int                   $to_id     Attachment kept.
	 * @param array<string, string> $url_pairs Old URL => new URL.
	 * @return int[] IDs of the posts whose featured image changed.
	 */
	private static function replace_in_meta( int $from_id, int $to_id, array $url_pairs ): array {
		global $wpdb;

		$id_keys   = self::get_media_id_keys( 'meta' );
		$protected = self::get_protected_meta_keys();
		$likes     = array( '%' . $wpdb->esc_like( 'i:' . $from_id . ';' ) . '%' );
		foreach ( array_keys( $url_pairs ) as $url ) {
			$likes[] = '%' . $wpdb->esc_like( (string) $url ) . '%';
		}

		$conditions = array_fill( 0, count( $likes ), 'pm.meta_value LIKE %s' );
		$params     = $likes;
		if ( $id_keys ) {
			$conditions[] = '( pm.meta_value = %s AND pm.meta_key IN (' . implode( ',', array_fill( 0, count( $id_keys ), '%s' ) ) . ') )';
			$params       = array_merge( $params, array( (string) $from_id ), $id_keys );
		}
		$protected_sql = implode( ',', array_fill( 0, count( $protected ), '%s' ) );
		$sql           = "SELECT pm.meta_id, pm.post_id, pm.meta_key, pm.meta_value
			FROM {$wpdb->postmeta} pm
			INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			WHERE pm.meta_id > %d
				AND pm.meta_key NOT IN ({$protected_sql})
				AND p.post_type <> 'revision'
				AND p.post_status NOT IN ('trash','auto-draft')
				AND (" . implode( ' OR ', $conditions ) . ')
			ORDER BY pm.meta_id ASC
			LIMIT %d';

		$thumbnail_post_ids = array();
		$last_id            = 0;
		do {
			$rows        = (array) self::query( 'get_results', $sql, array_merge( array( $last_id ), $protected, $params, array( self::META_BATCH ) ) );
			$previous_id = $last_id;
			foreach ( $rows as $row ) {
				$last_id   = (int) $row->meta_id;
				$is_id_key = in_array( $row->meta_key, $id_keys, true );
				$value     = is_serialized( $row->meta_value ) ? Utils::unserialize_data( $row->meta_value ) : $row->meta_value;
				// Null: broken data or an object, which can't be saved back safely.
				if ( null === $value || ! self::replace_in_value( $value, $from_id, $to_id, $url_pairs, $is_id_key ) ) {
					continue;
				}

				if ( '_thumbnail_id' === $row->meta_key ) {
					self::record_post_backup( (int) $row->post_id, $from_id, 'thumbnail' );
					$thumbnail_post_ids[] = (int) $row->post_id;
				}
				// By meta ID, so other rows with the same key keep their own value.
				update_metadata_by_mid( 'post', $last_id, $value );
			}
		} while ( $last_id > $previous_id );

		return $thumbnail_post_ids;
	}

	/**
	 * Replace an attachment's URLs anywhere in a value, and its ID under keys known to hold attachment IDs.
	 *
	 * @param mixed                 $value     Value, changed in place.
	 * @param int                   $from_id   Attachment ID to replace.
	 * @param int                   $to_id     Attachment ID to use.
	 * @param array<string, string> $url_pairs Old URL => new URL.
	 * @param bool                  $is_id     Whether the value's own key holds attachment IDs.
	 * @return bool Whether anything changed.
	 */
	private static function replace_in_value( &$value, int $from_id, int $to_id, array $url_pairs, bool $is_id ): bool {
		if ( is_array( $value ) ) {
			$id_keys = self::get_media_id_keys( 'attribute' );
			$changed = false;
			foreach ( $value as $key => &$item ) {
				// Items of a plain list belong to the list's own key.
				if ( self::replace_in_value( $item, $from_id, $to_id, $url_pairs, is_int( $key ) ? $is_id : in_array( $key, $id_keys, true ) ) ) {
					$changed = true;
				}
			}

			return $changed;
		}
		if ( ! is_int( $value ) && ! is_string( $value ) ) {
			return false;
		}
		if ( $is_id && (string) $from_id === (string) $value ) {
			$value = is_int( $value ) ? $to_id : (string) $to_id;
			return true;
		}

		$new     = is_string( $value ) ? self::replace_urls( $value, $url_pairs ) : $value;
		$changed = $new !== $value;
		$value   = $new;

		return $changed;
	}

	/**
	 * Post meta keys that replacement never changes: WordPress's attachment records and this plugin's own.
	 *
	 * @return string[]
	 */
	private static function get_protected_meta_keys(): array {
		/**
		 * Filters the post meta keys that replacing media references never changes.
		 *
		 * @since 1.0.0
		 *
		 * @param string[] $keys Meta keys.
		 */
		$keys = apply_filters( 'bilimd_protected_meta_keys', array( '_wp_attached_file', '_wp_attachment_metadata', self::TRASH_META_KEY, self::BACKUP_META_KEY ) );

		return array_values( array_unique( array_filter( array_map( 'strval', (array) $keys ), 'strlen' ) ) );
	}

	/**
	 * `bilimo_protected_meta_keys`: offloading never changes this plugin's trash and backup records.
	 *
	 * @param string[] $keys Meta keys.
	 * @return string[]
	 */
	public static function filter_offload_protected_meta_keys( $keys ): array {
		return array_merge( (array) $keys, array( self::TRASH_META_KEY, self::BACKUP_META_KEY ) );
	}

	/**
	 * Save a post's content without creating a revision or changing its modified date.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $content New content.
	 * @return void
	 */
	private static function save_post_content( int $post_id, string $content ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wp_update_post() would add a revision, change the modified date and run save_post for every post; the cache is cleaned below.
		$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );
	}

	/*
	 * WooCommerce product galleries.
	 */

	/**
	 * `bilimd_affected_posts_ids`: replace a duplicate in every product gallery.
	 *
	 * @param int[] $affected_post_ids Posts changed so far.
	 * @param int   $canonical_id      Attachment kept.
	 * @param int   $attachment_id     Duplicate being removed.
	 * @return int[]
	 */
	public static function replace_in_product_galleries( array $affected_post_ids, int $canonical_id, int $attachment_id ): array {
		global $wpdb;

		$last_id = 0;
		do {
			$rows        = (array) self::query(
				'get_results',
				"SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_id > %d AND meta_key = %s AND FIND_IN_SET( %s, REPLACE( meta_value, ' ', '' ) ) ORDER BY meta_id ASC LIMIT %d",
				array( $last_id, self::GALLERY_META_KEY, (string) $attachment_id, self::META_BATCH )
			);
			$previous_id = $last_id;
			foreach ( $rows as $row ) {
				$last_id = (int) $row->meta_id;
				$updated = self::replace_in_id_list( $row->meta_value, $attachment_id, $canonical_id );
				if ( $updated !== $row->meta_value ) {
					update_metadata_by_mid( 'post', $last_id, $updated );
					$affected_post_ids[] = (int) $row->post_id;
				}
			}
		} while ( $last_id > $previous_id );

		return $affected_post_ids;
	}

	/**
	 * `bilimd_restore_media_references`: put a restored attachment back in the galleries it was replaced in.
	 *
	 * @param int   $canonical_id      Attachment that replaced it.
	 * @param int   $attachment_id     Attachment being restored.
	 * @param int[] $affected_post_ids Posts changed when it was removed.
	 * @return void
	 */
	public static function restore_product_galleries( int $canonical_id, int $attachment_id, array $affected_post_ids ): void {
		foreach ( $affected_post_ids as $post_id ) {
			if ( 'product' !== get_post_type( $post_id ) ) {
				continue;
			}

			$current  = (string) get_post_meta( $post_id, self::GALLERY_META_KEY, true );
			$restored = self::replace_in_id_list( $current, $canonical_id, $attachment_id );
			if ( $restored !== $current ) {
				update_post_meta( $post_id, self::GALLERY_META_KEY, $restored );
			}
		}
	}

	/**
	 * Replace an ID in a comma-separated list, keeping each ID once.
	 *
	 * @param string $ids     Comma-separated IDs.
	 * @param int    $from_id ID to replace.
	 * @param int    $to_id   ID to use.
	 * @return string The list as it was when it doesn't hold the ID or isn't a list of IDs.
	 */
	private static function replace_in_id_list( string $ids, int $from_id, int $to_id ): string {
		if ( ! preg_match( '/^\s*\d+(?:\s*,\s*\d+)*\s*$/', $ids ) ) {
			return $ids;
		}

		$list = array_map( 'trim', explode( ',', $ids ) );
		if ( ! in_array( (string) $from_id, $list, true ) ) {
			return $ids;
		}

		foreach ( $list as &$id ) {
			$id = (string) $from_id === $id ? (string) $to_id : $id;
		}
		unset( $id );

		return implode( ',', array_unique( $list ) );
	}

	/*
	 * Plugin trash and restore.
	 */

	/**
	 * Whether an attachment is in the plugin trash.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public static function is_trashed( int $attachment_id ): bool {
		return null !== self::get_trash_info( $attachment_id );
	}

	/**
	 * What was recorded when an attachment was trashed.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{trashed_at: int, trashed_by: int, canonical_id: int, affected_post_ids: int[]}|null Null when it is not trashed.
	 */
	private static function get_trash_info( int $attachment_id ): ?array {
		$info = get_post_meta( $attachment_id, self::TRASH_META_KEY, true );
		if ( ! is_array( $info ) || ! isset( $info['trashed_at'] ) ) {
			return null;
		}

		return array(
			'trashed_at'        => (int) $info['trashed_at'],
			'trashed_by'        => (int) ( $info['trashed_by'] ?? 0 ),
			'canonical_id'      => (int) ( $info['canonical_id'] ?? 0 ),
			'affected_post_ids' => array_map( 'absint', (array) ( $info['affected_post_ids'] ?? array() ) ),
		);
	}

	/**
	 * One page of trashed attachments, newest first.
	 *
	 * @param int    $limit  Maximum number of rows.
	 * @param int    $offset Offset.
	 * @param string $search Title search term.
	 * @return object[] Rows with ID, post_title, post_author and post_date.
	 */
	public static function get_trashed_attachments( int $limit, int $offset, string $search = '' ): array {
		$from = self::get_trashed_sql( $search );
		$sql  = "SELECT p.ID, p.post_title, p.post_author, p.post_date {$from['sql']} ORDER BY p.ID DESC LIMIT %d OFFSET %d";

		return (array) self::query( 'get_results', $sql, array_merge( $from['params'], array( max( 1, $limit ), max( 0, $offset ) ) ) );
	}

	/**
	 * Number of trashed attachments.
	 *
	 * @param string $search Title search term.
	 * @return int
	 */
	public static function count_trashed_attachments( string $search = '' ): int {
		$from = self::get_trashed_sql( $search );

		return (int) self::cached_query( 'get_var', "SELECT COUNT(*) {$from['sql']}", $from['params'] );
	}

	/**
	 * FROM and WHERE of the trash queries.
	 *
	 * @param string $search Title search term.
	 * @return array{sql: string, params: array}
	 */
	private static function get_trashed_sql( string $search ): array {
		global $wpdb;

		$sql    = "FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = %s
			WHERE p.post_type = 'attachment' AND p.post_status = 'inherit'";
		$params = array( self::TRASH_META_KEY );
		if ( '' !== $search ) {
			$sql     .= ' AND p.post_title LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $search ) . '%';
		}

		return array(
			'sql'    => $sql,
			'params' => $params,
		);
	}

	/**
	 * Take an attachment out of the plugin trash and put it back where it was replaced.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool False when it is excluded or the trash record can't be removed.
	 */
	public static function restore_attachment( int $attachment_id ): bool {
		if ( self::is_attachment_excluded( $attachment_id ) ) {
			return false;
		}
		$info = self::get_trash_info( $attachment_id );
		if ( null === $info ) {
			return true;
		}

		if ( $info['canonical_id'] > 0 ) {
			self::restore_posts( $attachment_id, $info['canonical_id'], $info['affected_post_ids'] );

			/**
			 * Fires after a restored attachment was put back in posts, for references stored elsewhere.
			 *
			 * @since 1.0.0
			 *
			 * @param int   $canonical_id      Attachment that replaced it.
			 * @param int   $attachment_id     Attachment being restored.
			 * @param int[] $affected_post_ids Posts changed when it was removed.
			 */
			do_action( 'bilimd_restore_media_references', $info['canonical_id'], $attachment_id, $info['affected_post_ids'] );
		}

		$restored = delete_post_meta( $attachment_id, self::TRASH_META_KEY );
		self::flush_cache();

		return $restored;
	}

	/**
	 * Put an attachment back in the content and featured image of the posts it was replaced in.
	 *
	 * @param int   $attachment_id Attachment being restored.
	 * @param int   $canonical_id  Attachment that replaced it.
	 * @param int[] $post_ids      Posts changed when it was removed.
	 * @return void
	 */
	private static function restore_posts( int $attachment_id, int $canonical_id, array $post_ids ): void {
		$url_pairs = self::get_variant_url_pairs( $canonical_id, $attachment_id );
		foreach ( $post_ids as $post_id ) {
			$backup = self::get_post_backups( $post_id )[ $attachment_id ] ?? null;
			if ( null === $backup ) {
				continue;
			}

			if ( ! empty( $backup['content'] ) ) {
				$content = (string) get_post_field( 'post_content', $post_id, 'raw' );
				$updated = self::replace_in_content( $content, $canonical_id, $attachment_id, $url_pairs );
				if ( $updated !== $content ) {
					self::save_post_content( $post_id, $updated );
				}
			}
			if ( ! empty( $backup['thumbnail'] ) && (int) get_post_meta( $post_id, '_thumbnail_id', true ) === $canonical_id ) {
				update_post_meta( $post_id, '_thumbnail_id', $attachment_id );
			}
			self::forget_post_backup( $post_id, $attachment_id );
		}
	}

	/**
	 * The changes recorded on a post, by trashed attachment.
	 *
	 * @param int $post_id Post ID.
	 * @return array<int, array{content?: bool, thumbnail?: bool}>
	 */
	private static function get_post_backups( int $post_id ): array {
		$backups = get_post_meta( $post_id, self::BACKUP_META_KEY, true );

		return is_array( $backups ) ? $backups : array();
	}

	/**
	 * Record that removing an attachment changed a post, before changing it.
	 *
	 * @param int    $post_id       Post ID.
	 * @param int    $attachment_id Attachment being removed.
	 * @param string $field         `content` or `thumbnail`.
	 * @return void
	 */
	private static function record_post_backup( int $post_id, int $attachment_id, string $field ): void {
		$backups                             = self::get_post_backups( $post_id );
		$backups[ $attachment_id ][ $field ] = true;
		update_post_meta( $post_id, self::BACKUP_META_KEY, $backups );
	}

	/**
	 * Remove an attachment's record from a post.
	 *
	 * @param int $post_id       Post ID.
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	private static function forget_post_backup( int $post_id, int $attachment_id ): void {
		$backups = self::get_post_backups( $post_id );
		if ( ! isset( $backups[ $attachment_id ] ) ) {
			return;
		}

		unset( $backups[ $attachment_id ] );
		if ( $backups ) {
			update_post_meta( $post_id, self::BACKUP_META_KEY, $backups );
		} else {
			delete_post_meta( $post_id, self::BACKUP_META_KEY );
		}
	}

	/*
	 * Permanent delete.
	 */

	/**
	 * Permanently delete an attachment from the plugin trash.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool False when it is not in the trash or could not be deleted.
	 */
	public static function delete_attachment( int $attachment_id ): bool {
		$info = 'attachment' === get_post_type( $attachment_id ) ? self::get_trash_info( $attachment_id ) : null;
		if ( null === $info ) {
			return false;
		}

		foreach ( $info['affected_post_ids'] as $post_id ) {
			self::forget_post_backup( $post_id, $attachment_id );
		}
		$deleted = (bool) wp_delete_attachment( $attachment_id, true );
		self::flush_cache();

		return $deleted;
	}

	/**
	 * Delete worker: permanently delete one trashed attachment unless it is excluded.
	 *
	 * @param int $media_id Attachment ID.
	 * @return bool Whether it was deleted.
	 */
	public static function process_trashed( $media_id ): bool {
		$media_id = absint( $media_id );

		return ! self::is_attachment_excluded( $media_id ) && self::delete_attachment( $media_id );
	}

	/**
	 * Queue every trashed attachment for permanent deletion.
	 *
	 * @return int Number of attachments queued.
	 */
	private static function start_empty_trash(): int {
		$ids = wp_list_pluck( self::get_trashed_attachments( PHP_INT_MAX, 0 ), 'ID' );
		foreach ( $ids as $media_id ) {
			Utils::add_to_queue( self::DELETE_GROUP, self::DELETE_HOOK, array( 'media_id' => (int) $media_id ) );
		}
		if ( $ids ) {
			Utils::start_queue( self::DELETE_GROUP );
		}

		return count( $ids );
	}

	/*
	 * REST routes, all POST so their responses are never cached.
	 */

	/**
	 * Register the routes; every one needs Utils::CAPABILITY.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		$keywords = array(
			self::EXCLUDE_SETTING => array(
				'type'              => 'array',
				'items'             => array( 'type' => 'string' ),
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
		$media_id = array(
			'media_id' => array(
				'type'              => 'integer',
				'minimum'           => 1,
				'required'          => true,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'absint',
			),
		);

		self::register_route( '/indexing/status', 'rest_get_status' );
		self::register_route( '/indexing/start', 'rest_start_scan' );
		self::register_route( '/duplicates/progress', 'rest_get_removal_progress' );
		self::register_route( '/duplicates/remove-all', 'rest_remove_duplicates' );
		self::register_route( '/trash/queue', 'rest_delete_trashed', $media_id, 'can_delete_requested' );
		self::register_route( '/trash/empty', 'rest_empty_trash' );
		self::register_route( '/settings/get', 'rest_get_settings' );
		self::register_route( '/settings', 'rest_update_settings', $keywords );
	}

	/**
	 * Register one route.
	 *
	 * @param string $route      Route.
	 * @param string $callback   Method of this class answering it.
	 * @param array  $args       Accepted arguments.
	 * @param string $permission Method of this class checking permissions; '' for Utils::check_permission().
	 * @return void
	 */
	private static function register_route( string $route, string $callback, array $args = array(), string $permission = '' ): void {
		register_rest_route(
			self::REST_NAMESPACE,
			$route,
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, $callback ),
				'permission_callback' => '' === $permission ? array( Utils::class, 'check_permission' ) : array( self::class, $permission ),
				'args'                => $args,
			)
		);
	}

	/**
	 * Permission check for deleting one media item.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public static function can_delete_requested( \WP_REST_Request $request ) {
		$allowed = Utils::check_permission();
		if ( true !== $allowed || current_user_can( 'delete_post', (int) $request['media_id'] ) ) {
			return $allowed;
		}

		return new \WP_Error( 'rest_forbidden', __( 'You do not have permission to delete this media item.', 'bili-media-dedupler' ), array( 'status' => 403 ) );
	}

	/**
	 * Scan, duplicate and trash numbers.
	 *
	 * @return \WP_REST_Response
	 */
	public static function rest_get_status(): \WP_REST_Response {
		return new \WP_REST_Response( self::get_status() );
	}

	/**
	 * Start scanning; `success` is false when nothing needs scanning.
	 *
	 * @return \WP_REST_Response
	 */
	public static function rest_start_scan(): \WP_REST_Response {
		return new \WP_REST_Response( array( 'success' => self::start_scan() ) );
	}

	/**
	 * Progress of removing duplicates.
	 *
	 * @return \WP_REST_Response
	 */
	public static function rest_get_removal_progress(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'remaining_hashes' => self::count_duplicate_hashes(),
				'remaining_files'  => self::count_duplicate_attachments(),
				'in_queue'         => Utils::get_pending_count( self::REMOVE_GROUP ),
			)
		);
	}

	/**
	 * Queue every duplicate for removal.
	 *
	 * @return \WP_REST_Response
	 */
	public static function rest_remove_duplicates(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'success' => true,
				'queued'  => self::start_removal(),
			)
		);
	}

	/**
	 * Queue one trashed item for permanent deletion.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_delete_trashed( \WP_REST_Request $request ) {
		$media_id = (int) $request['media_id'];
		if ( 'attachment' !== get_post_type( $media_id ) || ! self::is_trashed( $media_id ) ) {
			return new \WP_Error( 'rest_invalid_param', __( 'This item is not in the plugin trash.', 'bili-media-dedupler' ), array( 'status' => 400 ) );
		}

		Utils::add_to_queue( self::DELETE_GROUP, self::DELETE_HOOK, array( 'media_id' => $media_id ) );
		Utils::start_queue( self::DELETE_GROUP );

		return new \WP_REST_Response( array( 'success' => true ) );
	}

	/**
	 * Queue every trashed item for permanent deletion.
	 *
	 * @return \WP_REST_Response
	 */
	public static function rest_empty_trash(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'success' => true,
				'queued'  => self::start_empty_trash(),
			)
		);
	}

	/**
	 * Every setting.
	 *
	 * @return \WP_REST_Response
	 */
	public static function rest_get_settings(): \WP_REST_Response {
		return new \WP_REST_Response( Utils::get_settings() );
	}

	/**
	 * Save the settings sent; unknown keys are ignored.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function rest_update_settings( \WP_REST_Request $request ): \WP_REST_Response {
		if ( null !== $request[ self::EXCLUDE_SETTING ] ) {
			self::save_keywords( (array) $request[ self::EXCLUDE_SETTING ] );
		}

		return new \WP_REST_Response(
			array(
				'success'  => true,
				'settings' => Utils::get_settings(),
			)
		);
	}

	/*
	 * WP-CLI commands.
	 */

	/**
	 * Register each `wp bili-dedupler` command.
	 *
	 * @return void
	 */
	public static function register_commands(): void {
		$commands = array(
			'scan'              => 'cli_scan',
			'list-duplicates'   => 'cli_list_duplicates',
			'remove-duplicates' => 'cli_remove_duplicates',
			'empty-trash'       => 'cli_empty_trash',
			'config'            => 'cli_config',
		);
		foreach ( $commands as $command => $method ) {
			\WP_CLI::add_command( 'bili-dedupler ' . $command, array( self::class, $method ) );
		}
	}

	/**
	 * Scan unscanned media files to find duplicates.
	 *
	 * ## EXAMPLES
	 *
	 *     wp bili-dedupler scan
	 *
	 * @return void
	 */
	public static function cli_scan(): void {
		$total     = max( 0, self::get_total_attachments() - self::get_scanned_attachments() );
		$remaining = $total;
		$scanned   = 0;
		$bar       = \WP_CLI\Utils\make_progress_bar( 'Scanning media', $total );

		// Stop when a batch makes no progress, as unreadable files stay unscanned.
		do {
			$previous  = $remaining;
			$batch     = self::scan_batch();
			$remaining = $batch['remaining'];
			$scanned  += $batch['processed'];
			$bar->tick( $previous - $remaining );
			wp_cache_flush_runtime();
		} while ( $remaining > 0 && $remaining < $previous );

		$bar->finish();
		self::flush_cache();

		if ( $scanned < $total ) {
			\WP_CLI::warning( sprintf( '%d media files are missing or unreadable.', $total - $scanned ) );
		}

		\WP_CLI::success( sprintf( 'Scanned %d media files. Duplicates found: %d.', $scanned, self::count_removable_duplicates() ) );
	}

	/**
	 * List duplicate media files and the original each one matches.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - count
	 *   - ids
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp bili-dedupler list-duplicates
	 *     wp bili-dedupler list-duplicates --format=csv
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 * @return void
	 */
	public static function cli_list_duplicates( array $args, array $assoc_args ): void {
		$originals  = array();
		$duplicates = array();

		// The first item of each hash group is the original.
		foreach ( self::get_duplicate_attachments( PHP_INT_MAX, 0 ) as $item ) {
			if ( ! isset( $originals[ $item->file_hash ] ) ) {
				$originals[ $item->file_hash ] = $item->ID;
				continue;
			}

			$item->original_id = $originals[ $item->file_hash ];
			$duplicates[]      = $item;
		}

		if ( 'ids' === $assoc_args['format'] ) {
			$duplicates = wp_list_pluck( $duplicates, 'ID' );
		}

		\WP_CLI\Utils\format_items( $assoc_args['format'], $duplicates, array( 'ID', 'post_title', 'post_date', 'original_id' ) );
	}

	/**
	 * Move duplicate media files to the trash and point their references to the originals.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     wp bili-dedupler remove-duplicates
	 *     wp bili-dedupler remove-duplicates --yes
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 * @return void
	 */
	public static function cli_remove_duplicates( array $args, array $assoc_args ): void {
		$ids   = self::get_removable_duplicates();
		$total = count( $ids );

		if ( ! $total ) {
			\WP_CLI::success( 'No duplicates found.' );
			return;
		}

		\WP_CLI::confirm( sprintf( 'This will move %d duplicate files to TRASH and rewrite post content. Make sure to take a BACKUP first. Are you sure you want to proceed?', $total ), $assoc_args );
		$trashed = self::cli_process_items( $ids, 'Removing duplicates', array( self::class, 'trash_attachment' ) );

		if ( $trashed < $total ) {
			\WP_CLI::warning( sprintf( '%d media files could not be moved to the trash.', $total - $trashed ) );
		}

		\WP_CLI::success( sprintf( 'Moved %d duplicate media files to the trash.', $trashed ) );
	}

	/**
	 * Permanently delete all media files in the plugin's trash.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     wp bili-dedupler empty-trash
	 *     wp bili-dedupler empty-trash --yes
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 * @return void
	 */
	public static function cli_empty_trash( array $args, array $assoc_args ): void {
		$ids   = wp_list_pluck( self::get_trashed_attachments( PHP_INT_MAX, 0 ), 'ID' );
		$total = count( $ids );

		if ( ! $total ) {
			\WP_CLI::success( 'The trash is already empty.' );
			return;
		}

		\WP_CLI::confirm( sprintf( 'This will permanently delete %d media files from the trash. This cannot be undone. Are you sure you want to continue?', $total ), $assoc_args );
		$deleted = self::cli_process_items(
			$ids,
			'Emptying trash',
			array( self::class, 'process_trashed' )
		);

		if ( $deleted < $total ) {
			\WP_CLI::warning( sprintf( '%d media files are excluded or could not be deleted.', $total - $deleted ) );
		}

		\WP_CLI::success( sprintf( 'Permanently deleted %d media files.', $deleted ) );
	}

	/**
	 * Show the plugin settings, or change the ones given.
	 *
	 * ## OPTIONS
	 *
	 * [--exclude_keywords=<keywords>]
	 * : Comma-separated keywords. Media with a matching URL is left out. Replaces the current list; empty clears it.
	 *
	 * ## EXAMPLES
	 *
	 *     wp bili-dedupler config
	 *     wp bili-dedupler config --exclude_keywords=logo,banner
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 * @return void
	 */
	public static function cli_config( array $args, array $assoc_args ): void {
		if ( ! isset( $assoc_args[ self::EXCLUDE_SETTING ] ) ) {
			\WP_CLI::line( (string) wp_json_encode( Utils::get_settings(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		self::save_keywords( explode( ',', (string) $assoc_args[ self::EXCLUDE_SETTING ] ) );
		\WP_CLI::success( 'Settings saved.' );
	}

	/**
	 * Run a callback on each media item with a progress bar.
	 *
	 * @param int[]    $ids      Attachment IDs.
	 * @param string   $label    Progress bar label.
	 * @param callable $callback Receives an attachment ID, returns true on success.
	 * @return int Number of successful items.
	 */
	private static function cli_process_items( array $ids, string $label, callable $callback ): int {
		$bar  = \WP_CLI\Utils\make_progress_bar( $label, count( $ids ) );
		$done = 0;

		foreach ( array_chunk( $ids, 50 ) as $chunk ) {
			foreach ( $chunk as $id ) {
				$done += (int) $callback( (int) $id );
				$bar->tick();
			}
			wp_cache_flush_runtime();
		}

		$bar->finish();

		return $done;
	}
}
