<?php
/**
 * The root list and its overrides, written from the row as stored.
 *
 * @package HierarchyGuard
 */

declare( strict_types=1 );

namespace HierarchyGuard\Tests;

use HierarchyGuard\Ledger;
use HierarchyGuard\Post_Types;
use HierarchyGuard\Root_List;
use HierarchyGuard\Settings;
use WP_UnitTestCase;

/**
 * @covers \HierarchyGuard\Ledger
 */
final class RootListTest extends WP_UnitTestCase {

	private Ledger $ledger;

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		delete_option( Root_List::OPTION );
		delete_option( Root_List::TARGETS );
		Post_Types::reset();
		$this->set_permalink_structure( '/%postname%/' );
		$this->ledger = new Ledger();
	}

	public function tear_down(): void {
		remove_all_filters( 'query' );
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	public function test_adding_to_the_root_list_keeps_an_entry_another_request_added(): void {
		$this->ledger->record_root( 'page', 'one' );
		get_option( Root_List::OPTION );
		// An editor trashes another top-level parent meanwhile, in another request.
		$this->store( Root_List::OPTION, [ 'page' => [ 'one', 'other' ] ] );

		$this->assertTrue( $this->ledger->record_root( 'page', 'two' ) );

		$this->assertSame( [ 'page' => [ 'one', 'other', 'two' ] ], $this->stored( Root_List::OPTION ) );
		$this->assertSame( 0, $this->ledger->find( 'page', 'other' ), 'Its subpages still redirect.' );
	}

	public function test_adding_to_the_root_list_does_not_bring_back_an_entry_another_request_deleted(): void {
		$this->ledger->record_root( 'page', 'one' );
		$this->ledger->record_root( 'page', 'deleted' );
		get_option( Root_List::OPTION );
		// An administrator deletes the record on the Redirects tab meanwhile.
		$this->store( Root_List::OPTION, [ 'page' => [ 'one' ] ] );

		$this->ledger->record_root( 'page', 'two' );

		$this->assertSame( [ 'page' => [ 'one', 'two' ] ], $this->stored( Root_List::OPTION ) );
	}

	public function test_removing_from_the_root_list_keeps_an_entry_another_request_added(): void {
		$this->ledger->record_root( 'page', 'one' );
		$this->ledger->record_root( 'page', 'two' );
		get_option( Root_List::OPTION );
		$this->store( Root_List::OPTION, [ 'page' => [ 'one', 'two', 'other' ] ] );

		$this->assertTrue( $this->ledger->forget_root( 'page', 'one' ) );

		$this->assertSame( [ 'page' => [ 'two', 'other' ] ], $this->stored( Root_List::OPTION ) );
	}

	public function test_an_entry_another_request_removed_meanwhile_is_not_removed_twice(): void {
		$this->ledger->record_root( 'page', 'one' );
		$this->ledger->record_root( 'page', 'two' );
		get_option( Root_List::OPTION );
		$this->store( Root_List::OPTION, [ 'page' => [ 'two' ] ] );

		$this->assertFalse( $this->ledger->forget_root( 'page', 'one' ), 'Already gone: nothing removed here.' );
		$this->assertSame( [ 'page' => [ 'two' ] ], $this->stored( Root_List::OPTION ) );
	}

	public function test_setting_a_root_override_keeps_one_another_request_set(): void {
		$this->ledger->record_root( 'page', 'one' );
		$this->ledger->record_root( 'page', 'two' );
		$this->ledger->set_target( 'page', 'one', 0, '', 302 );
		get_option( Root_List::TARGETS );
		$this->store(
			Root_List::TARGETS,
			[
				'page' => [
					'one' => [
						'url'  => '',
						'code' => 302,
					],
					'two' => [
						'url'  => 'https://example.org/',
						'code' => 0,
					],
				],
			]
		);

		$this->ledger->set_target( 'page', 'one', 0, '', 301 );

		$this->assertSame(
			[
				'page' => [
					'one' => [
						'url'  => '',
						'code' => 301,
					],
					'two' => [
						'url'  => 'https://example.org/',
						'code' => 0,
					],
				],
			],
			$this->stored( Root_List::TARGETS )
		);
	}

	public function test_a_write_that_lands_between_the_read_and_the_write_is_kept(): void {
		global $wpdb;

		$this->ledger->record_root( 'page', 'one' );
		$landed = false;
		add_filter(
			'query',
			function ( string $sql ) use ( &$landed, $wpdb ): string {
				if ( ! $landed && 1 === preg_match( '/^\s*UPDATE\b/i', $sql ) && str_contains( $sql, Root_List::OPTION ) ) {
					$landed = true;
					// Another request's write, committed after this one read the row and before it writes.
					$this->store( Root_List::OPTION, [ 'page' => [ 'one', 'other' ] ] );
				}
				return $sql;
			}
		);

		$this->ledger->record_root( 'page', 'two' );

		$this->assertTrue( $landed, 'Precondition: the other write landed in between.' );
		$this->assertSame( [ 'page' => [ 'one', 'other', 'two' ] ], $this->stored( Root_List::OPTION ) );
		$this->assertSame( [ 'page' => [ 'one', 'other', 'two' ] ], get_option( Root_List::OPTION ), 'This request reads what it stored.' );
	}

	public function test_a_write_that_never_lands_fails_loudly_and_leaves_the_other_writes(): void {
		$this->ledger->record_root( 'page', 'one' );
		$other = 0;
		$busy  = false;
		add_filter(
			'query',
			function ( string $sql ) use ( &$other, &$busy ): string {
				if ( ! $busy && 1 === preg_match( '/^\s*UPDATE\b/i', $sql ) && str_contains( $sql, Root_List::OPTION ) ) {
					// Another request writes before each of this one's writes.
					$busy = true;
					++$other;
					$this->store( Root_List::OPTION, [ 'page' => [ 'one', 'other-' . $other ] ] );
					$busy = false;
				}
				return $sql;
			}
		);

		$thrown = null;
		try {
			$this->ledger->record_root( 'page', 'two' );
		} catch ( \RuntimeException $e ) {
			$thrown = $e->getMessage();
		}

		$this->assertSame( 'hierarchy_guard_root_paths was changed by other requests on every try; nothing was written.', $thrown, 'A write that never lands is not reported as written.' );
		$this->assertSame( 10, $other, 'Ten tries, each read afresh.' );
		$this->assertSame( [ 'page' => [ 'one', 'other-10' ] ], $this->stored( Root_List::OPTION ) );
	}

	public function test_the_first_entry_and_the_last_override_create_and_remove_the_row_this_request_reads(): void {
		$this->assertFalse( get_option( Root_List::OPTION ), 'Precondition: this request cached that there is no row.' );
		$this->assertFalse( get_option( Root_List::TARGETS ), 'Precondition: none here either.' );

		$this->ledger->record_root( 'page', 'one' );
		$this->ledger->set_target( 'page', 'one', 0, '', 302 );

		$this->assertSame( [ 'page' => [ 'one' ] ], get_option( Root_List::OPTION ) );
		$this->assertSame( 302, $this->ledger->target( 'page', 'one', 0 )['code'] );
		$this->assertSame( 'off', $this->autoload( Root_List::OPTION ), 'Not autoloaded.' );
		$this->assertSame( 'off', $this->autoload( Root_List::TARGETS ), 'Not autoloaded.' );

		$this->ledger->set_target( 'page', 'one', 0, '', 0 );

		$this->assertNull( $this->stored( Root_List::TARGETS ), 'The last override gone, the row goes too.' );
		$this->assertFalse( get_option( Root_List::TARGETS ) );
		$this->assertNull( $this->ledger->target( 'page', 'one', 0 ) );
	}

	public function test_each_site_of_a_network_keeps_its_own_root_list(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only: run with npm run test:php:multisite.' );
		}
		$this->ledger->record_root( 'page', 'main' );
		$site = self::factory()->blog->create();

		switch_to_blog( $site );
		$this->ledger->record_root( 'page', 'sub' );
		$this->ledger->set_target( 'page', 'sub', 0, '', 302 );
		$sub = [ $this->stored( Root_List::OPTION ), $this->ledger->find( 'page', 'main' ) ];
		restore_current_blog();

		$this->assertSame( [ [ 'page' => [ 'sub' ] ], null ], $sub );
		$this->assertSame( [ 'page' => [ 'main' ] ], $this->stored( Root_List::OPTION ) );
		$this->assertNull( $this->stored( Root_List::TARGETS ) );
	}

	/**
	 * Writes an option's row as another request would, leaving this
	 * request's cached copy as it was.
	 *
	 * @param string              $option Option name.
	 * @param array<string,mixed> $value  Value.
	 */
	private function store( string $option, array $value ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Another request's write.
		$wpdb->update( $wpdb->options, [ 'option_value' => maybe_serialize( $value ) ], [ 'option_name' => $option ] );
	}

	/**
	 * An option's row as the database holds it, null when there is none.
	 *
	 * @param string $option Option name.
	 * @return mixed
	 */
	private function stored( string $option ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads what the write left.
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) );
		return null === $raw ? null : maybe_unserialize( $raw );
	}

	/**
	 * An option's autoload value.
	 *
	 * @param string $option Option name.
	 * @return string|null
	 */
	private function autoload( string $option ): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads what the write left.
		return $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $option ) );
	}
}
