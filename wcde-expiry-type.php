<?php
/**
 * WCDE Expiry Type — native best-before/use-by classification.
 *
 * The expiry TYPE (best_before | use_by) is stored per-product as meta `_wcde_expiry_type`;
 * grace days are global in the engine settings (bb_grace/ub_grace). Variations inherit their
 * parent product's type.
 *
 * Back-office module: strings are plain English by design.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class WCDE_Expiry_Type {

	const META = '_wcde_expiry_type';


	/**
	 * Best-before / use-by for a product.
	 * @return string|null 'best_before' | 'use_by' | null (not expiry-managed)
	 */
	public static function get( $product_id ) {
		$product_id = (int) $product_id;
		$native = get_post_meta( $product_id, self::META, true );
		if ( 'best_before' === $native || 'use_by' === $native ) {
			return $native;
		}
		// A variation inherits its parent variable product's type.
		$parent = wp_get_post_parent_id( $product_id );
		if ( $parent ) {
			$pnative = get_post_meta( $parent, self::META, true );
			if ( 'best_before' === $pnative || 'use_by' === $pnative ) {
				return $pnative;
			}
		}
		return null;
	}

	/** Persist the type (used by the native admin UI). */
	public static function set( $product_id, $type ) {
		if ( ! in_array( $type, array( 'best_before', 'use_by' ), true ) ) {
			delete_post_meta( (int) $product_id, self::META );
			return;
		}
		update_post_meta( (int) $product_id, self::META, $type );
	}

}

/* ==== CLI ==== */
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	class WCDE_Expiry_Type_CLI {
		/**
		 * Show the resolved expiry type for a product.
		 *
		 * ## OPTIONS
		 * <product_id>
		 * : Product ID.
		 */
		public function show_type( $args ) {
			$pid  = (int) $args[0];
			$type = WCDE_Expiry_Type::get( $pid );
			$meta = get_post_meta( $pid, WCDE_Expiry_Type::META, true );
			WP_CLI::log( sprintf(
				"#%d type: %s  (native meta: %s)",
				$pid, $type ?: 'none', $meta !== '' ? $meta : 'unset'
			) );
		}
	}
	WP_CLI::add_command( 'wcde show_type', array( 'WCDE_Expiry_Type_CLI', 'show_type' ) );
}