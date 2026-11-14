<?php
/**
 * WCDE Reports Basic — free-tier reporting: a single "Revenue & comparison" report combining
 * real free-tier metrics (units sold with/without a managed discount, expiry sell-through vs.
 * waste) with a single Pro-gated section at the bottom for the deeper revenue figures. No license
 * required for any of this file's own output — Pro only supplies the values for that one section,
 * via the 'wcde_reporting_premium_values' filter, and the underlying numbers for Pro-only rows are
 * only ever computed by Pro's own code — never computed here and merely hidden — so nothing
 * sensitive is present in the page even when not licensed.
 *
 * Rendered from the Dashboard's Reporting section (WCDE_Admin_UI::render_reporting_section()).
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class WCDE_Reports_Basic {

	const RANGE_META_KEY = 'wcde_reports_range'; // Overview's own remembered range
	// Rankings' own, tracked independently -- Overview and Rankings each remember their OWN last-
	// chosen date range, so picking "Last 30 days" on one page never changes what greets the admin
	// on the other next time they open it.
	const RANKINGS_RANGE_META_KEY = 'wcde_rankings_range';
	const RANK_SORT_META_KEY = 'wcde_rankings_sort';
	const RANK_DIR_META_KEY  = 'wcde_rankings_dir';

	// Guards the PERSISTENCE of any GET-driven reporting preference below (remembered date range,
	// remembered Rankings sort). Reading a range/sort out of the URL to render one report is a plain
	// read with no state change, but writing the admin's stored preference from a GET parameter is a
	// state change, and therefore needs both a nonce and a capability check -- otherwise a crafted
	// link could silently rewrite another admin's saved preferences.
	const PREFS_NONCE_ACTION = 'wcde_reporting_prefs';
	const PREFS_NONCE_NAME   = 'wcde_prefs_nonce';

	/** The nonce field every reporting link/form below carries, as query args to merge into a URL. */
	private static function prefs_nonce_arg() {
		return array( self::PREFS_NONCE_NAME => wp_create_nonce( self::PREFS_NONCE_ACTION ) );
	}

	/**
	 * Whether this request is allowed to WRITE a reporting preference to user meta. Requires both a
	 * valid nonce and the same capability that gates this admin page itself -- a nonce alone proves
	 * the request came from this plugin's own UI, not that this user may change anything.
	 *
	 * A request WITHOUT a valid nonce still renders normally using whatever range/sort the URL asks
	 * for; it simply doesn't persist that choice. This keeps a bookmarked or hand-edited report URL
	 * working exactly as before instead of failing outright.
	 */
	private static function can_persist_prefs() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { return false; }
		$nonce = isset( $_GET[ self::PREFS_NONCE_NAME ] )
			? sanitize_text_field( wp_unslash( $_GET[ self::PREFS_NONCE_NAME ] ) )
			: '';
		return '' !== $nonce && false !== wp_verify_nonce( $nonce, self::PREFS_NONCE_ACTION );
	}

	/**
	 * Which date range to show: an explicit, valid preset in the URL is used and remembered (per
	 * admin user) for next time; no/invalid param falls back to the remembered choice, defaulting
	 * to 7 days. A custom range is used for this request only and is never remembered — only the
	 * preset buttons persist, since a one-off custom range isn't necessarily what should greet the
	 * admin again on their next visit.
	 *
	 * $context selects WHICH remembered preference this call reads/writes -- 'overview' (default,
	 * RANGE_META_KEY) or 'rankings' (RANKINGS_RANGE_META_KEY) -- so the two pages' own choices never
	 * bleed into each other. Each caller passes its own context explicitly rather than this method
	 * trying to infer it from the URL, since the "no GET param, use what's remembered" fallback path
	 * has no reliable subtab signal to sniff in the first place.
	 */
	public static function requested_range( $context = 'overview' ) {
		$meta_key = ( 'rankings' === $context ) ? self::RANKINGS_RANGE_META_KEY : self::RANGE_META_KEY;
		$days_map = array( '7' => 7, '30' => 30, '90' => 90, 'all' => 0 );
		// Read-only use of these params (deciding which period to render) needs no nonce -- it
		// changes nothing. The WRITE further down is what can_persist_prefs() gates.
		$range    = isset( $_GET['range'] ) ? sanitize_key( wp_unslash( $_GET['range'] ) ) : '';

		if ( 'custom' === $range ) {
			$from_in = sanitize_text_field( wp_unslash( $_GET['from'] ?? '' ) );
			$to_in   = sanitize_text_field( wp_unslash( $_GET['to'] ?? '' ) );
			$from_ts = $from_in ? strtotime( $from_in . ' 00:00:00' ) : false;
			$to_ts   = $to_in ? strtotime( $to_in . ' 23:59:59' ) : false;
			if ( $from_ts && $to_ts && $from_ts <= $to_ts ) {
				return array( 'range' => 'custom', 'from' => $from_ts, 'to' => $to_ts, 'from_in' => $from_in, 'to_in' => $to_in );
			}
		}

		$uid = get_current_user_id();
		if ( isset( $days_map[ $range ] ) ) {
			if ( $uid && self::can_persist_prefs() ) { update_user_meta( $uid, $meta_key, $range ); }
		} else {
			$remembered = $uid ? get_user_meta( $uid, $meta_key, true ) : '';
			$range      = isset( $days_map[ $remembered ] ) ? $remembered : '7';
		}

		$days = $days_map[ $range ];
		$to   = time();
		$from = $days > 0 ? ( $to - $days * DAY_IN_SECONDS ) : 0;
		return array( 'range' => (string) $range, 'from' => $from, 'to' => $to, 'from_in' => '', 'to_in' => '' );
	}

	/**
	 * "All time" (this class's own convention: $from <= 0, "no lower bound") still showed 0 for
	 * every order-derived figure after switching to an open-ended range string ("...TO") — an
	 * empty side isn't handled any better by wc_get_orders()'s date-range parser than the bare "0"
	 * was. The actually-safe fix: don't build a range string at all when there's no real lower
	 * bound. "All time" means no date filter, full stop, so this returns an array to merge into
	 * the query args — empty (no 'date_created' key at all, so wc_get_orders() applies no date
	 * filtering whatsoever) when $from isn't a real bound, or the normal range when it is.
	 */
	public static function date_created_query_arg( $from, $to ) {
		return $from > 0 ? array( 'date_created' => $from . '...' . $to ) : array();
	}

	/**
	 * Everything derivable from one full-catalog scan of orders in range: per-tier hit counts,
	 * units sold with a managed discount vs. without one, and — separately from all of that —
	 * units sold of any CURRENTLY expiry-tracked product regardless of discount status
	 * ('expiry_sold', see the note on that accumulator below). Order count and the units-weighted
	 * average discount percentage are Pro-only — computed independently in
	 * WCDEA_Reports::premium_summary() from the exact same per-line criteria (a genuinely separate
	 * scan, not this method's own data relabeled), and read from $premium in render(), same as
	 * every other Pro-only row.
	 */
	public static function free_summary( $from, $to ) {
		$engine = isset( $GLOBALS['wcde_engine'] ) ? $GLOBALS['wcde_engine'] : null;

		$orders = wc_get_orders( array_merge( array(
			'status'       => array( 'completed', 'processing' ),
			'limit'        => 2000,
			'return'       => 'objects',
			'type'         => 'shop_order',
		), self::date_created_query_arg( $from, $to ) ) );

		// Prime the post+postmeta cache for every distinct product/variation ID appearing across
		// every order line BEFORE the main loop below ever calls get_expiry_type() on one --
		// without this, each product's FIRST get_post_meta() lookup inside that loop is its own
		// uncached query (and, for a variation with no type of its own, up to two more for the
		// parent-fallback lookup in WCDE_Expiry_Type::get()) -- same N+1 shape already avoided for
		// Rankings (build_ranking_rows()), just triggered by distinct products-sold-in-range here
		// instead of total tracked-product count. Overview and Rankings both render on the SAME page
		// load (client-side-toggled tabs, not separate requests -- see
		// WCDE_Admin_UI::render_reporting_section()), so this compounds with that other fix. No
		// extra query to build this list -- the orders/items are already loaded in memory at this
		// point. Purely a cache-priming step: it can't change which type any product resolves to,
		// only remove the redundant queries getting there.
		if ( $engine ) {
			$seen_pids = array();
			foreach ( $orders as $order ) {
				foreach ( $order->get_items() as $item ) {
					if ( $item instanceof WC_Order_Item_Product ) {
						$pid = $item->get_variation_id() ?: $item->get_product_id();
						if ( $pid ) { $seen_pids[ $pid ] = true; }
					}
				}
			}
			if ( $seen_pids ) { _prime_post_caches( array_keys( $seen_pids ), false, true ); }
		}

		$tiers = array(); $units = 0; $total_units = 0;
		$expiry_sold = 0; $expiry_sold_covered = 0; $expiry_type_cache = array();
		$since = WCDE_Batch_Store::tracking_since();
		foreach ( $orders as $order ) {
			$created  = $order->get_date_created();
			$order_ts = $created ? $created->getTimestamp() : 0;
			foreach ( $order->get_items() as $item ) {
				$qty = (int) $item->get_quantity();
				$total_units += $qty;

				// 'Sold before expiry': deliberately NOT limited to this plugin's own batch-
				// consumption ledger, which only has history from whenever batch tracking was
				// first installed. Any unit of a product CURRENTLY configured as expiry-tracked
				// counts here the moment it sells, in this same order-scan pass — no separate
				// query, no dependency on ledger/batch-table history at all. If it sold, and the
				// product is expiry-tracked, it necessarily sold before its sellable deadline
				// (stock past that deadline is hidden from purchase — see WCDE_Stock_Filter,
				// which itself gates on the same grace-adjusted deadline, not the printed date).
				//
				// 'expiry_sold_covered' counts the same units but only from orders dated on/after
				// tracking_since() — the window where WASTE data also exists. The sell-through
				// ratio must be built from this covered figure, never the full-history one, or a
				// period reaching back before waste logging existed silently inflates it (sales
				// visible, waste invisible). The displayed "Sold before expiry" row still shows
				// the full-history figure — a pure sales count is honest on its own.
				if ( $engine && $qty > 0 && $item instanceof WC_Order_Item_Product ) {
					$pid = $item->get_variation_id() ?: $item->get_product_id();
					if ( $pid ) {
						if ( ! array_key_exists( $pid, $expiry_type_cache ) ) { $expiry_type_cache[ $pid ] = $engine->get_expiry_type( $pid ); }
						if ( $expiry_type_cache[ $pid ] ) {
							$expiry_sold += $qty;
							if ( $order_ts >= $since ) { $expiry_sold_covered += $qty; }
						}
					}
				}

				$pct = $item->get_meta( '_wcde_discount_pct' );
				if ( '' === $pct || null === $pct ) { continue; }
				$pct = (int) $pct;
				if ( $qty <= 0 ) { continue; }
				if ( ! isset( $tiers[ $pct ] ) ) { $tiers[ $pct ] = array( 'units' => 0, 'lines' => 0 ); }
				$tiers[ $pct ]['units'] += $qty;
				$tiers[ $pct ]['lines']++;
				$units += $qty;
			}
		}
		ksort( $tiers );

		return array(
			'tiers'               => $tiers,
			'units'               => $units,
			'other_units'         => max( 0, $total_units - $units ),
			'expiry_sold'         => $expiry_sold,
			'expiry_sold_covered' => $expiry_sold_covered,
		);
	}

	/**
	 * Units unsold from batches whose expiry date falls within the selected period (capped at
	 * today — a batch expiring in the future hasn't wasted anything yet). Reads the permanent
	 * wcde_waste_log FIRST (a snapshot taken the moment each batch was confirmed past its sellable
	 * window — see WCDE_Batch_Store::log_expired_waste(), run from the periodic cron sweep), so
	 * this figure survives a store owner later deleting or emptying old expired batch rows during
	 * routine housekeeping — a real, expected admin action, not an edge case. Falls back to the
	 * LIVE batches table only for anything not yet logged (recently expired, cron hasn't swept it
	 * yet) — deduplicated so nothing is double-counted. Note: the waste log only has history from
	 * whenever this feature shipped and the cron has actually run since — it cannot recover waste
	 * from before that, the same limitation "Sold before expiry" deliberately does NOT share
	 * (that one reads live order history directly, which goes back as far as the store itself).
	 *
	 * A row — from EITHER the permanent log or the live-batches fallback — only ever counts toward
	 * the requested period if its own grace-adjusted sellable deadline (printed expiry_date + that
	 * expiry type's configured grace, see WCDE_Dates::shift_date()) falls inside [$from,$to], never
	 * by matching the raw printed expiry_date against the period directly. Grace can push a batch's
	 * real deadline to either side of its printed date (positive for best-before, e.g. extra shelf
	 * life; negative for use-by, e.g. pulled early) — a printed date alone can land well outside the
	 * requested period while the real deadline falls inside it, or vice versa. The SQL queries below
	 * still filter by the printed date first, but widened by the largest configured grace in either
	 * direction, so they can't exclude a row the precise per-row check below still needs to see —
	 * that widening keeps the query index-backed (see the expiry_date KEY on both tables) rather
	 * than an unbounded scan, which matters once wcde_waste_log has years of permanent history.
	 */
	public static function waste_in_period( $from, $to ) {
		global $wpdb;
		$engine = isset( $GLOBALS['wcde_engine'] ) ? $GLOBALS['wcde_engine'] : null;
		$bt = WCDE_Batch_Store::batches_table();
		$wt = WCDE_Batch_Store::waste_log_table();
		$from_date = gmdate( 'Y-m-d', $from );
		$to_date   = gmdate( 'Y-m-d', min( $to, time() ) );

		if ( ! $engine ) {
			// No engine available to resolve grace -- fall back to a raw printed-date match rather
			// than fataling; matches this function's own pre-grace-aware behavior.
			$logged = $wpdb->get_results( $wpdb->prepare(
				'SELECT qty_wasted FROM %i WHERE expiry_date BETWEEN %s AND %s',
				$wt, $from_date, $to_date
			), ARRAY_A );
			$wasted = 0;
			foreach ( (array) $logged as $r ) { $wasted += max( 0, (int) $r['qty_wasted'] ); }
			return $wasted;
		}

		$grace_min  = min( (int) $engine->grace_for( 'best_before' ), (int) $engine->grace_for( 'use_by' ) );
		$grace_max  = max( (int) $engine->grace_for( 'best_before' ), (int) $engine->grace_for( 'use_by' ) );
		$widen_from = WCDE_Dates::shift_date( $from_date, -$grace_max );
		$widen_to   = WCDE_Dates::shift_date( $to_date, -$grace_min );

		$logged = $wpdb->get_results( $wpdb->prepare(
			'SELECT product_id, expiry_date, qty_wasted FROM %i WHERE expiry_date BETWEEN %s AND %s',
			$wt, $widen_from, $widen_to
		), ARRAY_A );

		$seen = array();
		$wasted = 0;
		foreach ( (array) $logged as $r ) {
			$seen[ $r['product_id'] . ':' . $r['expiry_date'] ] = true; // row identity is always keyed on the printed date, matching wcde_waste_log's own UNIQUE KEY
			$type     = $engine->get_expiry_type( (int) $r['product_id'] );
			$deadline = WCDE_Dates::shift_date( $r['expiry_date'], $type ? $engine->grace_for( $type ) : 0 );
			if ( $deadline < $from_date || $deadline > $to_date ) { continue; } // real deadline isn't in this period
			$wasted += max( 0, (int) $r['qty_wasted'] );
		}

		$live = $wpdb->get_results( $wpdb->prepare(
			'SELECT product_id, expiry_date, qty FROM %i WHERE qty > 0 AND expiry_date BETWEEN %s AND %s',
			$bt, $widen_from, $widen_to
		), ARRAY_A );
		foreach ( (array) $live as $r ) {
			$key = $r['product_id'] . ':' . $r['expiry_date'];
			if ( isset( $seen[ $key ] ) ) { continue; } // already counted from the permanent log
			$type = $engine->get_expiry_type( (int) $r['product_id'] );
			if ( ! $type ) { continue; } // no longer expiry-tracked -- log_expired_waste() wouldn't log this either
			$deadline = WCDE_Dates::shift_date( $r['expiry_date'], $engine->grace_for( $type ) );
			if ( $deadline < $from_date || $deadline > $to_date ) { continue; } // real deadline isn't in this period (also covers "not past yet", since $to_date is capped at today)
			$wasted += max( 0, (int) $r['qty'] );
		}

		return $wasted;
	}

	/**
	 * Grouped variant of waste_in_period() — same permanent-log-first, live-table-fallback,
	 * deduplicated logic, just keyed by product_id instead of summed to one store-wide total. Used
	 * by the Rankings table (render_rankings_section()) to compare products against each other; the
	 * original waste_in_period() is left untouched since the Overview pane still needs its single
	 * store-wide figure.
	 *
	 * Aggregates waste_events_in_period()'s own ungrouped (product, expiry date, qty) rows down to
	 * one total per product, so the scheduled email's "Expired" section (which needs the individual
	 * expiry DATE per product, not just a period total) can share the identical
	 * permanent-log-first/live-fallback/dedup logic instead of a second, separately-maintained copy
	 * of the same two queries.
	 */
	public static function waste_by_product_in_period( $from, $to ) {
		$wasted = array();
		foreach ( self::waste_events_in_period( $from, $to ) as $event ) {
			$pid = $event['product_id'];
			$wasted[ $pid ] = ( $wasted[ $pid ] ?? 0 ) + $event['qty'];
		}
		return $wasted;
	}

	/**
	 * Ungrouped waste events — one entry per (product, expiry date) pair that had at least one unit
	 * go unsold in the period, each with its own quantity. The permanent wcde_waste_log is checked
	 * first; a live wcde_batches row for a (product, date) pair already found there is skipped, so
	 * an expired-but-not-yet-swept batch and its later-logged permanent record are never counted
	 * twice — same dedup rule waste_by_product_in_period() (now built on top of this) always used.
	 *
	 * Same grace-adjusted-deadline requirement on both branches as waste_in_period() — see that
	 * method's own docblock for why a raw printed-date match alone isn't enough for either the SQL
	 * pre-filter or the final in-period decision. The returned 'expiry_date' stays the raw PRINTED
	 * date (a row's real identity, matching wcde_waste_log's own UNIQUE KEY) — only the decision of
	 * whether a row belongs in this period uses the computed real deadline.
	 *
	 * @return array<int, array{product_id:int, expiry_date:string, qty:int}>
	 */
	public static function waste_events_in_period( $from, $to ) {
		global $wpdb;
		$engine = isset( $GLOBALS['wcde_engine'] ) ? $GLOBALS['wcde_engine'] : null;
		$bt = WCDE_Batch_Store::batches_table();
		$wt = WCDE_Batch_Store::waste_log_table();
		$from_date = gmdate( 'Y-m-d', $from );
		$to_date   = gmdate( 'Y-m-d', min( $to, time() ) );

		if ( ! $engine ) {
			// No engine available to resolve grace -- fall back to a raw printed-date match rather
			// than fataling; matches this function's own pre-grace-aware behavior.
			$logged = $wpdb->get_results( $wpdb->prepare(
				'SELECT product_id, expiry_date, qty_wasted FROM %i WHERE expiry_date BETWEEN %s AND %s',
				$wt, $from_date, $to_date
			), ARRAY_A );
			$events = array();
			foreach ( (array) $logged as $r ) {
				$qty = max( 0, (int) $r['qty_wasted'] );
				if ( $qty > 0 ) { $events[] = array( 'product_id' => (int) $r['product_id'], 'expiry_date' => $r['expiry_date'], 'qty' => $qty ); }
			}
			return $events;
		}

		$grace_min  = min( (int) $engine->grace_for( 'best_before' ), (int) $engine->grace_for( 'use_by' ) );
		$grace_max  = max( (int) $engine->grace_for( 'best_before' ), (int) $engine->grace_for( 'use_by' ) );
		$widen_from = WCDE_Dates::shift_date( $from_date, -$grace_max );
		$widen_to   = WCDE_Dates::shift_date( $to_date, -$grace_min );

		$logged = $wpdb->get_results( $wpdb->prepare(
			'SELECT product_id, expiry_date, qty_wasted FROM %i WHERE expiry_date BETWEEN %s AND %s',
			$wt, $widen_from, $widen_to
		), ARRAY_A );

		$seen = array();
		$events = array();
		foreach ( (array) $logged as $r ) {
			$pid = (int) $r['product_id'];
			$seen[ $pid . ':' . $r['expiry_date'] ] = true; // row identity is always keyed on the printed date, matching wcde_waste_log's own UNIQUE KEY
			$type     = $engine->get_expiry_type( $pid );
			$deadline = WCDE_Dates::shift_date( $r['expiry_date'], $type ? $engine->grace_for( $type ) : 0 );
			if ( $deadline < $from_date || $deadline > $to_date ) { continue; } // real deadline isn't in this period
			$qty = max( 0, (int) $r['qty_wasted'] );
			if ( $qty > 0 ) { $events[] = array( 'product_id' => $pid, 'expiry_date' => $r['expiry_date'], 'qty' => $qty ); }
		}

		$live = $wpdb->get_results( $wpdb->prepare(
			'SELECT product_id, expiry_date, qty FROM %i WHERE qty > 0 AND expiry_date BETWEEN %s AND %s',
			$bt, $widen_from, $widen_to
		), ARRAY_A );
		foreach ( (array) $live as $r ) {
			$pid = (int) $r['product_id'];
			$key = $pid . ':' . $r['expiry_date'];
			if ( isset( $seen[ $key ] ) ) { continue; } // already counted from the permanent log
			$type = $engine->get_expiry_type( $pid );
			if ( ! $type ) { continue; } // no longer expiry-tracked -- log_expired_waste() wouldn't log this either
			$deadline = WCDE_Dates::shift_date( $r['expiry_date'], $engine->grace_for( $type ) );
			if ( $deadline < $from_date || $deadline > $to_date ) { continue; } // real deadline isn't in this period (also covers "not past yet", since $to_date is capped at today)
			$qty = max( 0, (int) $r['qty'] );
			if ( $qty > 0 ) { $events[] = array( 'product_id' => $pid, 'expiry_date' => $r['expiry_date'], 'qty' => $qty ); }
		}

		return $events;
	}

	/**
	 * Bulk per-product units-sold for an arbitrary [$from,$to] range, reading the same
	 * wc_order_product_lookup table WCDE_Engine::units_sold()/warm_units_sold() already read for
	 * the discount engine's own rolling-window velocity feature — just grouped by product over the
	 * Reporting page's arbitrary date range instead of a fixed "last N days" window, and returned as
	 * a plain product_id => qty map rather than going through that class's own per-window cache
	 * (this range is one-off/page-specific, not the repeated fixed-window lookup that cache exists
	 * for). Chunked the same way warm_units_sold() is, so no single query is unbounded.
	 */
	public static function sold_by_product_in_period( array $product_ids, $from, $to ) {
		$ids = array_values( array_unique( array_map( 'intval', $product_ids ) ) );
		if ( ! $ids ) { return array(); }

		global $wpdb;
		$from_dt = gmdate( 'Y-m-d H:i:s', max( 0, (int) $from ) );
		$to_dt   = gmdate( 'Y-m-d H:i:s', (int) $to );

		$sold = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in is a generated list of %d placeholders, one per ID; the IDs themselves are bound below.
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT product_id, COALESCE(SUM(product_qty),0) AS sold FROM {$wpdb->prefix}wc_order_product_lookup
				 WHERE product_id IN ({$in}) AND date_created BETWEEN %s AND %s
				 GROUP BY product_id",
				array_merge( $chunk, array( $from_dt, $to_dt ) )
			), ARRAY_A );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			foreach ( (array) $rows as $r ) { $sold[ (int) $r['product_id'] ] = (int) $r['sold']; }
		}
		return $sold;
	}

	/**
	 * Days to this product's sellable deadline (soonest live batch, shifted by its type's grace),
	 * or null if it has no expiry type configured or no live batch — deliberately independent of
	 * WCDE_Engine::compute_plan(), which returns null for an excluded/out-of-stock/no-batch product
	 * and so can't answer "how many days left" for every row Rankings needs to show (including ones
	 * with no current discount). Built entirely from already-public methods
	 * (WCDE_Engine::get_expiry_type()/grace_for(), WCDE_Batch_Store::front_batch(),
	 * WCDE_Dates::days_until()) — no change to any of those files.
	 */
	private static function days_to_deadline( $engine, $pid ) {
		$kind = $engine ? $engine->get_expiry_type( $pid ) : null;
		if ( ! $kind ) { return null; }
		$grace = $engine->grace_for( $kind );
		$front = WCDE_Batch_Store::front_batch( $pid, $grace );
		if ( ! $front ) { return null; }
		return WCDE_Dates::days_until( $front['date'], $grace );
	}

	/** One-line coverage note, shown only when the selected period reaches further back than waste
	 *  tracking existed on this site (WCDE_Batch_Store::tracking_since()) — explains why the
	 *  waste-derived ratios don't cover the whole selected period. Shared by Overview and Rankings. */
	private static function coverage_note( $from ) {
		$since = WCDE_Batch_Store::tracking_since();
		if ( $since <= 0 || $from >= $since ) { return; }
		// Explicit about WHICH figures this affects, after real confusion: a raw "Unsold at expiry"
		// count for the full selected period sitting next to a "Sell-through rate" silently computed
		// from a narrower covered window looked contradictory (e.g. 100% sell-through next to "4
		// unsold"). Rankings has no per-column tooltip mechanism to explain this per-cell (unlike the
		// Overview table's own row()/ratio_scope_tooltip()), so this shared note carries the "why"
		// for both places instead.
		printf(
			'<p class="description" style="margin:2px 0 10px">%s</p>',
			sprintf(
				/* translators: %s: date expiry tracking began on this store */
				esc_html__( 'Waste-rate and sell-through figures are based on data from %s onward, when expiry tracking began on this store.', 'tarkva-expiry-tracking-and-discount-engine' ),
				esc_html( date_i18n( get_option( 'date_format' ), $since ) )
			)
		);
	}

	/**
	 * Extends a ratio's own tooltip with its ACTUAL scope, whenever that's narrower than the
	 * selected period — direct fix for a real, reported confusion: "Sell-through rate: 100%" sitting
	 * right next to "Unsold at expiry: 4 units" looked contradictory, because the ratio is silently
	 * computed from a covered SUB-window while the raw counts next to it cover the FULL requested
	 * period (see coverage_note()'s own reasoning for why the ratio can't just use the full period).
	 * Rather than changing what the number means, this makes its real scope visible on hover instead
	 * of leaving it an unstated assumption — same "extra detail belongs in a tooltip, not the primary
	 * text" convention already used for the Actions tab's velocity_note(). Returns $base_tip
	 * unchanged when the period is already fully covered (nothing extra to explain).
	 */
	private static function ratio_scope_tooltip( $base_tip, $from, $sold_for_ratio, $wasted_for_ratio ) {
		$since = WCDE_Batch_Store::tracking_since();
		if ( $since <= 0 || $from >= $since ) { return $base_tip; }
		// Not esc_html()'d here -- this plain string is passed to row(), which already runs the
		// combined tooltip through esc_attr() once when building the title="" attribute. Escaping it
		// twice would garble punctuation (e.g. the apostrophe below) in the rendered tooltip.
		return $base_tip . sprintf(
			/* translators: 1: date, 2: units sold in that window, 3: units wasted in that window */
			__( ' Based only on %1$s onward (%2$d sold, %3$d wasted in that window) — the rest of the selected period predates tracking coverage and isn\'t counted here.', 'tarkva-expiry-tracking-and-discount-engine' ),
			date_i18n( get_option( 'date_format' ), $since ), (int) $sold_for_ratio, (int) $wasted_for_ratio
		);
	}

	/** Plain-number/percent/currency formatting for a Rankings cell; null renders as an em-dash
	 *  rather than 0 or a PHP notice, since "no sales/waste in period" is a real, common state.
	 *
	 *  All three branches use number_format_i18n(), so separators follow the store's own locale.
	 *  Display only -- the CSV and Excel writers pass raw unformatted values, so an export can never
	 *  be affected by the separator style. */
	private static function format_metric_value( $val, $format ) {
		if ( null === $val || '' === $val ) { return '&mdash;'; }
		switch ( $format ) {
			case 'percent':  return number_format_i18n( (float) $val, 1 ) . '%';
			case 'currency': return number_format_i18n( (float) $val, 2 );
			default:         return is_numeric( $val ) ? number_format_i18n( $val ) : esc_html( $val );
		}
	}

	/**
	 * Prints one Rankings row's <tr> — column-level Pro-data locking only (a column whose own
	 * 'pro' flag is set and no license is active renders that one cell as a locked teaser, since
	 * Pro is the only thing that ever computes that column's value in the first place). Every row
	 * is always rendered; there is no row-count limit of any kind.
	 */
	public static function ranking_row_html( $row, $columns, $pro ) {
		$html = '<tr><td>' . (int) $row['pid'] . '</td>';
		foreach ( $columns as $key => $col ) {
			$is_pro = ! empty( $col['pro'] );
			$locked = $is_pro && ! $pro;
			$tint = $is_pro ? ' class="wcde-pro-cell' . ( $locked ? ' wcde-locked' : '' ) . '"' : '';
			$val = ( 'name' === $key ) ? esc_html( $row['name'] ) : self::format_metric_value( $locked ? null : ( $row[ $key ] ?? null ), $col['format'] );
			$html .= '<td' . $tint . '>' . $val . '</td>';
		}
		echo wp_kses( $html . '</tr>', wcde_table_allowed_html() );
	}

	/** Writes one Rankings row to an open CSV file handle — raw values, not the HTML-formatted
	 *  display strings, same convention as export_csv()'s own header/totals rows. */
	public static function write_ranking_csv_row( $fh, $row, $columns ) {
		$line = array( $row['pid'] );
		foreach ( $columns as $key => $col ) {
			$val = $row[ $key ] ?? null;
			$line[] = ( null === $val ) ? '' : $val;
		}
		fputcsv( $fh, $line );
	}

	/**
	 * Computes the Rankings table's columns + rows for a given period — shared by
	 * render_rankings_section() (HTML) and export_csv() (the Rankings tab's own CSV button), so the
	 * two can never drift out of sync: any metric added here automatically appears in both. See the
	 * class docblock's "MAINTENANCE RULE" note — any future reporting metric should follow the same
	 * shared-computation shape rather than being wired into the table and the export separately.
	 *
	 * Two extension points, designed so a future, more powerful analytics plugin can extend this
	 * table without forking any rendering/export code:
	 *   'wcde_ranking_product_ids' — filter; which products appear. Defaults to
	 *      WCDE_Batch_Store::tracked_product_ids() (this plugin's own expiry-tracked scope) so a
	 *      broader future plugin can widen it to the whole catalog by hooking this alone.
	 *   'wcde_ranking_metrics'     — filter; array of extra column defs, each
	 *      ['key','label','format' ('number'|'percent'|'currency'),'get' => callable($pid,$from,$to)].
	 *
	 * 'revenue'/'margin_pct' are declared as BUILT-IN columns here directly (not solely through the
	 * filter above) — same "free owns the row/column shape, Pro only fills the value" pattern the
	 * Overview table already uses for its own Pro rows. This is what lets a free (unlicensed) store
	 * still see these two columns as a locked teaser (real values null, rendered "—", tinted, one
	 * PRO badge) rather than the columns not existing at all. A licensed WCDEA_Rankings supplies the
	 * real per-product 'get' callables for these exact two keys via 'wcde_ranking_metrics'; a
	 * genuinely new column from Pro or a future plugin (any key other than these two) is added to
	 * $columns automatically instead. Excluded entirely (not just locked) from export_csv() when
	 * unlicensed — see that method — since a CSV export isn't a marketing surface the way the
	 * on-screen teaser is.
	 */
	public static function build_ranking_rows( $from, $to, $filters = array() ) {
		$engine = isset( $GLOBALS['wcde_engine'] ) ? $GLOBALS['wcde_engine'] : null;
		$pro = wcde_is_pro();

		$product_ids = apply_filters( 'wcde_ranking_product_ids', WCDE_Batch_Store::tracked_product_ids() );
		$product_ids = array_values( array_unique( array_map( 'intval', (array) $product_ids ) ) );

		// Prime caches ONCE for the whole set before the per-product loop below ever runs --
		// without this, WCDE_Batch_Store::total_qty()/get_batches() (via days_to_deadline()) and
		// wc_get_product() each cost their own individual, uncached query PER PRODUCT (confirmed
		// by reading both: total_qty() only reads the shared per-request batches cache if
		// something already warmed it, and doesn't populate it itself on a miss). That's roughly
		// two extra queries per tracked product -- on a real 344-product store, ~700 avoidable
		// round-trips on every Rankings load, and it only gets worse for a larger catalog. Same
		// exact pattern already proven elsewhere in this codebase for the same reason
		// (WCDE_Engine::warm_for_bulk(), used by the discount engine's own bulk reconcile pass) --
		// not a new mechanism, just applying the existing one here too. Purely a cache-priming
		// step: it can't change any value this method computes, only remove redundant queries.
		if ( $product_ids ) {
			_prime_post_caches( $product_ids, false, true ); // WordPress core: primes the post + postmeta cache
			WCDE_Batch_Store::warm_batches( $product_ids );
		}
		// After the cache priming above, so the per-product category and stock checks read warm caches.
		$product_ids = self::filter_ranking_products( $product_ids, $filters );

		$wasted_by_pid = self::waste_by_product_in_period( $from, $to );
		$sold_by_pid   = self::sold_by_product_in_period( $product_ids, $from, $to );

		// Waste-derived RATIOS (waste rate, sell-through) must compare sales and waste over the
		// same window -- and waste data only exists from tracking_since() onward (the sales side
		// reads the store's entire order history; the waste side can't see anything discarded
		// before this plugin was logging). When the requested period reaches further back than
		// coverage, ratios use a second, clamped sold count AND a second, clamped waste count; the
		// displayed "Units sold"/"Units wasted" columns deliberately keep the full-period figures
		// (pure counts are honest on their own). Both sides of a ratio must share the same window --
		// clamping only one side (e.g. sold) while leaving the other at the full requested period
		// would still compare two different windows in one fraction. Skipped entirely (no second
		// query, either side) when the period is already fully covered.
		$since   = WCDE_Batch_Store::tracking_since();
		$clamped = ( $since > 0 && $from < $since );
		$sold_covered_by_pid   = $clamped ? self::sold_by_product_in_period( $product_ids, $since, $to ) : $sold_by_pid;
		$wasted_covered_by_pid = $clamped ? self::waste_by_product_in_period( $since, $to ) : $wasted_by_pid;

		// Shared by 'waste_rate'/'sell_through' below: the totals-row aggregate for a RATE must be
		// computed from the SUM of both sides of the ratio (wasted, sold), divided once -- never
		// from averaging each row's own already-computed percentage. Averaging percentages counts a
		// handful of high-volume, steeply-discounted rows equally against a low-volume one,
		// regardless of how much of the real total either actually represents. Reads the exact
		// covered-window figures already stashed on each row (see '_wasted_covered'/'_sold_covered'
		// above) so this always matches whatever product set actually made it into $rows.
		$rate_total = function ( $rows, $numerator_key ) {
			$w = array_sum( array_column( $rows, '_wasted_covered' ) );
			$s = array_sum( array_column( $rows, '_sold_covered' ) );
			$t = $w + $s;
			if ( $t <= 0 ) { return null; }
			return round( ( 'wasted' === $numerator_key ? $w : $s ) / $t * 100, 1 );
		};

		$columns = array(
			// 'summable' is explicit per-column, not inferred from 'format' -- a plain count
			// (stock/wasted/sold) or currency total (revenue) can be meaningfully summed across
			// products by plain addition. A RATE (waste_rate/sell_through/margin_pct) instead
			// supplies its own 'total' closure (sum-then-divide, never average-of-percentages -- see
			// $rate_total above); 'total_is_average' marks these so the totals row can visibly
			// label them as an aggregate rate, not a sum. A per-product date-distance (days_left)
			// gets a plain arithmetic mean of whatever rows have a real value -- not a ratio, so the
			// averaging-percentages pitfall doesn't apply to it at all. Any column with neither
			// 'summable' nor 'total' renders as an em-dash in the totals row, same as before.
			'name'         => array( 'label' => __( 'Product', 'tarkva-expiry-tracking-and-discount-engine' ),          'format' => 'text' ),
			'stock'        => array( 'label' => __( 'Stock', 'tarkva-expiry-tracking-and-discount-engine' ),             'format' => 'number', 'summable' => true ),
			'days_left'    => array( 'label' => __( 'Days to deadline', 'tarkva-expiry-tracking-and-discount-engine' ),  'format' => 'number', 'total_is_average' => true, 'total' => function ( $rows ) {
				$vals = array_filter( array_column( $rows, 'days_left' ), function ( $v ) { return null !== $v; } );
				return $vals ? round( array_sum( $vals ) / count( $vals ), 1 ) : null;
			} ),
			'wasted'       => array( 'label' => __( 'Units wasted', 'tarkva-expiry-tracking-and-discount-engine' ),      'format' => 'number', 'summable' => true ),
			'waste_rate'   => array( 'label' => __( 'Waste rate', 'tarkva-expiry-tracking-and-discount-engine' ),        'format' => 'percent', 'total_is_average' => true, 'total' => function ( $rows ) use ( $rate_total ) { return $rate_total( $rows, 'wasted' ); } ),
			'sold'         => array( 'label' => __( 'Units sold', 'tarkva-expiry-tracking-and-discount-engine' ),        'format' => 'number', 'summable' => true ),
			'sell_through' => array( 'label' => __( 'Sell-through rate', 'tarkva-expiry-tracking-and-discount-engine' ), 'format' => 'percent', 'total_is_average' => true, 'total' => function ( $rows ) use ( $rate_total ) { return $rate_total( $rows, 'sold' ); } ),
			'revenue'      => array( 'label' => __( 'Revenue', 'tarkva-expiry-tracking-and-discount-engine' ),           'format' => 'currency', 'pro' => true, 'summable' => true ),
			'margin_pct'   => array( 'label' => __( 'Profit margin', 'tarkva-expiry-tracking-and-discount-engine' ),     'format' => 'percent',  'pro' => true, 'total_is_average' => true ),
		);

		$extra_metrics = apply_filters( 'wcde_ranking_metrics', array(), $from, $to );
		$getters = array();
		foreach ( $extra_metrics as $m ) {
			if ( empty( $m['key'] ) || empty( $m['get'] ) || ! is_callable( $m['get'] ) ) { continue; }
			if ( ! isset( $columns[ $m['key'] ] ) ) {
				$columns[ $m['key'] ] = array( 'label' => $m['label'] ?? $m['key'], 'format' => $m['format'] ?? 'number' );
			}
			// A metric already declared as a built-in column (e.g. 'margin_pct') keeps its own
			// label/format/pro flag -- only a supplied 'total' closure (the correctly-computed,
			// sum-then-divide aggregate; see $rate_total's own comment above for why this can never
			// be an average of each row's own percentage) is merged in here, since the built-in
			// column definition above has no access to Pro's own revenue/cost data.
			if ( ! empty( $m['total'] ) && is_callable( $m['total'] ) ) {
				$columns[ $m['key'] ]['total'] = $m['total'];
			}
			$getters[ $m['key'] ] = $m['get'];
		}

		$rows = array();
		foreach ( $product_ids as $pid ) {
			$product = wc_get_product( $pid );
			if ( ! $product ) { continue; }

			$sold           = (int) ( $sold_by_pid[ $pid ] ?? 0 );
			$sold_covered   = (int) ( $sold_covered_by_pid[ $pid ] ?? 0 );
			$wasted         = (int) ( $wasted_by_pid[ $pid ] ?? 0 );
			$wasted_covered = (int) ( $wasted_covered_by_pid[ $pid ] ?? 0 );
			$total          = $sold_covered + $wasted_covered; // ratio basis: covered window, BOTH sides

			$row = array(
				'pid'          => $pid,
				'name'         => html_entity_decode( wp_strip_all_tags( $product->get_name() ), ENT_QUOTES, 'UTF-8' ),
				'stock'        => WCDE_Batch_Store::total_qty( $pid ),
				'days_left'    => self::days_to_deadline( $engine, $pid ),
				'wasted'       => $wasted,
				'waste_rate'   => $total > 0 ? round( $wasted_covered / $total * 100, 1 ) : null,
				'sold'         => $sold,
				'sell_through' => $total > 0 ? round( $sold_covered / $total * 100, 1 ) : null,
				// Internal only -- not a real column, never rendered/exported directly (both
				// ranking_row_html() and export_csv() only ever read keys present in $columns).
				// Kept per-row so the totals row below can re-derive waste_rate/sell_through from
				// the SAME covered-window sums actually behind these exact rows, rather than
				// re-querying wasted_covered_by_pid/sold_covered_by_pid over a possibly different
				// product set.
				'_wasted_covered' => $wasted_covered,
				'_sold_covered'   => $sold_covered,
			);
			foreach ( $getters as $key => $getter ) {
				$row[ $key ] = call_user_func( $getter, $pid, $from, $to );
			}
			$rows[] = $row;
		}

		// Totals row: computed from the FULL product set above, before any top-10 capping/masking a
		// caller might apply for display -- a store owner benefits from the real period aggregate
		// regardless of how many individual rows happen to be visible.
		// A column with a 'total' closure (a rate -- see $rate_total's own comment above) uses that;
		// a column marked 'summable' gets a plain sum; anything else is null, rendered as an
		// em-dash by format_metric_value() same as any other missing value, rather than a
		// fabricated/misleading number (e.g. summing product IDs would make no sense at all).
		$totals = array();
		foreach ( $columns as $key => $col ) {
			if ( ! empty( $col['total'] ) && is_callable( $col['total'] ) ) {
				$totals[ $key ] = call_user_func( $col['total'], $rows );
				continue;
			}
			if ( empty( $col['summable'] ) ) { $totals[ $key ] = null; continue; }
			$sum = 0;
			foreach ( $rows as $row ) { $sum += (float) ( $row[ $key ] ?? 0 ); }
			$totals[ $key ] = $sum;
		}

		return array( 'columns' => $columns, 'rows' => $rows, 'pro' => $pro, 'totals' => $totals );
	}

	/**
	 * Sorts build_ranking_rows()'s own $rows by one of its own column keys — shared by
	 * render_rankings_section() and the scheduled email's Rankings section, so both use the exact
	 * same comparator rather than each maintaining its own (build_ranking_rows() itself never sorts;
	 * this is the one place that does). $sort falling outside $rows' own keys, or $rows being empty,
	 * is handled by the caller — this assumes a valid, already-checked $sort.
	 */
	public static function sort_ranking_rows( array $rows, $sort, $dir = 'desc' ) {
		usort( $rows, function ( $a, $b ) use ( $sort, $dir ) {
			$av = $a[ $sort ] ?? null; $bv = $b[ $sort ] ?? null;
			if ( 'name' === $sort ) { $cmp = strcasecmp( (string) $av, (string) $bv ); }
			else { $cmp = ( $av ?? -INF ) <=> ( $bv ?? -INF ); }
			return 'asc' === $dir ? $cmp : -$cmp;
		} );
		return $rows;
	}

	/**
	 * One "view" of build_ranking_rows()'s own $rows -- sorted by $sort_key/$dir and capped at
	 * $limit -- shared by the scheduled email's own Rankings sections
	 * (WCDE_Email_Summary::ranking_lines()) and the Pro Excel export's matching sheets
	 * (WCDEA_Excel_Export), so neither can show a different top-N for what's meant to be the same
	 * view of the same period.
	 *
	 * Rows where $sort_key itself is null are EXCLUDED, not sorted to one end -- e.g. a fully
	 * sold-out product has no live batch, so days_to_deadline() returns null; that product isn't
	 * "expiring soonest," it has nothing left to expire, so it has no place in a "soonest to
	 * expire" view at all. This matters because sort_ranking_rows() treats a null value as -INF,
	 * which would otherwise put such a product FIRST in an ascending sort.
	 *
	 * @return array{rows:array[], total:int} 'total' is the post-exclusion count, BEFORE capping,
	 *   so a caller can report "+N more" honestly rather than just the visible row count.
	 */
	public static function top_ranking_rows( array $rows, $sort_key, $dir, $limit ) {
		$with_value = array_values( array_filter( $rows, function ( $row ) use ( $sort_key ) {
			return null !== ( $row[ $sort_key ] ?? null );
		} ) );
		$sorted = self::sort_ranking_rows( $with_value, $sort_key, $dir );
		return array( 'rows' => array_slice( $sorted, 0, $limit ), 'total' => count( $sorted ) );
	}

	/**
	 * Renders the Rankings table (HTML) — computation lives in build_ranking_rows(), shared with
	 * export_csv(). Sorting is server-rendered via GET params (rank_sort/rank_dir), same convention
	 * as the date-range preset buttons elsewhere on this page — no new client-side sort mechanism.
	 * The search box + scrollable container past 15 rows reuses the exact
	 * '.wcde-managed-search'/data-target JS already wired up by
	 * WCDE_Admin_UI::render_managed_discounts() elsewhere on this same page load (that script's
	 * querySelectorAll runs after this table is already in the DOM) — no new JS is written here.
	 */
	/**
	 * Resolves the CURRENT admin's Rankings sort column + direction: an explicit, valid
	 * rank_sort/rank_dir GET param is used and saved as the new remembered default (same
	 * per-admin-user convention as requested_range()'s date-preset memory); otherwise the last
	 * saved choice is used, falling back to 'sell_through'/'desc' if nothing was ever saved.
	 * Applies to free and Pro alike -- sorting itself was never license-gated.
	 *
	 * Shared by render_rankings_section() (on-screen table) and export_csv() /
	 * WCDEA_Excel_Export::export_rankings_excel() (downloads), so a downloaded file is always
	 * sorted the same way the admin was just looking at the table on screen, not a fixed order
	 * independent of it.
	 *
	 * @param array $columns build_ranking_rows()'s own $columns (keys are the valid sort targets).
	 * @return array{0:string,1:string} [sort_key, dir]
	 */
	public static function resolved_rank_sort( array $columns ) {
		$sort_keys = array_keys( $columns );
		$uid = get_current_user_id();
		// Read-only use (which column to sort this one table by) needs no nonce -- it changes
		// nothing. Persisting the choice below is the state change can_persist_prefs() gates.
		$get_sort = isset( $_GET['rank_sort'] ) ? sanitize_key( wp_unslash( $_GET['rank_sort'] ) ) : '';
		$get_dir  = isset( $_GET['rank_dir'] ) ? sanitize_key( wp_unslash( $_GET['rank_dir'] ) ) : '';

		if ( in_array( $get_sort, $sort_keys, true ) ) {
			$sort = $get_sort;
			$default_dir = ( 'name' === $sort ) ? 'asc' : 'desc';
			$dir = in_array( $get_dir, array( 'asc', 'desc' ), true ) ? $get_dir : $default_dir;
			if ( $uid && self::can_persist_prefs() ) {
				update_user_meta( $uid, self::RANK_SORT_META_KEY, $sort );
				update_user_meta( $uid, self::RANK_DIR_META_KEY, $dir );
			}
		} else {
			$remembered_sort = $uid ? get_user_meta( $uid, self::RANK_SORT_META_KEY, true ) : '';
			$sort = in_array( $remembered_sort, $sort_keys, true ) ? $remembered_sort : 'sell_through';
			$default_dir = ( 'name' === $sort ) ? 'asc' : 'desc';
			$remembered_dir = $uid ? get_user_meta( $uid, self::RANK_DIR_META_KEY, true ) : '';
			$dir = in_array( $remembered_dir, array( 'asc', 'desc' ), true ) ? $remembered_dir : $default_dir;
		}
		return array( $sort, $dir );
	}

	/**
	 * The From/To values for the Custom date form: the custom range itself, or, for a preset, that
	 * preset's own dates, so opening Custom starts from the period on screen.
	 *
	 * @return array{0:string,1:string}
	 */
	private static function custom_range_values( $r ) {
		if ( 'custom' === $r['range'] ) {
			return array( (string) $r['from_in'], (string) $r['to_in'] );
		}
		return array( $r['from'] > 0 ? wp_date( 'Y-m-d', $r['from'] ) : '', wp_date( 'Y-m-d', $r['to'] ? $r['to'] : time() ) );
	}

	/** The "Custom" segment. Without JavaScript it is a plain link; with it, it shows the date form. */
	private static function custom_segment( $url, $r ) {
		$custom = 'custom' === $r['range'];
		printf(
			'<a href="%1$s" class="%2$s" data-wcde-custom aria-expanded="%3$s">%4$s</a>',
			esc_url( $url ),
			esc_attr( 'wcde-segment' . ( $custom ? ' is-active' : '' ) ),
			esc_attr( $custom ? 'true' : 'false' ),
			esc_html__( 'Custom', 'tarkva-expiry-tracking-and-discount-engine' )
		);
	}

	/** Opens the Custom date form: hidden until "Custom" is clicked, unless a custom range is on screen. */
	private static function custom_form_open( $r ) {
		printf(
			'<form method="get" action="%1$s" class="wcde-range"%2$s>',
			esc_url( admin_url( 'edit.php' ) ),
			esc_attr( 'custom' === $r['range'] ? '' : ' hidden' )
		);
	}

	private static function custom_form_fields( $from, $to ) {
		printf(
			'<label><span class="screen-reader-text">%1$s</span><input type="date" name="from" value="%2$s" max="%3$s" required></label><span class="wcde-range-dash">&ndash;</span><label><span class="screen-reader-text">%4$s</span><input type="date" name="to" value="%5$s" max="%3$s" required></label><button type="submit" class="button button-primary">%6$s</button>',
			esc_html__( 'From', 'tarkva-expiry-tracking-and-discount-engine' ),
			esc_attr( $from ),
			esc_attr( wp_date( 'Y-m-d' ) ),
			esc_html__( 'To', 'tarkva-expiry-tracking-and-discount-engine' ),
			esc_attr( $to ),
			esc_html__( 'Apply', 'tarkva-expiry-tracking-and-discount-engine' )
		);
	}

	/**
	 * The Rankings category / stock filter of the current request, from GET (the on-screen table) or
	 * POST (the export buttons, which repeat it as hidden fields). Read-only: it chooses what one
	 * request shows and is never stored, so it needs no nonce.
	 *
	 * @param string $source 'get' or 'post'.
	 * @return array{cat:int,stock:string}
	 */
	public static function ranking_filters_from_request( $source = 'get' ) {
		// phpcs:disable WordPress.Security.NonceVerification -- read-only view filter, never stored.
		$in    = 'post' === $source ? $_POST : $_GET;
		$cat   = isset( $in['rank_cat'] ) ? absint( wp_unslash( $in['rank_cat'] ) ) : 0;
		$stock = isset( $in['rank_stock'] ) ? sanitize_key( wp_unslash( $in['rank_stock'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification
		return array(
			'cat'   => $cat,
			'stock' => in_array( $stock, array( 'instock', 'outofstock' ), true ) ? $stock : '',
		);
	}

	/**
	 * Narrows the Rankings product IDs to one product category (its subcategories included) and/or
	 * a stock state. A variation is matched by its parent product's categories, because WooCommerce
	 * assigns categories to the parent only.
	 */
	private static function filter_ranking_products( array $product_ids, $filters ) {
		$cat   = (int) ( $filters['cat'] ?? 0 );
		$stock = (string) ( $filters['stock'] ?? '' );
		if ( ! $cat && '' === $stock ) { return $product_ids; }

		$cat_ids = array();
		if ( $cat ) {
			$children = get_term_children( $cat, 'product_cat' );
			$cat_ids  = array_merge( array( $cat ), is_wp_error( $children ) ? array() : array_map( 'intval', $children ) );
		}
		$kept = array();
		foreach ( $product_ids as $pid ) {
			$product = wc_get_product( $pid );
			if ( ! $product ) { continue; }
			if ( $cat_ids ) {
				$owner = $product->is_type( 'variation' ) ? $product->get_parent_id() : $pid;
				if ( ! array_intersect( $cat_ids, array_map( 'intval', wc_get_product_term_ids( $owner, 'product_cat' ) ) ) ) { continue; }
			}
			if ( '' !== $stock && ( 'instock' === $stock ) !== $product->is_in_stock() ) { continue; }
			$kept[] = $pid;
		}
		return $kept;
	}

	public static function render_rankings_section() {
		$r = self::requested_range( 'rankings' );
		$filters = self::ranking_filters_from_request();
		$data = self::build_ranking_rows( $r['from'], $r['to'], $filters );
		$columns = $data['columns'];
		$rows    = $data['rows'];
		$pro     = $data['pro'];
		$totals  = $data['totals'];

		list( $sort, $dir ) = self::resolved_rank_sort( $columns );
		$rows = self::sort_ranking_rows( $rows, $sort, $dir );

		echo '<h3 class="wcde-subhead">' . esc_html__( 'Rankings', 'tarkva-expiry-tracking-and-discount-engine' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'Compare expiry-tracked products against each other for the period below — click a column to sort.', 'tarkva-expiry-tracking-and-discount-engine' ) . '</p>';

		$base_url = admin_url( 'edit.php?post_type=product&page=wcde' );
		// The category / stock filter rides along on every date-preset and sort link.
		$filter_args = array_filter( array( 'rank_cat' => $filters['cat'], 'rank_stock' => $filters['stock'] ) );
		$range_args  = array( 'tab' => 'dashboard', 'subtab' => 'rankings' ) + $filter_args;
		echo '<div class="wcde-toolbar"><div class="wcde-segments">';
		foreach ( array( '7' => __( 'Last 7 days', 'tarkva-expiry-tracking-and-discount-engine' ), '30' => __( 'Last 30 days', 'tarkva-expiry-tracking-and-discount-engine' ), '90' => __( 'Last 90 days', 'tarkva-expiry-tracking-and-discount-engine' ), 'all' => __( 'All time', 'tarkva-expiry-tracking-and-discount-engine' ) ) as $val => $lbl ) {
			$url = add_query_arg( $range_args + array( 'range' => $val ) + self::prefs_nonce_arg(), $base_url );
			printf( '<a href="%s" class="%s">%s</a>', esc_url( $url ), esc_attr( 'wcde-segment' . ( (string) $val === $r['range'] ? ' is-active' : '' ) ), esc_html( $lbl ) );
		}
		list( $custom_from, $custom_to ) = self::custom_range_values( $r );
		self::custom_segment( add_query_arg( $range_args + array( 'range' => 'custom', 'from' => $custom_from, 'to' => $custom_to ) + self::prefs_nonce_arg(), $base_url ), $r );
		echo '</div>';
		self::custom_form_open( $r );
		echo '<input type="hidden" name="post_type" value="product"><input type="hidden" name="page" value="wcde"><input type="hidden" name="tab" value="dashboard"><input type="hidden" name="subtab" value="rankings"><input type="hidden" name="range" value="custom">';
		foreach ( $filter_args as $k => $v ) { printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $k ), esc_attr( $v ) ); }
		// A custom range is never persisted (see requested_range()), but the form still carries the
		// nonce so a submitted custom range arrives through the same verified path as every other
		// reporting link rather than looking like an unverified request.
		printf( '<input type="hidden" name="%s" value="%s">', esc_attr( self::PREFS_NONCE_NAME ), esc_attr( wp_create_nonce( self::PREFS_NONCE_ACTION ) ) );
		self::custom_form_fields( $custom_from, $custom_to );
		echo '</form></div>';
		self::coverage_note( $r['from'] );

		// Search (instant, in the browser), then the category / stock filter (reloads the table, so the
		// Total row and both exports cover exactly the filtered products).
		echo '<div class="wcde-toolbar">';
		printf( '<input type="search" class="regular-text wcde-managed-search" data-target="wcde-rankings-table" placeholder="%s">', esc_attr__( 'Search by product name or ID…', 'tarkva-expiry-tracking-and-discount-engine' ) );
		echo '<form method="get" action="' . esc_url( admin_url( 'edit.php' ) ) . '" class="wcde-range-form">';
		echo '<input type="hidden" name="post_type" value="product"><input type="hidden" name="page" value="wcde"><input type="hidden" name="tab" value="dashboard"><input type="hidden" name="subtab" value="rankings">';
		printf( '<input type="hidden" name="range" value="%s">', esc_attr( $r['range'] ) );
		if ( 'custom' === $r['range'] ) {
			printf( '<input type="hidden" name="from" value="%s"><input type="hidden" name="to" value="%s">', esc_attr( $r['from_in'] ), esc_attr( $r['to_in'] ) );
		}
		wp_dropdown_categories( array(
			'taxonomy'        => 'product_cat',
			'name'            => 'rank_cat',
			'id'              => 'wcde-rank-cat',
			'selected'        => $filters['cat'],
			'show_option_all' => __( 'All categories', 'tarkva-expiry-tracking-and-discount-engine' ),
			'hierarchical'    => true,
			'orderby'         => 'name',
			'value_field'     => 'term_id',
		) );
		echo '<select name="rank_stock" aria-label="' . esc_attr__( 'Stock status', 'tarkva-expiry-tracking-and-discount-engine' ) . '">';
		foreach ( array( '' => __( 'Any stock status', 'tarkva-expiry-tracking-and-discount-engine' ), 'instock' => __( 'In stock', 'tarkva-expiry-tracking-and-discount-engine' ), 'outofstock' => __( 'Out of stock', 'tarkva-expiry-tracking-and-discount-engine' ) ) as $val => $lbl ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $val ), selected( $filters['stock'], $val, false ), esc_html( $lbl ) );
		}
		echo '</select>';
		echo '<button class="button">' . esc_html__( 'Filter', 'tarkva-expiry-tracking-and-discount-engine' ) . '</button>';
		if ( $filter_args ) {
			printf( '<a class="button-link" href="%s">%s</a>', esc_url( add_query_arg( array( 'tab' => 'dashboard', 'subtab' => 'rankings', 'range' => $r['range'] ), $base_url ) ), esc_html__( 'Clear filters', 'tarkva-expiry-tracking-and-discount-engine' ) );
		}
		echo '</form></div>';

		if ( ! $rows ) {
			echo '<p>' . ( $filter_args
				? esc_html__( 'No products match these filters.', 'tarkva-expiry-tracking-and-discount-engine' )
				: esc_html__( 'No expiry-tracked products yet.', 'tarkva-expiry-tracking-and-discount-engine' ) ) . '</p>';
			return;
		}
		printf( '<div id="wcde-rankings-table" style="%s">', esc_attr( count( $rows ) > 15 ? 'max-height:480px;overflow-y:auto;display:block' : '' ) );
		// position:sticky on each <th> (not the <thead>/<tr> -- unreliable cross-browser there),
		// with an explicit opaque background so scrolled rows don't show through underneath it.
		echo '<table class="wp-list-table widefat striped"><thead><tr><th class="wcde-rank-head">' . esc_html__( 'ID', 'tarkva-expiry-tracking-and-discount-engine' ) . '</th>';
		$badge_shown = false;
		foreach ( $columns as $key => $col ) {
			$is_pro = ! empty( $col['pro'] );
			$tint = 'wcde-rank-head' . ( $is_pro ? ' wcde-pro-cell' : '' );
			// Exactly one PRO badge for the whole teaser, on the first Pro column encountered —
			// same "one badge, not one per row/column" convention as the Overview table's own
			// pro_divider_row(), not a badge repeated on every locked column. Only while
			// unlicensed -- once actually licensed these columns are real data, not a teaser, so
			// the badge has nothing left to advertise.
			$badge = ( $is_pro && ! $badge_shown && ! $pro ) ? WCDE_Pro::badge() : '';
			if ( $is_pro ) { $badge_shown = true; }

			$next_dir = ( $sort === $key ) ? ( 'desc' === $dir ? 'asc' : 'desc' ) : ( 'name' === $key ? 'asc' : 'desc' );
			$url = add_query_arg( $range_args + array( 'range' => $r['range'], 'rank_sort' => $key, 'rank_dir' => $next_dir ) + self::prefs_nonce_arg(), $base_url );
			$arrow = ( $sort === $key ) ? ( 'desc' === $dir ? ' &#9660;' : ' &#9650;' ) : '';
			echo wp_kses(
				sprintf( '<th class="%s"><a href="%s" style="text-decoration:none">%s%s</a>%s</th>', esc_attr( $tint ), esc_url( $url ), esc_html( $col['label'] ), $arrow, $badge ),
				wcde_table_allowed_html()
			);
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			self::ranking_row_html( $row, $columns, $pro );
		}
		// Totals row -- the real period total across every product. A Pro-only column's total is
		// still masked when unlicensed, same as every individual cell in that column, so nothing
		// leaks via the total that wasn't already visible per-row. Sticky to the bottom of the
		// scrolling container (same per-cell
		// sticky technique as the header's own position:sticky;top:0 -- unreliable on <tr> itself
		// across browsers), but only when the table actually scrolls (count($rows) > 15, matching
		// the wrapper div's own overflow-y:auto condition above) -- sticking to the bottom of an
		// unbounded page for a short table would pin this row over whatever renders below the
		// table instead.
		$totals_class = 'wcde-rank-total' . ( count( $rows ) > 15 ? ' wcde-sticky-bottom' : '' );
		printf(
			'<tr style="font-weight:600"><td class="%s">%s</td>',
			esc_attr( $totals_class ),
			esc_html__( 'Total', 'tarkva-expiry-tracking-and-discount-engine' )
		);
		foreach ( $columns as $key => $col ) {
			$is_pro = ! empty( $col['pro'] );
			$locked = $is_pro && ! $pro;
			$val = self::format_metric_value( $locked ? null : ( $totals[ $key ] ?? null ), $col['format'] );
			// 'total_is_average' columns show a correctly-computed aggregate rate (see
			// build_ranking_rows()'s own $rate_total), not a sum -- prefixed here, at the render
			// site only, so the same format_metric_value() output used for ordinary per-row cells
			// is never mistaken for a literal total.
			if ( ! $locked && ! empty( $col['total_is_average'] ) && '&mdash;' !== $val ) {
				/* translators: %s: the formatted average value, e.g. "26.7%" */
				$val = sprintf( esc_html__( 'avg. %s', 'tarkva-expiry-tracking-and-discount-engine' ), $val );
			}
			echo wp_kses(
				'<td class="' . esc_attr( $totals_class ) . '">' . $val . '</td>',
				wcde_table_allowed_html()
			);
		}
		echo '</tr>';
		echo '</tbody></table></div>';

		echo '<div style="display:flex;align-items:center;gap:10px;margin-top:12px;flex-wrap:wrap">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0">';
		wp_nonce_field( 'wcde_reports_export' );
		echo '<input type="hidden" name="action" value="wcde_reports_export">';
		printf( '<input type="hidden" name="from" value="%d"><input type="hidden" name="to" value="%d">', (int) $r['from'], (int) $r['to'] );
		foreach ( $filter_args as $k => $v ) { printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $k ), esc_attr( $v ) ); }
		echo '<button class="button">' . esc_html__( 'Download CSV', 'tarkva-expiry-tracking-and-discount-engine' ) . '</button></form>';
		echo '<span class="description" style="margin:0">' . esc_html__( 'Exports this table for the period and filters above.', 'tarkva-expiry-tracking-and-discount-engine' ) . '</span>';
		// EXTENSION POINT (Pro): renders its own "Download Excel" button here when licensed
		// (WCDEA_Excel_Export) -- same split as the Overview tab's own history export buttons.
		// Unlicensed sees a teaser button instead, since nothing would otherwise hook this action.
		if ( $pro ) {
			do_action( 'wcde_reporting_rankings_export_buttons', $r );
		} else {
			echo wp_kses( sprintf(
				/* translators: %s: "Get Pro" badge markup */
				__( '<a class="button" href="%1$s" target="_blank" rel="noopener">Download Excel %2$s</a>', 'tarkva-expiry-tracking-and-discount-engine' ),
				esc_url( WCDE_Pro::pro_page_url() ), wp_kses( WCDE_Pro::badge(), wcde_ui_allowed_html() )
			), wcde_notice_allowed_html() );
		}
		echo '</div>';
	}

	/**
	 * One <tr>. $pro tints the row to visually continue the Pro section below the divider.
	 * $series_key, when this row has a matching entry in WCDE_Reports_History::series_catalog(),
	 * appends a chart-toggle checkbox as a third cell — reusing that table as the single source of
	 * truth for label/format/default/pro rather than repeating them here. Deliberately not every
	 * row has one: only metrics this plugin actually tracks day-by-day (WCDE_Reports_History::
	 * daily_series()) can be charted at all — a handful of rows here (e.g. "Amount discounted by
	 * the engine", "Revenue from other sales") have no daily-history equivalent yet, so they simply render with
	 * no checkbox cell rather than a fake/disabled one. Checked state comes from
	 * WCDE_Reports_History::selected_series() -- this admin's last-saved combination, falling back
	 * to series_catalog()'s own 'default' flags only if they've never toggled anything yet.
	 */
	private static function row( $label, $tooltip, $value, $pro = false, $locked = false, $series_key = null ) {
		$label_html = '<span class="wcde-tip" title="' . esc_attr( $tooltip ) . '">' . esc_html( $label ) . '</span>';
		$value_html = $locked ? '&mdash;' : esc_html( $value );
		$row_class  = $pro ? ( 'wcde-pro-cell' . ( $locked ? ' wcde-locked' : '' ) ) : '';

		$chart_cell = '<td class="wcde-chart-cell"></td>';
		if ( $series_key ) {
			$catalog = WCDE_Reports_History::series_catalog();
			$def = $catalog[ $series_key ] ?? null;
			if ( $def ) {
				$chart_cell = sprintf(
					'<td class="wcde-chart-cell%s"><input type="checkbox" class="wcde-chart-toggle" data-series="%s" data-format="%s" data-label="%s" title="%s" %s%s></td>',
					$locked ? ' wcde-locked' : '',
					esc_attr( $series_key ), esc_attr( $def['format'] ), esc_attr( $def['label'] ), esc_attr__( 'Show on chart', 'tarkva-expiry-tracking-and-discount-engine' ),
					checked( in_array( $series_key, WCDE_Reports_History::selected_series(), true ), true, false ),
					$locked ? ' disabled' : ''
				);
			}
		}

		echo wp_kses(
			sprintf( '<tr class="%s"><th class="wcde-row-label">%s</th><td>%s</td>%s</tr>', esc_attr( $row_class ), $label_html, $value_html, $chart_cell ),
			wcde_table_allowed_html()
		);
	}

	/** Divider row marking the start of the Pro-only rows — the label starts flush with the free
	 *  rows' own labels above it, badge trailing after, matching the heading pattern used elsewhere
	 *  (e.g. "Stock & Velocity" on the Engine tab). No "Get Pro" button here — see render(), which
	 *  puts that directly under the table instead, attached rather than competing for this line. */
	private static function pro_divider_row() {
		echo wp_kses(
			'<tr class="wcde-pro-divider"><td colspan="3" style="padding:8px 10px"><strong>' . esc_html__( 'Deeper revenue insights', 'tarkva-expiry-tracking-and-discount-engine' ) . '</strong>' . WCDE_Pro::badge() . '</td></tr>',
			wcde_table_allowed_html()
		);
	}

	/**
	 * Free CSV export — one row per expiry-tracked product, sharing build_ranking_rows() with the
	 * Rankings table so this can never drift out of sync with whatever metrics that table currently
	 * has: stock, days to deadline, waste, sell-through, and (licensed only) revenue/margin. Raw
	 * values, not the HTML-formatted display strings, so the numbers are directly usable for
	 * spreadsheet math/sorting.
	 *
	 * Pro-flagged columns are EXCLUDED ENTIRELY (header and cells) when unlicensed, not merely shown
	 * locked — deliberately different from the on-screen table's locked-teaser treatment, since an
	 * export isn't a marketing surface the way the on-screen table is, and "no license, no Pro data,
	 * anywhere" is the simpler, safer rule for anything leaving the admin screen.
	 *
	 * The "Download CSV" button lives only under the Rankings tab (render_rankings_section()) --
	 * removed from the Overview tab, since Overview is a single aggregate summary (one row per
	 * metric, one value each), not tabular per-record data, so "exports this table" was never
	 * literally true there the way it is for Rankings.
	 */
	/**
	 * A human-readable download filename, shared by every CSV/xlsx this plugin/Pro produces:
	 * "{site host}, {label}, {from date} - {to date}.{ext}" -- e.g. "ecoshop.ee, Sales report,
	 * 07-16-2026 - 07-22-2026.csv" -- based on the actual reporting PERIOD covered, not the moment
	 * the file happened to be generated.
	 *
	 * Dates use MM-DD-YYYY with HYPHENS, not slashes -- a literal "/" in a filename is a path
	 * separator on most filesystems and would silently corrupt the download. Only the small set of
	 * characters genuinely unsafe in a filename (\/:*?"<>|) are stripped -- deliberately NOT run
	 * through WordPress's own sanitize_file_name(), which would also strip the commas this format uses.
	 *
	 * @param string $label 'Sales report', 'Rankings report', etc. -- distinguishes which
	 *                       download this is when a merchant saves more than one to the same folder.
	 * @param int    $from  0 means "no lower bound" (the "All time" preset) -> rendered as "all time".
	 * @param int    $to    Falls back to now() if 0/omitted.
	 * @param string $ext   'csv' or 'xlsx', without the dot.
	 */
	public static function report_filename( $label, $from, $to, $ext ) {
		$site = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		// wp_date(), not gmdate(): the period boundaries are site-local, so on a store ahead of UTC
		// gmdate() could name a different day than the report it labels. 'Y-m-d' is unambiguous in
		// every region and sorts correctly in a file listing. NOT the store's own date_format --
		// that can contain '/' and other characters a filename cannot carry.
		$from_str = $from > 0 ? wp_date( 'Y-m-d', $from ) : __( 'all time', 'tarkva-expiry-tracking-and-discount-engine' );
		$to_str   = wp_date( 'Y-m-d', $to ? $to : time() );
		$name     = sprintf( '%s, %s, %s - %s.%s', $site, $label, $from_str, $to_str, $ext );
		return preg_replace( '/[\\\\\/:\*\?"<>\|]/', '', $name );
	}

	public static function export_csv() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( esc_html__( 'Insufficient permissions.', 'tarkva-expiry-tracking-and-discount-engine' ) ); }
		check_admin_referer( 'wcde_reports_export' );
		$from = isset( $_POST['from'] ) ? intval( wp_unslash( $_POST['from'] ) ) : 0;
		$to   = isset( $_POST['to'] ) ? intval( wp_unslash( $_POST['to'] ) ) : time();

		$data = self::build_ranking_rows( $from, $to, self::ranking_filters_from_request( 'post' ) );
		$pro  = $data['pro'];
		$columns = array_filter( $data['columns'], function ( $col ) use ( $pro ) {
			return $pro || empty( $col['pro'] );
		} );
		// Sorted the same way the admin was just looking at the on-screen Rankings table (same
		// remembered per-admin choice, or an explicit rank_sort/rank_dir override) -- resolved
		// against the ALREADY-Pro-filtered $columns above, so a free-tier export can never end up
		// sorted by a column that isn't even present in the file. sort_ranking_rows(), not
		// top_ranking_rows(): every row stays present regardless of sort column, matching the
		// on-screen table's own behavior (a null sort value sorts to one end, it doesn't drop the row).
		list( $sort, $dir ) = self::resolved_rank_sort( $columns );
		$rows = self::sort_ranking_rows( $data['rows'], $sort, $dir );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- php://temp is an in-memory stream, not the filesystem; WP_Filesystem cannot open one, and fputcsv() below is what produces correctly quoted CSV.
		$fh = fopen( 'php://temp', 'w+' );
		$header = array( 'product_id' );
		foreach ( $columns as $col ) { $header[] = $col['label']; }
		fputcsv( $fh, $header );

		foreach ( $rows as $row ) {
			self::write_ranking_csv_row( $fh, $row, $columns );
		}
		// Totals row -- the real period total across every product, same $data['totals'] the
		// on-screen table's own totals row reads, not recomputed here. Only 'summable' columns (see
		// build_ranking_rows()'s own comment) get a real number; a Pro-only column's total is blank
		// when unlicensed, matching that column's per-row values being excluded entirely from this
		// CSV (never masked-but-present, unlike the on-screen teaser).
		$totals = array( __( 'Total', 'tarkva-expiry-tracking-and-discount-engine' ) );
		foreach ( $columns as $key => $col ) {
			$val = $data['totals'][ $key ] ?? null;
			$totals[] = ( null === $val ) ? '' : $val;
		}
		fputcsv( $fh, $totals );
		rewind( $fh );
		$csv = stream_get_contents( $fh );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the stream opened above; see that line's own note.
		fclose( $fh );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . self::report_filename( 'Rankings report', $from, $to, 'csv' ) . '"' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV file body, not HTML; every field is escaped by fputcsv() and HTML escaping here would corrupt the download.
		echo $csv;
		exit;
	}

	/** Renders the unified "Revenue & comparison" report: range picker, one metrics table (free
	 *  rows first, one Pro-gated section at the bottom), CSV export, and a collapsible tier breakdown. */
	public static function render() {
		$r      = self::requested_range( 'overview' );
		$sum    = self::free_summary( $r['from'], $r['to'] );
		$wasted = self::waste_in_period( $r['from'], $r['to'] ); // full period -- for DISPLAY only
		// Ratio basis: numerator and denominator must cover the EXACT same window, or the result
		// isn't a coherent ratio at all. expiry_sold_covered is already clamped to
		// [max($from,$since), $to] -- the waste count feeding the same ratio must be clamped
		// identically, not left at the full requested period. Mixing "sold in the last 2 weeks"
		// against "wasted across the whole 90 days" yields a sell-through % that matches neither
		// window on its own.
		$since = WCDE_Batch_Store::tracking_since();
		$wasted_for_ratio = ( $since > 0 && $r['from'] < $since )
			? self::waste_in_period( $since, $r['to'] )
			: $wasted;
		$total  = $sum['expiry_sold_covered'] + $wasted_for_ratio;
		$sell_through_pct = $total > 0 ? round( $sum['expiry_sold_covered'] / $total * 100, 1 ) : null;
		$pro    = wcde_is_pro();
		$premium = $pro ? apply_filters( 'wcde_reporting_premium_values', array(), $r['from'], $r['to'] ) : array();

		echo '<h3 class="wcde-subhead">' . esc_html__( 'Revenue &amp; comparison', 'tarkva-expiry-tracking-and-discount-engine' ) . '</h3>';

		echo '<div class="wcde-toolbar"><div class="wcde-segments">';
		foreach ( array( '7' => __( 'Last 7 days', 'tarkva-expiry-tracking-and-discount-engine' ), '30' => __( 'Last 30 days', 'tarkva-expiry-tracking-and-discount-engine' ), '90' => __( 'Last 90 days', 'tarkva-expiry-tracking-and-discount-engine' ), 'all' => __( 'All time', 'tarkva-expiry-tracking-and-discount-engine' ) ) as $val => $lbl ) {
			$url = add_query_arg( array( 'tab' => 'dashboard', 'range' => $val ) + self::prefs_nonce_arg(), admin_url( 'edit.php?post_type=product&page=wcde' ) );
			// $val is a foreach key -- PHP silently casts a numeric-string array key ('7','30','90')
			// to an int, so it must be cast back to string before comparing against $r['range'],
			// which is always a string. Comparing the raw int against the string here always fails.
			printf( '<a href="%s" class="%s">%s</a>', esc_url( $url ), esc_attr( 'wcde-segment' . ( (string) $val === $r['range'] ? ' is-active' : '' ) ), esc_html( $lbl ) );
		}
		list( $custom_from, $custom_to ) = self::custom_range_values( $r );
		self::custom_segment( add_query_arg( array( 'tab' => 'dashboard', 'range' => 'custom', 'from' => $custom_from, 'to' => $custom_to ) + self::prefs_nonce_arg(), admin_url( 'edit.php?post_type=product&page=wcde' ) ), $r );
		echo '</div>';
		self::custom_form_open( $r );
		echo '<input type="hidden" name="post_type" value="product"><input type="hidden" name="page" value="wcde"><input type="hidden" name="tab" value="dashboard"><input type="hidden" name="range" value="custom">';
		printf( '<input type="hidden" name="%s" value="%s">', esc_attr( self::PREFS_NONCE_NAME ), esc_attr( wp_create_nonce( self::PREFS_NONCE_ACTION ) ) );
		self::custom_form_fields( $custom_from, $custom_to );
		echo '</form></div>';
		self::coverage_note( $r['from'] );

		echo '<div style="display:flex;gap:24px;align-items:flex-start;flex-wrap:wrap">';
		echo '<table class="wp-list-table widefat striped" style="max-width:680px;flex-shrink:0"><tbody>';

		// Free rows — always real numbers. The $series_key argument (last one) links a row to its
		// matching WCDE_Reports_History::series_catalog() entry, which is what draws the checkbox
		// cell — see row()'s own docblock for why not every row has one.
		self::row( __( 'Units sold via expiry-driven discounts', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Units sold that were priced by the discount engine for expiry reasons, during the selected period.', 'tarkva-expiry-tracking-and-discount-engine' ), $sum['units'], false, false, 'units_managed' );
		self::row( __( 'Units sold without an expiry-driven discount', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Units sold in the same period that were NOT priced by the discount engine, for comparison.', 'tarkva-expiry-tracking-and-discount-engine' ), $sum['other_units'], false, false, 'units_other' );
		/* translators: %d: number of units */
		self::row( __( 'Sold before expiry', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Units of any product currently marked as expiry-tracked that sold before its sellable deadline.', 'tarkva-expiry-tracking-and-discount-engine' ), sprintf( __( '%d units', 'tarkva-expiry-tracking-and-discount-engine' ), $sum['expiry_sold'] ), false, false, 'sold_before_expiry' );
		/* translators: %d: number of units */
		self::row( __( 'Unsold at expiry', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Units confirmed unsold from batches whose sellable deadline fell within the selected period.', 'tarkva-expiry-tracking-and-discount-engine' ), sprintf( __( '%d units', 'tarkva-expiry-tracking-and-discount-engine' ), $wasted ), false, false, 'wasted' );
		self::row(
			__( 'Sell-through rate', 'tarkva-expiry-tracking-and-discount-engine' ),
			self::ratio_scope_tooltip( __( 'Units that were sold before their sellable deadline, as a share of total.', 'tarkva-expiry-tracking-and-discount-engine' ), $r['from'], $sum['expiry_sold_covered'], $wasted_for_ratio ),
			null === $sell_through_pct ? '&mdash;' : $sell_through_pct . '%', false, false, 'sell_through'
		);
		// Pro section — one divider (one badge) when unlicensed, marking where the teased rows
		// start; once actually licensed, this is a paying customer's own real data, not a teaser,
		// so the marketing-style "Deeper revenue insights" heading/badge divider is dropped
		// entirely rather than shown moot. Original row order/positioning preserved -- only the
		// Every row in this section, including orders/avg_pct, reads exclusively from $premium --
		// Pro's own filter output, empty when unlicensed -- so '?? &mdash;' is a genuine absence,
		// not a gate: WCDEA_Reports::premium_summary() computes these from its own independent
		// order/item scan (same per-line criteria free's old computation used), not by relabeling
		// data free_summary() already produced.
		if ( ! $pro ) { self::pro_divider_row(); }
		self::row( __( 'Revenue from expiry-driven discounts', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Actual revenue collected on order lines the discount engine priced for expiry reasons, excluding VAT and shipping.', 'tarkva-expiry-tracking-and-discount-engine' ), $premium['managed_revenue'] ?? '&mdash;', true, ! $pro, 'revenue' );
		self::row( __( 'Revenue from other sales', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Everything else the store sold in the same period, for comparison, excluding VAT and shipping.', 'tarkva-expiry-tracking-and-discount-engine' ), $premium['other_revenue'] ?? '&mdash;', true, ! $pro, 'other_revenue' );
		self::row( __( 'Amount discounted by the engine', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'The total amount taken off list price across every expiry-driven discount sale in the period.', 'tarkva-expiry-tracking-and-discount-engine' ), $premium['discounted_amount'] ?? '&mdash;', true, ! $pro, 'discounted_amount' );
		self::row( __( 'Orders containing an expiry-driven discount', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'How many distinct orders included at least one engine-priced line.', 'tarkva-expiry-tracking-and-discount-engine' ), $premium['orders'] ?? '&mdash;', true, ! $pro, 'orders' );
		self::row( __( 'Average discount applied by engine', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'The units-weighted average discount percentage across active expiry-driven discounts.', 'tarkva-expiry-tracking-and-discount-engine' ), $premium['avg_pct'] ?? '&mdash;', true, ! $pro, 'avg_pct' );
		self::row( __( 'Average discount on other sales', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'The units-weighted average discount percentage on sales NOT priced by the discount engine.', 'tarkva-expiry-tracking-and-discount-engine' ), $premium['other_avg_pct'] ?? '&mdash;', true, ! $pro, 'other_avg_pct' );
		self::row( __( 'Profit margin on expiry-driven discounts', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Total profit as a share of total revenue, for sales via an expiry-driven discount in this period. Uses the cost source set on the Engine tab (ATUM or WooCommerce native).', 'tarkva-expiry-tracking-and-discount-engine' ), $premium['managed_margin_pct'] ?? '&mdash;', true, ! $pro, 'margin_pct' );
		self::row( __( 'Profit margin on other sales', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Total profit as a share of total revenue, for sales without an expiry-driven discount in this period.', 'tarkva-expiry-tracking-and-discount-engine' ), $premium['other_margin_pct'] ?? '&mdash;', true, ! $pro, 'other_margin_pct' );

		echo '</tbody></table>';
		WCDE_Reports_Chart::render_widget( $r );
		echo '</div>';

		echo '<div style="display:flex;align-items:center;gap:10px;margin-top:12px;flex-wrap:wrap">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0">';
		wp_nonce_field( 'wcde_history_export' );
		echo '<input type="hidden" name="action" value="wcde_history_export">';
		printf( '<input type="hidden" name="from" value="%d"><input type="hidden" name="to" value="%d">', (int) $r['from'], (int) $r['to'] );
		echo '<button class="button">' . esc_html__( 'Download CSV', 'tarkva-expiry-tracking-and-discount-engine' ) . '</button></form>';
		echo '<span class="description" style="margin:0">' . esc_html__( 'Daily history of the chart above, for the period and metrics currently toggled.', 'tarkva-expiry-tracking-and-discount-engine' ) . '</span>';
		// EXTENSION POINT (Pro): renders its own "Download Excel" button here when licensed
		// (WCDEA_Excel_Export) -- this file has no knowledge of xlsx generation, same "free owns the
		// mechanism, Pro supplies the content" split as every other Pro extension point here. When
		// unlicensed, nothing hooks this action at all (WCDEA_Excel_Export is only instantiated when
		// Pro is active), so a free install would otherwise show no sign this exists -- the teaser
		// button below fills that gap, same "PRO badge on a real button" convention used elsewhere
		// (e.g. Rankings' locked columns) rather than hiding the feature entirely.
		if ( $pro ) {
			do_action( 'wcde_reporting_history_export_buttons', $r );
		} else {
			echo wp_kses( sprintf(
				/* translators: %s: "Get Pro" badge markup */
				__( '<a class="button" href="%1$s" target="_blank" rel="noopener">Download Excel %2$s</a>', 'tarkva-expiry-tracking-and-discount-engine' ),
				esc_url( WCDE_Pro::pro_page_url() ), wp_kses( WCDE_Pro::badge(), wcde_ui_allowed_html() )
			), wcde_notice_allowed_html() );
		}
		echo '</div>';

		if ( ! $pro ) {
			printf(
				'<p style="display:flex;align-items:center;gap:10px;margin-top:10px"><a class="button button-primary" href="%s" target="_blank" rel="noopener">%s</a> <span>%s</span></p>',
				esc_url( WCDE_Pro::pro_page_url() ), esc_html__( 'Get Pro', 'tarkva-expiry-tracking-and-discount-engine' ), esc_html__( 'Use PRO to unlock deeper revenue insights', 'tarkva-expiry-tracking-and-discount-engine' )
			);
		}

		$i18n_show_tiers = __( 'Show discount-tier breakdown', 'tarkva-expiry-tracking-and-discount-engine' );
		$i18n_hide_tiers = __( 'Hide discount-tier breakdown', 'tarkva-expiry-tracking-and-discount-engine' );
		printf( '<p style="margin-top:20px"><button type="button" class="button" id="wcde-tier-toggle">%s</button></p>', esc_html__( 'Show discount-tier breakdown', 'tarkva-expiry-tracking-and-discount-engine' ) );
		echo '<div id="wcde-tier-panel" style="display:none">';
		echo '<h3 class="wcde-subhead">' . esc_html__( 'Discount-tier hit distribution', 'tarkva-expiry-tracking-and-discount-engine' ) . '</h3>';
		if ( $sum['tiers'] ) {
			echo '<table class="wp-list-table widefat striped" style="max-width:480px"><thead><tr><th>' . esc_html__( 'Discount %', 'tarkva-expiry-tracking-and-discount-engine' ) . '</th><th>' . esc_html__( 'Order lines', 'tarkva-expiry-tracking-and-discount-engine' ) . '</th><th>' . esc_html__( 'Units', 'tarkva-expiry-tracking-and-discount-engine' ) . '</th></tr></thead><tbody>';
			foreach ( $sum['tiers'] as $pct => $t ) {
				printf( '<tr><td>%d%%</td><td>%d</td><td>%d</td></tr>', (int) $pct, (int) $t['lines'], (int) $t['units'] );
			}
			echo '</tbody></table>';
		} else {
			echo '<p>' . esc_html__( 'No tagged discounted sales in the selected period.', 'tarkva-expiry-tracking-and-discount-engine' ) . '</p>';
		}
		echo '</div>';
		wp_register_script( 'wcde-tier-toggle', false, array(), WCDE_VERSION, true );
		wp_enqueue_script( 'wcde-tier-toggle' );
		ob_start();
		?>
(function(){
	var btn=document.getElementById('wcde-tier-toggle'), panel=document.getElementById('wcde-tier-panel');
	if(!btn||!panel){return;}
	btn.addEventListener('click', function(){
		var show = panel.style.display==='none';
		panel.style.display = show?'':'none';
		btn.textContent = show ? '<?php echo esc_js( $i18n_hide_tiers ); ?>' : '<?php echo esc_js( $i18n_show_tiers ); ?>';
	});
})();
		<?php
		$inline_js = ob_get_clean();
		wp_add_inline_script( 'wcde-tier-toggle', $inline_js );
	}
}

add_action( 'admin_post_wcde_reports_export', array( 'WCDE_Reports_Basic', 'export_csv' ) );
