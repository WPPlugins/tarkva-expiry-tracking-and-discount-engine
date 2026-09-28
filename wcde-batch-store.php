<?php
/**
 * WCDE Batch Store — native in-house expiry/batch storage.
 *
 * Unit 1 of Phase B: schema, atomic CRUD, and a re-runnable importer that mirrors
 * the batch tables. Touches NO orders or front-end directly.
 *
 * Tables (created via dbDelta on install()):
 *   {prefix}wcde_batches      — one row per (product, expiry_date); qty may be negative.
 *   {prefix}wcde_consumption  — per-order-line ledger for refund-safe restock (used in Unit 2).
 *
 * Back-office module: strings are plain English by design (no text domain wrapping).
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class WCDE_Batch_Store {

	/** Bump when the schema changes so install() re-runs dbDelta. */
	const DB_VERSION   = '2';
	const OPTION_DBVER = 'wcde_batch_db_version';

	/**
	 * When waste tracking became trustworthy on THIS site (unix timestamp, set once, never
	 * updated). Reporting needs this because sales data reads the store's entire order history
	 * while waste data only exists from when this plugin started logging it — comparing the two
	 * over a period that predates this moment silently inflates sell-through/waste-rate figures
	 * (a product sold out long before install would otherwise show a false 100% sell-through, 0%
	 * waste, since no waste record could possibly exist for it).
	 *
	 * DEFAULT VALUE: on a store that already has real batch/waste rows on file, the default is the
	 * EARLIEST timestamp actually found across wcde_batches/wcde_waste_log/wcde_consumption — real
	 * historical evidence tracking was already active, not the moment this option happens to get
	 * created. Setting it to `time()` unconditionally on an EXISTING, already-active store would mean
	 * "right now, the exact moment this ran," making almost every historical sale look uncovered
	 * overnight and collapsing sell-through toward 0% instantly. Only a genuinely empty site (nothing
	 * in any of those three tables yet) gets `time()`, since "now" is the honest answer there — there
	 * is no history to protect. See earliest_known_activity_ts(), tracking_since(), and the clamping
	 * logic in WCDE_Reports_Basic.
	 */
	const TRACKING_SINCE_OPTION = 'wcde_waste_tracking_since';

	/** Unix timestamp from which waste data is complete on this site (see TRACKING_SINCE_OPTION). */
	public static function tracking_since() {
		return (int) get_option( self::TRACKING_SINCE_OPTION, 0 );
	}

	/**
	 * The earliest real evidence that batch/waste tracking was already active on this site, or null
	 * if none of the three relevant tables have any rows yet (a genuinely fresh install). Checked
	 * with a table-existence guard first since this can run before install() has ever created these
	 * tables on a brand-new activation. Timestamps are treated as UTC, matching this project's own
	 * convention elsewhere for raw generated timestamps (e.g. WCDEA_Backups::file_timestamp() uses
	 * gmmktime()) -- a few hours of timezone slop doesn't matter for a coarse "since" boundary.
	 */
	private static function earliest_known_activity_ts() {
		global $wpdb;
		$earliest = null;
		foreach ( array(
			array( self::batches_table(), 'updated_at' ),
			array( self::waste_log_table(), 'logged_at' ),
			array( self::consumption_table(), 'created_at' ),
		) as list( $table, $column ) ) {
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) { continue; }
			$ts = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(%i) FROM %i', $column, $table ) );
			if ( ! $ts ) { continue; }
			$unix = strtotime( $ts . ' UTC' );
			if ( $unix && ( null === $earliest || $unix < $earliest ) ) { $earliest = $unix; }
		}
		return $earliest;
	}

	/**
	 * Per-request cache of get_batches() results, keyed by product ID. Populated one product at a
	 * time by get_batches() itself, or all at once by warm_batches() for a bulk pass.
	 *
	 * INVARIANT: any method that writes to the batches table MUST call invalidate_cache() for the
	 * affected product ID afterward, so a later get_batches() call (same request or a future one)
	 * can never return a stale snapshot. set_batches()/add_batch()/reduce()/delete_product() all do
	 * this already — keep that true for any new write path added here.
	 */
	private static $batches_cache = array();

	public static function batches_table() {
		global $wpdb;
		return $wpdb->prefix . 'wcde_batches';
	}
	public static function consumption_table() {
		global $wpdb;
		return $wpdb->prefix . 'wcde_consumption';
	}
	public static function waste_log_table() {
		global $wpdb;
		return $wpdb->prefix . 'wcde_waste_log';
	}

	/* ============================================================
	 * Schema
	 * ============================================================ */

	/** Create/upgrade tables. Safe to call on every load (cheap version check) or on activation. */
	public static function maybe_install() {
		// Set-once waste-coverage marker (see TRACKING_SINCE_OPTION). Checked here, not inside
		// install(), because an already-current install (DB version matches) still needs it set the
		// first time it loads the version that introduced it. add_option() never overwrites.
		// Defaults to real historical evidence (earliest_known_activity_ts()) when this is an
		// already-active store, not "right now" -- see TRACKING_SINCE_OPTION's own docblock for why
		// that distinction matters.
		if ( false === get_option( self::TRACKING_SINCE_OPTION, false ) ) {
			add_option( self::TRACKING_SINCE_OPTION, self::earliest_known_activity_ts() ?? time() );
		}
		if ( get_option( self::OPTION_DBVER ) === self::DB_VERSION ) {
			return;
		}
		self::install();
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$batches         = self::batches_table();
		$consumption     = self::consumption_table();
		$waste_log       = self::waste_log_table();

		// NOTE: dbDelta is picky — two spaces after PRIMARY KEY, one field per line, KEY not INDEX.
		$sql_batches = "CREATE TABLE {$batches} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  product_id bigint(20) unsigned NOT NULL,
  expiry_date date NOT NULL,
  qty int(11) NOT NULL DEFAULT 0,
  updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY  (id),
  UNIQUE KEY product_date (product_id,expiry_date),
  KEY product_id (product_id),
  KEY expiry_date (expiry_date)
) {$charset_collate};";

		$sql_consumption = "CREATE TABLE {$consumption} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_item_id bigint(20) unsigned NOT NULL,
  product_id bigint(20) unsigned NOT NULL,
  expiry_date date DEFAULT NULL,
  qty_consumed int(11) NOT NULL DEFAULT 0,
  qty_restocked int(11) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY  (id),
  KEY order_item_id (order_item_id),
  KEY product_id (product_id)
) {$charset_collate};";

		// Permanent, append-only snapshot of confirmed waste (see log_expired_waste() below) — a
		// separate table from wcde_batches, deliberately, since the whole point is surviving a
		// store owner later deleting or emptying the LIVE batch row during routine housekeeping.
		$sql_waste_log = "CREATE TABLE {$waste_log} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  product_id bigint(20) unsigned NOT NULL,
  expiry_date date NOT NULL,
  qty_wasted int(11) NOT NULL DEFAULT 0,
  logged_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY  (id),
  UNIQUE KEY product_date (product_id,expiry_date),
  KEY expiry_date (expiry_date)
) {$charset_collate};";

		dbDelta( $sql_batches );
		dbDelta( $sql_consumption );
		dbDelta( $sql_waste_log );

		update_option( self::OPTION_DBVER, self::DB_VERSION );
	}

	/**
	 * Snapshots any batch that has now passed its sellable deadline with qty > 0 remaining into
	 * the permanent waste log, so "Unsold at expiry" reporting survives a store owner later
	 * deleting or emptying old expired batch rows — a real, expected admin action. The UNIQUE
	 * KEY(product_id, expiry_date) + INSERT IGNORE means each batch is only ever logged once, at
	 * whatever qty it had the first time this ran after crossing into "expired" — later edits to
	 * (or deletion of) the live row never change the logged snapshot. Called from the periodic
	 * cron sweep (see WCDE_Automation::run_cron()), so its freshness is bounded by whatever
	 * schedule is configured there — including never, if that schedule is set to "No schedule."
	 *
	 * @param int $product_id Optional. Scopes the sweep to one product's (or variation's) own live
	 *   batches instead of the whole catalog — used by delete_product() so a single product being
	 *   deleted (or bulk-deleted) never triggers a full-catalog scan. 0 (default) sweeps everything,
	 *   the same full pass the periodic cron has always run.
	 */
	public static function log_expired_waste( $product_id = 0 ) {
		global $wpdb;
		$engine = isset( $GLOBALS['wcde_engine'] ) ? $GLOBALS['wcde_engine'] : null;
		if ( ! $engine ) { return; }

		$bt = self::batches_table();
		$wt = self::waste_log_table();
		$product_id = (int) $product_id;
		$rows = $product_id > 0
			? $wpdb->get_results( $wpdb->prepare( 'SELECT product_id, expiry_date, qty FROM %i WHERE qty > 0 AND product_id = %d', $bt, $product_id ), ARRAY_A )
			: $wpdb->get_results( $wpdb->prepare( 'SELECT product_id, expiry_date, qty FROM %i WHERE qty > 0', $bt ), ARRAY_A );

		// Tracks which calendar dates actually received a NEW waste-log row this pass (deduped --
		// several products can expire on the same date). Purely additive: existing INSERT IGNORE
		// logic/behavior is completely unchanged, this just observes its own return value ($wpdb
		// ->query() returns the affected-row count for an INSERT, 0 when IGNORE skipped a
		// duplicate, 1 when a row was genuinely new) so a listener (the optional reporting rollup,
		// see wcde-reports-rollup.php) can know precisely which day-level caches need invalidating
		// -- a date arbitrarily far in the past, since this cron sweep's own cadence is independent
		// of anything else. Usually a no-op: most calls to this method find nothing newly expired.
		$newly_logged_dates = array();
		foreach ( (array) $rows as $r ) {
			$pid = (int) $r['product_id'];
			$type = $engine->get_expiry_type( $pid );
			if ( ! $type ) { continue; }
			if ( WCDE_Dates::days_until( $r['expiry_date'], $engine->grace_for( $type ) ) >= 0 ) { continue; } // not past its window yet
			$inserted = $wpdb->query( $wpdb->prepare(
				'INSERT IGNORE INTO %i (product_id, expiry_date, qty_wasted) VALUES (%d, %s, %d)',
				$wt, $pid, $r['expiry_date'], (int) $r['qty']
			) );
			if ( $inserted ) { $newly_logged_dates[ $r['expiry_date'] ] = true; }
		}

		if ( $newly_logged_dates ) {
			foreach ( array_keys( $newly_logged_dates ) as $date ) {
				do_action( 'wcde_waste_logged_for_date', $date );
			}
		}
	}

	/** Drop tables (for a clean uninstall/rollback). Not called automatically. */
	public static function drop() {
		global $wpdb;
		foreach ( array( self::batches_table(), self::consumption_table(), self::waste_log_table() ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}
		delete_option( self::OPTION_DBVER );
	}

	/* ============================================================
	 * Read API
	 * ============================================================ */

	/**
	 * All batches for a product, earliest date first.
	 * @return array<int,array{date:string,qty:int}>  date as 'Y-m-d'
	 */
	public static function get_batches( $product_id ) {
		$product_id = (int) $product_id;
		if ( isset( self::$batches_cache[ $product_id ] ) ) {
			return self::$batches_cache[ $product_id ];
		}

		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT expiry_date, qty FROM %i WHERE product_id = %d ORDER BY expiry_date ASC',
				self::batches_table(), $product_id
			),
			ARRAY_A
		);
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array( 'date' => $r['expiry_date'], 'qty' => (int) $r['qty'] );
		}
		self::$batches_cache[ $product_id ] = $out;
		return $out;
	}

	/**
	 * Bulk-fetch batches for many products at once (chunked so no single query is unbounded),
	 * warming the cache so subsequent get_batches() calls for these IDs cost nothing. Every
	 * requested ID gets a cache entry even when it has zero batch rows — see WCDE_Bulk_Cache::fill()
	 * for why that matters.
	 */
	public static function warm_batches( array $product_ids ) {
		$ids = array_values( array_unique( array_map( 'intval', $product_ids ) ) );
		if ( ! $ids ) { return; }

		global $wpdb;
		$table   = self::batches_table();
		$grouped = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$in   = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in is a generated list of %d placeholders, one per ID; the IDs themselves are bound below.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT product_id, expiry_date, qty FROM %i WHERE product_id IN ({$in}) ORDER BY product_id ASC, expiry_date ASC",
					array_merge( array( $table ), $chunk )
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			foreach ( (array) $rows as $r ) {
				$pid = (int) $r['product_id'];
				if ( ! isset( $grouped[ $pid ] ) ) { $grouped[ $pid ] = array(); }
				$grouped[ $pid ][] = array( 'date' => $r['expiry_date'], 'qty' => (int) $r['qty'] );
			}
		}

		WCDE_Bulk_Cache::fill( self::$batches_cache, $ids, $grouped, array() );
	}

	/** Drop one product's cached batches. Call after any write to the batches table for that ID. */
	private static function invalidate_cache( $product_id ) {
		unset( self::$batches_cache[ (int) $product_id ] );
	}

	/** Drop the entire cache. Used by the `wp wcde verify_cache` self-check to force ground truth. */
	public static function clear_cache() {
		self::$batches_cache = array();
	}

	/** Only batches with positive stock, earliest first. */
	public static function get_live_batches( $product_id ) {
		return array_values( array_filter( self::get_batches( $product_id ), function ( $b ) {
			return $b['qty'] > 0;
		} ) );
	}

	/** Number of in-stock (qty>0) batches — for "price split possible" checks. */
	public static function live_batch_count( $product_id ) {
		$product_id = (int) $product_id;
		if ( isset( self::$batches_cache[ $product_id ] ) ) {
			$n = 0;
			foreach ( self::$batches_cache[ $product_id ] as $b ) { if ( $b['qty'] > 0 ) { $n++; } }
			return $n;
		}
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE product_id = %d AND qty > 0',
				self::batches_table(), $product_id
			)
		);
	}

	/** Sum of all batch quantities (can be negative). */
	public static function total_qty( $product_id ) {
		$product_id = (int) $product_id;
		if ( isset( self::$batches_cache[ $product_id ] ) ) {
			$sum = 0;
			foreach ( self::$batches_cache[ $product_id ] as $b ) { $sum += (int) $b['qty']; }
			return $sum;
		}
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COALESCE(SUM(qty),0) FROM %i WHERE product_id = %d',
				self::batches_table(), $product_id
			)
		);
	}

	/**
	 * Earliest positive-qty batch still within its sellable window.
	 * $grace mirrors WCDE: best-before +14 (sellable past date), use-by -3 (pulled early).
	 * @return array{date:string,qty:int}|null
	 */
	public static function front_batch( $product_id, $grace = null ) {
		$live = self::get_live_batches( $product_id );
		if ( ! $live ) { return null; }
		if ( null === $grace ) { return $live[0]; }

		foreach ( $live as $b ) {
			// Batch is sellable while its (grace-shifted) deadline hasn't passed yet.
			if ( WCDE_Dates::days_until( $b['date'], $grace ) >= 0 ) { return $b; }
		}
		return null;
	}

	/* ============================================================
	 * Write API (atomic where it matters)
	 * ============================================================ */

	/**
	 * Replace ALL batches for a product (used by admin save and importer).
	 * @param array $batches array of ['date'=>'Y-m-d','qty'=>int]
	 */
	/** @return bool false if any statement failed (transaction rolled back; nothing partially applied). */
	public static function set_batches( $product_id, array $batches ) {
		global $wpdb;
		$product_id = (int) $product_id;
		$table      = self::batches_table();

		$wpdb->query( 'START TRANSACTION' );

		if ( false === $wpdb->delete( $table, array( 'product_id' => $product_id ), array( '%d' ) ) ) {
			$wpdb->query( 'ROLLBACK' );
			return false;
		}

		foreach ( $batches as $b ) {
			$date = self::normalize_date( $b['date'] ?? '' );
			if ( '' === $date ) { continue; }
			$qty = isset( $b['qty'] ) && is_numeric( $b['qty'] ) ? (int) $b['qty'] : 0;
			// ON DUPLICATE guards against a product string that lists the same date twice.
			$ok = $wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (product_id, expiry_date, qty) VALUES (%d, %s, %d)
					 ON DUPLICATE KEY UPDATE qty = qty + VALUES(qty)',
					$table, $product_id, $date, $qty
				)
			);
			if ( false === $ok ) {
				$wpdb->query( 'ROLLBACK' );
				return false;
			}
		}
		$wpdb->query( 'COMMIT' );
		self::invalidate_cache( $product_id );
		return true;
	}

	/** Add (or merge) a single batch. Positive or negative qty. */
	public static function add_batch( $product_id, $date, $qty ) {
		global $wpdb;
		$date = self::normalize_date( $date );
		if ( '' === $date ) { return false; }
		$table = self::batches_table();
		$ok = false !== $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (product_id, expiry_date, qty) VALUES (%d, %s, %d)
				 ON DUPLICATE KEY UPDATE qty = qty + VALUES(qty)',
				$table, (int) $product_id, $date, (int) $qty
			)
		);
		if ( $ok ) { self::invalidate_cache( $product_id ); }
		return $ok;
	}

	/**
	 * Atomically reduce a specific batch (single UPDATE, race-safe):
	 * the decrement happens in a single UPDATE, so concurrent orders can't lose writes.
	 * @return int rows affected (0 if the batch row didn't exist)
	 */
	public static function reduce( $product_id, $date, $qty ) {
		global $wpdb;
		$date = self::normalize_date( $date );
		if ( '' === $date || (int) $qty <= 0 ) { return 0; }
		$table = self::batches_table();
		$affected = (int) $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET qty = qty - %d WHERE product_id = %d AND expiry_date = %s',
				$table, (int) $qty, (int) $product_id, $date
			)
		);
		if ( $affected > 0 ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE product_id = %d AND expiry_date = %s AND qty <= 0', $table, (int) $product_id, $date ) );
			self::invalidate_cache( $product_id );
		}
		return $affected;
	}

	/** Remove every sold-out (qty <= 0) batch row. A refund recreates a row from the ledger if needed. */
	public static function purge_empty_batches() {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT product_id FROM %i WHERE qty <= 0', self::batches_table() ) );
		if ( ! $ids ) { return 0; }
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE qty <= 0', self::batches_table() ) );
		foreach ( $ids as $pid ) { self::invalidate_cache( (int) $pid ); }
		return count( $ids );
	}

	/** Whether this product has, or has ever had, a batch: a live row, a sale from one, or logged waste. */
	public static function has_batch_history( $product_id ) {
		$product_id = (int) $product_id;
		if ( ! $product_id ) { return false; }
		if ( self::get_batches( $product_id ) ) { return true; }
		global $wpdb;
		if ( $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE product_id = %d LIMIT 1', self::consumption_table(), $product_id ) ) ) { return true; }
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE product_id = %d LIMIT 1', self::waste_log_table(), $product_id ) );
	}

	/**
	 * Set WooCommerce stock to the batch total (expired units included — they are real stock the
	 * owner still holds). Only for batch-driven products: pass $force when the caller knows the
	 * product had batches, otherwise a product that has never had one keeps its stock untouched.
	 */
	public static function sync_stock( $product_id, $force = false ) {
		$product_id = (int) $product_id;
		if ( ! WCDE_Expiry_Type::get( $product_id ) ) { return; }
		if ( ! $force && ! self::has_batch_history( $product_id ) ) { return; }
		$product = wc_get_product( $product_id );
		if ( ! $product || $product->is_type( 'variable' ) ) { return; }
		if ( ! $product->get_manage_stock() ) {
			$product->set_manage_stock( true );
			$product->save();
		}
		$sum = self::total_qty( $product_id );
		$cur = get_post_meta( $product_id, '_stock', true );
		if ( '' === $cur || null === $cur || (float) $cur !== (float) $sum ) {
			wc_update_product_stock( $product, $sum, 'set' );
		}
	}

	/**
	 * Delete a product's batches entirely — e.g. when the product loses its expiry rule, or the
	 * underlying WooCommerce product/variation is itself being permanently deleted (see the
	 * before_delete_post hook at the bottom of this file). Gives any already-expired, unswept batch
	 * one last chance to be captured in the permanent waste log first (scoped to just this product,
	 * not a full-catalog sweep) — the same "log before delete" guarantee save_type_and_batches()
	 * already gives the normal edit/Quick-Edit/CSV-import save path. Without this, a batch that's
	 * expired but hasn't yet been swept by the periodic cron would be lost with no record in either
	 * table the moment its live row is gone — and once the product itself is deleted, there's no
	 * later save/edit that could ever give it another chance.
	 */
	public static function delete_product( $product_id ) {
		global $wpdb;
		$product_id = (int) $product_id;
		self::log_expired_waste( $product_id );
		$wpdb->delete( self::batches_table(), array( 'product_id' => $product_id ), array( '%d' ) );
		self::invalidate_cache( $product_id );
	}

	/**
	 * Set the expiry type and replace the batch list for a product in one call, syncing WooCommerce
	 * stock to the new batch total — the single implementation of "what happens when type+batches
	 * are saved," shared by the full product-edit screen, Quick Edit, and CSV import so none of
	 * those can ever drift out of sync with each other.
	 *
	 * @return bool Always true. Kept as a return value because every call site already branches on
	 *   it; there is no longer any condition under which a save is refused.
	 */
	public static function save_type_and_batches( $product_id, $type, array $batches ) {
		$product_id = (int) $product_id;

		WCDE_Expiry_Type::set( $product_id, $type );
		// Same test WCDE_Expiry_Type::set() itself uses one line above: anything other than these
		// two values is "not expiry-tracked", exactly as that method's own else-branch deletes the
		// type meta for anything outside this set.
		$wants_tracking = in_array( $type, array( 'best_before', 'use_by' ), true );

		// set_batches() below DELETES every existing batch row for this product before inserting
		// whatever was just submitted -- if an already-past-its-window, still-unsold batch isn't
		// resubmitted (the merchant removed it from the form, or CSV import overwrites it), it would
		// otherwise vanish with NO record in wcde_waste_log at all, since that permanent log is only
		// ever populated by the periodic cron sweep (log_expired_waste(), see WCDE_Automation::
		// run_cron()) -- and that sweep might not have run yet (could be hours to a month away,
		// depending on the configured Automatic schedule, or never on "No automatic schedule").
		// Running the same sweep here, right before any batch data is overwritten, closes that
		// window: any batch that's ALREADY expired-and-unsold gets its one last chance to be logged
		// before it can be lost.
		self::log_expired_waste();

		// "None": not expiry-tracked -> clear any batches and leave WooCommerce's native stock as-is.
		if ( ! $wants_tracking ) {
			self::set_batches( $product_id, array() );
			do_action( 'wcde_batches_changed', $product_id );
			return true;
		}

		$had_rows = (bool) self::get_batches( $product_id );
		self::set_batches( $product_id, $batches );

		// Tracked: batches are the source of truth for stock, including an emptied list (stock 0).
		self::sync_stock( $product_id, $had_rows || ! empty( $batches ) );
		do_action( 'wcde_batches_changed', $product_id );
		return true;
	}

	/**
	 * Every product ID this store considers "tracked" — has batch rows, the expiry-type meta, or
	 * batch sales/waste history. Shared by the nightly jobs, reporting, backups and CSV export so
	 * this union exists in exactly one place.
	 */
	public static function tracked_product_ids() {
		global $wpdb;
		$ids1 = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT product_id FROM %i', self::batches_table() ) );
		$ids2 = $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value IN (%s, %s)",
			WCDE_Expiry_Type::META, 'best_before', 'use_by'
		) );
		$ids = array_unique( array_map( 'intval', array_merge( (array) $ids1, (array) $ids2 ) ) );

		// Sold-out batch rows are deleted, so a product whose batches have all gone (a variation has
		// no type meta of its own) is still tracked if it has sales or waste history.
		$hist = array_merge(
			(array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT product_id FROM %i WHERE expiry_date IS NOT NULL', self::consumption_table() ) ),
			(array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT product_id FROM %i', self::waste_log_table() ) )
		);
		$hist = array_diff( array_unique( array_map( 'intval', $hist ) ), $ids );
		if ( $hist ) {
			_prime_post_caches( $hist, false, true );
			foreach ( $hist as $pid ) {
				if ( $pid && WCDE_Expiry_Type::get( $pid ) ) { $ids[] = $pid; }
			}
		}
		sort( $ids );
		return $ids;
	}

	/* ============================================================
	 * ============================================================ */

	/** Coerce 'YYYY-M-D' to zero-padded 'YYYY-MM-DD'; '' if not a valid date. */
	public static function normalize_date( $date ) {
		$date = trim( (string) $date );
		if ( ! preg_match( '/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $date, $m ) ) { return ''; }
		return sprintf( '%04d-%02d-%02d', (int) $m[1], (int) $m[2], (int) $m[3] );
	}
}

// Self-healing check on every load (cheap: one autoloaded option read once the version matches).
// Activation alone isn't enough — a site that was already active before this hook existed, or an
// update that bumps DB_VERSION, needs a path that doesn't depend on a fresh activate/deactivate cycle.
add_action( 'plugins_loaded', array( 'WCDE_Batch_Store', 'maybe_install' ) );

// A permanently-deleted product (or variation) can never be edited/saved again, so
// save_type_and_batches()'s own "log before delete" guarantee never gets a chance to run for it —
// this is the other real way a batch's live row can disappear (trashing alone doesn't destroy the
// post/postmeta this depends on, so this only needs to fire at the actual point of no return, not
// on trash). delete_product() itself now does the logging, scoped to just this one product, so
// bulk-deleting many products stays cheap regardless of catalog size.
add_action( 'before_delete_post', function ( $post_id ) {
	$post_type = get_post_type( $post_id );
	if ( 'product' !== $post_type && 'product_variation' !== $post_type ) { return; }
	WCDE_Batch_Store::delete_product( $post_id );
} );

/* ==== CLI ==== */
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	class WCDE_Batch_CLI {
		/**
		 * Show native batches for one product (verification).
		 *
		 * ## OPTIONS
		 *
		 * <product_id>
		 * : The product ID.
		 */
		public function show_batches( $args ) {
			$pid  = (int) $args[0];
			$rows = WCDE_Batch_Store::get_batches( $pid );
			if ( ! $rows ) { WP_CLI::warning( "No native batches for #{$pid}." ); return; }
			WP_CLI\Utils\format_items( 'table', $rows, array( 'date', 'qty' ) );
			WP_CLI::log( sprintf( 'Total qty: %d — live batches: %d',
				WCDE_Batch_Store::total_qty( $pid ), WCDE_Batch_Store::live_batch_count( $pid ) ) );
		}
	}
	WP_CLI::add_command( 'wcde show_batches', array( 'WCDE_Batch_CLI', 'show_batches' ) );
}