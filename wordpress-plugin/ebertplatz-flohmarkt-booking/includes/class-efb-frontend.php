<?php
defined( 'ABSPATH' ) || exit;

class EFB_Frontend {
	public static function init() {
		add_shortcode( 'flohmarkt_buchung', array( __CLASS__, 'render' ) );
		add_action( 'template_redirect', array( __CLASS__, 'protect_page' ) );
	}

	/** Seiten mit Buchungsschlüssel in der Adresse nie cachen oder per Referrer weitergeben. */
	public static function protect_page() {
		if ( isset( $_GET['efb_key'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true );
			}
			nocache_headers();
			header( 'Referrer-Policy: no-referrer' );
		}
	}

	/** [flohmarkt_buchung] nutzt die volle Fensterbreite, [flohmarkt_buchung breite="inhalt"] die Spalte des Themes. */
	public static function render( $atts ) {
		$atts = shortcode_atts( array( 'breite' => 'voll' ), $atts, 'flohmarkt_buchung' );
		$ver  = EFB_VERSION . '-' . filemtime( EFB_DIR . 'assets/booking.js' );
		wp_enqueue_script( 'efb-booking', plugins_url( 'assets/booking.js', EFB_FILE ), array(), $ver, true );
		// Schriften müssen im Dokument stehen, der Rest des CSS liegt abgeschirmt im Shadow DOM.
		wp_enqueue_style( 'efb-font', plugins_url( 'assets/font.css', EFB_FILE ), array(), $ver );
		$config = array(
			'api'  => esc_url_raw( rest_url( EFB_Rest::NS ) ),
			'css'  => plugins_url( 'assets/booking.css', EFB_FILE ) . '?ver=' . $ver,
			'page' => (int) get_queried_object_id(),
			'wide' => 'inhalt' !== $atts['breite'],
		);
		return '<div class="efb-booking" data-config="' . esc_attr( wp_json_encode( $config ) ) . '" style="min-height:640px">'
			. '<noscript>Für die Standbuchung muss JavaScript aktiviert sein.</noscript></div>';
	}
}
