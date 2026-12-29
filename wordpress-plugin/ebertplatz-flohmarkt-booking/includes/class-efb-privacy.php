<?php
defined( 'ABSPATH' ) || exit;

/** Anbindung an Werkzeuge → Personenbezogene Daten exportieren / löschen. */
class EFB_Privacy {
	public static function init() {
		add_filter(
			'wp_privacy_personal_data_exporters',
			static function ( $list ) {
				$list['efb'] = array( 'exporter_friendly_name' => 'Flohmarkt-Buchungen', 'callback' => array( __CLASS__, 'export' ) );
				return $list;
			}
		);
		add_filter(
			'wp_privacy_personal_data_erasers',
			static function ( $list ) {
				$list['efb'] = array( 'eraser_friendly_name' => 'Flohmarkt-Buchungen', 'callback' => array( __CLASS__, 'erase' ) );
				return $list;
			}
		);
	}

	private static function rows( $email ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . EFB_DB::bookings() . ' WHERE email = %s', strtolower( trim( $email ) ) ) );
	}

	public static function export( $email ) {
		$items = array();
		foreach ( self::rows( $email ) as $row ) {
			$data = array();
			foreach ( array( 'ref' => 'Buchung', 'event_key' => 'Termin', 'stand_ids' => 'Stände', 'status' => 'Status', 'first_name' => 'Vorname', 'last_name' => 'Nachname', 'email' => 'E-Mail', 'phone' => 'Telefon', 'street' => 'Straße', 'postal_code' => 'PLZ', 'city' => 'Ort', 'paypal_order_id' => 'PayPal-Bestellung', 'created_at' => 'Angelegt (UTC)' ) as $key => $label ) {
				$data[] = array( 'name' => $label, 'value' => (string) $row->$key );
			}
			$data[]  = array( 'name' => 'Betrag', 'value' => EFB_Stands::euro( $row->total_cents ) );
			$items[] = array( 'group_id' => 'efb', 'group_label' => 'Flohmarkt-Buchungen', 'item_id' => 'efb-' . $row->id, 'data' => $data );
		}
		return array( 'data' => $items, 'done' => true );
	}

	public static function erase( $email ) {
		global $wpdb;
		$removed  = false;
		$retained = false;
		foreach ( self::rows( $email ) as $row ) {
			$upcoming = substr( $row->event_key, 0, 10 ) >= wp_date( 'Y-m-d' );
			if ( in_array( $row->status, array( 'held', 'capturing', 'review' ), true ) || ( 'paid' === $row->status && $upcoming ) ) {
				$retained = true;
				continue;
			}
			$wpdb->update( EFB_DB::bookings(), EFB_DB::ANONYMOUS, array( 'id' => $row->id ) );
			$removed = true;
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => $retained ? array( 'Offene und bevorstehende Flohmarkt-Buchungen wurden behalten.' ) : array(),
			'done'           => true,
		);
	}
}
