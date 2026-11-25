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
use ReflectionClass;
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
}
