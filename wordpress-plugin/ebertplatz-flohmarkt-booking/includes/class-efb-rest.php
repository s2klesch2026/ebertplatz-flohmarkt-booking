<?php
defined( 'ABSPATH' ) || exit;

class EFB_Rest {
	const NS = 'efb/v1';

	/** Pflichtfelder mit Höchstlänge */
	const FIELDS = array(
		'first_name'  => array( 'Vorname', 100 ),
		'last_name'   => array( 'Nachname', 100 ),
		'email'       => array( 'E-Mail', 190 ),
		'street'      => array( 'Straße', 190 ),
		'postal_code' => array( 'PLZ', 12 ),
		'city'        => array( 'Ort', 100 ),
	);

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		$routes = array(
			'state'         => array( 'GET', 'state' ),
			'reservations'  => array( 'POST', 'reserve' ),
			'booking'       => array( 'POST', 'booking' ),
			'cancel'        => array( 'POST', 'cancel' ),
			'demo/complete' => array( 'POST', 'demo_complete' ),
			'paypal/return' => array( 'GET', 'paypal_return' ),
		);
		foreach ( $routes as $path => $route ) {
			register_rest_route(
				self::NS,
				'/' . $path,
				array(
					'methods'             => $route[0],
					'callback'            => array( __CLASS__, $route[1] ),
					// Öffentlich: Zugriff auf einzelne Buchungen sichert der geheime Schlüssel.
					'permission_callback' => '__return_true',
				)
			);
		}
	}

	private static function send( $data ) {
		$response = new WP_REST_Response( $data );
		$response->header( 'Cache-Control', 'no-store, private, max-age=0' );
		return $response;
	}

	private static function error( $message, $status = 400, $code = 'efb_invalid' ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	public static function state() {
		EFB_DB::expire_holds();
		$s    = EFB_Settings::all();
		$open = EFB_Settings::booking_state();
		$date = $s['event_date'];
		$past = $date && $date < wp_date( 'Y-m-d' );
		return self::send(
			array(
				'state'   => $open['state'],
				'context' => EFB_Settings::event_key(),
				'opens'   => $open['opens'],
				'demo'    => 'live' !== $s['mode'],
				'event'   => array(
					'name'  => $s['event_name'],
					'place' => $s['event_place'],
					'date'  => $past ? '' : EFB_Settings::date_label(),
					'time'  => $past ? '' : EFB_Settings::time_label(),
				),
				'prices'  => array( '2' => (int) $s['price_2'], '3' => (int) $s['price_3'], 'deposit' => (int) $s['deposit'] ),
				'taken'   => $date ? (object) EFB_DB::occupancy( EFB_Settings::event_key() ) : (object) array(),
				'rules'   => $s['rules_url'],
				'privacy' => EFB_Settings::privacy_url(),
				'plan'    => $s['plan_url'],
				'contact' => $s['contact_email'],
			)
		);
	}

	/** Grobe Bremse gegen Skripte. Hinter einem Proxy teilen sich viele Leute eine IP, daher großzügig. */
	private static function rate_limited() {
		$limit = (int) apply_filters( 'efb_rate_limit', 40 );
		// Festes Zeitfenster: Danach beginnt die Zählung neu, egal wie viel vorher los war.
		$key   = 'efb_rl_' . md5( wp_salt() . floor( time() / 600 ) . ( $_SERVER['REMOTE_ADDR'] ?? '' ) ); // phpcs:ignore
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return true;
		}
		set_transient( $key, $count + 1, 10 * MINUTE_IN_SECONDS );
		return false;
	}

	private static function changed() {
		return self::error( 'Der Termin hat sich gerade geändert. Bitte schau dir den Plan noch einmal an.', 409, 'efb_changed' );
	}

	public static function reserve( WP_REST_Request $request ) {
		$state = EFB_Settings::booking_state();
		if ( 'open' !== $state['state'] ) {
			return self::error( 'Die Buchung ist gerade nicht geöffnet.', 403, 'efb_closed' );
		}
		if ( self::rate_limited() ) {
			return self::error( 'Zu viele Versuche. Bitte warte ein paar Minuten.', 429, 'efb_rate' );
		}
		$in = $request->get_json_params();
		if ( ! is_array( $in ) || ! empty( $in['website'] ) ) {
			return self::error( 'Die Anfrage war unvollständig.' );
		}

		$event_key = EFB_Settings::event_key();
		if ( ( $in['context'] ?? '' ) !== $event_key ) {
			return self::changed();
		}

		$ids = $in['stands'] ?? null;
		if ( ! is_array( $ids ) || count( $ids ) < 1 || count( $ids ) > 2 || count( $ids ) !== count( array_filter( $ids, 'is_string' ) ) || count( array_unique( $ids ) ) !== count( $ids ) ) {
			return self::error( 'Bitte wähle einen oder zwei Stände.' );
		}
		$ids     = array_values( $ids );
		$section = null;
		$price   = 0;
		foreach ( $ids as $id ) {
			$stand = EFB_Stands::get( $id );
			if ( ! $stand ) {
				return self::error( 'Diesen Stand gibt es nicht.' );
			}
			if ( null !== $section && $section !== $stand['section'] ) {
				return self::error( 'Zwei Stände müssen im selben Bereich liegen.' );
			}
			$section = $stand['section'];
			$price  += EFB_Stands::price( $stand );
		}

		$data = array();
		foreach ( self::FIELDS as $key => $rule ) {
			$value = is_scalar( $in[ $key ] ?? null ) ? trim( (string) $in[ $key ] ) : '';
			$value = 'email' === $key ? strtolower( $value ) : sanitize_text_field( $value );
			if ( '' === $value || mb_strlen( $value ) > $rule[1] ) {
				return self::error( 'Bitte prüfe das Feld „' . $rule[0] . '“.' );
			}
			$data[ $key ] = $value;
		}
		// Nur prüfen, nie still verändern: Sonst ginge die Bestätigung an jemand anderen.
		if ( ! is_email( $data['email'] ) || sanitize_email( $data['email'] ) !== $data['email'] ) {
			return self::error( 'Bitte prüfe deine E-Mail-Adresse.' );
		}
		$data['phone'] = is_scalar( $in['phone'] ?? null ) ? mb_substr( sanitize_text_field( (string) $in['phone'] ), 0, 50 ) : '';
		if ( empty( $in['accepted'] ) ) {
			return self::error( 'Bitte bestätige die Flohmarktsatzung.' );
		}

		$deposit = (int) EFB_Settings::get( 'deposit' ) * count( $ids );
		if ( (int) ( $in['total'] ?? -1 ) !== $price + $deposit ) {
			return self::error( 'Der Preis hat sich geändert. Bitte lade die Seite neu.', 409, 'efb_price' );
		}

		// Wer im selben Fenster neu anfängt, blockiert sich nicht selbst.
		if ( isset( $in['previous']['ref'], $in['previous']['key'] ) && is_string( $in['previous']['ref'] ) && is_string( $in['previous']['key'] ) ) {
			$previous = EFB_DB::find_by_key( $in['previous']['ref'], $in['previous']['key'] );
			if ( $previous ) {
				EFB_DB::cancel( $previous->id, array( 'held' ), 'Neu begonnen' );
			}
		}

		$mode = substr( $event_key, 11 );
		$data = array_merge(
			$data,
			array(
				'event_key'     => $event_key,
				'mode'          => $mode,
				'page_id'       => absint( $in['page'] ?? 0 ),
				'stand_cents'   => $price,
				'deposit_cents' => $deposit,
				'total_cents'   => $price + $deposit,
			)
		);
		$hold = EFB_DB::exclusive(
			$data['email'] . $event_key,
			5,
			static function () use ( $data, $ids ) {
				if ( EFB_DB::active_holds_for( $data['email'], $data['event_key'] ) >= 2 ) {
					return self::error( 'Für diese E-Mail-Adresse laufen schon zwei Reservierungen. Bitte schließe sie ab oder warte 10 Minuten.', 429, 'efb_holds' );
				}
				return EFB_DB::hold( $data, $ids );
			}
		);
		if ( null === $hold ) {
			return self::error( 'Gerade ist viel los. Bitte versuch es noch einmal.', 503, 'efb_busy' );
		}
		if ( is_wp_error( $hold ) ) {
			return $hold;
		}
		$booking = $hold['booking'];
		$key     = $hold['key'];

		// Hat das Team den Termin in genau diesem Moment geändert?
		wp_cache_delete( 'efb_settings', 'options' );
		if ( $booking->event_key !== EFB_Settings::event_key() ) {
			EFB_DB::cancel( $booking->id, array( 'held' ), 'Termin wurde geändert' );
			return self::changed();
		}

		if ( 'demo' === $mode ) {
			$url = self::page_url( $booking, $key, array( 'efb_step' => 'demo' ) );
		} else {
			$order = EFB_PayPal::create_order(
				$booking,
				add_query_arg( array( 'ref' => $booking->ref, 'key' => $key ), rest_url( self::NS . '/paypal/return' ) ),
				self::page_url( $booking, $key, array( 'efb_step' => 'cancel' ) )
			);
			if ( is_wp_error( $order ) || ! EFB_DB::set_order( $booking->id, $order['id'] ) ) {
				EFB_DB::cancel( $booking->id, array( 'held' ), 'PayPal nicht erreichbar' );
				return is_wp_error( $order ) ? $order : self::error( 'Die Zahlung konnte nicht gestartet werden. Bitte versuch es noch einmal.', 500 );
			}
			$url = $order['url'];
		}
		return self::send( array( 'ref' => $booking->ref, 'key' => $key, 'url' => $url ) );
	}

	/** Immer eine Seite dieser WordPress-Installation, nie eine fremde Adresse. */
	private static function page_url( $booking, $key, $extra = array() ) {
		$url = $booking->page_id ? get_permalink( (int) $booking->page_id ) : '';
		return add_query_arg( array_merge( array( 'efb_ref' => $booking->ref, 'efb_key' => $key ), $extra ), $url ? $url : home_url( '/' ) );
	}

	private static function from_request( WP_REST_Request $request ) {
		$ref = $request['ref'];
		$key = $request['key'];
		$row = is_string( $ref ) && is_string( $key ) ? EFB_DB::find_by_key( $ref, $key ) : null;
		return $row ? $row : self::error( 'Buchung nicht gefunden.', 404, 'efb_missing' );
	}

	private static function describe( $booking ) {
		$date = substr( $booking->event_key, 0, 10 );
		return self::send(
			array(
				'ref'     => $booking->ref,
				'status'  => $booking->status,
				'mode'    => $booking->mode,
				'stands'  => EFB_DB::stand_ids( $booking ),
				'stand'   => (int) $booking->stand_cents,
				'deposit' => (int) $booking->deposit_cents,
				'total'   => (int) $booking->total_cents,
				'name'    => $booking->first_name,
				'email'   => $booking->email,
				'mailed'  => (bool) $booking->mail_customer_at,
				'date'    => EFB_Settings::date_label( $date ),
			)
		);
	}

	public static function booking( WP_REST_Request $request ) {
		EFB_DB::expire_holds();
		$booking = self::from_request( $request );
		return is_wp_error( $booking ) ? $booking : self::describe( $booking );
	}

	public static function cancel( WP_REST_Request $request ) {
		$booking = self::from_request( $request );
		if ( is_wp_error( $booking ) ) {
			return $booking;
		}
		EFB_DB::cancel( $booking->id, array( 'held' ), 'Selbst abgebrochen' );
		return self::describe( EFB_DB::find( $booking->id ) );
	}

	public static function demo_complete( WP_REST_Request $request ) {
		$booking = self::from_request( $request );
		if ( is_wp_error( $booking ) ) {
			return $booking;
		}
		if ( 'demo' !== $booking->mode || 'demo' !== EFB_Settings::get( 'mode' ) ) {
			return self::error( 'Der Demo-Modus ist nicht aktiv.', 403, 'efb_no_demo' );
		}
		EFB_Payment::complete_demo( $booking );
		return self::describe( EFB_DB::find( $booking->id ) );
	}

	public static function paypal_return( WP_REST_Request $request ) {
		$booking = self::from_request( $request );
		$url     = home_url( '/' );
		if ( ! is_wp_error( $booking ) ) {
			$order = (string) $request['token'];
			if ( 'demo' !== $booking->mode && $booking->paypal_order_id && hash_equals( $booking->paypal_order_id, $order ) ) {
				EFB_Payment::complete( $booking );
			}
			$url = self::page_url( $booking, (string) $request['key'] );
		}
		$response = new WP_REST_Response( null, 303 );
		$response->header( 'Location', $url );
		$response->header( 'Cache-Control', 'no-store, private' );
		$response->header( 'Referrer-Policy', 'no-referrer' );
		return $response;
	}
}
