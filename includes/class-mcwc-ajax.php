<?php
/**
 * Checkout AJAX ucu: kart numarasına OTP gönderir ve kullanılabilir cüzdanları döner.
 *
 * OTP bağlamı (OtpRefCode, tutar, kart hash'i, cüzdanlar) rastgele bir anahtarla
 * 10 dakikalık transient'e yazılır; anahtar istemciye verilir ve sipariş
 * verilirken MCWC_Gateway::process_payment bu bağlamı doğrular.
 */

defined( 'ABSPATH' ) || exit;

class MCWC_Ajax {

	public static function init() {
		add_action( 'wc_ajax_mcwc_send_otp', array( __CLASS__, 'send_otp' ) );
	}

	public static function send_otp() {
		check_ajax_referer( 'mcwc-send-otp', 'security' );

		$card = preg_replace( '/\D/', '', wp_unslash( $_POST['card'] ?? '' ) );
		if ( 16 !== strlen( $card ) ) {
			wp_send_json_error( array( 'message' => 'Kart numarası 16 haneli olmalıdır.' ) );
		}

		if ( ! WC()->cart || WC()->cart->is_empty() ) {
			wp_send_json_error( array( 'message' => 'Sepetiniz boş görünüyor. Sayfayı yenileyip tekrar deneyin.' ) );
		}
		$amount = (float) WC()->cart->get_total( 'edit' );
		if ( $amount <= 0 ) {
			wp_send_json_error( array( 'message' => 'Geçersiz sepet tutarı.' ) );
		}

		$gateways = WC()->payment_gateways()->payment_gateways();
		if ( empty( $gateways['metropolcard'] ) || ! $gateways['metropolcard']->is_available() ) {
			wp_send_json_error( array( 'message' => 'MetropolCard ödemesi şu anda kullanılamıyor.' ) );
		}
		/** @var MCWC_Gateway $gateway */
		$gateway = $gateways['metropolcard'];
		$api     = $gateway->api();

		// Kart için kullanılabilir cüzdanlar (bakiyesi olanlar listelenir).
		$wallets_res = $api->usable_wallets( $card );
		if ( is_wp_error( $wallets_res ) ) {
			wp_send_json_error( array( 'message' => $wallets_res->get_error_message() ) );
		}
		$code = (int) ( $wallets_res['ResponseCode'] ?? -1 );
		if ( 0 !== $code ) {
			wp_send_json_error( array( 'message' => MCWC_Api_Client::error_message( $code, $wallets_res['ResponseMessage'] ?? '' ) ) );
		}
		$wallets = array();
		foreach ( (array) ( $wallets_res['Wallets'] ?? array() ) as $w ) {
			$wallets[] = array(
				'WalletId'   => (int) ( $w['WalletId'] ?? 0 ),
				'ProductId'  => (int) ( $w['ProductId'] ?? 0 ),
				'WalletName' => (string) ( $w['WalletName'] ?? ( $w['Name'] ?? '' ) ),
				'ProductName'=> (string) ( $w['ProductName'] ?? '' ),
			);
		}
		if ( empty( $wallets ) ) {
			wp_send_json_error( array( 'message' => 'Bu kart için kullanılabilir bakiye/cüzdan bulunamadı.' ) );
		}

		// OTP gönder.
		$otp_res = $api->send_otp( $card, $amount );
		if ( is_wp_error( $otp_res ) ) {
			wp_send_json_error( array( 'message' => $otp_res->get_error_message() ) );
		}
		$code = (int) ( $otp_res['ResponseCode'] ?? -1 );
		if ( 0 !== $code || empty( $otp_res['OtpRefCode'] ) ) {
			wp_send_json_error( array( 'message' => MCWC_Api_Client::error_message( $code, $otp_res['ResponseMessage'] ?? '' ) ) );
		}

		// Bağlamı sakla, anahtarı istemciye ver.
		$ref = wp_generate_password( 24, false, false );
		set_transient( MCWC_Gateway::OTP_TRANSIENT_PREFIX . $ref, array(
			'otp_ref'   => (string) $otp_res['OtpRefCode'],
			'amount'    => $amount,
			'card_hash' => hash( 'sha256', $card ),
			'wallets'   => $wallets,
			'created'   => time(),
		), 10 * MINUTE_IN_SECONDS );

		$gateway->logger->log( 'OTP gönderildi. kart=' . MCWC_Api_Client::mask_card( $card ) . ' tutar=' . $amount );

		wp_send_json_success( array(
			'ref'     => $ref,
			'wallets' => $wallets,
			'message' => 'Kod telefonunuza gönderildi.',
		) );
	}
}
