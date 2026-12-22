<?php
/**
 * Shared helpers: settings, permission checks, stored data and background queues.
 *
 * @package Bili_Media_Dedupler
 */

namespace BiliPlugins\MediaDedupler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared helpers.
 */
class Utils {

	/**
	 * Capability needed for settings and library-wide actions.
	 */
	const CAPABILITY = 'manage_options';

	/**
	 * Option holding every plugin setting.
	 */
	const OPTION_KEY = 'bilimd_settings';

	/**
	 * Option holding the secret the queue's loopback request must send.
	 */
	const QUEUE_TOKEN_OPTION = 'bilimd_queue_token';

	/**
	 * Every setting with its default value, in stored order.
	 *
	 * @var array<string, mixed>
	 */
	const DEFAULTS = array(
		'exclude_keywords' => array(),
	);

	/*
	 * Settings.
	 */

	/**
	 * All settings: the stored values over DEFAULTS.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_settings(): array {
		$settings = get_option( self::OPTION_KEY, array() );

		return array_merge( self::DEFAULTS, is_array( $settings ) ? $settings : array() );
	}

	/**
	 * Save one setting.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value Setting value.
	 * @return void
	 */
	public static function update_setting( string $key, $value ): void {
		update_option( self::OPTION_KEY, array_merge( self::get_settings(), array( $key => $value ) ) );
	}

	/*
	 * Permissions.
	 */

	/**
	 * REST permission check for settings and library-wide actions.
	 *
	 * @return true|\WP_Error
	 */
	public static function check_permission() {
		if ( current_user_can( self::CAPABILITY ) ) {
			return true;
		}

		return new \WP_Error(
			'rest_forbidden',
			__( 'You do not have permission to perform this action.', 'bili-media-dedupler' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/*
	 * Stored data.
	 */

	/**
	 * Unserialize stored data without creating objects.
	 *
	 * @param string $data Serialized data.
	 * @return mixed Null when the data is broken or holds an object, so it can't be saved back safely.
	 */
	public static function unserialize_data( string $data ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- Reads WordPress's own meta format; objects are never created, and broken data returns false.
		$value = @unserialize( trim( $data ), array( 'allowed_classes' => false ) );

		return false === $value || self::has_object( $value ) ? null : $value;
	}

	/**
	 * Whether a value is or contains an object.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function has_object( $value ): bool {
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( self::has_object( $item ) ) {
					return true;
				}
			}
			return false;
		}

		return is_object( $value );
	}

	/*
	 * Background queues, one Action Scheduler group each.
	 */

	/**
	 * Register a queue's loopback handler.
	 *
	 * @param string $group Action Scheduler group.
	 * @return void
	 */
	public static function register_queue( string $group ): void {
		// The loopback request carries no cookies, so only the logged-out hook is needed.
		add_action(
			'wp_ajax_nopriv_bilimd_run_queue_' . $group,
			static function () use ( $group ) {
				self::run_queue( $group );
			}
		);
	}

	/**
	 * Run Action Scheduler from the loopback request, then chain another one while work is left.
	 *
	 * @param string $group Action Scheduler group.
	 * @return void
	 */
	private static function run_queue( string $group ): void {
		$token = isset( $_SERVER['HTTP_X_BILIMD_TOKEN'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_BILIMD_TOKEN'] ) ) : '';
		if ( ! hash_equals( self::get_queue_token(), $token ) ) {
			wp_die( 'Forbidden', '', array( 'response' => 403 ) );
		}

		$processed = \ActionScheduler::runner()->run( $group );

		// Chain only after progress: when another runner holds the queue, that runner continues instead.
		if ( $processed > 0 && self::get_pending_count( $group ) > 0 ) {
			self::start_queue( $group );
		}

		wp_die( 'OK' );
	}

	/**
	 * Start processing a queue now, without waiting for WP-Cron.
	 *
	 * @param string $group Action Scheduler group.
	 * @return void
	 */
	public static function start_queue( string $group ): void {
		// POST, so no cache layer answers the loopback instead of WordPress.
		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter for loopback requests.
				'headers'   => array( 'X-Bilimd-Token' => self::get_queue_token() ),
				'body'      => array( 'action' => 'bilimd_run_queue_' . $group ),
			)
		);
	}

	/**
	 * The secret loopback requests must send, created on first use.
	 *
	 * @return string
	 */
	private static function get_queue_token(): string {
		$token = (string) get_option( self::QUEUE_TOKEN_OPTION, '' );
		if ( '' === $token ) {
			$token = wp_generate_password( 64, false );
			update_option( self::QUEUE_TOKEN_OPTION, $token, false );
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
	public static function add_to_queue( string $group, string $hook, array $args, int $priority = 20 ): int {
		global $wpdb;

		$action_id = \ActionScheduler::store()->query_action(
			array(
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
	public static function clear_queue( string $group ): void {
		as_unschedule_all_actions( '', array(), $group );
	}
}
