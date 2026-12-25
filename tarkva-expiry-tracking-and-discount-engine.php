<?php
/**
 * Plugin Name: Tarkva - Expiry Tracking and Discount Engine
 * Description: Track batch/expiry dates natively and apply automatic clearance pricing as products approach their best-before or use-by date. Admin UI, front-end notices, and product-feed support.
 * Version: 1.9.3
 * Author: Tarkva
 * Author URI: https://tarkva.com
 * Text Domain: tarkva-expiry-tracking-and-discount-engine
 * Requires Plugins: woocommerce
 * Requires at least: 6.5
 * Requires PHP: 8.0
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

// Authoritative version string the Pro add-on checks against (see WCDEA_REQUIRES_WCDE_VERSION in
// tarkva-expiry-tracking-and-discount-engine-pro.php). Keep this in sync with the Version: header above —
// they're two separate strings WordPress has no way to keep matched for you.
define( 'WCDE_VERSION', '1.9.3' );

/**
 * Allowed HTML for a translated string that legitimately carries its own markup (an admin notice, a
 * button, a table row) — narrower than wp_kses_post()'s default allowlist, scoped to exactly the
 * tags/attributes this plugin's own notices use, so a malformed or malicious translation can never
 * inject anything beyond that fixed set.
 *
 * Returns the allowlist array rather than wrapping wp_kses() itself: escaping has to happen at the
 * point of output, via a call WordPress's own output-escaping static analysis recognises by name.
 * A custom wrapper hides that from the analyser even when the escaping is genuinely equivalent.
 * Apply at the fully-substituted string (after sprintf()), never to the raw __() call, so
 * placeholders are already real values by the time kses runs.
 */
function wcde_notice_allowed_html() {
	return array(
		'div'    => array( 'class' => true, 'style' => true ),
		'p'      => array( 'class' => true, 'style' => true ),
		'br'     => array(),
		'strong' => array(),
		'a'      => array( 'href' => true, 'class' => true, 'target' => true, 'rel' => true ),
		'tr'     => array( 'style' => true ),
		'td'     => array( 'colspan' => true, 'style' => true ),
		// Covers the PRO badge's own markup, embedded via a placeholder in several of these notices.
		// 'title' carries the badge's "licensed but add-on not installed" explanation — drop it and
		// that hover text disappears wherever a badge is rendered inside a notice.
		'span'   => array( 'class' => true, 'style' => true, 'title' => true ),
	);
}

/**
 * Allowed HTML for the short inline fragments this plugin's admin UI builds itself — a
 * tooltip-wrapped field label (WCDE_Admin_UI::heading()) and the PRO badge (WCDE_Pro's badge()).
 * Deliberately tiny: these fragments are a fixed shape, so anything outside this set would be a
 * bug rather than something to permit. Same output-site rule as wcde_notice_allowed_html() above.
 */
function wcde_ui_allowed_html() {
	return array(
		'span'   => array( 'class' => true, 'title' => true, 'style' => true ),
		'strong' => array(),
		'em'     => array(),
		'code'   => array(),
		'br'     => array(),
		'a'      => array( 'href' => true, 'class' => true, 'target' => true, 'rel' => true, 'style' => true ),
	);
}

/**
 * Allowed HTML for the admin tables and forms this plugin assembles as a string before printing —
 * a reporting table row, a settings row, an export button. Every dynamic value inside is already
 * escaped where it is substituted; this allowlist is the second layer applied at the echo itself.
 *
 * Keep an element's attribute list complete when adding markup that uses it: kses silently drops an
 * attribute it doesn't recognise, which shows up as a subtly broken layout rather than an error.
 */
function wcde_table_allowed_html() {
	$cell = array( 'class' => true, 'style' => true, 'colspan' => true, 'rowspan' => true, 'scope' => true, 'title' => true );
	return array(
		'table'    => array( 'class' => true, 'style' => true ),
		'thead'    => array( 'class' => true, 'style' => true ),
		'tbody'    => array( 'class' => true, 'style' => true ),
		'tfoot'    => array( 'class' => true, 'style' => true ),
		'tr'       => array( 'class' => true, 'style' => true ),
		'th'       => $cell,
		'td'       => $cell,
		'div'      => array( 'class' => true, 'style' => true, 'id' => true ),
		'p'        => array( 'class' => true, 'style' => true ),
		'h3'       => array( 'class' => true, 'style' => true ),
		'h4'       => array( 'class' => true, 'style' => true ),
		'hr'       => array( 'class' => true, 'style' => true ),
		'br'       => array(),
		'small'    => array( 'class' => true, 'style' => true ),
		'strong'   => array( 'class' => true, 'style' => true ),
		'em'       => array( 'class' => true, 'style' => true ),
		'code'     => array( 'class' => true, 'style' => true ),
		'span'     => array( 'class' => true, 'style' => true, 'title' => true, 'id' => true ),
		'label'    => array( 'class' => true, 'style' => true, 'for' => true ),
		'a'        => array( 'href' => true, 'class' => true, 'style' => true, 'target' => true, 'rel' => true, 'title' => true, 'id' => true ),
		'ul'       => array( 'class' => true, 'style' => true ),
		'li'       => array( 'class' => true, 'style' => true ),
		'button'   => array( 'class' => true, 'style' => true, 'type' => true, 'name' => true, 'value' => true, 'disabled' => true, 'id' => true, 'data-loop' => true ),
		'select'   => array( 'class' => true, 'style' => true, 'name' => true, 'id' => true, 'disabled' => true ),
		'option'   => array( 'value' => true, 'selected' => true ),
		'textarea' => array( 'class' => true, 'style' => true, 'name' => true, 'rows' => true, 'cols' => true, 'id' => true, 'disabled' => true, 'placeholder' => true ),
		'input'    => array(
			'type'         => true, 'class'    => true, 'style'       => true, 'name'        => true,
			'value'        => true, 'id'       => true, 'placeholder' => true, 'min'         => true,
			'max'          => true, 'step'     => true, 'checked'     => true, 'disabled'    => true,
			'readonly'     => true, 'title'    => true, 'autocomplete' => true,
			'data-series'  => true, 'data-format' => true, 'data-label' => true, 'data-loop' => true,
		),
	);
}

// No load_plugin_textdomain() call and no Domain Path header: WordPress has loaded translations
// for directory-hosted plugins automatically since 4.6, and this plugin bundles no .mo files of its
// own, so a Domain Path would point at an empty folder -- which does not survive being zipped, and
// would therefore name a directory absent from the released package.

// "Settings" link on this plugin's own row in Plugins -> Installed Plugins, next to
// Activate/Deactivate — the standard WordPress convention for reaching a plugin's admin page.
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function ( $links ) {
	$url = admin_url( 'edit.php?post_type=product&page=wcde' );
	array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . __( 'Settings', 'tarkva-expiry-tracking-and-discount-engine' ) . '</a>' );
	return $links;
} );

// `Requires Plugins: woocommerce` (below) only blocks *activating* this plugin without
// WooCommerce — it doesn't stop WooCommerce being deactivated later while this plugin stays
// active. The automatic (cron) and admin-triggered code paths already guard themselves against
// that so nothing fatals; this notice just tells the site owner why the plugin has gone quiet.
add_action( 'admin_notices', function () {
	if ( ! class_exists( 'WooCommerce' ) ) {
		echo '<div class="notice notice-error"><p><strong>Expiry Tracking and Discount Engine</strong> ' . esc_html__( 'requires WooCommerce to be installed and active. Pricing and automation are paused until it is.', 'tarkva-expiry-tracking-and-discount-engine' ) . '</p></div>';
	}
} );

// HPOS (custom order tables) compatibility: this plugin never queries WooCommerce's order tables
// directly — the only raw SQL against order-related data (WCDE_Engine::units_sold(),
// WCDE_Backup::net_sold_since()) reads wc_order_product_lookup, WooCommerce's own analytics lookup
// table, which is unaffected by HPOS either way.
add_action( 'before_woocommerce_init', function () {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	}
} );

// Shared cron recurrences for both the automatic-reconcile schedule below and the Pro add-on's
// report email cadence — registered once, here, rather than by whichever feature happens to need
// them first. Guarded with isset() so an existing 'weekly' definition (WordPress/WooCommerce core
// sometimes already provide one) is never clobbered. The list can be asked for before 'init', when
// translations must not load yet, so the names are translated only from 'init' on.
add_filter( 'cron_schedules', function ( $schedules ) {
	$ready = did_action( 'init' ) > 0;
	if ( ! isset( $schedules['weekly'] ) )      { $schedules['weekly']      = array( 'interval' => 7 * DAY_IN_SECONDS,  'display' => $ready ? __( 'Weekly', 'tarkva-expiry-tracking-and-discount-engine' ) : 'Weekly' ); }
	if ( ! isset( $schedules['semimonthly'] ) ) { $schedules['semimonthly'] = array( 'interval' => 15 * DAY_IN_SECONDS, 'display' => $ready ? __( 'Semi-monthly (every 15 days)', 'tarkva-expiry-tracking-and-discount-engine' ) : 'Semi-monthly (every 15 days)' ); }
	if ( ! isset( $schedules['monthly'] ) )     { $schedules['monthly']     = array( 'interval' => 30 * DAY_IN_SECONDS, 'display' => $ready ? __( 'Monthly (every 30 days)', 'tarkva-expiry-tracking-and-discount-engine' ) : 'Monthly (every 30 days)' ); }
	return $schedules;
} );

require_once __DIR__ . '/wcde-dates.php';
require_once __DIR__ . '/wcde-bulk-cache.php';
require_once __DIR__ . '/wcde-cache.php';
require_once __DIR__ . '/wcde-pro.php';
require_once __DIR__ . '/wcde-admin.php';
require_once __DIR__ . '/wcde-backup.php';
require_once __DIR__ . '/wcde-batch-store.php';
require_once __DIR__ . '/wcde-batch-csv.php';
require_once __DIR__ . '/wcde-batch-source.php';
require_once __DIR__ . '/wcde-stock-filter.php';
require_once __DIR__ . '/wcde-stock-status.php';
require_once __DIR__ . '/wcde-expiry-type.php';
require_once __DIR__ . '/wcde-expiry-display.php';
require_once __DIR__ . '/wcde-batch-admin.php';
require_once __DIR__ . '/wcde-batch-orders.php';
require_once __DIR__ . '/wcde-sales-log.php';
require_once __DIR__ . '/wcde-reports-basic.php';
require_once __DIR__ . '/wcde-reports-history.php';
// Optional reporting speed layer -- see that file's own class docblock for the full isolation/
// reversal/staleness story. Loaded after wcde-reports-history.php, which it reads from and writes
// into, but nothing outside reporting ever loads or reads this file's classes.
require_once __DIR__ . '/wcde-reports-rollup.php';
require_once __DIR__ . '/wcde-reports-chart.php';
require_once __DIR__ . '/wcde-email-summary.php';
require_once __DIR__ . '/wcde-review-request.php';

class WCDE_Engine {

	const OPTION = 'wcde_settings';

	/**
	 * Per-request cache of units_sold() results, keyed by "product_id:window" (the window is part
	 * of the key so a differently-windowed call for the same product can never reuse the wrong
	 * number). Populated one product at a time by units_sold() itself, or all at once by
	 * warm_units_sold() for a bulk pass. Nothing in this plugin writes to wc_order_product_lookup
	 * directly — WooCommerce updates it asynchronously — so unlike the batches cache, this one
	 * needs no write-side invalidation.
	 */
	private static $sold_cache = array();

	public static function defaults() {
		return array(
			'window'             => 180,
			'min_qty'            => 1,
			'bb_grace'           => 14,
			'ub_grace'           => -3,
			'tiers_ub'           => array( 7 => 30, 30 => 10 ),
			'tiers_bb'           => array( 7 => 30, 30 => 10 ),
			'velocity_enabled'   => 1,   // read by the Pro add-on's velocity module; no effect in free
			// All 'velocity_*' keys below are read only by the Pro add-on's velocity module (no
			// effect in free) — stored here regardless of license state so configuration survives a
			// lapsed-then-renewed license, matching velocity_enabled/cart_split_enabled's own pattern.
			'velocity_mode'             => 'days', // 'days' (shift discount timing) | 'percent' (adjust discount %)
			'velocity_max_days_earlier' => 21,
			'velocity_max_days_later'   => 14,
			'velocity_skip_buffer_days' => 14,
			'velocity_max_pct_increase' => 15,
			'velocity_max_pct_decrease' => 10,
			'velocity_floor_pct'        => 0,       // 0 = no minimum (inert default)
			'velocity_ceiling_pct'      => 0,       // 0 = no maximum (inert default)
			'notice_bb'          => __( 'Discounted due to best-before date approaching', 'tarkva-expiry-tracking-and-discount-engine' ),
			'notice_ub'          => __( 'Discounted due to use-by date approaching', 'tarkva-expiry-tracking-and-discount-engine' ),
			'notice_bb_color'    => '#b32d2e', // the notice TEXT color
			'notice_ub_color'    => '#b32d2e',
			// Optional solid background behind the notice. Off by default so a notice is plain
			// coloured text; the colour picker alone cannot express "no background" (a colour input
			// always submits some hex), which is why each one carries its own enable flag.
			//
			// The background default is a LIGHT TINT, never the same value as the text colour above.
			// Defaulting both to the same hex renders the notice invisible the moment a merchant
			// ticks the box -- the markup is correct and the text is simply the same colour as the
			// box behind it, which looks like the feature is broken rather than badly configured.
			'notice_bb_bg_enabled' => 0,
			'notice_bb_bg_color'   => '#f8d7da',
			'notice_ub_bg_enabled' => 0,
			'notice_ub_bg_color'   => '#f8d7da',
			'notice_show_qty'    => 0,
			'notice_bb_days'     => 0, // "show notice within N days" -- best-before and use-by controlled separately
			'notice_ub_days'     => 0,
			/* translators: %d: number of discounted units */
			'qty_label'          => __( 'Discounted quantity: %d', 'tarkva-expiry-tracking-and-discount-engine' ),
			'qty_newline'        => 0,
			'notice_general'     => '',
			'notice_general_color' => '#b32d2e', // Pro; shared by the product-page and cart-page fallback notice
			'notice_general_bg_enabled' => 0, // Pro
			'notice_general_bg_color'   => '#f8d7da', // Pro
			'general_multibatch' => 1,
			'notice_position'    => 'before_cart_form',
			'notice_selector'    => '',
			'notice_sel_pos'     => 'after',
			'cart_notice'        => '',
			'cart_notice_color'  => '#b32d2e', // Pro
			'cart_notice_bg_enabled' => 0, // Pro
			'cart_notice_bg_color'   => '#f8d7da', // Pro
			// Pro; live product-page countdown to the sellable deadline. Days+hours (no minutes --
			// the threshold is a coarse "start showing around now" gate, not a precision setting;
			// the countdown display itself still ticks down to the minute once shown).
			'discount_timer_enabled'  => 0,
			'discount_timer_days'     => 3,
			'discount_timer_hours'    => 0,
			'discount_timer_position' => 'before_cart_form', // same vocabulary as notice_position
			'discount_timer_color'    => '#b32d2e',
			'manual_sales_mode'  => 'protect', // 'protect' | 'override' | 'override_if_cheaper'
			// Pro-gated; stored regardless of license state so it survives a lapsed-then-renewed
			// license, same pattern as velocity_enabled/cart_split_enabled above.
			'instant_reconcile_enabled' => 1, // recompute price the instant stock changes; off = wait for the scheduled run
			'cache_clear_enabled' => 0, // Pro; best-effort page-cache clearing on a live price change, off by default
			'cache_clear_categories' => 0, // Pro; sub-option of cache_clear_enabled -- also clear category pages listing the product
			'cloudflare_enabled'    => 0,  // Pro; sub-option of cache_clear_enabled -- also purge Cloudflare for the same URLs
			'cloudflare_api_token'  => '', // never echoed back into the admin page once saved -- see wcde-admin.php's save_engine()
			'cloudflare_zone_id'    => '',
			'profit_cost_source' => 'auto', // Pro; 'auto' (ATUM, then WooCommerce native) | 'atum' | 'wc_native' -- see wcdea-reports.php's product_cost()
			'profit_cost_includes_vat' => 0, // Pro; whether the stored cost value is VAT-inclusive -- see wcdea-reports.php's product_cost()
			'excluded_products'  => array(),  // product/variation IDs the engine skips entirely
			'excluded_categories' => array(), // product_cat term IDs the engine skips entirely
			'cart_split_enabled' => 1,   // read by the Pro add-on's cart-split module; no effect in free
		);
	}
	public function settings() {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		// Back-compat: a site saved before manual sales became a 3-way choice only has the old
		// boolean 'protect_manual' on file -- translate it once so existing configuration carries
		// over exactly instead of silently resetting to the new default.
		if ( ! isset( $s['manual_sales_mode'] ) && isset( $s['protect_manual'] ) ) {
			$s['manual_sales_mode'] = empty( $s['protect_manual'] ) ? 'override' : 'protect';
		}
		// Back-compat: a site saved before best-before/use-by got their own separate "show notice
		// within" windows only has the old shared 'notice_days' on file -- copy it into BOTH new
		// keys once so an existing site's notices keep appearing on exactly the same schedule they
		// always did, for both types, until the merchant deliberately changes one of them.
		if ( ! isset( $s['notice_bb_days'] ) && ! isset( $s['notice_ub_days'] ) && isset( $s['notice_days'] ) ) {
			$s['notice_bb_days'] = $s['notice_days'];
			$s['notice_ub_days'] = $s['notice_days'];
		}
		return wp_parse_args( $s, self::defaults() );
	}

	private function tier_pct( $kind, $eff_days, $s ) {
		$t = ( 'use_by' === $kind ) ? $s['tiers_ub'] : $s['tiers_bb'];
		// Ascending by threshold, so the FIRST match is always the tightest (closest-to-deadline)
		// tier that still applies -- the whole tier table is evaluated, however many rows it has.
		ksort( $t );
		foreach ( $t as $thr => $pct ) {
			if ( $eff_days <= $thr ) { return (int) $pct; }
		}
		return 0;
	}
	// Authoritative BB/UB classification. PUBLIC so the front-end notice uses the SAME logic as pricing.
	public function get_expiry_type( $pid ) {
		return WCDE_Expiry_Type::get( $pid );
	}

	// Public: number of batches with positive stock (for "price split possible" checks).
	public function live_batch_count( $pid ) {
		return WCDE_Batch_Store::live_batch_count( $pid );
	}

	// Sellable-deadline grace offset (days) for an expiry type. Shared so every module that needs
	// bb_grace/ub_grace reads it the same way, rather than re-branching on $type independently.
	public function grace_for( $type ) {
		if ( 'best_before' !== $type && 'use_by' !== $type ) { return 0; }
		$s = $this->settings();
		return ( 'best_before' === $type ) ? (int) $s['bb_grace'] : (int) $s['ub_grace'];
	}

	/** Shared by apply_reconcile() and the Pro add-on's instant-recompute module so the three-way manual-sales choice
	 *  ('protect' | 'override' | 'override_if_cheaper') behaves identically on both the
	 *  scheduled/bulk path and the instant, stock-change-triggered path. */
	/** PUBLIC so the Pro add-on's instant-recompute path applies the identical manual-sale policy
	 *  this plugin's own scheduled sweep does, rather than keeping a second copy that could drift. */
	public function should_take_over_manual_sale( $s, $want_pct, $want_sale, $cur_sale ) {
		if ( $want_pct <= 0 ) { return false; }
		switch ( $s['manual_sales_mode'] ?? 'protect' ) {
			case 'override':             return true;
			case 'override_if_cheaper':  return (float) $want_sale < (float) $cur_sale;
			default:                     return false; // 'protect'
		}
	}

	public function is_manual_sale( $pid, $cur_sale, $managed ) {
		if ( '' === $cur_sale || null === $cur_sale ) { return false; }
		if ( ! $managed ) { return true; }
		$engine_price = get_post_meta( $pid, '_wcde_managed_price', true );
		return '' !== $engine_price && (float) $cur_sale !== (float) $engine_price;
	}

	public static function backfill_managed_prices() {
		if ( get_option( 'wcde_managed_price_backfilled' ) ) { return; }
		global $wpdb;
		$limit = 2000;
		$ids   = $wpdb->get_col( $wpdb->prepare(
			"SELECT m.post_id FROM {$wpdb->postmeta} m
			 LEFT JOIN {$wpdb->postmeta} p ON p.post_id = m.post_id AND p.meta_key = %s
			 WHERE m.meta_key = %s AND m.meta_value = %s AND p.post_id IS NULL
			 LIMIT %d",
			'_wcde_managed_price', '_wcde_managed', 'yes', $limit
		) );
		foreach ( $ids as $pid ) {
			update_post_meta( (int) $pid, '_wcde_managed_price', (string) get_post_meta( (int) $pid, '_sale_price', true ) );
		}
		if ( count( $ids ) < $limit ) { update_option( 'wcde_managed_price_backfilled', 1, false ); }
	}

	public function release_managed( $pid ) {
		delete_post_meta( $pid, '_wcde_managed' );
		delete_post_meta( $pid, '_wcde_managed_price' );
		delete_post_meta( $pid, '_wcde_cap' );
		delete_post_meta( $pid, '_wcde_plan' );
	}

	/** Whether the owner has excluded this product (or its parent, for a variation, or its
	 *  category) from discount-engine management entirely — checked once, here, so every caller
	 *  (compute_plan and therefore build_plan_rows/apply_reconcile) respects it. */
	public function is_excluded( $pid, $s = null ) {
		$s = $s ?? $this->settings();
		$excluded_products   = (array) ( $s['excluded_products'] ?? array() );
		$excluded_categories = (array) ( $s['excluded_categories'] ?? array() );
		if ( ! $excluded_products && ! $excluded_categories ) { return false; }

		$pid = (int) $pid;
		$parent_id = (int) get_post_field( 'post_parent', $pid ) ?: $pid; // variation -> parent, for category/parent-level exclusion

		if ( in_array( $pid, $excluded_products, true ) || in_array( $parent_id, $excluded_products, true ) ) { return true; }
		if ( $excluded_categories ) {
			$cat_ids = wp_get_post_terms( $parent_id, 'product_cat', array( 'fields' => 'ids' ) );
			if ( is_array( $cat_ids ) && array_intersect( $cat_ids, $excluded_categories ) ) { return true; }
		}
		return false;
	}

	/**
	 * Human-readable reason a product does or doesn't currently have a qualifying discount — shown
	 * in the Actions tab's "Pending changes" table so an admin can tell AT A GLANCE why something
	 * is about to change, not just THAT it is. Every discount this engine can compute today is
	 * expiry-driven, so that's the only reason text below — wrapped in 'wcde_change_reason' so a
	 * future discount-rule type beyond expiry/batches (see the wcde_managed_discount_groups
	 * extension point on the Dashboard) can supply its own text without editing this method.
	 */
	public function change_reason( $pid, $plan, $s = null ) {
		$s = $s ?? $this->settings();
		if ( $this->is_excluded( $pid, $s ) ) {
			$reason = __( 'Excluded from discount management', 'tarkva-expiry-tracking-and-discount-engine' );
		} elseif ( $plan && $plan['pct'] > 0 ) {
			/* translators: %d: days remaining until the sellable deadline */
			$reason = sprintf( __( 'Expiry-driven discount (%d day(s) to sellable deadline)', 'tarkva-expiry-tracking-and-discount-engine' ), (int) $plan['days_to_date'] );
		} elseif ( $plan && 0 === $plan['pct'] ) {
			$reason = __( 'Outside all expiry discount tiers (too many days left)', 'tarkva-expiry-tracking-and-discount-engine' );
		} else {
			$product = wc_get_product( $pid );
			if ( ! $product || ! $product->is_in_stock() ) { $reason = __( 'Out of stock', 'tarkva-expiry-tracking-and-discount-engine' ); }
			elseif ( ! $this->get_expiry_type( $pid ) ) { $reason = __( 'No expiry type configured', 'tarkva-expiry-tracking-and-discount-engine' ); }
			else { $reason = __( 'No qualifying batch (sold out or past sellable window)', 'tarkva-expiry-tracking-and-discount-engine' ); }
		}
		return apply_filters( 'wcde_change_reason', $reason, $pid, $plan, $s );
	}

	/**
	 * Short, HOVER-ONLY detail for the Actions tab: when Pro's Stock & Velocity feature has actually
	 * shifted the tier-lookup day, explains by how much and what the resulting effective day was.
	 * Deliberately NOT folded into change_reason()'s own return value — too long for a dense
	 * list-table column meant to be read at a glance (see change_reason()'s own docblock). Returns
	 * null when there's nothing to add (offset is 0 -- Velocity off, or in 'percent' mode, which
	 * doesn't shift the day at all).
	 */
	public function velocity_note( $plan ) {
		if ( ! $plan || empty( $plan['offset'] ) ) { return null; }
		return sprintf(
			/* translators: 1: "earlier" or "later", 2: number of days shifted, 3: effective day the tier matched at, 4: original day count shown in the table */
			__( 'Sales velocity shifted the discount tier %1$s by %2$d day(s) -- tier matched at %3$d effective day(s), not the %4$d shown at left.', 'tarkva-expiry-tracking-and-discount-engine' ),
			$plan['offset'] > 0 ? __( 'earlier', 'tarkva-expiry-tracking-and-discount-engine' ) : __( 'later', 'tarkva-expiry-tracking-and-discount-engine' ), abs( (int) $plan['offset'] ), (int) $plan['eff'], (int) $plan['days_to_date']
		);
	}

	public function compute_plan( $pid ) {
		$s = $this->settings();
		if ( $this->is_excluded( $pid, $s ) ) { return null; }
		$product = wc_get_product( $pid );
		if ( ! $product || ! $product->is_in_stock() ) { return null; }
		$regular = (float) $product->get_regular_price();
		if ( $regular <= 0 ) { return null; }

		$kind = $this->get_expiry_type( $pid );
		if ( ! $kind ) { return null; }

		$grace = $this->grace_for( $kind );
		$front = WCDE_Batch_Store::front_batch( $pid, $grace );
		if ( ! $front ) { return null; }

		// Days until the SELLABLE deadline (printed date + grace), not the printed date.
		// best_before grace is +14 (sellable past date); use_by grace is -3 (pulled early).
		$days_to_date = WCDE_Dates::days_until( $front['date'], $grace );
		$sold   = $this->units_sold( $pid, $s['window'] );
		// EXTENSION POINT (Pro): stock & velocity urgency offset. Positive = discount earlier,
		// negative = later. With no listener (free install), the offset is always 0.
		$offset = (int) apply_filters( 'wcde_urgency_offset', 0, $front['qty'], $days_to_date, $sold, $s, $pid );
		$eff    = $days_to_date - $offset;
		// Surplus ratio (for visibility): how many times more stock than expected sales before the date.
		$expected = ( $sold / max( 1, $s['window'] ) ) * max( 0, $days_to_date );
		$ratio    = $expected > 0 ? round( $front['qty'] / $expected, 1 ) : ( $front['qty'] > 0 ? 999 : 0 );
		$pct    = $this->tier_pct( $kind, $eff, $s );
		// EXTENSION POINT (Pro): stock & velocity PERCENT adjustment — the alternative to the day-shift
		// offset above. Mutually exclusive in practice: Pro's own settings decide which single filter,
		// if either, is actually hooked. Positive = bigger discount, negative = smaller. 0 in free.
		$pct_adjust = (int) apply_filters( 'wcde_urgency_pct_adjust', 0, $front['qty'], $days_to_date, $sold, $s, $pid, $pct );
		if ( 0 !== $pct_adjust ) { $pct = max( 0, min( 100, $pct + $pct_adjust ) ); }
		// Merchant-configured bounds on the FINAL combined percentage (0 = inert). Floor guards
		// against the percent-adjustment's "reduce for fast movers" side shrinking the discount to
		// something unnoticeable; ceiling caps the "increase for slow movers" side. Ceiling applied
		// last, so if both are set and conflict, ceiling wins.
		$floor = (int) ( $s['velocity_floor_pct'] ?? 0 );
		if ( $floor > 0 && $pct > 0 ) { $pct = max( $pct, $floor ); }
		$ceiling = (int) ( $s['velocity_ceiling_pct'] ?? 0 );
		if ( $ceiling > 0 && $pct > 0 ) { $pct = min( $pct, $ceiling ); }
		$sale   = $pct > 0 ? round( $regular * ( 1 - $pct / 100 ), 2 ) : 0.0;

		return compact( 'pid', 'kind', 'regular', 'sold', 'offset', 'eff', 'pct', 'sale', 'ratio' )
			+ array( 'front_date' => $front['date'], 'front_qty' => $front['qty'], 'days_to_date' => $days_to_date );
	}

	public function build_plan_rows( $cat = '', $limit = 2000 ) {
		$rows = array();
		$ids  = $this->batch_product_ids( $cat, $limit );
		$this->warm_for_bulk( $ids );
		foreach ( $ids as $pid ) {
			$plan = $this->compute_plan( $pid );
			if ( ! $plan || $plan['pct'] <= 0 ) { continue; }
			$rows[] = $plan + array( 'name' => html_entity_decode( wp_strip_all_tags( get_the_title( $pid ) ), ENT_QUOTES, 'UTF-8' ) );
		}
		usort( $rows, function ( $a, $b ) { return $a['eff'] - $b['eff']; } );
		return $rows;
	}

	public function apply_reconcile( $cat = '', $limit = 2000, $live = false ) {
		$s = $this->settings();
		$changes = array(); $manual = 0;
		$ids = $this->batch_product_ids( $cat, $limit );
		$this->warm_for_bulk( $ids );
		foreach ( $ids as $pid ) {
			$product = wc_get_product( $pid );
			if ( ! $product ) { continue; }

			$managed  = ( 'yes' === get_post_meta( $pid, '_wcde_managed', true ) );
			$cur_sale = $product->get_sale_price();
			$has_manual_sale = $this->is_manual_sale( $pid, $cur_sale, $managed );

			$plan     = $this->compute_plan( $pid );
			$want_pct = $plan ? $plan['pct'] : 0;
			$want_sale= $plan ? $plan['sale'] : 0.0;

			if ( $has_manual_sale ) {
				if ( $this->should_take_over_manual_sale( $s, $want_pct, $want_sale, $cur_sale ) ) { $action = 'set'; }
				else {
					$manual++;
					if ( $live && $managed ) { $this->release_managed( $pid ); }
					continue;
				}
			} else {
				$action = '';
				if ( $want_pct > 0 ) {
					if ( ! $managed || (float) $cur_sale !== (float) $want_sale ) { $action = $managed ? 'update' : 'set'; }
				} elseif ( $managed ) { $action = 'clear'; }
			}
			if ( ! $action ) { continue; }

			$changes[] = array(
				'ID' => $pid, 'name' => html_entity_decode( wp_strip_all_tags( $product->get_name() ), ENT_QUOTES, 'UTF-8' ),
				'pct' => $want_pct, 'regular' => $plan ? $plan['regular'] : null,
				'sale' => $want_pct > 0 ? $want_sale : null, 'action' => $action,
				'reason' => $this->change_reason( $pid, $plan, $s ),
				'reason_note' => $this->velocity_note( $plan ),
			);

			if ( $live ) {
				if ( 'clear' === $action ) {
					$product->set_sale_price( '' ); $product->save();
					delete_post_meta( $pid, '_wcde_managed' );
					delete_post_meta( $pid, '_wcde_managed_price' );
					delete_post_meta( $pid, '_wcde_cap' );
					delete_post_meta( $pid, '_wcde_plan' );
				} else {
					$product->set_sale_price( (string) $want_sale ); $product->save();
					update_post_meta( $pid, '_wcde_managed', 'yes' );
					update_post_meta( $pid, '_wcde_managed_price', (string) $want_sale );
					update_post_meta( $pid, '_wcde_cap', (int) $plan['front_qty'] );
					update_post_meta( $pid, '_wcde_plan', wp_json_encode( array(
						'pct' => $want_pct, 'front_date' => $plan['front_date'], 'eff' => $plan['eff'], 'front_qty' => $plan['front_qty'],
						'days_to_date' => $plan['days_to_date'], 'kind' => $plan['kind'], 'ts' => current_time( 'mysql' ),
					) ) );
				}
				wc_delete_product_transients( $pid );
				// EXTENSION POINT (Pro): best-effort page-cache clearing for this product.
				do_action( 'wcde_product_price_changed', $pid );
			}
		}
		return array( 'changes' => $changes, 'manual' => $manual, 'live' => $live );
	}

	public function clear_all_managed( $live = false ) {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key=%s AND meta_value='yes'", '_wcde_managed' ) );
		if ( $live ) {
			foreach ( $ids as $pid ) {
				$p = wc_get_product( $pid );
				if ( $p ) { $p->set_sale_price( '' ); $p->save(); wc_delete_product_transients( $pid ); do_action( 'wcde_product_price_changed', $pid ); }
				delete_post_meta( $pid, '_wcde_managed' );
				delete_post_meta( $pid, '_wcde_managed_price' );
				delete_post_meta( $pid, '_wcde_cap' );
				delete_post_meta( $pid, '_wcde_plan' );
			}
		}
		return count( $ids );
	}


	private function batch_product_ids( $cat, $limit ) {
		return WCDE_Batch_Source::native_product_ids( $cat, $limit );
	}

	/**
	 * Prime everything a full-catalog pricing pass needs before its loop, so every existing
	 * per-product call inside that loop (wc_get_product(), get_post_meta(), get_batches(),
	 * units_sold()) becomes a cache hit instead of its own database round trip. Shared by
	 * build_plan_rows() and apply_reconcile(), which both need this exact combination.
	 * the Pro add-on's single-product instant path never calls this, so it's
	 * completely unaffected — it always takes the original, uncached, per-product query path.
	 */
	private function warm_for_bulk( array $ids ) {
		if ( ! $ids ) { return; }
		_prime_post_caches( array_map( 'intval', $ids ), false, true ); // WordPress core: primes the post + postmeta cache
		WCDE_Batch_Store::warm_batches( $ids );
		$s = $this->settings();
		self::warm_units_sold( $ids, $s['window'] );
	}

	// Public so the `wp wcde verify_cache` self-check can compare it against the warmed cache path.
	public function units_sold( $pid, $window ) {
		$key = $pid . ':' . $window;
		if ( isset( self::$sold_cache[ $key ] ) ) {
			return self::$sold_cache[ $key ];
		}
		global $wpdb;
		$sold = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE(SUM(product_qty),0) FROM {$wpdb->prefix}wc_order_product_lookup
			 WHERE product_id=%d AND date_created >= DATE_SUB(NOW(), INTERVAL %d DAY)",
			$pid, $window ) );
		self::$sold_cache[ $key ] = $sold;
		return $sold;
	}

	/**
	 * Bulk-fetch sales totals for many products at once (chunked so no single query is unbounded),
	 * warming the cache so subsequent units_sold() calls for these IDs, at this $window, cost
	 * nothing. Every requested ID gets a cache entry even when it has zero matching sales — see
	 * WCDE_Bulk_Cache::fill() for why that matters.
	 */
	public static function warm_units_sold( array $product_ids, $window ) {
		$ids = array_values( array_unique( array_map( 'intval', $product_ids ) ) );
		if ( ! $ids ) { return; }

		global $wpdb;
		$window  = (int) $window;
		$grouped = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$in   = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in is a generated list of %d placeholders, one per ID; the IDs themselves are bound below.
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT product_id, COALESCE(SUM(product_qty),0) AS sold FROM {$wpdb->prefix}wc_order_product_lookup
				 WHERE product_id IN ({$in}) AND date_created >= DATE_SUB(NOW(), INTERVAL %d DAY)
				 GROUP BY product_id",
				array_merge( $chunk, array( $window ) )
			), ARRAY_A );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			foreach ( (array) $rows as $r ) {
				$grouped[ (int) $r['product_id'] ] = (int) $r['sold'];
			}
		}

		// Keys here must match units_sold()'s own "pid:window" scheme.
		$keyed_ids = array();
		$keyed_grouped = array();
		foreach ( $ids as $pid ) {
			$keyed_ids[] = $pid . ':' . $window;
			if ( isset( $grouped[ $pid ] ) ) { $keyed_grouped[ $pid . ':' . $window ] = $grouped[ $pid ]; }
		}
		WCDE_Bulk_Cache::fill( self::$sold_cache, $keyed_ids, $keyed_grouped, 0 );
	}

	/** Drop the entire sold-units cache. Used by the `wp wcde verify_cache` self-check. */
	public static function clear_sold_cache() {
		self::$sold_cache = array();
	}
}

/* ==== FRONT-END: basic discount notice (advanced notices live in the Pro add-on) ==== */
class WCDE_Frontend {
	private $engine;

	/**
	 * Shared "colored box behind the text" style for every discount notice, product-page or cart --
	 * a merchant-configurable background instead of the plugin's own hardcoded red, reused by the
	 * Pro add-on's general/cart notices so every notice looks consistent regardless of which plugin
	 * built it.
	 *
	 * $color is the TEXT colour, always applied. $bg is an OPTIONAL solid background; passing ''
	 * (the default) leaves the notice as plain coloured text on the page's own background.
	 *
	 * Every property emitted here is on WordPress's allowed-CSS list, so the whole style survives
	 * the wp_kses() call this markup is printed through. `display:inline-block` is the exception --
	 * kses strips it -- so a background-backed notice gets that from the .wcde-notice class in
	 * frontend_css() instead, without which the coloured box would stretch its full container width.
	 *
	 * Second argument is optional so an older paid add-on that calls this with one argument keeps
	 * working, simply without a background, rather than fataling on a version mismatch.
	 */
	public static function notice_style( $color, $bg = '' ) {
		$css = 'color:' . esc_attr( $color ) . ';font-weight:600;margin:4px 0 10px;';
		if ( '' !== $bg ) {
			$css .= 'background:' . esc_attr( $bg ) . ';padding:4px 10px;border-radius:4px;';
		}
		return $css;
	}

	/**
	 * The single rule notice_style() cannot carry inline, because wp_kses() strips `display`.
	 * Harmless when no notice uses a background: an inline-block div with margins lays out the
	 * same as a block one for this content.
	 */
	public function frontend_css() {
		wp_register_style( 'wcde-frontend', false, array(), WCDE_VERSION );
		wp_enqueue_style( 'wcde-frontend' );
		wp_add_inline_style( 'wcde-frontend', '.wcde-notice,.wcde-cart-notice{display:inline-block}' );
	}

	public function __construct( $engine ) {
		$this->engine = $engine;
		$s = $engine->settings();

		$pos = $s['notice_position'] ?? 'before_cart_form';
		$map = array(
			'before_cart_form' => array( 'woocommerce_before_add_to_cart_form', 6 ),
			'after_price'      => array( 'woocommerce_single_product_summary', 11 ),
			'after_title'      => array( 'woocommerce_single_product_summary', 6 ),
			'before_meta'      => array( 'woocommerce_single_product_summary', 39 ),
			'after_cart_form'  => array( 'woocommerce_after_add_to_cart_form', 10 ),
		);
		$hook = $map[ $pos ] ?? $map['before_cart_form'];
		add_action( $hook[0], array( $this, 'render_notice' ), $hook[1] );
		add_action( 'wp_enqueue_scripts', array( $this, 'frontend_css' ) );

		// Custom CSS-selector placement takes over from the default position render above (moved
		// here from the Pro add-on — this is plain positioning, not an automation/reporting feature,
		// so there's no reason it should require a license).
		if ( ! empty( $s['notice_selector'] ) ) {
			add_filter( 'wcde_notice_position_render', '__return_false' );
			add_action( 'wp_footer', array( $this, 'render_notice_custom_js' ) );
		}
	}

	/**
	 * Build the notice HTML for a product, or '' if none should show.
	 * PUBLIC so the Pro add-on's custom-placement module can reuse the exact same builder.
	 *
	 * Free behavior: managed products show the basic best-before/use-by notice text, gated by
	 * the "show notice within N days" setting (outside the window nothing is shown).
	 * EXTENSION POINT (Pro): the 'wcde_notice_html' filter lets the add-on append the discounted
	 * quantity, or substitute the general fallback notice outside the window.
	 */
	public function notice_html_for( $pid ) {
		$html = '';
		if ( 'yes' === get_post_meta( $pid, '_wcde_managed', true ) ) {
			$s = $this->engine->settings();

			// Authoritative BB/UB from the engine (same logic as pricing) -- resolved BEFORE the
			// days-left gate, since best-before and use-by each have their OWN "show notice within"
			// window, controlled separately (not one shared setting for both).
			$kind  = $this->engine->get_expiry_type( $pid );
			$limit = (int) ( 'use_by' === $kind ? ( $s['notice_ub_days'] ?? 0 ) : ( $s['notice_bb_days'] ?? 0 ) );

			// Days-left gate: only show the expiry notice within N days of the sellable deadline (0 = always).
			//
			// Derived from the plan's stored front_date (a DATE) against today, NOT from its stored
			// days_to_date (an INTEGER).
			//
			// _wcde_plan is only written when apply_reconcile() has an ACTION to take, and an action
			// only exists when the price actually changes. A managed product sitting inside the same
			// discount tier computes the same sale price on every run, so the plan is left untouched
			// and its days_to_date freezes at whatever it was the day the tier was entered. This is
			// NOT a function of how often the schedule runs -- a daily reconcile skips the write just
			// as reliably as a monthly one, because there is genuinely nothing to apply. Comparing the
			// merchant's "show within N days" window against that frozen integer therefore hid the
			// notice for a product that was really 1 day from its deadline but still reporting 8.
			//
			// The plan's own front_date is not enough either, for the same reason: if the front batch
			// sells out and the NEXT batch happens to fall in the same discount tier, the price does
			// not change, so the plan is not rewritten and its front_date keeps pointing at a batch
			// with no stock left. The day count is therefore taken from the LIVE front batch --
			// resolved exactly as compute_plan() and wcde-expiry-display.php resolve it, so the notice,
			// the printed date and the price can never disagree about which batch is current. The
			// stored front_date remains the fallback for the one case front_batch() cannot answer
			// (nothing sellable left at all), which preserves the previous behaviour there.
			$show = true;
			if ( $limit > 0 ) {
				$plan = json_decode( (string) get_post_meta( $pid, '_wcde_plan', true ), true );
				if ( is_array( $plan ) ) {
					$grace = $this->engine->grace_for( $kind );
					$front = WCDE_Batch_Store::front_batch( (int) $pid, $grace );
					$date  = $front ? $front['date'] : (string) ( $plan['front_date'] ?? '' );
					if ( '' !== $date && WCDE_Dates::days_until( $date, $grace ) > $limit ) { $show = false; }
				}
			}

			if ( $show ) {
				$text  = trim( (string) ( 'use_by' === $kind ? ( $s['notice_ub'] ?? '' ) : ( $s['notice_bb'] ?? '' ) ) );
				$color = 'use_by' === $kind ? ( $s['notice_ub_color'] ?? '#b32d2e' ) : ( $s['notice_bb_color'] ?? '#b32d2e' );
				if ( '' !== $text ) {
					$bg_on = 'use_by' === $kind ? ! empty( $s['notice_ub_bg_enabled'] ) : ! empty( $s['notice_bb_bg_enabled'] );
					$bg    = $bg_on ? ( 'use_by' === $kind ? ( $s['notice_ub_bg_color'] ?? '' ) : ( $s['notice_bb_bg_color'] ?? '' ) ) : '';
					$html  = '<div class="wcde-notice" style="' . self::notice_style( $color, $bg ) . '">' . esc_html( $text ) . '</div>';
				}
			}
		}
		return apply_filters( 'wcde_notice_html', $html, $pid );
	}

	public function render_notice() {
		// EXTENSION POINT (Pro): return false to take over notice placement entirely (e.g. custom
		// CSS-selector placement suppresses this default position render). Checked lazily at render
		// time — this plugin loads before the Pro add-on, so a constructor-time check would run
		// before the add-on's filter exists.
		if ( ! apply_filters( 'wcde_notice_position_render', true, $this->engine->settings() ) ) { return; }
		global $product;
		if ( ! $product instanceof WC_Product ) { return; }
		echo wp_kses( $this->notice_html_for( $product->get_id() ), wcde_notice_allowed_html() );
	}

	/** Custom-selector placement: inject the (fully filtered) notice next to the matched element. */
	public function render_notice_custom_js() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) { return; }
		global $product;
		if ( ! $product instanceof WC_Product ) { return; }

		$html = $this->notice_html_for( $product->get_id() ); // runs Pro's extend_notice() too, via the filter
		if ( '' === $html ) { return; }

		$s     = $this->engine->settings();
		$where = ( 'before' === ( $s['notice_sel_pos'] ?? 'after' ) ) ? 'beforebegin' : 'afterend';
		wp_register_script( 'wcde-notice-custom-placement', false, array(), WCDE_VERSION, true );
		wp_enqueue_script( 'wcde-notice-custom-placement' );
		wp_add_inline_script( 'wcde-notice-custom-placement', sprintf(
			'document.addEventListener("DOMContentLoaded",function(){var t=document.querySelector(%s);if(t){t.insertAdjacentHTML(%s,%s);}});',
			wp_json_encode( $s['notice_selector'] ), wp_json_encode( $where ), wp_json_encode( $html )
		) );
	}
}

/* ==== AUTOMATION: cron reconcile ==== */
class WCDE_Automation {
	private $engine;

	public function __construct( $engine ) {
		$this->engine = $engine;

		// Periodic full reconcile via WP-Cron. This is the only automatic recompute path the free
		// plugin itself runs — instant, per-product recompute on stock change is a Pro-only add-on
		// (WCDEA_Instant_Recompute in the Pro plugin), so this file contains no license check for it
		// at all: Pro's own file registers those hooks and is simply not loaded without a license.
		add_action( 'wcde_cron_reconcile', array( $this, 'run_cron' ) );
	}

	public function run_cron() {
		// WP-Cron fires this on its own schedule regardless of WooCommerce's current active state —
		// if WooCommerce was deactivated after this event was scheduled, apply_reconcile() would
		// fatal on the first wc_get_product() call. Bail gracefully instead.
		if ( ! class_exists( 'WooCommerce' ) ) { return; }
		$this->engine->apply_reconcile( '', 5000, true );
		WCDE_Batch_Store::log_expired_waste();
		update_option( 'wcde_last_cron', current_time( 'mysql' ) );
	}

	/* schedule management */
	public static function schedules() {
		return array(
			'twicedaily'  => __( 'Twice daily', 'tarkva-expiry-tracking-and-discount-engine' ),
			'daily'       => __( 'Daily', 'tarkva-expiry-tracking-and-discount-engine' ),
			'weekly'      => __( 'Weekly', 'tarkva-expiry-tracking-and-discount-engine' ),
			'semimonthly' => __( 'Semi-monthly (every 15 days)', 'tarkva-expiry-tracking-and-discount-engine' ),
			'monthly'     => __( 'Monthly (every 30 days)', 'tarkva-expiry-tracking-and-discount-engine' ),
			'none'        => __( 'No automatic schedule', 'tarkva-expiry-tracking-and-discount-engine' ),
		);
	}
	public static function set_schedule( $recurrence ) {
		wp_clear_scheduled_hook( 'wcde_cron_reconcile' );
		$valid = array_keys( self::schedules() );
		$recurrence = in_array( $recurrence, $valid, true ) ? $recurrence : 'daily';
		// 'none': leave the hook cleared above and don't reschedule — batch tracking, stock hiding,
		// and instant recompute (Pro) all keep working regardless; only the periodic full sweep stops.
		if ( 'none' !== $recurrence && ! wp_next_scheduled( 'wcde_cron_reconcile' ) ) {
			wp_schedule_event( time() + 300, $recurrence, 'wcde_cron_reconcile' );
		}
		update_option( 'wcde_cron_schedule', $recurrence );
	}
	public static function activate()   { self::set_schedule( get_option( 'wcde_cron_schedule', 'daily' ) ); }
	public static function deactivate() {
		wp_clear_scheduled_hook( 'wcde_cron_reconcile' );
		wp_clear_scheduled_hook( 'wcde_cron_email_summary' );
	}
}

/* ==== BOOTSTRAP ==== */
global $wcde_engine;
$wcde_engine = new WCDE_Engine();
new WCDE_Automation( $wcde_engine ); // cron + stock hooks (needed in all contexts, incl. checkout)
new WCDE_Sales_Log(); // unconditional discount tagging, so Pro Reports has history from day one
// On 'init', not at load: the settings hold translated default texts. Global: reused by the Pro add-on.
add_action( 'init', function () {
	if ( is_admin() ) { return; }
	$GLOBALS['wcde_frontend'] = new WCDE_Frontend( $GLOBALS['wcde_engine'] );
}, 0 );

add_action( 'admin_init', array( 'WCDE_Engine', 'backfill_managed_prices' ) );

register_activation_hook( __FILE__, array( 'WCDE_Automation', 'activate' ) );
register_activation_hook( __FILE__, array( 'WCDE_Batch_Store', 'maybe_install' ) );
register_deactivation_hook( __FILE__, array( 'WCDE_Automation', 'deactivate' ) );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	class WCDE_CLI {
		private function e() { global $wcde_engine; return $wcde_engine; }
		/** Preview. [--category=<slug>] [--limit=<n>] */
		public function preview( $a, $assoc ) {
			$rows = $this->e()->build_plan_rows( isset( $assoc['category'] ) ? sanitize_title( $assoc['category'] ) : '', isset( $assoc['limit'] ) ? (int) $assoc['limit'] : 500 );
			if ( ! $rows ) { WP_CLI::warning( 'No products qualify.' ); return; }
			$out = array();
			foreach ( $rows as $r ) { $out[] = array( 'ID' => $r['pid'], 'product' => mb_substr( $r['name'], 0, 34 ), 'type' => 'best_before' === $r['kind'] ? 'BB' : 'UB', 'front' => $r['front_date'], 'qty' => $r['front_qty'], 'd_left' => $r['days_to_date'], 'earlier' => $r['offset'], 'eff' => $r['eff'], 'disc%' => $r['pct'], 'regular' => number_format( $r['regular'], 2 ), 'sale' => number_format( $r['sale'], 2 ) ); }
			WP_CLI\Utils\format_items( 'table', $out, array_keys( $out[0] ) );
			WP_CLI::log( "\nREAD-ONLY." );
		}
		/** Reconcile. [--category=<slug>] [--limit=<n>] [--live] */
		public function reconcile( $a, $assoc ) {
			$live = isset( $assoc['live'] );
			$res = $this->e()->apply_reconcile( isset( $assoc['category'] ) ? sanitize_title( $assoc['category'] ) : '', isset( $assoc['limit'] ) ? (int) $assoc['limit'] : 2000, $live );
			if ( $res['changes'] ) {
				$out = array();
				foreach ( $res['changes'] as $c ) { $out[] = array( 'ID' => $c['ID'], 'product' => mb_substr( $c['name'], 0, 34 ), 'disc%' => $c['pct'] ?: '-', 'regular' => null === $c['regular'] ? '-' : number_format( $c['regular'], 2 ), 'sale' => null === $c['sale'] ? '-' : number_format( $c['sale'], 2 ), 'action' => $c['action'] ); }
				WP_CLI\Utils\format_items( 'table', $out, array_keys( $out[0] ) );
			}
			WP_CLI::log( sprintf( '%s — %d change(s)%s, %d protected.%s', $live ? 'LIVE' : 'DRY RUN', count( $res['changes'] ), $live ? ' applied' : ' pending', $res['manual'], $live ? '' : ' Add --live.' ) );
		}
		/** Clear all managed. [--live] */
		public function clear_all( $a, $assoc ) { $live = isset( $assoc['live'] ); $n = $this->e()->clear_all_managed( $live ); WP_CLI::log( $live ? "Cleared $n." : "DRY RUN — would clear $n. Add --live." ); }

		/**
		 * Prove the bulk-warmed cache (used for large-catalog performance) agrees exactly with the
		 * always-correct per-product path, for every tracked product. Read-only. [--limit=<n>]
		 */
		public function verify_cache( $a, $assoc ) {
			$limit = isset( $assoc['limit'] ) ? (int) $assoc['limit'] : 5000;
			$ids   = WCDE_Batch_Source::native_product_ids( '', $limit );
			if ( ! $ids ) { WP_CLI::warning( 'No tracked products to check.' ); return; }

			$engine = $this->e();
			$window = $engine->settings()['window'];

			// Pass 1: ground truth — every lookup forced to hit the database directly.
			WCDE_Batch_Store::clear_cache();
			WCDE_Engine::clear_sold_cache();
			$baseline_batches = array();
			$baseline_sold    = array();
			foreach ( $ids as $pid ) {
				$baseline_batches[ $pid ] = WCDE_Batch_Store::get_batches( $pid );
				$baseline_sold[ $pid ]    = $engine->units_sold( $pid, $window );
			}

			// Pass 2: bulk-warmed — the path a large-catalog dashboard/cron run actually takes.
			WCDE_Batch_Store::clear_cache();
			WCDE_Engine::clear_sold_cache();
			WCDE_Batch_Store::warm_batches( $ids );
			WCDE_Engine::warm_units_sold( $ids, $window );

			$mismatches = 0;
			foreach ( $ids as $pid ) {
				$warm_batches = WCDE_Batch_Store::get_batches( $pid );
				$warm_sold    = $engine->units_sold( $pid, $window );
				if ( $warm_batches !== $baseline_batches[ $pid ] ) {
					$mismatches++;
					WP_CLI::warning( sprintf( '#%d batches mismatch — baseline: %s / warmed: %s', $pid, wp_json_encode( $baseline_batches[ $pid ] ), wp_json_encode( $warm_batches ) ) );
				}
				if ( $warm_sold !== $baseline_sold[ $pid ] ) {
					$mismatches++;
					WP_CLI::warning( sprintf( '#%d units-sold mismatch — baseline: %d / warmed: %d', $pid, $baseline_sold[ $pid ], $warm_sold ) );
				}
			}
			WP_CLI::log( sprintf( 'Checked %d product(s), %d mismatch(es).', count( $ids ), $mismatches ) );
		}
	}
	WP_CLI::add_command( 'wcde', 'WCDE_CLI' );
}