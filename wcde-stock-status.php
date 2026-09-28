<?php
/**
 * WCDE Stock Status — persist _stock_status so WooCommerce's "hide out of stock" catalog setting
 * works with expiry stock.
 *
 * When a product's sellable stock (total minus expired) hits zero, its stored _stock_status is set
 * to 'outofstock' so catalog queries hide it; back to 'instock' when a fresh batch arrives. Also
 * resyncs _stock to the batch total so external stock writes self-heal. Runs nightly (engine cron),
 * on every stock change, and on demand via CLI. Backend module: no user strings.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class WCDE_Stock_Status {

	private static $busy = false;

	public function __construct() {
		add_action( 'wcde_cron_reconcile', array( $this, 'sweep_all' ), 20 );
		add_action( 'woocommerce_updated_product_stock', array( $this, 'refresh_id' ), 30 );
		add_action( 'woocommerce_product_set_stock', array( $this, 'refresh_obj' ), 30 );
		add_action( 'wcde_batches_changed', array( $this, 'on_batches_changed' ), 10 );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'wcde sweep_status', array( $this, 'cli_sweep' ) );
		}
	}

	private static function active() {
		return true;
	}
	/** Canonical type, including variation -> parent inheritance (matches pricing/consumption). */
	private static function expiry_type( $pid ) {
		return (string) WCDE_Expiry_Type::get( (int) $pid );
	}
	private static function grace_for( $type ) {
		$engine = isset( $GLOBALS['wcde_engine'] ) ? $GLOBALS['wcde_engine'] : null;
		return $engine ? $engine->grace_for( $type ) : 0;
	}

	/**
	 * Desired status for a product, or null if it shouldn't be touched. A tracked product is only
	 * in stock while it has a sellable batch — a leftover _stock number alone never makes it
	 * purchasable. Variable parents are left to WooCommerce, which derives them from variations.
	 */
	private static function desired_status( $pid ) {
		$type = self::expiry_type( $pid );
		if ( ! $type ) { return null; }                 // untracked -> leave WooCommerce's own status
		$raw = get_post_meta( $pid, '_stock', true );
		if ( '' === $raw || null === $raw ) { return null; } // not managing stock
		if ( 'variable' === WC_Product_Factory::get_product_type( $pid ) ) { return null; }
		$grace    = self::grace_for( $type );
		$sellable = min(
			(float) $raw - (int) WCDE_Batch_Source::overdue_amount( $pid, $grace ),
			(float) WCDE_Batch_Source::sellable_amount( $pid, $grace )
		);
		return ( $sellable <= 0 ) ? 'outofstock' : 'instock';
	}

	/** Enforce _stock = batch total for batch-driven products (heals ATUM/manual drift). */
	public static function resync_stock( $pid ) {
		if ( ! self::active() ) { return; }
		WCDE_Batch_Store::sync_stock( (int) $pid );
	}

	public function on_batches_changed( $pid ) {
		self::resync_stock( $pid );
		self::refresh( $pid );
	}

	/** Persist status via direct meta write (no product save -> no stock-hook recursion). */
	public static function refresh( $pid ) {
		if ( self::$busy || ! self::active() ) { return; }
		$pid     = (int) $pid;
		$desired = self::desired_status( $pid );
		if ( null === $desired ) { return; }
		if ( get_post_meta( $pid, '_stock_status', true ) !== $desired ) {
			self::$busy = true;
			update_post_meta( $pid, '_stock_status', $desired );
			if ( function_exists( 'wc_delete_product_transients' ) ) { wc_delete_product_transients( $pid ); }
			self::$busy = false;
		}
	}

	public function refresh_id( $pid ) { self::refresh( $pid ); }
	public function refresh_obj( $product ) {
		if ( is_object( $product ) ) { self::refresh( $product->get_parent_id() ?: $product->get_id() ); }
	}

	public function sweep_all() {
		// Same WP-Cron reasoning as WCDE_Automation::run_cron() — this fires on its own schedule
		// regardless of WooCommerce's current active state.
		if ( ! self::active() || ! class_exists( 'WooCommerce' ) ) { return; }
		WCDE_Batch_Store::purge_empty_batches();
		$ids = WCDE_Batch_Store::tracked_product_ids();
		if ( $ids ) {
			_prime_post_caches( array_map( 'intval', $ids ), false, true );
			WCDE_Batch_Store::warm_batches( $ids );
		}
		foreach ( (array) $ids as $pid ) { self::resync_stock( (int) $pid ); self::refresh( (int) $pid ); }
	}

	/**
	 * Sweep all batch products' stored stock status now.
	 *
	 * ## OPTIONS
	 * [--dry-run]
	 * : Report only; write nothing.
	 */
	public function cli_sweep( $args, $assoc ) {
		$ids = WCDE_Batch_Store::tracked_product_ids();
		if ( $ids ) {
			_prime_post_caches( array_map( 'intval', $ids ), false, true );
			WCDE_Batch_Store::warm_batches( $ids );
		}
		$dry = isset( $assoc['dry-run'] );
		$in = 0; $oos = 0; $changed = 0;
		foreach ( (array) $ids as $pid ) {
			$pid     = (int) $pid;
			$desired = self::desired_status( $pid );
			if ( null === $desired ) { continue; }
			if ( 'outofstock' === $desired ) { $oos++; } else { $in++; }
			if ( get_post_meta( $pid, '_stock_status', true ) !== $desired ) {
				$changed++;
				if ( ! $dry ) {
					update_post_meta( $pid, '_stock_status', $desired );
					if ( function_exists( 'wc_delete_product_transients' ) ) { wc_delete_product_transients( $pid ); }
				}
			}
		}
		WP_CLI::log( sprintf( '%s — %d in-stock, %d out-of-stock, %d changed.', $dry ? 'DRY RUN' : 'SWEPT', $in, $oos, $changed ) );
	}
}

new WCDE_Stock_Status();