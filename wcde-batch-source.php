<?php
/**
 * WCDE Batch Source — batch-data helpers for the pricing engine (product lists + overdue amounts).
 *
 * Backend module: no user-facing strings.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class WCDE_Batch_Source {

	/**
	 * Product IDs that have native batches (optionally filtered by category slug).
	 */
	public static function native_product_ids( $cat, $limit ) {
		global $wpdb;
		$limit = max( 1, (int) $limit );
		$bt    = WCDE_Batch_Store::batches_table();

		if ( $cat ) {
			return $wpdb->get_col( $wpdb->prepare(
				"SELECT DISTINCT b.product_id
				   FROM %i b
				   JOIN {$wpdb->term_relationships} tr ON tr.object_id = b.product_id
				   JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_cat'
				   JOIN {$wpdb->terms} t ON t.term_id = tt.term_id AND t.slug = %s
				  LIMIT %d",
				$bt, $cat, $limit
			) );
		}
		return $wpdb->get_col( $wpdb->prepare(
			'SELECT DISTINCT product_id FROM %i LIMIT %d',
			$bt, $limit
		) );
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