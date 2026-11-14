<?php
/**
 * WCDE Admin UI — reorganized settings screen (replaces the original WCDE_Admin).
 *
 * Tabs: Dashboard | Actions | Engine (backend pricing) | Display (front-end: expiry line + notices).
 * Folds in the former "Expiry Display" submenu. Engine/notice settings live in wcde_settings;
 * the expiry-line settings live in wcde_display_settings.
 *
 * Back-office module: plain English by design.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class WCDE_Admin_UI {

	private function e() { return isset( $GLOBALS['wcde_engine'] ) ? $GLOBALS['wcde_engine'] : null; }

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_wcde_admin_save', array( $this, 'handle' ) );
		add_action( 'wp_ajax_wcde_search_exclusions', array( $this, 'ajax_search_exclusions' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'menu_color_css' ) );
	}

	/** Tints just this plugin's own sidebar submenu link (Products -> Expiry & Discounts) with a
	 *  brightened tint of the Tarkva logo's actual teal (#096476), so it's visually distinct from
	 *  every other, identically-styled submenu item under Products. A SOLID, LIGHTENED tint (mixed
	 *  toward white), not an rgba-alpha version of the raw logo color -- the WP admin sidebar
	 *  background is dark, so lowering alpha there blends the text TOWARD that dark background,
	 *  making it look darker and less legible, the opposite of "brighter, diminished." The raw logo
	 *  teal itself is too dark to read well against the dark sidebar; lightening it (not alpha) is
	 *  what actually reads as legible there. */
	public function menu_color_css( $hook = '' ) {
		// The page's own look (header bar, cards, settings rows) loads only on this plugin's page;
		// the sidebar tint below has to load everywhere.
		if ( 'product_page_wcde' === $hook ) {
			wp_enqueue_style( 'wcde-admin', plugins_url( 'assets/admin.css', __FILE__ ), array(), WCDE_VERSION . '.' . (int) @filemtime( __DIR__ . '/assets/admin.css' ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file only means no cache-busting suffix.
		}
		// Runs on every admin page (the sidebar submenu it tints is visible everywhere), so this
		// registers its own empty-src handle to hang the inline CSS off of, via
		// wp_add_inline_style() -- rather than echoing a raw <style> tag -- attached during
		// admin_enqueue_scripts so it's queued before WordPress's own style-printing pass runs.
		wp_register_style( 'wcde-admin-inline', false, array(), WCDE_VERSION );
		wp_enqueue_style( 'wcde-admin-inline' );
		wp_add_inline_style( 'wcde-admin-inline',
			'#menu-posts-product .wp-submenu a[href*="page=wcde"]{color:#90B9C1 !important;font-weight:600}'
			. '#menu-posts-product .wp-submenu a[href*="page=wcde"]:hover{color:#B5D0D6 !important}'
			// Tooltip labels (heading(), Reporting row labels, the Actions-tab velocity note) --
			// replaces the earlier blue "!" info-circle icon: the label/reason text itself becomes
			// the hover target, with a dotted underline that fades in rather than a separate glyph
			// competing for attention next to every labeled field. cursor:help + a real title
			// attribute still carries the tooltip text; no JS tooltip library involved.
			. '.wcde-tip{cursor:help;border-bottom:1px dotted transparent;transition:border-color .15s ease}'
			. '.wcde-tip:hover{border-bottom-color:currentColor}'
			// Reporting-table styling lives here as classes rather than inline style attributes on
			// purpose. Those rows are assembled as a string and printed through wp_kses(), and kses
			// filters a style attribute against WordPress's own allowed-CSS-property list -- which
			// does not cover everything used here. A stripped property would show up as a subtly
			// broken table, not an error, so anything kses touches carries a class instead.
			. '.wcde-pro-cell{background:#E6F0F1}'
			. '.wcde-pro-cell.wcde-locked{opacity:.6}'
			. '.wcde-pro-divider{background:#C9DDE1}'
			. '.wcde-rank-head{position:sticky;top:0;z-index:2;background:#fff}'
			. '.wcde-rank-head.wcde-pro-cell{background:#E6F0F1}'
			. '.wcde-rank-total{background:#E6F0F1}'
			. '.wcde-rank-total.wcde-sticky-bottom{position:sticky;bottom:0;z-index:2}'
			. '.wcde-chart-cell{width:34px;text-align:center}'
			. '.wcde-chart-cell.wcde-locked{opacity:.5}'
			. '.wcde-row-label{width:56%}'
			// Same reason as the rows above: WCDE_Pro::badge() is printed through wp_kses(), and
			// neither display nor opacity survives kses's style-attribute filter.
			. '.wcde-pro-badge{display:inline-block}'
			. '.wcde-pro-badge-active{opacity:.55}'
		);
	}

	/** Combined product + category search backing the Engine tab's exclusion-list picker. */
	public function ajax_search_exclusions() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_ajax_referer( 'wcde_exclusion_search', '_wpnonce', false ) ) {
			wp_send_json( array() );
		}
		$term = sanitize_text_field( wp_unslash( $_GET['term'] ?? '' ) );
		if ( strlen( $term ) < 2 ) { wp_send_json( array() ); }

		$out = array();

		// A direct WP_Query on 's' (rather than wc_get_products()'s 'search' arg, which did not
		// reliably filter results on at least one real install) is guaranteed to match post_title —
		// core WordPress behavior, not dependent on any WooCommerce version's query-arg mapping.
		$q = new WP_Query( array(
			's'                   => $term,
			'post_type'           => 'product',
			'post_status'         => 'publish',
			'posts_per_page'      => 15,
			'fields'              => 'ids',
			'no_found_rows'       => true,
			'ignore_sticky_posts' => true,
		) );
		$found = array_map( 'intval', $q->posts );

		// 's' only searches title/content/excerpt, not postmeta — match SKU separately so a search
		// by SKU (common for this plugin's audience) also works.
		global $wpdb;
		$sku_ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_sku'
			 WHERE p.post_type = 'product' AND p.post_status = 'publish' AND pm.meta_value LIKE %s
			 LIMIT 15",
			'%' . $wpdb->esc_like( $term ) . '%'
		) );
		$found = array_values( array_unique( array_merge( $found, array_map( 'intval', $sku_ids ) ) ) );

		foreach ( array_slice( $found, 0, 15 ) as $pid ) {
			$p = wc_get_product( $pid );
			if ( $p ) { $out[] = array( 'id' => 'product_' . $pid, 'text' => $p->get_name() . ' (#' . $pid . ')' ); }
		}

		$terms = get_terms( array( 'taxonomy' => 'product_cat', 'name__like' => $term, 'number' => 15, 'hide_empty' => false ) );
		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $t ) {
				$out[] = array( 'id' => 'category_' . $t->term_id, 'text' => __( 'Category:', 'tarkva-expiry-tracking-and-discount-engine' ) . ' ' . $t->name . ' (#' . $t->term_id . ')' );
			}
		}
		wp_send_json( $out );
	}

	public function menu() {
		// Menu label only -- the 'wcde' slug stays unchanged deliberately. It's load-bearing:
		// WCDE_Reports_Chart::enqueue() gates on the resulting 'product_page_wcde' admin hook name,
		// and every internal link builds off admin_url('edit.php?post_type=product&page=wcde').
		// Changing the slug would silently break the chart and every saved/bookmarked link.
		add_submenu_page( 'edit.php?post_type=product', __( 'Expiry & Discounts', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Expiry & Discounts', 'tarkva-expiry-tracking-and-discount-engine' ), 'manage_woocommerce', 'wcde', array( $this, 'render' ) );
	}
	private function tab_url( $tab ) { return admin_url( 'edit.php?post_type=product&page=wcde&tab=' . $tab ); }

	/* ============================================================
	 * Save routing
	 * ============================================================ */

	public function handle() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( esc_html__( 'Insufficient permissions.', 'tarkva-expiry-tracking-and-discount-engine' ) ); }
		check_admin_referer( 'wcde_admin_save' );
		// WooCommerce's own capability grant survives its deactivation, so the check above alone
		// doesn't stop this handler from being reached with WooCommerce off — most $do branches
		// below call wc_get_product() and would otherwise fatal.
		if ( ! class_exists( 'WooCommerce' ) ) { wp_die( esc_html__( 'WooCommerce is not active.', 'tarkva-expiry-tracking-and-discount-engine' ) ); }
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';

		if ( 'backup_download' === $do ) {
			$file = WCDE_Backup::resolve( isset( $_POST['backup_file'] ) ? sanitize_file_name( wp_unslash( $_POST['backup_file'] ) ) : '' );
			if ( '' === $file ) { wp_die( esc_html__( 'Backup file not found.', 'tarkva-expiry-tracking-and-discount-engine' ) ); }
			WCDE_Backup::stream( $file );
			exit;
		}

		if ( 'csv_export' === $do ) {
			nocache_headers();
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="wcde-batches-' . gmdate( 'Ymd-His' ) . '.csv"' );
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV file body, not HTML; every field is escaped by fputcsv() and HTML escaping here would corrupt the download.
			echo WCDE_Batch_CSV::export_csv_string();
			exit;
		}

		/* translators: %d: number of products whose price was changed */
		if ( 'apply' === $do )              { $res = $this->e()->apply_reconcile( '', 2000, true ); $msg = sprintf( __( 'Applied %d change(s).', 'tarkva-expiry-tracking-and-discount-engine' ), count( $res['changes'] ) ); $tab = 'actions'; }
		/* translators: %d: number of managed discounts removed */
		elseif ( 'clear' === $do )          { $n = $this->e()->clear_all_managed( true ); $msg = sprintf( __( 'Cleared %d managed discount(s).', 'tarkva-expiry-tracking-and-discount-engine' ), $n ); $tab = 'actions'; }
		elseif ( 'save_schedule' === $do )  { WCDE_Automation::set_schedule( isset( $_POST['cron_schedule'] ) ? sanitize_key( wp_unslash( $_POST['cron_schedule'] ) ) : 'daily' ); $msg = __( 'Schedule updated.', 'tarkva-expiry-tracking-and-discount-engine' ); $tab = 'actions'; }
		elseif ( 'save_engine' === $do )    { $this->save_engine(); $msg = __( 'Engine settings saved.', 'tarkva-expiry-tracking-and-discount-engine' ); $tab = 'engine'; }
		elseif ( 'save_display' === $do )   { $this->save_display(); $msg = __( 'Display settings saved.', 'tarkva-expiry-tracking-and-discount-engine' ); $tab = 'display'; }
		elseif ( 'backup_create' === $do ) {
			$r = WCDE_Backup::write();
			/* translators: %d: number of products included in the backup */
			$msg = sprintf( __( 'Backup created — %d product(s).', 'tarkva-expiry-tracking-and-discount-engine' ), $r['count'] ); $tab = 'engine';
		}
		elseif ( 'backup_restore' === $do ) {
			$file = WCDE_Backup::resolve( isset( $_POST['backup_file'] ) ? sanitize_file_name( wp_unslash( $_POST['backup_file'] ) ) : '' );
			if ( '' === $file ) { $msg = __( 'Backup file not found.', 'tarkva-expiry-tracking-and-discount-engine' ); }
			else {
				$replay = ! empty( $_POST['replay'] );
				$res = WCDE_Backup::restore( $file, $replay, false );
				$msg = is_wp_error( $res ) ? $res->get_error_message()
					: sprintf(
						/* translators: 1: number of products restored, 2: optional "(%d recalculated from sales)" fragment */
						__( 'Restored %1$d product(s)%2$s.', 'tarkva-expiry-tracking-and-discount-engine' ),
						$res['restored'],
						/* translators: %d: number of products recalculated from order history */
						$replay ? sprintf( __( ' (%d recalculated from sales)', 'tarkva-expiry-tracking-and-discount-engine' ), $res['replayed'] ) : ''
					);
			}
			$tab = 'engine';
		}
		elseif ( 'backup_delete' === $do ) {
			$file = WCDE_Backup::resolve( isset( $_POST['backup_file'] ) ? sanitize_file_name( wp_unslash( $_POST['backup_file'] ) ) : '' );
			if ( '' !== $file ) { wp_delete_file( $file ); $msg = __( 'Backup deleted.', 'tarkva-expiry-tracking-and-discount-engine' ); } else { $msg = __( 'Backup not found.', 'tarkva-expiry-tracking-and-discount-engine' ); }
			$tab = 'engine';
		}
		elseif ( 'license_activate' === $do ) {
			$key_in = isset( $_POST['license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['license_key'] ) ) : '';
			$msg = WCDE_Pro::activate( $key_in ); $tab = 'license';
		}
		elseif ( 'license_deactivate' === $do ) {
			WCDE_Pro::deactivate(); $msg = __( 'License deactivated.', 'tarkva-expiry-tracking-and-discount-engine' ); $tab = 'license';
		}
		elseif ( 'save_uninstall_mode' === $do ) {
			$valid = array( 'keep_all', 'keep_data', 'keep_settings', 'clean' );
			$mode  = isset( $_POST['uninstall_mode'] ) ? sanitize_key( wp_unslash( $_POST['uninstall_mode'] ) ) : 'keep_all';
			update_option( 'wcde_uninstall_mode', in_array( $mode, $valid, true ) ? $mode : 'keep_all' );
			$msg = __( 'Uninstall behavior saved.', 'tarkva-expiry-tracking-and-discount-engine' ); $tab = 'actions';
		}
		else { $msg = __( 'Unknown action.', 'tarkva-expiry-tracking-and-discount-engine' ); $tab = 'dashboard'; }

		wp_safe_redirect( add_query_arg( 'wcde_msg', rawurlencode( $msg ), $this->tab_url( $tab ) ) );
		exit;
	}

	private function save_engine() {
		$s = $this->e()->settings();
		$s['bb_grace']         = isset( $_POST['bb_grace'] ) ? intval( wp_unslash( $_POST['bb_grace'] ) ) : (int) $s['bb_grace'];
		$s['ub_grace']         = isset( $_POST['ub_grace'] ) ? intval( wp_unslash( $_POST['ub_grace'] ) ) : (int) $s['ub_grace'];
		$mode = isset( $_POST['manual_sales_mode'] ) ? sanitize_key( wp_unslash( $_POST['manual_sales_mode'] ) ) : 'protect';
		$s['manual_sales_mode'] = in_array( $mode, array( 'protect', 'override', 'override_if_cheaper' ), true ) ? $mode : 'protect';
		unset( $s['protect_manual'] ); // superseded by manual_sales_mode; drop the stale key going forward
		// Pro-owned fields: inputs are disabled (and thus not submitted) without Pro, so only update
		// them from POST when Pro is active — otherwise saving would silently wipe them, or a
		// crafted request bypassing the disabled attribute could set them despite no Pro license.
		if ( wcde_is_pro() ) {
			$s['instant_reconcile_enabled'] = ! empty( $_POST['instant_reconcile_enabled'] ) ? 1 : 0;
			$s['cache_clear_enabled']       = ! empty( $_POST['cache_clear_enabled'] ) ? 1 : 0;
			$s['cache_clear_categories']    = ! empty( $_POST['cache_clear_categories'] ) ? 1 : 0;
			$s['cloudflare_enabled']        = ! empty( $_POST['cloudflare_enabled'] ) ? 1 : 0;
			$s['cloudflare_zone_id']        = sanitize_text_field( wp_unslash( $_POST['cloudflare_zone_id'] ?? '' ) );
			// Only overwrite the stored token when a new one is actually submitted — the field is
			// always rendered blank (see render_engine()), so a routine settings save with nothing
			// typed there must never wipe out an already-saved token.
			$cf_token = isset( $_POST['cloudflare_api_token'] ) ? sanitize_text_field( wp_unslash( $_POST['cloudflare_api_token'] ) ) : '';
			if ( '' !== trim( $cf_token ) ) {
				$s['cloudflare_api_token'] = $cf_token;
			}
			$cost_source = isset( $_POST['profit_cost_source'] ) ? sanitize_key( wp_unslash( $_POST['profit_cost_source'] ) ) : 'auto';
			$s['profit_cost_source'] = in_array( $cost_source, array( 'auto', 'atum', 'wc_native' ), true ) ? $cost_source : 'auto';
			$s['profit_cost_includes_vat'] = ! empty( $_POST['profit_cost_includes_vat'] ) ? 1 : 0;
			$s['window']             = max( 1, isset( $_POST['window'] ) ? intval( wp_unslash( $_POST['window'] ) ) : (int) $s['window'] );
			$s['min_qty']            = max( 1, isset( $_POST['min_qty'] ) ? intval( wp_unslash( $_POST['min_qty'] ) ) : (int) $s['min_qty'] );
			$s['velocity_enabled']   = ! empty( $_POST['velocity_enabled'] ) ? 1 : 0;
			$s['cart_split_enabled'] = ! empty( $_POST['cart_split_enabled'] ) ? 1 : 0;
			$velocity_mode = isset( $_POST['velocity_mode'] ) ? sanitize_key( wp_unslash( $_POST['velocity_mode'] ) ) : '';
			$s['velocity_mode']             = ( 'percent' === $velocity_mode ) ? 'percent' : 'days';
			$s['velocity_max_days_earlier'] = max( 0, isset( $_POST['velocity_max_days_earlier'] ) ? intval( wp_unslash( $_POST['velocity_max_days_earlier'] ) ) : (int) $s['velocity_max_days_earlier'] );
			$s['velocity_max_days_later']   = max( 0, isset( $_POST['velocity_max_days_later'] ) ? intval( wp_unslash( $_POST['velocity_max_days_later'] ) ) : (int) $s['velocity_max_days_later'] );
			$s['velocity_skip_buffer_days'] = max( 0, isset( $_POST['velocity_skip_buffer_days'] ) ? intval( wp_unslash( $_POST['velocity_skip_buffer_days'] ) ) : (int) $s['velocity_skip_buffer_days'] );
			$s['velocity_max_pct_increase'] = max( 0, min( 100, isset( $_POST['velocity_max_pct_increase'] ) ? intval( wp_unslash( $_POST['velocity_max_pct_increase'] ) ) : (int) $s['velocity_max_pct_increase'] ) );
			$s['velocity_max_pct_decrease'] = max( 0, min( 100, isset( $_POST['velocity_max_pct_decrease'] ) ? intval( wp_unslash( $_POST['velocity_max_pct_decrease'] ) ) : (int) $s['velocity_max_pct_decrease'] ) );
			$s['velocity_floor_pct']        = max( 0, min( 100, isset( $_POST['velocity_floor_pct'] ) ? intval( wp_unslash( $_POST['velocity_floor_pct'] ) ) : (int) $s['velocity_floor_pct'] ) );
			$s['velocity_ceiling_pct']      = max( 0, min( 100, isset( $_POST['velocity_ceiling_pct'] ) ? intval( wp_unslash( $_POST['velocity_ceiling_pct'] ) ) : (int) $s['velocity_ceiling_pct'] ) );
		}
		$s['excluded_products']   = isset( $_POST['excluded_products'] ) && is_array( $_POST['excluded_products'] )
			? array_values( array_unique( array_map( 'intval', wp_unslash( $_POST['excluded_products'] ) ) ) ) : array();
		$s['excluded_categories'] = isset( $_POST['excluded_categories'] ) && is_array( $_POST['excluded_categories'] )
			? array_values( array_unique( array_map( 'intval', wp_unslash( $_POST['excluded_categories'] ) ) ) ) : array();
		foreach ( array( 'tiers_ub', 'tiers_bb' ) as $key ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every element is sanitized by the array_map() callback; the sniff cannot follow a callback.
			$days_in = isset( $_POST[ $key . '_days' ] ) && is_array( $_POST[ $key . '_days' ] ) ? array_values( array_map( 'sanitize_text_field', wp_unslash( $_POST[ $key . '_days' ] ) ) ) : array();
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every element is cast by the array_map() callback; the sniff cannot follow a callback.
			$pcts_in = isset( $_POST[ $key . '_pct' ] )  && is_array( $_POST[ $key . '_pct' ] )  ? array_values( array_map( 'intval', wp_unslash( $_POST[ $key . '_pct' ] ) ) ) : array();
			$clean = array();
			foreach ( $days_in as $i => $d ) {
				if ( '' === trim( (string) $d ) ) { continue; }
				$pct = isset( $pcts_in[ $i ] ) ? (int) $pcts_in[ $i ] : 0;
				if ( $pct > 0 && $pct <= 100 ) { $clean[ (int) $d ] = $pct; }
			}
			if ( $clean ) { ksort( $clean ); $s[ $key ] = $clean; }
		}
		update_option( WCDE_Engine::OPTION, $s );
	}

	private function save_display() {
		// Discount notices -> wcde_settings (preserve engine keys by starting from current).
		$s = $this->e()->settings();
		$s['notice_bb']          = sanitize_text_field( wp_unslash( $_POST['notice_bb'] ?? '' ) );
		$s['notice_ub']          = sanitize_text_field( wp_unslash( $_POST['notice_ub'] ?? '' ) );
		$s['notice_bb_color']    = sanitize_hex_color( wp_unslash( $_POST['notice_bb_color'] ?? '' ) ) ?: '#b32d2e';
		$s['notice_ub_color']    = sanitize_hex_color( wp_unslash( $_POST['notice_ub_color'] ?? '' ) ) ?: '#b32d2e';
		// Background is opt-in per notice: the checkbox is what distinguishes "no background" from
		// a deliberately chosen one, since the colour input itself always submits a value.
		$s['notice_bb_bg_enabled'] = ! empty( $_POST['notice_bb_bg_enabled'] ) ? 1 : 0;
		$s['notice_bb_bg_color']   = sanitize_hex_color( wp_unslash( $_POST['notice_bb_bg_color'] ?? '' ) ) ?: '#f8d7da';
		$s['notice_ub_bg_enabled'] = ! empty( $_POST['notice_ub_bg_enabled'] ) ? 1 : 0;
		$s['notice_ub_bg_color']   = sanitize_hex_color( wp_unslash( $_POST['notice_ub_bg_color'] ?? '' ) ) ?: '#f8d7da';
		$s['notice_bb_days']     = max( 0, isset( $_POST['notice_bb_days'] ) ? intval( wp_unslash( $_POST['notice_bb_days'] ) ) : 0 );
		$s['notice_ub_days']     = max( 0, isset( $_POST['notice_ub_days'] ) ? intval( wp_unslash( $_POST['notice_ub_days'] ) ) : 0 );
		$s['notice_position']    = isset( $_POST['notice_position'] ) ? sanitize_key( wp_unslash( $_POST['notice_position'] ) ) : 'before_cart_form';
		$s['notice_selector']    = sanitize_text_field( wp_unslash( $_POST['notice_selector'] ?? '' ) );
		$sel_pos = isset( $_POST['notice_sel_pos'] ) ? sanitize_key( wp_unslash( $_POST['notice_sel_pos'] ) ) : '';
		$s['notice_sel_pos']     = ( 'before' === $sel_pos ) ? 'before' : 'after';
		// Pro-owned fields: inputs are disabled (not submitted) without Pro — only update when active,
		// so a lapsed license never wipes previously-configured Pro settings on save.
		if ( wcde_is_pro() ) {
			$s['notice_show_qty']    = ! empty( $_POST['notice_show_qty'] ) ? 1 : 0;
			$s['qty_label']          = sanitize_text_field( wp_unslash( $_POST['qty_label'] ?? '' ) );
			$s['qty_newline']        = ! empty( $_POST['qty_newline'] ) ? 1 : 0;
			$s['cart_notice']        = sanitize_text_field( wp_unslash( $_POST['cart_notice'] ?? '' ) );
			$s['cart_notice_color'] = sanitize_hex_color( wp_unslash( $_POST['cart_notice_color'] ?? '' ) ) ?: '#b32d2e';
			$s['cart_notice_bg_enabled'] = ! empty( $_POST['cart_notice_bg_enabled'] ) ? 1 : 0;
			$s['cart_notice_bg_color']   = sanitize_hex_color( wp_unslash( $_POST['cart_notice_bg_color'] ?? '' ) ) ?: '#f8d7da';
			$s['notice_general']     = sanitize_text_field( wp_unslash( $_POST['notice_general'] ?? '' ) );
			$s['notice_general_color'] = sanitize_hex_color( wp_unslash( $_POST['notice_general_color'] ?? '' ) ) ?: '#b32d2e';
			$s['notice_general_bg_enabled'] = ! empty( $_POST['notice_general_bg_enabled'] ) ? 1 : 0;
			$s['notice_general_bg_color']   = sanitize_hex_color( wp_unslash( $_POST['notice_general_bg_color'] ?? '' ) ) ?: '#f8d7da';
			$s['general_multibatch'] = ! empty( $_POST['general_multibatch'] ) ? 1 : 0;
			$s['discount_timer_enabled']  = ! empty( $_POST['discount_timer_enabled'] ) ? 1 : 0;
			$s['discount_timer_days']     = max( 0, isset( $_POST['discount_timer_days'] ) ? intval( wp_unslash( $_POST['discount_timer_days'] ) ) : 0 );
			$s['discount_timer_hours']    = max( 0, min( 23, isset( $_POST['discount_timer_hours'] ) ? intval( wp_unslash( $_POST['discount_timer_hours'] ) ) : 0 ) );
			$dt_pos = isset( $_POST['discount_timer_position'] ) ? sanitize_key( wp_unslash( $_POST['discount_timer_position'] ) ) : 'before_cart_form';
			$s['discount_timer_position'] = in_array( $dt_pos, array( 'after_title', 'after_price', 'before_cart_form', 'after_cart_form', 'before_meta' ), true ) ? $dt_pos : 'before_cart_form';
			$s['discount_timer_color']    = sanitize_hex_color( wp_unslash( $_POST['discount_timer_color'] ?? '' ) ) ?: '#b32d2e';
		}
		update_option( WCDE_Engine::OPTION, $s );

		// Expiry-date line -> wcde_display_settings.
		$positions = array( 'after_title', 'after_price', 'before_cart_form', 'after_cart_form', 'before_meta' );
		$pos = isset( $_POST['disp_position'] ) ? sanitize_key( wp_unslash( $_POST['disp_position'] ) ) : 'before_cart_form';
		update_option( WCDE_Expiry_Display::OPTION, array(
			'enabled'          => empty( $_POST['disp_enabled'] ) ? 0 : 1,
			'position'         => in_array( $pos, $positions, true ) ? $pos : 'before_cart_form',
			'bb_label'         => sanitize_text_field( wp_unslash( $_POST['disp_bb_label'] ?? '' ) ),
			'ub_label'         => sanitize_text_field( wp_unslash( $_POST['disp_ub_label'] ?? '' ) ),
			'bb_color_enabled' => empty( $_POST['disp_bb_color_enabled'] ) ? 0 : 1,
			'ub_color_enabled' => empty( $_POST['disp_ub_color_enabled'] ) ? 0 : 1,
			'bb_color'         => sanitize_hex_color( wp_unslash( $_POST['disp_bb_color'] ?? '' ) ) ?: '#000000',
			'ub_color'         => sanitize_hex_color( wp_unslash( $_POST['disp_ub_color'] ?? '' ) ) ?: '#000000',
		) );
	}

	/* ============================================================
	 * Render
	 * ============================================================ */

	public function render() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->page_open();
			echo '</header><div class="notice notice-error inline"><p>' . esc_html__( 'WooCommerce is not active. Reactivate it to use the Discount Engine.', 'tarkva-expiry-tracking-and-discount-engine' ) . '</p></div></div>';
			return;
		}
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'dashboard';
		$tabs = apply_filters( 'wcde_admin_tabs', array(
			'dashboard' => __( 'Dashboard', 'tarkva-expiry-tracking-and-discount-engine' ),
			'actions'   => __( 'Actions', 'tarkva-expiry-tracking-and-discount-engine' ),
			'engine'    => __( 'Engine', 'tarkva-expiry-tracking-and-discount-engine' ),
			'display'   => __( 'Display', 'tarkva-expiry-tracking-and-discount-engine' ),
			'license'   => __( 'License', 'tarkva-expiry-tracking-and-discount-engine' ),
		) );
		$active = isset( $tabs[ $tab ] ) ? $tab : 'dashboard';
		$notice_msg = isset( $_GET['wcde_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['wcde_msg'] ) ) : '';
		$this->page_open( rawurldecode( $notice_msg ) );
		echo '<nav class="wcde-tabs">';
		foreach ( $tabs as $k => $l ) {
			printf(
				'<a href="%s" class="%s" aria-current="%s">%s</a>',
				esc_url( $this->tab_url( $k ) ),
				esc_attr( 'wcde-tab' . ( $active === $k ? ' is-active' : '' ) ),
				esc_attr( $active === $k ? 'page' : 'false' ),
				esc_html( $l )
			);
		}
		echo '</nav></header>';
		if ( 'engine' === $tab )       { $this->render_engine(); }
		elseif ( 'display' === $tab )  { $this->render_display(); }
		elseif ( 'actions' === $tab )  { $this->render_actions(); }
		elseif ( 'license' === $tab )  { $this->render_license(); }
		elseif ( 'dashboard' === $tab ) { $this->render_dashboard(); }
		// EXTENSION POINT (Pro/add-ons): render any tab registered via 'wcde_admin_tabs'.
		elseif ( has_action( 'wcde_admin_render_tab_' . $tab ) ) { do_action( 'wcde_admin_render_tab_' . $tab ); }
		else { $this->render_dashboard(); }
		echo '</div>';
	}

	/**
	 * Opens the page and its header bar (logo, divider, plugin name), the same header every Tarkva
	 * plugin uses. The caller adds the tabs and closes the header.
	 *
	 * The wp-header-end marker comes first: WordPress moves every admin notice to just after it, so
	 * all notices (this plugin's $msg included) stack above the bar and never split the page.
	 */
	private function page_open( $msg = '' ) {
		echo '<div class="wrap wcde-wrap"><hr class="wp-header-end">';
		if ( '' !== $msg ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
		}
		echo '<header class="wcde-bar"><div class="wcde-brand">';
		// file_exists() so a build without the asset shows no logo, not a broken image.
		$logo_path = __DIR__ . '/assets/tarkva-logo.png';
		if ( file_exists( $logo_path ) ) {
			printf(
				'<a class="wcde-logo" href="https://tarkva.com" target="_blank" rel="noopener"><img src="%s" alt="Tarkva" width="85" height="26"></a>',
				esc_url( add_query_arg( 'ver', WCDE_VERSION . '.' . (int) filemtime( $logo_path ), plugins_url( 'assets/tarkva-logo.png', __FILE__ ) ) )
			);
		}
		echo '<h1>' . esc_html__( 'Expiry & Discounts', 'tarkva-expiry-tracking-and-discount-engine' ) . '</h1></div>';
	}

	/**
	 * Opens a section card. $title and $intro are plain text; $badge is WCDE_Pro::badge() markup or ''.
	 * $class adds a modifier, e.g. 'wcde-card-pro' for the tinted PRO teaser card.
	 */
	private function card_open( $title, $badge = '', $intro = '', $class = '' ) {
		echo '<section class="' . esc_attr( trim( 'wcde-card ' . $class ) ) . '"><h2>' . esc_html( $title ) . wp_kses( $badge, wcde_ui_allowed_html() ) . '</h2>';
		if ( '' !== $intro ) {
			echo '<p class="wcde-card-intro">' . esc_html( $intro ) . '</p>';
		}
	}
	private function card_close() {
		echo '</section>';
	}

	private function heading( $label, $tip ) {
		return '<span class="wcde-tip" title="' . esc_attr( $tip ) . '">' . esc_html( $label ) . '</span>';
	}
	private function form_open( $do ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'wcde_admin_save' );
		echo '<input type="hidden" name="action" value="wcde_admin_save"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
	}

	/* ---- Dashboard ---- */
	private function render_dashboard() {
		$this->card_open( __( 'Reporting', 'tarkva-expiry-tracking-and-discount-engine' ) );
		$this->render_reporting_section();
		$this->card_close();

		$this->card_open( __( 'Actively managed discounts', 'tarkva-expiry-tracking-and-discount-engine' ) );
		$this->render_managed_discounts();
		$this->card_close();
		$this->managed_search_js();
	}

	/**
	 * Free "Revenue & comparison" report (WCDE_Reports_Basic::render() — real numbers for free-tier
	 * metrics, one Pro-gated section at the bottom) plus the free "Email summary" pane
	 * (WCDE_Email_Summary, Pro only adds extra lines to the same email) — kept as lightweight
	 * client-side sub-tabs (no page reload) so this doesn't turn into one huge page as more
	 * reporting is added over time.
	 */
	private function render_reporting_section() {
		echo '<div class="wcde-subtabs"><div class="wcde-segments">';
		echo '<button type="button" class="wcde-segment wcde-subtab-btn is-active" aria-pressed="true" data-subtab="overview">' . esc_html__( 'Overview', 'tarkva-expiry-tracking-and-discount-engine' ) . '</button>';
		echo '<button type="button" class="wcde-segment wcde-subtab-btn" aria-pressed="false" data-subtab="rankings">' . esc_html__( 'Rankings', 'tarkva-expiry-tracking-and-discount-engine' ) . '</button>';
		echo '<button type="button" class="wcde-segment wcde-subtab-btn" aria-pressed="false" data-subtab="email">' . esc_html__( 'Email summary', 'tarkva-expiry-tracking-and-discount-engine' ) . '</button>';
		echo '</div></div>';

		echo '<div class="wcde-subtab-pane" data-subtab="overview">';
		WCDE_Reports_Basic::render();
		echo '</div>';

		echo '<div class="wcde-subtab-pane" data-subtab="rankings" style="display:none">';
		WCDE_Reports_Basic::render_rankings_section();
		echo '</div>';

		echo '<div class="wcde-subtab-pane" data-subtab="email" style="display:none">';
		do_action( 'wcde_reporting_email_ui' );
		echo '</div>';
		wp_register_script( 'wcde-reporting-subtabs', false, array(), WCDE_VERSION, true );
		wp_enqueue_script( 'wcde-reporting-subtabs' );
		ob_start();
		?>
(function(){
	var btns=document.querySelectorAll('.wcde-subtab-btn');
	if(!btns.length){return;}
	btns.forEach(function(btn){
		btn.addEventListener('click', function(){
			var target=btn.getAttribute('data-subtab');
			btns.forEach(function(b){ b.classList.toggle('is-active', b===btn); b.setAttribute('aria-pressed', b===btn ? 'true' : 'false'); });
			document.querySelectorAll('.wcde-subtab-pane').forEach(function(p){
				p.style.display = (p.getAttribute('data-subtab')===target) ? '' : 'none';
			});
		});
	});
	document.querySelectorAll('[data-wcde-custom]').forEach(function(seg){
		var bar=seg.closest('.wcde-toolbar');
		var form=bar?bar.querySelector('.wcde-range'):null;
		if(!form){return;}
		seg.addEventListener('click', function(e){
			e.preventDefault();
			form.hidden=!form.hidden;
			seg.setAttribute('aria-expanded', form.hidden ? 'false' : 'true');
			if(!form.hidden){ form.querySelector('input[type="date"]').focus(); }
		});
	});
	var initial = new URLSearchParams(window.location.search).get('subtab');
	if ( initial ) {
		var match = document.querySelector('.wcde-subtab-btn[data-subtab="'+initial+'"]');
		if ( match ) { match.click(); }
	}
})();
		<?php
		$inline_js = ob_get_clean();
		wp_add_inline_script( 'wcde-reporting-subtabs', $inline_js );
	}

	/**
	 * Renamed from an unlabeled table to describe what it's always actually shown. Grouped by
	 * discount-rule "type" via the 'wcde_managed_discount_groups' filter — only 'expiry' exists
	 * today, but a future rule type can add its own group ( ['label'=>.., 'rows'=>[...]] , same row
	 * shape build_plan_rows() returns) without touching this rendering code at all. Each group past
	 * 15 rows gets its own scrollable, searchable table rather than growing the page indefinitely.
	 */
	private function render_managed_discounts() {
		$rows = $this->e()->build_plan_rows();
		$groups = apply_filters( 'wcde_managed_discount_groups', array(
			'expiry' => array( 'label' => __( 'Expiry-based', 'tarkva-expiry-tracking-and-discount-engine' ), 'rows' => $rows ),
		) );

		$any = false;
		foreach ( $groups as $group ) { if ( ! empty( $group['rows'] ) ) { $any = true; break; } }
		if ( ! $any ) { echo '<p>' . esc_html__( 'No products currently qualify.', 'tarkva-expiry-tracking-and-discount-engine' ) . '</p>'; return; }

		foreach ( $groups as $key => $group ) {
			$group_rows = $group['rows'];
			if ( ! $group_rows ) { continue; }
			$gid = 'wcde-managed-' . sanitize_html_class( $key );

			echo '<h3 class="wcde-subhead">' . esc_html( $group['label'] ) . ' <span class="description">(' . count( $group_rows ) . ')</span></h3>';
			if ( count( $group_rows ) > 15 ) {
				printf( '<p><input type="text" class="regular-text wcde-managed-search" data-target="%s" placeholder="%s"></p>', esc_attr( $gid ), esc_attr__( 'Search by product name or ID…', 'tarkva-expiry-tracking-and-discount-engine' ) );
			}
			printf( '<div id="%s"%s>', esc_attr( $gid ), count( $group_rows ) > 15 ? ' style="max-height:480px;overflow-y:auto;display:block"' : '' );
			echo '<table class="wp-list-table widefat striped"><thead><tr>';
			// position:sticky on each <th> (not the <thead>/<tr> -- unreliable cross-browser there),
			// with an explicit opaque background so scrolled rows don't show through underneath it.
			foreach ( array(
				__( 'ID', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Product', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Type', 'tarkva-expiry-tracking-and-discount-engine' ),
				__( 'Front batch', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Qty', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Days left', 'tarkva-expiry-tracking-and-discount-engine' ),
				__( 'Sold/yr', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Ratio', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Earlier/Later', 'tarkva-expiry-tracking-and-discount-engine' ),
				__( 'Disc %', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Regular', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Sale', 'tarkva-expiry-tracking-and-discount-engine' ),
			) as $th ) {
				echo '<th class="wcde-rank-head">' . esc_html( $th ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $group_rows as $r ) {
				$off = (int) $r['offset'];
				/* translators: %d: number of days */
				$off_label = $off > 0 ? sprintf( __( '%d earlier', 'tarkva-expiry-tracking-and-discount-engine' ), $off ) : ( $off < 0 ? sprintf( __( '%d later', 'tarkva-expiry-tracking-and-discount-engine' ), abs( $off ) ) : '&mdash;' );
				printf( '<tr><td>%d</td><td>%s</td><td>%s</td><td>%s</td><td>%d</td><td>%d</td><td>%d</td><td>%s</td><td>%s</td><td>%d%%</td><td>%s</td><td><strong>%s</strong></td></tr>',
					(int) $r['pid'], esc_html( $r['name'] ), 'best_before' === $r['kind'] ? 'BB' : 'UB', esc_html( $r['front_date'] ), (int) $r['front_qty'], (int) $r['days_to_date'],
					(int) $r['sold'], ( isset( $r['ratio'] ) && $r['ratio'] >= 999 ? '&infin;' : esc_html( $r['ratio'] ?? 0 ) ), esc_html( $off_label ), (int) $r['pct'],
					esc_html( number_format_i18n( $r['regular'], 2 ) ), esc_html( number_format_i18n( $r['sale'], 2 ) ) );
			}
			echo '</tbody></table></div>';
		}
	}

	/** Instant search box behaviour for the managed-discounts and Rankings tables (the Total row stays). */
	private function managed_search_js() {
		wp_register_script( 'wcde-managed-search', false, array(), WCDE_VERSION, true );
		wp_enqueue_script( 'wcde-managed-search' );
		ob_start();
		?>
(function(){
	document.querySelectorAll('.wcde-managed-search').forEach(function(input){
		input.addEventListener('input', function(){
			var term=input.value.toLowerCase();
			var target=document.getElementById(input.getAttribute('data-target'));
			if(!target){return;}
			target.querySelectorAll('tbody tr').forEach(function(tr){
				if(tr.querySelector('.wcde-rank-total')){return;}
				tr.style.display = tr.textContent.toLowerCase().indexOf(term)===-1 ? 'none' : '';
			});
		});
	});
})();
		<?php
		$inline_js = ob_get_clean();
		wp_add_inline_script( 'wcde-managed-search', $inline_js );
	}

	/* ---- License ---- */
	private function render_license() {
		$is_pro = wcde_is_pro();
		$key    = WCDE_Pro::key();
		$status = WCDE_Pro::status();
		$checked = WCDE_Pro::checked_at();

		$this->card_open( __( 'License', 'tarkva-expiry-tracking-and-discount-engine' ) );
		if ( $is_pro ) {
			echo '<div class="notice notice-success inline"><p><strong>' . esc_html__( 'Pro is active.', 'tarkva-expiry-tracking-and-discount-engine' ) . '</strong> ' . esc_html__( 'All Pro features are unlocked.', 'tarkva-expiry-tracking-and-discount-engine' ) . '</p></div>';
		} elseif ( WCDE_Pro::addon_missing() ) {
			echo '<div class="notice notice-warning inline"><p>'
				. wp_kses( WCDE_Pro::addon_missing_message(), wcde_notice_allowed_html() )
				. '</p></div>';
		} elseif ( '' !== $key ) {
			echo '<div class="notice notice-error inline"><p>'
				. wp_kses(
					sprintf(
						/* translators: %s: license status, wrapped in <strong> */
						__( 'License problem (status: %s). Re-enter your key or contact support if this persists.', 'tarkva-expiry-tracking-and-discount-engine' ),
						'<strong>' . esc_html( $status ?: __( 'unknown', 'tarkva-expiry-tracking-and-discount-engine' ) ) . '</strong>'
					),
					wcde_notice_allowed_html()
				)
				. '</p></div>';
		} else {
			/* translators: %s: the word "Free", in bold */
			echo wp_kses( '<div class="notice notice-info inline"><p>' . sprintf( __( 'You are running the %s version. Enter a license key to unlock Pro features.', 'tarkva-expiry-tracking-and-discount-engine' ), '<strong>' . esc_html__( 'Free', 'tarkva-expiry-tracking-and-discount-engine' ) . '</strong>' ) . '</p></div>', wcde_notice_allowed_html() );
		}

		if ( '' === $key ) {
			$this->form_open( 'license_activate' );
			echo '<table class="form-table"><tbody><tr><th>' . esc_html__( 'License key', 'tarkva-expiry-tracking-and-discount-engine' ) . '</th><td>'
				. '<input type="text" name="license_key" value="" class="regular-text" placeholder="XXXXXXXX-XXXX-XXXX-XXXX" autocomplete="off">'
				. '</td></tr></tbody></table>';
			echo '<div class="wcde-card-actions"><button class="button button-primary">' . esc_html__( 'Activate', 'tarkva-expiry-tracking-and-discount-engine' ) . '</button></div></form>';
		} else {
			$this->form_open( 'license_deactivate' );
			printf( '<table class="form-table"><tbody><tr><th>%s</th><td><code>%s</code></td></tr>'
				. '<tr><th>%s</th><td>%s</td></tr>'
				. '<tr><th>%s</th><td>%s</td></tr></tbody></table>',
				esc_html__( 'License key', 'tarkva-expiry-tracking-and-discount-engine' ), esc_html( WCDE_Pro::mask( $key ) ),
				esc_html__( 'Status', 'tarkva-expiry-tracking-and-discount-engine' ), esc_html( $status ?: __( 'unknown', 'tarkva-expiry-tracking-and-discount-engine' ) ),
				esc_html__( 'Last checked', 'tarkva-expiry-tracking-and-discount-engine' ), esc_html( $checked ?: __( 'never', 'tarkva-expiry-tracking-and-discount-engine' ) ) );
			echo '<div class="wcde-card-actions"><button class="button">' . esc_html__( 'Deactivate', 'tarkva-expiry-tracking-and-discount-engine' ) . '</button></div></form>';
		}
		$this->card_close();

		$this->card_open( __( 'What Pro adds', 'tarkva-expiry-tracking-and-discount-engine' ), '', '', 'wcde-card-pro' );
		echo '<ul class="wcde-teaser-list">';
		foreach ( WCDE_Pro::features() as $feat ) { echo '<li>' . wp_kses_post( $feat ) . '</li>'; }
		echo '</ul>';
		// Only when there's genuinely no license on file — someone with an expired/invalid key or a
		// valid key but the Pro plugin not yet installed has already bought; "Get Pro" would be a
		// misleading call-to-action for them, not a helpful one.
		if ( '' === $key ) {
			printf( '<p><a class="button button-primary" href="%s" target="_blank" rel="noopener">%s</a></p>', esc_url( WCDE_Pro::pro_page_url() ), esc_html__( 'Get Pro', 'tarkva-expiry-tracking-and-discount-engine' ) );
		}
		$this->card_close();

		$this->card_open( __( 'Support', 'tarkva-expiry-tracking-and-discount-engine' ) );
		echo '<p style="max-width:640px">' . esc_html__( 'Questions, bug reports, or anything else -- reach us directly:', 'tarkva-expiry-tracking-and-discount-engine' ) . '</p>';
		printf( '<p><a class="button" href="%s" target="_blank" rel="noopener">%s</a></p>', esc_url( 'https://tarkva.com/contact/' ), esc_html__( 'Contact form', 'tarkva-expiry-tracking-and-discount-engine' ) );
		$this->card_close();

		$this->card_open( __( 'Reviews', 'tarkva-expiry-tracking-and-discount-engine' ) );
		WCDE_Review_Request::inline_prompt();
		$this->card_close();
	}

	/* ---- Actions ---- */
	private function render_actions() {
		$current = get_option( 'wcde_cron_schedule', 'daily' );
		$next    = wp_next_scheduled( 'wcde_cron_reconcile' );
		$last    = get_option( 'wcde_last_cron', '' );
		$this->card_open( __( 'Automatic schedule', 'tarkva-expiry-tracking-and-discount-engine' ), '', __( 'Periodically recalculates and applies discounts based on configured rules.', 'tarkva-expiry-tracking-and-discount-engine' ) );
		$this->form_open( 'save_schedule' );
		echo '<div class="wcde-form-actions" style="margin:16px 0 0"><select name="cron_schedule">';
		foreach ( WCDE_Automation::schedules() as $val => $lbl ) { printf( '<option value="%s"%s>%s</option>', esc_attr( $val ), selected( $current, $val, false ), esc_html( $lbl ) ); }
		echo '</select> <button class="button">' . esc_html__( 'Save schedule', 'tarkva-expiry-tracking-and-discount-engine' ) . '</button></div>';
		echo '<p class="description">' . esc_html__( 'Next run:', 'tarkva-expiry-tracking-and-discount-engine' ) . ' ' . ( $next ? esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $next ), 'Y-m-d H:i' ) ) : esc_html__( 'not scheduled', 'tarkva-expiry-tracking-and-discount-engine' ) )
			. ( $last ? ' &middot; ' . esc_html__( 'Last run:', 'tarkva-expiry-tracking-and-discount-engine' ) . ' ' . esc_html( $last ) : '' )
			. '</p></form>';
		$this->card_close();

		$p = $this->e()->apply_reconcile( '', 2000, false );
		$this->card_open( __( 'Pending changes', 'tarkva-expiry-tracking-and-discount-engine' ) );
		/* translators: 1: number of pending changes, 2: number of protected manual sales */
		echo '<p>' . esc_html( sprintf(
			/* translators: 1: number of pending changes, 2: number of manual sales protected */
			__( '%1$d change(s) pending, %2$d manual sale(s) protected.', 'tarkva-expiry-tracking-and-discount-engine' ), count( $p['changes'] ), $p['manual']
		) ) . '</p>';
		if ( $p['changes'] ) {
			echo '<table class="wp-list-table widefat striped"><thead><tr><th>' . esc_html__( 'ID', 'tarkva-expiry-tracking-and-discount-engine' ) . '</th><th>' . esc_html__( 'Product', 'tarkva-expiry-tracking-and-discount-engine' ) . '</th><th>' . esc_html__( 'Disc %', 'tarkva-expiry-tracking-and-discount-engine' ) . '</th><th>' . esc_html__( 'Regular', 'tarkva-expiry-tracking-and-discount-engine' ) . '</th><th>' . esc_html__( 'Sale', 'tarkva-expiry-tracking-and-discount-engine' ) . '</th><th>' . esc_html__( 'Reason', 'tarkva-expiry-tracking-and-discount-engine' ) . '</th><th>' . esc_html__( 'Action', 'tarkva-expiry-tracking-and-discount-engine' ) . '</th></tr></thead><tbody>';
			foreach ( $p['changes'] as $c ) {
				// 'reason_note' (WCDE_Engine::velocity_note()) is a hover-only detail, not appended
				// to the visible reason text -- real feedback after trying that: too long for a
				// dense list-table column meant to be read at a glance. Same '.wcde-tip' convention
				// as heading()/row() elsewhere: the reason text itself becomes the hover target
				// (dotted underline on hover, see menu_color_css()'s shared CSS) rather than a
				// separate icon competing for space next to it.
				$reason_text = esc_html( $c['reason'] ?? '' );
				$reason_cell = ! empty( $c['reason_note'] )
					? '<span class="wcde-tip" title="' . esc_attr( $c['reason_note'] ) . '">' . $reason_text . '</span>'
					: $reason_text;
				printf( '<tr><td>%d</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>', (int) $c['ID'], esc_html( $c['name'] ), esc_html( $c['pct'] ? $c['pct'] . '%' : '—' ), null === $c['regular'] ? '&mdash;' : esc_html( number_format_i18n( $c['regular'], 2 ) ), null === $c['sale'] ? '&mdash;' : esc_html( number_format_i18n( $c['sale'], 2 ) ), wp_kses( $reason_cell, wcde_ui_allowed_html() ), esc_html( $c['action'] ) );
			}
			echo '</tbody></table>';
		}
		echo '<div class="wcde-card-actions">';
		$this->form_wrap_inline( 'apply', __( 'Apply now', 'tarkva-expiry-tracking-and-discount-engine' ), 'button-primary', __( 'Apply all pending discount changes now?', 'tarkva-expiry-tracking-and-discount-engine' ) );
		$this->form_wrap_inline( 'clear', __( 'Clear all managed discounts', 'tarkva-expiry-tracking-and-discount-engine' ), 'button', __( 'Remove ALL discounts this engine manages? This cannot be undone.', 'tarkva-expiry-tracking-and-discount-engine' ) );
		echo '</div>';
		$this->card_close();
		$this->render_backups();
		$this->render_csv_export();
		$this->render_uninstall_mode();
	}

	private function render_csv_export() {
		$this->card_open( __( 'CSV import / export', 'tarkva-expiry-tracking-and-discount-engine' ), '', __( 'Download every tracked product\'s expiry type and batches as a CSV file — one row per batch, identified by SKU or product ID (whichever you use). Useful as a spreadsheet-friendly backup, or as the starting template for a bulk CSV import.', 'tarkva-expiry-tracking-and-discount-engine' ) );
		$this->form_open( 'csv_export' );
		echo '<p><button class="button button-secondary">' . esc_html__( 'Download CSV', 'tarkva-expiry-tracking-and-discount-engine' ) . '</button></p></form>';

		echo '<h3 class="wcde-subhead">' . esc_html__( 'CSV import', 'tarkva-expiry-tracking-and-discount-engine' ) . wp_kses( WCDE_Pro::badge(), wcde_ui_allowed_html() ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'Upload a CSV to bulk-update batch and expiry data — each row can identify its product by SKU or by product ID.', 'tarkva-expiry-tracking-and-discount-engine' ) . '</p>';
		if ( wcde_is_pro() ) {
			// EXTENSION POINT (Pro): the actual upload form + result report render here.
			do_action( 'wcde_after_csv_export_ui' );
		} else {
			$this->render_csv_import_locked();
		}
		$this->card_close();
	}

	/** Shown instead of a working form when Pro isn't active — same shape as the real one, disabled. */
	private function render_csv_import_locked() {
		echo '<table class="form-table"><tbody><tr><th>' . esc_html__( 'CSV file', 'tarkva-expiry-tracking-and-discount-engine' ) . '</th><td><input type="file" disabled></td></tr></tbody></table>';
		printf(
			'<p><button class="button button-primary" disabled>%s</button> <a class="button" href="%s" target="_blank" rel="noopener">%s</a></p>',
			esc_html__( 'Upload and import', 'tarkva-expiry-tracking-and-discount-engine' ), esc_url( WCDE_Pro::pro_page_url() ), esc_html__( 'Get Pro', 'tarkva-expiry-tracking-and-discount-engine' )
		);
	}
	private function form_wrap_inline( $do, $label, $class, $confirm ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:0" onsubmit="return confirm(' . "'" . esc_js( $confirm ) . "'" . ');">';
		wp_nonce_field( 'wcde_admin_save' );
		echo '<input type="hidden" name="action" value="wcde_admin_save"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
		echo '<button class="button ' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/* ---- Engine (backend) ---- */
	private function render_engine() {
		$s = $this->e()->settings();
		$this->form_open( 'save_engine' );
		$this->card_open( __( 'General', 'tarkva-expiry-tracking-and-discount-engine' ) );
		echo '<table class="form-table"><tbody>';
		printf( '<tr><th>%s</th><td><input type="number" name="bb_grace" value="%d"> %s</td></tr>', wp_kses( $this->heading( __( 'Best-before: sellable days offset', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Sellable cutoff relative to the printed date. Positive = after the date.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ), (int) $s['bb_grace'], esc_html__( 'days', 'tarkva-expiry-tracking-and-discount-engine' ) );
		printf( '<tr><th>%s</th><td><input type="number" name="ub_grace" value="%d"> %s</td></tr>', wp_kses( $this->heading( __( 'Use-by: sellable days offset', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Sellable cutoff relative to the printed date. Negative = before the date.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ), (int) $s['ub_grace'], esc_html__( 'days', 'tarkva-expiry-tracking-and-discount-engine' ) );
		$mode = $s['manual_sales_mode'] ?? 'protect';
		printf(
			'<tr><th>%s</th><td>'
			. '<label><input type="radio" name="manual_sales_mode" value="protect" %s> %s</label><br>'
			. '<label><input type="radio" name="manual_sales_mode" value="override" %s> %s</label><br>'
			. '<label><input type="radio" name="manual_sales_mode" value="override_if_cheaper" %s> %s</label>'
			. '</td></tr>',
			wp_kses( $this->heading( __( 'Manual sales', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Whether the engine can ever override a price you set by hand.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ),
			checked( 'protect' === $mode, true, false ), esc_html__( 'Protect: never touch a manual sale', 'tarkva-expiry-tracking-and-discount-engine' ),
			checked( 'override' === $mode, true, false ), esc_html__( 'Always override with the computed discount', 'tarkva-expiry-tracking-and-discount-engine' ),
			checked( 'override_if_cheaper' === $mode, true, false ), esc_html__( 'Override only when the computed discount is cheaper', 'tarkva-expiry-tracking-and-discount-engine' )
		);
		printf( '<tr><th>%s</th><td><label><input type="checkbox" name="instant_reconcile_enabled" value="1" %s%s> %s</label><p class="description">%s</p></td></tr>',
			wp_kses( $this->heading( __( 'Instant recompute', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Recomputes a product\'s price the moment its stock changes, instead of waiting for the next scheduled run.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ) . wp_kses( WCDE_Pro::badge(), wcde_ui_allowed_html() ),
			checked( ! empty( $s['instant_reconcile_enabled'] ), true, false ), wcde_is_pro() ? '' : ' disabled',
			esc_html__( 'Update prices instantly when stock changes', 'tarkva-expiry-tracking-and-discount-engine' ),
			esc_html__( 'Instantly updates a product\'s price when the relevant conditions have changed, e.g. stock change.', 'tarkva-expiry-tracking-and-discount-engine' ) );
		$cc_dis = ( wcde_is_pro() && ! empty( $s['cache_clear_enabled'] ) ) ? '' : ' disabled';
		printf(
			'<tr><th>%s</th><td>'
			. '<label><input type="checkbox" name="cache_clear_enabled" id="wcde-cache-clear-enabled" value="1" %s%s> %s</label>'
			. '<p class="description">%s</p>'
			. '<div id="wcde-cache-sub" style="margin-top:10px;padding-left:18px;border-left:2px solid #dcdcde">'
			. '<label><input type="checkbox" name="cache_clear_categories" value="1" %s%s> %s</label>'
			. '<p class="description" style="margin:2px 0 12px">%s</p>'
			. '<label><input type="checkbox" name="cloudflare_enabled" id="wcde-cloudflare-enabled" value="1" %s%s> %s</label>'
			. '<p class="description" style="margin:2px 0 8px">%s</p>'
			. '<div id="wcde-cloudflare-fields" style="%s">'
			. '<p style="display:flex;align-items:center;gap:8px;margin:4px 0"><label style="width:80px;flex-shrink:0">%s</label><input type="password" name="cloudflare_api_token" value="" class="regular-text" placeholder="%s" autocomplete="new-password"%s></p>'
			. '<p style="display:flex;align-items:center;gap:8px;margin:4px 0"><label style="width:80px;flex-shrink:0">%s</label><input type="text" name="cloudflare_zone_id" value="%s" class="regular-text" autocomplete="off"%s></p>'
			. '</div>'
			. '</div>'
			. '</td></tr>',
			wp_kses( $this->heading( __( 'Cache clearing', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Clears only that one product\'s cached page when its price changes, not a full-site purge. Off by default. If your caching plugin/CDN isn\'t in the supported list, price changes may take longer to show to shoppers until its own cache expires.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ) . wp_kses( WCDE_Pro::badge(), wcde_ui_allowed_html() ),
			checked( ! empty( $s['cache_clear_enabled'] ), true, false ), wcde_is_pro() ? '' : ' disabled', esc_html__( 'Clear page cache when a price changes', 'tarkva-expiry-tracking-and-discount-engine' ),
			esc_html__( 'Best-effort support for WP Rocket, W3 Total Cache, WP Super Cache, WP Fastest Cache, LiteSpeed Cache, and Cache Enabler. Doesn\'t reach a CDN/edge cache (e.g. Cloudflare) unless separately configured.', 'tarkva-expiry-tracking-and-discount-engine' ),
			checked( ! empty( $s['cache_clear_categories'] ), true, false ), esc_attr( $cc_dis ), esc_html__( 'Also clear category pages listing this product', 'tarkva-expiry-tracking-and-discount-engine' ),
			esc_html__( 'Looks up the product\'s categories and clears cache on those pages too.', 'tarkva-expiry-tracking-and-discount-engine' ),
			checked( ! empty( $s['cloudflare_enabled'] ), true, false ), esc_attr( $cc_dis ), esc_html__( 'Also purge Cloudflare', 'tarkva-expiry-tracking-and-discount-engine' ),
			/* translators: %s: URL of Cloudflare's own API-token guide */
			wp_kses( sprintf( __( 'For stores behind Cloudflare. Create a token scoped to Zone &rarr; Cache Purge, then paste it below with your Zone ID. <a href="%s" target="_blank" rel="noopener">Cloudflare\'s own guide &rarr;</a>', 'tarkva-expiry-tracking-and-discount-engine' ), 'https://developers.cloudflare.com/fundamentals/api/get-started/create-token/' ), wcde_notice_allowed_html() ), // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- a documentation link the admin clicks; nothing is loaded from this host.
			! empty( $s['cloudflare_enabled'] ) ? '' : 'display:none',
			esc_html__( 'API token', 'tarkva-expiry-tracking-and-discount-engine' ),
			esc_attr( '' !== ( $s['cloudflare_api_token'] ?? '' ) ? __( 'Leave blank to keep the current token', 'tarkva-expiry-tracking-and-discount-engine' ) : __( 'Paste your scoped Cloudflare API token', 'tarkva-expiry-tracking-and-discount-engine' ) ), esc_attr( $cc_dis ),
			esc_html__( 'Zone ID', 'tarkva-expiry-tracking-and-discount-engine' ),
			esc_attr( $s['cloudflare_zone_id'] ?? '' ), esc_attr( $cc_dis )
		);
		printf( '<tr><th>%s</th><td><label><input type="checkbox" name="cart_split_enabled" value="1" %s%s> %s</label><p class="description">%s</p></td></tr>',
			wp_kses( $this->heading( __( 'Cart price-split', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Splits the cart line so only the at-risk batch quantity gets the discounted price; anything beyond that quantity is charged full price. Requires an active Pro license.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ) . wp_kses( WCDE_Pro::badge(), wcde_ui_allowed_html() ),
			checked( ! empty( $s['cart_split_enabled'] ), true, false ), wcde_is_pro() ? '' : ' disabled',
			esc_html__( 'Enable cart price-split', 'tarkva-expiry-tracking-and-discount-engine' ),
			esc_html__( 'When a customer orders more than the discounted batch quantity, the extra units are charged full price instead of the whole order getting the sale price.', 'tarkva-expiry-tracking-and-discount-engine' ) );
		$cost_source_options = '';
		foreach ( array( 'auto' => __( 'Auto-detect', 'tarkva-expiry-tracking-and-discount-engine' ), 'atum' => __( 'ATUM purchase price', 'tarkva-expiry-tracking-and-discount-engine' ), 'wc_native' => __( 'WooCommerce native cost', 'tarkva-expiry-tracking-and-discount-engine' ) ) as $val => $lbl ) {
			$cost_source_options .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $val ), selected( $s['profit_cost_source'] ?? 'auto', $val, false ), esc_html( $lbl ) );
		}
		printf( '<tr><th>%s</th><td><select name="profit_cost_source"%s>%s</select> <label style="margin-left:14px"><input type="checkbox" name="profit_cost_includes_vat" value="1" %s%s> %s</label><p class="description">%s</p></td></tr>',
			wp_kses( $this->heading( __( 'Profit margin cost source', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Where each product\'s cost is read from, for profit-margin reporting. Auto-detect tries ATUM first, then WooCommerce\'s native cost field. Reporting always shows revenue and margin net of VAT, so check "includes VAT" if the cost you enter is VAT-inclusive.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ) . wp_kses( WCDE_Pro::badge(), wcde_ui_allowed_html() ),
			wcde_is_pro() ? '' : ' disabled',
			wp_kses( $cost_source_options, wcde_table_allowed_html() ),
			checked( ! empty( $s['profit_cost_includes_vat'] ), true, false ), wcde_is_pro() ? '' : ' disabled',
			esc_html__( 'The cost value includes VAT', 'tarkva-expiry-tracking-and-discount-engine' ),
			esc_html__( 'Used by the profit-margin figures in Reporting.', 'tarkva-expiry-tracking-and-discount-engine' )
		);
		echo '</tbody></table>';
		$this->card_close();
		if ( wcde_is_pro() ) {
			wp_register_script( 'wcde-cache-clear-toggle', false, array(), WCDE_VERSION, true );
			wp_enqueue_script( 'wcde-cache-clear-toggle' );
			ob_start();
			?>
(function(){
	var parent=document.getElementById('wcde-cache-clear-enabled');
	var sub=document.getElementById('wcde-cache-sub');
	var cf=document.getElementById('wcde-cloudflare-enabled');
	var cfFields=document.getElementById('wcde-cloudflare-fields');
	if(!parent||!sub){return;}
	function sync(){
		sub.style.opacity=parent.checked?'':'0.45';
		sub.querySelectorAll('input').forEach(function(i){i.disabled=!parent.checked;});
		if(cf&&cfFields){ cfFields.style.display=(parent.checked&&cf.checked)?'':'none'; }
	}
	parent.addEventListener('change',sync);
	if(cf){ cf.addEventListener('change',sync); }
	sync();
})();
			<?php
			$inline_js = ob_get_clean();
			wp_add_inline_script( 'wcde-cache-clear-toggle', $inline_js );
		}
		foreach ( array( 'tiers_ub' => __( 'Use-by discount tiers', 'tarkva-expiry-tracking-and-discount-engine' ), 'tiers_bb' => __( 'Best-before discount tiers', 'tarkva-expiry-tracking-and-discount-engine' ) ) as $key => $label ) {
			$t = $s[ $key ]; ksort( $t );

			echo '<section class="wcde-card"><h2>' . wp_kses( $this->heading( $label, __( 'Days left = days until the sellable deadline. When days-left drops to or below a threshold, that discount % applies.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ) . '</h2>';
			echo '<table class="widefat wcde-tier-table" data-key="' . esc_attr( $key ) . '" style="max-width:460px"><thead><tr><th>' . esc_html__( 'Days left &le;', 'tarkva-expiry-tracking-and-discount-engine' ) . '</th><th>' . esc_html__( 'Discount %', 'tarkva-expiry-tracking-and-discount-engine' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $t as $days => $pct ) { $this->tier_row( $key, $days, $pct ); }
			echo '</tbody></table>';
			printf(
				'<p><button type="button" class="button wcde-add-row" data-key="%s">%s</button></p>',
				esc_attr( $key ), esc_html__( '+ Add tier', 'tarkva-expiry-tracking-and-discount-engine' )
			);
			$this->card_close();
		}
		$this->render_velocity_section( $s );
		$this->render_exclusions( $s );
		echo '<div class="wcde-form-actions"><button class="button button-primary button-large">' . esc_html__( 'Save engine settings', 'tarkva-expiry-tracking-and-discount-engine' ) . '</button></div></form>';
		$this->tier_js();
	}

	/**
	 * One consolidated, Pro-gated section for every stock & velocity setting. Two mutually
	 * exclusive modes share the enable toggle, window, and min_qty; only one mode's own fields are
	 * shown/editable at a time (JS), and the whole section dims (but never hides) when Pro is
	 * active but the enable toggle is off.
	 */
	private function render_velocity_section( $s ) {
		$this->card_open( __( 'Stock &amp; Velocity', 'tarkva-expiry-tracking-and-discount-engine' ), WCDE_Pro::badge(), __( 'Adjusts pricing based on how a product\'s stock compares to its sales pace, on top of the plain date-based tiers above. Off: only the date tiers apply.', 'tarkva-expiry-tracking-and-discount-engine' ) );
		$pro = wcde_is_pro(); $dis = $pro ? '' : ' disabled';
		echo '<table class="form-table"><tbody>';
		printf( '<tr><th>%s</th><td><label><input type="checkbox" name="velocity_enabled" value="1" %s%s> %s</label></td></tr>',
			wp_kses( $this->heading( __( 'Stock &amp; velocity', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Turns every setting in this section on or off.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ), checked( ! empty( $s['velocity_enabled'] ), true, false ), esc_attr( $dis ), esc_html__( 'Enable stock &amp; velocity adjustment', 'tarkva-expiry-tracking-and-discount-engine' ) );
		printf( '<tr class="wcde-velocity-body"><th>%s</th><td><input type="number" name="window" value="%d" min="1"%s> %s</td></tr>',
			wp_kses( $this->heading( __( 'Sales history window', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Days of past sales used to judge how fast a product sells.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ), (int) $s['window'], esc_attr( $dis ), esc_html__( 'days', 'tarkva-expiry-tracking-and-discount-engine' ) );
		printf( '<tr class="wcde-velocity-body"><th>%s</th><td><input type="number" name="min_qty" value="%d" min="1"%s> %s<p class="description">%s</p></td></tr>',
			wp_kses( $this->heading( __( 'Minimum stock for the nudge', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Below this size, a batch always follows the plain date tiers.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ), (int) $s['min_qty'], esc_attr( $dis ), esc_html__( 'units', 'tarkva-expiry-tracking-and-discount-engine' ),
			esc_html__( 'The adjustment below is only calculated for a batch holding at least this many units.', 'tarkva-expiry-tracking-and-discount-engine' ) );
		printf( '<tr class="wcde-velocity-body"><th>%s</th><td>'
			. '<label><input type="radio" name="velocity_mode" value="days"%s %s> %s</label><br>'
			. '<label><input type="radio" name="velocity_mode" value="percent"%s %s> %s</label>'
			. '</td></tr>',
			wp_kses( $this->heading( __( 'Adjustment mode', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Choose whether stock & velocity shifts WHEN a product starts discounting, or adjusts HOW MUCH it discounts by.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ),
			esc_attr( $dis ), checked( 'percent' !== ( $s['velocity_mode'] ?? 'days' ), true, false ), esc_html__( 'Adjust discounting timing', 'tarkva-expiry-tracking-and-discount-engine' ),
			esc_attr( $dis ), checked( 'percent' === ( $s['velocity_mode'] ?? 'days' ), true, false ), esc_html__( 'Adjust discount amount', 'tarkva-expiry-tracking-and-discount-engine' )
		);
		printf( '<tr class="wcde-velocity-body wcde-velocity-mode-days"><th>%s</th><td><input type="number" name="velocity_max_days_earlier" value="%d" min="0"%s> %s</td></tr>',
			wp_kses( $this->heading( __( 'Maximum days to discount earlier', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'For slow-moving/overstocked batches, discounting can start up to this many days before the plain tier schedule would normally trigger it.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ), (int) $s['velocity_max_days_earlier'], esc_attr( $dis ), esc_html__( 'days', 'tarkva-expiry-tracking-and-discount-engine' ) );
		printf( '<tr class="wcde-velocity-body wcde-velocity-mode-days"><th>%s</th><td><input type="number" name="velocity_max_days_later" value="%d" min="0"%s> %s</td></tr>',
			wp_kses( $this->heading( __( 'Maximum days to delay discount', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'For fast-moving batches, discounting can be pushed back by up to this many days.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ), (int) $s['velocity_max_days_later'], esc_attr( $dis ), esc_html__( 'days', 'tarkva-expiry-tracking-and-discount-engine' ) );
		printf( '<tr class="wcde-velocity-body wcde-velocity-mode-days"><th>%s</th><td><input type="number" name="velocity_skip_buffer_days" value="%d" min="0"%s> %s<p class="description">%s</p></td></tr>',
			wp_kses( $this->heading( __( 'Skip discount if selling out this early', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Compares the projected sell-out date to the sellable deadline.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ), (int) $s['velocity_skip_buffer_days'], esc_attr( $dis ), esc_html__( 'days', 'tarkva-expiry-tracking-and-discount-engine' ),
			esc_html__( 'If a batch is projected, at its current sales pace, to sell out at least this many days before its sellable deadline, no discount is applied at all.', 'tarkva-expiry-tracking-and-discount-engine' ) );
		printf( '<tr class="wcde-velocity-body wcde-velocity-mode-percent"><th>%s</th><td><input type="number" name="velocity_max_pct_increase" value="%d" min="0" max="100"%s> %s</td></tr>',
			wp_kses( $this->heading( __( 'Maximum discount increase', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'For slow-moving/overstocked batches, up to this many extra percentage points are added to the plain tier\'s discount.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ), (int) $s['velocity_max_pct_increase'], esc_attr( $dis ), esc_html__( 'pct. points', 'tarkva-expiry-tracking-and-discount-engine' ) );
		printf( '<tr class="wcde-velocity-body wcde-velocity-mode-percent"><th>%s</th><td><input type="number" name="velocity_max_pct_decrease" value="%d" min="0" max="100"%s> %s</td></tr>',
			wp_kses( $this->heading( __( 'Maximum discount decrease', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'For fast-moving batches, up to this many percentage points are subtracted from the plain tier\'s discount.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ), (int) $s['velocity_max_pct_decrease'], esc_attr( $dis ), esc_html__( 'pct. points', 'tarkva-expiry-tracking-and-discount-engine' ) );
		printf( '<tr class="wcde-velocity-body wcde-velocity-mode-percent"><th>%s</th><td><input type="number" name="velocity_floor_pct" value="%d" min="0" max="100"%s> %%<p class="description">%s</p></td></tr>',
			wp_kses( $this->heading( __( 'Minimum total discount', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'A lower bound on the final discount percentage.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ), (int) $s['velocity_floor_pct'], esc_attr( $dis ), esc_html__( 'Never goes below this. 0 = no minimum.', 'tarkva-expiry-tracking-and-discount-engine' ) );
		printf( '<tr class="wcde-velocity-body wcde-velocity-mode-percent"><th>%s</th><td><input type="number" name="velocity_ceiling_pct" value="%d" min="0" max="100"%s> %%<p class="description">%s</p></td></tr>',
			wp_kses( $this->heading( __( 'Maximum total discount', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'An upper bound on the final discount percentage.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ), (int) $s['velocity_ceiling_pct'], esc_attr( $dis ), esc_html__( 'Never goes above this. 0 = no maximum.', 'tarkva-expiry-tracking-and-discount-engine' ) );
		echo '</tbody></table>';
		$this->card_close();
		$is_pro_js = wcde_is_pro() ? 'true' : 'false';
		wp_register_script( 'wcde-velocity-toggle', false, array(), WCDE_VERSION, true );
		wp_enqueue_script( 'wcde-velocity-toggle' );
		ob_start();
		?>
(function(){
	var isPro=<?php echo 'true' === $is_pro_js ? 'true' : 'false'; ?>;
	var v=document.querySelector('input[name="velocity_enabled"]');
	var rows=document.querySelectorAll('tr.wcde-velocity-body');
	if(!v||!rows.length){return;}
	function mode(){
		var r=document.querySelector('input[name="velocity_mode"]:checked');
		return r?r.value:'days';
	}
	function sync(){
		var on=isPro&&v.checked, m=mode();
		rows.forEach(function(tr){
			tr.style.opacity=(isPro&&!on)?'0.45':'';
			var isDays=tr.classList.contains('wcde-velocity-mode-days');
			var isPct=tr.classList.contains('wcde-velocity-mode-percent');
			tr.style.display=(isDays&&m!=='days')||(isPct&&m!=='percent')?'none':'';
			tr.querySelectorAll('input').forEach(function(i){i.disabled=!on;});
		});
	}
	v.addEventListener('change',sync);
	document.querySelectorAll('input[name="velocity_mode"]').forEach(function(r){r.addEventListener('change',sync);});
	sync();
})();
		<?php
		$inline_js = ob_get_clean();
		wp_add_inline_script( 'wcde-velocity-toggle', $inline_js );
	}

	/**
	 * Products/categories excluded from discount-engine management entirely (free, ungated — this
	 * is core flexibility, not a premium convenience). Search box backed by ajax_search_exclusions()
	 * above; selections render as removable pills so the list stays compact regardless of how many
	 * are configured, instead of growing indefinitely down the page.
	 */
	private function render_exclusions( $s ) {
		$excluded_products   = array_map( 'intval', (array) ( $s['excluded_products'] ?? array() ) );
		$excluded_categories = array_map( 'intval', (array) ( $s['excluded_categories'] ?? array() ) );

		$this->card_open( __( 'Excluded from management', 'tarkva-expiry-tracking-and-discount-engine' ), '', __( 'Products or categories listed here are skipped by the discount engine entirely — no automatic pricing, ever, regardless of batches or stock.', 'tarkva-expiry-tracking-and-discount-engine' ) );

		$initial = array();
		foreach ( $excluded_products as $pid_ex ) {
			$p = wc_get_product( $pid_ex );
			if ( $p ) { $initial[] = array( 'id' => 'product_' . $pid_ex, 'text' => $p->get_name() . ' (#' . $pid_ex . ')' ); }
		}
		foreach ( $excluded_categories as $cid_ex ) {
			$t = get_term( $cid_ex, 'product_cat' );
			if ( $t && ! is_wp_error( $t ) ) { $initial[] = array( 'id' => 'category_' . $cid_ex, 'text' => $t->name . ' (#' . $cid_ex . ')' ); }
		}

		echo '<div id="wcde-exclusions" style="max-width:460px">';
		printf( '<input type="text" id="wcde-exclusion-search" class="regular-text" placeholder="%s" autocomplete="off">', esc_attr__( 'Search products or categories to exclude…', 'tarkva-expiry-tracking-and-discount-engine' ) );
		echo '<div id="wcde-exclusion-results" style="position:relative"></div>';
		echo '<div id="wcde-exclusion-pills" style="max-height:160px;overflow-y:auto;border:1px solid #c3c4c7;padding:8px;margin-top:8px;border-radius:6px;min-height:20px;"></div>';
		echo '</div>';
		$this->card_close();
		$initial         = $initial ? $initial : array();
		$exclusion_nonce = wp_create_nonce( 'wcde_exclusion_search' );
		wp_register_script( 'wcde-exclusions', false, array(), WCDE_VERSION, true );
		wp_enqueue_script( 'wcde-exclusions' );
		ob_start();
		?>
(function(){
	// Hex-escape flags, not a bare wp_json_encode(): these values include product/category names,
	// which are merchant-controlled text. Without them a name containing a literal closing script
	// tag would break out of the surrounding script element entirely.
	var initial = <?php echo wp_json_encode( $initial, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
	var nonce = '<?php echo esc_js( $exclusion_nonce ); ?>';
	var container = document.getElementById('wcde-exclusions');
			var pillsBox  = document.getElementById('wcde-exclusion-pills');
			var searchBox = document.getElementById('wcde-exclusion-search');
			var resultsBox= document.getElementById('wcde-exclusion-results');
			var selected  = initial.slice();

			function renderPills(){
				pillsBox.innerHTML='';
				container.querySelectorAll('input[type=hidden]').forEach(function(i){ i.remove(); });
				selected.forEach(function(item){
					var span=document.createElement('span');
					span.style.cssText='display:inline-block;background:#f0f0f1;border-radius:3px;padding:2px 6px;margin:2px;font-size:12px';
					span.textContent=item.text+' ';
					var x=document.createElement('button');
					x.type='button'; x.textContent='×';
					x.style.cssText='border:0;background:none;color:#b32d2e;cursor:pointer;font-weight:700';
					x.addEventListener('click',function(){ selected=selected.filter(function(s){return s.id!==item.id;}); renderPills(); });
					span.appendChild(x);
					pillsBox.appendChild(span);

					var parts=item.id.split('_'); var type=parts[0]; var realId=parts.slice(1).join('_');
					var hidden=document.createElement('input');
					hidden.type='hidden';
					hidden.name = ('product'===type ? 'excluded_products[]' : 'excluded_categories[]');
					hidden.value = realId;
					container.appendChild(hidden);
				});
			}
			renderPills();

			var timer=null;
			searchBox.addEventListener('input', function(){
				clearTimeout(timer);
				var term=searchBox.value.trim();
				if(term.length<2){ resultsBox.innerHTML=''; return; }
				timer=setTimeout(function(){
					var url = ajaxurl + '?action=wcde_search_exclusions&term=' + encodeURIComponent(term) + '&_wpnonce=' + nonce;
					fetch(url).then(function(r){return r.json();}).then(function(rows){
						resultsBox.innerHTML='';
						if(!rows.length){ return; }
						var list=document.createElement('div');
						list.style.cssText='position:absolute;background:#fff;border:1px solid #dcdcde;max-height:320px;overflow-y:auto;z-index:10;width:100%;max-width:400px;box-shadow:0 2px 4px rgba(0,0,0,.1)';
						rows.forEach(function(row){
							var opt=document.createElement('div');
							opt.textContent=row.text; opt.style.cssText='padding:6px 8px;cursor:pointer';
							opt.addEventListener('mouseenter',function(){opt.style.background='#f0f0f1';});
							opt.addEventListener('mouseleave',function(){opt.style.background='';});
							opt.addEventListener('click',function(){
								if(!selected.some(function(s){return s.id===row.id;})){ selected.push(row); renderPills(); }
								searchBox.value=''; resultsBox.innerHTML='';
							});
							list.appendChild(opt);
						});
						resultsBox.appendChild(list);
					});
				}, 250);
			});
		})();
		<?php
		$inline_js = ob_get_clean();
		wp_add_inline_script( 'wcde-exclusions', $inline_js );
	}

	private function render_uninstall_mode() {
		$mode = get_option( 'wcde_uninstall_mode', 'keep_all' );
		$this->card_open( __( 'Uninstall behavior', 'tarkva-expiry-tracking-and-discount-engine' ), '', __( 'Choose what happens to your data if this plugin is ever deleted (not deactivated) from the Plugins screen. Deactivating never touches your data &mdash; this only applies to a full delete.', 'tarkva-expiry-tracking-and-discount-engine' ) );
		$this->form_open( 'save_uninstall_mode' );
		$options = array(
			'keep_all'      => array( __( 'Keep everything (default)', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Deleting the plugin touches nothing. Safe if you might reinstall later.', 'tarkva-expiry-tracking-and-discount-engine' ) ),
			'keep_data'     => array( __( 'Keep data, clear settings', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Engine/Display settings and license are reset; your batch data, backups, and managed discounts stay.', 'tarkva-expiry-tracking-and-discount-engine' ) ),
			'keep_settings' => array( __( 'Keep settings, clear data', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Batches, backups and managed discounts are removed; your Engine/Display settings and license stay.', 'tarkva-expiry-tracking-and-discount-engine' ) ),
			'clean'         => array( __( 'Clean uninstall', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Everything is removed: batch data, backups, settings, and license. Cannot be undone.', 'tarkva-expiry-tracking-and-discount-engine' ) ),
		);
		echo '<table class="form-table"><tbody><tr><th>' . esc_html__( 'On delete', 'tarkva-expiry-tracking-and-discount-engine' ) . '</th><td>';
		foreach ( $options as $val => $info ) {
			printf(
				'<label style="display:block;margin-bottom:8px"><input type="radio" name="uninstall_mode" value="%s" %s> <strong>%s</strong><br><span class="description" style="margin-left:22px">%s</span></label>',
				esc_attr( $val ), checked( $mode, $val, false ), esc_html( $info[0] ), esc_html( $info[1] )
			);
		}
		echo '</td></tr></tbody></table>';
		echo '<div class="wcde-card-actions"><button class="button button-primary">' . esc_html__( 'Save', 'tarkva-expiry-tracking-and-discount-engine' ) . '</button></div></form>';
		$this->card_close();
	}

	private function render_backups() {
		$this->card_open( __( 'Backups', 'tarkva-expiry-tracking-and-discount-engine' ), '', __( 'Snapshot the current expiry type, batches and stock for every tracked product. If data ever drifts you can restore a snapshot &mdash; optionally recalculating stock from sales made since it was taken.', 'tarkva-expiry-tracking-and-discount-engine' ) );

		$this->form_open( 'backup_create' );
		echo '<p><button class="button button-secondary">' . esc_html__( 'Create backup now', 'tarkva-expiry-tracking-and-discount-engine' ) . '</button></p></form>';

		$backups = WCDE_Backup::list_backups();
		if ( ! $backups ) {
			echo '<p>' . esc_html__( 'No backups yet.', 'tarkva-expiry-tracking-and-discount-engine' ) . '</p>';
			$this->render_after_backups_ui();
			$this->card_close();
			return;
		}

		echo '<table class="wp-list-table widefat striped" style="max-width:860px"><thead><tr>'
			. '<th>' . esc_html__( 'Taken', 'tarkva-expiry-tracking-and-discount-engine' ) . '</th><th>' . esc_html__( 'Products', 'tarkva-expiry-tracking-and-discount-engine' ) . '</th><th>' . esc_html__( 'Size', 'tarkva-expiry-tracking-and-discount-engine' ) . '</th><th>' . esc_html__( 'Actions', 'tarkva-expiry-tracking-and-discount-engine' ) . '</th></tr></thead><tbody>';
		foreach ( $backups as $b ) {
			echo '<tr>';
			printf( '<td>%s</td>', esc_html( $b['created'] ?: $b['name'] ) );
			printf( '<td>%s</td>', null === $b['count'] ? '&mdash;' : (int) $b['count'] );
			printf( '<td>%s</td>', esc_html( size_format( (int) $b['size'] ) ) );
			echo '<td style="display:flex;align-items:center;gap:16px;flex-wrap:wrap">';

			printf( '<form method="post" action="%s" style="display:inline-flex;align-items:center;gap:8px;margin:0" onsubmit="return confirm(\'%s\');">', esc_url( admin_url( 'admin-post.php' ) ), esc_js( __( 'Restore this backup? It overwrites current batches and stock for the products in it.', 'tarkva-expiry-tracking-and-discount-engine' ) ) );
			wp_nonce_field( 'wcde_admin_save' );
			echo '<input type="hidden" name="action" value="wcde_admin_save"><input type="hidden" name="do" value="backup_restore">';
			printf( '<input type="hidden" name="backup_file" value="%s">', esc_attr( $b['name'] ) );
			printf( '<label style="font-weight:400;white-space:nowrap"><input type="checkbox" name="replay" value="1" checked> %s</label>', esc_html__( 'recalc from sales', 'tarkva-expiry-tracking-and-discount-engine' ) );
			echo '<button class="button button-primary">' . esc_html__( 'Restore', 'tarkva-expiry-tracking-and-discount-engine' ) . '</button></form>';

			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline;margin:0">';
			wp_nonce_field( 'wcde_admin_save' );
			echo '<input type="hidden" name="action" value="wcde_admin_save"><input type="hidden" name="do" value="backup_download">';
			printf( '<input type="hidden" name="backup_file" value="%s">', esc_attr( $b['name'] ) );
			echo '<button class="button">' . esc_html__( 'Download', 'tarkva-expiry-tracking-and-discount-engine' ) . '</button></form>';

			printf( '<form method="post" action="%s" style="display:inline;margin:0" onsubmit="return confirm(\'%s\');">', esc_url( admin_url( 'admin-post.php' ) ), esc_js( __( 'Delete this backup file permanently?', 'tarkva-expiry-tracking-and-discount-engine' ) ) );
			wp_nonce_field( 'wcde_admin_save' );
			echo '<input type="hidden" name="action" value="wcde_admin_save"><input type="hidden" name="do" value="backup_delete">';
			printf( '<input type="hidden" name="backup_file" value="%s">', esc_attr( $b['name'] ) );
			echo '<button class="button-link" style="color:#d03b3b">' . esc_html__( 'Delete', 'tarkva-expiry-tracking-and-discount-engine' ) . '</button></form>';

			echo '</td></tr>';
		}
		echo '</tbody></table>';
		$this->render_after_backups_ui();
		$this->card_close();
	}

	/**
	 * EXTENSION POINT (Pro): scheduled-backup status line and other backup-related UI
	 * ('wcde_after_backups_ui', hooked by WCDEA_Backups::status_line()). Licensed installs get the
	 * real thing; unlicensed installs previously got nothing at all here -- WCDEA_Backups is only
	 * ever instantiated when Pro is active, so the hook simply had nothing attached and the whole
	 * "automatic backups" feature was invisible on a free install, not just locked. Fixed the same
	 * way render_csv_export() already handles its own Pro-only upload form: show the real shape,
	 * disabled, with a Get Pro link, instead of showing nothing.
	 */
	private function render_after_backups_ui() {
		if ( wcde_is_pro() ) {
			do_action( 'wcde_after_backups_ui' );
			return;
		}
		printf(
			'<p class="description" style="margin-top:10px">%s %s</p>',
			wp_kses( WCDE_Pro::badge(), wcde_ui_allowed_html() ), esc_html__( 'Automatic daily backups run in the background with a configurable retention window.', 'tarkva-expiry-tracking-and-discount-engine' )
		);
		printf(
			'<p><label>%s <input type="number" value="7" min="1" style="width:70px" disabled> %s</label> <button class="button" disabled>%s</button> <a class="button" href="%s" target="_blank" rel="noopener">%s</a></p>',
			esc_html__( 'Keep automatic backups for', 'tarkva-expiry-tracking-and-discount-engine' ), esc_html__( 'day(s)', 'tarkva-expiry-tracking-and-discount-engine' ), esc_html__( 'Save', 'tarkva-expiry-tracking-and-discount-engine' ),
			esc_url( WCDE_Pro::pro_page_url() ), esc_html__( 'Get Pro', 'tarkva-expiry-tracking-and-discount-engine' )
		);
	}

	private function tier_row( $key, $days, $pct ) {
		printf( '<tr><td><input type="number" name="%1$s_days[]" value="%2$s" style="width:90px"></td><td><input type="number" name="%1$s_pct[]" value="%3$s" min="1" max="100" style="width:90px">%%</td><td><button type="button" class="button-link wcde-remove-row" style="color:#b32d2e">%4$s</button></td></tr>', esc_attr( $key ), esc_attr( $days ), esc_attr( $pct ), esc_html__( 'Remove', 'tarkva-expiry-tracking-and-discount-engine' ) );
	}
	private function tier_js() {
		$remove_label = __( 'Remove', 'tarkva-expiry-tracking-and-discount-engine' );
		wp_register_script( 'wcde-tier-rows', false, array(), WCDE_VERSION, true );
		wp_enqueue_script( 'wcde-tier-rows' );
		ob_start();
		?>
(function(){
	function rowHtml(k){return '<tr><td><input type="number" name="'+k+'_days[]" value="" style="width:90px"></td><td><input type="number" name="'+k+'_pct[]" value="" min="1" max="100" style="width:90px">%</td><td><button type="button" class="button-link wcde-remove-row" style="color:#b32d2e"><?php echo esc_js( $remove_label ); ?></button></td></tr>';}
	document.querySelectorAll('.wcde-add-row').forEach(function(b){b.addEventListener('click',function(){var k=b.getAttribute('data-key');var tb=document.querySelector('.wcde-tier-table[data-key="'+k+'"] tbody');if(tb){tb.insertAdjacentHTML('beforeend',rowHtml(k));}});});
	document.addEventListener('click',function(e){if(e.target&&e.target.classList.contains('wcde-remove-row')){var tr=e.target.closest('tr');if(tr){tr.remove();}}});
})();
		<?php
		$inline_js = ob_get_clean();
		wp_add_inline_script( 'wcde-tier-rows', $inline_js );
	}

	/* ---- Display (front-end) ---- */
	/**
	 * Text colour plus an optional background colour for one notice, on a single horizontal line so
	 * a notice still occupies one settings row.
	 *
	 * The background needs its own enable checkbox rather than the colour picker alone: a colour
	 * input always submits a valid hex (browsers default it to black), so a bare picker cannot
	 * express "no background" and the first save would silently box every notice in black.
	 *
	 * Prints rather than returns. The markup carries white-space:nowrap, which wp_kses() strips --
	 * safe here only because a literal format string printed with printf() never passes through kses.
	 */
	private function notice_colors( $s, $key, $dis = '' ) {
		printf(
			'<label style="margin-left:10px;white-space:nowrap">%1$s <input type="color" name="%2$s_color" value="%3$s" style="vertical-align:middle"%4$s></label>'
			. '<label style="margin-left:16px;white-space:nowrap"><input type="checkbox" name="%2$s_bg_enabled" value="1" %5$s%4$s> %6$s</label>'
			. '<input type="color" name="%2$s_bg_color" value="%7$s" style="vertical-align:middle;margin-left:4px"%4$s>',
			esc_html__( 'Text', 'tarkva-expiry-tracking-and-discount-engine' ),
			esc_attr( $key ),
			esc_attr( $s[ $key . '_color' ] ?? '#b32d2e' ),
			esc_attr( $dis ),
			checked( ! empty( $s[ $key . '_bg_enabled' ] ), true, false ),
			esc_html__( 'Background', 'tarkva-expiry-tracking-and-discount-engine' ),
			esc_attr( $s[ $key . '_bg_color' ] ?? '#b32d2e' )
		);
	}

	private function render_display() {
		$s = $this->e()->settings();
		$d = WCDE_Expiry_Display::settings();
		$this->form_open( 'save_display' );

		$this->card_open( __( 'Product-page expiry date', 'tarkva-expiry-tracking-and-discount-engine' ) );
		echo '<table class="form-table"><tbody>';
		printf( '<tr><th>%s</th><td><label><input type="checkbox" name="disp_enabled" value="1" %s> %s</label></td></tr>', esc_html__( 'Show expiry date on product page', 'tarkva-expiry-tracking-and-discount-engine' ), checked( ! empty( $d['enabled'] ), true, false ), esc_html__( 'Enabled', 'tarkva-expiry-tracking-and-discount-engine' ) );
		$dpos = array( 'after_title' => __( 'After product title', 'tarkva-expiry-tracking-and-discount-engine' ), 'after_price' => __( 'After price', 'tarkva-expiry-tracking-and-discount-engine' ), 'before_cart_form' => __( 'Before add-to-cart (default)', 'tarkva-expiry-tracking-and-discount-engine' ), 'after_cart_form' => __( 'After add-to-cart button', 'tarkva-expiry-tracking-and-discount-engine' ), 'before_meta' => __( 'Before product meta', 'tarkva-expiry-tracking-and-discount-engine' ) );
		echo '<tr><th>' . esc_html__( 'Position', 'tarkva-expiry-tracking-and-discount-engine' ) . '</th><td><select name="disp_position">';
		foreach ( $dpos as $val => $lbl ) { printf( '<option value="%s"%s>%s</option>', esc_attr( $val ), selected( $d['position'], $val, false ), esc_html( $lbl ) ); }
		echo '</select></td></tr>';
		foreach ( array( 'bb' => array( __( 'Best-before label', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Best before', 'tarkva-expiry-tracking-and-discount-engine' ) ), 'ub' => array( __( 'Use-by label', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Use by', 'tarkva-expiry-tracking-and-discount-engine' ) ) ) as $type => $info ) {
			list( $th_label, $placeholder ) = $info;
			printf(
				'<tr><th>%s</th><td><input type="text" name="disp_%s_label" value="%s" class="regular-text" placeholder="%s"> '
				. '<label style="margin-left:10px"><input type="checkbox" name="disp_%s_color_enabled" value="1" %s> <input type="color" name="disp_%s_color" value="%s"></label>'
				. '<p class="description">%s</p></td></tr>',
				esc_html( $th_label ), esc_attr( $type ), esc_attr( $d[ $type . '_label' ] ), esc_attr( $placeholder ),
				esc_attr( $type ), checked( ! empty( $d[ $type . '_color_enabled' ] ), true, false ), esc_attr( $type ), esc_attr( $d[ $type . '_color' ] ),
				esc_html__( 'Leave empty for the default. Check the box to override this date\'s color (otherwise it just uses your theme\'s normal text color).', 'tarkva-expiry-tracking-and-discount-engine' )
			);
		}
		echo '</tbody></table>';
		$this->card_close();

		$this->card_open( __( 'Discount notices', 'tarkva-expiry-tracking-and-discount-engine' ), '', __( 'Messages shown on discounted products. All are optional &mdash; leave a field empty to hide it.', 'tarkva-expiry-tracking-and-discount-engine' ) );

		echo '<h3 class="wcde-subhead">' . esc_html__( 'Notice text', 'tarkva-expiry-tracking-and-discount-engine' ) . '</h3>';
		echo '<table class="form-table"><tbody>';
		echo '<tr><th>' . wp_kses( $this->heading( __( 'Best-before notice', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Shown on discounted best-before products. Colors below set the notice text and its optional background.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ) . '</th><td>';
		printf( '<input type="text" name="notice_bb" value="%s" class="regular-text" placeholder="%s"%s>', esc_attr( $s['notice_bb'] ), esc_attr__( 'Discounted due to best-before date approaching', 'tarkva-expiry-tracking-and-discount-engine' ), '' );
		$this->notice_colors( $s, 'notice_bb', '' );
		echo '</td></tr>';
		printf( '<tr><th>%s</th><td><input type="number" name="notice_bb_days" value="%d" min="0"> %s<p class="description">%s</p></td></tr>', wp_kses( $this->heading( __( 'Show best-before notice within', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Days-left is measured to the sellable deadline (printed date + grace), matching the pricing logic. 0 = always while discounted. Controlled separately from the use-by notice below.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ), (int) ( $s['notice_bb_days'] ?? 0 ), esc_html__( 'days', 'tarkva-expiry-tracking-and-discount-engine' ), esc_html__( 'Only show the best-before notice once the product is within this many days of its sellable deadline (the printed date plus/minus the grace offset). 0 = show whenever discounted.', 'tarkva-expiry-tracking-and-discount-engine' ) );
		echo '<tr><th>' . wp_kses( $this->heading( __( 'Use-by notice', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Shown on discounted use-by products. Colors below set the notice text and its optional background.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ) . '</th><td>';
		printf( '<input type="text" name="notice_ub" value="%s" class="regular-text" placeholder="%s"%s>', esc_attr( $s['notice_ub'] ), esc_attr__( 'Discounted due to use-by date approaching', 'tarkva-expiry-tracking-and-discount-engine' ), '' );
		$this->notice_colors( $s, 'notice_ub', '' );
		echo '</td></tr>';
		printf( '<tr><th>%s</th><td><input type="number" name="notice_ub_days" value="%d" min="0"> %s<p class="description">%s</p></td></tr>', wp_kses( $this->heading( __( 'Show use-by notice within', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Days-left is measured to the sellable deadline (printed date + grace), matching the pricing logic. 0 = always while discounted. Controlled separately from the best-before notice above.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ), (int) ( $s['notice_ub_days'] ?? 0 ), esc_html__( 'days', 'tarkva-expiry-tracking-and-discount-engine' ), esc_html__( 'Only show the use-by notice once the product is within this many days of its sellable deadline (the printed date plus/minus the grace offset). 0 = show whenever discounted.', 'tarkva-expiry-tracking-and-discount-engine' ) );
		echo '</tbody></table>';

		echo '<h3 class="wcde-subhead">' . esc_html__( 'Placement', 'tarkva-expiry-tracking-and-discount-engine' ) . '</h3>';
		echo '<table class="form-table"><tbody>';
		$positions = array( 'after_title' => __( 'After product title', 'tarkva-expiry-tracking-and-discount-engine' ), 'after_price' => __( 'After price', 'tarkva-expiry-tracking-and-discount-engine' ), 'before_cart_form' => __( 'Before add-to-cart (default)', 'tarkva-expiry-tracking-and-discount-engine' ), 'after_cart_form' => __( 'After add-to-cart button', 'tarkva-expiry-tracking-and-discount-engine' ), 'before_meta' => __( 'Before product meta', 'tarkva-expiry-tracking-and-discount-engine' ) );
		echo '<tr><th>' . wp_kses( $this->heading( __( 'Notice position', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Where the product-page notice appears.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ) . '</th><td><select name="notice_position">';
		foreach ( $positions as $val => $lbl ) { printf( '<option value="%s"%s>%s</option>', esc_attr( $val ), selected( $s['notice_position'], $val, false ), esc_html( $lbl ) ); }
		echo '</select></td></tr>';
		printf( '<tr><th>%s</th><td><input type="text" name="notice_selector" value="%s" class="regular-text" placeholder=".price, .product_title"><p class="description">%s</p></td></tr>', wp_kses( $this->heading( __( 'Custom placement (CSS selector)', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Inserts the notice before/after the first matching element via JS.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ), esc_attr( $s['notice_selector'] ), esc_html__( 'Advanced: overrides the position above when set.', 'tarkva-expiry-tracking-and-discount-engine' ) );
		echo '<tr><th>' . wp_kses( $this->heading( __( 'Custom placement side', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Whether the notice goes before or after the matched element.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ) . '</th><td><select name="notice_sel_pos">';
		foreach ( array( 'after' => __( 'After element', 'tarkva-expiry-tracking-and-discount-engine' ), 'before' => __( 'Before element', 'tarkva-expiry-tracking-and-discount-engine' ) ) as $val => $lbl ) { printf( '<option value="%s"%s>%s</option>', esc_attr( $val ), selected( $s['notice_sel_pos'], $val, false ), esc_html( $lbl ) ); }
		echo '</select></td></tr>';
		echo '</tbody></table>';

		$this->card_close();
		$this->card_open( __( 'Quantity shown', 'tarkva-expiry-tracking-and-discount-engine' ), WCDE_Pro::badge() );
		echo '<table class="form-table"><tbody>';
		printf( '<tr><th>%s</th><td><label><input type="checkbox" name="notice_show_qty" value="1" %s%s> %s</label></td></tr>', wp_kses( $this->heading( __( 'Show discounted quantity', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Adds the at-risk quantity after the notice.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ), checked( ! empty( $s['notice_show_qty'] ), true, false ), ( wcde_is_pro() ? '' : ' disabled' ), esc_html__( 'Append the discounted quantity to the notice', 'tarkva-expiry-tracking-and-discount-engine' ) );
		/* translators: 1: field label, 2: current value, 3: placeholder text, 4: disabled attribute when unlicensed, 5: field description */
		printf( '<tr><th>%s</th><td><input type="text" name="qty_label" value="%s" class="regular-text" placeholder="%s"%s><p class="description">%s</p></td></tr>', wp_kses( $this->heading( __( 'Quantity label format', 'tarkva-expiry-tracking-and-discount-engine' ), __( '%d is replaced by the number of discounted units.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ), esc_attr( $s['qty_label'] ), esc_attr__( 'Discounted quantity: %d', 'tarkva-expiry-tracking-and-discount-engine' ), ( wcde_is_pro() ? '' : ' disabled' ), esc_html__( 'Use %d where the number should appear.', 'tarkva-expiry-tracking-and-discount-engine' ) );
		printf( '<tr><th>%s</th><td><label><input type="checkbox" name="qty_newline" value="1" %s%s> %s</label></td></tr>', wp_kses( $this->heading( __( 'Quantity line break', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'On: own line. Off: inline after the text.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ), checked( ! empty( $s['qty_newline'] ), true, false ), ( wcde_is_pro() ? '' : ' disabled' ), esc_html__( 'Put the quantity on its own line', 'tarkva-expiry-tracking-and-discount-engine' ) );
		echo '</tbody></table>';

		$this->card_close();
		$this->card_open( __( 'Other notices', 'tarkva-expiry-tracking-and-discount-engine' ), WCDE_Pro::badge() );
		echo '<table class="form-table"><tbody>';
		/* translators: 1: field label, 2: current value, 3: placeholder text, 4: disabled attribute when unlicensed, 5: colour value, 6: disabled attribute, 7: field description */
		echo '<tr><th>' . wp_kses( $this->heading( __( 'Cart-page reminder', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Short reminder next to the discounted cart line.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ) . '</th><td>';
		printf( '<input type="text" name="cart_notice" value="%s" class="regular-text" placeholder="%s"%s>', esc_attr( $s['cart_notice'] ), esc_attr__( 'Discounted — nearing expiry date', 'tarkva-expiry-tracking-and-discount-engine' ), ( wcde_is_pro() ? '' : ' disabled' ) );
		$this->notice_colors( $s, 'cart_notice', ( wcde_is_pro() ? '' : ' disabled' ) );
		printf( '<p class="description">%s</p>', esc_html__( 'Shown under the discounted product in the cart. Empty = off.', 'tarkva-expiry-tracking-and-discount-engine' ) );
		echo '</td></tr>';
		/* translators: 1: field label, 2: current value, 3: placeholder text, 4: disabled attribute when unlicensed, 5: colour value, 6: disabled attribute, 7: field description */
		echo '<tr><th>' . wp_kses( $this->heading( __( 'General discount notice', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Fallback wording for when the discount is active but the expiry-urgency message isn\'t yet the prominent reason for it.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ) . '</th><td>';
		/* translators: %d is shown as typed: the shop owner puts it where the discounted quantity should appear. */
		printf( '<input type="text" name="notice_general" value="%s" class="regular-text" placeholder="%s"%s>', esc_attr( $s['notice_general'] ), esc_attr__( 'Discounted stock: %d', 'tarkva-expiry-tracking-and-discount-engine' ), ( wcde_is_pro() ? '' : ' disabled' ) );
		$this->notice_colors( $s, 'notice_general', ( wcde_is_pro() ? '' : ' disabled' ) );
		/* translators: %d is shown as typed: it names the placeholder the shop owner uses for the quantity. */
		printf( '<p class="description">%s</p>', esc_html__( 'Shown when discounted but not showing the regular notice yet. %d = quantity, empty = off.', 'tarkva-expiry-tracking-and-discount-engine' ) );
		echo '</td></tr>';
		printf( '<tr><th>%s</th><td><label><input type="checkbox" name="general_multibatch" value="1" %s%s> %s</label><p class="description">%s</p></td></tr>', wp_kses( $this->heading( __( 'General notice toggle', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Restricts the general discount notice above to only when a price split is actually possible.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ), checked( ! empty( $s['general_multibatch'] ), true, false ), ( wcde_is_pro() ? '' : ' disabled' ), esc_html__( 'Only show when multiple batches are in stock', 'tarkva-expiry-tracking-and-discount-engine' ), esc_html__( 'Only apply the notice above when multiple batches are in stock. Can be useful for showing the amount of stock that is discounted.', 'tarkva-expiry-tracking-and-discount-engine' ) );
		echo '</tbody></table>';

		$this->card_close();
		$this->card_open( __( 'Discount timer', 'tarkva-expiry-tracking-and-discount-engine' ), WCDE_Pro::badge() );
		echo '<table class="form-table"><tbody>';
		$dt_dis = wcde_is_pro() ? '' : ' disabled';
		printf(
			'<tr><th>%s</th><td><label><input type="checkbox" name="discount_timer_enabled" value="1" %s%s> %s</label></td></tr>',
			wp_kses( $this->heading( __( 'Discount timer', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Ticks down in days, hours and minutes on the product page.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ),
			checked( ! empty( $s['discount_timer_enabled'] ), true, false ), esc_attr( $dt_dis ), esc_html__( 'Show a live countdown to the sellable deadline', 'tarkva-expiry-tracking-and-discount-engine' )
		);
		printf(
			'<tr><th>%s</th><td><input type="number" name="discount_timer_days" value="%d" min="0" style="width:70px"%s> %s <input type="number" name="discount_timer_hours" value="%d" min="0" max="23" style="width:70px"%s> %s</td></tr>',
			wp_kses( $this->heading( __( 'Show timer starting', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'The window itself is a coarse start point (no minutes) — the countdown display still updates to the minute once it\'s showing.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ),
			(int) ( $s['discount_timer_days'] ?? 3 ), esc_attr( $dt_dis ), esc_html__( 'days and', 'tarkva-expiry-tracking-and-discount-engine' ),
			(int) ( $s['discount_timer_hours'] ?? 0 ), esc_attr( $dt_dis ), esc_html__( 'hours before the deadline', 'tarkva-expiry-tracking-and-discount-engine' )
		);
		$dt_positions = array( 'after_title' => __( 'After product title', 'tarkva-expiry-tracking-and-discount-engine' ), 'after_price' => __( 'After price', 'tarkva-expiry-tracking-and-discount-engine' ), 'before_cart_form' => __( 'Before add-to-cart (default)', 'tarkva-expiry-tracking-and-discount-engine' ), 'after_cart_form' => __( 'After add-to-cart button', 'tarkva-expiry-tracking-and-discount-engine' ), 'before_meta' => __( 'Before product meta', 'tarkva-expiry-tracking-and-discount-engine' ) );
		$dt_pos_options = '';
		foreach ( $dt_positions as $val => $lbl ) { $dt_pos_options .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $val ), selected( $s['discount_timer_position'] ?? 'before_cart_form', $val, false ), esc_html( $lbl ) ); }
		printf(
			'<tr><th>%s</th><td><select name="discount_timer_position"%s>%s</select> <input type="color" name="discount_timer_color" value="%s" style="margin-left:14px;vertical-align:middle"%s></td></tr>',
			wp_kses( $this->heading( __( 'Timer position &amp; color', 'tarkva-expiry-tracking-and-discount-engine' ), __( 'Where the timer appears on the product page, and its text/border color.', 'tarkva-expiry-tracking-and-discount-engine' ) ), wcde_ui_allowed_html() ),
			esc_attr( $dt_dis ), wp_kses( $dt_pos_options, wcde_table_allowed_html() ),
			esc_attr( $s['discount_timer_color'] ?? '#b32d2e' ), esc_attr( $dt_dis )
		);
		echo '</tbody></table>';
		$this->card_close();

		echo '<div class="wcde-form-actions"><button class="button button-primary button-large">' . esc_html__( 'Save display settings', 'tarkva-expiry-tracking-and-discount-engine' ) . '</button></div></form>';
	}
}

if ( is_admin() ) { new WCDE_Admin_UI(); }