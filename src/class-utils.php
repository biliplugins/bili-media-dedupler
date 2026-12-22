<?php
/**
 * Shared helpers: settings, permission checks and stored data.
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
}
