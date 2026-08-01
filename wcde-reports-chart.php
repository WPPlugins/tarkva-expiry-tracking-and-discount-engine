<?php
/**
 * WCDE Reports Chart — the interactive Dashboard trend chart shown next to the Overview table
 * (WCDE_Reports_Basic::render()), and the AJAX endpoint it (and the scheduled email's static chart
 * image, see WCDE_Email_Summary) both read from. Data comes from WCDE_Reports_History::daily_series().
 *
 * Chart.js is vendored locally (assets/chart.umd.min.js, MIT-licensed, see assets/chart.js.LICENSE.txt)
 * rather than loaded from a CDN — consistent with this project's existing "no unnecessary external
 * requests" posture (see e.g. the free plugin never phoning home for updates). Only enqueued on this
 * plugin's own admin page, not site-wide.
 *
 * The chart fetches its full data payload ONCE per page load/range change (one AJAX call covering
 * every series, free and Pro), then toggling a series on/off just flips that dataset's visibility
 * client-side (Chart.js's own .hidden flag) -- cheap, no re-fetch per checkbox click.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class WCDE_Reports_Chart {

	public function __construct() {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_ajax_wcde_chart_data', array( $this, 'ajax_chart_data' ) );
		add_action( 'wp_ajax_wcde_chart_save_series', array( $this, 'ajax_save_series' ) );
	}

	/** Only on this plugin's own admin page -- $hook is 'product_page_wcde' for a submenu under
	 *  Products, WordPress's own standard hook-name convention for that parent/slug combination.
	 *  Loaded in the HEAD (in_footer = false), not the footer: render_widget()'s own inline <script>
	 *  is echoed directly into the page body, well before wp_footer() fires, so a footer-loaded
	 *  Chart.js would still be undefined when that inline script's own `typeof Chart === 'undefined'`
	 *  check runs -- it silently no-ops (canvas stays empty, no console error) and the chart never
	 *  renders. */
	public function enqueue( $hook ) {
		if ( 'product_page_wcde' !== $hook ) { return; }
		wp_enqueue_script( 'wcde-chartjs', plugins_url( 'assets/chart.umd.min.js', __FILE__ ), array(), '4.5.1', false );
	}

	public function ajax_chart_data() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_ajax_referer( 'wcde_chart_data', '_wpnonce', false ) ) {
			wp_send_json( array( 'error' => 'forbidden' ), 403 );
		}
		$from = isset( $_GET['from'] ) ? intval( wp_unslash( $_GET['from'] ) ) : 0;
		$to   = isset( $_GET['to'] ) ? intval( wp_unslash( $_GET['to'] ) ) : time();
		$granularity = isset( $_GET['granularity'] ) ? sanitize_key( wp_unslash( $_GET['granularity'] ) ) : 'daily';

		$payload = WCDE_Reports_History::chart_payload( $from, $to, $granularity );
		wp_send_json( $payload );
	}

	/** Persists this admin's last-chosen checkbox combination + granularity, so it's what greets
	 *  them next time instead of always resetting to series_catalog()'s own 'default' flags -- same
	 *  remembered-choice convention as the date-range preset buttons (requested_range()). */
	public function ajax_save_series() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_ajax_referer( 'wcde_chart_data', '_wpnonce', false ) ) {
			wp_send_json( array( 'error' => 'forbidden' ), 403 );
		}
		$series = isset( $_POST['series'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['series'] ) ) : array();
		$granularity = isset( $_POST['granularity'] ) ? sanitize_key( wp_unslash( $_POST['granularity'] ) ) : 'daily';
		WCDE_Reports_History::save_chart_preferences( $series, $granularity );
		wp_send_json( array( 'saved' => true ) );
	}

	/**
	 * The chart canvas + init script -- called from WCDE_Reports_Basic::render(), positioned beside
	 * the Overview table. $r is that method's own requested_range() result, so the chart always
	 * matches whatever period the table above/beside it is showing.
	 *
	 * No toggle checkboxes are rendered here -- they live directly in the Overview table's own rows
	 * (WCDE_Reports_Basic::row()'s own '.wcde-chart-toggle' checkbox cell) instead of a separate,
	 * duplicate list of the same metric names right next to a table that already lists them. This
	 * script only needs the '.wcde-chart-toggle' class/data-series/data-format contract to still
	 * exist somewhere in the DOM -- it doesn't care where.
	 */
	public static function render_widget( $r ) {
		$granularity = WCDE_Reports_History::selected_granularity();

		echo '<div style="flex:1;min-width:320px;max-width:740px">';
		echo '<div style="display:flex;justify-content:flex-end;margin-bottom:4px">';
		echo '<select id="wcde-chart-granularity" style="font-size:12px">';
		foreach ( array( 'daily' => __( 'Daily', 'tarkva-expiry-tracking-and-discount-engine' ), 'weekly' => __( 'Weekly', 'tarkva-expiry-tracking-and-discount-engine' ), 'monthly' => __( 'Monthly', 'tarkva-expiry-tracking-and-discount-engine' ) ) as $val => $lbl ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $val ), selected( $granularity, $val, false ), esc_html( $lbl ) );
		}
		echo '</select>';
		echo '</div>';
		printf( '<div style="height:360px"><canvas id="wcde-trend-chart" aria-label="%s"></canvas></div>', esc_attr__( 'Trend chart', 'tarkva-expiry-tracking-and-discount-engine' ) );
		echo '<p class="description" style="margin-top:6px">' . esc_html__( 'Data for the selected period, toggled via the checkboxes in the table. Daily figures can look noisy on a low-volume store -- try Weekly or Monthly above. "All time" on an older store may take a moment to load.', 'tarkva-expiry-tracking-and-discount-engine' ) . '</p>';
		echo '</div>';

		// A SEPARATE, footer-loaded handle -- not attached to 'wcde-chartjs' itself. That handle is
		// deliberately loaded in the HEAD (in_footer = false, see enqueue()'s own comment) and its
		// <script> tag has therefore already been printed by the time this method runs (well into
		// the page body) -- wp_add_inline_script() attaches wherever a handle's OWN tag prints, not
		// wherever the PHP call happens, so attaching to an already-printed head handle silently
		// goes nowhere. Registering a fresh, footer-loaded handle here (with wcde-chartjs as an
		// explicit dependency) reproduces the same guarantee the old raw-echoed <script> had: this
		// code runs after Chart.js has already loaded, because it prints in the footer, after both
		// the head and this page's own canvas markup.
		wp_register_script( 'wcde-trend-chart-init', false, array( 'wcde-chartjs' ), WCDE_VERSION, true );
		wp_enqueue_script( 'wcde-trend-chart-init' );

		$nonce = wp_create_nonce( 'wcde_chart_data' );
		$from  = (int) $r['from'];
		$to    = (int) $r['to'];
		ob_start();
		?>
(function(){
	var canvas = document.getElementById('wcde-trend-chart');
	var granSelect = document.getElementById('wcde-chart-granularity');
	if ( !canvas || typeof Chart === 'undefined' ) { return; }
	var palette = ['#2271b1','#8250df','#b32d2e','#2a9d8f','#e76f51','#264653','#e9c46a','#457b9d'];
	var chart = null;

	function buildDatasets( payload ) {
		var idx = 0;
		return Array.prototype.slice.call( document.querySelectorAll('.wcde-chart-toggle') ).map( function( cb ) {
			var key = cb.getAttribute('data-series');
			var color = palette[ idx++ % palette.length ];
			return {
				label: cb.getAttribute('data-label') || key,
				data: ( payload.series && payload.series[ key ] ) ? payload.series[ key ] : [],
				borderColor: color,
				backgroundColor: color,
				hidden: !cb.checked,
				spanGaps: true,
				tension: 0.25,
				pointRadius: (payload.labels||[]).length > 60 ? 0 : 2,
			};
		} );
	}

	function load() {
		var gran = granSelect ? granSelect.value : 'daily';
		var url = ajaxurl + '?action=wcde_chart_data'
			+ '&_wpnonce=<?php echo esc_js( $nonce ); ?>'
			+ '&from=<?php echo (int) $from; ?>&to=<?php echo (int) $to; ?>'
			+ '&granularity=' + encodeURIComponent(gran);
		fetch(url).then(function(r){ return r.json(); }).then(function(payload){
			if ( chart ) { chart.destroy(); }
			chart = new Chart(canvas, {
				type: 'line',
				data: { labels: payload.labels || [], datasets: buildDatasets(payload) },
				options: {
					responsive: true,
					maintainAspectRatio: false,
					interaction: { mode: 'index', intersect: false },
					scales: { y: { beginAtZero: true } },
					plugins: { legend: { display: false } },
				},
			});
		});
	}

	function savePreferences() {
		var checked = Array.prototype.slice.call( document.querySelectorAll('.wcde-chart-toggle') )
			.filter( function(cb){ return cb.checked; } )
			.map( function(cb){ return cb.getAttribute('data-series'); } );
		var body = new URLSearchParams();
		body.set('action', 'wcde_chart_save_series');
		body.set('_wpnonce', '<?php echo esc_js( $nonce ); ?>');
		body.set('granularity', granSelect ? granSelect.value : 'daily');
		checked.forEach( function(k){ body.append('series[]', k); } );
		fetch(ajaxurl, { method: 'POST', headers: {'Content-Type':'application/x-www-form-urlencoded'}, body: body.toString() });
	}

	document.querySelectorAll('.wcde-chart-toggle').forEach(function(cb){
		cb.addEventListener('change', function(){
			if ( chart ) {
				var idx = Array.prototype.indexOf.call( document.querySelectorAll('.wcde-chart-toggle'), cb );
				if ( chart.data.datasets[idx] ) {
					chart.data.datasets[idx].hidden = !cb.checked;
					chart.update();
				}
			}
			savePreferences();
		});
	});

	if ( granSelect ) {
		granSelect.addEventListener('change', function(){
			load();
			savePreferences();
		});
	}

	load();
})();
		<?php
		$inline_js = ob_get_clean();
		wp_add_inline_script( 'wcde-trend-chart-init', $inline_js );
	}

	/**
	 * A single-series line chart rendered as a raw PNG, for the scheduled email -- email clients
	 * can't run JS/Canvas, so the live Chart.js widget above isn't an option there; this is a
	 * deliberately simple, hand-rolled GD renderer rather than a new server-side charting library.
	 * Returns null (not a broken-image placeholder) if the GD extension isn't available on this
	 * host, or if there's fewer than 2 data points to plot -- callers must handle that by simply
	 * omitting the image, never assuming it exists.
	 *
	 * $title is optional and baked directly INTO the image itself, since that's the only caption an
	 * embedded Excel picture can carry -- unlike the email body, which already gets its own styled
	 * `<h3>` caption in HTML (WCDE_Email_Summary::render_html_email()). Left blank for that email
	 * call specifically to avoid showing the same caption twice; WCDEA_Excel_Export passes one,
	 * since a static picture floating in a worksheet otherwise has no label at all.
	 */
	public static function render_png_chart( array $labels, array $values, $format = 'number', $color = '#096476', $title = '' ) {
		if ( ! function_exists( 'imagecreatetruecolor' ) || ! function_exists( 'imagepng' ) ) { return null; }
		$n = count( $values );
		if ( $n < 2 ) { return null; }

		$w = 640; $h = 220;
		$pad_l = 46; $pad_r = 16; $pad_t = 16; $pad_b = 34;
		if ( $title ) { $pad_t += 20; }
		$plot_w = $w - $pad_l - $pad_r;
		$plot_h = $h - $pad_t - $pad_b;

		$numeric = array_map( function ( $v ) { return null === $v ? null : (float) $v; }, $values );
		$present = array_filter( $numeric, function ( $v ) { return null !== $v; } );
		if ( ! $present ) { return null; }
		$min = min( 0, min( $present ) );
		$max = max( $present );
		if ( $max <= $min ) { $max = $min + 1; }

		$img = imagecreatetruecolor( $w, $h );
		imageantialias( $img, true );
		$white = imagecolorallocate( $img, 255, 255, 255 );
		$grid  = imagecolorallocate( $img, 230, 230, 232 );
		$axis  = imagecolorallocate( $img, 120, 120, 128 );
		list( $r, $g, $b ) = self::hex_to_rgb( $color );
		$line_color = imagecolorallocate( $img, $r, $g, $b );
		imagefill( $img, 0, 0, $white );

		if ( $title ) {
			$font = 4;
			$tw   = imagefontwidth( $font ) * strlen( $title );
			$tx   = max( 0, (int) ( ( $w - $tw ) / 2 ) );
			imagestring( $img, $font, $tx, 4, $title, $axis );
		}

		// Horizontal gridlines + y-axis min/max labels.
		for ( $i = 0; $i <= 4; $i++ ) {
			$y = $pad_t + $plot_h - ( $i / 4 ) * $plot_h;
			imageline( $img, $pad_l, (int) $y, $w - $pad_r, (int) $y, $grid );
			$val = $min + ( $i / 4 ) * ( $max - $min );
			imagestring( $img, 2, 2, (int) $y - 6, self::format_axis_value( $val, $format ), $axis );
		}

		// The line itself -- points with a null value are simply skipped (spanGaps-equivalent),
		// matching how the Dashboard's own Chart.js widget treats a day with no data.
		$prev = null;
		for ( $i = 0; $i < $n; $i++ ) {
			if ( null === $numeric[ $i ] ) { $prev = null; continue; }
			$x = $pad_l + ( $n > 1 ? ( $i / ( $n - 1 ) ) * $plot_w : 0 );
			$y = $pad_t + $plot_h - ( ( $numeric[ $i ] - $min ) / ( $max - $min ) ) * $plot_h;
			if ( null !== $prev ) {
				imagesetthickness( $img, 2 );
				imageline( $img, (int) $prev[0], (int) $prev[1], (int) $x, (int) $y, $line_color );
			}
			$prev = array( $x, $y );
		}

		// First/middle/last date labels along the x-axis -- enough to orient the reader without
		// crowding, regardless of whether this covers 7 days or several years.
		foreach ( array( 0, (int) floor( ( $n - 1 ) / 2 ), $n - 1 ) as $i ) {
			$x = $pad_l + ( $n > 1 ? ( $i / ( $n - 1 ) ) * $plot_w : 0 );
			imagestring( $img, 1, (int) $x - 20, $h - $pad_b + 10, esc_html( $labels[ $i ] ?? '' ), $axis );
		}

		ob_start();
		imagepng( $img );
		$png = ob_get_clean();
		imagedestroy( $img );
		return $png;
	}

	private static function hex_to_rgb( $hex ) {
		$hex = ltrim( $hex, '#' );
		if ( 6 !== strlen( $hex ) ) { return array( 9, 100, 118 ); } // #096476 fallback
		return array( hexdec( substr( $hex, 0, 2 ) ), hexdec( substr( $hex, 2, 2 ) ), hexdec( substr( $hex, 4, 2 ) ) );
	}

	private static function format_axis_value( $val, $format ) {
		if ( 'percent' === $format ) { return round( $val ) . '%'; }
		if ( 'currency' === $format ) { return number_format_i18n( $val, 0 ); }
		return (string) round( $val );
	}
}

new WCDE_Reports_Chart();
