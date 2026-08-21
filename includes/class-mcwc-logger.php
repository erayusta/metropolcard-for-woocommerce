<?php
/**
 * WC_Logger sarmalayıcısı. Debug ayarı kapalıysa hiçbir şey yazmaz.
 * Kart numarası maskeleme sorumluluğu çağıran taraftadır (API istemcisi maskeler).
 */

defined( 'ABSPATH' ) || exit;

class MCWC_Logger {

	const SOURCE = 'metropolcard';

	/** @var bool */
	private $enabled;

	public function __construct( $enabled ) {
		$this->enabled = (bool) $enabled;
	}

	public function log( $message, $level = 'info' ) {
		if ( ! $this->enabled || ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		wc_get_logger()->log( $level, $message, array( 'source' => self::SOURCE ) );
	}
}
