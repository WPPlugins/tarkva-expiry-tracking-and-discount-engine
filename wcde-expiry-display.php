<?php
/**
 * WCDE Expiry Display — native product-page expiry-date line with configurable, translatable
 * labels for the product-page expiry line.
 *
 * Labels default to i18n-ready English (plugin text domain) and are overridable in
 * Products -> Expiry Display. The configured value is the front-end output, which TranslatePress
 * then translates per language.
 *
 * Front-end output: <div class="wcde-expiry-dates">{label}: <span class="wcde-expiry-date">{date}</span></div>
 *
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class WCDE_Expiry_Display {

	const OPTION = 'wcde_display_settings';

	public function __construct() {
		add_action( 'wp', array( $this, 'register_frontend' ) );
	}

	/* ============================================================
	 * Settings
	 * ============================================================ */

	public static function defaults() {
		return array(
			'enabled'          => 1,
			// One shared position for both types -- best-before and use-by never show at the same
			// time on the same product (a product is one type or the other), so a separate position
			// per type would be unnecessary complexity with no real use case behind it.
			'position'         => 'before_cart_form',
			'bb_label'         => '', // empty -> i18n default
			'ub_label'         => '',
			// Off by default so the date inherits the theme's own text color unless a merchant
			// explicitly opts in. A color input always submits some valid hex (browsers default it
			// to black), so without this gate the first settings save would silently force every
			// site to that default -- "no override" would not be a reachable state.
			'bb_color_enabled' => 0,
			'ub_color_enabled' => 0,
			'bb_color'         => '#000000',
			'ub_color'         => '#000000',
		);
	}
	public static function settings() {
		$s = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $s ) ? $s : array(), self::defaults() );
	}

	/** Configured label if set, else the translatable default. Front-end string -> plugin domain. */
	public static function label_for( $type ) {
		$s = self::settings();
		if ( 'use_by' === $type ) {
			$v = trim( (string) $s['ub_label'] );
			return '' !== $v ? $v : __( 'Use by', 'tarkva-expiry-tracking-and-discount-engine' );
		}
		$v = trim( (string) $s['bb_label'] );
		return '' !== $v ? $v : __( 'Best before', 'tarkva-expiry-tracking-and-discount-engine' );
	}

	/* ============================================================
	 * Front-end
	 * ============================================================ */

	public static function should_show() {
		return true;
	}

	private function grace_for( $type ) {
		$engine = isset( $GLOBALS['wcde_engine'] ) ? $GLOBALS['wcde_engine'] : null;
		return $engine ? $engine->grace_for( $type ) : 0;
	}

	public function register_frontend() {
		if ( is_admin() || ! self::should_show() ) { return; }
		$s = self::settings();
		if ( empty( $s['enabled'] ) ) { return; }

		$map = array(
			'after_title'      => array( 'woocommerce_single_product_summary', 6 ),
			'after_price'      => array( 'woocommerce_single_product_summary', 11 ),
			'before_cart_form' => array( 'woocommerce_before_add_to_cart_form', 5 ),
			'after_cart_form'  => array( 'woocommerce_after_add_to_cart_form', 10 ),
			'before_meta'      => array( 'woocommerce_single_product_summary', 39 ),
		);
		$hook = isset( $map[ $s['position'] ] ) ? $map[ $s['position'] ] : $map['before_cart_form'];
		add_action( $hook[0], array( $this, 'render' ), $hook[1] );

		// Variable products: per-variation line injected into variation data + swapped by JS.
		add_filter( 'woocommerce_available_variation', array( $this, 'variation_data' ), 10, 3 );
		add_action( 'woocommerce_before_add_to_cart_button', array( $this, 'variation_placeholder' ), 20 );
		add_action( 'wp_footer', array( $this, 'variation_js' ) );
		add_action( 'woocommerce_before_single_product', array( $this, 'maybe_warm_variations' ) );
	}

	/**
	 * Pre-warms the batches-table + postmeta cache for every variation of a variable product BEFORE
	 * WooCommerce calls variation_data() once per variation via woocommerce_available_variation --
	 * without this, each variation's build_html() call (WCDE_Expiry_Type::get() + front_batch() ->
	 * get_live_batches() -> get_batches()) is its own uncached lookup, on every product-page view
	 * for a variable product.
	 *
	 * ONLY warms when WooCommerce is actually about to render every variation eagerly in THIS SAME
	 * request -- mirrors WooCommerce's own public, documented woocommerce_ajax_variation_threshold
	 * filter (default 30), the exact same check WooCommerce's own variable-product template uses to
	 * decide between embedding every variation's data on page load vs. deferring to one-at-a-time
	 * AJAX for a product with more variations than that. Above the threshold, only ONE variation is
	 * ever requested, in a SEPARATE later HTTP request this page load can't influence -- warming all
	 * of them here in that case would be wasted queries on exactly the large-variation products that
	 * chose the lazy path to avoid this cost in the first place, so this deliberately does nothing
	 * for that case rather than guessing.
	 */
	public function maybe_warm_variations() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) { return; }
		global $product;
		if ( ! $product instanceof WC_Product || ! $product->is_type( 'variable' ) ) { return; }

		$children = $product->get_children();
		if ( ! $children ) { return; }

		// Own filter, not WooCommerce's 'woocommerce_ajax_variation_threshold': WooCommerce fires that
		// one itself, so firing it here would run every listener's callback an extra time per request
		// for a value only being read. 30 matches WooCommerce's default. Cache-warming only -- a
		// mismatch skips the pre-warm and nothing else; it cannot affect a price or a date.
		$threshold = (int) apply_filters( 'wcde_variation_warm_threshold', 30, $product );
		if ( count( $children ) > $threshold ) { return; }

		_prime_post_caches( $children, false, true );
		WCDE_Batch_Store::warm_batches( $children );
	}

	/** Build the expiry line for any product/variation id. Returns '' if it shouldn't show. */
	private function build_html( $pid ) {
		$type = WCDE_Expiry_Type::get( (int) $pid ); // resolves variation -> parent inheritance
		if ( 'best_before' !== $type && 'use_by' !== $type ) { return ''; }

		$s = self::settings();
		$front = WCDE_Batch_Store::front_batch( (int) $pid, $this->grace_for( $type ) );
		if ( ! $front ) { return ''; }

		$label = self::label_for( $type );
		$date  = ( new DateTime( $front['date'] ) )->format( 'd.m.Y' );

		$color_enabled = 'use_by' === $type ? ! empty( $s['ub_color_enabled'] ) : ! empty( $s['bb_color_enabled'] );
		$color         = 'use_by' === $type ? ( $s['ub_color'] ?? '' ) : ( $s['bb_color'] ?? '' );
		$style         = ( $color_enabled && '' !== $color ) ? ' style="color:' . esc_attr( $color ) . '"' : '';

		return sprintf(
			'<div class="wcde-expiry-dates"%s>%s: <span class="wcde-expiry-date">%s</span></div>',
			$style,
			esc_html( $label ),
			esc_html( $date )
		);
	}

	/** Simple products: server-rendered line at the configured position. */
	public function render() {
		global $product;
		if ( ! $product instanceof WC_Product ) { return; }
		echo wp_kses( $this->build_html( $product->get_id() ), wcde_notice_allowed_html() );
	}

	/** Variable products: attach each variation's line to its data for the JS to swap in. */
	public function variation_data( $data, $product, $variation ) {
		if ( ! self::should_show() ) { return $data; }
		$s = self::settings();
		if ( empty( $s['enabled'] ) ) { return $data; }
		$data['wcde_expiry_html'] = $variation instanceof WC_Product ? $this->build_html( $variation->get_id() ) : '';
		return $data;
	}

	/** Empty container (variable products only) that the JS fills on variation selection. */
	public function variation_placeholder() {
		global $product;
		if ( $product instanceof WC_Product && $product->is_type( 'variable' ) ) {
			echo '<div class="wcde-variation-expiry"></div>';
		}
	}

	public function variation_js() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) { return; }
		wp_register_script( 'wcde-variation-expiry', false, array( 'jquery' ), WCDE_VERSION, true );
		wp_enqueue_script( 'wcde-variation-expiry' );
		wp_add_inline_script( 'wcde-variation-expiry',
			"jQuery(function($){\n"
			. "\t$('.variations_form')\n"
			. "\t\t.on('show_variation', function(e, variation){\n"
			. "\t\t\t$(this).find('.wcde-variation-expiry').html((variation && variation.wcde_expiry_html) ? variation.wcde_expiry_html : '');\n"
			. "\t\t})\n"
			. "\t\t.on('hide_variation', function(){\n"
			. "\t\t\t$(this).find('.wcde-variation-expiry').empty();\n"
			. "\t\t});\n"
			. "});"
		);
	}

}

new WCDE_Expiry_Display();