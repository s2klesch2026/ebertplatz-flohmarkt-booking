<?php
/**
 * Plugin Name:       Flohmarkt am Ebertplatz – Standbuchung
 * Description:       Standplätze auf dem Plan aussuchen und mit PayPal bezahlen. Einbau per Shortcode [flohmarkt_buchung].
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Flohmarkt am Ebertplatz
 * Text Domain:       ebertplatz-flohmarkt-booking
 */

defined( 'ABSPATH' ) || exit;

define( 'EFB_VERSION', '1.0.0' );
define( 'EFB_FILE', __FILE__ );
define( 'EFB_DIR', plugin_dir_path( __FILE__ ) );

foreach ( array( 'settings', 'stands', 'db', 'paypal', 'mailer', 'payment', 'rest', 'frontend', 'admin', 'privacy' ) as $efb_part ) {
	require_once EFB_DIR . 'includes/class-efb-' . $efb_part . '.php';
}
unset( $efb_part );

register_activation_hook( __FILE__, array( 'EFB_DB', 'install' ) );
register_deactivation_hook(
	__FILE__,
	static function () {
		wp_clear_scheduled_hook( 'efb_cron' );
	}
);

add_filter(
	'cron_schedules',
	static function ( $schedules ) {
		$schedules['efb_five_minutes'] = array(
			'interval' => 300,
			'display'  => 'Alle 5 Minuten (Flohmarkt)',
		);
		return $schedules;
	}
);

add_action(
	'init',
	static function () {
		if ( get_option( 'efb_db_version' ) !== EFB_DB::VERSION ) {
			EFB_DB::install();
		}
		if ( ! wp_next_scheduled( 'efb_cron' ) ) {
			wp_schedule_event( time() + 60, 'efb_five_minutes', 'efb_cron' );
		}
	}
);

add_action(
	'efb_cron',
	static function () {
		EFB_DB::expire_holds();
		EFB_Payment::reconcile_open();
		EFB_DB::scrub_unpaid();
	}
);

EFB_Rest::init();
EFB_Frontend::init();
EFB_Admin::init();
EFB_Privacy::init();
