<?php
/**
 * Plugin Name:       Bili Media Dedupler
 * Plugin URI:        https://www.medialibrarymanager.com/
 * Description:       Find and remove duplicate media files. Posts, blocks, featured images and product galleries switch to the file you keep.
 * Version:           1.0.0
 * Requires at least: 6.6
 * Requires PHP:      7.4
 * Author:            Bili Plugins
 * Author URI:        https://biliplugins.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       bili-media-dedupler
 *
 * @package Bili_Media_Dedupler
 */

namespace BiliPlugins\MediaDedupler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BILIMD_VERSION', '1.0.0' );
define( 'BILIMD_PATH', plugin_dir_path( __FILE__ ) );
define( 'BILIMD_URL', plugin_dir_url( __FILE__ ) );

require_once BILIMD_PATH . 'vendor/autoload.php';
require_once BILIMD_PATH . 'vendor/woocommerce/action-scheduler/action-scheduler.php';

register_activation_hook( __FILE__, array( Dedupler::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Dedupler::class, 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		// Media Library Manager has the same features, so only a notice is shown while it is active.
		if ( defined( 'BLP_MLM_VERSION' ) ) {
			add_action( 'admin_notices', array( Admin::class, 'render_conflict_notice' ) );
			return;
		}

		Dedupler::init();
		REST::init();
		CLI::init();
		Admin::init();
	}
);
