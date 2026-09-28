<?php
/**
 * WCDE Sales Log — tags each order line item that received a WCDE-managed discount, at the
 * moment of purchase, unconditionally (free tier, no license required).
 *
 * This is a data-collection concern, not a reporting one: it costs almost nothing (a few bytes of
 * order-item meta) and means Reports (a Pro feature) already has history the moment a license is
 * activated, rather than starting from zero. Reads the same product meta the core free engine
 * already writes (_wcde_managed / _wcde_plan), so the tag is accurate whether or not Pro is
 * active at the time of sale (2-tier-only discount if free, velocity/unlimited-tier if Pro).
 *
 * The Pro add-on's Reports module reads these same meta keys for aggregation; it does not tag
 * anything itself.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class WCDE_Sales_Log {

	public function __construct() {
		add_filter( 'woocommerce_checkout_create_order_line_item', array( $this, 'tag_line_item' ), 20, 4 );
	}

	/**
	 * Snapshot the discount actually applied to this line at the moment of purchase, so later
	 * price/discount changes never retroactively alter historical reporting. Skips the Pro
	 * cart-split "full price" line, if present (that one was never discounted).
	 */
	public function tag_line_item( $item, $cart_item_key, $values, $order ) {
		if ( ! empty( $values['wcde_full'] ) ) { return; } // full-price split line (Pro cart-split): not discounted
		$pid = (int) ( $values['product_id'] ?? 0 );
		if ( ! $pid ) { return; }
		$vid = (int) ( $values['variation_id'] ?? 0 );

		$product = wc_get_product( $vid ?: $pid );

		// Per-unit regular ("list") price at time of purchase, tagged for EVERY line regardless of
		// whether the engine managed it -- the only reliable source of "list price" for a
		// sale-price-based discount, since WooCommerce's own order-item subtotal/total fields only
		// capture cart-level COUPON discounts, not a product's own regular-vs-sale-price gap. Needed
		// by Pro's Reporting to compute an accurate discount %/margin for a merchant's own
		// manually-discounted stock, not just this engine's.
		if ( $product ) {
			$regular = (float) $product->get_regular_price();
			if ( $regular > 0 ) { $item->add_meta_data( '_wcde_regular_snapshot', $regular, true ); }
		}

		// Discounts are priced per variation when a variation carries its own batches.
		if ( $vid && 'yes' === get_post_meta( $vid, '_wcde_managed', true ) ) { $pid = $vid; }
		if ( 'yes' !== get_post_meta( $pid, '_wcde_managed', true ) ) { return; }

		$plan = json_decode( (string) get_post_meta( $pid, '_wcde_plan', true ), true );
		if ( ! is_array( $plan ) || empty( $plan['pct'] ) ) { return; }

		$item->add_meta_data( '_wcde_discount_pct', (int) $plan['pct'], true );
		$item->add_meta_data( '_wcde_discount_kind', (string) ( $plan['kind'] ?? '' ), true );
		// _wcde_discount_regular/_wcde_discount_sale kept for back-compat/possible future per-order
		// display -- Pro's Reporting now reads the universal _wcde_regular_snapshot above instead
		// (same value for a managed line; this lets both buckets share one code path).
		if ( $product ) {
			$item->add_meta_data( '_wcde_discount_regular', (float) $product->get_regular_price(), true );
			$item->add_meta_data( '_wcde_discount_sale', (float) $product->get_sale_price(), true );
		}
	}
}
