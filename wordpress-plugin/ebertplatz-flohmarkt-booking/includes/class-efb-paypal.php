<?php
defined( 'ABSPATH' ) || exit;

/** Dünne Schicht über der PayPal Orders API v2. */
class EFB_PayPal {
	private static function base( $mode ) {
		$url = 'live' === $mode ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';
		return apply_filters( 'efb_paypal_base', $url, $mode );
	}

	/** @return string|WP_Error */
	private static function token( $mode ) {
		$cred = EFB_Settings::credentials( $mode );
		if ( ! $cred['id'] || ! $cred['secret'] ) {
			return new WP_Error( 'efb_paypal_config', 'PayPal ist nicht eingerichtet.' );
		}
		$cache = 'efb_pp_' . md5( $mode . $cred['id'] . $cred['secret'] );
		$token = get_transient( $cache );
		if ( $token ) {
			return $token;
		}
		$res  = wp_remote_post(
			self::base( $mode ) . '/v1/oauth2/token',
			array(
				'timeout' => 15,
				'headers' => array( 'Authorization' => 'Basic ' . base64_encode( $cred['id'] . ':' . $cred['secret'] ) ), // phpcs:ignore
				'body'    => array( 'grant_type' => 'client_credentials' ),
			)
		);
		$json = is_wp_error( $res ) ? null : json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== wp_remote_retrieve_response_code( $res ) || empty( $json['access_token'] ) ) {
			return new WP_Error( 'efb_paypal_auth', 'Anmeldung bei PayPal fehlgeschlagen.' );
		}
		set_transient( $cache, $json['access_token'], max( 60, (int) ( $json['expires_in'] ?? 300 ) - 120 ) );
		return $json['access_token'];
	}

	/**
	 * @return array{code:int,body:array} code 0 = keine verlässliche Antwort
	 */
	private static function call( $mode, $method, $path, $body = null, $request_id = '' ) {
		$token = self::token( $mode );
		if ( is_wp_error( $token ) ) {
			return array( 'code' => 0, 'body' => array(), 'error' => $token->get_error_message() );
		}
		$headers = array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json', 'Prefer' => 'return=representation' );
		if ( $request_id ) {
			$headers['PayPal-Request-Id'] = $request_id; // Macht Wiederholungen ungefährlich.
		}
		$args = array( 'method' => $method, 'timeout' => 25, 'headers' => $headers );
		if ( null !== $body ) {
			$args['body'] = $body;
		}
		$res = wp_remote_request( self::base( $mode ) . $path, $args );
		if ( is_wp_error( $res ) ) {
			return array( 'code' => 0, 'body' => array(), 'error' => $res->get_error_message() );
		}
		$json = json_decode( wp_remote_retrieve_body( $res ), true );
		return array( 'code' => (int) wp_remote_retrieve_response_code( $res ), 'body' => is_array( $json ) ? $json : array() );
	}

	/** @return array{id:string,url:string}|WP_Error */
	public static function create_order( $booking, $return_url, $cancel_url ) {
		$res = self::call(
			$booking->mode,
			'POST',
			'/v2/checkout/orders',
			wp_json_encode(
				array(
					'intent'         => 'CAPTURE',
					'purchase_units' => array(
						array(
							'reference_id' => $booking->ref,
							'custom_id'    => $booking->ref,
							'description'  => mb_substr( EFB_Settings::get( 'event_name' ) . ' – ' . EFB_Stands::label( EFB_DB::stand_ids( $booking ) ), 0, 127 ),
							'amount'       => array(
								'currency_code' => 'EUR',
								'value'         => number_format( $booking->total_cents / 100, 2, '.', '' ),
							),
						),
					),
					'payment_source' => array(
						'paypal' => array(
							'experience_context' => array(
								'brand_name'          => mb_substr( EFB_Settings::get( 'event_name' ), 0, 127 ),
								'locale'              => 'de-DE',
								'shipping_preference' => 'NO_SHIPPING',
								'user_action'         => 'PAY_NOW',
								'return_url'          => $return_url,
								'cancel_url'          => $cancel_url,
							),
						),
					),
				)
			),
			'order-' . $booking->ref
		);
		foreach ( (array) ( $res['body']['links'] ?? array() ) as $link ) {
			if ( in_array( $link['rel'] ?? '', array( 'payer-action', 'approve' ), true ) && ! empty( $res['body']['id'] ) && $res['code'] < 300 ) {
				return array( 'id' => $res['body']['id'], 'url' => $link['href'] );
			}
		}
		return new WP_Error( 'efb_paypal', 'PayPal ist gerade nicht erreichbar. Es wurde nichts abgebucht. Bitte versuch es gleich noch einmal.', array( 'status' => 502 ) );
	}

	public static function capture( $booking ) {
		return self::call( $booking->mode, 'POST', '/v2/checkout/orders/' . rawurlencode( $booking->paypal_order_id ) . '/capture', '{}', 'capture-' . $booking->ref );
	}

	public static function get_order( $booking ) {
		return self::call( $booking->mode, 'GET', '/v2/checkout/orders/' . rawurlencode( $booking->paypal_order_id ) );
	}
}
