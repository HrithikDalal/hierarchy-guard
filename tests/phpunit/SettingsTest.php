<?php
/**
 * Settings option access and sanitization.
 *
 * @package HierarchyGuard
 */

declare( strict_types=1 );

namespace HierarchyGuard\Tests;

use HierarchyGuard\Post_Types;
use HierarchyGuard\Settings;
use WP_UnitTestCase;

/**
 * @covers \HierarchyGuard\Settings
 */
final class SettingsTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
	}

	public function tear_down(): void {
		unregister_post_type( 'hg_docs' );
		unregister_post_type( 'hg_later' );
		Post_Types::reset();
		parent::tear_down();
	}

	public function test_defaults_when_nothing_is_stored(): void {
		$this->assertNull( Settings::post_types() );
		$this->assertSame( Settings::POLICY_REPARENT, Settings::saved_trash_policy() );
		$this->assertSame( Settings::POLICY_REPARENT, Settings::trash_policy() );
		$this->assertFalse( Settings::serve_redirects() );
	}

	public function test_stored_values_override_defaults(): void {
		update_option(
			Settings::OPTION,
			[
				'serve_redirects' => true,
				'trash_policy'    => Settings::POLICY_TRASH_CHILDREN,
			]
		);
		$this->assertTrue( Settings::serve_redirects() );
		$this->assertSame( Settings::POLICY_TRASH_CHILDREN, Settings::trash_policy() );
		$this->assertNull( Settings::post_types(), 'Keys that were never saved keep their defaults.' );
	}

	public function test_each_setting_is_read_by_its_own_typed_accessor(): void {
		$this->register_docs();
		update_option(
			Settings::OPTION,
			[
				'post_types'      => [ 'page' ],
				'trash_policy'    => 'keep',
				'serve_redirects' => true,
			]
		);
		$filter = static fn(): string => 'trash_children';
		add_filter( 'hierarchy_guard_default_trash_policy', $filter );

		$this->assertSame( [ 'page' ], Settings::post_types() );
		$this->assertSame( 'keep', Settings::saved_trash_policy(), 'As saved, before the filter.' );
		$this->assertSame( 'trash_children', Settings::trash_policy(), 'After the filter.' );
		$this->assertTrue( Settings::serve_redirects() );
		remove_filter( 'hierarchy_guard_default_trash_policy', $filter );
		$this->assertSame( [ 'post_types', 'trash_policy', 'serve_redirects' ], [ Settings::KEY_POST_TYPES, Settings::KEY_TRASH_POLICY, Settings::KEY_SERVE_REDIRECTS ], 'The stored keys.' );
	}

	public function test_sanitize_normalizes_input(): void {
		// A second public hierarchical type, so selecting only pages is a partial choice.
		register_post_type(
			'hg_docs',
			[
				'public'       => true,
				'hierarchical' => true,
			]
		);
		$clean = Settings::sanitize(
			[
				'post_types'      => [ 'page', 'bogus', '<script>' ],
				'trash_policy'    => 'nonsense',
				'serve_redirects' => '1',
			]
		);
		$this->assertSame( [ 'page' ], $clean['post_types'] );
		$this->assertSame( Settings::POLICY_REPARENT, $clean['trash_policy'] );
		$this->assertTrue( $clean['serve_redirects'] );
	}

	/**
	 * @dataProvider stored_serve_redirects_values
	 *
	 * @param mixed $stored   Raw stored value, as WP-CLI or a direct write leaves it.
	 * @param bool  $expected Whether serving is on.
	 */
	public function test_serve_redirects_reads_stored_strings_as_booleans( $stored, bool $expected ): void {
		$raw = static fn(): array => [ 'serve_redirects' => $stored ];
		add_filter( 'pre_option_' . Settings::OPTION, $raw );
		$this->assertSame( $expected, Settings::serve_redirects() );
		remove_filter( 'pre_option_' . Settings::OPTION, $raw );
	}

	/**
	 * @return array<string,array{0:mixed,1:bool}>
	 */
	public static function stored_serve_redirects_values(): array {
		return [
			'string false' => [ 'false', false ],
			'string 0'     => [ '0', false ],
			'string 1'     => [ '1', true ],
			'boolean true' => [ true, true ],
		];
	}

	/**
	 * Trash policies as they may arrive, the form's and others, and what is saved for each.
	 *
	 * @return array<string,array{0:mixed,1:string}>
	 */
	public static function trash_policy_inputs(): array {
		return [
			'an array'       => [ [ 'keep' ], 'reparent' ],
			'a nested array' => [ [ [ 'keep' ] ], 'reparent' ],
			'empty'          => [ '', 'reparent' ],
			'wrong case'     => [ 'KEEP', 'keep' ],
			'slashed'        => [ 'k\\eep', 'keep' ],
			'null'           => [ null, 'reparent' ],
			'true'           => [ true, 'reparent' ],
			'unknown'        => [ 'delete', 'reparent' ],
			'a known one'    => [ 'trash_children', 'trash_children' ],
		];
	}

	/**
	 * @dataProvider trash_policy_inputs
	 *
	 * @param mixed  $policy What arrives.
	 * @param string $saved  What is saved.
	 */
	public function test_a_trash_policy_is_read_as_the_key_it_spells_or_replaced_by_the_default_without_a_warning( $policy, string $saved ): void {
		$this->assertSame( $saved, Settings::sanitize( [ 'trash_policy' => $policy ] )['trash_policy'], 'Read as the key it spells, else replaced by the default; a PHP warning fails the test.' );
	}

	public function test_sanitize_reads_the_string_false_as_off(): void {
		$this->assertFalse( Settings::sanitize( [ 'serve_redirects' => 'false' ] )['serve_redirects'] );
	}

	public function test_update_option_outside_admin_runs_the_sanitize_callback(): void {
		$this->assertFalse( is_admin(), 'Precondition: a WP-CLI or REST write, not a Settings screen save.' );
		$input = [
			'serve_redirects' => 'false',
			'trash_policy'    => 'nonsense',
		];

		update_option( Settings::OPTION, $input );

		$this->assertSame(
			[
				'post_types'      => null,
				'trash_policy'    => 'reparent',
				'serve_redirects' => false,
			],
			get_option( Settings::OPTION ),
			'Every type, the default policy, and serving off.'
		);
		$this->assertFalse( Settings::serve_redirects() );
	}

	public function test_every_type_checked_keeps_the_all_types_default(): void {
		register_post_type(
			'hg_docs',
			[
				'public'       => true,
				'hierarchical' => true,
			]
		);
		$every = [ '', 'page', 'hg_docs' ];
		$this->assertNull( Settings::sanitize( [ 'post_types' => $every ] )['post_types'] );

		update_option( Settings::OPTION, [ 'post_types' => $every ] );
		register_post_type(
			'hg_later',
			[
				'public'       => true,
				'hierarchical' => true,
			]
		);
		$this->assertContains( 'hg_later', Post_Types::supported(), 'A type registered after saving with every box checked is supported.' );
	}

	public function test_sanitize_without_checkboxes_means_none_selected(): void {
		// The form's hidden input always submits the key, so "none checked" arrives as [ '' ].
		$clean = Settings::sanitize( [ 'post_types' => [ '' ] ] );
		$this->assertSame( [], $clean['post_types'] );
		$this->assertFalse( $clean['serve_redirects'] );
	}

	public function test_sanitize_keeps_post_types_null_when_absent_or_null(): void {
		$this->assertNull( Settings::sanitize( [] )['post_types'], 'A missing key means every public hierarchical type.' );
		$this->assertNull( Settings::sanitize( [ 'post_types' => null ] )['post_types'], 'The registered default round-trips unchanged.' );
	}

	public function test_partial_write_keeps_every_type_supported(): void {
		$this->assertFalse( get_option( Settings::OPTION, false ), 'Precondition: the option was never saved.' );

		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		Post_Types::reset();

		$this->assertContains( 'page', Post_Types::supported() );
		$this->assertTrue( Settings::serve_redirects() );
	}

	public function test_sanitize_rejects_non_array_input(): void {
		$clean = Settings::sanitize( 'garbage' );
		$this->assertSame( Settings::POLICY_REPARENT, $clean['trash_policy'] );
	}

	/**
	 * A second public hierarchical type, so Pages alone is a partial choice.
	 */
	private function register_docs(): void {
		register_post_type(
			'hg_docs',
			[
				'public'       => true,
				'hierarchical' => true,
			]
		);
	}

	public function test_default_trash_policy_filter(): void {
		$filter = static fn(): string => Settings::POLICY_KEEP;
		add_filter( 'hierarchy_guard_default_trash_policy', $filter );
		$this->assertSame( Settings::POLICY_KEEP, Settings::trash_policy() );
		remove_filter( 'hierarchy_guard_default_trash_policy', $filter );
	}

	public function test_invalid_filtered_policy_falls_back_to_default(): void {
		$filter = static fn(): string => 'explode';
		add_filter( 'hierarchy_guard_default_trash_policy', $filter );
		$this->assertSame( Settings::POLICY_REPARENT, Settings::trash_policy() );
		remove_filter( 'hierarchy_guard_default_trash_policy', $filter );
	}
}
