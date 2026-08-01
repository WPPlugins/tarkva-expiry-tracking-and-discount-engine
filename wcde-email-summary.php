<?php
/**
 * WCDE Email Summary — free, scheduled email digest of this plugin's reporting metrics. No license
 * required for the schedule itself.
 *
 * CONFIGURABLE METRIC SELECTION: two independent, collapsible sections — "Reporting metrics"
 * (store-wide aggregates, matching the Overview tab; ON by default) and "Rankings" (a per-product
 * breakdown; OFF by default, since it's a much bigger addition to a plain-text email than a few
 * aggregate lines). Each section has its own master checkbox plus an "Options" button that reveals
 * its own per-metric checklist only when clicked, so the settings page doesn't show ~20 checkboxes
 * by default. metric_catalog() / ranking_metric_catalog() are each the single source of truth for
 * their own section — render_ui() and send_digest() both iterate the same list, so a metric only
 * needs registering once. METRICS_OPTION / RANKING_METRICS_OPTION default to "everything" when
 * never explicitly saved, so an existing install's email doesn't go blank the moment this option
 * is introduced.
 *
 * Pro enriches the SAME email via the 'wcde_email_summary_extra_lines' filter (a KEYED array,
 * metric key => line text — see WCDEA_Reports::email_extra_lines()) rather than owning a separate
 * schedule/cron — one email, one schedule, identical whether or not a license is active. Pro-only
 * figures are only ever computed inside Pro's own filter callback, which only exists when Pro is
 * actually loaded — so a free install can never end up emailing a Pro figure, not because it's
 * filtered out, but because nothing here can compute it, regardless of what's "selected" in
 * METRICS_OPTION from a previously-licensed period.
 *
 * MAINTENANCE RULE: any new reporting metric added to this plugin (free or Pro) should be added to
 * metric_catalog() (and, for a Pro one, to WCDEA_Reports::email_extra_lines() with a matching key)
 * in the SAME change that adds it elsewhere. A metric that only exists on-screen and never reaches
 * here or the Rankings CSV export is an incomplete addition, not a smaller/acceptable one.
 *
 * EMAIL CADENCE: a self-rescheduling one-shot cron event (wp_schedule_single_event(), not a
 * recurring wp_schedule_event()) — the cadence is "this weekday every week/two weeks" or "this day
 * of every month" at an exact time, which a flat recurring interval can't express on its own.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class WCDE_Email_Summary {

	const ENABLED_OPTION   = 'wcde_email_summary_enabled';
	const TO_OPTION        = 'wcde_email_summary_to';
	const FREQUENCY_OPTION = 'wcde_email_summary_frequency'; // weekly|biweekly|monthly
	const WEEKDAY_OPTION   = 'wcde_email_summary_weekday';   // 0 (Sun) - 6 (Sat); weekly/biweekly only
	const MONTHDAY_OPTION  = 'wcde_email_summary_monthday';  // 1-28; monthly only
	const TIME_OPTION      = 'wcde_email_summary_time';      // 'HH:MM', site timezone
	const METRICS_OPTION   = 'wcde_email_summary_metrics';   // array of metric_catalog() keys to include
	const INCLUDE_OVERVIEW_OPTION = 'wcde_email_summary_include_overview'; // default on -- preserves pre-existing behavior
	const INCLUDE_RANKINGS_OPTION = 'wcde_email_summary_include_rankings'; // default OFF -- new, opt-in
	const RANKING_METRICS_OPTION  = 'wcde_email_summary_ranking_metrics';  // array of ranking_metric_catalog() keys
	const CRON_HOOK        = 'wcde_cron_email_summary';

	/**
	 * Every metric this email can possibly include, in the order they appear in the email and in
	 * the settings checklist. This is the single source of truth for "what can this email show" —
	 * both render_ui() (checkboxes) and send_digest() (what actually gets built/filtered) iterate
	 * this same list, so adding a metric here is the only place a future addition needs to be
	 * registered on the free side. 'pro' => true entries are computed by WCDEA_Reports via the
	 * 'wcde_email_summary_extra_lines' filter and simply won't be present in $lines when unlicensed,
	 * regardless of whether they're "selected" here — see send_digest()'s own note on this.
	 */
	private static function metric_catalog() {
		return array(
			'units_managed'      => array( 'label' => __( 'Units sold via expiry-driven discounts', 'tarkva-expiry-tracking-and-discount-engine' ), 'pro' => false ),
			'units_other'        => array( 'label' => __( 'Units sold without an expiry-driven discount', 'tarkva-expiry-tracking-and-discount-engine' ), 'pro' => false ),
			'sold_before_expiry' => array( 'label' => __( 'Sold before expiry', 'tarkva-expiry-tracking-and-discount-engine' ), 'pro' => false ),
			'unsold_at_expiry'   => array( 'label' => __( 'Unsold at expiry', 'tarkva-expiry-tracking-and-discount-engine' ), 'pro' => false ),
			'stock_on_hand'      => array( 'label' => __( 'Current stock (expiry-tracked products)', 'tarkva-expiry-tracking-and-discount-engine' ), 'pro' => false ),
			'sell_through'       => array( 'label' => __( 'Sell-through rate', 'tarkva-expiry-tracking-and-discount-engine' ), 'pro' => false ),
			// 'discounted_amount' pairs with 'orders_count' and 'avg_discount' pairs with
			// 'avg_discount_other' -- this ordering is deliberate, not incidental; don't reorder
			// these two back into adjacent slots.
			'orders_count'       => array( 'label' => __( 'Orders containing an expiry-driven discount', 'tarkva-expiry-tracking-and-discount-engine' ), 'pro' => true ),
			'discounted_amount'  => array( 'label' => __( 'Amount discounted by the engine', 'tarkva-expiry-tracking-and-discount-engine' ), 'pro' => true ),
			'revenue_managed'    => array( 'label' => __( 'Revenue from expiry-driven discounts', 'tarkva-expiry-tracking-and-discount-engine' ), 'pro' => true ),
			'revenue_other'      => array( 'label' => __( 'Revenue from other sales', 'tarkva-expiry-tracking-and-discount-engine' ), 'pro' => true ),
			'avg_discount'       => array( 'label' => __( 'Average discount applied by engine', 'tarkva-expiry-tracking-and-discount-engine' ), 'pro' => true ),
			'avg_discount_other' => array( 'label' => __( 'Average discount on other sales', 'tarkva-expiry-tracking-and-discount-engine' ), 'pro' => true ),
			'margin_managed'     => array( 'label' => __( 'Profit margin on expiry-driven discounts', 'tarkva-expiry-tracking-and-discount-engine' ), 'pro' => true ),
			'margin_other'       => array( 'label' => __( 'Profit margin on other sales', 'tarkva-expiry-tracking-and-discount-engine' ), 'pro' => true ),
			'tier_breakdown'     => array( 'label' => __( 'Discount-tier breakdown', 'tarkva-expiry-tracking-and-discount-engine' ), 'pro' => false ),
		);
	}

	/** Selected metric keys, defaulting to "everything" when never explicitly saved (so an
	 *  existing install's email doesn't go blank the moment this option is introduced). An
	 *  explicitly-saved EMPTY selection is a genuine, respected choice, not treated as "unset." */
	private static function selected_metrics() {
		$selected = get_option( self::METRICS_OPTION, null );
		if ( null === $selected || ! is_array( $selected ) ) { return array_keys( self::metric_catalog() ); }
		return $selected;
	}

	/**
	 * The Rankings table's own columns, for the email's separate, opt-in "Rankings" section —
	 * intentionally a small, hardcoded list matching WCDE_Reports_Basic::build_ranking_rows()'s
	 * built-in columns, not a dynamic lookup through the 'wcde_ranking_metrics' filter: calling
	 * that filter just to list labels would trigger Pro's real per-product order scan on every
	 * settings-page load, for no reason (nothing here needs real values yet, just names). If
	 * build_ranking_rows()'s own columns ever change, update this list to match — see the
	 * MAINTENANCE RULE note in this file's docblock.
	 */
	private static function ranking_metric_catalog() {
		return array(
			'stock'        => array( 'label' => __( 'Stock', 'tarkva-expiry-tracking-and-discount-engine' ),             'pro' => false ),
			'days_left'    => array( 'label' => __( 'Days to deadline', 'tarkva-expiry-tracking-and-discount-engine' ),  'pro' => false ),
			'wasted'       => array( 'label' => __( 'Units wasted', 'tarkva-expiry-tracking-and-discount-engine' ),      'pro' => false ),
			'waste_rate'   => array( 'label' => __( 'Waste rate', 'tarkva-expiry-tracking-and-discount-engine' ),        'pro' => false ),
			'sold'         => array( 'label' => __( 'Units sold', 'tarkva-expiry-tracking-and-discount-engine' ),        'pro' => false ),
			'sell_through' => array( 'label' => __( 'Sell-through rate', 'tarkva-expiry-tracking-and-discount-engine' ), 'pro' => false ),
			'revenue'      => array( 'label' => __( 'Revenue', 'tarkva-expiry-tracking-and-discount-engine' ),           'pro' => true ),
			'margin_pct'   => array( 'label' => __( 'Profit margin', 'tarkva-expiry-tracking-and-discount-engine' ),     'pro' => true ),
		);
	}

	private static function selected_ranking_metrics() {
		$selected = get_option( self::RANKING_METRICS_OPTION, null );
		if ( null === $selected || ! is_array( $selected ) ) { return array_keys( self::ranking_metric_catalog() ); }
		return $selected;
	}

	/** How many product lines the email's Rankings section shows before linking to wp-admin for the
	 *  rest (see ranking_lines()'s own docblock for why this is a hard cap, not a "show more"). */
	const RANKING_EMAIL_LIMIT = 10;

	/**
	 * One text line per expiry-tracked product, for ONE Rankings section of the email — same data
	 * source as the on-screen Rankings table and the CSV export (build_ranking_rows()), so this
	 * can't drift from either. Pro columns are silently dropped when unlicensed (same "no license,
	 * no Pro data, anywhere" rule the CSV export follows), not shown locked — an email is content
	 * leaving the admin screen, not a marketing surface. A product with nothing to show for the
	 * currently-selected columns (e.g. every selected column happens to be null) is skipped rather
	 * than emitting an empty line.
	 *
	 * SORTING: build_ranking_rows() itself never sorts its own rows -- this method sorts explicitly
	 * via the shared WCDE_Reports_Basic::sort_ranking_rows(), by an explicit $sort_key/$dir the
	 * caller chooses (send_digest() calls this twice, for two separate sections: most units sold,
	 * soonest to expire), rather than relying on $_GET/user-meta sort state that has no equivalent
	 * in a cron context.
	 *
	 * $sort_key is always force-included in $cols even if the admin didn't select that column in
	 * settings, so the figure actually driving a section's order is always visible on each line —
	 * otherwise "ranked by X" would show products in X order without ever showing X.
	 *
	 * Rows where $sort_key itself is null are EXCLUDED, not just sorted to one end — e.g. a fully
	 * sold-out product has no live batch, so days_to_deadline() returns null; that product isn't
	 * "expiring soonest," it has nothing left to expire, so it has no place in that ranking at all.
	 * This matters because sort_ranking_rows() treats a null value as -INF, which would otherwise
	 * put such a product FIRST in an ascending sort.
	 *
	 * LENGTH: a real store's full tracked-product list can be very long, and an email client can't
	 * run the JS a "show more" toggle needs (most strip <script> outright, and even a CSS-only
	 * checkbox-toggle trick is unreliable across major clients) — so this can't become an
	 * expand/collapse the way the on-screen table's own scroll+search is. Capped instead at
	 * self::RANKING_EMAIL_LIMIT, with the real (post-exclusion) total returned alongside so the
	 * caller can render an honest "+N more — view the full list in wp-admin" line.
	 *
	 * @return array{lines:string[], total:int, sort_label:string}
	 */
	private static function ranking_lines( $from, $to, array $selected_cols, $sort_key, $dir = 'desc' ) {
		$data = WCDE_Reports_Basic::build_ranking_rows( $from, $to );
		$pro  = $data['pro'];
		if ( ! isset( $data['columns'][ $sort_key ] ) ) { return array( 'lines' => array(), 'total' => 0, 'sort_label' => '', 'dir' => $dir, 'none' => false ); }

		$cols = array();
		if ( empty( $data['columns'][ $sort_key ]['pro'] ) || $pro ) { $cols[ $sort_key ] = $data['columns'][ $sort_key ]; }
		foreach ( $data['columns'] as $key => $col ) {
			if ( 'name' === $key || $key === $sort_key ) { continue; } // 'name' is the line's own leading label, not a listed field
			if ( ! empty( $col['pro'] ) && ! $pro ) { continue; }
			if ( ! in_array( $key, $selected_cols, true ) ) { continue; }
			$cols[ $key ] = $col;
		}
		if ( ! $cols || ! $data['rows'] ) { return array( 'lines' => array(), 'total' => 0, 'sort_label' => '', 'dir' => $dir, 'none' => false ); }

		// Shared with WCDEA_Excel_Export's matching sheets -- see
		// WCDE_Reports_Basic::top_ranking_rows()'s own docblock for the null-exclusion reasoning.
		$view = WCDE_Reports_Basic::top_ranking_rows( $data['rows'], $sort_key, $dir, self::RANKING_EMAIL_LIMIT );

		$lines = array();
		foreach ( $view['rows'] as $row ) {
			$parts = array();
			foreach ( $cols as $key => $col ) {
				$val = $row[ $key ] ?? null;
				if ( null === $val ) { continue; }
				// number_format_i18n(), matching WCDE_Reports_Basic::format_metric_value() exactly --
				// the email and the on-screen Rankings table show the same figures, so they must
				// agree on the store's own decimal/thousands separators too.
				if ( 'percent' === $col['format'] ) { $val = number_format_i18n( (float) $val, 1 ) . '%'; }
				elseif ( 'currency' === $col['format'] ) { $val = number_format_i18n( (float) $val, 2 ); }
				$parts[] = $col['label'] . ': ' . $val;
			}
			if ( $parts ) { $lines[] = $row['name'] . ' - ' . implode( ', ', $parts ); }
		}
		return array(
			'lines'      => $lines,
			'total'      => $view['total'],
			'sort_label' => $data['columns'][ $sort_key ]['label'] ?? ucfirst( str_replace( '_', ' ', $sort_key ) ),
			'dir'        => $dir,
			'none'       => false,
		);
	}

	/**
	 * "Expired" section: which products had at least one unit go unsold past its own sellable
	 * deadline during the period, how many, and on which date -- reads
	 * WCDE_Reports_Basic::waste_events_in_period(), the same ultimate source as Rankings' 'wasted'
	 * column and the Overview's "Unsold at expiry" figure, so this can't drift from either. One
	 * line per (product, expiry date) pair -- a product that expired on more than one date within
	 * the period gets one line per date, not a single summed line, so the date shown always
	 * matches the units named on that same line.
	 *
	 * Returns an explicit 'none' flag so the caller can render a clear "No products expired in this
	 * period" message when nothing did, rather than an empty, unexplained gap that could easily be
	 * misread as "this section is broken" instead of "nothing to report."
	 *
	 * @return array{lines:string[], total:int, sort_label:string, dir:string, none:bool}
	 */
	private static function expired_lines( $from, $to ) {
		$events = WCDE_Reports_Basic::waste_events_in_period( $from, $to );
		if ( ! $events ) { return array( 'lines' => array(), 'total' => 0, 'sort_label' => '', 'dir' => 'desc', 'none' => true ); }

		usort( $events, function ( $a, $b ) { return $b['qty'] <=> $a['qty']; } );

		$lines = array();
		foreach ( array_slice( $events, 0, self::RANKING_EMAIL_LIMIT ) as $event ) {
			$product = wc_get_product( $event['product_id'] );
			$name = $product
				? html_entity_decode( wp_strip_all_tags( $product->get_name() ), ENT_QUOTES, 'UTF-8' )
				/* translators: %d: product ID */
				: sprintf( __( 'Product #%d', 'tarkva-expiry-tracking-and-discount-engine' ), $event['product_id'] );
			/* translators: 1: product name, 2: number of units, 3: expiry date */
			$lines[] = sprintf( __( '%1$s - %2$d unit(s) expired unsold on %3$s', 'tarkva-expiry-tracking-and-discount-engine' ), $name, $event['qty'], $event['expiry_date'] );
		}
		return array(
			'lines'      => $lines,
			'total'      => count( $events ),
			'sort_label' => __( 'Units expired unsold', 'tarkva-expiry-tracking-and-discount-engine' ),
			'dir'        => 'desc',
			'none'       => false,
		);
	}

	public function __construct() {
		add_action( 'wcde_reporting_email_ui', array( $this, 'render_ui' ) );
		add_action( 'admin_post_wcde_email_summary_save', array( $this, 'save_settings' ) );
		add_action( 'init', array( $this, 'ensure_scheduled' ) );
		add_action( self::CRON_HOOK, array( $this, 'send_digest' ) );
	}

	/* ============================================================
	 * Admin UI
	 * ============================================================ */

	public function render_ui() {
		$enabled  = get_option( self::ENABLED_OPTION, 0 );
		$to       = get_option( self::TO_OPTION, get_option( 'admin_email' ) );
		$freq     = get_option( self::FREQUENCY_OPTION, 'weekly' );
		$weekday  = (int) get_option( self::WEEKDAY_OPTION, 1 );
		$monthday = (int) get_option( self::MONTHDAY_OPTION, 1 );
		$time     = get_option( self::TIME_OPTION, '09:00' );

		echo '<h4 style="margin-top:0">' . esc_html__( 'Scheduled email summary', 'tarkva-expiry-tracking-and-discount-engine' ) . '</h4>';
		echo '<p class="description" style="margin:-6px 0 12px">' . esc_html__( 'Emails the figures shown in the Overview and Rankings tabs on a schedule you choose, from whichever metrics you select below.', 'tarkva-expiry-tracking-and-discount-engine' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'wcde_email_summary_save' );
		echo '<input type="hidden" name="action" value="wcde_email_summary_save">';
		echo '<table class="form-table"><tbody>';
		printf( '<tr><th>%s</th><td><label><input type="checkbox" name="enabled" value="1" %s> %s</label></td></tr>', esc_html__( 'Send summary emails', 'tarkva-expiry-tracking-and-discount-engine' ), checked( $enabled, 1, false ), esc_html__( 'Email me a summary on a schedule', 'tarkva-expiry-tracking-and-discount-engine' ) );

		$pro = wcde_is_pro();
		$include_overview = get_option( self::INCLUDE_OVERVIEW_OPTION, 1 );
		$include_rankings = get_option( self::INCLUDE_RANKINGS_OPTION, 0 );

		printf(
			'<tr><th>%s</th><td><div style="display:flex;align-items:center;gap:8px"><label style="margin:0"><input type="checkbox" name="include_overview" value="1" %s> %s</label><button type="button" class="button" id="wcde-email-overview-toggle">%s</button></div><div id="wcde-email-overview-options" style="display:none;margin-top:8px">',
			esc_html__( 'Reporting metrics', 'tarkva-expiry-tracking-and-discount-engine' ), checked( $include_overview, 1, false ), esc_html__( 'Include Overview reporting metrics', 'tarkva-expiry-tracking-and-discount-engine' ), esc_html__( 'Options', 'tarkva-expiry-tracking-and-discount-engine' )
		);
		foreach ( self::metric_catalog() as $key => $def ) {
			$locked = $def['pro'] && ! $pro;
			printf(
				'<label style="display:block;margin-bottom:2px%s"><input type="checkbox" name="metrics[]" value="%s" %s%s> %s%s</label>',
				$locked ? ';opacity:.55' : '',
				esc_attr( $key ),
				checked( in_array( $key, self::selected_metrics(), true ), true, false ),
				$locked ? ' disabled' : '',
				esc_html( $def['label'] ),
				$def['pro'] ? ' ' . wp_kses( WCDE_Pro::badge(), wcde_ui_allowed_html() ) : ''
			);
		}
		echo '</div></td></tr>';

		printf(
			'<tr><th>%s</th><td><div style="display:flex;align-items:center;gap:8px"><label style="margin:0"><input type="checkbox" name="include_rankings" value="1" %s> %s</label><button type="button" class="button" id="wcde-email-rankings-toggle">%s</button></div><div id="wcde-email-rankings-options" style="display:none;margin-top:8px">',
			esc_html__( 'Rankings', 'tarkva-expiry-tracking-and-discount-engine' ), checked( $include_rankings, 1, false ), esc_html__( 'Include per-product Rankings data', 'tarkva-expiry-tracking-and-discount-engine' ), esc_html__( 'Options', 'tarkva-expiry-tracking-and-discount-engine' )
		);
		foreach ( self::ranking_metric_catalog() as $key => $def ) {
			$locked = $def['pro'] && ! $pro;
			printf(
				'<label style="display:block;margin-bottom:2px%s"><input type="checkbox" name="ranking_metrics[]" value="%s" %s%s> %s%s</label>',
				$locked ? ';opacity:.55' : '',
				esc_attr( $key ),
				checked( in_array( $key, self::selected_ranking_metrics(), true ), true, false ),
				$locked ? ' disabled' : '',
				esc_html( $def['label'] ),
				$def['pro'] ? ' ' . wp_kses( WCDE_Pro::badge(), wcde_ui_allowed_html() ) : ''
			);
		}
		echo '</div></td></tr>';

		echo '<tr><th>' . esc_html__( 'How often', 'tarkva-expiry-tracking-and-discount-engine' ) . '</th><td><select name="frequency" id="wcde-email-frequency">';
		foreach ( array( 'weekly' => __( 'Weekly', 'tarkva-expiry-tracking-and-discount-engine' ), 'biweekly' => __( 'Every 2 weeks', 'tarkva-expiry-tracking-and-discount-engine' ), 'monthly' => __( 'Monthly', 'tarkva-expiry-tracking-and-discount-engine' ) ) as $val => $lbl ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $val ), selected( $freq, $val, false ), esc_html( $lbl ) );
		}
		echo '</select></td></tr>';

		echo '<tr id="wcde-email-weekday-row"><th>' . esc_html__( 'Day of the week', 'tarkva-expiry-tracking-and-discount-engine' ) . '</th><td><select name="weekday">';
		foreach ( array( 0 => __( 'Sunday', 'tarkva-expiry-tracking-and-discount-engine' ), 1 => __( 'Monday', 'tarkva-expiry-tracking-and-discount-engine' ), 2 => __( 'Tuesday', 'tarkva-expiry-tracking-and-discount-engine' ), 3 => __( 'Wednesday', 'tarkva-expiry-tracking-and-discount-engine' ), 4 => __( 'Thursday', 'tarkva-expiry-tracking-and-discount-engine' ), 5 => __( 'Friday', 'tarkva-expiry-tracking-and-discount-engine' ), 6 => __( 'Saturday', 'tarkva-expiry-tracking-and-discount-engine' ) ) as $val => $lbl ) {
			printf( '<option value="%d"%s>%s</option>', (int) $val, selected( $weekday, $val, false ), esc_html( $lbl ) );
		}
		echo '</select></td></tr>';

		printf(
			'<tr id="wcde-email-monthday-row"><th>%s</th><td><input type="number" name="monthday" value="%d" min="1" max="28"><p class="description">%s</p></td></tr>',
			esc_html__( 'Day of the month', 'tarkva-expiry-tracking-and-discount-engine' ), (int) max( 1, min( 28, $monthday ) ), esc_html__( 'Capped at 28 so it lands on the same day every month, including February.', 'tarkva-expiry-tracking-and-discount-engine' )
		);
		printf( '<tr><th>%s</th><td><input type="time" name="send_time" value="%s"></td></tr>', esc_html__( 'Time', 'tarkva-expiry-tracking-and-discount-engine' ), esc_attr( $time ) );
		printf( '<tr><th>%s</th><td><input type="email" name="email_to" value="%s" class="regular-text"></td></tr>', esc_html__( 'Send to', 'tarkva-expiry-tracking-and-discount-engine' ), esc_attr( $to ) );
		// EXTENSION POINT (Pro): an extra settings row -- e.g. WCDEA_Excel_Export's "attach an .xlsx
		// spreadsheet" toggle -- appended here, so this file doesn't need to know anything about
		// what Pro attaches. Paired with save_settings()'s own 'wcde_email_summary_save_extra'.
		// This action only ever fires when Pro is licensed, so the else branch below gives an
		// unlicensed install its own teaser row instead of the row just not existing at all.
		if ( $pro ) {
			do_action( 'wcde_email_summary_ui_extra' );
		} else {
			printf(
				'<tr><th>%s</th><td><label><input type="checkbox" disabled> %s</label> %s</td></tr>',
				esc_html__( 'Excel attachment', 'tarkva-expiry-tracking-and-discount-engine' ), esc_html__( 'Attach an .xlsx spreadsheet (full history + chart) to each email', 'tarkva-expiry-tracking-and-discount-engine' ), wp_kses( WCDE_Pro::badge(), wcde_ui_allowed_html() )
			);
		}
		echo '</tbody></table>';
		echo '<p><button class="button button-primary">' . esc_html__( 'Save', 'tarkva-expiry-tracking-and-discount-engine' ) . '</button></p></form>';
		$i18n_hide_options = __( 'Hide options', 'tarkva-expiry-tracking-and-discount-engine' );
		$i18n_options = __( 'Options', 'tarkva-expiry-tracking-and-discount-engine' );
		wp_register_script( 'wcde-email-summary-inline', false, array(), WCDE_VERSION, true );
		wp_enqueue_script( 'wcde-email-summary-inline' );
		ob_start();
		?>
(function(){
	var sel=document.getElementById('wcde-email-frequency');
	var wRow=document.getElementById('wcde-email-weekday-row');
	var mRow=document.getElementById('wcde-email-monthday-row');
	if(!sel||!wRow||!mRow){return;}
	function sync(){
		var monthly = sel.value==='monthly';
		wRow.style.display = monthly?'none':'';
		mRow.style.display = monthly?'':'none';
	}
	sel.addEventListener('change',sync);
	sync();
})();
(function(){
	[['wcde-email-overview-toggle','wcde-email-overview-options'],
	 ['wcde-email-rankings-toggle','wcde-email-rankings-options']].forEach(function(pair){
		var btn=document.getElementById(pair[0]), panel=document.getElementById(pair[1]);
		if(!btn||!panel){return;}
		btn.addEventListener('click', function(){
			var show = panel.style.display==='none';
			panel.style.display = show?'':'none';
			btn.textContent = show?'<?php echo esc_js( $i18n_hide_options ); ?>':'<?php echo esc_js( $i18n_options ); ?>';
		});
	});
})();
		<?php
		$inline_js = ob_get_clean();
		wp_add_inline_script( 'wcde-email-summary-inline', $inline_js );
	}

	public function save_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( esc_html__( 'Insufficient permissions.', 'tarkva-expiry-tracking-and-discount-engine' ) ); }
		check_admin_referer( 'wcde_email_summary_save' );
		update_option( self::ENABLED_OPTION, empty( $_POST['enabled'] ) ? 0 : 1 );
		$email = sanitize_email( wp_unslash( $_POST['email_to'] ?? '' ) );
		if ( is_email( $email ) ) { update_option( self::TO_OPTION, $email ); }
		$freq = isset( $_POST['frequency'] ) ? sanitize_key( wp_unslash( $_POST['frequency'] ) ) : 'weekly';
		update_option( self::FREQUENCY_OPTION, in_array( $freq, array( 'weekly', 'biweekly', 'monthly' ), true ) ? $freq : 'weekly' );
		update_option( self::WEEKDAY_OPTION, max( 0, min( 6, isset( $_POST['weekday'] ) ? intval( wp_unslash( $_POST['weekday'] ) ) : 1 ) ) );
		update_option( self::MONTHDAY_OPTION, max( 1, min( 28, isset( $_POST['monthday'] ) ? intval( wp_unslash( $_POST['monthday'] ) ) : 1 ) ) );
		$time = sanitize_text_field( wp_unslash( $_POST['send_time'] ?? '09:00' ) );
		if ( ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $time ) ) { $time = '09:00'; }
		update_option( self::TIME_OPTION, $time );

		$posted_metrics = array_map( 'sanitize_key', isset( $_POST['metrics'] ) ? (array) wp_unslash( $_POST['metrics'] ) : array() );
		$posted_metrics = array_values( array_intersect( $posted_metrics, array_keys( self::metric_catalog() ) ) );
		update_option( self::METRICS_OPTION, $posted_metrics );

		update_option( self::INCLUDE_OVERVIEW_OPTION, empty( $_POST['include_overview'] ) ? 0 : 1 );
		update_option( self::INCLUDE_RANKINGS_OPTION, empty( $_POST['include_rankings'] ) ? 0 : 1 );
		$posted_ranking_metrics = array_map( 'sanitize_key', isset( $_POST['ranking_metrics'] ) ? (array) wp_unslash( $_POST['ranking_metrics'] ) : array() );
		$posted_ranking_metrics = array_values( array_intersect( $posted_ranking_metrics, array_keys( self::ranking_metric_catalog() ) ) );
		update_option( self::RANKING_METRICS_OPTION, $posted_ranking_metrics );

		// EXTENSION POINT (Pro): let a Pro settings row added via 'wcde_email_summary_ui_extra' save
		// its own option(s) from $_POST here -- this file has no knowledge of what Pro's row is for.
		do_action( 'wcde_email_summary_save_extra' );

		// Settings changed -> the next occurrence may now be wrong; recompute fresh from now.
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_schedule_single_event( $this->next_occurrence( false ), self::CRON_HOOK );

		wp_safe_redirect( add_query_arg( array( 'tab' => 'dashboard', 'wcde_msg' => rawurlencode( __( 'Report settings saved.', 'tarkva-expiry-tracking-and-discount-engine' ) ) ), admin_url( 'edit.php?post_type=product&page=wcde' ) ) );
		exit;
	}

	/* ============================================================
	 * Scheduling + send
	 * ============================================================ */

	/**
	 * Next send time, ALWAYS anchored to the configured weekday/day-of-month rather than to the
	 * moment this method happens to be called.
	 *
	 * That anchoring is the whole point: WP-Cron is not a real cron. A scheduled event only fires
	 * when someone actually visits the site, so a digest set for Monday 09:00 can genuinely run on
	 * Thursday on a low-traffic store. Deriving the next run by adding a fixed interval to "now"
	 * would then make Thursday the new permanent send day, and every subsequent late run would
	 * shift it again — the schedule drifts away from what the merchant configured and never
	 * recovers. Searching forward for the configured weekday instead means a late run self-corrects
	 * on the very next cycle.
	 *
	 * $is_reschedule only affects cadence, never which weekday/day is chosen: after an actual send
	 * a fortnightly schedule needs the week AFTER the next matching weekday, or it would quietly
	 * become weekly.
	 */
	private function next_occurrence( $is_reschedule ) {
		$tz   = wp_timezone();
		$now  = new DateTime( 'now', $tz );
		$freq = get_option( self::FREQUENCY_OPTION, 'weekly' );
		$time = get_option( self::TIME_OPTION, '09:00' );
		$bits = explode( ':', $time );
		$hour = isset( $bits[0] ) ? max( 0, min( 23, (int) $bits[0] ) ) : 9;
		$min  = isset( $bits[1] ) ? max( 0, min( 59, (int) $bits[1] ) ) : 0;

		if ( 'monthly' === $freq ) {
			$day  = max( 1, min( 28, (int) get_option( self::MONTHDAY_OPTION, 1 ) ) );
			$next = clone $now;
			if ( $is_reschedule ) { $next->modify( '+1 month' ); }
			$next->setDate( (int) $next->format( 'Y' ), (int) $next->format( 'm' ), $day );
			$next->setTime( $hour, $min, 0 );
			if ( ! $is_reschedule && $next <= $now ) {
				$next->modify( '+1 month' );
				$next->setDate( (int) $next->format( 'Y' ), (int) $next->format( 'm' ), $day );
				$next->setTime( $hour, $min, 0 );
			}
			return $next->getTimestamp();
		}

		$weekday = max( 0, min( 6, (int) get_option( self::WEEKDAY_OPTION, 1 ) ) );
		$next = clone $now;
		$next->setTime( $hour, $min, 0 );
		$days_ahead = ( $weekday - (int) $next->format( 'w' ) + 7 ) % 7;
		if ( 0 === $days_ahead && $next <= $now ) { $days_ahead = 7; }
		$next->modify( "+{$days_ahead} days" );

		// Fortnightly: the search above always lands on the NEXT matching weekday, i.e. 1-7 days
		// out, which after a send would collapse the cadence to weekly. One more week puts the gap
		// at 8-14 days while still keeping the configured weekday -- deliberately preferring the
		// right day over an exact 14-day spacing, since a run that was already late has no exact
		// spacing left to preserve anyway.
		if ( $is_reschedule && 'biweekly' === $freq ) {
			$next->modify( '+7 days' );
		}
		return $next->getTimestamp();
	}

	public function ensure_scheduled() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( $this->next_occurrence( false ), self::CRON_HOOK );
		}
	}

	public function send_digest() {
		// Clear FIRST, then schedule exactly one. Without the clear, duplicate queued events are
		// permanent: each copy that fires schedules another, so a queue that reaches N instances
		// stays at N and the merchant gets N copies of every digest. wp_schedule_single_event()'s
		// own protection only suppresses a repeat within 10 minutes, so concurrent WP-Cron spawns
		// can still create them. Safe to call from inside the running event: WordPress unschedules a
		// single event before firing its hook, so this only removes OTHER pending copies.
		wp_clear_scheduled_hook( self::CRON_HOOK );
		// Reschedule immediately, before any early return, so a disabled period never permanently
		// drops the recurring cadence.
		wp_schedule_single_event( $this->next_occurrence( true ), self::CRON_HOOK );

		if ( ! class_exists( 'WooCommerce' ) ) { return; }
		if ( empty( get_option( self::ENABLED_OPTION, 0 ) ) ) { return; }
		$to = get_option( self::TO_OPTION, get_option( 'admin_email' ) );
		if ( ! is_email( $to ) ) { return; }

		$freq = get_option( self::FREQUENCY_OPTION, 'weekly' );
		$lookback_days = ( 'monthly' === $freq ) ? 30 : ( ( 'biweekly' === $freq ) ? 14 : 7 );
		$to_ts = time(); $from_ts = $to_ts - $lookback_days * DAY_IN_SECONDS;

		$site = wp_parse_url( home_url(), PHP_URL_HOST );
		// The exact date range goes in the BODY, not here -- a subject line is scanned in an inbox
		// list and often truncated, so it carries the short, recognisable form. WP-Cron fires only
		// when the site is next visited, so the window a digest actually covers can end at any hour
		// of any day; the body's own explicit dates are what let a merchant tell exactly what was
		// and wasn't counted.
		$period_label = sprintf(
			/* translators: 1: period start date, 2: period end date */
			__( '%1$s to %2$s', 'tarkva-expiry-tracking-and-discount-engine' ),
			wp_date( get_option( 'date_format' ), $from_ts ),
			wp_date( get_option( 'date_format' ), $to_ts )
		);
		// No leading "[$site]" here -- the site is already named in the email's own body, so
		// repeating it in the subject would add clutter without adding information.
		// _n(), not a "day(s)" fudge: it reads properly at any count and, unlike a hardcoded suffix,
		// lets languages with their own plural rules get it right too.
		$subject = sprintf(
			/* translators: %d: number of days the summary covers */
			_n(
				'Expiry, discounting and revenue summary — last %d day',
				'Expiry, discounting and revenue summary — last %d days',
				$lookback_days,
				'tarkva-expiry-tracking-and-discount-engine'
			),
			$lookback_days
		);

		$cards = array(); // array of [label, value] for the metrics-card grid
		$tiers = array();
		$ranking_sections = array(); // array of ['heading' => string, 'data' => ranking_lines()'s own return shape]

		if ( ! empty( get_option( self::INCLUDE_OVERVIEW_OPTION, 1 ) ) ) {
			$catalog  = self::metric_catalog();
			$selected = self::selected_metrics();

			$basic  = WCDE_Reports_Basic::free_summary( $from_ts, $to_ts );
			$wasted = WCDE_Reports_Basic::waste_in_period( $from_ts, $to_ts ); // full period -- for DISPLAY only
			// Ratio basis: same rule as WCDE_Reports_Basic::render()/build_ranking_rows() -- both
			// sides of the sell-through fraction must come from the SAME window (sales data reads
			// the store's entire order history; waste data only exists from tracking_since()
			// onward). Clamping only one side while leaving the other at the full requested period
			// would compare two different windows in one fraction.
			$since = WCDE_Batch_Store::tracking_since();
			$wasted_for_ratio = ( $since > 0 && $from_ts < $since )
				? WCDE_Reports_Basic::waste_in_period( $since, $to_ts )
				: $wasted;
			$total = $basic['expiry_sold_covered'] + $wasted_for_ratio;
			$sell_through_pct = $total > 0 ? round( $basic['expiry_sold_covered'] / $total * 100, 1 ) : null;

			$stock = 0;
			foreach ( WCDE_Batch_Store::tracked_product_ids() as $pid ) { $stock += WCDE_Batch_Store::total_qty( $pid ); }

			// Every possible value, keyed to match metric_catalog() exactly. Free values are always
			// computed (cheap, already free-tier data); Pro values only exist in this array at all
			// when WCDEA_Reports::email_extra_lines() actually added them — see the filter below.
			$values = array(
				'units_managed'      => $basic['units'],
				'units_other'        => $basic['other_units'],
				/* translators: %d: number of units */
				'sold_before_expiry' => sprintf( __( '%d units', 'tarkva-expiry-tracking-and-discount-engine' ), $basic['expiry_sold'] ),
				/* translators: %d: number of units */
				'unsold_at_expiry'   => sprintf( __( '%d units', 'tarkva-expiry-tracking-and-discount-engine' ), $wasted ),
				/* translators: %d: number of units */
				'stock_on_hand'      => sprintf( __( '%d units', 'tarkva-expiry-tracking-and-discount-engine' ), $stock ),
			);
			if ( null !== $sell_through_pct ) { $values['sell_through'] = $sell_through_pct . '%'; }
			// 'orders_count'/'avg_discount' are NOT set here -- both are genuinely Pro-only
			// (WCDEA_Reports::premium_summary()'s own independent order scan, not this plugin's
			// data), so they fall through to $extra_lines below like every other Pro metric.

			// EXTENSION POINT (Pro): keyed revenue/margin lines ("Label: value" strings, existing
			// contract) — split back into [label, value] pairs for the card grid below. Only exists
			// in this array at all when Pro's own filter callback ran, so nothing here can compute
			// or leak a Pro figure on a free install, regardless of what's "selected" below.
			$extra_lines = apply_filters( 'wcde_email_summary_extra_lines', array(), $from_ts, $to_ts );

			foreach ( $catalog as $key => $def ) {
				if ( 'tier_breakdown' === $key ) { continue; } // own card grid entry skipped, own section below
				if ( ! in_array( $key, $selected, true ) ) { continue; }
				if ( isset( $values[ $key ] ) ) { $cards[] = array( $def['label'], $values[ $key ] ); }
				elseif ( isset( $extra_lines[ $key ] ) ) {
					$parts = explode( ':', $extra_lines[ $key ], 2 );
					$cards[] = array( trim( $parts[0] ), trim( $parts[1] ?? '' ) );
				}
			}

			if ( in_array( 'tier_breakdown', $selected, true ) && $basic['tiers'] ) { $tiers = $basic['tiers']; }
		}

		// Rankings: opt-in, off by default (see class docblock) -- a per-product breakdown is a
		// much bigger addition to a plain-text email than the Overview's own store-wide aggregates,
		// so it stays out unless deliberately turned on.
		//
		// TWO separate sections rather than one list with a single fixed sort: "most units sold"
		// (desc) surfaces what's actually moving; "soonest to expire" (asc) surfaces what needs
		// attention before it's wasted -- different questions, so one arbitrary sort couldn't
		// answer both. Same selected columns (settings checkboxes) drive both sections; only the
		// sort criterion differs between them.
		if ( ! empty( get_option( self::INCLUDE_RANKINGS_OPTION, 0 ) ) ) {
			$selected_ranking_cols = self::selected_ranking_metrics();
			$ranking_sections[] = array(
				'heading' => __( 'Rankings — most units sold', 'tarkva-expiry-tracking-and-discount-engine' ),
				'data'    => self::ranking_lines( $from_ts, $to_ts, $selected_ranking_cols, 'sold', 'desc' ),
			);
			$ranking_sections[] = array(
				'heading' => __( 'Rankings — soonest to expire', 'tarkva-expiry-tracking-and-discount-engine' ),
				'data'    => self::ranking_lines( $from_ts, $to_ts, $selected_ranking_cols, 'days_left', 'asc' ),
			);
			// "Expired": which products actually went unsold past their own sellable deadline in
			// this period, with unit count and date -- or an explicit "none" message when nothing did.
			// Bundled under the same Rankings opt-in as the two sections above (same
			// per-product-breakdown presentation), not a separate toggle.
			$ranking_sections[] = array(
				'heading' => __( 'Expired', 'tarkva-expiry-tracking-and-discount-engine' ),
				'data'    => self::expired_lines( $from_ts, $to_ts ),
			);
		}

		// Chart image: whichever series WCDE_Reports_History::default_series_key() currently marks
		// as default -- the same one the Dashboard chart itself starts with -- read dynamically
		// rather than hardcoded here a second time, so the two can never drift out of sync. One
		// clean line, not an attempt to cram every toggleable series into a static image. null (not
		// a broken-image tag) when GD isn't available on this host or there's too little data to
		// plot; the rest of the email renders fine either way. $chart_label is the same series' own
		// catalog label, so the caption can never name a different series than what's actually
		// plotted.
		$chart_png = null;
		$chart_label = '';
		if ( class_exists( 'WCDE_Reports_Chart' ) ) {
			$chart_payload = WCDE_Reports_History::chart_payload( $from_ts, $to_ts );
			$default_key = WCDE_Reports_History::default_series_key();
			$series_def = WCDE_Reports_History::series_catalog()[ $default_key ] ?? array();
			$default_format = $series_def['format'] ?? 'number';
			$chart_label = $series_def['label'] ?? '';
			$chart_png = WCDE_Reports_Chart::render_png_chart( $chart_payload['labels'], $chart_payload['series'][ $default_key ] ?? array(), $default_format );
		}

		$csv = WCDE_Reports_History::to_csv_string( $from_ts, $to_ts );

		$body = self::render_html_email( $site, $period_label, $cards, $tiers, $ranking_sections, null !== $chart_png, $chart_label );

		// CID image + string attachment: wp_mail()'s own $attachments param only accepts file
		// paths, not raw strings, so both go through phpmailer_init instead — the WordPress-
		// documented way to reach PHPMailer's addStringEmbeddedImage()/addStringAttachment()
		// without writing a temp file to disk first. Hook removed right after sending so it can
		// never affect an unrelated email sent elsewhere on the site later in the same request.
		//
		// EXTENSION POINT (Pro): 'wcde_email_summary_attachments' — action; ($phpmailer, $from_ts,
		// $to_ts). Pro's own Excel/xlsx attachment (WCDEA_Excel_Export) hooks this rather than this
		// file knowing anything about xlsx generation — same "free owns the mechanism, Pro supplies
		// the content" split as every other Pro extension point in this plugin.
		$attach_cb = function ( $phpmailer ) use ( $chart_png, $csv, $to_ts, $from_ts ) {
			if ( $chart_png ) { $phpmailer->addStringEmbeddedImage( $chart_png, 'wcde-trend-chart', 'trend.png', 'base64', 'image/png' ); }
			if ( $csv ) {
				$csv_name = class_exists( 'WCDE_Reports_Basic' ) ? WCDE_Reports_Basic::report_filename( __( 'Sales report', 'tarkva-expiry-tracking-and-discount-engine' ), $from_ts, $to_ts, 'csv' ) : 'sales-report.csv';
				$phpmailer->addStringAttachment( $csv, $csv_name, 'base64', 'text/csv' );
			}
			do_action( 'wcde_email_summary_attachments', $phpmailer, $from_ts, $to_ts );
		};
		add_action( 'phpmailer_init', $attach_cb );
		wp_mail( $to, $subject, $body, array( 'Content-Type: text/html; charset=UTF-8' ) );
		remove_action( 'phpmailer_init', $attach_cb );
	}

	/**
	 * The actual HTML markup — table-based layout with inline styles throughout (not a <style>
	 * block), since that's what reliably survives every major email client's HTML sanitizer;
	 * anything else risks silently losing its styling in exactly the inbox it's meant to look good
	 * in. Metrics render as a simple card grid, the chart (if GD produced one) sits below it with
	 * its own title caption, tiers get their own small table when there's real content, and each of
	 * $ranking_sections (most sold, soonest to expire, Expired) renders its own heading/table/"+N
	 * more" link, or an explicit "none" message for a section whose data flags it (currently only
	 * Expired ever does).
	 */
	private static function render_html_email( $site, $period_label, array $cards, array $tiers, array $ranking_sections, $has_chart, $chart_label = '' ) {
		$brand = '#096476';
		ob_start();
		?>
		<div style="font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Arial,sans-serif;max-width:640px;margin:0 auto;color:#1d2327">
			<div style="background:<?php echo esc_attr( $brand ); ?>;padding:20px 24px;border-radius:8px 8px 0 0">
				<span style="color:#fff;font-size:18px;font-weight:700"><?php esc_html_e( 'Expiry, discounting and revenue summary', 'tarkva-expiry-tracking-and-discount-engine' ); ?></span><br>
				<?php
				/**
				 * $site is a bare domain-like string ("ecoshop.ee"), and Gmail (and some other
				 * webmail clients) auto-detect that pattern and wrap it in their OWN link with
				 * their OWN default styling client-side, AFTER this HTML is received -- an inline
				 * <span> color can't override a wrapper the client injects afterward. Rendered as
				 * a real, explicit <a> with its own inline style instead of bare text: clients
				 * generally don't re-wrap an already-authored link the way they do auto-detected
				 * plain text, so its own inline color is far more likely to be honored.
				 */
				?>
				<span style="font-size:13px"><a href="<?php echo esc_url( home_url( '/' ) ); ?>" style="color:#ffffff;text-decoration:none"><?php echo esc_html( $site ); ?></a><span style="color:#ffffff"> &middot; <?php echo esc_html( $period_label ); ?></span></span>
			</div>
			<div style="background:#fff;border:1px solid #C9DDE1;border-top:0;padding:20px 24px;border-radius:0 0 8px 8px">
				<?php if ( $cards ) : ?>
				<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>
					<?php foreach ( $cards as $i => $card ) : ?>
						<?php if ( $i > 0 && 0 === $i % 2 ) : ?></tr><tr><?php endif; ?>
						<td width="50%" style="padding:6px">
							<div style="background:#E6F0F1;border-radius:6px;padding:12px 14px">
								<div style="font-size:12px;color:#6b6b76"><?php echo esc_html( $card[0] ); ?></div>
								<div style="font-size:20px;font-weight:700;color:#1d2327"><?php echo esc_html( $card[1] ); ?></div>
							</div>
						</td>
					<?php endforeach; ?>
				</tr></table>
				<?php endif; ?>

				<?php if ( $has_chart ) : ?>
				<div style="margin-top:20px">
					<?php // Chart title: the same series label the chart itself was rendered from, so this
					// can never name a different series than what's actually plotted below it. ?>
					<h3 style="font-size:14px;margin:0 0 8px"><?php echo esc_html( $chart_label ? sprintf( /* translators: %s: chart series name */ __( '%s — trend', 'tarkva-expiry-tracking-and-discount-engine' ), $chart_label ) : __( 'Trend', 'tarkva-expiry-tracking-and-discount-engine' ) ); ?></h3>
					<img src="cid:wcde-trend-chart" width="592" alt="<?php echo esc_attr( $chart_label ? sprintf( /* translators: %s: chart series name */ __( '%s trend chart', 'tarkva-expiry-tracking-and-discount-engine' ), $chart_label ) : __( 'Trend chart', 'tarkva-expiry-tracking-and-discount-engine' ) ); ?>" style="width:100%;max-width:592px;border-radius:6px;border:1px solid #eee">
				</div>
				<?php endif; ?>

				<?php if ( $tiers ) : ?>
				<h3 style="font-size:14px;margin:24px 0 8px"><?php esc_html_e( 'By discount tier', 'tarkva-expiry-tracking-and-discount-engine' ); ?></h3>
				<table role="presentation" width="100%" cellpadding="6" cellspacing="0" style="border-collapse:collapse;font-size:13px">
					<tr style="background:#E6F0F1"><th align="left"><?php esc_html_e( 'Discount %', 'tarkva-expiry-tracking-and-discount-engine' ); ?></th><th align="left"><?php esc_html_e( 'Units', 'tarkva-expiry-tracking-and-discount-engine' ); ?></th><th align="left"><?php esc_html_e( 'Order lines', 'tarkva-expiry-tracking-and-discount-engine' ); ?></th></tr>
					<?php foreach ( $tiers as $pct => $t ) : ?>
					<tr style="border-bottom:1px solid #eee"><td><?php echo (int) $pct; ?>%</td><td><?php echo (int) $t['units']; ?></td><td><?php echo (int) $t['lines']; ?></td></tr>
					<?php endforeach; ?>
				</table>
				<?php endif; ?>

				<?php foreach ( $ranking_sections as $section ) : $data = $section['data']; ?>
					<?php if ( ! empty( $data['lines'] ) ) : ?>
					<h3 style="font-size:14px;margin:24px 0 8px"><?php echo esc_html( $section['heading'] ); ?></h3>
					<?php if ( ! empty( $data['sort_label'] ) ) : ?>
					<p style="font-size:12px;color:#8a8a94;margin:0 0 8px"><?php
						/* translators: 1: column name, 2: "lowest first" or "highest first" */
						printf(
							/* translators: 1: column the ranking is sorted by, 2: sort direction */
							esc_html__( 'Sorted by %1$s, %2$s.', 'tarkva-expiry-tracking-and-discount-engine' ),
							esc_html( $data['sort_label'] ),
							'asc' === ( $data['dir'] ?? 'desc' ) ? esc_html__( 'lowest first', 'tarkva-expiry-tracking-and-discount-engine' ) : esc_html__( 'highest first', 'tarkva-expiry-tracking-and-discount-engine' )
						);
					?></p>
					<?php endif; ?>
					<table role="presentation" width="100%" cellpadding="6" cellspacing="0" style="border-collapse:collapse;font-size:13px">
						<?php foreach ( $data['lines'] as $i => $l ) : ?>
						<tr style="background:<?php echo 0 === $i % 2 ? '#fff' : '#E6F0F1'; ?>"><td><?php echo esc_html( $l ); ?></td></tr>
						<?php endforeach; ?>
					</table>
					<?php $remaining = $data['total'] - count( $data['lines'] ); ?>
					<?php if ( $remaining > 0 ) : ?>
					<p style="font-size:12px;color:#8a8a94;margin:8px 0 0"><?php
						/* translators: 1: number of remaining products, 2: "Dashboard → Rankings" link markup */
						printf(
							/* translators: 1: number of further products, 2: link to the Rankings screen */
							wp_kses_post( __( '+%1$d more product(s) &mdash; see the full, sortable list in %2$s.', 'tarkva-expiry-tracking-and-discount-engine' ) ),
							(int) $remaining,
							'<a href="' . esc_url( admin_url( 'edit.php?post_type=product&page=wcde&tab=dashboard&subtab=rankings' ) ) . '" style="color:' . esc_attr( $brand ) . '">' . esc_html__( 'Dashboard &rarr; Rankings', 'tarkva-expiry-tracking-and-discount-engine' ) . '</a>'
						);
					?></p>
					<?php endif; ?>
					<?php elseif ( ! empty( $data['none'] ) ) : ?>
					<h3 style="font-size:14px;margin:24px 0 8px"><?php echo esc_html( $section['heading'] ); ?></h3>
					<p style="font-size:13px;color:#4a4a52;margin:0"><?php esc_html_e( 'No products expired in this period.', 'tarkva-expiry-tracking-and-discount-engine' ); ?></p>
					<?php endif; ?>
				<?php endforeach; ?>

				<p style="margin-top:24px;font-size:12px;color:#8a8a94"><?php
					/* translators: %s: "Dashboard → Reporting" link markup */
					printf(
						/* translators: %s: link to the plugin's Reporting screen */
						wp_kses_post( __( 'Full data attached as CSV. See every figure and the interactive chart any time in %s.', 'tarkva-expiry-tracking-and-discount-engine' ) ),
						'<a href="' . esc_url( admin_url( 'edit.php?post_type=product&page=wcde&tab=dashboard' ) ) . '" style="color:' . esc_attr( $brand ) . '">' . esc_html__( 'Dashboard &rarr; Reporting', 'tarkva-expiry-tracking-and-discount-engine' ) . '</a>'
					);
				?></p>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}

new WCDE_Email_Summary();
