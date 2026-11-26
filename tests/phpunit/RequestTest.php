<?php
/**
 * Reading core's bulk selection.
 *
 * @package HierarchyGuard
 */

declare( strict_types=1 );

namespace HierarchyGuard\Tests;

use HierarchyGuard\Trash\Request;
use WP_UnitTestCase;

/**
 * @covers \HierarchyGuard\Trash\Request
 */
final class RequestTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	/**
	 * Page IDs.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->ids = $this->make_tree();
	}

	public function tear_down(): void {
		$this->end_core_bulk();
		unset( $_REQUEST['ids'], $_REQUEST['post'] );
		parent::tear_down();
	}

	public function test_reads_the_bulk_selection_of_a_trash(): void {
		$this->start_core_bulk( 'trash', [ $this->ids['about'], $this->ids['team'], $this->ids['about'] ] );
		$this->assertSame( [ $this->ids['about'], $this->ids['team'] ], Request::core_ids() );
	}

	public function test_reads_the_ids_list_of_an_undo(): void {
		$this->start_core_bulk( 'untrash', [ $this->ids['about'], $this->ids['team'] ], true );
		$this->assertSame( [ $this->ids['about'], $this->ids['team'] ], Request::core_ids() );
		$this->assertSame( [ $this->ids['about'], $this->ids['team'] ], Request::restored_ids() );
	}

	/**
	 * Selections core's list never sends, each with the IDs core's loop acts
	 * on: {slug} stands for that page's ID, and the selection goes in the
	 * post field unless the ids field is named.
	 *
	 * @return array<string,array{string,string,mixed,string[]}>
	 */
	public static function crafted_selections(): array {
		return [
			'as the list sends it'           => [ 'trash', 'post', [ '{about}', '{history}' ], [ 'about', 'history' ] ],
			'a negative ID'                  => [ 'trash', 'post', [ '{about}', '-{team}', '{history}' ], [ 'about' ] ],
			'zero'                           => [ 'trash', 'post', [ '0', '{about}' ], [] ],
			'letters after the number'       => [ 'trash', 'post', [ '{history}abc' ], [ 'history' ] ],
			'letters after a number in ids'  => [ 'untrash', 'ids', '{about},{team}abc,{history}', [ 'about' ] ],
			'a page someone else is editing' => [ 'trash', 'post', [ '{about}', '{team}', '{history}' ], [ 'about', 'history' ] ],
			'a page the user may not trash'  => [ 'trash', 'post', [ '{about}', '{company}', '{history}' ], [ 'about' ] ],
			'an empty selection'             => [ 'trash', 'post', [], [] ],
			'an empty field'                 => [ 'trash', 'post', '', [] ],
			'the selection as a string'      => [ 'trash', 'post', '{about}', [] ],
			'the ids as a list'              => [ 'untrash', 'ids', [ '{about}' ], [] ],
			'an action in capitals'          => [ 'TRASH', 'post', [ '{about}' ], [] ],
			'the action as a list'           => [ [ 'trash' ], 'post', [ '{about}' ], [] ],
		];
	}

	/**
	 * @dataProvider crafted_selections
	 *
	 * @param mixed    $action   The action field.
	 * @param string   $field    post or ids.
	 * @param mixed    $value    The selection.
	 * @param string[] $expected Slugs of the pages core's loop acts on, in order.
	 */
	public function test_a_crafted_selection_names_only_the_pages_core_acts_on( $action, string $field, $value, array $expected ): void {
		$other = self::factory()->user->create( [ 'role' => 'editor' ] );
		update_post_meta( $this->ids['team'], '_edit_lock', time() . ':' . $other );
		add_filter(
			'map_meta_cap',
			fn( array $caps, string $cap, int $user_id, array $args ): array => 'delete_post' === $cap && (int) ( $args[0] ?? 0 ) === $this->ids['company'] ? [ 'do_not_allow' ] : $caps,
			10,
			4
		);
		$ids                = $this->ids;
		$replace            = static function ( $item ) use ( $ids ) {
			return is_string( $item ) ? preg_replace_callback( '/\{(\w+)\}/', static fn( array $m ): string => (string) $ids[ $m[1] ], $item ) : $item;
		};
		$GLOBALS['pagenow'] = 'edit.php';
		$_REQUEST['action'] = $action;
		$_REQUEST[ $field ] = is_array( $value ) ? array_map( $replace, $value ) : $replace( $value );

		$this->assertSame( array_map( static fn( string $slug ): int => $ids[ $slug ], $expected ), Request::core_ids() );
	}

	public function test_a_restore_passes_no_page_over_for_being_edited(): void {
		update_post_meta( $this->ids['team'], '_edit_lock', time() . ':' . self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$this->start_core_bulk( 'untrash', [ $this->ids['about'], $this->ids['team'] ] );

		$this->assertSame( [ $this->ids['about'], $this->ids['team'] ], Request::core_ids(), 'Core’s untrash loop has no lock check.' );
		$this->start_core_bulk( 'trash', [ $this->ids['about'], $this->ids['team'] ] );
		$this->assertSame( [ $this->ids['about'] ], Request::core_ids() );
		$this->assertSame( [], Request::restored_ids(), 'Not a restore.' );
	}

	public function test_a_selection_is_read_once_until_it_changes(): void {
		$this->start_core_bulk( 'trash', [ $this->ids['about'], $this->ids['team'] ] );
		$checks = 0;
		add_filter(
			'map_meta_cap',
			static function ( array $caps, string $cap ) use ( &$checks ): array {
				if ( 'delete_post' === $cap ) {
					++$checks;
				}
				return $caps;
			},
			10,
			2
		);

		Request::core_ids();
		Request::core_ids();

		$this->assertSame( 2, $checks, 'One check per page, for the first read only.' );
		$_REQUEST['post'] = [ (string) $this->ids['history'] ];
		$this->assertSame( [ $this->ids['history'] ], Request::core_ids(), 'A different selection is read again.' );
		$this->assertSame( 3, $checks );
	}

	public function test_reads_the_selection_of_a_bulk_edit_in_its_order(): void {
		$this->start_core_bulk( 'edit', [ 13, 12, 13 ] );
		$this->assertSame( [], Request::bulk_edit_ids(), 'Not the Bulk Edit form.' );

		$_REQUEST['bulk_edit'] = 'Update';
		$this->assertSame( [ 13, 12 ], Request::bulk_edit_ids() );
		$this->assertSame( [], Request::core_ids(), 'No trash or restore.' );

		$GLOBALS['pagenow'] = 'post.php';
		$this->assertSame( [], Request::bulk_edit_ids(), 'Only the list screen saves a selection.' );
	}

	public function test_a_bulk_edit_selection_is_read_once_until_it_changes(): void {
		$this->start_core_bulk( 'edit', range( 1, 999 ) );
		$_REQUEST['bulk_edit'] = 'Update';
		$parses                = 0;
		add_filter(
			'sanitize_text_field',
			static function ( $filtered, $str ) use ( &$parses ) {
				if ( '999' === $str ) {
					++$parses;
				}
				return $filtered;
			},
			10,
			2
		);

		for ( $i = 0; $i < 1998; $i++ ) {
			$ids = Request::bulk_edit_ids();
		}

		$this->assertSame( 1, $parses, 'A Bulk Edit of 999 pages asks twice per saved page; the selection is parsed once.' );
		$this->assertSame( range( 1, 999 ), $ids );
		$this->assertSame( implode( ',', range( 1, 999 ) ), Request::bulk_edit_key() );
		$this->assertSame( 1, $parses );

		$_REQUEST['post'] = [ '5', '3', '5' ];
		$this->assertSame( [ 5, 3 ], Request::bulk_edit_ids(), 'A different selection is read again.' );
		$this->assertSame( '5,3', Request::bulk_edit_key() );
		unset( $_REQUEST['bulk_edit'] );
		$this->assertSame( [], Request::bulk_edit_ids(), 'Not the Bulk Edit form.' );
		$this->assertSame( '', Request::bulk_edit_key() );
	}

	public function test_other_screens_and_actions_are_ignored(): void {
		$this->start_core_bulk( 'edit', [ $this->ids['about'] ] );
		$this->assertSame( [], Request::core_ids(), 'Not a trash or untrash.' );

		$this->start_core_bulk( 'trash', [ $this->ids['about'] ] );
		$_REQUEST['filter_action'] = 'Filter';
		$this->assertSame( [], Request::core_ids(), 'The Filter button runs no bulk action.' );

		$this->end_core_bulk();
		$_REQUEST['action'] = 'trash';
		$_REQUEST['post']   = [ (string) $this->ids['about'] ];
		$this->assertSame( [], Request::core_ids(), 'Only the list screen loops over a selection.' );
	}
}
