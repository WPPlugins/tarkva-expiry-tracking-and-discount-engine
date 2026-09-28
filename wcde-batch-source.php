<?php
/**
 * WCDE Batch Source — batch-data helpers for the pricing engine (product lists + overdue amounts).
 *
 * Backend module: no user-facing strings.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class WCDE_Batch_Source {

	/**
	 * Product IDs the pricing engine works over: every tracked product, including one whose
	 * batches have all gone, so its discount is cleared. Optionally filtered by category slug
	 * (a variation matches through its parent).
	 */
	public static function native_product_ids( $cat, $limit ) {
		$limit = max( 1, (int) $limit );
		$ids   = WCDE_Batch_Store::tracked_product_ids();
		if ( $cat ) {
			$ids = array_values( array_filter( $ids, function ( $pid ) use ( $cat ) {
				$owner = (int) wp_get_post_parent_id( $pid ) ?: (int) $pid;
				return has_term( $cat, 'product_cat', $owner );
			} ) );
		}
		return array_slice( $ids, 0, $limit );
	}

	/** Units in batches that can still be sold (positive qty, sellable deadline not yet passed). */
	public static function sellable_amount( $pid, $grace ) {
		$n = 0;
		foreach ( WCDE_Batch_Store::get_live_batches( (int) $pid ) as $b ) {
			if ( WCDE_Dates::days_until( $b['date'], $grace ) >= 0 ) { $n += (int) $b['qty']; }
		}
		return $n;
	}

	/**
	 * Units in expired-retained batches (past their sellable window) — used by the customer
	 * stock filter in Unit 5b. Positive-qty batches whose date is beyond the grace window.
	 */
	public static function overdue_amount( $pid, $grace ) {
		$n = 0;
		foreach ( WCDE_Batch_Store::get_live_batches( (int) $pid ) as $b ) {
			if ( WCDE_Dates::days_until( $b['date'], $grace ) < 0 ) { $n += (int) $b['qty']; } // outside sellable window
		}
		return $n;
	}
}