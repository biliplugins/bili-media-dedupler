<?php
/**
 * Admin pages, scripts and the media library button.
 *
 * @package Bili_Media_Dedupler
 */

namespace BiliPlugins\MediaDedupler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The plugin's admin screens.
 */
class Admin {

	/**
	 * Slug of the main page.
	 */
	const PAGE = 'bili-media-dedupler';

	/**
	 * Slug of the Duplicates page.
	 */
	const DUPLICATES_PAGE = 'bili-media-dedupler-duplicates';

	/**
	 * User option holding the Duplicates page's items per page.
	 */
	const PER_PAGE_OPTION = 'bilimd_duplicates_per_page';

	/**
	 * The Duplicates table, created before the page's output starts.
	 *
	 * @var Duplicates_Table|null
	 */
	private static $table = null;

	/**
	 * Add the admin hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( self::class, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_scripts' ) );
		add_filter( 'set_screen_option_' . self::PER_PAGE_OPTION, array( self::class, 'sanitize_per_page' ), 10, 3 );
		add_filter( 'plugin_action_links_' . plugin_basename( BILIMD_PATH . 'bili-media-dedupler.php' ), array( self::class, 'add_settings_link' ) );
	}

	/**
	 * URL of one of the plugin's pages.
	 *
	 * @param string $page Page slug.
	 * @param array  $args More query arguments.
	 * @return string
	 */
	public static function get_page_url( string $page, array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => $page ), $args ), admin_url( 'upload.php' ) );
	}

	/**
	 * Add both pages under Media, after Library and Add Media File.
	 *
	 * @return void
	 */
	public static function register_menu(): void {
		add_media_page(
			__( 'Bili Plugins Media Dedupler', 'bili-media-dedupler' ),
			__( 'Media Dedupler', 'bili-media-dedupler' ),
			Utils::CAPABILITY,
			self::PAGE,
			array( self::class, 'render_page' ),
			2
		);

		$hook = add_media_page(
			__( 'Duplicates', 'bili-media-dedupler' ),
			__( 'Duplicates', 'bili-media-dedupler' ),
			'upload_files',
			self::DUPLICATES_PAGE,
			array( self::class, 'render_duplicates_page' ),
			3
		);
		add_action( 'load-' . $hook, array( self::class, 'load_duplicates_page' ) );
	}

	/**
	 * Main page: the React app's container.
	 *
	 * @return void
	 */
	public static function render_page(): void {
		echo '<div class="wrap"><div id="bilimd-root" class="bilimd-ui"></div></div>';
	}

	/**
	 * Before the Duplicates page is sent: handle actions, which redirect, then add Screen Options.
	 *
	 * @return void
	 */
	public static function load_duplicates_page(): void {
		self::$table = new Duplicates_Table();
		self::$table->process_actions();

		add_screen_option(
			'per_page',
			array(
				'label'   => __( 'Items per page', 'bili-media-dedupler' ),
				'default' => 20,
				'option'  => self::PER_PAGE_OPTION,
			)
		);
	}

	/**
	 * Duplicates page: the duplicates, or the plugin trash.
	 *
	 * @return void
	 */
	public static function render_duplicates_page(): void {
		self::$table->prepare_items();
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Duplicates', 'bili-media-dedupler' ); ?></h1>
			<hr class="wp-header-end">
			<?php self::$table->views(); ?>
			<form method="get">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::DUPLICATES_PAGE ); ?>">
				<?php if ( self::$table->is_trash_view() ) : ?>
					<input type="hidden" name="<?php echo esc_attr( Duplicates_Table::STATUS_ARG ); ?>" value="trash">
				<?php endif; ?>
				<?php self::$table->search_box( __( 'Search', 'bili-media-dedupler' ), 'bilimd-search' ); ?>
			</form>
			<form class="bilimd-list-form" method="post">
				<?php self::$table->display(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Clean the items per page before WordPress saves them.
	 *
	 * @param mixed  $status Value to save; false saves nothing.
	 * @param string $option Option name.
	 * @param mixed  $value  Value sent.
	 * @return int
	 */
	public static function sanitize_per_page( $status, $option, $value ): int {
		return max( 1, (int) $value );
	}

	/**
	 * Add a settings link to the plugin's row on the Plugins page.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public static function add_settings_link( array $links ): array {
		if ( current_user_can( Utils::CAPABILITY ) ) {
			array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( self::get_page_url( self::PAGE ) ), esc_html__( 'Settings', 'bili-media-dedupler' ) ) );
		}

		return $links;
	}

	/**
	 * Load the media library button on Media → Library, and the React app on the plugin's pages.
	 *
	 * @param string $hook_suffix Current page.
	 * @return void
	 */
	public static function enqueue_scripts( string $hook_suffix ): void {
		$can_manage = current_user_can( Utils::CAPABILITY );
		if ( 'upload.php' === $hook_suffix && $can_manage ) {
			wp_enqueue_script( 'bilimd-admin', BILIMD_URL . 'assets/admin.js', array( 'wp-i18n' ), BILIMD_VERSION, true );
			wp_set_script_translations( 'bilimd-admin', 'bili-media-dedupler' );
			return;
		}
		if ( ! in_array( $hook_suffix, array( 'media_page_' . self::PAGE, 'media_page_' . self::DUPLICATES_PAGE ), true ) ) {
			return;
		}

		$asset = require BILIMD_PATH . 'assets/plugin-ui.asset.php';
		wp_enqueue_style( 'bilimd-admin-ui', BILIMD_URL . 'assets/plugin-ui.css', array( 'wp-admin' ), $asset['version'] );
		if ( ! $can_manage ) {
			return;
		}

		wp_enqueue_script( 'bilimd-admin-ui', BILIMD_URL . 'assets/plugin-ui.js', $asset['dependencies'], $asset['version'], true );
		wp_set_script_translations( 'bilimd-admin-ui', 'bili-media-dedupler' );
		wp_localize_script(
			'bilimd-admin-ui',
			'bilimd',
			array(
				'duplicatesUrl' => self::get_page_url( self::DUPLICATES_PAGE ),
				'trashUrl'      => self::get_page_url( self::DUPLICATES_PAGE, array( Duplicates_Table::STATUS_ARG => 'trash' ) ),
				'settings'      => Utils::get_settings(),
			)
		);
	}

	/**
	 * Ask to deactivate Media Library Manager, which has the same features.
	 *
	 * @return void
	 */
	public static function render_conflict_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
			esc_html__( 'Bili Plugins Media Dedupler is not running because Media Library Manager is active. Deactivate Media Library Manager to use it.', 'bili-media-dedupler' )
		);
	}
}
