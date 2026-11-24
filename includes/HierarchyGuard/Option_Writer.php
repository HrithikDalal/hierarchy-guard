<?php
/**
 * Writes an array option from the row as stored.
 *
 * @package HierarchyGuard
 */

declare( strict_types=1 );

namespace HierarchyGuard;

use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Applies a change to an option other requests may write at the same time.
 * The change is applied to the row as the database holds it, and stored
 * only if the row still holds that value: when another request wrote it
 * meanwhile, the row is read again and the change applied again to what it
 * wrote. So no request's write is lost, or undone by a later write from an
 * older copy. For options that are not autoloaded only: the write clears
 * the option's own cache entry, not the autoloaded options' one.
 */
final class Option_Writer {

	/**
	 * Most times a change is applied before the write gives up: each try that
	 * fails means another request's write landed in between.
	 */
	private const TRIES = 10;

	/**
	 * Applies a change to an array option and stores the result. An empty
	 * array removes the option's row.
	 *
	 * @param string   $option Option name, of an option that is not autoloaded.
	 * @param callable $change Takes the array as stored, [] for none, and returns the array to store. It can be called more than once, each time with a fresh read, so it only computes.
	 * @return array<mixed> What is stored now.
	 * @throws RuntimeException When other requests changed the row before every try.
	 */
	public static function apply( string $option, callable $change ): array {
		for ( $try = 0; $try < self::TRIES; $try++ ) {
			$raw = self::read( $option );
			$old = null === $raw ? [] : maybe_unserialize( $raw );
			$old = is_array( $old ) ? $old : [];
			$new = $change( $old );
			if ( $new === $old ) {
				return $old;
			}
			if ( self::swap( $option, $raw, $new ) ) {
				self::forget_cached( $option );
				return $new;
			}
		}
		throw new RuntimeException( esc_html( $option ) . ' was changed by other requests on every try; nothing was written.' );
	}

	/**
	 * The option's row as the database holds it, past this request's cache.
	 *
	 * @param string $option Option name.
	 * @return string|null Null when there is no row.
	 */
	private static function read( string $option ): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One read of one option row on its primary key, right before it is written.
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $option ) );
		return null === $raw ? null : (string) $raw;
	}

	/**
	 * Writes the row if it still holds what was read, byte for byte: adds it
	 * when there was none, removes it for an empty array.
	 *
	 * @param string       $option Option name.
	 * @param string|null  $raw    The row as read, null for none.
	 * @param array<mixed> $value  The array to store.
	 * @return bool Whether the row was written.
	 */
	private static function swap( string $option, ?string $raw, array $value ): bool {
		global $wpdb;

		if ( null === $raw ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Adds the row unless another request added it first; its cache entry is cleared after.
			$done = $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' ) ON DUPLICATE KEY UPDATE option_name = option_name", $option, maybe_serialize( $value ) ) );
		} elseif ( [] === $value ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Removes the row only as it was read; its cache entry is cleared after.
			$done = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = BINARY %s", $option, $raw ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes the row only as it was read; its cache entry is cleared after.
			$done = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = BINARY %s", maybe_serialize( $value ), $option, $raw ) );
		}
		return 1 === $done;
	}

	/**
	 * Clears what this request, and a persistent object cache, hold of the
	 * option, so the next get_option() reads the row: its own entry, and its
	 * name in the list of options known to have no row.
	 *
	 * @param string $option Option name.
	 */
	private static function forget_cached( string $option ): void {
		wp_cache_delete( $option, 'options' );
		$missing = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $missing ) && isset( $missing[ $option ] ) ) {
			unset( $missing[ $option ] );
			wp_cache_set( 'notoptions', $missing, 'options' );
		}
	}
}
