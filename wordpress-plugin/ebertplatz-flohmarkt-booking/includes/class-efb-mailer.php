<?php
defined( 'ABSPATH' ) || exit;

class EFB_Mailer {
	public static function send_all( $id ) {
		self::send( $id, 'customer' );
		self::send( $id, 'team' );
	}

	/** Verschickt höchstens einmal; $again erlaubt erneutes Senden aus dem Backend. */
	public static function send( $id, $who, $again = false ) {
		global $wpdb;
		$column = 'team' === $who ? 'mail_team_at' : 'mail_customer_at';
		$table  = EFB_DB::bookings();
		if ( $again ) {
			$wpdb->update( $table, array( $column => null ), array( 'id' => $id ) );
		}
		$claimed = $wpdb->query( $wpdb->prepare( "UPDATE $table SET $column = %s WHERE id = %d AND status = 'paid' AND $column IS NULL", EFB_DB::now(), $id ) ); // phpcs:ignore
		if ( ! $claimed ) {
			return false;
		}

		$booking = EFB_DB::find( $id );
		$team    = EFB_Settings::get( 'team_email' );
		$to      = 'team' === $who ? ( $team ? $team : get_option( 'admin_email' ) ) : $booking->email;
		$test    = 'live' === $booking->mode ? '' : '[TEST] ';
		$stands  = EFB_Stands::label( EFB_DB::stand_ids( $booking ) );
		$subject = 'team' === $who
			? "{$test}Neue Buchung: {$stands} – {$booking->first_name} {$booking->last_name}"
			: "{$test}Deine Buchung: {$stands}";
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		$reply   = 'team' === $who ? $booking->email : EFB_Settings::get( 'contact_email' );
		if ( $reply ) {
			$headers[] = 'Reply-To: ' . $reply;
		}

		$ok = wp_mail( $to, $subject, self::html( $booking, $who ), $headers );
		// Bit 1 = Mail an Bucher*in fehlgeschlagen, Bit 2 = Mail ans Team.
		$bit = 'team' === $who ? 2 : 1;
		$wpdb->query( $wpdb->prepare( "UPDATE $table SET mail_failed = " . ( $ok ? 'mail_failed & ~%d' : 'mail_failed | %d' ) . ' WHERE id = %d', $bit, $id ) ); // phpcs:ignore
		if ( ! $ok ) {
			$wpdb->update( $table, array( $column => null ), array( 'id' => $id ) );
		}
		return $ok;
	}

	private static function html( $booking, $who ) {
		$date = EFB_Settings::date_label( substr( $booking->event_key, 0, 10 ) );
		$rows = array(
			'Termin'      => trim( $date . ', ' . EFB_Settings::time_label(), ', ' ),
			'Ort'         => EFB_Settings::get( 'event_place' ),
			'Standgebühr' => EFB_Stands::euro( $booking->stand_cents ),
			'Müllkaution' => EFB_Stands::euro( $booking->deposit_cents ),
			'Bezahlt'     => EFB_Stands::euro( $booking->total_cents ),
			'Buchung'     => $booking->ref,
		);
		if ( 'team' === $who ) {
			$rows['Name']    = $booking->first_name . ' ' . $booking->last_name;
			$rows['E-Mail']  = $booking->email;
			$rows['Telefon'] = $booking->phone ? $booking->phone : '–';
			$rows['Adresse'] = $booking->street . ', ' . $booking->postal_code . ' ' . $booking->city;
			$intro           = 'Eine neue Buchung ist eingegangen.';
		} else {
			$intro = 'Hallo ' . $booking->first_name . ', dein Platz ist fest gebucht. Bring diese Mail zum Flohmarkt mit, am besten einfach auf dem Handy.';
		}
		$font = "font-family:'Work Sans',Helvetica,Arial,sans-serif";
		ob_start();
		?>
<!doctype html><html lang="de"><body style="margin:0;background:#eef0ea;<?php echo esc_attr( $font ); ?>;color:#16211b">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:24px 12px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:16px;overflow:hidden">
<tr><td style="background:#4cb279;padding:28px 28px 24px">
<?php if ( 'live' !== $booking->mode ) : ?>
<p style="margin:0 0 12px;font-size:14px;font-weight:600">Testbuchung, es wurde kein echtes Geld abgebucht.</p>
<?php endif; ?>
<p style="margin:0;font-size:16px"><?php echo esc_html( EFB_Settings::get( 'event_name' ) ); ?></p>
<p style="margin:4px 0 0;font-size:32px;line-height:1.15;font-weight:700"><?php echo esc_html( EFB_Stands::label( EFB_DB::stand_ids( $booking ) ) ); ?></p>
</td></tr>
<tr><td style="padding:24px 28px 8px;font-size:16px;line-height:1.5"><?php echo esc_html( $intro ); ?></td></tr>
<tr><td style="padding:8px 28px 24px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:16px;line-height:1.4">
<?php foreach ( $rows as $label => $value ) : ?>
<tr><td style="padding:9px 12px 9px 0;border-top:1px solid #d9ddd5;color:#55605a;vertical-align:top"><?php echo esc_html( $label ); ?></td><td style="padding:9px 0;border-top:1px solid #d9ddd5;font-weight:600;text-align:right"><?php echo esc_html( $value ); ?></td></tr>
<?php endforeach; ?>
</table></td></tr>
<?php if ( 'customer' === $who ) : ?>
<tr><td style="padding:0 28px 28px;font-size:15px;line-height:1.5;color:#55605a">
	<?php if ( EFB_Settings::get( 'mail_note' ) ) : ?>
<p style="margin:0 0 12px;color:#16211b"><?php echo nl2br( esc_html( EFB_Settings::get( 'mail_note' ) ) ); ?></p>
	<?php endif; ?>
	<?php if ( $booking->deposit_cents ) : ?>
Die Müllkaution bekommst du zurück, wenn du deinen Platz sauber hinterlässt.
	<?php endif; ?>
	<?php if ( EFB_Settings::get( 'rules_url' ) ) : ?>
<br><a href="<?php echo esc_url( EFB_Settings::get( 'rules_url' ) ); ?>" style="color:#08683f">Flohmarktsatzung lesen</a>
	<?php endif; ?>
</td></tr>
<?php endif; ?>
</table></td></tr></table></body></html>
		<?php
		return trim( ob_get_clean() );
	}
}
