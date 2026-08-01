<?php
/**
 * WCDE Pro bridge — license key storage/UI and the "PRO" admin badge.
 *
 * wcde_is_pro() defaults to FALSE here; only the separate Pro add-on (sold outside wp.org) flips
 * it via the 'wcde_is_pro' filter, by reading the status this file stores after a real check.
 *
 * Validation goes through a proxy on tarkva.com.
 *
 * recheck() (the daily cron) tolerates a run of technical failures before changing a valid
 * license's status, so a brief tarkva.com outage doesn't look like a license problem to a
 * correctly-licensed customer. A genuine rejection from a reachable server is still immediate.
 * activate() always reports its real result immediately — it's a deliberate, on-demand action.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

if ( ! defined( 'WCDE_LICENSE_API_BASE' ) ) { define( 'WCDE_LICENSE_API_BASE', 'https://tarkva.com' ); }
if ( ! defined( 'WCDE_LICENSE_PRODUCT_ID' ) ) { define( 'WCDE_LICENSE_PRODUCT_ID', 28728 ); }

function wcde_is_pro() {
	return (bool) apply_filters( 'wcde_is_pro', false );
}

class WCDE_Pro {

	const KEY_OPTION        = 'wcde_license_key';
	const STATUS_OPTION     = 'wcde_license_status'; // 'valid' | 'expired' | 'error' | ''
	const DETAIL_OPTION     = 'wcde_license_detail';
	const CHECKED_OPTION    = 'wcde_license_checked_at';
	const FAIL_COUNT_OPTION = 'wcde_license_fail_count';
	const CRON_HOOK         = 'wcde_cron_license_check';

	public static function store_url() {
		return apply_filters( 'wcde_store_url', 'https://tarkva.com' );
	}

	/** Separate from store_url() — that one still needs to return the bare root for the
	 *  account-downloads URL below. */
	public static function pro_page_url() {
		return apply_filters( 'wcde_pro_page_url', 'https://tarkva.com/expiry-tracking-and-discount-engine-pro/' );
	}

	/**
	 * A paid, currently-valid license is on file, but nothing answered the 'wcde_is_pro' filter —
	 * i.e. the Pro add-on isn't installed or isn't activated on this site.
	 *
	 * This is a THIRD state, distinct from both "free user" and "Pro running". Without it the UI
	 * treats a paying customer exactly like someone who never bought: every locked field advertises
	 * a purchase they already made, with nothing explaining why the features are still missing.
	 * Inferred rather than detected, so the free plugin still needs no knowledge of the add-on.
	 */
	public static function addon_missing() {
		return '' !== self::key() && 'valid' === self::status() && ! wcde_is_pro();
	}

	/**
	 * Vivid/opaque when Pro isn't active — it's doing real advertising work for a free user looking
	 * at a disabled field. Visibly muted once Pro IS active — reads as "quietly working for you,"
	 * not a nag every paying customer sees on every tab forever. In the addon_missing() state it
	 * stays vivid (the feature genuinely is unavailable) but carries a hover title saying why, so
	 * it reads as "not installed", not "not bought".
	 *
	 * `display` and `opacity` are carried by the .wcde-pro-badge class (WCDE_Admin_UI::
	 * menu_color_css()), not by this inline style: the badge is printed through wp_kses(), which
	 * filters a style attribute against WordPress's own allowed-CSS-property list — and that list
	 * contains neither. Left inline they would be silently dropped, leaving the badge full-width
	 * and un-dimmed. Every property kept below IS on that list.
	 */
	public static function badge( $label = 'PRO' ) {
		$class = 'wcde-pro-badge' . ( wcde_is_pro() ? ' wcde-pro-badge-active' : '' );
		$title = self::addon_missing()
			? __( 'Your license is active, but the Pro add-on is not installed on this site.', 'tarkva-expiry-tracking-and-discount-engine' )
			: '';
		return ' <span class="' . esc_attr( $class ) . '"'
			. ( '' !== $title ? ' title="' . esc_attr( $title ) . '"' : '' )
			. ' style="margin-left:6px;padding:1px 7px;'
			. 'font-size:10px;font-weight:700;letter-spacing:.05em;line-height:1.7;border-radius:3px;'
			. 'background:#096476;color:#fff;vertical-align:middle;text-transform:uppercase;">'
			. esc_html( $label ) . '</span>';
	}

	/** Shared by the License tab and the admin notice, so one condition drives both messages. */
	public static function addon_missing_message() {
		return sprintf(
			/* translators: %s: URL of the customer's account downloads page */
			__( 'Your license is valid, but the <strong>Tarkva - Expiry Tracking and Discount Engine PRO</strong> plugin is not installed on this site yet. Log in at <a href="%s" target="_blank" rel="noopener">tarkva.com</a> and open <strong>Downloads</strong> to get the plugin file, then install and activate it here.', 'tarkva-expiry-tracking-and-discount-engine' ),
			esc_url( trailingslashit( self::store_url() ) . 'my-account/downloads/' )
		);
	}

	public static function key()        { return (string) get_option( self::KEY_OPTION, '' ); }
	public static function status()     { return (string) get_option( self::STATUS_OPTION, '' ); }
	public static function detail()     { return get_option( self::DETAIL_OPTION, array() ); }
	public static function checked_at() { return (string) get_option( self::CHECKED_OPTION, '' ); }

	public static function mask( $key ) {
		$key = (string) $key;
		if ( strlen( $key ) <= 4 ) { return $key ? str_repeat( '•', strlen( $key ) ) : ''; }
		return str_repeat( '•', max( 4, strlen( $key ) - 4 ) ) . substr( $key, -4 );
	}

	private static function api_base()   { return untrailingslashit( apply_filters( 'wcde_license_api_base', WCDE_LICENSE_API_BASE ) ); }
	private static function product_id() { return (int) apply_filters( 'wcde_license_product_id', WCDE_LICENSE_PRODUCT_ID ); }
	private static function configured() { return '' !== self::api_base(); }

	/** @return array{ok:bool, http_code:int, data:array, message:string} */
	private static function call( $action, $key ) {
		if ( ! self::configured() ) {
			return array( 'ok' => false, 'http_code' => 0, 'data' => array(), 'message' => __( 'License API is not configured yet.', 'tarkva-expiry-tracking-and-discount-engine' ) );
		}
		$url = self::api_base() . '/wp-json/tarkva/v1/license/' . $action . '/' . rawurlencode( $key ) . '?product_id=' . self::product_id();
		$response = wp_remote_get( $url, array( 'timeout' => 12 ) );

		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'http_code' => 0, 'data' => array(), 'message' => $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) ) {
			return array( 'ok' => false, 'http_code' => $code, 'data' => array(), 'message' => __( 'Unexpected response from the license server.', 'tarkva-expiry-tracking-and-discount-engine' ) );
		}
		if ( $code < 200 || $code >= 300 ) {
			/* translators: %d: HTTP status code */
			$msg = $body['message'] ?? sprintf( __( 'License server returned HTTP %d.', 'tarkva-expiry-tracking-and-discount-engine' ), $code );
			return array( 'ok' => false, 'http_code' => $code, 'data' => $body, 'message' => (string) $msg );
		}
		return array( 'ok' => true, 'http_code' => $code, 'data' => $body, 'message' => '' );
	}

	private static function extract_license( array $data ) {
		if ( isset( $data['data'] ) && is_array( $data['data'] ) ) { return $data['data']; }
		return $data;
	}

	private static function store_result( $key, array $result ) {
		$lic                = $result['ok'] ? self::extract_license( $result['data'] ) : array();
		$has_error_shape    = isset( $lic['errors'] ) || isset( $lic['error_data'] );
		$looks_like_license = isset( $lic['licenseKey'] ) || isset( $lic['license_key'] );

		if ( $result['ok'] && $looks_like_license && ! $has_error_shape ) {
			$exp    = $lic['expiresAt'] ?? ( $lic['expires_at'] ?? null );
			$status = 'valid';
			if ( $exp && strtotime( (string) $exp ) && strtotime( (string) $exp ) < time() ) { $status = 'expired'; }
			update_option( self::KEY_OPTION, $key );
			update_option( self::STATUS_OPTION, $status );
			update_option( self::DETAIL_OPTION, $lic );
		} else {
			update_option( self::STATUS_OPTION, 'error' );
			update_option( self::DETAIL_OPTION, array( 'error' => $has_error_shape ? __( 'License not found or invalid.', 'tarkva-expiry-tracking-and-discount-engine' ) : ( $result['message'] ?: __( 'Unrecognized response from the license server.', 'tarkva-expiry-tracking-and-discount-engine' ) ) ) );
		}
		update_option( self::CHECKED_OPTION, current_time( 'mysql' ) );
		update_option( self::FAIL_COUNT_OPTION, 0 );
	}

	public static function activate( $key ) {
		$key = sanitize_text_field( wp_unslash( $key ) );
		if ( '' === $key ) { return __( 'Enter a license key.', 'tarkva-expiry-tracking-and-discount-engine' ); }
		$result = self::call( 'activate', $key );
		self::store_result( $key, $result );
		/* translators: %s: the failure reason returned by the license server */
		return $result['ok'] ? __( 'License activated.', 'tarkva-expiry-tracking-and-discount-engine' ) : sprintf( __( 'Activation failed: %s', 'tarkva-expiry-tracking-and-discount-engine' ), $result['message'] );
	}

	public static function deactivate() {
		$key = self::key();
		if ( '' !== $key ) { self::call( 'deactivate', $key ); } // best-effort
		delete_option( self::KEY_OPTION );
		delete_option( self::STATUS_OPTION );
		delete_option( self::DETAIL_OPTION );
		delete_option( self::CHECKED_OPTION );
		delete_option( self::FAIL_COUNT_OPTION );
	}

	private static function grace_failures() {
		return max( 1, (int) apply_filters( 'wcde_license_grace_failures', 5 ) );
	}

	public static function recheck() {
		$key = self::key();
		if ( '' === $key ) { return; }

		$result = self::call( 'validate', $key );
		if ( $result['ok'] ) { self::store_result( $key, $result ); return; }

		$technical_failure = ( 0 === $result['http_code'] || $result['http_code'] >= 500 );
		if ( ! $technical_failure ) { self::store_result( $key, $result ); return; }

		$fails = (int) get_option( self::FAIL_COUNT_OPTION, 0 ) + 1;
		update_option( self::FAIL_COUNT_OPTION, $fails );
		if ( $fails >= self::grace_failures() ) { self::store_result( $key, $result ); }
	}

	public static function features() {
		return array(
			__( 'Stock &amp; velocity intelligence — choose whether slow/overstocked items discount earlier (or comfortable sellers later), or simply get a bigger/smaller discount, with your own limits', 'tarkva-expiry-tracking-and-discount-engine' ),
			__( 'Cart price-split — full price above the discounted batch quantity (revenue protection)', 'tarkva-expiry-tracking-and-discount-engine' ),
			__( 'Advanced notices — general/cart reminders, quantity display, and a live countdown timer to the sellable deadline (your own position and color)', 'tarkva-expiry-tracking-and-discount-engine' ),
			__( 'Scheduled &amp; automated backups, with a configurable retention window', 'tarkva-expiry-tracking-and-discount-engine' ),
			__( 'Bulk CSV import — apply batch and expiry data across many products from one file', 'tarkva-expiry-tracking-and-discount-engine' ),
			__( 'Deeper reporting — revenue, discounted-amount, and profit-margin figures across the Overview, Rankings, and trend-chart views, plus one-click Excel (.xlsx) exports with a built-in chart, on demand or attached to your scheduled email summary', 'tarkva-expiry-tracking-and-discount-engine' ),
			__( 'Instant price recompute the moment stock changes, plus automatic page-cache clearing (including Cloudflare) — if your site caches pages to load faster, this makes sure the price shoppers see is never the old, cached one', 'tarkva-expiry-tracking-and-discount-engine' ),
			__( 'Priority customer support and configuration assistance', 'tarkva-expiry-tracking-and-discount-engine' ),
		);
	}
}

/**
 * Tells a paying customer why Pro features are still locked. Without this the only place saying so
 * is the License tab itself, so a customer who never opens that tab sees nothing but PRO badges on
 * a license they already paid for.
 *
 * Scoped to the screens where it is actionable — this plugin's own pages and the Plugins screen —
 * rather than every admin page, since the condition persists until the add-on is installed and a
 * site-wide notice would become a permanent nag.
 */
add_action( 'admin_notices', function () {
	if ( ! WCDE_Pro::addon_missing() || ! function_exists( 'get_current_screen' ) ) { return; }
	$screen = get_current_screen();
	$where  = $screen ? $screen->id : '';
	if ( 'plugins' !== $where && false === strpos( $where, 'page=wcde' ) && 'product_page_wcde' !== $where ) { return; }
	echo '<div class="notice notice-warning"><p>' . wp_kses( WCDE_Pro::addon_missing_message(), wcde_notice_allowed_html() ) . '</p></div>';
} );

add_action( 'init', function () {
	if ( ! wp_next_scheduled( WCDE_Pro::CRON_HOOK ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', WCDE_Pro::CRON_HOOK );
	}
} );
add_action( WCDE_Pro::CRON_HOOK, array( 'WCDE_Pro', 'recheck' ) );
register_deactivation_hook( __FILE__, function () { wp_clear_scheduled_hook( WCDE_Pro::CRON_HOOK ); } );