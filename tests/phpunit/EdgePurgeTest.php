<?php
/**
 * Purging old URLs from WordPress VIP's edge cache.
 *
 * @package HierarchyGuard
 */

declare( strict_types=1 );

namespace HierarchyGuard\Tests;

use HierarchyGuard\Edge_Purge;
use WP_UnitTestCase;

/**
 * Each test runs in a process of its own, so VIP's functions exist for it
 * alone.
 *
 * @covers \HierarchyGuard\Edge_Purge
 */
final class EdgePurgeTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
	}

	public function tear_down(): void {
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_request_purges_an_old_url_once(): void {
		require_once __DIR__ . '/stubs/vip.php';
		$this->forget_purges();

		Edge_Purge::old_url( 'page', 'old-about' );
		Edge_Purge::old_url( 'page', 'old-about' );
		Edge_Purge::old_url( 'page', 'old-about' );

		$this->assertSame( [ home_url( '/old-about/' ) ], $GLOBALS['hierarchy_guard_purged'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_vip_site_with_only_the_deprecated_purge_function_still_purges(): void {
		require_once __DIR__ . '/stubs/vip-deprecated.php';
		$this->forget_purges();

		Edge_Purge::old_url( 'page', 'old-about' );

		$this->assertFalse( function_exists( 'wpvip_purge_edge_cache_for_url' ), 'Precondition: an older VIP platform.' );
		$this->assertSame( [ home_url( '/old-about/' ) ], $GLOBALS['hierarchy_guard_purged_deprecated'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_request_purges_at_most_fifty_old_urls_so_vip_keeps_its_own(): void {
		require_once __DIR__ . '/stubs/vip.php';
		$this->forget_purges();

		for ( $i = 1; $i <= 60; $i++ ) {
			Edge_Purge::old_url( 'page', "old-{$i}" );
		}

		$this->assertCount( 50, $GLOBALS['hierarchy_guard_purged'] );
		$this->assertSame( home_url( '/old-50/' ), end( $GLOBALS['hierarchy_guard_purged'] ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_root_path_is_never_purged(): void {
		require_once __DIR__ . '/stubs/vip.php';
		$this->forget_purges();

		Edge_Purge::old_url( 'page', '' );

		$this->assertSame( [], $GLOBALS['hierarchy_guard_purged'], 'The home page is no old URL.' );
	}

	/**
	 * Clears what the VIP stubs recorded and what this request purged.
	 */
	private function forget_purges(): void {
		$GLOBALS['hierarchy_guard_purged']            = [];
		$GLOBALS['hierarchy_guard_purged_deprecated'] = [];
		$purged                                       = new \ReflectionProperty( Edge_Purge::class, 'purged' );
		$purged->setAccessible( true );
		$purged->setValue( null, [] );
	}
}
