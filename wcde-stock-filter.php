<?php
/**
 * WCDE Stock Filter — hide expired-retained stock from customers.
 *
 * WooCommerce _stock stays = total physical (owner sees it); at runtime the expired (overdue)
 * portion is subtracted so customers see and can buy only sellable units. WooCommerce's own
 * add-to-cart validation reads the filtered quantity, so over-buying is blocked with WC's native
 * messages (no custom strings here).
 *
 * TWO filters, gated differently:
 *   - Quantity (show fewer units)  -> customer context only. Owner + feeds see the total count.
 *   - Availability (out of stock)  -> frontend AND feed generation (cron), but NOT wp-admin
 *     screens/CLI. A fully-expired product is unsellable to everyone, so feeds must reflect it.
 *
 * Backend module: no user-facing strings.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class WCDE_Stock_Filter {

	/** Per-request overdue cache to avoid re-querying batches on catalog/feed runs. */
	private static $overdue_cache = array();

	public function __construct() {
		add_filter( 'woocommerce_product_get_stock_quantity', array( $this, 'filter_quantity' ), 20, 2 );
		add_filter( 'woocommerce_product_get_stock_status', array( $this, 'filter_status' ), 20, 2 );
		add_filter( 'the_posts', array( $this, 'warm_batches_for_query' ), 10, 2 );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'wcde stock_debug', array( $this, 'cli_stock_debug' ) );
		}
	}

	/**
	 * Pre-warms the batches-table cache for every product a WP_Query is about to return, right
	 * before overdue() -> WCDE_Batch_Source::overdue_amount() -> get_live_batches() ->
	 * get_batches() would otherwise issue its own uncached query against the custom wcde_batches
	 * table for EACH ONE, individually, as filter_quantity()/filter_status() run for every product
	 * in a shop/category/search/related-products loop -- these two filters are WooCommerce's own
	 * woocommerce_product_get_stock_quantity/get_stock_status getters, called for every product a
	 * storefront template shows, for every shopper.
	 *
	 * Scoped to product-post-type queries only (a cheap, immediate no-op for every other query on
	 * the site, admin or front-end) -- WordPress core's own postmeta cache priming (the OTHER half
	 * of the per-product cost, via WCDE_Expiry_Type::get()'s get_post_meta() call) already happens
	 * automatically as part of a normal WP_Query, so only this plugin's own custom table needs an
	 * explicit warm-up here. Also incidentally benefits the admin products-list column
	 * (WCDE_Batch_Admin::render_column()), which runs the identical unwarmed lookup per row -- one
	 * fix, two beneficiaries, no separate admin-specific change needed.
	 *
	 * Purely a cache-priming step: it can't change which batches any product resolves to, only
	 * remove the redundant queries getting there.
	 */
	public function warm_batches_for_query( $posts, $query ) {
		if ( empty( $posts ) ) { return $posts; }
		$post_type = $query->get( 'post_type' );
		$is_product = ( 'product' === $post_type ) || ( is_array( $post_type ) && in_array( 'product', $post_type, true ) );
		if ( ! $is_product ) { return $posts; }
		$ids = wp_list_pluck( $posts, 'ID' );
		if ( $ids ) { WCDE_Batch_Store::warm_batches( $ids ); }
		return $posts;
	}

	/** Native batch stock is always authoritative in production. */
	public static function active() {
		return true;
	}

	/**
	 * Where the reduced *quantity* is shown to shoppers. Owner screens / CLI / cron see the
	 * total count (feeds don't need the exact sellable number). Overridable.
	 */
	public static function customer_context() {
		$is_customer = true;
		if ( defined( 'WP_CLI' ) && WP_CLI ) { $is_customer = false; }
		elseif ( defined( 'DOING_CRON' ) && DOING_CRON ) { $is_customer = false; }
		elseif ( is_admin() && ! wp_doing_ajax() ) { $is_customer = false; }
		return (bool) apply_filters( 'wcde_customer_stock_context', $is_customer );
	}

	/**
	 * Where *availability* (in/out of stock) should reflect sellability: everywhere a shopper or a
	 * product feed reads it — i.e. frontend, admin-ajax, AND cron/Action Scheduler (feed generation)
	 * — but NOT wp-admin page loads (owner keeps real status) or CLI. Overridable.
	 */
	public static function availability_context() {
		$reflect = true;
		if ( defined( 'WP_CLI' ) && WP_CLI ) { $reflect = false; }
		elseif ( is_admin() && ! wp_doing_ajax() ) { $reflect = false; }
		return (bool) apply_filters( 'wcde_availability_stock_context', $reflect );
	}

	private static function grace_for( $type ) {
		$engine = isset( $GLOBALS['wcde_engine'] ) ? $GLOBALS['wcde_engine'] : null;
		return $engine ? $engine->grace_for( $type ) : 0;
	}

	/** Canonical type, including variation -> parent inheritance (matches pricing/consumption). */
	private static function expiry_type( $pid ) {
		return (string) WCDE_Expiry_Type::get( (int) $pid );
	}

	/** Expired-retained units for a product (cached per request). */
	private static function overdue( $pid ) {
		$pid = (int) $pid;
		if ( isset( self::$overdue_cache[ $pid ] ) ) { return self::$overdue_cache[ $pid ]; }
		$type = self::expiry_type( $pid );
		$n    = $type ? (int) WCDE_Batch_Source::overdue_amount( $pid, self::grace_for( $type ) ) : 0;
		self::$overdue_cache[ $pid ] = $n;
		return $n;
	}

	/** Raw _stock straight from meta (bypasses this filter — no recursion). */
	private static function raw_stock( $pid ) {
		$v = get_post_meta( (int) $pid, '_stock', true );
		return ( '' === $v || null === $v ) ? null : (float) $v;
	}

	/* ============================================================
	 * Filters
	 * ============================================================ */

	/** Units a shopper can actually buy: never more than the sellable batches hold. */
	private static function sellable( $pid, $stock ) {
		$type = self::expiry_type( $pid );
		$batch_sellable = $type ? (float) WCDE_Batch_Source::sellable_amount( (int) $pid, self::grace_for( $type ) ) : 0;
		return max( 0, min( (float) $stock - self::overdue( $pid ), $batch_sellable ) );
	}

	public function filter_quantity( $value, $product ) {
		if ( ! self::active() || ! self::customer_context() ) { return $value; }
		if ( '' === $value || null === $value ) { return $value; } // not managing stock
		if ( $product->is_type( 'variable' ) ) { return $value; }
		$pid = $product->get_id();
		if ( ! self::expiry_type( $pid ) ) { return $value; }

		$sellable = self::sellable( $pid, $value );
		return ( (float) $value === $sellable ) ? $value : $sellable;
	}

	public function filter_status( $status, $product ) {
		if ( ! self::active() || ! self::availability_context() ) { return $status; }
		if ( 'instock' !== $status ) { return $status; } // only ever downgrade to out-of-stock
		if ( $product->is_type( 'variable' ) ) { return $status; }
		$pid = $product->get_id();
		if ( ! self::expiry_type( $pid ) ) { return $status; }

		$raw = self::raw_stock( $pid );
		if ( null === $raw ) { return $status; } // not managing stock -> leave alone
		return ( self::sellable( $pid, $raw ) <= 0 ) ? 'outofstock' : $status;
	}

	/* ============================================================
	 * CLI — validate the math per product in any mode (read-only)
	 * ============================================================ */

	/**
	 * Show raw/overdue/sellable and the stock the customer would see for a product.
	 *
	 * ## OPTIONS
	 * <product_id>
	 * : Product ID.
	 */
	public function cli_stock_debug( $args ) {
		$pid  = (int) $args[0];
		$type = self::expiry_type( $pid );
		$raw  = self::raw_stock( $pid );
		$overdue = $type ? (int) WCDE_Batch_Source::overdue_amount( $pid, self::grace_for( $type ) ) : 0;
		$sellable = ( null === $raw ) ? 'n/a (not managing stock)' : (string) max( 0, $raw - $overdue );
		$feed_status = ( null !== $raw && ( $raw - $overdue ) <= 0 ) ? 'outofstock' : 'instock';

		WP_CLI::log( sprintf( "#%d", $pid ) );
		WP_CLI::log( sprintf( "  expiry type       : %s", $type ?: 'none' ) );
		WP_CLI::log( sprintf( "  raw _stock        : %s", null === $raw ? 'n/a' : (string) $raw ) );
		WP_CLI::log( sprintf( "  overdue (expired) : %d", $overdue ) );
		WP_CLI::log( sprintf( "  customer sees qty : %s", $sellable ) );
		WP_CLI::log( sprintf( "  feed availability : %s", $feed_status ) );
		WP_CLI::log( sprintf( "  active? %s", self::active() ? 'yes' : 'no' ) );
	}
}

new WCDE_Stock_Filter();