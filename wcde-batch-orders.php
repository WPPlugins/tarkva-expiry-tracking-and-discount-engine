<?php
/**
 * WCDE Batch Orders — order-stock integration for the native batch store.
 *
 * Decrements native batches when WooCommerce reduces order stock, and restocks them on refund,
 * using a per-order-line ledger (wcde_consumption) so:
 *   - multiple partial refunds can't over-restock (qty_restocked is capped per row);
 *   - same-product multi-line orders are tracked independently.
 *
 * Consumption is FIFO — earliest sellable batch first, respecting the expiry grace window.
 * Every hook body is wrapped so it can never fatal checkout. Order-note strings are plain English.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class WCDE_Batch_Orders {

	const REDUCED_FLAG = '_wcde_batches_reduced';

	/** Per-request guard: reduce_order_stock can fire twice in one request in some setups. */
	private static $reduced_this_request = array();

	public function __construct() {
		// Reduce native batches when WC reduces order stock (after stock is committed).
		add_action( 'woocommerce_reduce_order_stock', array( $this, 'on_reduce_order_stock' ), 20, 1 );
		// Restock native batches when a refunded item is restocked by WC.
		add_action( 'woocommerce_restock_refunded_item', array( $this, 'on_restock_refunded_item' ), 20, 5 );

		// Admin order screen: hide WCDE_Sales_Log's raw discount-tagging meta (never meant to be
		// customer- or admin-facing directly — Reports reads it, nobody should have to) and instead
		// show the batch date(s) actually consumed, in the packaging-relevant format below.
		add_filter( 'woocommerce_hidden_order_itemmeta', array( $this, 'hide_internal_meta' ) );
		// woocommerce_after_order_itemmeta only fires from the wp-admin order-items template (the
		// customer-facing order-details template calls wc_display_item_meta() directly, without
		// this action) -- so this is admin-only by construction, not by an extra is_admin() check.
		add_action( 'woocommerce_after_order_itemmeta', array( $this, 'render_batch_admin_line' ), 10, 3 );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'wcde plan', array( $this, 'cli_plan' ) );
		}
	}

	public function hide_internal_meta( $keys ) {
		return array_merge( $keys, array( '_wcde_discount_pct', '_wcde_discount_kind', '_wcde_discount_regular', '_wcde_discount_sale', '_wcde_regular_snapshot' ) );
	}

	/**
	 * The actual batch date(s) consumed for this line item, read from the consumption ledger (the
	 * authoritative historical record — unlike re-deriving the product/variation id from the LIVE
	 * batches table, which can go empty once a batch is fully sold through, making the lookup fail
	 * for an old order). Labeled with whatever best-before/use-by wording is configured in
	 * Products -> Expiry Display, so warehouse/packaging staff see the exact same label they
	 * already know from the product page, not this plugin's internal terminology. Shown for every
	 * expiry-tracked line regardless of whether a discount applied — unlike WCDE_Sales_Log's meta,
	 * which only exists for lines that were actually discounted at checkout.
	 */
	public function render_batch_admin_line( $item_id, $item, $product ) {
		if ( ! $item instanceof WC_Order_Item_Product ) { return; }

		global $wpdb;
		$table = WCDE_Batch_Store::consumption_table();
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT product_id, expiry_date, qty_consumed FROM %i
			 WHERE order_item_id = %d AND expiry_date IS NOT NULL ORDER BY expiry_date ASC',
			$table, (int) $item_id
		), ARRAY_A );
		if ( ! $rows ) { return; }

		$engine = $this->engine();
		if ( ! $engine ) { return; }
		$pid  = (int) $rows[0]['product_id'];
		$type = $engine->get_expiry_type( $pid );
		if ( 'best_before' !== $type && 'use_by' !== $type ) { return; }
		$label = class_exists( 'WCDE_Expiry_Display' ) ? WCDE_Expiry_Display::label_for( $type ) : ( 'use_by' === $type ? __( 'Use by', 'tarkva-expiry-tracking-and-discount-engine' ) : __( 'Best before', 'tarkva-expiry-tracking-and-discount-engine' ) );

		$multi = count( $rows ) > 1; // only clutter with quantities when more than one batch was actually split across
		echo '<div class="wcde-order-item-batch" style="margin-top:4px;font-size:13px;color:#1d2327">';
		foreach ( $rows as $r ) {
			$date = ( new DateTime( $r['expiry_date'] ) )->format( 'd.m.Y' );
			printf( '<strong>%s:</strong> %s%s<br>', esc_html( $label ), esc_html( $date ), $multi ? ' (&times;' . (int) $r['qty_consumed'] . ')' : '' );
		}
		echo '</div>';
	}

	/** WCDE engine (created in the main plugin file). Fetched lazily so load order doesn't matter. */
	private function engine() {
		return isset( $GLOBALS['wcde_engine'] ) ? $GLOBALS['wcde_engine'] : null;
	}

	/* ============================================================
	 * FIFO consumption planner
	 * ============================================================ */

	/**
	 * The id that carries this line item's batches (variation if it has its own, else product).
	 * Batch history counts, not just current rows, so a product whose batches have all sold out or
	 * been removed is still recorded.
	 */
	private function batch_product_id_for_item( $item ) {
		$vid = is_callable( array( $item, 'get_variation_id' ) ) ? (int) $item->get_variation_id() : 0;
		return $this->batch_owner( $vid, (int) $item->get_product_id() );
	}

	private function batch_owner( $vid, $pid ) {
		if ( $vid && WCDE_Batch_Store::has_batch_history( $vid ) ) { return (int) $vid; }
		if ( $pid && WCDE_Batch_Store::has_batch_history( $pid ) ) { return (int) $pid; }
		return 0;
	}

	private function grace_for( $pid, $engine ) {
		$kind = $engine->get_expiry_type( $pid ); // best_before | use_by | null
		if ( ! $kind ) { return array( null, null ); }
		return array( $kind, $engine->grace_for( $kind ) );
	}

	/**
	 * FIFO plan for consuming $qty units: earliest sellable batch first; overflow -> dateless.
	 * @return array<int,array{date:?string,qty:int}>  date null == dateless overflow (no batch to touch)
	 */
	public function plan_consumption( $pid, $qty ) {
		$engine = $this->engine();
		if ( ! $engine ) { return array(); }

		list( $kind, $grace ) = $this->grace_for( $pid, $engine );
		if ( null === $kind ) { return array(); } // not expiry-managed -> don't touch batches

		$remaining = (int) $qty;
		if ( $remaining <= 0 ) { return array(); }

		$plan  = array();
		foreach ( WCDE_Batch_Store::get_live_batches( $pid ) as $b ) {
			if ( WCDE_Dates::days_until( $b['date'], $grace ) < 0 ) { continue; } // outside sellable window -> skip
			$take = min( $remaining, (int) $b['qty'] );
			if ( $take <= 0 ) { continue; }
			$plan[]    = array( 'date' => $b['date'], 'qty' => $take );
			$remaining -= $take;
			if ( $remaining <= 0 ) { break; }
		}
		if ( $remaining > 0 ) {
			$plan[] = array( 'date' => null, 'qty' => $remaining ); // sold beyond known sellable stock
		}
		return $plan;
	}

	/* ============================================================
	 * Reduce (on order stock reduction)
	 * ============================================================ */

	public function on_reduce_order_stock( $order ) {
		if ( ! $order instanceof WC_Order ) { return; }

		$order_id = $order->get_id();
		if ( isset( self::$reduced_this_request[ $order_id ] ) ) { return; }
		if ( 'yes' === $order->get_meta( self::REDUCED_FLAG ) ) { return; }
		self::$reduced_this_request[ $order_id ] = true;

		try {
			$engine = $this->engine();
			if ( ! $engine ) { return; }
			$notes   = array();
			$touched = array();

			foreach ( $order->get_items() as $item_id => $item ) {
				if ( ! $item instanceof WC_Order_Item_Product ) { continue; }
				$pid = $this->batch_product_id_for_item( $item );
				if ( ! $pid ) { continue; }

				// Own filter, not WooCommerce's 'woocommerce_order_item_quantity': WooCommerce fires that
			// one itself while reducing stock, so firing it here too would run every listener's callback
			// twice for a single order line. A site that does filter WooCommerce's should mirror it here,
			// or batch consumption and WooCommerce's stock reduction can use different quantities.
			$qty  = (int) apply_filters( 'wcde_order_item_quantity', $item->get_quantity(), $order, $item );
				$plan = $this->plan_consumption( $pid, $qty );
				if ( ! $plan ) { continue; }
				$touched[ $pid ] = true;

				foreach ( $plan as $p ) {
					if ( null !== $p['date'] ) {
						WCDE_Batch_Store::reduce( $pid, $p['date'], $p['qty'] );
						$notes[] = sprintf( '#%d %s &minus;%d', $pid, $p['date'], $p['qty'] );
					} else {
						$notes[] = sprintf( '#%d (no batch) &minus;%d', $pid, $p['qty'] );
					}
					$this->ledger_insert( (int) $item_id, $pid, $p['date'], (int) $p['qty'] );
				}
			}

			if ( $notes ) {
				$order->add_order_note( 'WCDE reduced expiry batches: ' . implode( ', ', $notes ) );
			}
			$order->update_meta_data( self::REDUCED_FLAG, 'yes' );
			$order->save();

			// WooCommerce's stock hooks fired before the batches changed; re-run batch-driven checks.
			foreach ( array_keys( $touched ) as $pid ) {
				do_action( 'wcde_batches_changed', (int) $pid );
			}
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- diagnostic for a caught exception, emitted only when WP_DEBUG is on.
				error_log( 'WCDE batch reduce failed for order #' . ( isset( $order_id ) ? $order_id : '?' ) . ': ' . $e->getMessage() );
			}
		}
	}

	private function ledger_insert( $order_item_id, $product_id, $date, $qty ) {
		global $wpdb;
		$table = WCDE_Batch_Store::consumption_table();
		if ( null === $date || '' === $date ) {
			$wpdb->query( $wpdb->prepare(
				'INSERT INTO %i (order_item_id, product_id, expiry_date, qty_consumed, qty_restocked)
				 VALUES (%d, %d, NULL, %d, 0)',
				$table, $order_item_id, $product_id, $qty
			) );
		} else {
			$wpdb->query( $wpdb->prepare(
				'INSERT INTO %i (order_item_id, product_id, expiry_date, qty_consumed, qty_restocked)
				 VALUES (%d, %d, %s, %d, 0)',
				$table, $order_item_id, $product_id, $date, $qty
			) );
		}
	}

	/* ============================================================
	 * Restock (on refund)
	 * ============================================================ */

	/**
	 * WC restocked ($new-$old) units of $product from a refund. Put them back into the batches
	 * this product actually consumed, newest-consumed first, capped by the ledger so we never
	 * over-restock across multiple partial refunds. A batch that has since sold out or been
	 * removed is recreated. Units with no batch to return to are not kept: stock is then brought
	 * back in line with the batch total, so a tracked product never holds batchless stock.
	 */
	public function on_restock_refunded_item( $product_id, $old_stock, $new_stock, $order, $product ) {
		$restocked = (int) $new_stock - (int) $old_stock;
		if ( $restocked <= 0 || ! $order instanceof WC_Order ) { return; }

		try {
			global $wpdb;
			$table = WCDE_Batch_Store::consumption_table();

			// Resolve the batch id (variation vs parent) the same way reduce did.
			$own    = $product instanceof WC_Product ? (int) $product->get_id() : (int) $product_id;
			$parent = $product instanceof WC_Product ? (int) $product->get_parent_id() : 0;
			$pid    = $parent ? $this->batch_owner( $own, $parent ) : $this->batch_owner( 0, $own );
			if ( ! $pid || ! WCDE_Expiry_Type::get( $pid ) ) { return; }

			// Ledger rows for this product on this order that still have restock headroom.
			$item_ids = array();
			foreach ( $order->get_items() as $iid => $it ) {
				if ( $it instanceof WC_Order_Item_Product ) { $item_ids[] = (int) $iid; }
			}
			if ( ! $item_ids ) { return; }
			$item_ids = array_map( 'intval', $item_ids );
			$in       = implode( ',', array_fill( 0, count( $item_ids ), '%d' ) );

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in is a generated list of %d placeholders, one per item ID; the IDs themselves are bound below.
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT id, expiry_date, qty_consumed, qty_restocked
				 FROM %i
				 WHERE product_id = %d AND order_item_id IN ({$in})
				   AND expiry_date IS NOT NULL AND qty_restocked < qty_consumed
				 ORDER BY expiry_date DESC",
				array_merge( array( $table, $pid ), $item_ids )
			), ARRAY_A );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

			$remaining = $restocked;
			foreach ( (array) $rows as $r ) {
				if ( $remaining <= 0 ) { break; }
				$headroom = (int) $r['qty_consumed'] - (int) $r['qty_restocked'];
				$take     = min( $remaining, $headroom );
				if ( $take <= 0 ) { continue; }

				WCDE_Batch_Store::add_batch( $pid, $r['expiry_date'], $take );
				$wpdb->query( $wpdb->prepare(
					'UPDATE %i SET qty_restocked = qty_restocked + %d WHERE id = %d',
					$table, $take, (int) $r['id']
				) );
				$remaining -= $take;
			}

			do_action( 'wcde_batches_changed', $pid );
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- diagnostic for a caught exception, emitted only when WP_DEBUG is on.
				error_log( 'WCDE batch restock failed (product #' . (int) $product_id . '): ' . $e->getMessage() );
			}
		}
	}

	/* ============================================================
	 * CLI
	 * ============================================================ */

	/**
	 * Preview the FIFO consumption plan for a product+quantity (no writes).
	 *
	 * ## OPTIONS
	 * <product_id>
	 * : Product (or variation) ID.
	 * <qty>
	 * : Quantity to simulate selling.
	 */
	public function cli_plan( $args ) {
		$pid = (int) $args[0];
		$qty = (int) $args[1];
		$plan = $this->plan_consumption( $pid, $qty );
		if ( ! $plan ) { WP_CLI::warning( "No plan (not expiry-managed, no stock, or qty 0)." ); return; }
		$out = array();
		foreach ( $plan as $p ) { $out[] = array( 'date' => $p['date'] ?? '(no batch)', 'qty' => $p['qty'] ); }
		WP_CLI\Utils\format_items( 'table', $out, array( 'date', 'qty' ) );
	}

}

new WCDE_Batch_Orders();