<?php
/**
 * WCDE Cache — purge translated (multilingual) URLs when a product's cache is cleared.
 *
 * Problem it solves: cache plugins purge a product's BASE permalink on save, but
 * multilingual plugins (TranslatePress) serve each language at its own URL
 * (/en/…, /de/…) which stay stale. This flushes those translated URLs too.
 *
 * Extensible: add support for more cache plugins by adding a flush_* method and
 * calling it from purge_urls().
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class WCDE_Cache {

	public function __construct() {
		add_action( 'w3tc_flush_post', array( $this, 'on_flush_post' ), 20 );
		add_action( 'woocommerce_after_product_object_save', array( $this, 'on_product_save' ), 20 );
	}

	public function on_product_save( $product ) {
		if ( $product instanceof WC_Product ) {
			$this->on_flush_post( $product->get_id() );
		}
	}

	public function on_flush_post( $post_id ) {
		if ( ! $post_id || 'product' !== get_post_type( $post_id ) ) { return; }
		foreach ( $this->translated_urls( (int) $post_id ) as $url ) {
			$this->purge_urls( $url );
		}
	}

	/**
	 * Real translated URLs for a product across all languages (respects translated slugs).
	 * Currently TranslatePress; add other multilingual plugins here.
	 */
	private function translated_urls( $post_id ) {
		$urls = array();
		if ( class_exists( 'TRP_Translate_Press' ) ) {
			$trp      = TRP_Translate_Press::get_trp_instance();
			$conv     = $trp->get_component( 'url_converter' );
			$settings = get_option( 'trp_settings', array() );
			$base     = get_permalink( $post_id );
			if ( $base && ! empty( $settings['translation-languages'] ) ) {
				$default = $settings['default-language'] ?? 'et_EE';
				foreach ( $settings['translation-languages'] as $lang ) {
					if ( $lang === $default ) { continue; } // base handled by the cache plugin itself
					$u = $conv->get_url_for_language( $lang, $base );
					if ( $u ) { $urls[] = $u; }
				}
			}
		}
		return array_unique( $urls );
	}

	/**
	 * Purge one URL across all detected cache layers.
	 * Add more layers (Cloudflare, LiteSpeed, WP Rocket…) as needed.
	 */
	private function purge_urls( $url ) {
		// W3TC — per-URL page-cache flush.
		if ( function_exists( 'w3tc_flush_url' ) ) {
			w3tc_flush_url( $url );
		}
		// Cloudflare per-URL purge — added in a later step once we wire CF credentials.
		// LiteSpeed — do_action( 'litespeed_purge_url', $url );
	}
}

new WCDE_Cache();