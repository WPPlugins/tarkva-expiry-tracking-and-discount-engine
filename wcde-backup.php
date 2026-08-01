<?php
/**
 * WCDE Backup — full snapshot of expiry/batch state, with restore + sales-replay recovery.
 *
 * snapshot(): captures per product — expiry type, batches (date/qty), _stock, _stock_status,
 * manage_stock — plus the database clock, to a JSON file under uploads/wcde-backups/.
 *
 * restore(): writes that state back. With --replay it also subtracts NET units sold since the
 * snapshot (from wc_order_product_lookup, FIFO by date) so stock is reconstructed as of now.
 *
 * Backend module: no user-facing strings.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class WCDE_Backup {

	private static function dir() {
		$up  = wp_upload_dir();
		$dir = trailingslashit( $up['basedir'] ) . 'wcde-backups';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			// Best-effort: block web access on Apache. On nginx keep backups off public reach.
			@file_put_contents( $dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
			@file_put_contents( $dir . '/index.html', '' );
		}
		return $dir;
	}

	/** Build the full snapshot array. */
	public static function snapshot() {
		global $wpdb;
		$ids = WCDE_Batch_Store::tracked_product_ids();

		// Prime the post+postmeta cache and the batches-table cache for the whole set ONCE before
		// the per-product loop below -- without this, get_the_title()/get_post_meta() (x4) and
		// WCDE_Batch_Store::get_batches() are each their own uncached query PER tracked product.
		// $ids comes from a raw wpdb query (tracked_product_ids()), not a WP_Query, so nothing has
		// primed anything yet. Same pattern already correct in WCDE_Batch_CSV::export_csv_string()
		// (the sibling free-plugin export this snapshot otherwise mirrors) -- applying it here too.
		// Runs daily via Pro's scheduled backup cron, and on-demand from the Actions tab's "Backup
		// now" button. Purely a cache-priming step: it can't change any value in the snapshot, only
		// remove redundant queries building it.
		if ( $ids ) {
			_prime_post_caches( $ids, false, true );
			WCDE_Batch_Store::warm_batches( $ids );
		}

		$products = array();
		foreach ( $ids as $pid ) {
			$products[] = array(
				'id'           => $pid,
				'name'         => html_entity_decode( wp_strip_all_tags( get_the_title( $pid ) ), ENT_QUOTES, 'UTF-8' ),
				'type'         => (string) get_post_meta( $pid, WCDE_Expiry_Type::META, true ),
				'manage_stock' => ( 'yes' === get_post_meta( $pid, '_manage_stock', true ) ),
				'stock'        => get_post_meta( $pid, '_stock', true ),
				'stock_status' => (string) get_post_meta( $pid, '_stock_status', true ),
				'batches'      => WCDE_Batch_Store::get_batches( $pid ),
			);
		}

		return array(
			'created'  => current_time( 'mysql' ),
			'db_now'   => $wpdb->get_var( 'SELECT NOW()' ), // same clock the order-lookup uses
			'prefix'   => $wpdb->prefix,
			'count'    => count( $products ),
			'products' => $products,
		);
	}

	/**
	 * Write a snapshot to a timestamped file. The filename carries a random suffix so it can't be
	 * guessed/enumerated by timestamp alone if a web server ever ignores the .htaccess deny-all in
	 * dir() (nginx does, by design — the comment there already notes this is best-effort on
	 * Apache only). Returns the path.
	 */
	public static function write() {
		$snap = self::snapshot();
		$file = self::dir() . '/wcde-batches-' . gmdate( 'Ymd-His' ) . '-' . bin2hex( random_bytes( 4 ) ) . '.json';
		file_put_contents( $file, wp_json_encode( $snap, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		return array( 'file' => $file, 'count' => $snap['count'] );
	}

	/** Stream a backup file as an authenticated download. Caller must already have verified
	 *  capability + nonce (see WCDE_Admin_UI::handle()) — this method performs no auth of its own. */
	public static function stream( $file ) {
		nocache_headers();
		header( 'Content-Type: application/json' );
		header( 'Content-Disposition: attachment; filename="' . basename( $file ) . '"' );
		header( 'Content-Length: ' . filesize( $file ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streams the backup file straight to the browser; WP_Filesystem has no streaming read and would load the whole file into memory first.
		readfile( $file );
	}

	/** List saved backups (newest first), reading date/count cheaply from each file header. */
	public static function list_backups() {
		$out = array();
		foreach ( (array) glob( self::dir() . '/wcde-batches-*.json' ) as $f ) {
			$head = @file_get_contents( $f, false, null, 0, 400 );
			$created = ''; $count = null;
			if ( $head ) {
				if ( preg_match( '/"created"\s*:\s*"([^"]+)"/', $head, $m ) ) { $created = $m[1]; }
				if ( preg_match( '/"count"\s*:\s*(\d+)/', $head, $m ) )     { $count = (int) $m[1]; }
			}
			$out[] = array( 'file' => $f, 'name' => basename( $f ), 'created' => $created, 'count' => $count, 'size' => filesize( $f ) );
		}
		usort( $out, function ( $a, $b ) { return strcmp( $b['name'], $a['name'] ); } );
		return $out;
	}

	/** Safely resolve a backup filename to a full path (prevents path traversal). '' if invalid. */
	public static function resolve( $name ) {
		$name = basename( (string) $name );
		// Accepts both the current (with random suffix) and pre-existing (without) filename shapes,
		// so backups already on disk from before that change remain restorable/downloadable/deletable.
		if ( ! preg_match( '/^wcde-batches-\d{8}-\d{6}(-[a-f0-9]{8})?\.json$/', $name ) ) { return ''; }
		$file = self::dir() . '/' . $name;
		return is_readable( $file ) ? $file : '';
	}

	private static function net_sold_since( $pid, $db_time ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE(SUM(product_qty),0) FROM {$wpdb->prefix}wc_order_product_lookup
			 WHERE product_id = %d AND date_created >= %s",
			(int) $pid, $db_time
		) );
	}

	private static function fifo_deplete( $batches, $qty ) {
		usort( $batches, function ( $a, $b ) { return strcmp( $a['date'], $b['date'] ); } );
		$remaining = (int) $qty;
		foreach ( $batches as &$b ) {
			if ( $remaining <= 0 ) { break; }
			$take = min( $remaining, (int) $b['qty'] );
			if ( $take > 0 ) { $b['qty'] = (int) $b['qty'] - $take; $remaining -= $take; }
		}
		unset( $b );
		return $batches; // depleted (0-qty) batches are retained, matching the live model
	}

	/**
	 * Restore from a snapshot file.
	 *
	 * @return array{restored:int, replayed:int, missing:array<int>}
	 */
	public static function restore( $file, $replay = false, $dry = false ) {
		/* translators: %s: file path */
		if ( ! is_readable( $file ) ) { return new WP_Error( 'wcde_backup', sprintf( __( 'File not readable: %s', 'tarkva-expiry-tracking-and-discount-engine' ), $file ) ); }
		$data = json_decode( (string) file_get_contents( $file ), true );
		if ( ! is_array( $data ) || empty( $data['products'] ) ) { return new WP_Error( 'wcde_backup', __( 'Invalid or empty backup file.', 'tarkva-expiry-tracking-and-discount-engine' ) ); }
		$db_time = $data['db_now'] ?? ( $data['created'] ?? null );

		$res = array( 'restored' => 0, 'replayed' => 0, 'missing' => array() );
		foreach ( $data['products'] as $p ) {
			$pid = (int) $p['id'];
			if ( ! get_post( $pid ) ) { $res['missing'][] = $pid; continue; }

			$type = ( 'best_before' === $p['type'] || 'use_by' === $p['type'] ) ? $p['type'] : '';

			$batches = array();
			foreach ( (array) $p['batches'] as $b ) {
				if ( isset( $b['date'] ) ) { $batches[] = array( 'date' => $b['date'], 'qty' => (int) ( $b['qty'] ?? 0 ) ); }
			}

			if ( $replay && $db_time ) {
				$sold = self::net_sold_since( $pid, $db_time );
				if ( $sold > 0 ) { $batches = self::fifo_deplete( $batches, $sold ); $res['replayed']++; }
			}

			if ( ! $dry ) {
				WCDE_Expiry_Type::set( $pid, $type );
				WCDE_Batch_Store::set_batches( $pid, $batches );

				if ( $type ) {
					$product = wc_get_product( $pid );
					if ( $product ) {
						if ( ! $product->get_manage_stock() ) { $product->set_manage_stock( true ); $product->save(); }
						$sum = 0;
						foreach ( $batches as $b ) { $sum += (int) $b['qty']; }
						wc_update_product_stock( $product, $sum, 'set' );
						if ( class_exists( 'WCDE_Stock_Status' ) ) { WCDE_Stock_Status::refresh( $pid ); }
					}
				}
			}
			$res['restored']++;
		}
		return $res;
	}
}

/* ==== CLI ==== */
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	class WCDE_Backup_CLI {
		/** Create a full snapshot of expiry/batch/stock state. */
		public function backup( $args, $assoc ) {
			$r = WCDE_Backup::write();
			WP_CLI::success( sprintf( 'Backed up %d product(s) to: %s', $r['count'], $r['file'] ) );
		}

		/**
		 * Restore expiry/batch/stock state from a snapshot file.
		 *
		 * ## OPTIONS
		 * --file=<path>
		 * : Path to the JSON snapshot.
		 *
		 * [--replay]
		 * : Also subtract net units sold since the snapshot (FIFO), reconstructing current stock.
		 *
		 * [--dry-run]
		 * : Report only; write nothing.
		 *
		 * ## EXAMPLES
		 *     wp wcde restore --file=.../wcde-batches-20260708-200000.json --replay --dry-run
		 *     wp wcde restore --file=.../wcde-batches-20260708-200000.json --replay
		 */
		public function restore( $args, $assoc ) {
			$file = $assoc['file'] ?? '';
			if ( '' === $file ) { WP_CLI::error( 'Provide --file=<path>.' ); }
			$r = WCDE_Backup::restore( $file, isset( $assoc['replay'] ), isset( $assoc['dry-run'] ) );
			if ( is_wp_error( $r ) ) { WP_CLI::error( $r->get_error_message() ); }
			foreach ( $r['missing'] as $pid ) { WP_CLI::warning( "Product #{$pid} no longer exists — skipped." ); }
			WP_CLI::log( sprintf( '%s — %d product(s) restored%s%s.',
				isset( $assoc['dry-run'] ) ? 'DRY RUN' : 'RESTORED',
				$r['restored'],
				isset( $assoc['replay'] ) ? sprintf( ', %d had sales replayed', $r['replayed'] ) : '',
				$r['missing'] ? sprintf( ', %d missing', count( $r['missing'] ) ) : ''
			) );
		}
	}
	WP_CLI::add_command( 'wcde backup', array( 'WCDE_Backup_CLI', 'backup' ) );
	WP_CLI::add_command( 'wcde restore', array( 'WCDE_Backup_CLI', 'restore' ) );
}