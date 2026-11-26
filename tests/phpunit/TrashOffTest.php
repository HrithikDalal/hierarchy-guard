<?php
/**
 * What trashing does on a site with the Trash turned off.
 *
 * @package HierarchyGuard
 */

declare( strict_types=1 );

namespace HierarchyGuard\Tests;

use HierarchyGuard\Admin\Meta_Box;
use HierarchyGuard\Overview;
use HierarchyGuard\Post_Types;
use HierarchyGuard\Redirects\Providers;
use HierarchyGuard\Settings;
use HierarchyGuard\Trash\Change_Log;
use HierarchyGuard\Trash\Trash_Handler;
use WP_UnitTestCase;

/**
 * EMPTY_TRASH_DAYS is a constant WordPress defines as it loads, so each test
 * runs in a process of its own, which the bootstrap starts with the Trash
 * turned off.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class TrashOffTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	public static function set_up_before_class(): void {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- The environment of this class's own test processes.
		putenv( 'HIERARCHY_GUARD_TESTS_EMPTY_TRASH_DAYS=0' );
		parent::set_up_before_class();
	}

	public static function tear_down_after_class(): void {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- The environment of this class's own test processes.
		putenv( 'HIERARCHY_GUARD_TESTS_EMPTY_TRASH_DAYS' );
		parent::tear_down_after_class();
	}

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		Post_Types::reset();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function test_with_the_trash_off_every_policy_moves_the_subpages_up(): void {
		$this->assertSame( 0, EMPTY_TRASH_DAYS, 'Precondition: this process runs with the Trash turned off.' );

		foreach ( Settings::POLICIES as $policy ) {
			$this->assertSame(
				[
					'policy'   => 'reparent',
					'fallback' => false,
				],
				Trash_Handler::effective_policy( $policy, 3 ),
				$policy
			);
		}
	}

	public function test_with_the_trash_off_the_box_says_the_subpages_move_up(): void {
		$this->assertSame( 0, EMPTY_TRASH_DAYS, 'Precondition: this process runs with the Trash turned off.' );
		require_once ABSPATH . 'wp-admin/includes/template.php';
		$ids = $this->make_tree();
		$box = new Meta_Box( new Overview( new Providers(), new Change_Log() ) );

		foreach ( [ Settings::POLICY_KEEP, Settings::POLICY_TRASH_CHILDREN ] as $policy ) {
			update_option( Settings::OPTION, [ Settings::KEY_TRASH_POLICY => $policy ] );
			ob_start();
			$box->render( get_post( $ids['about'] ) );
			$html = (string) ob_get_clean();

			$this->assertStringContainsString( 'Trashing this page moves its 2 subpages under “Company”.', $html, $policy );
		}
	}
}
