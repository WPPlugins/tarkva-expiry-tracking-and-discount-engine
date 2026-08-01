<?php
/**
 * WCDE Review Request — an occasional, dismissible prompt asking for a wp.org review, plus a
 * permanent quiet link on the License tab.
 *
 * Deliberately gated on REAL use, not on install date alone: the prompt only appears once the store
 * has been running this plugin for a while AND actually has expiry-tracked products. A merchant who
 * installed it and never configured anything has nothing to review, and asking them anyway is the
 * behaviour that earns a one-star "stop nagging me".
 *
 * The review link does NOT pre-select a star rating. A pre-filled 5-star URL is common practice but
 * it nudges the outcome, and wp.org treats review manipulation as grounds for removing a plugin
 * from the directory — not worth the risk for a slightly higher average.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class WCDE_Review_Request {

	const STATE_OPTION = 'wcde_review_prompt';   // array: snooze_until (int), never (bool)
	const SINCE_OPTION = 'wcde_review_since';    // first admin load that could have shown it

	/** Days of use before asking at all, and how long "Maybe later" defers for. */
	const MIN_DAYS   = 14;
	const SNOOZE_DAYS = 30;

	const REVIEW_URL = 'https://wordpress.org/support/plugin/tarkva-expiry-tracking-and-discount-engine/reviews/';

	public function __construct() {
		add_action( 'admin_init', array( __CLASS__, 'record_first_seen' ) );
		add_action( 'admin_notices', array( __CLASS__, 'maybe_render_notice' ) );
		add_action( 'admin_post_wcde_review_dismiss', array( __CLASS__, 'handle_dismiss' ) );
	}

	/**
	 * add_option() never overwrites, so this lands once and then costs nothing. Set from the admin
	 * side rather than an activation hook on purpose: updating an already-active plugin doesn't
	 * re-fire activation hooks, so an existing install would otherwise never get a start date and
	 * would be prompted immediately on update.
	 */
	public static function record_first_seen() {
		add_option( self::SINCE_OPTION, time(), '', false );
	}

	private static function state() {
		$s = get_option( self::STATE_OPTION, array() );
		return wp_parse_args( is_array( $s ) ? $s : array(), array( 'snooze_until' => 0, 'never' => false ) );
	}

	/** Every condition that must hold before a merchant is asked anything. */
	private static function should_ask() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { return false; }

		$state = self::state();
		if ( ! empty( $state['never'] ) ) { return false; }
		if ( (int) $state['snooze_until'] > time() ) { return false; }

		$since = (int) get_option( self::SINCE_OPTION, 0 );
		if ( ! $since || ( time() - $since ) < ( self::MIN_DAYS * DAY_IN_SECONDS ) ) { return false; }

		// Real use, not just presence — no tracked products means nothing to have an opinion about.
		return (bool) WCDE_Batch_Store::tracked_product_ids();
	}

	/** Only where a merchant using this plugin actually works — not every admin screen. */
	private static function on_relevant_screen() {
		if ( ! function_exists( 'get_current_screen' ) ) { return false; }
		$screen = get_current_screen();
		if ( ! $screen ) { return false; }
		return 'product_page_wcde' === $screen->id
			|| ( 'edit' === $screen->base && 'product' === $screen->post_type );
	}

	private static function dismiss_url( $how ) {
		return wp_nonce_url(
			add_query_arg(
				array( 'action' => 'wcde_review_dismiss', 'how' => $how ),
				admin_url( 'admin-post.php' )
			),
			'wcde_review_dismiss'
		);
	}

	public static function maybe_render_notice() {
		if ( ! self::on_relevant_screen() || ! self::should_ask() ) { return; }

		echo '<div class="notice notice-info"><p>';
		echo esc_html__( 'Enjoying Expiry Tracking and Discount Engine? A short review helps other stores find it.', 'tarkva-expiry-tracking-and-discount-engine' );
		echo '</p><p>';
		printf(
			'<a class="button button-primary" href="%s" target="_blank" rel="noopener">%s</a> ',
			esc_url( self::REVIEW_URL ),
			esc_html__( 'Leave a review', 'tarkva-expiry-tracking-and-discount-engine' )
		);
		printf(
			'<a class="button" href="%s">%s</a> ',
			esc_url( self::dismiss_url( 'later' ) ),
			esc_html__( 'Maybe later', 'tarkva-expiry-tracking-and-discount-engine' )
		);
		printf(
			'<a class="button-link" href="%s">%s</a>',
			esc_url( self::dismiss_url( 'never' ) ),
			esc_html__( 'Don\'t ask again', 'tarkva-expiry-tracking-and-discount-engine' )
		);
		echo '</p></div>';
	}

	/**
	 * Writes state, so it needs a capability check AND a nonce even though it is reached by a link —
	 * a GET that quietly writes is CSRF-able via a crafted URL.
	 */
	public static function handle_dismiss() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'tarkva-expiry-tracking-and-discount-engine' ) );
		}
		check_admin_referer( 'wcde_review_dismiss' );

		$how   = isset( $_GET['how'] ) ? sanitize_key( wp_unslash( $_GET['how'] ) ) : 'later';
		$state = self::state();

		if ( 'never' === $how ) {
			$state['never'] = true;
		} else {
			$state['snooze_until'] = time() + ( self::SNOOZE_DAYS * DAY_IN_SECONDS );
		}
		update_option( self::STATE_OPTION, $state, false );

		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'edit.php?post_type=product&page=wcde' ) );
		exit;
	}

	/**
	 * The always-available version for the License tab's Support section — no timing gate and no
	 * dismissal, since nothing here interrupts anyone. Prints rather than returns so the markup
	 * stays a literal format string.
	 */
	public static function inline_prompt() {
		printf(
			'<p style="max-width:640px">%s</p><p><a class="button" href="%s" target="_blank" rel="noopener">%s</a></p>',
			esc_html__( 'Finding this plugin useful? Reviews genuinely help a small plugin reach the stores that need it.', 'tarkva-expiry-tracking-and-discount-engine' ),
			esc_url( self::REVIEW_URL ),
			esc_html__( 'Leave a review on WordPress.org', 'tarkva-expiry-tracking-and-discount-engine' )
		);
	}
}

if ( is_admin() ) {
	new WCDE_Review_Request();
}
