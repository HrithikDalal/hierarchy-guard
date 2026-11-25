<?php
/**
 * The names the server prints and the scripts read: one PHP owner, one JSON
 * mirror the scripts import.
 *
 * @package HierarchyGuard
 */

declare( strict_types=1 );

namespace HierarchyGuard\Tests;

use HierarchyGuard\Admin\Assets;
use HierarchyGuard\Admin\Contract;
use HierarchyGuard\Redirects\Providers;
use DOMDocument;
use DOMXPath;
use ReflectionClass;
use ReflectionMethod;
use WP_UnitTestCase;

/**
 * @covers \HierarchyGuard\Admin\Contract
 */
final class ContractTest extends WP_UnitTestCase {

	/**
	 * The mirror the scripts import, as written.
	 *
	 * @return array<string,mixed>
	 */
	private static function mirror(): array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local source file.
		$json = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/common/contract.json' );
		return (array) json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
	}

	public function test_the_scripts_import_every_name_with_the_value_php_prints(): void {
		$this->assertSame(
			( new ReflectionClass( Contract::class ) )->getConstants(),
			self::mirror(),
			'src/common/contract.json lists each Contract constant, in order, with its value: a name changed on one side only fails here.'
		);
	}

	public function test_the_settings_printed_for_the_scripts_are_keyed_by_the_contract_s_names(): void {
		$keys = array_values( array_filter( ( new ReflectionClass( Contract::class ) )->getConstants(), static fn( string $name ): bool => str_starts_with( $name, 'CONFIG_' ), ARRAY_FILTER_USE_KEY ) );
		$sent = array_keys( ( new Assets( new Providers() ) )->config() );
		sort( $keys );
		sort( $sent );

		$this->assertSame( $keys, $sent );
		$this->assertSame( [ 'cap', 'locale', 'namespace', 'policies', 'policy', 'policyUrl', 'postTypes', 'provider', 'restNonce', 'restUrl', 'serving', 'settingsUrl' ], $sent );
	}

	public function test_core_prints_each_of_its_names_the_scripts_read(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$company = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => 'Company',
			]
		);
		$about   = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_title'  => 'About',
				'post_parent' => $company,
			]
		);
		self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_title'  => 'Team',
				'post_parent' => $about,
			]
		);
		set_current_screen( 'edit-page' );
		$table   = _get_list_table( 'WP_Posts_List_Table', [ 'screen' => 'edit-page' ] );
		$actions = new ReflectionMethod( $table, 'handle_row_actions' );
		$actions->setAccessible( true );

		// Core's Quick Edit and Bulk Edit forms, a row's hidden data and its row actions, as the list prints them, after its rows' loop.
		$GLOBALS['post'] = get_post( $about ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The list's loop leaves its last row there.
		ob_start();
		$table->inline_edit();
		get_inline_data( get_post( $about ) );
		echo $actions->invoke( $table, get_post( $about ), 'title', 'title' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core's markup, read by the test.
		$html = (string) ob_get_clean();
		set_current_screen( 'front' );
		unset( $GLOBALS['post'] );

		$doc = new DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="utf-8"?><div>' . $html . '</div>' );
		libxml_clear_errors();
		$xpath   = new DOMXPath( $doc );
		$class   = static fn( string $name ): string => "contains(concat(' ', normalize-space(@class), ' '), ' " . $name . " ')";
		$actions = '//div[' . $class( Contract::CORE_ROW_ACTIONS ) . ']';
		$queries = [
			// The Bulk Edit form, its Parent field and its save bar.
			'CORE_BULK_EDIT'        => '//*[@id="' . Contract::CORE_BULK_EDIT . '"]//select[@name="' . Contract::CORE_PARENT_FIELD . '"]',
			// The Quick Edit form core's script copies for each row: its Slug, its Parent and its save bar.
			'CORE_SLUG_FIELD'       => '//*[@id="inline-edit"]//input[@name="' . Contract::CORE_SLUG_FIELD . '"]',
			'CORE_PARENT_FIELD'     => '//*[@id="inline-edit"]//select[@name="' . Contract::CORE_PARENT_FIELD . '"]',
			'CORE_SAVE_BAR'         => '//*[@id="inline-edit"]//*[' . $class( Contract::CORE_SAVE_BAR ) . '] | //*[@id="' . Contract::CORE_BULK_EDIT . '"]//*[' . $class( Contract::CORE_SAVE_BAR ) . ']',
			// The row's hidden data, and the raw title in it.
			'CORE_INLINE_DATA'      => '//*[@id="' . Contract::CORE_INLINE_DATA . $about . '"]',
			'CORE_TITLE_DATA'       => '//*[@id="' . Contract::CORE_INLINE_DATA . $about . '"]/*[' . $class( Contract::CORE_TITLE_DATA ) . '][.="About"]',
			// The row actions, the Trash link in them, and the separator after each action but the last.
			'CORE_ROW_ACTIONS'      => $actions . '/span',
			'CORE_TRASH_ACTION'     => $actions . '/span[' . $class( Contract::CORE_TRASH_ACTION ) . ']/a',
			'CORE_ACTION_SEPARATOR' => $actions . '/span[not(position()=last())]/text()[last()][.="' . Contract::CORE_ACTION_SEPARATOR . '"]',
		];
		$found   = [];
		foreach ( $queries as $name => $query ) {
			$found[ $name ] = $xpath->query( $query )->length;
		}

		$this->assertSame(
			[
				'CORE_BULK_EDIT'        => 1,
				'CORE_SLUG_FIELD'       => 1,
				'CORE_PARENT_FIELD'     => 1,
				'CORE_SAVE_BAR'         => 2,
				'CORE_INLINE_DATA'      => 1,
				'CORE_TITLE_DATA'       => 1,
				'CORE_ROW_ACTIONS'      => 5,
				'CORE_TRASH_ACTION'     => 1,
				'CORE_ACTION_SEPARATOR' => 4,
			],
			$found,
			'Each name the scripts read from core\'s markup, found where they read it; the row actions are Edit, Quick Edit, Trash, View and View subpages, with a separator after all but the last.'
		);
		$this->assertSame( 1, $xpath->query( $actions . '/span[' . $class( Contract::ACTION_SUBPAGES ) . ']/a' )->length, 'View subpages sits among them under its own key.' );
		$names = array_keys( array_filter( ( new ReflectionClass( Contract::class ) )->getConstants(), static fn( string $name ): bool => str_starts_with( $name, 'CORE_' ), ARRAY_FILTER_USE_KEY ) );
		sort( $names );
		$checked = array_keys( $queries );
		sort( $checked );
		$this->assertSame( $names, $checked, 'Every core name in the contract is looked for in core\'s markup.' );
	}
}
