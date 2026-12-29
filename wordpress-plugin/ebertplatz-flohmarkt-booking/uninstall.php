<?php
/**
 * Beim Löschen des Plugins verschwinden nur Einstellungen und Zugangsdaten.
 * Die Buchungen bleiben absichtlich in der Datenbank (Tabellen *_efb_bookings und *_efb_slots).
 */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'efb_settings' );
delete_option( 'efb_db_version' );
wp_clear_scheduled_hook( 'efb_cron' );
