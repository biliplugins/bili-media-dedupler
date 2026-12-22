<?php
/**
 * WP-CLI commands: `wp bili-dedupler`.
 *
 * @package Bili_Media_Dedupler
 */

namespace BiliPlugins\MediaDedupler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The `wp bili-dedupler` commands.
 */
class CLI {

	/**
	 * Add the hook that registers the commands.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'cli_init', array( self::class, 'register_commands' ) );
	}

	/**
	 * Register each `wp bili-dedupler` command.
	 *
	 * @return void
	 */
	public static function register_commands(): void {
		$commands = array(
			'scan'              => 'scan',
			'list-duplicates'   => 'list_duplicates',
			'remove-duplicates' => 'remove_duplicates',
			'empty-trash'       => 'empty_trash',
			'config'            => 'config',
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
	public static function scan(): void {
		$total     = max( 0, Dedupler::get_total_attachments() - Dedupler::get_scanned_attachments() );
		$remaining = $total;
		$scanned   = 0;
		$bar       = \WP_CLI\Utils\make_progress_bar( 'Scanning media', $total );

		// Stop when a batch makes no progress, as unreadable files stay unscanned.
		do {
			$previous  = $remaining;
			$batch     = Dedupler::scan_batch();
			$remaining = $batch['remaining'];
			$scanned  += $batch['processed'];
			$bar->tick( $previous - $remaining );
			wp_cache_flush_runtime();
		} while ( $remaining > 0 && $remaining < $previous );

		$bar->finish();
		Dedupler::flush_cache();

		if ( $scanned < $total ) {
			\WP_CLI::warning( sprintf( '%d media files are missing or unreadable.', $total - $scanned ) );
		}

		\WP_CLI::success( sprintf( 'Scanned %d media files. Duplicates found: %d.', $scanned, Dedupler::count_removable_duplicates() ) );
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
	public static function list_duplicates( array $args, array $assoc_args ): void {
		$originals  = array();
		$duplicates = array();

		// The first item of each hash group is the original.
		foreach ( Dedupler::get_duplicate_attachments( PHP_INT_MAX, 0 ) as $item ) {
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
	public static function remove_duplicates( array $args, array $assoc_args ): void {
		$ids   = Dedupler::get_removable_duplicates();
		$total = count( $ids );

		if ( ! $total ) {
			\WP_CLI::success( 'No duplicates found.' );
			return;
		}

		\WP_CLI::confirm( sprintf( 'This will move %d duplicate files to TRASH and rewrite post content. Make sure to take a BACKUP first. Are you sure you want to proceed?', $total ), $assoc_args );
		$trashed = self::process_items( $ids, 'Removing duplicates', array( Dedupler::class, 'trash_attachment' ) );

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
	public static function empty_trash( array $args, array $assoc_args ): void {
		$ids   = wp_list_pluck( Dedupler::get_trashed_attachments( PHP_INT_MAX, 0 ), 'ID' );
		$total = count( $ids );

		if ( ! $total ) {
			\WP_CLI::success( 'The trash is already empty.' );
			return;
		}

		\WP_CLI::confirm( sprintf( 'This will permanently delete %d media files from the trash. This cannot be undone. Are you sure you want to continue?', $total ), $assoc_args );
		$deleted = self::process_items(
			$ids,
			'Emptying trash',
			array( Dedupler::class, 'process_trashed' )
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
	public static function config( array $args, array $assoc_args ): void {
		if ( ! isset( $assoc_args[ Dedupler::EXCLUDE_SETTING ] ) ) {
			\WP_CLI::line( (string) wp_json_encode( Utils::get_settings(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		Dedupler::save_keywords( explode( ',', (string) $assoc_args[ Dedupler::EXCLUDE_SETTING ] ) );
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
	private static function process_items( array $ids, string $label, callable $callback ): int {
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
