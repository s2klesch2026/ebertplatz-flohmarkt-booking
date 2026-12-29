<?php
defined( 'ABSPATH' ) || exit;

/** Stände aus data/stands.json, Preise aus den Einstellungen. */
class EFB_Stands {
	private static $stands = null;

	public static function all() {
		if ( null === self::$stands ) {
			self::$stands = array();
			$rows         = json_decode( file_get_contents( EFB_DIR . 'data/stands.json' ), true ); // phpcs:ignore
			foreach ( (array) $rows as $row ) {
				self::$stands[ $row['id'] ] = $row;
			}
		}
		return self::$stands;
	}

	public static function get( $id ) {
		$all = self::all();
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	public static function price( $stand ) {
		return (int) EFB_Settings::get( 3 === (int) $stand['meters'] ? 'price_3' : 'price_2' );
	}

	/** "Stand A1 (2 m)" bzw. "Stände A1 (2 m) + A2 (2 m)". */
	public static function label( $ids ) {
		$parts = array();
		foreach ( $ids as $id ) {
			$stand   = self::get( $id );
			$parts[] = $stand ? $id . ' (' . $stand['meters'] . ' m)' : $id;
		}
		return ( count( $ids ) > 1 ? 'Stände ' : 'Stand ' ) . implode( ' + ', $parts );
	}

	public static function euro( $cents ) {
		return number_format( $cents / 100, 2, ',', '.' ) . ' €';
	}
}
