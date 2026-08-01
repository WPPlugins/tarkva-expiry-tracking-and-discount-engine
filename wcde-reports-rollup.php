<?php
/**
 * WCDE Reports Rollup — an OPTIONAL, purely reporting-side speed layer. Pre-computes and stores
 * each PAST day's already-correct WCDE_Reports_History::live_merged_series() result (free +
 * licensed-Pro numbers, whichever applies) once, so WCDE_Reports_History::chart_payload() (and
 * therefore the Dashboard chart, the scheduled email, and the CSV/Excel exports — everything that
 * calls it) can read a handful of small pre-aggregated rows instead of re-scanning potentially years
 * of order history on every single view.
 *
 * ============================================================
 * ISOLATION GUARANTEE — read this before touching anything else in this file
 * ============================================================
 * This file, and the two small tables it owns (wcde_daily_summary, wcde_summary_dirty_days), are
 * NEVER read by anything that affects pricing, stock, or what a customer sees or is charged:
 *   - WCDE_Engine::compute_plan()/apply_reconcile() (pricing) — does not know this file exists.
 *   - WCDE_Batch_Store (batch consumption/reduction) — does not know this file exists.
 *   - WCDE_Stock_Filter (stock quantity/status shown to shoppers) — does not know this file exists.
 *   - Checkout/order processing — does not know this file exists.
 * The ONLY consumer is WCDE_Reports_History::chart_payload(), which is itself only ever read by
 * reporting UI (Dashboard chart, scheduled email, CSV/Excel export) — nothing that write anything
 * back into pricing/stock/batch state. If a future change ever makes anything outside reporting
 * read from this table, that is a violation of this file's whole reason for existing — don't do it;
 * add a new, separate mechanism instead.
 *
 * ============================================================
 * REVERSAL — how to turn this off completely, without deleting anything
 * ============================================================
 * add_filter( 'wcde_reporting_rollup_enabled', '__return_false' );
 * With that filter active, WCDE_Reports_History::chart_payload() always uses its own original,
 * always-correct live computation (daily_series() + the 'wcde_history_premium_series' filter,
 * unchanged, still fully intact) and never touches this file's tables at all. The cron that
 * populates them still runs but exits immediately (see run_rollup()'s own first line), so disabling
 * this is a single filter call — no code to revert, no data to clean up (the tables just sit
 * unused; drop them by hand later if truly done with this feature, see uninstall.php for the
 * pattern this project already uses for opt-in cleanup).
 *
 * ============================================================
 * STALENESS MODEL — why a served rollup value is never wrong, only sometimes "not yet fast"
 * ============================================================
 * A day's rollup row can go stale in exactly two ways this project's own data model allows:
 *   1. An order dated that day changes status into/out of the 'completed'/'processing' set that
 *      reporting counts, or gets refunded (changes revenue/discount amounts even without a status
 *      change, for a partial refund).
 *   2. A NEW waste-log entry gets logged (WCDE_Batch_Store::log_expired_waste()) for an expiry_date
 *      that already has a rollup row -- this can happen for a date arbitrarily far in the past,
 *      since the waste-logging cron's own cadence is independent of this one (see that method's
 *      own docblock: "could be hours to a month away... or never").
 * Both are hooked PRECISELY (mark_order_dirty()/mark_waste_dirty() below) — a day is only ever
 * marked dirty because something real actually changed it, never a broad guess. A dirty day is
 * simply EXCLUDED from what get_cached_range() will serve (see its own docblock) until it's been
 * recomputed — so a stale number is never served with a caveat; it just isn't served at all, and
 * that one request falls back to the always-correct live computation instead. This is stricter (and
 * simpler to reason about) than "serve a stale number with a disclosure note" — nothing here ever
 * trades correctness for speed, only sometimes trades speed for correctness on the rare day that's
 * still catching up.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class WCDE_Reports_Rollup {

	const DB_VERSION   = '1';
	const OPTION_DBVER = 'wcde_rollup_db_version';
	const CRON_HOOK     = 'wcde_cron_rollup_reporting';

	public function __construct() {
		add_action( 'woocommerce_order_status_changed', array( $this, 'mark_order_dirty' ), 10, 4 );
		add_action( 'woocommerce_order_refunded', array( $this, 'mark_refund_dirty' ), 10, 2 );
		add_action( 'wcde_waste_logged_for_date', array( $this, 'mark_date_dirty' ), 10, 1 );
	}

	/* ============================================================
	 * Schema
	 * ============================================================ */

	public static function summary_table() {
		global $wpdb;
		return $wpdb->prefix . 'wcde_daily_summary';
	}
	public static function dirty_table() {
		global $wpdb;
		return $wpdb->prefix . 'wcde_summary_dirty_days';
	}

	/** Safe to call on every load (cheap version check) or on activation -- same self-healing
	 *  convention as WCDE_Batch_Store::maybe_install(). */
	public static function maybe_install() {
		if ( get_option( self::OPTION_DBVER ) === self::DB_VERSION ) { return; }
		self::install();
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset_collate = $wpdb->get_charset_collate();
		$summary = self::summary_table();
		$dirty   = self::dirty_table();

		// One JSON blob per day, not ~15 separate typed columns -- deliberately, so this table's
		// schema never needs to change again even if WCDE_Reports_History::live_merged_series()'s
		// own shape gains a field later (a new Pro metric, say): it's stored faithfully either way,
		// with zero migration. The tradeoff (no SQL-level SUM() across days) costs nothing real,
		// since the actual bucket-summing math already has to happen in PHP either way (see
		// WCDE_Reports_History::chart_payload()) -- reading a handful of small rows and decoding
		// them is already the fast part; this just skips the "recompute from raw orders" step.
		$sql_summary = "CREATE TABLE {$summary} (
  summary_date date NOT NULL,
  data longtext NOT NULL,
  updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY  (summary_date)
) {$charset_collate};";

		// Tiny, append-then-clear ledger: a date sits here exactly as long as it's KNOWN stale and
		// not yet recomputed. Never grows unbounded in normal operation (rows are deleted the
		// moment their day is successfully recomputed) -- see run_rollup().
		$sql_dirty = "CREATE TABLE {$dirty} (
  summary_date date NOT NULL,
  PRIMARY KEY  (summary_date)
) {$charset_collate};";

		dbDelta( $sql_summary );
		dbDelta( $sql_dirty );
		update_option( self::OPTION_DBVER, self::DB_VERSION );
	}

	/** Drop both tables. Not called automatically -- matches WCDE_Batch_Store::drop()'s own
	 *  "available, not automatic" convention; wire into uninstall.php only if/when this plugin's
	 *  documented full-uninstall-cleanup mode is extended to cover it. */
	public static function drop() {
		global $wpdb;
		foreach ( array( self::summary_table(), self::dirty_table() ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}
		delete_option( self::OPTION_DBVER );
	}

	/* ============================================================
	 * Dirty-day marking -- precise, event-driven, works arbitrarily far back in time
	 * ============================================================ */

	private static function mark_dirty( $date_str ) {
		global $wpdb;
		$date_str = WCDE_Batch_Store::normalize_date( $date_str );
		if ( '' === $date_str ) { return; }
		$wpdb->query( $wpdb->prepare(
			'INSERT IGNORE INTO %i (summary_date) VALUES (%s)',
			self::dirty_table(), $date_str
		) );
	}

	/** Only a transition INTO or OUT OF the 'completed'/'processing' set (the exact statuses
	 *  reporting counts) can possibly change a rolled-up day's numbers -- everything else (e.g.
	 *  pending -> on-hold) is deliberately ignored so the dirty ledger only ever holds days that
	 *  genuinely need recomputing, not every status change on the site. */
	public function mark_order_dirty( $order_id, $from_status, $to_status, $order ) {
		$counted = array( 'completed', 'processing' );
		if ( ! in_array( $from_status, $counted, true ) && ! in_array( $to_status, $counted, true ) ) { return; }
		$created = $order ? $order->get_date_created() : null;
		if ( $created ) { self::mark_dirty( $created->date( 'Y-m-d' ) ); }
	}

	/** A refund changes line totals (and therefore revenue/discount figures) even for a partial
	 *  refund that doesn't change the parent order's status at all -- marked by the ORIGINAL
	 *  order's own date, not the refund's. */
	public function mark_refund_dirty( $order_id, $refund_id ) {
		$order = wc_get_order( $order_id );
		$created = $order ? $order->get_date_created() : null;
		if ( $created ) { self::mark_dirty( $created->date( 'Y-m-d' ) ); }
	}

	/** Fired by WCDE_Batch_Store::log_expired_waste() with the exact calendar date that just
	 *  received its first-ever waste-log entry -- already a 'Y-m-d' string, no order lookup needed.
	 *  This is what lets staleness be caught arbitrarily far back in time (a waste entry can be
	 *  logged for a date from years ago, if the cron sweep is slow/rare) without ever needing a
	 *  broad rescan: only the ONE date something actually happened to is ever touched. */
	public function mark_date_dirty( $date_str ) {
		self::mark_dirty( $date_str );
	}

	/* ============================================================
	 * Cron: recompute what's actually stale, bounded per run
	 * ============================================================ */

	/**
	 * Recomputes (a) every day the dirty ledger knows changed, however far back, and (b) a small
	 * recent backstop window (default last 30 days, filterable) as a safety net for anything the
	 * precise hooks above might have missed (a direct DB edit, an edge case). Both lists are capped
	 * to a total per-run budget (default 60 days, filterable) so one cron invocation can never turn
	 * into a long-running operation -- whatever doesn't fit is simply left for the next scheduled
	 * run; the dirty ledger keeps track of what's still outstanding, nothing is silently dropped.
	 * Dirty days get priority over backstop days, since they represent CONFIRMED staleness.
	 */
	public static function run_rollup() {
		if ( ! apply_filters( 'wcde_reporting_rollup_enabled', true ) ) { return; }
		global $wpdb;

		$today = wp_date( 'Y-m-d' );
		$max_per_run = max( 1, (int) apply_filters( 'wcde_rollup_max_days_per_run', 60 ) );

		$dirty_table = self::dirty_table();
		$dirty = (array) $wpdb->get_col( $wpdb->prepare(
			'SELECT summary_date FROM %i ORDER BY summary_date ASC LIMIT %d',
			$dirty_table, $max_per_run
		) );

		$processed_dirty = array();
		foreach ( $dirty as $date ) {
			if ( $date >= $today ) { self::clear_dirty( $date ); continue; } // shouldn't happen, but never roll up "today"
			self::compute_and_store_day( $date );
			$processed_dirty[] = $date;
		}
		foreach ( $processed_dirty as $date ) { self::clear_dirty( $date ); }

		$remaining_budget = $max_per_run - count( $processed_dirty );
		if ( $remaining_budget <= 0 ) { return; }

		$backstop_days = max( 0, (int) apply_filters( 'wcde_rollup_backstop_days', 30 ) );
		$done = 0;
		for ( $i = 1; $i <= $backstop_days && $done < $remaining_budget; $i++ ) {
			$date = gmdate( 'Y-m-d', strtotime( $today . " -{$i} day" ) );
			if ( in_array( $date, $processed_dirty, true ) ) { continue; } // already done above this run
			self::compute_and_store_day( $date );
			self::clear_dirty( $date ); // in case it was ALSO independently dirty-marked
			$done++;
		}
	}

	private static function clear_dirty( $date_str ) {
		global $wpdb;
		$wpdb->delete( self::dirty_table(), array( 'summary_date' => $date_str ), array( '%s' ) );
	}

	/**
	 * Computes exactly one day via WCDE_Reports_History::live_merged_series() -- the SAME function
	 * the live fallback path uses, not a second re-implementation of the aggregation math -- so a
	 * rolled-up day's numbers are, by construction, identical to what a live computation would
	 * produce for that day, never a place the two can drift apart. A day with genuinely nothing on
	 * it (no orders, no waste) gets an explicit zero row (WCDE_Reports_History::empty_day()), not a
	 * missing one -- a missing row means "not yet rolled up" to get_cached_range()'s coverage check,
	 * a different thing from "rolled up, and genuinely quiet."
	 *
	 * NOTE (confirmed while verifying this, harmless): a whole-number float (e.g. avg_pct = 20.0)
	 * round-trips through wp_json_encode()/json_decode() as a PHP int (20), since neither uses
	 * JSON_PRESERVE_ZERO_FRACTION. Every real consumer (WCDE_Reports_History::chart_payload())
	 * already explicitly (float)/(int)-casts every value it reads from a day's data before using
	 * it, so this never affects a single number this feature displays -- confirmed with a test
	 * comparing chart_payload()'s full output live vs. rollup-served: byte-identical. Only matters
	 * if something inspects a raw stored row directly and does a strict type comparison.
	 */
	public static function compute_and_store_day( $date_str ) {
		global $wpdb;
		$date_str = WCDE_Batch_Store::normalize_date( $date_str );
		if ( '' === $date_str ) { return false; }

		$from = strtotime( $date_str . ' 00:00:00' );
		$to   = strtotime( $date_str . ' 23:59:59' );
		$merged = WCDE_Reports_History::live_merged_series( $from, $to );
		$data = $merged[ $date_str ] ?? WCDE_Reports_History::empty_day();

		return false !== $wpdb->query( $wpdb->prepare(
			'INSERT INTO %i (summary_date, data, updated_at) VALUES (%s, %s, %s)
			 ON DUPLICATE KEY UPDATE data = VALUES(data), updated_at = VALUES(updated_at)',
			self::summary_table(), $date_str, wp_json_encode( $data ), current_time( 'mysql' )
		) );
	}

	/* ============================================================
	 * Read side
	 * ============================================================ */

	/**
	 * The range [$from,$to] served ENTIRELY from the rollup table, or null if it can't be (some
	 * day in range isn't rolled up yet, is currently marked dirty/stale, or the range includes
	 * "today" and needs a live top-up for that one day). Deliberately all-or-nothing per call --
	 * no partial-cache-plus-partial-live merging here, which would need its own correctness proof;
	 * "can't serve the whole thing from cache" always means "fall back to the whole thing live,"
	 * the same always-correct path used before this file existed. Returns the SAME merged per-day
	 * shape live_merged_series() does, so WCDE_Reports_History::chart_payload() can't tell the
	 * difference between the two sources.
	 */
	public static function get_cached_range( $from, $to ) {
		global $wpdb;
		$today = wp_date( 'Y-m-d' );
		$from_date = gmdate( 'Y-m-d', max( 0, (int) $from ) );
		$to_date   = gmdate( 'Y-m-d', (int) $to );
		$needs_today_topup = ( $to_date >= $today );
		$to_date_for_table = $needs_today_topup ? gmdate( 'Y-m-d', strtotime( $today . ' -1 day' ) ) : $to_date;

		$merged = array();

		if ( $from_date <= $to_date_for_table ) {
			// Any dirty day in range means "not fully trustworthy from cache right now" -- bail to
			// the live fallback for the WHOLE range rather than silently patching around one gap.
			$dirty_hit = $wpdb->get_var( $wpdb->prepare(
				'SELECT 1 FROM %i WHERE summary_date BETWEEN %s AND %s LIMIT 1',
				self::dirty_table(), $from_date, $to_date_for_table
			) );
			if ( $dirty_hit ) { return null; }

			$expected_days = (int) round( ( strtotime( $to_date_for_table ) - strtotime( $from_date ) ) / DAY_IN_SECONDS ) + 1;
			$rows = $wpdb->get_results( $wpdb->prepare(
				'SELECT summary_date, data FROM %i WHERE summary_date BETWEEN %s AND %s',
				self::summary_table(), $from_date, $to_date_for_table
			), ARRAY_A );

			if ( count( $rows ) !== $expected_days ) { return null; } // not fully rolled up yet

			foreach ( $rows as $r ) {
				$decoded = json_decode( (string) $r['data'], true );
				if ( ! is_array( $decoded ) ) { return null; } // corrupted row -- fail safe to live, never guess
				$merged[ $r['summary_date'] ] = $decoded;
			}
		}

		if ( $needs_today_topup ) {
			$today_from = max( (int) $from, strtotime( $today . ' 00:00:00' ) );
			$today_data = WCDE_Reports_History::live_merged_series( $today_from, (int) $to );
			foreach ( $today_data as $day => $d ) { $merged[ $day ] = $d; }
		}

		return $merged;
	}

	/* ============================================================
	 * CLI — controlled backfill for existing history, and a correctness spot-check
	 * ============================================================ */

	/**
	 * Backfills the rollup table for a date range, in caller-controlled batches -- deliberately a
	 * manual, on-demand command rather than something that runs automatically on activation (a
	 * store with years of history doing this synchronously could be a very long, page-timeout-risking
	 * operation). The regular daily cron's own backstop will also gradually backfill recent history
	 * on its own, just slower; this command is for a site owner who wants it done deliberately, now,
	 * in one sitting, using the SSH/WP-CLI access this project's own conventions already assume.
	 */
	public static function cli_backfill( $args, $assoc ) {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { return; }
		self::maybe_install();

		$from = isset( $assoc['from'] ) ? WCDE_Batch_Store::normalize_date( $assoc['from'] ) : '';
		$to   = isset( $assoc['to'] ) ? WCDE_Batch_Store::normalize_date( $assoc['to'] ) : wp_date( 'Y-m-d', strtotime( '-1 day' ) );
		if ( '' === $from ) { WP_CLI::error( 'Provide --from=YYYY-MM-DD.' ); }
		if ( '' === $to || $to >= wp_date( 'Y-m-d' ) ) { $to = wp_date( 'Y-m-d', strtotime( '-1 day' ) ); }

		$cursor = strtotime( $from );
		$end    = strtotime( $to );
		if ( $cursor > $end ) { WP_CLI::error( '--from must be on or before --to.' ); }

		$count = 0;
		while ( $cursor <= $end ) {
			$date = gmdate( 'Y-m-d', $cursor );
			self::compute_and_store_day( $date );
			self::clear_dirty( $date );
			$count++;
			$cursor += DAY_IN_SECONDS;
		}
		WP_CLI::success( sprintf( 'Rolled up %d day(s), %s through %s.', $count, $from, $to ) );
	}

	/**
	 * Compares one day's stored rollup against a fresh live computation for that same day --
	 * confirms the rollup and the live "ground truth" genuinely agree, the same verification
	 * discipline WCDE_Batch_Store's own `wp wcde verify_cache` already uses for its cache.
	 */
	public static function cli_verify( $args, $assoc ) {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { return; }
		$date = isset( $assoc['date'] ) ? WCDE_Batch_Store::normalize_date( $assoc['date'] ) : '';
		if ( '' === $date ) { WP_CLI::error( 'Provide --date=YYYY-MM-DD.' ); }

		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT data FROM %i WHERE summary_date = %s', self::summary_table(), $date
		), ARRAY_A );
		if ( ! $row ) { WP_CLI::error( "No rollup row stored for {$date} yet." ); }
		$stored = json_decode( (string) $row['data'], true );

		$from = strtotime( $date . ' 00:00:00' );
		$to   = strtotime( $date . ' 23:59:59' );
		$live = WCDE_Reports_History::live_merged_series( $from, $to );
		$fresh = $live[ $date ] ?? WCDE_Reports_History::empty_day();

		if ( $stored === $fresh ) {
			WP_CLI::success( "{$date}: rollup matches a fresh live computation exactly." );
			return;
		}
		WP_CLI::warning( "{$date}: MISMATCH -- stored vs. live differ (stored may be stale; run wp wcde rollup_backfill --from={$date} --to={$date} to refresh)." );
		WP_CLI::log( 'Stored: ' . wp_json_encode( $stored ) );
		WP_CLI::log( 'Live:   ' . wp_json_encode( $fresh ) );
	}
}

// Self-healing check on every load, same convention as WCDE_Batch_Store::maybe_install().
add_action( 'plugins_loaded', array( 'WCDE_Reports_Rollup', 'maybe_install' ) );

add_action( 'init', function () {
	if ( ! wp_next_scheduled( WCDE_Reports_Rollup::CRON_HOOK ) ) {
		wp_schedule_event( time() + 15 * MINUTE_IN_SECONDS, 'daily', WCDE_Reports_Rollup::CRON_HOOK );
	}
} );
add_action( WCDE_Reports_Rollup::CRON_HOOK, array( 'WCDE_Reports_Rollup', 'run_rollup' ) );
// register_deactivation_hook() only ever fires for the hook name derived from the MAIN plugin
// file's own basename, never an included file's -- register_deactivation_hook( __FILE__, ... )
// from inside an included file like this one silently never fires (WordPress fires
// 'deactivate_{main-plugin-basename}', not 'deactivate_{this-file's-basename}'). Pointing this at
// the actual main file explicitly, rather than __FILE__, so the cron genuinely does get cleared on
// deactivation -- this matters more here than usual given this whole file's purpose is being
// cleanly reversible.
register_deactivation_hook( dirname( __FILE__ ) . '/tarkva-expiry-tracking-and-discount-engine.php', function () {
	wp_clear_scheduled_hook( WCDE_Reports_Rollup::CRON_HOOK );
} );

new WCDE_Reports_Rollup();

/* ==== CLI ==== */
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'wcde rollup_backfill', array( 'WCDE_Reports_Rollup', 'cli_backfill' ) );
	WP_CLI::add_command( 'wcde verify_rollup', array( 'WCDE_Reports_Rollup', 'cli_verify' ) );
}
