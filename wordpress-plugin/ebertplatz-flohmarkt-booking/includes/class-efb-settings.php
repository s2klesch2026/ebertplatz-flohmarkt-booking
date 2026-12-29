<?php
defined( 'ABSPATH' ) || exit;

class EFB_Settings {
	const MODES = array( 'demo', 'sandbox', 'live' );

	public static function defaults() {
		return array(
			'enabled'        => 0,
			'event_name'     => 'Flohmarkt am Ebertplatz',
			'event_place'    => 'Ebertplatz, Köln',
			'event_date'     => '',
			'event_start'    => '11:00',
			'event_end'      => '16:00',
			'opens_at'       => '',
			'closes_at'      => '',
			'price_2'        => 1500,
			'price_3'        => 2250,
			'deposit'        => 1000,
			'mode'           => 'demo',
			'sandbox_id'     => '',
			'sandbox_secret' => '',
			'live_id'        => '',
			'live_secret'    => '',
			'rules_url'      => '',
			'privacy_url'    => '',
			'plan_url'       => '',
			'contact_email'  => '',
			'team_email'     => '',
			'mail_note'      => '',
		);
	}

	public static function all() {
		$saved = get_option( 'efb_settings', array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/** Konstanten in wp-config.php haben Vorrang: EFB_PAYPAL_LIVE_ID, EFB_PAYPAL_LIVE_SECRET, … */
	public static function credentials( $mode ) {
		$out = array();
		foreach ( array( 'id', 'secret' ) as $part ) {
			$const        = 'EFB_PAYPAL_' . strtoupper( $mode . '_' . $part );
			$out[ $part ] = defined( $const ) ? (string) constant( $const ) : (string) self::get( $mode . '_' . $part );
		}
		return $out;
	}

	/**
	 * Demo, Sandbox und Live haben getrennte Pläne. Testbuchungen belegen also nie echte Stände.
	 */
	public static function event_key( $mode = null, $date = null ) {
		$date = null === $date ? self::get( 'event_date' ) : $date;
		return $date ? $date . ':' . ( $mode ? $mode : self::get( 'mode' ) ) : '';
	}

	private static function local( $value ) {
		if ( ! $value ) {
			return null;
		}
		$date = date_create_immutable( $value, wp_timezone() );
		return $date ? $date : null;
	}

	/** @return array{state:string,opens:?string} state: open|soon|closed */
	public static function booking_state() {
		$s     = self::all();
		$now   = new DateTimeImmutable( 'now', wp_timezone() );
		$start = $s['event_date'] ? self::local( $s['event_date'] . ' ' . ( $s['event_start'] ? $s['event_start'] : '00:00' ) ) : null;
		$opens = self::local( $s['opens_at'] );
		$close = self::local( $s['closes_at'] );

		$ready = $s['enabled'] && $start && $now < $start && EFB_DB::is_ready();
		if ( $ready && 'demo' !== $s['mode'] ) {
			$cred  = self::credentials( $s['mode'] );
			$ready = $cred['id'] && $cred['secret'];
		}
		if ( ! $ready || ( $close && $now >= $close ) ) {
			return array( 'state' => 'closed', 'opens' => null );
		}
		if ( $opens && $now < $opens ) {
			return array( 'state' => 'soon', 'opens' => self::german( 'j. F Y, H:i', $opens ) . ' Uhr' );
		}
		return array( 'state' => 'open', 'opens' => null );
	}

	/** Immer deutsch, auch wenn WordPress auf Englisch läuft. */
	private static function german( $format, $date ) {
		return strtr(
			$date->format( $format ),
			array(
				'Monday' => 'Montag', 'Tuesday' => 'Dienstag', 'Wednesday' => 'Mittwoch', 'Thursday' => 'Donnerstag', 'Friday' => 'Freitag', 'Saturday' => 'Samstag', 'Sunday' => 'Sonntag',
				'January' => 'Januar', 'February' => 'Februar', 'March' => 'März', 'May' => 'Mai', 'June' => 'Juni', 'July' => 'Juli', 'October' => 'Oktober', 'December' => 'Dezember',
			)
		);
	}

	public static function date_label( $date = null ) {
		$date = self::local( null === $date ? self::get( 'event_date' ) : $date );
		return $date ? self::german( 'l, j. F Y', $date ) : '';
	}

	public static function time_label() {
		$start = self::get( 'event_start' );
		$end   = self::get( 'event_end' );
		return $start && $end ? $start . '–' . $end . ' Uhr' : '';
	}

	public static function privacy_url() {
		$url = self::get( 'privacy_url' );
		return $url ? $url : get_privacy_policy_url();
	}

	public static function capability() {
		return apply_filters( 'efb_capability', 'manage_options' );
	}

	/** @return array{0:array,1:string[]} bereinigte Werte und Fehlermeldungen */
	public static function sanitize( $in ) {
		$old    = self::all();
		$new    = $old;
		$errors = array();

		$new['enabled'] = empty( $in['enabled'] ) ? 0 : 1;
		foreach ( array( 'event_name', 'event_place' ) as $key ) {
			$new[ $key ] = sanitize_text_field( $in[ $key ] ?? '' );
		}
		$formats = array(
			'event_date'  => 'Y-m-d',
			'event_start' => 'H:i',
			'event_end'   => 'H:i',
			'opens_at'    => 'Y-m-d\TH:i',
			'closes_at'   => 'Y-m-d\TH:i',
		);
		foreach ( $formats as $key => $format ) {
			$value = trim( (string) ( $in[ $key ] ?? '' ) );
			$date  = $value ? DateTime::createFromFormat( '!' . $format, $value ) : null;
			if ( $value && ( ! $date || $date->format( $format ) !== $value ) ) {
				$errors[] = 'Ein Datum oder eine Uhrzeit war ungültig und wurde nicht übernommen.';
				continue;
			}
			$new[ $key ] = $value;
		}
		foreach ( array( 'price_2', 'price_3', 'deposit' ) as $key ) {
			$value = str_replace( ',', '.', trim( (string) ( $in[ $key ] ?? '' ) ) );
			if ( ! is_numeric( $value ) || $value < 0 || $value > 1000 ) {
				$errors[] = 'Ein Preis war ungültig und wurde nicht übernommen.';
				continue;
			}
			$new[ $key ] = (int) round( $value * 100 );
		}
		if ( in_array( $in['mode'] ?? '', self::MODES, true ) ) {
			$new['mode'] = $in['mode'];
		}
		foreach ( array( 'sandbox', 'live' ) as $mode ) {
			$new[ $mode . '_id' ] = sanitize_text_field( $in[ $mode . '_id' ] ?? '' );
			$secret               = trim( (string) ( $in[ $mode . '_secret' ] ?? '' ) );
			if ( '' !== $secret ) {
				$new[ $mode . '_secret' ] = sanitize_text_field( $secret );
			} elseif ( '' === $new[ $mode . '_id' ] ) {
				$new[ $mode . '_secret' ] = '';
			}
		}
		foreach ( array( 'rules_url', 'privacy_url', 'plan_url' ) as $key ) {
			$new[ $key ] = esc_url_raw( trim( (string) ( $in[ $key ] ?? '' ) ), array( 'http', 'https' ) );
		}
		foreach ( array( 'contact_email', 'team_email' ) as $key ) {
			$value       = trim( (string) ( $in[ $key ] ?? '' ) );
			$new[ $key ] = sanitize_email( $value );
			if ( $value && ! is_email( $value ) ) {
				$errors[] = 'Eine E-Mail-Adresse war ungültig.';
			}
		}
		$new['mail_note'] = sanitize_textarea_field( $in['mail_note'] ?? '' );
		return array( $new, array_unique( $errors ) );
	}
}
