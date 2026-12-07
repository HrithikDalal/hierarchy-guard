<?php
/**
 * One read of the database, told apart from a failed one.
 *
 * @package HierarchyGuard
 */

declare( strict_types=1 );

namespace HierarchyGuard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one rule for whether a read failed: $wpdb->query() answers false.
 * Every failure does, the ones the database names in $wpdb->last_error and
 * the ones it doesn't, as a connection gone away that core can't make
 * again once template_redirect has begun, or a connection never made.
 */
final class Database_Read {

	/**
	 * The rows a prepared SELECT returned, each an array by column, or null
	 * when its query failed.
	 *
	 * @param string $sql A prepared SELECT.
	 * @return array<int,array<string,string|null>>|null
	 */
	public static function rows( string $sql ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Every caller passes a query it prepared; each caller caches as its data needs.
		if ( false === $wpdb->query( $sql ) ) {
			return null;
		}
		return array_map( 'get_object_vars', (array) $wpdb->last_result );
	}
}
