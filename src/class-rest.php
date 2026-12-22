<?php
/**
 * REST API: every `bili-media-dedupler/v1` route.
 *
 * @package Bili_Media_Dedupler
 */

namespace BiliPlugins\MediaDedupler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The REST routes, all POST so their responses are never cached.
 */
class REST {

	/**
	 * REST namespace.
	 */
	const ROUTE_NAMESPACE = 'bili-media-dedupler/v1';

	/**
	 * Add the hook that registers the routes.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
	}

	/**
	 * Register the routes; every one needs Utils::CAPABILITY.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		$keywords = array(
			Dedupler::EXCLUDE_SETTING => array(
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

		self::register_route( '/indexing/status', 'get_status' );
		self::register_route( '/indexing/start', 'start_scan' );
		self::register_route( '/duplicates/progress', 'get_removal_progress' );
		self::register_route( '/duplicates/remove-all', 'remove_duplicates' );
		self::register_route( '/trash/queue', 'delete_trashed', $media_id, 'can_delete_requested' );
		self::register_route( '/trash/empty', 'empty_trash' );
		self::register_route( '/settings/get', 'get_settings' );
		self::register_route( '/settings', 'update_settings', $keywords );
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
			self::ROUTE_NAMESPACE,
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
	public static function get_status(): \WP_REST_Response {
		return new \WP_REST_Response( Dedupler::get_status() );
	}

	/**
	 * Start scanning; `success` is false when nothing needs scanning.
	 *
	 * @return \WP_REST_Response
	 */
	public static function start_scan(): \WP_REST_Response {
		return new \WP_REST_Response( array( 'success' => Dedupler::start_scan() ) );
	}

	/**
	 * Progress of removing duplicates.
	 *
	 * @return \WP_REST_Response
	 */
	public static function get_removal_progress(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'remaining_hashes' => Dedupler::count_duplicate_hashes(),
				'remaining_files'  => Dedupler::count_duplicate_attachments(),
				'in_queue'         => Queue::get_pending_count( Dedupler::REMOVE_GROUP ),
			)
		);
	}

	/**
	 * Queue every duplicate for removal.
	 *
	 * @return \WP_REST_Response
	 */
	public static function remove_duplicates(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'success' => true,
				'queued'  => Dedupler::start_removal(),
			)
		);
	}

	/**
	 * Queue one trashed item for permanent deletion.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function delete_trashed( \WP_REST_Request $request ) {
		$media_id = (int) $request['media_id'];
		if ( 'attachment' !== get_post_type( $media_id ) || ! Dedupler::is_trashed( $media_id ) ) {
			return new \WP_Error( 'rest_invalid_param', __( 'This item is not in the plugin trash.', 'bili-media-dedupler' ), array( 'status' => 400 ) );
		}

		Queue::add( Dedupler::DELETE_GROUP, Dedupler::DELETE_HOOK, array( 'media_id' => $media_id ) );
		Queue::start( Dedupler::DELETE_GROUP );

		return new \WP_REST_Response( array( 'success' => true ) );
	}

	/**
	 * Queue every trashed item for permanent deletion.
	 *
	 * @return \WP_REST_Response
	 */
	public static function empty_trash(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'success' => true,
				'queued'  => Dedupler::start_empty_trash(),
			)
		);
	}

	/**
	 * Every setting.
	 *
	 * @return \WP_REST_Response
	 */
	public static function get_settings(): \WP_REST_Response {
		return new \WP_REST_Response( Utils::get_settings() );
	}

	/**
	 * Save the settings sent; unknown keys are ignored.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function update_settings( \WP_REST_Request $request ): \WP_REST_Response {
		if ( null !== $request[ Dedupler::EXCLUDE_SETTING ] ) {
			Dedupler::save_keywords( (array) $request[ Dedupler::EXCLUDE_SETTING ] );
		}

		return new \WP_REST_Response(
			array(
				'success'  => true,
				'settings' => Utils::get_settings(),
			)
		);
	}
}
