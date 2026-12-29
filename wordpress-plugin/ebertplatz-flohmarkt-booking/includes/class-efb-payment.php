<?php
defined( 'ABSPATH' ) || exit;

/** Bringt Buchung und Zahlung zusammen. */
class EFB_Payment {
	/** Rückkehr von PayPal. @return string Status der Buchung danach */
	public static function complete( $booking ) {
		$step = EFB_DB::begin_capture( $booking->id );
		if ( is_wp_error( $step ) ) {
			return 'efb_taken' === $step->get_error_code() ? 'expired' : $booking->status;
		}
		if ( 'go' !== $step ) {
			return $step; // Schon bezahlt, storniert oder ein zweiter Aufruf läuft gerade.
		}
		if ( ! EFB_DB::owns_stands( $booking->id ) ) {
			return self::status( $booking->id );
		}
		return self::settle( $booking, EFB_PayPal::capture( $booking ), true );
	}

	/** Wertet eine PayPal-Antwort aus. Im Zweifel bleibt der Stand belegt. $captured: Antwort auf einen Einzug? */
	private static function settle( $booking, $res, $captured ) {
		$issue = $res['body']['details'][0]['issue'] ?? '';
		if ( 422 === $res['code'] && 'ORDER_ALREADY_CAPTURED' === $issue ) {
			$res = EFB_PayPal::get_order( $booking );
		} elseif ( $captured && 422 === $res['code'] ) {
			// Eindeutige Ablehnung des Einzugs: Es ist kein Geld geflossen. Alles andere bleibt offen.
			EFB_DB::cancel( $booking->id, array( 'capturing', 'review' ), 'PayPal: ' . ( $issue ? $issue : 'abgelehnt' ) );
			return self::status( $booking->id );
		}

		$unit    = $res['body']['purchase_units'][0] ?? array();
		$capture = $unit['payments']['captures'][0] ?? null;
		if ( $res['code'] < 200 || $res['code'] >= 300 || ! $capture ) {
			return self::status( $booking->id ); // Unklar: Der Cron fragt später nach.
		}

		$state = $capture['status'] ?? '';
		if ( in_array( $state, array( 'DECLINED', 'FAILED' ), true ) ) {
			EFB_DB::cancel( $booking->id, array( 'capturing', 'review' ), 'PayPal: ' . $state );
			return self::status( $booking->id );
		}
		if ( 'PENDING' === $state ) {
			return self::status( $booking->id );
		}

		$cents = (int) round( 100 * (float) ( $capture['amount']['value'] ?? 0 ) );
		if ( 'COMPLETED' !== $state || (int) $booking->total_cents !== $cents || 'EUR' !== ( $capture['amount']['currency_code'] ?? '' ) ) {
			EFB_DB::mark_review( $booking->id, sprintf( 'PayPal meldet %s über %s %s', $state, $capture['amount']['value'] ?? '?', $capture['amount']['currency_code'] ?? '' ) );
			return self::status( $booking->id );
		}

		if ( true === EFB_DB::mark_paid( $booking->id, $capture['id'], array( 'capturing', 'review' ) ) ) {
			EFB_Mailer::send_all( $booking->id );
		}
		return self::status( $booking->id );
	}

	private static function status( $id ) {
		$row = EFB_DB::find( $id );
		return $row ? $row->status : 'cancelled';
	}

	public static function complete_demo( $booking ) {
		$step = EFB_DB::begin_capture( $booking->id );
		if ( is_wp_error( $step ) ) {
			return 'expired';
		}
		if ( 'go' === $step && true === EFB_DB::mark_paid( $booking->id, null ) ) {
			EFB_Mailer::send_all( $booking->id );
		}
		return self::status( $booking->id );
	}

	/** Fragt PayPal nach dem wahren Stand und holt den Einzug bei Bedarf nach. */
	public static function reconcile( $booking ) {
		if ( ! in_array( $booking->status, array( 'capturing', 'review' ), true ) ) {
			return $booking->status;
		}
		if ( 'demo' === $booking->mode ) {
			if ( true === EFB_DB::mark_paid( $booking->id, null, array( 'capturing', 'review' ) ) ) {
				EFB_Mailer::send_all( $booking->id );
			}
			return self::status( $booking->id );
		}
		// Nur eine Prüfung zur selben Zeit, und währenddessen ist kein Storno möglich.
		$status = EFB_DB::exclusive(
			'check' . $booking->id,
			0,
			static function () use ( $booking ) {
				return self::check( $booking );
			}
		);
		return $status ? $status : self::status( $booking->id );
	}

	private static function check( $booking ) {
		if ( ! EFB_DB::resume( $booking->id ) ) {
			$status = self::status( $booking->id );
			if ( 'capturing' === $status ) {
				EFB_DB::mark_review( $booking->id, 'Stände und Buchung passen nicht zusammen' );
			}
			return self::status( $booking->id );
		}
		$captured = false;
		$res      = EFB_PayPal::get_order( $booking );
		if ( 200 === $res['code'] && 'APPROVED' === ( $res['body']['status'] ?? '' ) ) {
			// Freigegeben, aber nie eingezogen. Dieselbe Request-ID verhindert doppeltes Abbuchen.
			$res      = EFB_PayPal::capture( $booking );
			$captured = true;
		}
		$status = self::settle( $booking, $res, $captured );
		if ( 'capturing' === $status && 'review' === $booking->status ) {
			EFB_DB::mark_review( $booking->id, $booking->note ); // Weiter unklar: zurück auf die Liste fürs Team.
			return 'review';
		}
		return $status;
	}

	public static function reconcile_open() {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM ' . EFB_DB::bookings() . " WHERE status = 'capturing' AND capture_at < %s ORDER BY COALESCE(checked_at, capture_at), id LIMIT 20", EFB_DB::now( -90 ) )
		);
		foreach ( (array) $rows as $booking ) {
			$status = self::reconcile( $booking );
			if ( 'capturing' === $status && $booking->capture_at < EFB_DB::now( -DAY_IN_SECONDS ) ) {
				EFB_DB::mark_review( $booking->id, 'Seit über 24 Stunden keine klare Antwort von PayPal' );
			}
		}
	}
}
