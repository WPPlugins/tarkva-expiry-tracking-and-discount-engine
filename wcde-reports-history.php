<?php
/**
 * WCDE Reports History â€” daily-bucketed trend data for the Dashboard chart and the "beautiful"
 * scheduled email's embedded chart image, both of which need "how did this change over time"
 * rather than free_summary()/premium_summary()'s single aggregate total for one period.
 *
 * PAGINATED, NOT the 2000-order cap the rest of Reporting uses: those methods compute one running
 * total, so 2000 orders was always "enough for a believable summary." A genuine day-by-day history
 * "since the beginning" for a real multi-year store can easily exceed that, and silently truncating
 * it would be a real accuracy bug for exactly the store size that asked for this (find the best-
 * performing days). daily_series() pages through wc_get_orders() in small chunks, accumulating into
 * day buckets as it goes, so memory stays bounded regardless of total order count.
 *
 * "Stock on hand" is deliberately NOT part of this history â€” there is no historical stock snapshot
 * anywhere in this plugin (only the current live batches table), so a daily stock trend simply
 * isn't derivable from existing data without a new, separate time-series logging mechanism (see
 * REPORTING-ROADMAP.md's "Explicitly out of scope for now" note on exactly this). Every metric
 * here is real, order-history-derived data, not an approximation.
 *
 * EXTENSION POINT (Pro): 'wcde_history_premium_series' â€” filter; per-day revenue/margin numbers,
 * same "free owns the shape, Pro fills the value" pattern as the rest of Reporting.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class WCDE_Reports_History {

	/**
	 * One paginated pass over every order in [$from,$to], bucketed by the order's own date_created
	 * (site-timezone day). Returns array( 'Y-m-d' => array(
	 *   'units_managed', 'units_other', 'expiry_sold', 'orders' (distinct order IDs seen that day),
	 *   'discount_weighted' (pct*qty, for a weighted-average discount % per day), 'discount_qty'
	 * ) ), plus a separate 'wasted' key merged in from the waste log/live batches (already keyed by
	 * day via their own expiry_date column, no order scan needed for that part).
	 */
	public static function daily_series( $from, $to ) {
		$engine = isset( $GLOBALS['wcde_engine'] ) ? $GLOBALS['wcde_engine'] : null;
		$tz = wp_timezone();

		$days = array();
		$page = 1;
		$page_size = 200;
		do {
			$orders = wc_get_orders( array_merge( array(
				'status'   => array( 'completed', 'processing' ),
				'limit'    => $page_size,
				'page'     => $page,
				'return'   => 'objects',
				'type'     => 'shop_order',
				'orderby'  => 'date',
				'order'    => 'ASC',
			), WCDE_Reports_Basic::date_created_query_arg( $from, $to ) ) );

			// Prime the post+postmeta cache for this PAGE's distinct product/variation IDs before
			// the item loop below calls get_expiry_type() on any of them -- same unwarmed-per-
			// product N+1 shape already fixed in WCDE_Reports_Basic::free_summary() (Overview),
			// applied per-page here (not once for the whole method) since this method is
			// deliberately paginated/unbounded rather than capped -- collecting every page's IDs
			// up front would mean fetching every order twice. No extra query to build this list --
			// $orders for this page is already loaded in memory. Purely a cache-priming step: it
			// can't change any value this method computes, only remove redundant queries. Backs
			// the Dashboard chart (every admin page view), the scheduled email (cron), and the
			// CSV/Excel exports, so this benefits all four callers at once.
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

			foreach ( $orders as $order ) {
				$created = $order->get_date_created();
				if ( ! $created ) { continue; }
				// WC_DateTime already carries the site timezone; format() reads it directly.
				$day = $created->date( 'Y-m-d' );
				if ( ! isset( $days[ $day ] ) ) {
					$days[ $day ] = array(
						'units_managed' => 0, 'units_other' => 0, 'expiry_sold' => 0,
					);
				}

				foreach ( $order->get_items() as $item ) {
					$qty = (int) $item->get_quantity();
					if ( $qty <= 0 || ! ( $item instanceof WC_Order_Item_Product ) ) { continue; }

					if ( $engine ) {
						$pid = $item->get_variation_id() ?: $item->get_product_id();
						if ( $pid && $engine->get_expiry_type( $pid ) ) { $days[ $day ]['expiry_sold'] += $qty; }
					}

					// 'units_managed'/'units_other' only need to know WHETHER a line carries an
					// expiry-driven discount, not the discount's own percentage or how many distinct
					// orders it touched -- that (plus 'orders'/'avg_pct') is genuinely Pro-only, see
					// WCDEA_Reports::history_premium_series(), merged in by live_merged_series() when
					// licensed. Nothing here computes it even inertly.
					$pct = $item->get_meta( '_wcde_discount_pct' );
					if ( '' === $pct || null === $pct ) {
						$days[ $day ]['units_other'] += $qty;
						continue;
					}
					$days[ $day ]['units_managed'] += $qty;
				}
			}

			$count = count( $orders );
			$page++;
		} while ( $count === $page_size );

		self::merge_waste_series( $days, $from, $to );

		ksort( $days );
		return $days;
	}

	/**
	 * Combines daily_series() (free) with the 'wcde_history_premium_series' filter (Pro, only
	 * present when licensed) into ONE per-day array, marking '_has_premium' on any day the filter
	 * actually supplied data for. This is the single place free+Pro per-day data get merged -- both
	 * chart_payload()'s own live fallback path AND WCDE_Reports_Rollup's day-by-day precomputation
	 * (see wcde-reports-rollup.php) call this exact method, so the two can never disagree about how
	 * a day's numbers combine. Always fully live/correct -- this is the "ground truth" the optional
	 * rollup cache is only ever a faster route to, never a replacement computation.
	 */
	public static function live_merged_series( $from, $to ) {
		$days    = self::daily_series( $from, $to );
		$premium = apply_filters( 'wcde_history_premium_series', array(), $from, $to );
		$merged  = array();
		foreach ( $days as $day => $d ) {
			$merged[ $day ] = $d;
			if ( isset( $premium[ $day ] ) ) {
				$merged[ $day ] = array_merge( $merged[ $day ], $premium[ $day ] );
				$merged[ $day ]['_has_premium'] = true;
			}
		}
		return $merged;
	}

	/**
	 * Chooses between the optional reporting rollup cache (WCDE_Reports_Rollup, wcde-reports-
	 * rollup.php) and live_merged_series() -- the always-correct computation above -- for a given
	 * range. The rollup is entirely optional: disabled via the 'wcde_reporting_rollup_enabled'
	 * filter, not installed, or simply not (yet) covering every day requested, this falls straight
	 * through to the exact same live computation this file has always used. See
	 * WCDE_Reports_Rollup's own class docblock for the full isolation/staleness/reversal story.
	 */
	private static function get_series_data( $from, $to ) {
		if ( class_exists( 'WCDE_Reports_Rollup' ) && apply_filters( 'wcde_reporting_rollup_enabled', true ) ) {
			$cached = WCDE_Reports_Rollup::get_cached_range( $from, $to );
			if ( null !== $cached ) { return $cached; }
		}
		return self::live_merged_series( $from, $to );
	}

	/** Adds a 'wasted' key to each existing day bucket (and creates day buckets for a wasted-only
	 *  day with no sales) — same permanent-log-first, live-table-fallback, deduplicated logic as
	 *  waste_in_period()/waste_by_product_in_period(), just keyed by day instead of product.
	 *
	 *  A row is bucketed by its own grace-adjusted sellable-deadline date (WCDE_Dates::shift_date()),
	 *  never its raw printed expiry_date — the two can differ once grace is non-zero (positive for
	 *  best-before, negative for use-by), and the chart needs the bump to land on the day the batch
	 *  actually became unsellable, not the day printed on it. Same reasoning as
	 *  WCDE_Reports_Basic::waste_in_period()'s own docblock, which this mirrors — see that method for
	 *  why the SQL pre-filter below is widened by the largest configured grace rather than matching
	 *  $from/$to directly. */
	private static function merge_waste_series( array &$days, $from, $to ) {
		global $wpdb;
		$engine = isset( $GLOBALS['wcde_engine'] ) ? $GLOBALS['wcde_engine'] : null;
		$bt = WCDE_Batch_Store::batches_table();
		$wt = WCDE_Batch_Store::waste_log_table();
		$from_date = gmdate( 'Y-m-d', $from );
		$to_date   = gmdate( 'Y-m-d', min( $to, time() ) );

		foreach ( $days as $day => $d ) { $days[ $day ]['wasted'] = 0; }

		if ( ! $engine ) {
			// No engine available to resolve grace -- fall back to raw printed-date bucketing rather
			// than fataling; matches this function's own pre-grace-aware behavior.
			$logged = $wpdb->get_results( $wpdb->prepare(
				'SELECT expiry_date, qty_wasted FROM %i WHERE expiry_date BETWEEN %s AND %s',
				$wt, $from_date, $to_date
			), ARRAY_A );
			foreach ( (array) $logged as $r ) {
				$day = $r['expiry_date'];
				if ( ! isset( $days[ $day ] ) ) { $days[ $day ] = self::empty_day(); }
				$days[ $day ]['wasted'] += max( 0, (int) $r['qty_wasted'] );
			}
			return;
		}

		$grace_min  = min( (int) $engine->grace_for( 'best_before' ), (int) $engine->grace_for( 'use_by' ) );
		$grace_max  = max( (int) $engine->grace_for( 'best_before' ), (int) $engine->grace_for( 'use_by' ) );
		$widen_from = WCDE_Dates::shift_date( $from_date, -$grace_max );
		$widen_to   = WCDE_Dates::shift_date( $to_date, -$grace_min );

		$seen = array();
		$logged = $wpdb->get_results( $wpdb->prepare(
			'SELECT product_id, expiry_date, qty_wasted FROM %i WHERE expiry_date BETWEEN %s AND %s',
			$wt, $widen_from, $widen_to
		), ARRAY_A );
		foreach ( (array) $logged as $r ) {
			$seen[ $r['product_id'] . ':' . $r['expiry_date'] ] = true; // row identity stays keyed on the printed date, matching wcde_waste_log's own UNIQUE KEY
			$type     = $engine->get_expiry_type( (int) $r['product_id'] );
			$day      = WCDE_Dates::shift_date( $r['expiry_date'], $type ? $engine->grace_for( $type ) : 0 ); // real deadline day, not the printed date
			if ( $day < $from_date || $day > $to_date ) { continue; } // real deadline isn't in this period
			if ( ! isset( $days[ $day ] ) ) { $days[ $day ] = self::empty_day(); }
			$days[ $day ]['wasted'] += max( 0, (int) $r['qty_wasted'] );
		}

		$live = $wpdb->get_results( $wpdb->prepare(
			'SELECT product_id, expiry_date, qty FROM %i WHERE qty > 0 AND expiry_date BETWEEN %s AND %s',
			$bt, $widen_from, $widen_to
		), ARRAY_A );
		foreach ( (array) $live as $r ) {
			$key = $r['product_id'] . ':' . $r['expiry_date'];
			if ( isset( $seen[ $key ] ) ) { continue; }
			$type = $engine->get_expiry_type( (int) $r['product_id'] );
			if ( ! $type ) { continue; } // no longer expiry-tracked -- log_expired_waste() wouldn't log this either
			$day = WCDE_Dates::shift_date( $r['expiry_date'], $engine->grace_for( $type ) ); // real deadline day, not the printed date
			if ( $day < $from_date || $day > $to_date ) { continue; } // real deadline isn't in this period (also covers "not past yet", since $to_date is capped at today)
			if ( ! isset( $days[ $day ] ) ) { $days[ $day ] = self::empty_day(); }
			$days[ $day ]['wasted'] += max( 0, (int) $r['qty'] );
		}
	}

	/** Public (promoted from private, same reasoning as WCDEA_Reports::product_cost()'s own
	 *  visibility change: no behavior change, just lets WCDE_Reports_Rollup reuse this exact shape
	 *  instead of maintaining a second copy that could drift out of sync with this one). */
	public static function empty_day() {
		return array(
			'units_managed' => 0, 'units_other' => 0, 'expiry_sold' => 0,
			'orders' => 0, 'discount_weighted' => 0, 'discount_qty' => 0, 'avg_pct' => 0.0, 'wasted' => 0,
		);
	}

	/**
	 * Every metric this history can plot, in default-visible order. 'default' => true is the
	 * "most important" starting selection -- keeps the chart focused by default, not everything at
	 * once; everything else is available via the toggle checkboxes but starts unchecked. Mirrors
	 * WCDE_Email_Summary::metric_catalog()'s "single source of truth" shape.
	 */
	public static function series_catalog() {
		return array(
			'sell_through'       => array( 'label' => __( 'Sell-through rate', 'tarkva-expiry-tracking-and-discount-engine' ), 'format' => 'percent', 'pro' => false, 'default' => false ),
			'units_managed'      => array( 'label' => __( 'Units sold (expiry-driven discount)', 'tarkva-expiry-tracking-and-discount-engine' ), 'format' => 'number', 'pro' => false, 'default' => false ),
			'units_other'        => array( 'label' => __( 'Units sold (other)', 'tarkva-expiry-tracking-and-discount-engine' ), 'format' => 'number', 'pro' => false, 'default' => false ),
			'sold_before_expiry' => array( 'label' => __( 'Sold before expiry', 'tarkva-expiry-tracking-and-discount-engine' ), 'format' => 'number', 'pro' => false, 'default' => true ),
			'wasted'             => array( 'label' => __( 'Units wasted', 'tarkva-expiry-tracking-and-discount-engine' ), 'format' => 'number', 'pro' => false, 'default' => false ),
			'orders'             => array( 'label' => __( 'Orders with a managed discount', 'tarkva-expiry-tracking-and-discount-engine' ), 'format' => 'number', 'pro' => true, 'default' => false ),
			'avg_pct'            => array( 'label' => __( 'Average discount applied by engine', 'tarkva-expiry-tracking-and-discount-engine' ), 'format' => 'percent', 'pro' => true, 'default' => false ),
			'revenue'            => array( 'label' => __( 'Revenue (managed)', 'tarkva-expiry-tracking-and-discount-engine' ), 'format' => 'currency', 'pro' => true, 'default' => false ),
			'other_revenue'      => array( 'label' => __( 'Revenue (other)', 'tarkva-expiry-tracking-and-discount-engine' ), 'format' => 'currency', 'pro' => true, 'default' => false ),
			'discounted_amount'  => array( 'label' => __( 'Amount discounted by the engine', 'tarkva-expiry-tracking-and-discount-engine' ), 'format' => 'currency', 'pro' => true, 'default' => false ),
			'other_avg_pct'      => array( 'label' => __( 'Average discount (other)', 'tarkva-expiry-tracking-and-discount-engine' ), 'format' => 'percent', 'pro' => true, 'default' => false ),
			'margin_pct'         => array( 'label' => __( 'Profit margin (managed)', 'tarkva-expiry-tracking-and-discount-engine' ), 'format' => 'percent', 'pro' => true, 'default' => false ),
			'other_margin_pct'   => array( 'label' => __( 'Profit margin (other)', 'tarkva-expiry-tracking-and-discount-engine' ), 'format' => 'percent', 'pro' => true, 'default' => false ),
		);
	}

	/**
	 * Column totals for a History series payload -- a plain sum for a 'number'/'currency' column
	 * (a real period total: total units, total revenue, ...); a labelled AVERAGE for a 'percent'
	 * column, e.g. "avg. 43.2". The "avg." prefix is what makes this an honest, clearly-labelled
	 * mean of the shown per-day/per-bucket rates, not a claim that it's the true period rate a
	 * properly weighted recomputation would give -- a plain sum or an unlabelled average would be
	 * actively misleading here, which is why this is a distinctly-formatted STRING value, not a
	 * plain number. A column whose every day is null (e.g. a Pro metric with no premium data at
	 * all) totals to null either way, rather than a misleading 0/"avg. 0". Shared by
	 * to_csv_string() and WCDEA_Excel_Export::build_workbook_for_range() so the CSV, the xlsx, and
	 * any future consumer of this same payload can never disagree on the same period's totals row.
	 *
	 * @param array $series  $payload['series'] from chart_payload()/daily_series().
	 * @param array $cols    column key => series_catalog() def (already filtered to whichever
	 *                       columns are actually being shown/exported).
	 * @return array column key => float|string|null -- a 'percent' column's value, when present,
	 *               is a STRING ("avg. X"), never a plain number; callers writing this into a
	 *               numeric cell format (e.g. xlsx) must check for that.
	 */
	public static function series_totals( array $series, array $cols ) {
		$totals = array();
		foreach ( $cols as $key => $def ) {
			$values = $series[ $key ] ?? array();
			if ( 'percent' === ( $def['format'] ?? '' ) ) {
				$present = array_values( array_filter( $values, function ( $v ) { return null !== $v; } ) );
				/* translators: %s: averaged numeric value */
				$totals[ $key ] = $present ? sprintf( __( 'avg. %s', 'tarkva-expiry-tracking-and-discount-engine' ), round( array_sum( $present ) / count( $present ), 1 ) ) : null;
				continue;
			}
			$sum = 0; $any = false;
			foreach ( $values as $v ) {
				if ( null === $v ) { continue; }
				$sum += (float) $v; $any = true;
			}
			$totals[ $key ] = $any ? $sum : null;
		}
		return $totals;
	}

	/** Which bucket a day belongs to for a given granularity -- 'daily' is every day its own bucket
	 *  (a 1-day bucket), 'weekly' groups by ISO week (Monday start, labelled by that Monday's date),
	 *  'monthly' by calendar month ('YYYY-MM'). */
	private static function bucket_key( $day, $granularity ) {
		if ( 'monthly' === $granularity ) { return substr( $day, 0, 7 ); }
		if ( 'weekly' === $granularity ) {
			$ts = strtotime( $day . ' 00:00:00' );
			$dow = (int) gmdate( 'N', $ts ); // 1 (Mon) .. 7 (Sun)
			return gmdate( 'Y-m-d', $ts - ( $dow - 1 ) * DAY_IN_SECONDS );
		}
		return $day;
	}

	/**
	 * Chart.js-ready payload: one label per bucket in range (day/week/month, see bucket_key()), one
	 * dataset per available series (built-in + Pro, via 'wcde_history_premium_series').
	 *
	 * CORRECTNESS RULE for weekly/monthly: every raw count (units, orders, discount-weighted sum,
	 * revenue, margin numerator/denominator) is SUMMED across the days in a bucket FIRST, and each
	 * percentage (sell-through, average discount, margin) is derived ONCE from those summed totals
	 * -- never by averaging each day's own already-computed percentage ("total profit / total
	 * revenue," not an average of each line's own margin %). A week with one big sales day and six
	 * quiet ones must not be diluted to the same weight as a week with even daily volume, which is
	 * exactly what naively averaging daily percentages would do. This is also why
	 * 'wcde_history_premium_series' returns raw 'margin_revenue'/'margin_cost' rather than a
	 * pre-divided 'margin_pct' -- the division has to happen AFTER bucketing, not before.
	 */
	public static function chart_payload( $from, $to, $granularity = 'daily' ) {
		$granularity = in_array( $granularity, array( 'weekly', 'monthly' ), true ) ? $granularity : 'daily';
		// get_series_data() returns the SAME per-day shape live_merged_series() always has -- free
		// fields plus, on any day Pro supplied them, the premium fields merged in directly with a
		// '_has_premium' marker (see that method's own docblock). Optionally served from the
		// reporting rollup cache instead of computed live -- see get_series_data()'s own docblock;
		// the bucketing logic below is identical either way, since the shape is identical either way.
		$days = self::get_series_data( $from, $to );

		// Waste-coverage horizon (computed here, BEFORE bucketing, not after): waste data only
		// exists from tracking_since() onward. A Weekly/Monthly bucket that STRADDLES this boundary
		// (e.g. a week starting 3 days before coverage began) must not pool a pre-horizon day's sold
		// count against only its post-horizon days' waste -- that's the exact same numerator/
		// denominator window mismatch already fixed elsewhere in this file's siblings
		// (WCDE_Reports_Basic::render()/build_ranking_rows(), WCDE_Email_Summary::send_digest()),
		// just at bucket scale instead of whole-report scale. So each bucket tracks a SECOND,
		// covered-only pair (expiry_sold_covered/wasted_covered) built only from days on/after the
		// horizon, used exclusively for the sell_through ratio -- the displayed 'sold_before_expiry'/
		// 'wasted' series stay full-bucket, same "raw counts are honest full-period" rule used
		// everywhere else this horizon logic appears.
		$since     = WCDE_Batch_Store::tracking_since();
		$since_day = $since > 0 ? wp_date( 'Y-m-d', $since ) : '';

		// Live-checked here, NOT inferred from the day data's own '_has_premium' marker alone. Days
		// served from the reporting rollup cache (WCDE_Reports_Rollup) were stored as whole JSON
		// blobs at the time they were rolled up -- a day rolled up while a license was active carries
		// '_has_premium' plus every premium value inside it permanently, so relying on that marker
		// alone would keep serving Pro figures out of the cache after the license lapsed. The live
		// path can't hit this (the 'wcde_history_premium_series' filter simply isn't registered
		// unlicensed), which is exactly why the gate has to sit here, at the one point both paths
		// converge, rather than in either data source.
		$pro = wcde_is_pro();

		$buckets = array();
		foreach ( $days as $day => $d ) {
			$key = self::bucket_key( $day, $granularity );
			if ( ! isset( $buckets[ $key ] ) ) {
				$buckets[ $key ] = array(
					'units_managed' => 0, 'units_other' => 0, 'expiry_sold' => 0, 'wasted' => 0, 'orders' => 0,
					'expiry_sold_covered' => 0, 'wasted_covered' => 0,
					'discount_weighted' => 0, 'discount_qty' => 0,
					'revenue' => 0.0, 'margin_revenue' => 0.0, 'margin_cost' => 0.0,
					'other_revenue' => 0.0, 'discounted_amount' => 0.0,
					'other_discount_weighted' => 0.0, 'other_qty' => 0,
					'other_margin_revenue' => 0.0, 'other_margin_cost' => 0.0,
					'has_premium' => false,
				);
			}
			$b = &$buckets[ $key ];
			$b['units_managed']     += $d['units_managed'];
			$b['units_other']       += $d['units_other'];
			$b['expiry_sold']       += $d['expiry_sold'];
			$b['wasted']            += $d['wasted'];
			if ( '' === $since_day || $day >= $since_day ) {
				$b['expiry_sold_covered'] += $d['expiry_sold'];
				$b['wasted_covered']      += $d['wasted'];
			}
			// 'orders'/'discount_weighted'/'discount_qty' (hence 'avg_pct' below) are genuinely
			// Pro-only -- only accumulated when this day's data actually came from
			// WCDEA_Reports::history_premium_series(), same as every other premium field here. Free
			// plugin's own daily_series() no longer produces these keys at all. $pro is required too,
			// so a cached day retains nothing once a license lapses -- see its own note above.
			if ( $pro && ! empty( $d['_has_premium'] ) ) {
				$b['orders']                  += (int) ( $d['orders'] ?? 0 );
				$b['discount_weighted']       += (float) ( $d['discount_weighted'] ?? 0 );
				$b['discount_qty']            += (int) ( $d['discount_qty'] ?? 0 );
				$b['revenue']                 += (float) ( $d['revenue'] ?? 0 );
				$b['margin_revenue']          += (float) ( $d['margin_revenue'] ?? 0 );
				$b['margin_cost']             += (float) ( $d['margin_cost'] ?? 0 );
				$b['other_revenue']           += (float) ( $d['other_revenue'] ?? 0 );
				$b['discounted_amount']       += (float) ( $d['discounted_amount'] ?? 0 );
				$b['other_discount_weighted'] += (float) ( $d['other_discount_weighted'] ?? 0 );
				$b['other_qty']               += (int) ( $d['other_qty'] ?? 0 );
				$b['other_margin_revenue']    += (float) ( $d['other_margin_revenue'] ?? 0 );
				$b['other_margin_cost']       += (float) ( $d['other_margin_cost'] ?? 0 );
				$b['has_premium']              = true;
			}
			unset( $b );
		}
		ksort( $buckets );

		$labels = array_keys( $buckets );
		// A bucket that ENDS before the horizon has no covered days at all (expiry_sold_covered/
		// wasted_covered both stay 0) -- $pre_horizon explicitly gates BOTH sell_through (null,
		// genuinely unknown -- see below) and the DISPLAYED 'wasted' series: a fully pre-horizon
		// bucket's raw, uncovered $b['wasted'] figure isn't reliable enough to show at all (it would
		// otherwise pair with a false 100% sell-through for any pre-install history).
		$series = array();
		foreach ( $buckets as $key => $b ) {
			if ( 'monthly' === $granularity ) {
				$bucket_end = gmdate( 'Y-m-t', strtotime( $key . '-01' ) );
			} elseif ( 'weekly' === $granularity ) {
				$bucket_end = gmdate( 'Y-m-d', strtotime( $key . ' 00:00:00' ) + 6 * DAY_IN_SECONDS );
			} else {
				$bucket_end = $key;
			}
			$pre_horizon = ( '' !== $since_day && $bucket_end < $since_day );

			// A bucket with genuinely zero covered sold+wasted activity is NOT the same thing as a
			// pre-horizon bucket with no data at all -- "0 sold, 0 expired" is a real, known
			// outcome (nothing needed selling, so nothing failed to sell), and the chart line
			// shouldn't gap on an ordinary day like that. Pre-horizon stays null (genuinely
			// unknown, not "nothing happened"); everywhere else, a zero/zero bucket reads as a full
			// 100%, matching what a "0 sold, something DID expire" bucket already correctly gives
			// (0%) via the ordinary division below.
			$sell_total = $b['expiry_sold_covered'] + $b['wasted_covered'];
			if ( $pre_horizon ) {
				$series['sell_through'][] = null;
			} elseif ( $sell_total > 0 ) {
				$series['sell_through'][] = round( $b['expiry_sold_covered'] / $sell_total * 100, 1 );
			} else {
				$series['sell_through'][] = 100.0;
			}
			$series['units_managed'][]      = $b['units_managed'];
			$series['units_other'][]        = $b['units_other'];
			$series['sold_before_expiry'][] = $b['expiry_sold'];
			$series['wasted'][]             = $pre_horizon ? null : $b['wasted'];
			$series['orders'][]             = $b['has_premium'] ? $b['orders'] : null;
			$series['avg_pct'][]            = ( $b['has_premium'] && $b['discount_qty'] > 0 ) ? round( $b['discount_weighted'] / $b['discount_qty'], 1 ) : null;
			$series['revenue'][]            = $b['has_premium'] ? round( $b['revenue'], 2 ) : null;
			$series['other_revenue'][]      = $b['has_premium'] ? round( $b['other_revenue'], 2 ) : null;
			$series['discounted_amount'][]  = $b['has_premium'] ? round( $b['discounted_amount'], 2 ) : null;
			$series['other_avg_pct'][]      = $b['has_premium'] ? ( $b['other_qty'] > 0 ? round( $b['other_discount_weighted'] / $b['other_qty'], 1 ) : 0.0 ) : null;
			$series['margin_pct'][]         = ( $b['has_premium'] && $b['margin_revenue'] > 0 )
				? round( ( $b['margin_revenue'] - $b['margin_cost'] ) / $b['margin_revenue'] * 100, 1 ) : null;
			$series['other_margin_pct'][]   = ( $b['has_premium'] && $b['other_margin_revenue'] > 0 )
				? round( ( $b['other_margin_revenue'] - $b['other_margin_cost'] ) / $b['other_margin_revenue'] * 100, 1 ) : null;
		}

		return array( 'labels' => $labels, 'series' => $series );
	}

	/** Per-admin-user "last combination toggled" for the chart's checkboxes, same remembered-choice
	 *  convention as WCDE_Reports_Basic::requested_range(). Falls back to series_catalog()'s own
	 *  'default' flags only when this user has never toggled anything yet (never saved != saved as
	 *  empty, same distinction requested_range() and selected_metrics() already make elsewhere). */
	public static function selected_series() {
		$uid = get_current_user_id();
		$saved = $uid ? get_user_meta( $uid, 'wcde_chart_series', true ) : '';
		if ( is_array( $saved ) ) { return $saved; }
		$catalog = self::series_catalog();
		return array_values( array_filter( array_keys( $catalog ), function ( $k ) use ( $catalog ) {
			return ! empty( $catalog[ $k ]['default'] );
		} ) );
	}

	/**
	 * The single series marked 'default' => true in series_catalog() -- the one source of truth
	 * for "what shows when nothing else was specified," used by both selected_series()'s own
	 * fallback above AND the scheduled email's embedded static chart image
	 * (WCDE_Email_Summary::send_digest()). Reading this dynamically instead of hardcoding the
	 * series key a second time in the email code is deliberate: changing series_catalog()'s
	 * 'default' flag (e.g. from 'sell_through' to 'sold_before_expiry') now updates the email's
	 * chart automatically, with nothing else to remember to keep in sync.
	 */
	public static function default_series_key() {
		foreach ( self::series_catalog() as $key => $def ) {
			if ( ! empty( $def['default'] ) ) { return $key; }
		}
		return 'sell_through'; // safety net only -- series_catalog() should always mark exactly one default
	}

	/** Same remembered-choice convention for the granularity dropdown. */
	public static function selected_granularity() {
		$uid = get_current_user_id();
		$saved = $uid ? get_user_meta( $uid, 'wcde_chart_granularity', true ) : '';
		return in_array( $saved, array( 'weekly', 'monthly' ), true ) ? $saved : 'daily';
	}

	/** Saves both chart preferences above from an AJAX request -- see WCDE_Reports_Chart::ajax_save_series(). */
	public static function save_chart_preferences( $series_keys, $granularity ) {
		$uid = get_current_user_id();
		if ( ! $uid ) { return; }
		$valid = array_keys( self::series_catalog() );
		update_user_meta( $uid, 'wcde_chart_series', array_values( array_intersect( (array) $series_keys, $valid ) ) );
		update_user_meta( $uid, 'wcde_chart_granularity', in_array( $granularity, array( 'weekly', 'monthly' ), true ) ? $granularity : 'daily' );
	}

	/**
	 * The same daily history as a CSV string (one row per day, one column per series), for the
	 * scheduled email's attachment -- real, usable raw numbers for whoever wants to do their own
	 * analysis (pivot tables, their own charts, etc.) beyond what the email's own embedded chart
	 * image shows. Pro columns excluded entirely when unlicensed, same "no license, no Pro data,
	 * anywhere leaving the admin screen" rule the Rankings CSV export already follows.
	 *
	 * $only_selected = true restricts the exported columns to this admin's current chart-toggle
	 * selection (selected_series()) -- used by the on-demand "Download CSV" button, so what you
	 * download matches what you were just looking at. Deliberately NOT the default: the scheduled
	 * email's own attachment calls this with the default false and must stay comprehensive
	 * regardless of any admin's toggle state, for two reasons -- (1) email delivery runs from
	 * WP-Cron with no "current user," so selected_series() would silently fall back to the bare
	 * catalog defaults there, quietly shrinking the attachment to one column; (2) even if it could
	 * read a real user's preference, the email's recipient isn't necessarily the admin who last
	 * touched the chart, so "whatever happened to be toggled" isn't a meaningful default for them.
	 */
	public static function to_csv_string( $from, $to, $only_selected = false ) {
		$payload = self::chart_payload( $from, $to );
		$catalog = self::series_catalog();
		$pro = wcde_is_pro();
		$selected = $only_selected ? self::selected_series() : null;

		$cols = array();
		foreach ( $catalog as $key => $def ) {
			if ( $def['pro'] && ! $pro ) { continue; }
			if ( null !== $selected && ! in_array( $key, $selected, true ) ) { continue; }
			$cols[ $key ] = $def;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- php://temp is an in-memory stream, not the filesystem; WP_Filesystem cannot open one, and fputcsv() below is what produces correctly quoted CSV.
		$fh = fopen( 'php://temp', 'w+' );
		$header = array( 'date' );
		foreach ( $cols as $def ) { $header[] = $def['label']; }
		fputcsv( $fh, $header );

		foreach ( $payload['labels'] as $i => $day ) {
			$line = array( $day );
			foreach ( $cols as $key => $def ) {
				$val = $payload['series'][ $key ][ $i ] ?? null;
				$line[] = ( null === $val ) ? '' : $val;
			}
			fputcsv( $fh, $line );
		}

		// Totals row -- a 'percent' column's total is a labelled "avg. X" string, not a plain
		// number; see series_totals()'s own docblock for why.
		$totals = self::series_totals( $payload['series'], $cols );
		$total_line = array( __( 'Total', 'tarkva-expiry-tracking-and-discount-engine' ) );
		foreach ( $cols as $key => $def ) {
			$val = $totals[ $key ] ?? null;
			$total_line[] = ( null === $val ) ? '' : $val;
		}
		fputcsv( $fh, $total_line );

		rewind( $fh );
		$csv = stream_get_contents( $fh );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the stream opened above; see that line's own note.
		fclose( $fh );
		return $csv;
	}

	/**
	 * On-demand download of the same daily history CSV the scheduled email attaches -- reachable
	 * directly from the Overview tab's own "Download CSV" button, not only by waiting for an email
	 * to arrive. Free (no license check): to_csv_string() already excludes Pro-only columns itself
	 * when unlicensed, same rule the Rankings CSV export follows. Unlike the email attachment, this
	 * respects the current admin's chart-toggle selection (to_csv_string()'s $only_selected) -- a
	 * direct download is a real "current user, current session" request, not a cron send to someone
	 * else, so "export what I'm looking at" is the more useful default here.
	 */
	public static function export_csv() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( esc_html__( 'Insufficient permissions.', 'tarkva-expiry-tracking-and-discount-engine' ) ); }
		check_admin_referer( 'wcde_history_export' );
		$from = isset( $_POST['from'] ) ? intval( wp_unslash( $_POST['from'] ) ) : 0;
		$to   = isset( $_POST['to'] ) ? intval( wp_unslash( $_POST['to'] ) ) : time();

		$csv = self::to_csv_string( $from, $to, true );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		$filename = class_exists( 'WCDE_Reports_Basic' ) ? WCDE_Reports_Basic::report_filename( __( 'Sales report', 'tarkva-expiry-tracking-and-discount-engine' ), $from, $to, 'csv' ) : 'sales-report.csv';
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV file body, not HTML; every field is escaped by fputcsv() and HTML escaping here would corrupt the download.
		echo $csv;
		exit;
	}
}

add_action( 'admin_post_wcde_history_export', array( 'WCDE_Reports_History', 'export_csv' ) );
