<?php
/**
 * The Media → Duplicates list.
 *
 * @package Bili_Media_Dedupler
 */

namespace BiliPlugins\MediaDedupler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Lists duplicates, or the media in the plugin trash.
 */
class Duplicates_Table extends \WP_List_Table {

	/**
	 * Query argument choosing the view.
	 */
	const STATUS_ARG = 'bilimd_status';

	/**
	 * Query argument holding the item of a row action.
	 */
	const ITEM_ARG = 'bilimd_id';

	/**
	 * Number of duplicates.
	 *
	 * @var int
	 */
	private $duplicates_count;

	/**
	 * Number of trashed items.
	 *
	 * @var int
	 */
	private $trashed_count;

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'bilimd_media',
				'plural'   => 'bilimd_medias',
				'ajax'     => false,
			)
		);
	}

	/**
	 * A cleaned query argument that only changes what is shown.
	 *
	 * @param string $name Argument.
	 * @return string
	 */
	private function get_query_arg( string $name ): string {
		return sanitize_text_field( (string) filter_input( INPUT_GET, $name, FILTER_UNSAFE_RAW ) );
	}

	/**
	 * Whether the plugin trash is shown.
	 *
	 * @return bool
	 */
	public function is_trash_view(): bool {
		return 'trash' === $this->get_query_arg( self::STATUS_ARG );
	}

	/**
	 * Whether the current user may trash or restore an item, which changes other people's posts too.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	private function can_move( int $attachment_id ): bool {
		return current_user_can( Utils::CAPABILITY ) && current_user_can( 'edit_post', $attachment_id );
	}

	/**
	 * CSS classes of the table.
	 *
	 * @return string[]
	 */
	protected function get_table_classes() {
		return array_merge( parent::get_table_classes(), array( 'media' ) );
	}

	/**
	 * Columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns() {
		$columns = array(
			'cb'          => '<input type="checkbox" />',
			'title'       => esc_html__( 'File', 'bili-media-dedupler' ),
			'author'      => esc_html__( 'Author', 'bili-media-dedupler' ),
			'uploaded_to' => esc_html__( 'Uploaded to', 'bili-media-dedupler' ),
			'date'        => esc_html__( 'Date', 'bili-media-dedupler' ),
		);
		if ( ! $this->is_trash_view() ) {
			unset( $columns['cb'] );
		}

		return $columns;
	}

	/**
	 * Links above the table.
	 *
	 * @return array<string, string>
	 */
	public function get_views() {
		$base  = remove_query_arg( 'paged' );
		$trash = $this->is_trash_view();
		$views = array(
			'all'   => sprintf(
				'<a href="%1$s" class="%2$s">%3$s<span>%4$s</span></a>',
				esc_url( remove_query_arg( self::STATUS_ARG, $base ) ),
				$trash ? '' : 'current',
				esc_html__( 'All', 'bili-media-dedupler' ),
				$this->duplicates_count > 0 ? sprintf( ' (%d)', $this->duplicates_count ) : ''
			),
			'trash' => sprintf(
				'<a href="%1$s" class="%2$s">%3$s<span>%4$s</span></a>',
				esc_url( add_query_arg( self::STATUS_ARG, 'trash', $base ) ),
				$trash ? 'current' : '',
				esc_html__( 'Trash', 'bili-media-dedupler' ),
				$this->trashed_count > 0 ? sprintf( ' (%d)', $this->trashed_count ) : ''
			),
		);
		if ( current_user_can( Utils::CAPABILITY ) ) {
			$views['settings'] = sprintf(
				'<a href="%s">%s</a>',
				esc_url( Admin::get_page_url( Admin::PAGE ) ),
				esc_html__( 'Media Dedupler', 'bili-media-dedupler' )
			);
		}

		return $views;
	}

	/**
	 * Container of the Empty Trash button.
	 *
	 * @param string $which `top` or `bottom`.
	 * @return void
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' === $which && $this->has_items() && $this->is_trash_view() && current_user_can( Utils::CAPABILITY ) ) {
			echo '<div class="alignleft actions bilimd-ui"><div id="bilimd-empty-trash-root"></div></div>';
		}
	}

	/**
	 * Bulk actions, only in the trash.
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions() {
		$actions = array();
		if ( $this->is_trash_view() ) {
			if ( current_user_can( Utils::CAPABILITY ) ) {
				$actions['restore'] = esc_html__( 'Restore', 'bili-media-dedupler' );
			}
			$actions['delete'] = esc_html__( 'Delete Permanently', 'bili-media-dedupler' );
		}

		return $actions;
	}

	/**
	 * Handle a row or bulk action, then redirect. Runs before any output.
	 *
	 * @return void
	 */
	public function process_actions(): void {
		$action = $this->current_action();
		if ( 'single_trash' === $action || 'single_restore' === $action ) {
			$id = isset( $_GET[ self::ITEM_ARG ] ) ? absint( $_GET[ self::ITEM_ARG ] ) : 0;
			check_admin_referer( 'bilimd_' . $action . '_' . $id );
			if ( ! $this->can_move( $id ) ) {
				wp_die( esc_html__( 'You do not have permission to change this media item.', 'bili-media-dedupler' ), '', array( 'response' => 403 ) );
			}

			if ( 'single_trash' === $action ) {
				Dedupler::trash_attachment( $id );
			} else {
				Dedupler::restore_attachment( $id );
			}
			$this->redirect( Admin::get_page_url( Admin::DUPLICATES_PAGE, array( self::STATUS_ARG => 'trash' ) ) );
		}
		if ( 'restore' !== $action && 'delete' !== $action ) {
			return;
		}

		check_admin_referer( 'bulk-' . $this->_args['plural'] );
		$ids = isset( $_POST['bilimd_media'] ) ? array_map( 'absint', (array) $_POST['bilimd_media'] ) : array();
		foreach ( $ids as $id ) {
			if ( 'restore' === $action && $this->can_move( $id ) ) {
				Dedupler::restore_attachment( $id );
			} elseif ( 'delete' === $action && current_user_can( 'delete_post', $id ) ) {
				Dedupler::delete_attachment( $id );
			}
		}
		$this->redirect( remove_query_arg( array( 'action', 'action2', '_wpnonce', '_wp_http_referer' ) ) );
	}

	/**
	 * Redirect and stop.
	 *
	 * @param string $url URL.
	 * @return void
	 */
	private function redirect( string $url ): void {
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Load the items of the current page.
	 *
	 * @return void
	 */
	public function prepare_items() {
		$this->duplicates_count = Dedupler::count_duplicate_attachments();
		$this->trashed_count    = Dedupler::count_trashed_attachments();

		$search   = $this->get_query_arg( 's' );
		$per_page = $this->get_items_per_page( Admin::PER_PAGE_OPTION );
		$offset   = $per_page * ( $this->get_pagenum() - 1 );
		if ( $this->is_trash_view() ) {
			$this->items = Dedupler::get_trashed_attachments( $per_page, $offset, $search );
			$total_items = '' !== $search ? Dedupler::count_trashed_attachments( $search ) : $this->trashed_count;
		} else {
			$this->items = Dedupler::get_duplicate_attachments( $per_page, $offset, $search );
			$total_items = '' !== $search ? Dedupler::count_duplicate_attachments( $search ) : $this->duplicates_count;
		}

		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$this->set_pagination_args(
			array(
				'total_items' => $total_items,
				'per_page'    => $per_page,
			)
		);
	}

	/**
	 * URL of a row action.
	 *
	 * @param string $action        `single_trash` or `single_restore`.
	 * @param int    $attachment_id Attachment ID.
	 * @return string
	 */
	private function get_action_url( string $action, int $attachment_id ): string {
		return Admin::get_page_url(
			Admin::DUPLICATES_PAGE,
			array(
				'action'       => $action,
				self::ITEM_ARG => $attachment_id,
				'_wpnonce'     => wp_create_nonce( 'bilimd_' . $action . '_' . $attachment_id ),
			)
		);
	}

	/**
	 * File column, with the row actions the current user may use.
	 *
	 * @param object $item Item.
	 * @return string
	 */
	public function column_title( $item ) {
		$id      = (int) $item->ID;
		$actions = array();
		if ( $this->is_trash_view() ) {
			if ( $this->can_move( $id ) ) {
				$actions['restore'] = sprintf( '<a href="%s">%s</a>', esc_url( $this->get_action_url( 'single_restore', $id ) ), esc_html__( 'Restore', 'bili-media-dedupler' ) );
			}
			if ( current_user_can( 'delete_post', $id ) ) {
				$actions['delete'] = sprintf( '<a href="%s" class="submitdelete">%s</a>', esc_url( get_delete_post_link( $id, '', true ) ), esc_html__( 'Delete Permanently', 'bili-media-dedupler' ) );
			}
		} else {
			$actions['view'] = sprintf( '<a href="%s" target="_blank">%s</a>', esc_url( wp_get_attachment_url( $id ) ), esc_html__( 'View', 'bili-media-dedupler' ) );
			if ( $this->can_move( $id ) ) {
				$actions['trash'] = sprintf( '<a href="%s">%s</a>', esc_url( $this->get_action_url( 'single_trash', $id ) ), esc_html__( 'Trash', 'bili-media-dedupler' ) );
			}
		}

		return sprintf(
			'<strong class="has-media-icon">
				<span class="media-icon image-icon">%1$s</span>
				%2$s
			</strong>
			<p class="filename">%3$s</p>
			<div class="row-actions">%4$s</div>',
			wp_get_attachment_image( $id, array( 60, 60 ), true ),
			esc_html( $item->post_title ),
			esc_html( wp_basename( (string) get_attached_file( $id ) ) ),
			$this->row_actions( $actions )
		);
	}

	/**
	 * Author column.
	 *
	 * @param object $item Item.
	 * @return string
	 */
	public function column_author( $item ) {
		$author = get_userdata( $item->post_author );

		return $author ? esc_html( $author->display_name ) : '—';
	}

	/**
	 * Uploaded to column.
	 *
	 * @param object $item Item.
	 * @return string
	 */
	public function column_uploaded_to( $item ) {
		$post = get_post_parent( $item->ID );
		if ( ! $post ) {
			return esc_html__( '(Unattached)', 'bili-media-dedupler' );
		}

		return sprintf(
			'<strong><a href="%s">%s</a></strong>',
			esc_url( (string) get_edit_post_link( $post->ID ) ),
			esc_html( '' !== $post->post_title ? $post->post_title : __( '(no title)', 'bili-media-dedupler' ) )
		);
	}

	/**
	 * Date column.
	 *
	 * @param object $item Item.
	 * @return string
	 */
	public function column_date( $item ) {
		return esc_html( (string) get_the_date( '', $item->ID ) );
	}

	/**
	 * Checkbox column.
	 *
	 * @param object $item Item.
	 * @return string
	 */
	public function column_cb( $item ) {
		return sprintf(
			'<label class="screen-reader-text" for="cb-select-%1$d">%2$s</label><input type="checkbox" id="cb-select-%1$d" name="bilimd_media[]" value="%1$d" />',
			(int) $item->ID,
			/* translators: %s: media title. */
			esc_html( sprintf( __( 'Select %s', 'bili-media-dedupler' ), '' !== $item->post_title ? $item->post_title : __( '(no title)', 'bili-media-dedupler' ) ) )
		);
	}
}
