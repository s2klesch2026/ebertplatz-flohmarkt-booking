<?php
defined( 'ABSPATH' ) || exit;

/**
 * Buchungen und Belegung.
 *
 * Eine Zeile in efb_slots belegt genau einen Stand bei einem Termin. Der Primärschlüssel
 * (event_key, stand_id) sorgt dafür, dass die Datenbank selbst Doppelbuchungen verhindert.
 *
 * Status einer Buchung:
 *   held      reserviert, wartet auf Zahlung (läuft ab)
 *   capturing Zahlung läuft oder Ergebnis unklar (läuft NICHT ab)
 *   review    muss ein Mensch ansehen (läuft NICHT ab)
 *   paid | expired | cancelled
 */
class EFB_DB {
	const VERSION      = '2';
	const HOLD_SECONDS = 600;

	public static function bookings() {
		global $wpdb;
		return $wpdb->prefix . 'efb_bookings';
	}

	public static function slots() {
		global $wpdb;
		return $wpdb->prefix . 'efb_slots';
	}

	public static function now( $offset = 0 ) {
		return gmdate( 'Y-m-d H:i:s', time() + $offset );
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset  = $wpdb->get_charset_collate();
		$bookings = self::bookings();
		$slots    = self::slots();

		dbDelta(
			"CREATE TABLE $bookings (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ref varchar(12) NOT NULL,
  token_hash char(64) NOT NULL,
  event_key varchar(24) NOT NULL,
  mode varchar(10) NOT NULL,
  page_id bigint(20) unsigned NOT NULL DEFAULT 0,
  stand_ids varchar(40) NOT NULL,
  first_name varchar(100) NOT NULL,
  last_name varchar(100) NOT NULL,
  email varchar(190) NOT NULL,
  phone varchar(50) NOT NULL DEFAULT '',
  street varchar(190) NOT NULL,
  postal_code varchar(12) NOT NULL,
  city varchar(100) NOT NULL,
  stand_cents int(11) NOT NULL,
  deposit_cents int(11) NOT NULL,
  total_cents int(11) NOT NULL,
  status varchar(12) NOT NULL,
  held_until datetime DEFAULT NULL,
  paypal_order_id varchar(64) DEFAULT NULL,
  paypal_capture_id varchar(64) DEFAULT NULL,
  note varchar(255) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  capture_at datetime DEFAULT NULL,
  checked_at datetime DEFAULT NULL,
  paid_at datetime DEFAULT NULL,
  deposit_refunded_at datetime DEFAULT NULL,
  mail_customer_at datetime DEFAULT NULL,
  mail_team_at datetime DEFAULT NULL,
  mail_failed tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY ref (ref),
  UNIQUE KEY paypal_order_id (paypal_order_id),
  UNIQUE KEY paypal_capture_id (paypal_capture_id),
  KEY event_status (event_key,status),
  KEY status_held (status,held_until),
  KEY email (email)
) ENGINE=InnoDB $charset;"
		);
		dbDelta(
			"CREATE TABLE $slots (
  event_key varchar(24) NOT NULL,
  stand_id varchar(8) NOT NULL,
  status varchar(8) NOT NULL,
  booking_id bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY  (event_key,stand_id),
  KEY booking_id (booking_id)
) ENGINE=InnoDB $charset;"
		);

		// Ohne Transaktionen (z. B. MyISAM) wären sichere Reservierungen nicht möglich.
		$engines = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s)',
				$bookings,
				$slots
			)
		);
		$ready   = 2 === count( $engines ) && array( 'innodb' ) === array_values( array_unique( array_map( 'strtolower', $engines ) ) );
		update_option( 'efb_db_ready', $ready ? 1 : 0 );
		update_option( 'efb_db_version', self::VERSION );
	}

	public static function is_ready() {
		return (bool) get_option( 'efb_db_ready' );
	}

	/**
	 * Führt $work in einer Transaktion aus. Gibt $work null zurück oder scheitert eine
	 * Abfrage (z. B. Deadlock), wird alles zurückgerollt und bis zu viermal wiederholt.
	 * Ein WP_Error rollt ebenfalls zurück, wird aber direkt weitergereicht.
	 */
	private static function transaction( $work ) {
		global $wpdb;
		$quiet = $wpdb->suppress_errors( true );
		try {
			for ( $try = 0; $try < 4; $try++ ) {
				if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
					usleep( 50000 );
					continue;
				}
				// wpdb verbindet sich bei Abbrüchen still neu. Dann wäre die Transaktion weg.
				$connection = $wpdb->get_var( 'SELECT CONNECTION_ID()' );
				$result     = $work();
				if ( $wpdb->get_var( 'SELECT CONNECTION_ID()' ) !== $connection ) {
					$result = null;
				}
				if ( is_wp_error( $result ) ) {
					$wpdb->query( 'ROLLBACK' );
					return $result;
				}
				if ( null !== $result && false !== $wpdb->query( 'COMMIT' ) ) {
					return $result;
				}
				$wpdb->query( 'ROLLBACK' );
				usleep( wp_rand( 10000, 60000 ) );
			}
			return new WP_Error( 'efb_db', 'Die Buchung konnte gerade nicht gespeichert werden. Bitte versuch es noch einmal.', array( 'status' => 503 ) );
		} finally {
			$wpdb->suppress_errors( $quiet );
		}
	}

	/**
	 * Lässt $work für denselben Namen nie zweimal gleichzeitig laufen.
	 * @return mixed|null null, wenn die Sperre in $wait Sekunden nicht frei wurde
	 */
	public static function exclusive( $name, $wait, $work ) {
		global $wpdb;
		$lock = 'efb_' . md5( DB_NAME . $wpdb->prefix . $name );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, $wait ) ) ) {
			return null;
		}
		try {
			return $work();
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/** Letzte Kontrolle vor dem Einzug: Ist wirklich alles gespeichert? */
	public static function owns_stands( $id ) {
		global $wpdb;
		$booking = self::find( $id );
		$slots   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::slots() . ' WHERE booking_id = %d', $id ) );
		return $booking && 'capturing' === $booking->status && count( self::stand_ids( $booking ) ) === $slots;
	}

	/** Sperrt die Zeile und lädt sie frisch. */
	private static function lock( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::bookings() . ' WHERE id = %d FOR UPDATE', $id ) );
	}

	public static function find( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::bookings() . ' WHERE id = %d', $id ) );
	}

	/** Nur wer den geheimen Schlüssel aus dem Link hat, bekommt die Buchung. */
	public static function find_by_key( $ref, $key ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::bookings() . ' WHERE ref = %s', (string) $ref ) );
		return $row && hash_equals( $row->token_hash, hash( 'sha256', (string) $key ) ) ? $row : null;
	}

	public static function stand_ids( $booking ) {
		return explode( ',', $booking->stand_ids );
	}

	/** Belegt alle Stände oder keinen. @return bool|null null = Datenbankfehler */
	private static function take_slots( $event_key, $ids, $booking_id ) {
		global $wpdb;
		sort( $ids ); // Feste Reihenfolge verhindert Deadlocks.
		foreach ( $ids as $id ) {
			$rows = $wpdb->query(
				$wpdb->prepare(
					'INSERT IGNORE INTO ' . self::slots() . " (event_key, stand_id, status, booking_id) VALUES (%s, %s, 'held', %d)",
					$event_key,
					$id,
					$booking_id
				)
			);
			if ( false === $rows ) {
				return null;
			}
			if ( ! $rows ) {
				return false;
			}
		}
		return true;
	}

	private static function free_slots( $booking_id ) {
		global $wpdb;
		return $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::slots() . ' WHERE booking_id = %d', $booking_id ) );
	}

	/** Gibt abgelaufene Reservierungen frei. */
	public static function expire_holds() {
		global $wpdb;
		$ids = $wpdb->get_col(
			$wpdb->prepare( 'SELECT id FROM ' . self::bookings() . " WHERE status = 'held' AND held_until < %s LIMIT 200", self::now() )
		);
		foreach ( $ids as $id ) {
			self::transaction(
				static function () use ( $wpdb, $id ) {
					$rows = $wpdb->query(
						$wpdb->prepare( 'UPDATE ' . self::bookings() . " SET status = 'expired' WHERE id = %d AND status = 'held' AND held_until < %s", $id, self::now() )
					);
					if ( false === $rows || ( $rows && false === self::free_slots( $id ) ) ) {
						return null;
					}
					return true;
				}
			);
		}
	}

	/**
	 * Legt eine Reservierung an.
	 *
	 * @return array{booking:object,key:string}|WP_Error
	 */
	public static function hold( $data, $stand_ids ) {
		global $wpdb;
		self::expire_holds();

		$key  = bin2hex( random_bytes( 24 ) );
		$data = array_merge(
			$data,
			array(
				'stand_ids'  => implode( ',', $stand_ids ),
				'token_hash' => hash( 'sha256', $key ),
				'status'     => 'held',
				'held_until' => self::now( self::HOLD_SECONDS ),
				'created_at' => self::now(),
			)
		);

		$id = self::transaction(
			static function () use ( $wpdb, $data, $stand_ids ) {
				$data['ref'] = self::new_ref();
				if ( ! $wpdb->insert( self::bookings(), $data ) ) {
					return null;
				}
				$id    = (int) $wpdb->insert_id;
				$taken = self::take_slots( $data['event_key'], $stand_ids, $id );
				if ( null === $taken ) {
					return null;
				}
				return $taken ? $id : new WP_Error( 'efb_taken', 'Da war jemand schneller: Mindestens ein Stand ist gerade vergeben worden. Bitte such dir einen anderen aus.', array( 'status' => 409 ) );
			}
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$booking = self::find( $id );
		return $booking ? array( 'booking' => $booking, 'key' => $key ) : new WP_Error( 'efb_db', 'Die Buchung konnte gerade nicht gespeichert werden. Bitte versuch es noch einmal.', array( 'status' => 503 ) );
	}

	private static function new_ref() {
		$alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
		$ref      = 'EF-';
		for ( $i = 0; $i < 7; $i++ ) {
			$ref .= $alphabet[ random_int( 0, 31 ) ];
		}
		return $ref;
	}

	public static function set_order( $id, $order_id ) {
		global $wpdb;
		return 1 === $wpdb->query(
			$wpdb->prepare( 'UPDATE ' . self::bookings() . " SET paypal_order_id = %s WHERE id = %d AND status = 'held' AND paypal_order_id IS NULL", $order_id, $id )
		);
	}

	/**
	 * Letzter Schritt, bevor Geld fließt: Gehören die Stände noch zu dieser Buchung?
	 * Eine knapp abgelaufene Reservierung wird erneuert, wenn die Stände noch frei sind.
	 *
	 * @return string|WP_Error 'go' = jetzt einziehen, sonst der aktuelle Status
	 */
	public static function begin_capture( $id ) {
		global $wpdb;
		return self::transaction(
			static function () use ( $wpdb, $id ) {
				$booking = self::lock( $id );
				if ( ! $booking ) {
					return null;
				}
				if ( 'expired' === $booking->status ) {
					$taken = self::take_slots( $booking->event_key, self::stand_ids( $booking ), $id );
					if ( null === $taken ) {
						return null;
					}
					if ( ! $taken ) {
						return new WP_Error( 'efb_taken', 'expired' );
					}
				} elseif ( 'held' !== $booking->status ) {
					return $booking->status;
				}
				$ok = $wpdb->update(
					self::bookings(),
					array( 'status' => 'capturing', 'capture_at' => self::now(), 'held_until' => null ),
					array( 'id' => $id )
				);
				return $ok ? 'go' : null;
			}
		);
	}

	/** @return bool|WP_Error true nur beim ersten Mal */
	public static function mark_paid( $id, $capture_id, $from = array( 'capturing' ) ) {
		global $wpdb;
		return self::transaction(
			static function () use ( $wpdb, $id, $capture_id, $from ) {
				$booking = self::lock( $id );
				if ( ! $booking ) {
					return null;
				}
				if ( ! in_array( $booking->status, $from, true ) ) {
					return false;
				}
				$values = array( 'status' => 'paid', 'paid_at' => self::now(), 'note' => '' );
				if ( $capture_id ) {
					$values['paypal_capture_id'] = $capture_id;
				}
				$ok = $wpdb->update( self::bookings(), $values, array( 'id' => $id ) );
				if ( ! $ok || false === $wpdb->update( self::slots(), array( 'status' => 'booked' ), array( 'booking_id' => $id ) ) ) {
					return null;
				}
				return true;
			}
		);
	}

	/** Storniert und gibt die Stände frei. $from begrenzt, aus welchem Status das erlaubt ist. */
	public static function cancel( $id, $from, $note = '' ) {
		global $wpdb;
		return self::transaction(
			static function () use ( $wpdb, $id, $from, $note ) {
				$booking = self::lock( $id );
				if ( ! $booking ) {
					return null;
				}
				if ( ! in_array( $booking->status, $from, true ) ) {
					return false;
				}
				$ok = $wpdb->update( self::bookings(), array( 'status' => 'cancelled', 'held_until' => null, 'note' => $note ), array( 'id' => $id ) );
				return $ok && false !== self::free_slots( $id ) ? true : null;
			}
		);
	}

	/** Holt eine Buchung aus der Prüfung zurück in den Einzug. Danach kann niemand sie parallel stornieren. */
	public static function resume( $id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::bookings() . " SET status = 'capturing' WHERE id = %d AND status = 'review'", $id ) );
		$wpdb->update( self::bookings(), array( 'checked_at' => self::now() ), array( 'id' => $id ) );
		return self::owns_stands( $id );
	}

	/** Bleibt belegt, bis jemand im Backend entscheidet. */
	public static function mark_review( $id, $note ) {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare( 'UPDATE ' . self::bookings() . " SET status = 'review', note = %s WHERE id = %d AND status = 'capturing'", $note, $id )
		);
	}

	public static function active_holds_for( $email, $event_key ) {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::bookings() . " WHERE event_key = %s AND email = %s AND status = 'held' AND held_until > %s", $event_key, $email, self::now() )
		);
	}

	/** @return array<string,string> stand_id => held|booked|blocked */
	public static function occupancy( $event_key ) {
		global $wpdb;
		$out  = array();
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT stand_id, status FROM ' . self::slots() . ' WHERE event_key = %s', $event_key ) );
		foreach ( (array) $rows as $row ) {
			$out[ $row->stand_id ] = $row->status;
		}
		return $out;
	}

	/** Sperren gelten für Demo, Sandbox und Live gleichzeitig. Ist der Stand im aktuellen Modus vergeben, ändert sich nichts. */
	public static function block( $date, $stand_id ) {
		global $wpdb;
		return true === self::transaction(
			static function () use ( $wpdb, $date, $stand_id ) {
				foreach ( EFB_Settings::MODES as $mode ) {
					$rows = $wpdb->query(
						$wpdb->prepare( 'INSERT IGNORE INTO ' . self::slots() . " (event_key, stand_id, status) VALUES (%s, %s, 'blocked')", EFB_Settings::event_key( $mode, $date ), $stand_id )
					);
					if ( false === $rows ) {
						return null;
					}
					if ( ! $rows && EFB_Settings::get( 'mode' ) === $mode ) {
						return new WP_Error( 'efb_taken', 'vergeben' );
					}
				}
				return true;
			}
		);
	}

	public static function unblock( $date, $stand_id ) {
		global $wpdb;
		foreach ( EFB_Settings::MODES as $mode ) {
			$wpdb->delete( self::slots(), array( 'event_key' => EFB_Settings::event_key( $mode, $date ), 'stand_id' => $stand_id, 'status' => 'blocked' ) );
		}
	}

	/** Termin verschoben: Buchungen und Sperren wandern mit. */
	public static function move_event( $old, $new ) {
		global $wpdb;
		return self::transaction(
			static function () use ( $wpdb, $old, $new ) {
				foreach ( EFB_Settings::MODES as $mode ) {
					$from = EFB_Settings::event_key( $mode, $old );
					$to   = EFB_Settings::event_key( $mode, $new );
					if ( $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . self::slots() . ' WHERE event_key = %s LIMIT 1', $to ) ) ) {
						return new WP_Error( 'efb_move', 'Für das neue Datum gibt es schon Buchungen oder Sperren. Der Termin wurde nicht verschoben.' );
					}
					foreach ( array( self::bookings(), self::slots() ) as $table ) {
						if ( false === $wpdb->update( $table, array( 'event_key' => $to ), array( 'event_key' => $from ) ) ) {
							return null;
						}
					}
				}
				return true;
			}
		);
	}

	const ANONYMOUS = array(
		'first_name'  => 'gelöscht',
		'last_name'   => 'gelöscht',
		'email'       => '',
		'phone'       => '',
		'street'      => '',
		'postal_code' => '',
		'city'        => '',
	);

	/** Kontaktdaten aus nie bezahlten Vorgängen verschwinden nach 30 Tagen. */
	public static function scrub_unpaid() {
		global $wpdb;
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM ' . self::bookings() . " WHERE status IN ('expired','cancelled') AND paid_at IS NULL AND email <> '' AND created_at < %s LIMIT 200",
				self::now( -30 * DAY_IN_SECONDS )
			)
		);
		foreach ( $ids as $id ) {
			$wpdb->update( self::bookings(), self::ANONYMOUS, array( 'id' => $id ) );
		}
	}
}
