<?php
/**
 * WCDE Bulk Cache — the one shared rule for turning a grouped bulk-query result into a per-request
 * cache without ever confusing "this product had zero matches" with "this product wasn't looked up
 * yet." Used by WCDE_Batch_Store's batches cache and WCDE_Engine's units-sold cache.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class WCDE_Bulk_Cache {

	/**
	 * Write a cache entry for every ID in $product_ids — including $default for any ID absent from
	 * $grouped (a real "no rows for this ID" result, not an unfetched one). Iterating the original
	 * ID list rather than just the grouped rows is what guarantees no ID is ever left ambiguous.
	 *
	 * @param array $cache        Cache array, passed by reference, keyed by product ID.
	 * @param array $product_ids  The IDs that were actually queried for.
	 * @param array $grouped      Query results already grouped by product ID.
	 * @param mixed $default      Value to store for an ID absent from $grouped.
	 */
	public static function fill( array &$cache, array $product_ids, array $grouped, $default ) {
		foreach ( $product_ids as $pid ) {
			$pid = (int) $pid;
			$cache[ $pid ] = $grouped[ $pid ] ?? $default;
		}
	}
}
