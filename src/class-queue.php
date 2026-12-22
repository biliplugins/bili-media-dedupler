<?php
/**
 * Background queues, run by Action Scheduler.
 *
 * @package Bili_Media_Dedupler
 */

namespace BiliPlugins\MediaDedupler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Background queues: register() on load, then add() tasks and start() the queue.
 */
class Queue {

	/**
	 * Option holding the secret the loopback request must send.
	 */
	const TOKEN_OPTION = 'bilimd_queue_token';

	/**
	 * Register a queue and its worker; call it on every request, as tasks run in later ones.
	 *
	 * @param string   $group         Action Scheduler group.
	 * @param string   $hook          Worker hook.
	 * @param callable $callback      Worker; throws \Exception to mark its task as failed.
	 * @param int      $accepted_args Number of arguments the worker takes.
	 * @return void
	 */
	public static function register( string $group, string $hook, callable $callback, int $accepted_args = 1 ): void {
		add_action( $hook, $callback, 10, $accepted_args );

		// The loopback request carries no cookies, so only the logged-out hook is needed.
		add_action(
			'wp_ajax_nopriv_bilimd_run_queue_' . $group,
			static function () use ( $group ) {
				self::run( $group );
			}
		);
	}

	/**
	 * Run Action Scheduler from the loopback request, then chain another one while work is left.
	 *
	 * @param string $group Action Scheduler group.
	 * @return void
	 */
	private static function run( string $group ): void {
		$token = isset( $_SERVER['HTTP_X_BILIMD_TOKEN'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_BILIMD_TOKEN'] ) ) : '';
		if ( ! hash_equals( self::get_token(), $token ) ) {
			wp_die( 'Forbidden', '', array( 'response' => 403 ) );
		}

		$processed = \ActionScheduler::runner()->run( $group );

		// Chain only after progress: when another runner holds the queue, that runner continues instead.
		if ( $processed > 0 && self::get_pending_count( $group ) > 0 ) {
			self::start( $group );
		}

		wp_die( 'OK' );
	}

	/**
	 * Start processing a queue now, without waiting for WP-Cron.
	 *
	 * @param string $group Action Scheduler group.
	 * @return void
	 */
	public static function start( string $group ): void {
		// POST, so no cache layer answers the loopback instead of WordPress.
		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter for loopback requests.
				'headers'   => array( 'X-Bilimd-Token' => self::get_token() ),
				'body'      => array( 'action' => 'bilimd_run_queue_' . $group ),
			)
		);
	}

	/**
	 * The secret loopback requests must send, created on first use.
	 *
	 * @return string
	 */
	private static function get_token(): string {
		$token = (string) get_option( self::TOKEN_OPTION, '' );
		if ( '' === $token ) {
			$token = wp_generate_password( 64, false );
			update_option( self::TOKEN_OPTION, $token, false );
		}

		return $token;
	}

	/**
	 * Add a task to a queue; a task already waiting only gets the new priority.
	 *
	 * @param string $group    Action Scheduler group.
	 * @param string $hook     Worker hook.
	 * @param array  $args     Worker arguments.
	 * @param int    $priority Lower runs first.
	 * @return int Action ID.
	 */
	public static function add( string $group, string $hook, array $args, int $priority = 20 ): int {
		global $wpdb;

		$action_id = \ActionScheduler::store()->query_action(
			array(
				'hook'   => $hook,
				'group'  => $group,
				'status' => \ActionScheduler_Store::STATUS_PENDING,
				'args'   => $args,
			)
		);
		if ( $action_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Action Scheduler has no API to change a waiting action's priority.
			$wpdb->update( $wpdb->actionscheduler_actions, array( 'priority' => $priority ), array( 'action_id' => $action_id ) );

			return (int) $action_id;
		}

		return as_enqueue_async_action( $hook, $args, $group, false, $priority );
	}

	/**
	 * Number of tasks waiting in a queue.
	 *
	 * @param string $group Action Scheduler group.
	 * @return int
	 */
	public static function get_pending_count( string $group ): int {
		return (int) \ActionScheduler::store()->query_actions(
			array(
				'group'  => $group,
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			),
			'count'
		);
	}

	/**
	 * Cancel every waiting task of a queue.
	 *
	 * @param string $group Action Scheduler group.
	 * @return void
	 */
	public static function clear( string $group ): void {
		as_unschedule_all_actions( '', array(), $group );
	}
}
