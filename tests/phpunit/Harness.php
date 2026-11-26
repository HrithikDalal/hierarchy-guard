<?php
/**
 * What tests do between two requests that one PHP process runs.
 *
 * @package HierarchyGuard
 */

declare( strict_types=1 );

namespace HierarchyGuard\Tests;

use HierarchyGuard\Trash\Change_Log;
use HierarchyGuard\Trash\Operations;
use HierarchyGuard\Trash\Trash_Handler;
use ReflectionProperty;

/**
 * The plugin has no long-running process, so it never starts a new
 * request within one; tests that run several requests in one process do
 * it here.
 */
final class Harness {

	/**
	 * Starts a new request for the change log: what the last one recorded
	 * is written, and the next record() begins a new change.
	 */
	public static function new_request(): void {
		Change_Log::flush();
		self::set( Change_Log::class, null, 'current', [] );
	}

	/**
	 * Starts a fresh inline budget on a handler, as a new request has.
	 *
	 * @param Trash_Handler $handler The handler.
	 */
	public static function fresh_budget( Trash_Handler $handler ): void {
		self::set(
			Trash_Handler::class,
			$handler,
			'spent',
			[
				'moves' => 0,
				'calls' => 0,
			]
		);
	}

	/**
	 * Runs a job to completion in this process with the default budgets.
	 *
	 * @param Operations          $operations Operations.
	 * @param array<string,mixed> $job        Job.
	 * @return array<string,mixed> The finished job.
	 */
	public static function run_job( Operations $operations, array $job ): array {
		for ( $i = 0; $i < 10000 && empty( $job['finished'] ); $i++ ) {
			$job = $operations->step( $job, Operations::threshold(), Operations::core_threshold() );
		}
		return $job;
	}

	/**
	 * Sets a private property.
	 *
	 * @param string      $class_name Class.
	 * @param object|null $instance   Object, or null for a static property.
	 * @param string      $property   Property.
	 * @param mixed       $value      Value.
	 */
	private static function set( string $class_name, ?object $instance, string $property, $value ): void {
		$reflection = new ReflectionProperty( $class_name, $property );
		$reflection->setAccessible( true );
		$reflection->setValue( $instance, $value );
	}
}
