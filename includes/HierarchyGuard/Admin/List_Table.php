<?php
/**
 * Hierarchy column, subtree filter and "View subpages" on the list screen.
 *
 * @package HierarchyGuard
 */

declare( strict_types=1 );

namespace HierarchyGuard\Admin;

use HierarchyGuard\Post_Types;
use HierarchyGuard\Subtree;
use HierarchyGuard\Trash\Markers;
use WP_Post;
use WP_Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds a one-line Hierarchy column to every supported list screen, a
 * "View subpages" row action, and a filter that narrows the list to one
 * page's subtree. Child counts for a screen cost one query; the filter is one
 * capped walk. Runs on list screens, where core's list-table helpers such as
 * _draft_or_post_title() are loaded.
 */
final class List_Table {

	public const QUERY_VAR = 'hierarchy_guard_under';
	public const COLUMN    = 'hierarchy_guard';
	public const SCRIPT    = 'hierarchy_guard_list_script';

	/**
	 * Live child counts by post ID for the rows on this screen.
	 *
	 * @var array<int,int>
	 */
	private array $counts = [];

	/**
	 * Whether the screen's rows were counted.
	 *
	 * @var bool
	 */
	private bool $counted = false;

	/**
	 * In the Trash view, how many subpages a restore of each row brings back,
	 * from the trash's markers, read with the screen's counts.
	 *
	 * @var array<int,int>
	 */
	private array $restorable = [];

	/**
	 * Whether the list-table script was asked for.
	 *
	 * @var bool
	 */
	private bool $signalled = false;

	/**
	 * The subtree filter's walk, once run.
	 *
	 * @var array{ids:int[],capped:bool}|null
	 */
	private ?array $walk = null;

	/**
	 * The Tree view, which changes what the column shows.
	 *
	 * @var Tree_View|null
	 */
	private ?Tree_View $tree;

	/**
	 * Constructor.
	 *
	 * @param Tree_View|null $tree The Tree view, if the plugin has one.
	 */
	public function __construct( ?Tree_View $tree = null ) {
		$this->tree = $tree;
	}

	/**
	 * Hooks into core.
	 */
	public function register(): void {
		add_action( 'admin_init', [ $this, 'hook_types' ] );
		add_filter( 'page_row_actions', [ $this, 'row_actions' ], 10, 2 );
		add_filter( 'request', [ $this, 'filter_request' ] );
		add_action( 'restrict_manage_posts', [ $this, 'filter_controls' ], 10, 2 );
	}

	/**
	 * Adds the column to every supported type. Hooked on admin_init rather
	 * than load-edit.php so the row Quick Edit re-renders over Ajax has it too.
	 */
	public function hook_types(): void {
		foreach ( Post_Types::supported() as $type ) {
			add_filter( "manage_{$type}_posts_columns", [ $this, 'columns' ] );
			add_action( "manage_{$type}_posts_custom_column", [ $this, 'render_column' ], 10, 2 );
		}
	}

	/**
	 * The list URL filtered to a page's subtree.
	 *
	 * @param string $post_type Post type name.
	 * @param int    $post_id   Page whose subpages to list.
	 * @return string
	 */
	public static function filter_url( string $post_type, int $post_id ): string {
		return add_query_arg(
			[
				'post_type'     => $post_type,
				self::QUERY_VAR => $post_id,
			],
			admin_url( 'edit.php' )
		);
	}

	/**
	 * The page the list is filtered to, or 0.
	 *
	 * @return int
	 */
	public static function under(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A read-only list filter, like core's own list filters.
		return isset( $_GET[ self::QUERY_VAR ] ) && is_string( $_GET[ self::QUERY_VAR ] ) ? absint( wp_unslash( $_GET[ self::QUERY_VAR ] ) ) : 0;
	}

	/**
	 * Adds the Hierarchy column after the title.
	 *
	 * @param mixed $columns Columns.
	 * @return mixed
	 */
	public function columns( $columns ) {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}
		$out = [];
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'title' === $key ) {
				$out[ self::COLUMN ] = __( 'Hierarchy', 'hierarchy-guard' );
			}
		}
		if ( ! isset( $out[ self::COLUMN ] ) ) {
			$out[ self::COLUMN ] = __( 'Hierarchy', 'hierarchy-guard' );
		}
		return $out;
	}

	/**
	 * Prints the parent, then the subpage count as a link to the subtree. In
	 * the Tree view the indent shows the parent, so the cell holds the count
	 * and the toggle; in a search there it holds the whole parent path, each
	 * ancestor a link to its own subtree.
	 *
	 * @param mixed $column  Column name.
	 * @param mixed $post_id Post ID.
	 */
	public function render_column( $column, $post_id ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}
		$post = get_post( (int) $post_id );
		if ( ! $post instanceof WP_Post ) {
			return;
		}

		$type  = (string) $post->post_type;
		$count = $this->child_count( (int) $post->ID, $type );
		$cap   = Subtree::count_cap();
		$above = (int) $post->post_parent > 0 ? get_post( (int) $post->post_parent ) : null;
		$mode  = null !== $this->tree ? $this->tree->mode( $type ) : Tree_View::MODE_NONE;
		$parts = [];
		if ( $above instanceof WP_Post ) {
			$parts = match ( $mode ) {
				Tree_View::MODE_SEARCH => [ $this->parent_trail( $post ) ],
				Tree_View::MODE_NONE   => [ self::parent_cell( $type, $above ) ],
				// The tree's indent shows the parent.
				Tree_View::MODE_TREE   => [],
			};
		}
		if ( $count > 0 ) {
			$this->request_list_script();
			$shown = Subtree::format_count( min( $count, $cap ), $count > $cap );
			/* translators: %s: number of subpages, such as 3 or 1,000+. */
			$label = sprintf( _n( '%s subpage', '%s subpages', min( $count, $cap ), 'hierarchy-guard' ), $shown );
			/* translators: 1: number of subpages, such as 3 or 1,000+, 2: page title. */
			$aria    = sprintf( _n( 'View the %1$s subpage of “%2$s”', 'View the %1$s subpages of “%2$s”', min( $count, $cap ), 'hierarchy-guard' ), $shown, _draft_or_post_title( $post ) );
			$parts[] = sprintf( '<a href="%1$s" aria-label="%2$s">%3$s</a>', esc_url( self::filter_url( $type, (int) $post->ID ) ), esc_attr( $aria ), esc_html( $label ) );
		}
		$back = 'trash' === $post->post_status ? ( $this->restorable[ (int) $post->ID ] ?? 0 ) : 0;
		if ( $back > 0 ) {
			/* translators: %s: number of subpages, such as 3 or 1,000+; "it" is the trashed page of this row. */
			$parts[] = esc_html( sprintf( _n( 'Restoring it brings back %s subpage.', 'Restoring it brings back %s subpages.', min( $back, $cap ), 'hierarchy-guard' ), Subtree::format_count( min( $back, $cap ), $back > $cap ) ) );
		}

		if ( Tree_View::MODE_TREE === $mode ) {
			$this->render_tree_cell( $post, $count, $parts );
			return;
		}

		$data = [
			Contract::DATA_ID       => (int) $post->ID,
			Contract::DATA_CHILDREN => min( $count, $cap ),
			Contract::DATA_CAPPED   => $count > $cap ? 1 : 0,
			Contract::DATA_STATUS   => (string) $post->post_status,
			Contract::DATA_PARENT   => (int) $post->post_parent,
		];
		printf(
			'<span class="%1$s"%2$s>%3$s</span>',
			esc_attr( Contract::CLASS_CELL ),
			Contract::attributes( $data ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by Contract::attributes().
			[] !== $parts ? implode( '<span aria-hidden="true"> · </span>', $parts ) : '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'Top level, no subpages', 'hierarchy-guard' ) . '</span>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Every part was escaped as it was built.
		);
	}

	/**
	 * In a search in the Tree view, a row's whole parent path, each ancestor
	 * a link to its own subtree.
	 *
	 * @param WP_Post $post Row's post, which has a parent.
	 * @return string HTML.
	 */
	private function parent_trail( WP_Post $post ): string {
		$type      = (string) $post->post_type;
		$ancestors = get_post_ancestors( $post );
		// The type's own label names one parent; core has no plural label, so a trail of several takes the plugin's plural.
		$label = count( $ancestors ) > 1 ? _n( 'Parent page:', 'Parent pages:', count( $ancestors ), 'hierarchy-guard' ) : Post_Types::label( $type, 'parent_item_colon', __( 'Parent page:', 'hierarchy-guard' ) );
		return '<span class="screen-reader-text">' . esc_html( $label ) . ' </span>' . $this->trail( $type, $ancestors );
	}

	/**
	 * Outside the Tree view, a row's parent, linked to its edit screen.
	 *
	 * @param string  $type  Post type.
	 * @param WP_Post $above The parent.
	 * @return string HTML.
	 */
	private static function parent_cell( string $type, WP_Post $above ): string {
		$title = _draft_or_post_title( $above->ID );
		// Core refuses to edit a page in the Trash.
		$link = 'trash' !== $above->post_status ? get_edit_post_link( $above->ID ) : null;
		$name = is_string( $link ) && '' !== $link ? sprintf( '<a href="%s">%s</a>', esc_url( $link ), $title ) : $title;
		if ( 'trash' === $above->post_status ) {
			/* translators: %s: title of a parent page that is in the trash. */
			$name = sprintf( esc_html__( '%s (in the Trash)', 'hierarchy-guard' ), $name );
		}
		return '<span class="screen-reader-text">' . esc_html( Post_Types::label( $type, 'parent_item_colon', __( 'Parent page:', 'hierarchy-guard' ) ) ) . ' </span>' . $name;
	}

	/**
	 * The Tree view's cell: the toggle for a page the user may edit, the
	 * count, for an opened page whose page of subpages holds none the user
	 * may read a sentence saying so, and under an opened page with more
	 * subpages a link to the next 50, with the row's place in the tree for
	 * the script.
	 *
	 * @param WP_Post  $post  Row's post.
	 * @param int      $count Live children, up to the cap plus one.
	 * @param string[] $parts The count's link, if any.
	 */
	private function render_tree_cell( WP_Post $post, int $count, array $parts ): void {
		$id    = (int) $post->ID;
		$type  = (string) $post->post_type;
		$cap   = Subtree::count_cap();
		$row   = null !== $this->tree ? $this->tree->row( $id ) : null;
		$open  = null !== $row && $row['open'];
		$title = _draft_or_post_title( $post );

		if ( $count > 0 && current_user_can( 'edit_post', $id ) ) {
			$this->request_list_script();
			// An opened row closes to its parent, at the page of subpages it is on.
			$href = $open ? Tree_View::place_url( $type, $row['parent'], $row['page'] ) : Tree_View::place_url( $type, $id );
			array_unshift(
				$parts,
				sprintf(
					'<a class="%1$s" href="%2$s"><span class="dashicons dashicons-arrow-%3$s-alt2" aria-hidden="true"></span><span class="screen-reader-text">%4$s</span></a>',
					esc_attr( Contract::CLASS_TOGGLE ),
					esc_url( $href ),
					// A closed toggle points along the line toward the title.
					$open ? 'down' : ( is_rtl() ? 'left' : 'right' ),
					$open
						/* translators: %s: page title. */
						? sprintf( esc_html__( 'Hide the subpages of “%s”', 'hierarchy-guard' ), $title )
						/* translators: %s: page title. */
						: sprintf( esc_html__( 'Show the subpages of “%s”', 'hierarchy-guard' ), $title )
				)
			);
		}
		if ( null !== $row && $row['hidden'] ) {
			$parts[] = '<span class="' . esc_attr( Contract::CLASS_HIDDEN ) . '">' . esc_html__( 'You can’t view these subpages.', 'hierarchy-guard' ) . '</span>';
		}
		if ( null !== $row && $row['more'] ) {
			$parts[] = sprintf(
				'<a class="%1$s" href="%2$s"%3$s aria-label="%4$s">%5$s</a>',
				esc_attr( Contract::CLASS_MORE ),
				esc_url( Tree_View::place_url( $type, $id, $row['shown'] + 1 ) ),
				Contract::attributes( [ Contract::DATA_PAGE => $row['shown'] + 1 ] ),
				/* translators: %s: page title. */
				esc_attr( sprintf( __( 'Show more subpages of “%s”', 'hierarchy-guard' ), $title ) ),
				esc_html__( 'Show more', 'hierarchy-guard' )
			);
		} elseif ( null !== $row && $row['capped'] ) {
			$parts[] = '<span class="' . esc_attr( Contract::CLASS_CAPPED ) . '">' . esc_html(
				sprintf(
					/* translators: %s: the most subpages the tree shows, such as 1,000. */
					_n( 'Only the %s oldest subpage is shown.', 'Only the %s oldest subpages are shown.', $cap, 'hierarchy-guard' ),
					Subtree::format_count( $cap )
				)
			) . '</span>';
		}

		$data = [
			Contract::DATA_ID       => $id,
			Contract::DATA_CHILDREN => min( $count, $cap ),
			Contract::DATA_CAPPED   => $count > $cap ? 1 : 0,
			Contract::DATA_STATUS   => (string) $post->post_status,
			Contract::DATA_LEVEL    => null !== $row ? $row['level'] : 0,
			Contract::DATA_PARENT   => null !== $row ? $row['parent'] : (int) $post->post_parent,
			Contract::DATA_PAGE     => null !== $row ? $row['page'] : 1,
		];
		if ( null !== $row && null !== $row['position'] ) {
			$data[ Contract::DATA_POSITION ] = $row['position'];
		}
		if ( null !== $row && null !== $row['setsize'] ) {
			$data[ Contract::DATA_SETSIZE ] = $row['setsize'];
		}
		if ( $open ) {
			$data[ Contract::DATA_OPEN ] = $row['shown'];
		}

		printf(
			'<span class="%1$s"%2$s>%3$s</span>',
			esc_attr( Contract::CLASS_CELL ),
			Contract::attributes( $data ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by Contract::attributes().
			[] !== $parts ? implode( '<span aria-hidden="true"> · </span>', $parts ) : '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'No subpages', 'hierarchy-guard' ) . '</span>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Every part was escaped as it was built.
		);
	}

	/**
	 * A search row's parent path, top level first, each ancestor a link to its
	 * own subtree. The screen's ancestors were loaded together with its counts.
	 *
	 * @param string $type      Post type name.
	 * @param int[]  $ancestors The row's ancestor IDs, nearest first, as get_post_ancestors() returns them.
	 * @return string
	 */
	private function trail( string $type, array $ancestors ): string {
		$crumbs = [];
		foreach ( array_reverse( $ancestors ) as $ancestor_id ) {
			$ancestor_id = (int) $ancestor_id;
			if ( ! current_user_can( 'read_post', $ancestor_id ) ) {
				$crumbs[] = esc_html_x( '(private)', 'title of a page the user can’t read', 'hierarchy-guard' );
				continue;
			}
			$title = _draft_or_post_title( $ancestor_id );
			if ( 'trash' === get_post_status( $ancestor_id ) ) {
				/* translators: %s: title of a parent page that is in the trash. */
				$crumbs[] = sprintf( esc_html__( '%s (in the Trash)', 'hierarchy-guard' ), $title );
				continue;
			}
			$crumbs[] = sprintf( '<a href="%1$s">%2$s</a>', esc_url( self::filter_url( $type, $ancestor_id ) ), $title );
		}
		return implode( '<span aria-hidden="true"> › </span>', $crumbs );
	}

	/**
	 * Adds "View subpages" to rows with subpages.
	 *
	 * @param mixed $actions Row actions.
	 * @param mixed $post    Post.
	 * @return mixed
	 */
	public function row_actions( $actions, $post ) {
		if ( ! is_array( $actions ) || ! $post instanceof WP_Post || ! Post_Types::is_supported( (string) $post->post_type ) ) {
			return $actions;
		}
		if ( 0 === $this->child_count( (int) $post->ID, (string) $post->post_type ) ) {
			return $actions;
		}

		$actions[ Contract::ACTION_SUBPAGES ] = sprintf(
			'<a href="%1$s" aria-label="%2$s">%3$s</a>',
			esc_url( self::filter_url( (string) $post->post_type, (int) $post->ID ) ),
			/* translators: %s: page title. */
			esc_attr( sprintf( __( 'View subpages of “%s”', 'hierarchy-guard' ), _draft_or_post_title( $post ) ) ),
			esc_html__( 'View subpages', 'hierarchy-guard' )
		);
		return $actions;
	}

	/**
	 * Narrows the list query to the filtered page's subtree. Unless a column
	 * is sorted, the rows come in the walk's tree order, each page followed by
	 * its own subpages; that sort also makes core render normal paginated
	 * rows rather than loading every page for its indented tree.
	 *
	 * @param mixed $vars Query vars.
	 * @return mixed
	 */
	public function filter_request( $vars ) {
		if ( ! is_array( $vars ) || ! is_admin() || 'edit.php' !== ( $GLOBALS['pagenow'] ?? '' ) ) {
			return $vars;
		}
		$root = self::under();
		$type = isset( $vars['post_type'] ) && is_string( $vars['post_type'] ) ? $vars['post_type'] : '';
		if ( ! self::is_root( $root, $type ) ) {
			return $vars;
		}

		$walk             = $this->walk( $root, $type );
		$vars['post__in'] = [] !== $walk['ids'] ? $walk['ids'] : [ 0 ];

		if ( 'menu_order title' === ( $vars['orderby'] ?? '' ) ) {
			$vars['orderby'] = 'post__in';
			unset( $vars['order'], $vars['fields'], $vars['posts_per_archive_page'] );
			$vars['posts_per_page'] = self::per_page( $type );
		}

		return $vars;
	}

	/**
	 * Keeps the filter across the list's own filters, and says what is filtered.
	 * The list-table script moves the sentence beside the heading, the way core
	 * shows search results.
	 *
	 * @param mixed $post_type Post type of the list.
	 * @param mixed $which     Which table navigation, top or bottom.
	 */
	public function filter_controls( $post_type, $which = 'top' ): void {
		$root = self::under();
		$type = (string) $post_type;
		if ( 'top' !== $which || ! self::is_root( $root, $type ) ) {
			return;
		}
		$this->request_list_script();

		$crumbs = [];
		foreach ( array_reverse( get_post_ancestors( $root ) ) as $ancestor_id ) {
			$crumbs[] = current_user_can( 'read_post', (int) $ancestor_id )
				? sprintf( '<a href="%s">%s</a>', esc_url( self::filter_url( $type, (int) $ancestor_id ) ), _draft_or_post_title( (int) $ancestor_id ) )
				: esc_html_x( '(private)', 'title of a page the user can’t read', 'hierarchy-guard' );
		}
		$crumbs[] = '<strong>' . _draft_or_post_title( $root ) . '</strong>';

		$walk  = $this->walk( $root, $type );
		$clear = remove_query_arg( [ self::QUERY_VAR, 'paged' ] );

		printf( '<input type="hidden" name="%1$s" value="%2$d">', esc_attr( self::QUERY_VAR ), (int) $root );
		echo '<span class="' . esc_attr( Contract::CLASS_UNDER ) . '">';
		$trail = implode( '<span aria-hidden="true"> › </span>', $crumbs );
		if ( $walk['capped'] ) {
			printf(
				/* translators: 1: the filtered page, after its ancestors, such as "Company › About", 2: the most subpages the filter lists, such as 1,000. */
				esc_html__( 'Subpages of %1$s (%2$s of them, the levels nearest the top first)', 'hierarchy-guard' ),
				$trail, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Every crumb was escaped as it was built.
				esc_html( Subtree::format_count( count( $walk['ids'] ) ) )
			);
		} else {
			/* translators: %s: the filtered page, after its ancestors, such as "Company › About". */
			printf( esc_html__( 'Subpages of %s', 'hierarchy-guard' ), $trail ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Every crumb was escaped as it was built.
		}
		printf( '<span aria-hidden="true"> · </span><a href="%1$s">%2$s</a>', esc_url( $clear ), esc_html( Post_Types::label( $type, 'all_items', __( 'Show all pages', 'hierarchy-guard' ) ) ) );
		echo '</span>';
	}

	/**
	 * A row's live child count, counting the whole screen the first time.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $post_type Post type name.
	 * @return int Count, up to the cap plus one.
	 */
	private function child_count( int $post_id, string $post_type ): int {
		if ( ! $this->counted ) {
			$this->counted = true;
			$this->counts  = $this->screen_counts( $post_type );
		}
		if ( ! array_key_exists( $post_id, $this->counts ) ) {
			// A row the screen query did not return, such as a Quick Edit save over Ajax.
			$this->counts += Subtree::child_counts( [ $post_id ], $post_type, Subtree::count_cap() + 1 );
		}
		return $this->counts[ $post_id ] ?? 0;
	}

	/**
	 * Live child counts for the screen's rows, and their parents primed.
	 *
	 * In core's indented tree mode the rows core shows on this page are worked
	 * out from the query's ID and parent rows, without a query, and counted in
	 * one statement like any other screen. A search keeps core's tree query but
	 * shows one flat page of it, which is the slice counted here.
	 *
	 * @param string $post_type Post type name.
	 * @return array<int,int>
	 */
	private function screen_counts( string $post_type ): array {
		global $wp_query;

		if ( ! $wp_query instanceof WP_Query || empty( $wp_query->posts ) ) {
			return [];
		}

		$tree_query = 'id=>parent' === ( $wp_query->query['fields'] ?? '' );
		$per_page   = self::per_page( $post_type );
		$pagenum    = max( 1, (int) $wp_query->get( 'paged' ) );
		$rows       = array_values( (array) $wp_query->posts );

		$parent_of = [];
		foreach ( $rows as $row ) {
			if ( is_object( $row ) && isset( $row->ID ) ) {
				$parent_of[ (int) $row->ID ] = isset( $row->post_parent ) ? (int) $row->post_parent : 0;
			}
		}

		if ( $tree_query && empty( $wp_query->query['s'] ) ) {
			$ids = self::tree_slice( $rows, $pagenum, $per_page );
		} else {
			// A flat screen is one page already; the Tree view's opened levels add theirs to it.
			$ids = [];
			foreach ( $tree_query ? array_slice( $rows, ( $pagenum - 1 ) * $per_page, $per_page ) : $rows as $row ) {
				if ( is_object( $row ) && isset( $row->ID ) ) {
					$ids[] = (int) $row->ID;
				}
			}
		}

		$parents = [];
		foreach ( $ids as $id ) {
			if ( ! empty( $parent_of[ $id ] ) ) {
				$parents[] = $parent_of[ $id ];
			}
		}
		$parents = array_values( array_unique( $parents ) );
		_prime_post_caches( $parents, false, false );
		if ( null !== $this->tree && Tree_View::MODE_SEARCH === $this->tree->mode( $post_type ) ) {
			// A search shows each row's whole parent path: one query per level, whatever the rows.
			for ( $depth = 0; [] !== $parents && $depth < Subtree::WALK_DEPTH; ++$depth ) {
				$above = [];
				foreach ( $parents as $parent_id ) {
					$above[] = (int) get_post_field( 'post_parent', $parent_id );
				}
				$parents = array_values( array_unique( array_filter( $above ) ) );
				_prime_post_caches( $parents, false, false );
			}
		}

		if ( 'trash' === (string) $wp_query->get( 'post_status' ) ) {
			$this->restorable = Markers::counts( $ids, Subtree::count_cap() + 1 );
		}

		return Subtree::child_counts( $ids, $post_type, Subtree::count_cap() + 1 );
	}

	/**
	 * The IDs core shows on one page of its indented tree, worked out from the
	 * query's ID and parent rows the way WP_Posts_List_Table pages them: each
	 * top-level page followed by its subtree, the ancestors of a page that
	 * starts the screen mid-subtree, then pages whose parent the view leaves out.
	 *
	 * @param array<int,object> $rows     The tree query's rows, with ID and post_parent.
	 * @param int               $pagenum  Page number, from 1.
	 * @param int               $per_page Rows per page.
	 * @return int[]
	 */
	private static function tree_slice( array $rows, int $pagenum, int $per_page ): array {
		$top      = [];
		$children = [];
		foreach ( $rows as $row ) {
			if ( ! is_object( $row ) || ! isset( $row->ID ) ) {
				continue;
			}
			$id     = (int) $row->ID;
			$parent = isset( $row->post_parent ) ? (int) $row->post_parent : 0;
			if ( $parent > 0 && $parent !== $id ) {
				$children[ $parent ][] = $id;
			} else {
				$top[] = $id;
			}
		}

		$start = ( $pagenum - 1 ) * $per_page;
		$end   = $start + $per_page;
		$count = 0;
		$shown = [];
		$walk  = static function ( int $parent_id ) use ( &$walk, &$children, &$count, &$shown, $start, $end ): void {
			foreach ( $children[ $parent_id ] ?? [] as $id ) {
				if ( $count >= $end ) {
					break;
				}
				if ( $count === $start ) {
					// Core prints the ancestors of a page that starts the screen mid-subtree.
					foreach ( get_post_ancestors( $id ) as $ancestor ) {
						$shown[] = (int) $ancestor;
					}
				}
				if ( $count >= $start ) {
					$shown[] = $id;
				}
				++$count;
				$walk( $id );
			}
			unset( $children[ $parent_id ] );
		};

		foreach ( $top as $id ) {
			if ( $count >= $end ) {
				break;
			}
			if ( $count >= $start ) {
				$shown[] = $id;
			}
			++$count;
			$walk( $id );
		}
		foreach ( $children as $orphans ) {
			foreach ( $orphans as $id ) {
				if ( $count >= $end ) {
					break 2;
				}
				if ( $count >= $start ) {
					$shown[] = $id;
				}
				++$count;
			}
		}

		return array_values( array_unique( $shown ) );
	}

	/**
	 * Whether an ID is a page of this list's type the user may read, so the list can be filtered to it.
	 *
	 * @param int    $root_id   Requested page.
	 * @param string $post_type List's post type.
	 * @return bool
	 */
	private static function is_root( int $root_id, string $post_type ): bool {
		return $root_id > 0 && Post_Types::is_supported( $post_type ) && get_post_type( $root_id ) === $post_type && current_user_can( 'read_post', $root_id );
	}

	/**
	 * Asks once for the list-table script: this screen prints something it acts on.
	 */
	private function request_list_script(): void {
		if ( ! $this->signalled ) {
			$this->signalled = true;
			/**
			 * Fires when the list screen needs the plugin's list-table script.
			 *
			 * @internal
			 */
			do_action( self::SCRIPT ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The plugin's own hook, by its constant: hierarchy_guard_list_script.
		}
	}

	/**
	 * The filter's capped walk, run once per request.
	 *
	 * @param int    $root_id   Filtered page.
	 * @param string $post_type Post type name.
	 * @return array{ids:int[],capped:bool}
	 */
	private function walk( int $root_id, string $post_type ): array {
		if ( null === $this->walk ) {
			$this->walk = Subtree::descendant_ids( $root_id, $post_type, Subtree::count_cap() );
		}
		return $this->walk;
	}

	/**
	 * Rows per page on the list screen, as core works it out.
	 *
	 * @param string $post_type Post type name.
	 * @return int
	 */
	public static function per_page( string $post_type ): int {
		$per_page = (int) get_user_option( "edit_{$post_type}_per_page" );
		if ( $per_page < 1 ) {
			$per_page = 20;
		}
		/** This filter is documented in wp-admin/includes/post.php */
		$per_page = (int) apply_filters( "edit_{$post_type}_per_page", $per_page ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Core's own filter.
		/** This filter is documented in wp-admin/includes/post.php */
		return max( 1, (int) apply_filters( 'edit_posts_per_page', $per_page, $post_type ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own filter.
	}
}
