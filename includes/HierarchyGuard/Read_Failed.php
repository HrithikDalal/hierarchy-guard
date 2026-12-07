<?php
/**
 * A ledger read the database failed.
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
 * Thrown by the ledger's old-URL lookups when their query failed, so no
 * caller reads the failure as "nothing there". Ledger::checked() tells the
 * two apart.
 */
final class Read_Failed extends RuntimeException {
}
