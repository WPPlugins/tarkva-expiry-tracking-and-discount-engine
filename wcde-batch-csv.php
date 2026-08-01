<?php
/**
 * WCDE Batch CSV — export/import of batch + expiry data as a flat, spreadsheet-friendly CSV.
 *
 * Column set: product_id, sku, product_name, expiry_type, expiry_date, qty — one row per batch,
 * plus one placeholder row (blank date/qty) for a tracked product with zero batches, so its type
 * survives a round-trip. Export is exposed on the free plugin's Actions tab; import is a Pro-only
 * feature (wcdea-csv-import.php) built on parse_rows()/validate_and_group() below.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class WCDE_Batch_CSV {

	const COLUMNS = array( 'product_id', 'sku', 'product_name', 'expiry_type', 'expiry_date', 'qty' );

	/** Prefix a leading =, +, -, or @ with an apostrophe so spreadsheet apps read it as literal text, not a formula. */
	private static function neutralize_cell( $value ) {
		$value = (string) $value;
		if ( '' !== $value && false !== strpos( '=+-@', $value[0] ) ) {
			return "'" . $value;
		}
		return $value;
	}

	/** Build the full export as a CSV string (one row per batch + a placeholder row per zero-batch tracked product). */
	public static function export_csv_string() {
		$ids = WCDE_Batch_Store::tracked_product_ids();
		WCDE_Batch_Store::warm_batches( $ids );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- php://temp is an in-memory stream, not the filesystem; WP_Filesystem cannot open one, and fputcsv() below is what produces correctly quoted CSV.
		$fh = fopen( 'php://temp', 'w+' );
		fputcsv( $fh, self::COLUMNS );

		foreach ( $ids as $pid ) {
			$product = wc_get_product( $pid );
			$sku     = $product ? $product->get_sku() : '';
			$name    = $product ? $product->get_name() : get_the_title( $pid );
			$type    = (string) get_post_meta( $pid, WCDE_Expiry_Type::META, true );
			$batches = WCDE_Batch_Store::get_batches( $pid );

			if ( ! $batches ) {
				fputcsv( $fh, array( $pid, self::neutralize_cell( $sku ), self::neutralize_cell( $name ), $type, '', '' ) );
				continue;
			}
			foreach ( $batches as $b ) {
				fputcsv( $fh, array( $pid, self::neutralize_cell( $sku ), self::neutralize_cell( $name ), $type, $b['date'], (int) $b['qty'] ) );
			}
		}

		rewind( $fh );
		$out = stream_get_contents( $fh );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the stream opened above; see that line's own note.
		fclose( $fh );
		return $out;
	}

	/**
	 * Pure parsing: reads a CSV file into raw associative rows keyed by (lowercased) column name,
	 * tolerant of column order and a leading UTF-8 BOM. Touches no database/product data.
	 *
	 * @return array{rows:array<int,array<string,string>>, fatal:string} 'fatal' is non-empty only
	 *   when the file couldn't be used at all (missing required columns, too many rows) — distinct
	 *   from per-row errors, which validate_and_group() reports instead.
	 */
	public static function parse_rows( $file_path, $max_rows = 20000 ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- read line by line so fgetcsv() can parse quoted fields containing newlines, and so a large import never loads wholly into memory; WP_Filesystem offers neither.
		$fh = @fopen( $file_path, 'r' );
		if ( ! $fh ) { return array( 'rows' => array(), 'fatal' => __( 'Could not read the uploaded file.', 'tarkva-expiry-tracking-and-discount-engine' ) ); }

		$header = fgetcsv( $fh );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the stream opened above; see that line's own note.
		if ( ! $header ) { fclose( $fh ); return array( 'rows' => array(), 'fatal' => __( 'The file is empty.', 'tarkva-expiry-tracking-and-discount-engine' ) ); }

		// Strip a leading UTF-8 BOM from the first header cell (common with Excel-saved CSV).
		$header[0] = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $header[0] );

		$map = array();
		foreach ( $header as $i => $name ) {
			$map[ strtolower( trim( (string) $name ) ) ] = $i;
		}
		if ( ! isset( $map['product_id'] ) && ! isset( $map['sku'] ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the stream opened above; see that line's own note.
			fclose( $fh );
			return array( 'rows' => array(), 'fatal' => __( 'The file has neither a "product_id" nor a "sku" column — nothing to match rows to products.', 'tarkva-expiry-tracking-and-discount-engine' ) );
		}

		$rows  = array();
		$count = 0;
		while ( false !== ( $line = fgetcsv( $fh ) ) ) {
			$count++;
			if ( $count > $max_rows ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the stream opened above; see that line's own note.
				fclose( $fh );
				/* translators: %d: maximum row count */
				return array( 'rows' => array(), 'fatal' => sprintf( __( 'The file has more than %d rows — split it into smaller files.', 'tarkva-expiry-tracking-and-discount-engine' ), $max_rows ) );
			}
			$row = array();
			foreach ( $map as $name => $i ) {
				$row[ $name ] = isset( $line[ $i ] ) ? trim( (string) $line[ $i ] ) : '';
			}
			$row['_line'] = $count + 1; // header is line 1, so the first data row is line 2
			$rows[] = $row;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the stream opened above; see that line's own note.
		fclose( $fh );
		return array( 'rows' => $rows, 'fatal' => '' );
	}

	/**
	 * Resolve + validate parsed rows into a per-product apply list, plus row/product-level errors.
	 * A product-level error uses 'row' => 0 (not tied to one line).
	 *
	 * @return array{apply:array<int,array{type:string,batches:array,label:string}>, errors:array<int,array{row:int,message:string}>}
	 */
	public static function validate_and_group( array $raw_rows ) {
		$errors = array();
		$by_pid = array();

		foreach ( $raw_rows as $row ) {
			$line = $row['_line'];
			$pid  = self::resolve_product( $row, $line, $errors );
			if ( ! $pid ) { continue; }

			if ( ! isset( $by_pid[ $pid ] ) ) {
				$product = wc_get_product( $pid );
				$by_pid[ $pid ] = array(
					'type'     => '',
					'batches'  => array(),
					'label'    => $product ? ( $product->get_name() . ( $product->get_sku() ? ' (' . $product->get_sku() . ')' : '' ) ) : ( '#' . $pid ),
					'variable' => $product && $product->is_type( 'variable' ),
				);
			}

			$type = strtolower( trim( (string) ( $row['expiry_type'] ?? '' ) ) );
			if ( in_array( $type, array( 'best_before', 'use_by' ), true ) ) {
				$by_pid[ $pid ]['type'] = $type; // last non-blank value across this product's rows wins
			}

			$date_raw = trim( (string) ( $row['expiry_date'] ?? '' ) );
			if ( '' === $date_raw ) { continue; } // type-only row, no batch contributed

			if ( $by_pid[ $pid ]['variable'] ) {
				$errors[] = array( 'row' => $line, 'message' => __( 'Batches can only be set on variations, not a variable parent product — skipped.', 'tarkva-expiry-tracking-and-discount-engine' ) );
				continue;
			}

			$date = WCDE_Batch_Store::normalize_date( $date_raw );
			if ( '' === $date ) {
				/* translators: %s: the invalid date value */
				$errors[] = array( 'row' => $line, 'message' => sprintf( __( 'Invalid expiry_date "%s" — skipped.', 'tarkva-expiry-tracking-and-discount-engine' ), $date_raw ) );
				continue;
			}

			$qty = isset( $row['qty'] ) && '' !== trim( (string) $row['qty'] ) ? (int) $row['qty'] : 0;
			$by_pid[ $pid ]['batches'][] = array( 'date' => $date, 'qty' => $qty );
		}

		$apply = array();
		foreach ( $by_pid as $pid => $data ) {
			$has_type    = in_array( $data['type'], array( 'best_before', 'use_by' ), true );
			$has_batches = ! empty( $data['batches'] );

			if ( $has_batches && ! $has_type ) {
				/* translators: %s: product name/label */
				$errors[] = array( 'row' => 0, 'message' => sprintf( __( '%s has batch rows but no valid expiry_type — skipped, nothing changed.', 'tarkva-expiry-tracking-and-discount-engine' ), $data['label'] ) );
				continue;
			}
			if ( ! $has_type && ! $has_batches ) { continue; } // nothing to do for this product

			$apply[ $pid ] = array( 'type' => $data['type'], 'batches' => $data['batches'], 'label' => $data['label'] );
		}

		return array( 'apply' => $apply, 'errors' => $errors );
	}

	/** Resolve a row's product ID via SKU (preferred; matches products AND variations) or product_id (fallback). */
	private static function resolve_product( array $row, $line, array &$errors ) {
		$sku = trim( (string) ( $row['sku'] ?? '' ) );
		if ( '' !== $sku ) {
			$pid = wc_get_product_id_by_sku( $sku );
			if ( $pid ) { return (int) $pid; }
		}

		$pid_raw = trim( (string) ( $row['product_id'] ?? '' ) );
		if ( '' !== $pid_raw && is_numeric( $pid_raw ) && wc_get_product( (int) $pid_raw ) ) {
			return (int) $pid_raw;
		}

		/* translators: 1: SKU value, 2: product ID value */
		$errors[] = array( 'row' => $line, 'message' => sprintf( __( 'Could not find a product for SKU "%1$s" / ID "%2$s" — skipped.', 'tarkva-expiry-tracking-and-discount-engine' ), $sku, $pid_raw ) );
		return 0;
	}
}
