<?php
defined( 'ABSPATH' ) || exit;

class EFB_Admin {
	const STATUS = array(
		'paid'      => 'Bezahlt',
		'held'      => 'Reserviert',
		'capturing' => 'Zahlung wird geprüft',
		'review'    => 'Bitte prüfen',
		'cancelled' => 'Storniert',
		'expired'   => 'Abgelaufen',
	);
	const MODE   = array( 'demo' => 'Demo', 'sandbox' => 'PayPal-Test', 'live' => 'Live' );

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		foreach ( array( 'save', 'booking', 'stands', 'csv' ) as $action ) {
			add_action( 'admin_post_efb_' . $action, array( __CLASS__, 'post_' . $action ) );
		}
	}

	public static function menu() {
		global $wpdb;
		$cap   = EFB_Settings::capability();
		$todo  = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . EFB_DB::bookings() . " WHERE status = 'review'" ); // phpcs:ignore
		$badge = $todo ? ' <span class="awaiting-mod">' . $todo . '</span>' : '';
		add_menu_page( 'Flohmarkt', 'Flohmarkt' . $badge, $cap, 'efb', array( __CLASS__, 'page_bookings' ), 'dashicons-store', 26 );
		add_submenu_page( 'efb', 'Buchungen', 'Buchungen', $cap, 'efb', array( __CLASS__, 'page_bookings' ) );
		add_submenu_page( 'efb', 'Stände', 'Stände', $cap, 'efb-stands', array( __CLASS__, 'page_stands' ) );
		add_submenu_page( 'efb', 'Einstellungen', 'Einstellungen', $cap, 'efb-settings', array( __CLASS__, 'page_settings' ) );
	}

	private static function guard( $nonce ) {
		if ( ! current_user_can( EFB_Settings::capability() ) ) {
			wp_die( 'Dafür fehlt dir die Berechtigung.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( $nonce );
	}

	private static function back( $page, $message, $args = array(), $error = false ) {
		set_transient( 'efb_notice_' . get_current_user_id(), array( $message, $error ), 60 );
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => $page ), $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function notices() {
		$key    = 'efb_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( $notice ) {
			delete_transient( $key );
			printf( '<div class="notice notice-%s"><p>%s</p></div>', $notice[1] ? 'error' : 'success', esc_html( $notice[0] ) );
		}
		$todo = self::checklist();
		if ( $todo ) {
			echo '<div class="notice notice-warning"><p><strong>Noch zu erledigen:</strong></p><ul style="list-style:disc;margin-left:1.5em">';
			foreach ( $todo as $item ) {
				echo '<li>' . esc_html( $item ) . '</li>';
			}
			echo '</ul></div>';
		}
	}

	private static function checklist() {
		$s    = EFB_Settings::all();
		$todo = array();
		if ( ! EFB_DB::is_ready() ) {
			$todo[] = 'Die Datenbank unterstützt keine sicheren Reservierungen (InnoDB fehlt). Die Buchung bleibt geschlossen. Bitte wende dich an deinen Hoster.';
		}
		if ( ! $s['event_date'] || $s['event_date'] < wp_date( 'Y-m-d' ) ) {
			$todo[] = 'Kommenden Termin eintragen.';
		}
		if ( ! $s['rules_url'] ) {
			$todo[] = 'Link zur Flohmarktsatzung eintragen.';
		}
		if ( ! EFB_Settings::privacy_url() ) {
			$todo[] = 'Datenschutzseite verlinken.';
		}
		if ( 'demo' !== $s['mode'] ) {
			$cred = EFB_Settings::credentials( $s['mode'] );
			if ( ! $cred['id'] || ! $cred['secret'] ) {
				$todo[] = 'PayPal-Zugangsdaten für den gewählten Modus eintragen.';
			}
		}
		return $todo;
	}

	/* ---------- Buchungen ---------- */

	private static function filters() {
		// phpcs:disable WordPress.Security.NonceVerification
		$event  = isset( $_GET['event'] ) ? sanitize_text_field( wp_unslash( $_GET['event'] ) ) : EFB_Settings::event_key();
		$status = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : '';
		$search = isset( $_GET['s'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) : '';
		// phpcs:enable
		return array( $event, isset( self::STATUS[ $status ] ) ? $status : '', $search );
	}

	const SCREEN_LIMIT = 1000;

	private static function query( $event, $status, $search, $all = false ) {
		global $wpdb;
		$where = array( 'event_key = %s' );
		$args  = array( $event );
		if ( $status ) {
			$where[] = 'status = %s';
			$args[]  = $status;
		} else {
			$where[] = "status NOT IN ('expired','cancelled')";
		}
		if ( $search ) {
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			$where[] = "(ref LIKE %s OR CONCAT(first_name, ' ', last_name) LIKE %s OR email LIKE %s OR stand_ids LIKE %s)";
			array_push( $args, $like, $like, $like, $like );
		}
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . EFB_DB::bookings() . ' WHERE ' . implode( ' AND ', $where ) . ' ORDER BY id DESC' . ( $all ? '' : ' LIMIT ' . self::SCREEN_LIMIT ), $args ) ); // phpcs:ignore
	}

	private static function event_label( $key ) {
		list( $date, $mode ) = array_pad( explode( ':', $key ), 2, '' );
		return EFB_Settings::date_label( $date ) . ' · ' . ( self::MODE[ $mode ] ?? $mode );
	}

	private static function local_time( $utc ) {
		return $utc ? wp_date( 'd.m.Y H:i', strtotime( $utc . ' UTC' ) ) : '';
	}

	public static function page_bookings() {
		global $wpdb;
		list( $event, $status, $search ) = self::filters();
		$events = $wpdb->get_col( 'SELECT DISTINCT event_key FROM ' . EFB_DB::bookings() . ' ORDER BY event_key DESC' ); // phpcs:ignore
		if ( EFB_Settings::event_key() ) {
			$events = array_unique( array_merge( array( EFB_Settings::event_key() ), $events ) );
		}
		$rows  = $event ? self::query( $event, $status, $search ) : array();
		$paid  = array_filter( $rows, static function ( $r ) { return 'paid' === $r->status; } );
		$count = array_sum( array_map( static function ( $r ) { return count( EFB_DB::stand_ids( $r ) ); }, $paid ) );
		$sum   = array_sum( array_column( $paid, 'stand_cents' ) );

		echo '<div class="wrap"><h1 class="wp-heading-inline">Buchungen</h1>';
		if ( $event ) {
			$csv = wp_nonce_url( add_query_arg( array( 'action' => 'efb_csv', 'event' => rawurlencode( $event ), 'status' => $status, 's' => rawurlencode( $search ) ), admin_url( 'admin-post.php' ) ), 'efb_csv' );
			echo ' <a class="page-title-action" href="' . esc_url( $csv ) . '">Als CSV herunterladen</a>';
		}
		echo '<hr class="wp-header-end">';
		self::notices();

		echo '<form method="get" style="margin:12px 0;display:flex;gap:8px;flex-wrap:wrap"><input type="hidden" name="page" value="efb">';
		echo '<select name="event" aria-label="Termin">';
		foreach ( $events as $key ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $key, $event, false ), esc_html( self::event_label( $key ) ) );
		}
		echo '</select><select name="status" aria-label="Status"><option value="">Alle aktiven</option>';
		foreach ( self::STATUS as $key => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $key, $status, false ), esc_html( $label ) );
		}
		printf( '</select><input type="search" name="s" value="%s" placeholder="Name, E-Mail, Stand, Nummer" aria-label="Suchen"><button class="button">Filtern</button></form>', esc_attr( $search ) );
		printf( '<p>%d bezahlte Stände in dieser Ansicht · %s Standgebühren</p>', (int) $count, esc_html( EFB_Stands::euro( $sum ) ) );

		if ( count( $rows ) >= self::SCREEN_LIMIT ) {
			echo '<p><strong>Hier stehen nur die neuesten 1.000 Einträge. Die CSV enthält alle.</strong></p>';
		}
		echo '<div style="overflow-x:auto"><table class="widefat striped"><thead><tr><th>Stand</th><th>Wer</th><th>Adresse</th><th>Betrag</th><th>Status</th><th>Kaution</th><th>Aktionen</th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="7">Keine Buchungen gefunden.</td></tr>';
		}
		foreach ( $rows as $row ) {
			self::row( $row );
		}
		echo '</tbody></table></div></div>';
	}

	private static function row( $r ) {
		echo '<tr><td><strong>' . esc_html( str_replace( ',', ' + ', $r->stand_ids ) ) . '</strong><br><code>' . esc_html( $r->ref ) . '</code></td>';
		echo '<td>' . esc_html( $r->first_name . ' ' . $r->last_name ) . '<br><a href="mailto:' . esc_attr( $r->email ) . '">' . esc_html( $r->email ) . '</a><br>' . esc_html( $r->phone ) . '</td>';
		echo '<td>' . esc_html( $r->street ) . '<br>' . esc_html( $r->postal_code . ' ' . $r->city ) . '</td>';
		echo '<td>' . esc_html( EFB_Stands::euro( $r->total_cents ) ) . '<br><small>davon Kaution ' . esc_html( EFB_Stands::euro( $r->deposit_cents ) ) . '</small></td>';
		echo '<td>' . esc_html( self::STATUS[ $r->status ] ?? $r->status ) . '<br><small>' . esc_html( self::local_time( $r->paid_at ? $r->paid_at : $r->created_at ) ) . '</small>';
		if ( $r->note ) {
			echo '<br><small>' . esc_html( $r->note ) . '</small>';
		}
		if ( $r->mail_failed ) {
			$who = array( 1 => 'Bestätigung', 2 => 'Mail ans Team', 3 => 'Bestätigung und Mail ans Team' );
			echo '<br><strong style="color:#b32d2e">' . esc_html( $who[ (int) $r->mail_failed ] ?? 'Mail' ) . ' nicht verschickt</strong>';
		}
		if ( $r->paypal_capture_id ) {
			echo '<br><small>PayPal: ' . esc_html( $r->paypal_capture_id ) . '</small>';
		}
		echo '</td><td>' . ( $r->deposit_refunded_at ? 'Zurück am ' . esc_html( self::local_time( $r->deposit_refunded_at ) ) : ( 'paid' === $r->status ? 'Offen' : '–' ) ) . '</td><td>';

		$actions = array();
		if ( 'paid' === $r->status ) {
			$actions['deposit'] = $r->deposit_refunded_at ? 'Kaution wieder öffnen' : 'Kaution zurückgezahlt';
			$actions['mail']    = 'Mail erneut senden';
		}
		if ( in_array( $r->status, array( 'capturing', 'review' ), true ) ) {
			$actions['check'] = 'Bei PayPal nachfragen';
		}
		if ( 'review' === $r->status ) {
			$actions['paid'] = 'Als bezahlt übernehmen';
		}
		if ( in_array( $r->status, array( 'paid', 'held', 'review' ), true ) ) {
			$actions['cancel'] = 'Stornieren';
		}
		foreach ( $actions as $do => $label ) {
			$ask = 'cancel' === $do ? 'Buchung stornieren und Stand freigeben? Geld zahlst du selbst in PayPal zurück.' : ( 'paid' === $do ? 'Hast du den Zahlungseingang in PayPal geprüft?' : '' );
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0 0 4px"' . ( $ask ? ' onsubmit="return confirm(\'' . esc_js( $ask ) . '\')"' : '' ) . '>';
			wp_nonce_field( 'efb_booking_' . $r->id, '_wpnonce', false );
			printf( '<input type="hidden" name="action" value="efb_booking"><input type="hidden" name="id" value="%d"><input type="hidden" name="event" value="%s"><button class="button button-small" name="do" value="%s">%s</button></form>', (int) $r->id, esc_attr( $r->event_key ), esc_attr( $do ), esc_html( $label ) );
		}
		echo '</td></tr>';
	}

	public static function post_booking() {
		global $wpdb;
		$id = absint( $_POST['id'] ?? 0 ); // phpcs:ignore
		self::guard( 'efb_booking_' . $id );
		$booking = EFB_DB::find( $id );
		if ( ! $booking ) {
			self::back( 'efb', 'Buchung nicht gefunden.', array(), true );
		}
		$args = array( 'event' => rawurlencode( $booking->event_key ) );
		$ok   = false;
		$text = '';
		switch ( sanitize_key( $_POST['do'] ?? '' ) ) {
			case 'deposit':
				$ok   = false !== $wpdb->update( EFB_DB::bookings(), array( 'deposit_refunded_at' => $booking->deposit_refunded_at ? null : EFB_DB::now() ), array( 'id' => $id, 'status' => 'paid' ) );
				$text = 'Kaution aktualisiert.';
				break;
			case 'mail':
				$ok = EFB_Mailer::send( $id, 'customer', true );
				if ( (int) $booking->mail_failed & 2 ) {
					$ok = EFB_Mailer::send( $id, 'team', true ) && $ok;
				}
				$text = 'Mail wurde erneut verschickt.';
				break;
			case 'check':
				$status = EFB_Payment::reconcile( $booking );
				$ok     = true;
				$text   = 'PayPal wurde abgefragt. Status: ' . ( self::STATUS[ $status ] ?? $status );
				break;
			case 'paid':
				$ok = true === EFB_DB::mark_paid( $id, null, array( 'review' ) );
				if ( $ok ) {
					EFB_Mailer::send_all( $id );
				}
				$text = 'Buchung als bezahlt übernommen.';
				break;
			case 'cancel':
				$ok   = true === EFB_DB::cancel( $id, array( 'paid', 'held', 'review' ), 'Vom Team storniert' );
				$text = 'Buchung storniert, der Stand ist wieder frei.';
				break;
		}
		self::back( 'efb', $ok ? $text : 'Das hat nicht geklappt.', $args, ! $ok );
	}

	/** Verhindert, dass Tabellenprogramme Eingaben als Formel ausführen. */
	private static function csv_cell( $value ) {
		$value = (string) $value;
		return preg_match( '/^[\s]*[=+\-@\t\r]/', $value ) ? "'" . $value : $value;
	}

	public static function post_csv() {
		self::guard( 'efb_csv' );
		list( $event, $status, $search ) = self::filters();
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="flohmarkt-' . sanitize_file_name( str_replace( ':', '-', $event ) ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // Damit Excel Umlaute erkennt.
		fputcsv( $out, array( 'Stände', 'Vorname', 'Nachname', 'E-Mail', 'Telefon', 'Straße', 'PLZ', 'Ort', 'Standgebühr', 'Kaution', 'Gesamt', 'Status', 'Bezahlt am', 'Kaution zurück am', 'Buchung', 'PayPal' ), ';', '"', '' );
		foreach ( self::query( $event, $status, $search, true ) as $r ) {
			$cents = static function ( $value ) {
				return number_format( $value / 100, 2, ',', '' );
			};
			fputcsv(
				$out,
				array_map(
					array( __CLASS__, 'csv_cell' ),
					array( str_replace( ',', ' + ', $r->stand_ids ), $r->first_name, $r->last_name, $r->email, $r->phone, $r->street, $r->postal_code, $r->city, $cents( $r->stand_cents ), $cents( $r->deposit_cents ), $cents( $r->total_cents ), self::STATUS[ $r->status ] ?? $r->status, self::local_time( $r->paid_at ), self::local_time( $r->deposit_refunded_at ), $r->ref, $r->paypal_capture_id )
				),
				';',
				'"',
				''
			);
		}
		exit;
	}

	/* ---------- Stände ---------- */

	public static function page_stands() {
		$date = EFB_Settings::get( 'event_date' );
		echo '<div class="wrap"><h1>Stände sperren</h1>';
		self::notices();
		if ( ! $date ) {
			echo '<p>Trag zuerst in den Einstellungen einen Termin ein.</p></div>';
			return;
		}
		EFB_DB::expire_holds();
		$taken = EFB_DB::occupancy( EFB_Settings::event_key() );
		echo '<p>' . esc_html( EFB_Settings::date_label() ) . ': Angehakte Stände sind gesperrt und können nicht gebucht werden, zum Beispiel für Orga oder Gastro. Gebuchte Stände lassen sich hier nicht ändern.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="efb_stands"><input type="hidden" name="date" value="' . esc_attr( $date ) . '">';
		wp_nonce_field( 'efb_stands' );
		foreach ( array( 'A' => 'Passage', 'B' => 'Tiefebene', 'C' => 'Hochebene' ) as $section => $title ) {
			echo '<h2>' . esc_html( "Bereich $section: $title" ) . '</h2><div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:6px;max-width:1000px">';
			foreach ( EFB_Stands::all() as $id => $stand ) {
				if ( $section !== $stand['section'] ) {
					continue;
				}
				$state = $taken[ $id ] ?? 'free';
				$busy  = in_array( $state, array( 'held', 'booked' ), true );
				printf(
					'<label style="background:#fff;border:1px solid #c3c4c7;padding:8px"><input type="checkbox" name="block[]" value="%1$s"%2$s%3$s> <strong>%1$s</strong> · %4$d m%5$s</label>',
					esc_attr( $id ),
					checked( 'blocked', $state, false ),
					disabled( $busy, true, false ),
					(int) $stand['meters'],
					$busy ? ' <small>' . ( 'booked' === $state ? 'gebucht' : 'reserviert' ) . '</small>' : ''
				);
			}
			echo '</div>';
		}
		submit_button( 'Sperren speichern' );
		echo '</form></div>';
	}

	public static function post_stands() {
		self::guard( 'efb_stands' );
		$date = EFB_Settings::get( 'event_date' );
		if ( ! $date || ( $_POST['date'] ?? '' ) !== $date ) { // phpcs:ignore
			self::back( 'efb-stands', 'Der Termin wurde inzwischen geändert. Bitte noch einmal prüfen.', array(), true );
		}
		$want   = array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['block'] ?? array() ) ); // phpcs:ignore
		$taken  = EFB_DB::occupancy( EFB_Settings::event_key() );
		$failed = array();
		foreach ( EFB_Stands::all() as $id => $stand ) {
			$blocked = 'blocked' === ( $taken[ $id ] ?? '' );
			$wanted  = in_array( $id, $want, true );
			if ( $wanted && ! $blocked && ! EFB_DB::block( $date, $id ) ) {
				$failed[] = $id;
			} elseif ( ! $wanted && $blocked ) {
				EFB_DB::unblock( $date, $id );
			}
		}
		$failed
			? self::back( 'efb-stands', 'Nicht gesperrt, weil inzwischen vergeben: ' . implode( ', ', $failed ), array(), true )
			: self::back( 'efb-stands', 'Sperren gespeichert.' );
	}

	/* ---------- Einstellungen ---------- */

	private static function field( $key, $label, $type = 'text', $help = '', $value = null ) {
		$value = null === $value ? EFB_Settings::get( $key ) : $value;
		$input = 'textarea' === $type
			? sprintf( '<textarea class="large-text" rows="4" id="efb-%1$s" name="%1$s">%2$s</textarea>', esc_attr( $key ), esc_textarea( $value ) )
			: sprintf( '<input class="regular-text" type="%3$s" id="efb-%1$s" name="%1$s" value="%2$s" autocomplete="off">', esc_attr( $key ), esc_attr( $value ), esc_attr( $type ) );
		printf( '<tr><th scope="row"><label for="efb-%s">%s</label></th><td>%s%s</td></tr>', esc_attr( $key ), esc_html( $label ), $input, $help ? '<p class="description">' . esc_html( $help ) . '</p>' : '' ); // phpcs:ignore
	}

	public static function page_settings() {
		$s = EFB_Settings::all();
		echo '<div class="wrap"><h1>Flohmarkt-Einstellungen</h1>';
		self::notices();
		echo '<p>Buchungsseite einbauen: Neue Seite anlegen und den Shortcode <code>[flohmarkt_buchung]</code> einfügen.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="efb_save">';
		wp_nonce_field( 'efb_save' );

		echo '<h2>Termin</h2><table class="form-table" role="presentation">';
		echo '<tr><th scope="row">Buchung</th><td><label><input type="checkbox" name="enabled" value="1"' . checked( $s['enabled'], 1, false ) . '> Buchung geöffnet</label></td></tr>';
		self::field( 'event_date', 'Datum', 'date' );
		if ( $s['event_date'] ) {
			echo '<tr><th scope="row">Wenn du das Datum änderst</th><td><label><input type="radio" name="date_change" value="new" checked> Neuer Flohmarkt: Plan beginnt leer</label><br><label><input type="radio" name="date_change" value="move"> Termin verschoben: Buchungen und Sperren mitnehmen</label></td></tr>';
		}
		self::field( 'event_start', 'Beginn', 'time' );
		self::field( 'event_end', 'Ende', 'time' );
		self::field( 'opens_at', 'Buchung startet', 'datetime-local', 'Optional. Vorher steht auf der Seite, ab wann gebucht werden kann.' );
		self::field( 'closes_at', 'Buchung endet', 'datetime-local', 'Optional. Sonst endet sie mit Beginn des Flohmarkts.' );
		self::field( 'event_name', 'Name' );
		self::field( 'event_place', 'Ort' );
		echo '</table><h2>Preise in Euro</h2><table class="form-table" role="presentation">';
		foreach ( array( 'price_2' => 'Stand 2 m', 'price_3' => 'Stand 3 m', 'deposit' => 'Müllkaution pro Stand' ) as $key => $label ) {
			self::field( $key, $label, 'text', '', number_format( $s[ $key ] / 100, 2, ',', '' ) );
		}
		echo '</table><h2>Bezahlen</h2><table class="form-table" role="presentation"><tr><th scope="row">Modus</th><td>';
		foreach ( array( 'demo' => 'Demo: keine Zahlung, nur zum Ausprobieren', 'sandbox' => 'PayPal-Test (Sandbox): echter Ablauf mit Testkonto', 'live' => 'Live: echtes Geld' ) as $mode => $label ) {
			printf( '<label><input type="radio" name="mode" value="%s"%s> %s</label><br>', esc_attr( $mode ), checked( $s['mode'], $mode, false ), esc_html( $label ) );
		}
		echo '<p class="description">Jeder Modus hat einen eigenen Plan. Testbuchungen belegen keine echten Stände.</p></td></tr>';
		foreach ( array( 'sandbox' => 'Sandbox', 'live' => 'Live' ) as $mode => $label ) {
			$cred = EFB_Settings::credentials( $mode );
			self::field( $mode . '_id', $label . ' Client-ID' );
			self::field( $mode . '_secret', $label . ' Secret', 'password', $cred['secret'] ? 'Gespeichert. Leer lassen, um es zu behalten.' : 'Noch nicht hinterlegt.', '' );
		}
		echo '</table><h2>Links und Mails</h2><table class="form-table" role="presentation">';
		self::field( 'rules_url', 'Flohmarktsatzung', 'url' );
		self::field( 'privacy_url', 'Datenschutz', 'url', 'Leer lassen, um die Datenschutzseite von WordPress zu verwenden.' );
		self::field( 'plan_url', 'Standplan als PDF', 'url', 'Optional. Wird unter dem Plan verlinkt.' );
		self::field( 'contact_email', 'Kontakt für Rückfragen', 'email', 'Steht auf der Buchungsseite und als Antwortadresse in der Bestätigung.' );
		self::field( 'team_email', 'Neue Buchungen melden an', 'email', 'Leer lassen für die WordPress-Admin-Adresse.' );
		self::field( 'mail_note', 'Zusatztext in der Bestätigung', 'textarea', 'Zum Beispiel Aufbauzeiten und Anfahrt.' );
		echo '</table>';
		submit_button( 'Einstellungen speichern' );
		echo '</form></div>';
	}

	public static function post_save() {
		self::guard( 'efb_save' );
		$old                  = EFB_Settings::get( 'event_date' );
		list( $new, $errors ) = EFB_Settings::sanitize( wp_unslash( $_POST ) ); // phpcs:ignore
		if ( $old && $new['event_date'] && $old !== $new['event_date'] && 'move' === ( $_POST['date_change'] ?? '' ) ) { // phpcs:ignore
			// Erst das neue Datum speichern, dann umziehen: So landet keine Buchung zwischendurch beim alten Termin.
			update_option( 'efb_settings', $new, false );
			$moved = EFB_DB::move_event( $old, $new['event_date'] );
			if ( is_wp_error( $moved ) ) {
				$errors[]          = $moved->get_error_message();
				$new['event_date'] = $old;
			}
		}
		update_option( 'efb_settings', $new, false );
		self::back( 'efb-settings', $errors ? implode( ' ', $errors ) : 'Einstellungen gespeichert.', array(), (bool) $errors );
	}
}
