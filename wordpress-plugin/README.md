# Standbuchung als WordPress-Plugin

Ersetzt die Next.js-App mit Vercel und Supabase. Alles läuft in WordPress: Buchungen, Mails und Team-Ansicht.

## Einrichten

1. Backup der Website machen.
2. WordPress → Plugins → Installieren → Plugin hochladen: `ebertplatz-flohmarkt-booking.zip`, dann aktivieren.
3. Neue Seite anlegen, zunächst als „Privat“, mit dem Shortcode `[flohmarkt_buchung]`.
   Soll das Tool in der Textspalte bleiben: `[flohmarkt_buchung breite="inhalt"]`.
4. Flohmarkt → Einstellungen: Termin, Satzung, Datenschutz und Team-Mail eintragen, „Buchung geöffnet“ anhaken.
5. Im Modus „Demo“ einmal komplett durchbuchen.

Falls ein Cache-Plugin läuft: Die Buchungsseite und `/wp-json/efb/` vom Cache ausnehmen.

## PayPal

1. Auf developer.paypal.com unter „Apps & Credentials“ eine App für Sandbox und eine für Live anlegen.
2. Client-ID und Secret in den Einstellungen eintragen. Alternativ in `wp-config.php`:
   `EFB_PAYPAL_LIVE_ID`, `EFB_PAYPAL_LIVE_SECRET`, `EFB_PAYPAL_SANDBOX_ID`, `EFB_PAYPAL_SANDBOX_SECRET`.
3. Modus „PayPal-Test“ wählen und mit einem Sandbox-Konto bezahlen.
4. Erst danach auf „Live“ stellen und eine echte Buchung machen.

Demo, Test und Live haben getrennte Pläne. Testbuchungen belegen keine echten Stände, Sperren gelten überall.

## Gut zu wissen

- Reservierungen gelten 10 Minuten. Ist eine Zahlung unklar, bleibt der Stand belegt und das Plugin fragt bei PayPal nach.
  Bleibt es unklar, steht die Buchung auf „Bitte prüfen“.
- Diese Nachfrage läuft über WP-Cron. Auf Seiten mit wenig Besuch ist ein echter Cronjob auf `wp-cron.php` zuverlässiger.
- Stornieren gibt nur den Stand frei. Geld und Kaution zahlt ihr in PayPal zurück.
- Kontaktdaten aus nie bezahlten Vorgängen werden nach 30 Tagen gelöscht.
- Löscht man das Plugin, bleiben die Buchungen in der Datenbank.
- Lage und Größe der Stände stehen in `data/stands.json`, der gezeichnete Plan in `src/Plan.jsx`.
  Ein neues PDF ändert den Plan nicht automatisch.

## Entwickeln

```bash
npm install
npm run build   # assets/
npm run zip     # dist/ebertplatz-flohmarkt-booking.zip
npm run preview # dist/flohmarkt-vorschau.html, zum Ausprobieren ohne WordPress
```

Tests brauchen eine lokale Wegwerf-Installation auf `127.0.0.1:8088` mit aktivem Plugin, MariaDB und einem mu-plugin, das
`efb_paypal_base` auf `http://127.0.0.1:8099` lenkt, `pre_wp_mail` abfängt und bei gesetzter Option `test_mail_fail` `false` liefert.
**Die Tests löschen alle Buchungen dieser Installation.**

```bash
WP_PATH=/pfad/zu/wordpress node --test tests/api.test.mjs
```
