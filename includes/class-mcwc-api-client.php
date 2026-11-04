<?php
/**
 * MetropolCard vPos API istemcisi.
 *
 * Tüm HTTP çağrıları, AES-256-CBC token şifrelemesi ve token önbelleği burada.
 * Kart numarası asla loglanmaz; log çıktılarında maskelenir.
 */

defined( 'ABSPATH' ) || exit;

class MCWC_Api_Client {

	const TEST_BASE = 'http://testapi.metropolcard.com';

	/** @var array Gateway ayarları (consumer_id, access_key, salt_key, ...). */
	private $settings;

	/** @var MCWC_Logger */
	private $logger;

	public function __construct( array $settings, MCWC_Logger $logger ) {
		$this->settings = $settings;
		$this->logger   = $logger;
	}

	/** API kök adresi (test modu ayarına göre). */
	private function base_url() {
		if ( ! empty( $this->settings['testmode'] ) && 'yes' === $this->settings['testmode'] ) {
			return self::TEST_BASE;
		}
		$live = ! empty( $this->settings['live_url'] ) ? $this->settings['live_url'] : 'https://api.metropolcard.com';
		return untrailingslashit( $live );
	}

	/**
	 * Hata kodu → kullanıcıya gösterilecek Türkçe mesaj.
	 * Dokümandaki tablodan; bilinmeyen kodlarda API'nin ResponseMessage'ı kullanılır.
	 */
	public static function error_message( $code, $fallback = '' ) {
		$map = array(
			502   => 'İade tutarı, iade edilebilecek tutardan büyük olamaz.',
			7001  => 'Ödeme sağlayıcıya bağlanılamadı (token). Lütfen tekrar deneyin.',
			20025 => 'Terminal kullanılamıyor. Lütfen mağaza ile iletişime geçin.',
			20221 => 'Kart numarası 16 haneli olmalıdır.',
			20222 => 'Tek kullanımlık şifrenin süresi doldu. Lütfen yeniden kod isteyin.',
			20223 => 'Tek kullanımlık şifre hatalı. Lütfen kontrol edip tekrar deneyin.',
			20224 => 'Bu şifre daha önce kullanılmış. Lütfen yeniden kod isteyin.',
			20225 => 'MetropolCard kullanıcısı bulunamadı. Kart numaranızı kontrol edin.',
			20227 => 'Kartınız aktif değil. Lütfen MetropolCard ile iletişime geçin.',
			8061  => 'Kart bakiyeniz bu ödeme için yeterli değil.', // Dokümanda yok; test ortamında ölçüldü ("Yetersiz Bakiye.").
			20228 => 'Kart bakiyeniz bu ödeme için yeterli değil.',
			20233 => 'Kart numarası boş bırakılamaz.',
			20241 => 'MetropolCard kullanıcısı bulunamadı. Kart numaranızı kontrol edin.',
			20244 => 'Kayıtlı geçerli bir telefon numarası bulunamadı.',
		);
		// API'nin kendi mesajları Türkçe ve kullanıcı dostu (test ortamında
		// doğrulandı); varsa önce onu göster, yoksa dokümandaki haritaya düş.
		if ( '' !== trim( (string) $fallback ) ) {
			return $fallback;
		}
		if ( isset( $map[ (int) $code ] ) ) {
			return $map[ (int) $code ];
		}
		return sprintf( 'Ödeme işlemi başarısız oldu (kod: %s).', $code );
	}

	/** Kart numarasını 6+4 maskeler: 6375780100004386 → 637578******4386 */
	public static function mask_card( $card ) {
		$card = preg_replace( '/\D/', '', (string) $card );
		if ( strlen( $card ) < 10 ) {
			return str_repeat( '*', strlen( $card ) );
		}
		return substr( $card, 0, 6 ) . str_repeat( '*', strlen( $card ) - 10 ) . substr( $card, -4 );
	}

	/**
	 * AccessData'yı AES-CBC (PKCS7, IV=16×0x00) ile şifreleyip Base64 döner.
	 *
	 * Doküman "KeySize 256" dese de test ortamı 16 baytlık SaltKey'i AES-128
	 * olarak bekliyor (canlı test API'ye karşı doğrulandı: 256+null-pad
	 * "Padding is invalid" hatası veriyor, 128 çalışıyor). Bu yüzden şifre
	 * uzunluğuna göre otomatik seçilir: 16 bayt → AES-128, 24 → AES-192,
	 * 32 → AES-256.
	 */
	private function encrypt_access_data( $json ) {
		$key = (string) $this->settings['salt_key'];
		$len = strlen( $key );
		if ( $len >= 32 ) {
			$cipher = 'aes-256-cbc';
		} elseif ( $len >= 24 ) {
			$cipher = 'aes-192-cbc';
		} else {
			$cipher = 'aes-128-cbc';
		}
		$iv  = str_repeat( "\0", 16 );
		$raw = openssl_encrypt( $json, $cipher, $key, OPENSSL_RAW_DATA, $iv );
		if ( false === $raw ) {
			return new WP_Error( 'mcwc_encrypt', 'AES şifreleme başarısız oldu.' );
		}
		return base64_encode( $raw ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Bearer token döner; 50 dk transient önbelleği kullanır.
	 *
	 * @return string|WP_Error
	 */
	public function get_token( $force = false ) {
		$cache_key = 'mcwc_token_' . md5( $this->base_url() . $this->settings['consumer_id'] . $this->settings['access_key'] );
		if ( ! $force ) {
			$cached = get_transient( $cache_key );
			if ( $cached ) {
				return $cached;
			}
		}

		// Saat kayması sorununa karşı CreateDate'i API'nin kendi saatinden al;
		// servis erişilemezse sunucu saatine düş.
		$create_date = $this->fetch_api_date();
		if ( ! $create_date ) {
			$create_date = gmdate( 'Y-m-d\TH:i:s.v\Z' );
		}

		$access_json = wp_json_encode( array(
			'AccessKey'  => (string) $this->settings['access_key'],
			'CreateDate' => $create_date,
		) );

		$secure = $this->encrypt_access_data( $access_json );
		if ( is_wp_error( $secure ) ) {
			return $secure;
		}

		$response = $this->post( '/auth/v1/generatetoken', array(
			'ConsumerId'       => (string) $this->settings['consumer_id'],
			'ConsumerName'     => (string) $this->settings['consumer_name'],
			'SecureAccessData' => $secure,
			'RefNo'            => (string) $this->settings['ref_no'],
		), null );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$token = isset( $response['data']['token'] ) ? $response['data']['token'] : '';
		$ok    = ! empty( $response['success'] ) && '' !== $token;
		if ( ! $ok ) {
			$code = isset( $response['responseCode'] ) ? $response['responseCode'] : ( $response['ResponseCode'] ?? '?' );
			$msg  = isset( $response['responseMessage'] ) ? $response['responseMessage'] : ( $response['ResponseMessage'] ?? '' );
			$this->logger->log( 'Token alınamadı: kod=' . $code . ' mesaj=' . $msg );
			return new WP_Error( 'mcwc_token', self::error_message( $code, $msg ) );
		}

		set_transient( $cache_key, $token, 50 * MINUTE_IN_SECONDS );
		return $token;
	}

	/** API'nin kendi saatini ISO-8601 string olarak döner; hata halinde null. */
	private function fetch_api_date() {
		$res = wp_remote_get( $this->base_url() . '/auth/v1/GenerateToken/getdate', array( 'timeout' => 10 ) );
		if ( is_wp_error( $res ) || 200 !== wp_remote_retrieve_response_code( $res ) ) {
			return null;
		}
		$body = trim( wp_remote_retrieve_body( $res ), " \t\n\r\"" );
		return $body ? $body : null;
	}

	/**
	 * OTP gönderir.
	 *
	 * @return array|WP_Error ['OtpRefCode' => ...]
	 */
	public function send_otp( $card_no, $amount ) {
		return $this->authed_post( '/vpos/v3/sale/sendotp', array(
			'MerchantCode'      => (string) $this->settings['merchant_code'],
			'TerminalCode'      => (string) $this->settings['terminal_code'],
			'UserRefNo'         => (string) $card_no,
			'UserRefType'       => '1',
			'TransactionAmount' => (float) $amount,
		), array( 'UserRefNo' ) );
	}

	/** Kullanılabilir cüzdan/ürün listesi. */
	public function usable_wallets( $card_no = '' ) {
		$body = array( 'MerchantCode' => (string) $this->settings['merchant_code'] );
		if ( $card_no ) {
			$body['CardNo'] = (string) $card_no;
		}
		return $this->authed_post( '/vpos/v2/account/usablewalletlist', $body, array( 'CardNo' ) );
	}

	/** OTP ile satış. */
	public function sale_with_otp( array $args ) {
		return $this->authed_post( '/vpos/v3/sale/salewithotp', array(
			'MerchantCode'      => (string) $this->settings['merchant_code'],
			'TerminalCode'      => (string) $this->settings['terminal_code'],
			'UserRefNo'         => (string) $args['card_no'],
			'UserRefType'       => '1',
			'ProductId'         => (int) $args['product_id'],
			'WalletId'          => (int) $args['wallet_id'],
			'TransactionAmount' => (float) $args['amount'],
			'SaleRefCode'       => (string) $args['sale_ref'],
			'OtpRefCode'        => (string) $args['otp_ref'],
			'Otp'               => (string) $args['otp'],
			'BranchName'        => (string) ( $args['branch'] ?? get_bloginfo( 'name' ) ),
		), array( 'UserRefNo', 'Otp' ) );
	}

	/** İptal (aynı gün + aynı tutar) veya iade. */
	public function return_sale( array $args ) {
		return $this->authed_post( '/vpos/v2/sale/return', array(
			'MerchantCode'      => (string) $this->settings['merchant_code'],
			'TerminalCode'      => (string) $this->settings['terminal_code'],
			'SaleRefCode'       => (string) $args['sale_ref'],
			'TransactionId'     => (int) $args['transaction_id'],
			'TransactionAmount' => (float) $args['transaction_amount'],
			'ReturnAmount'      => (float) $args['return_amount'],
			'ReturnType'        => (int) $args['return_type'],
		), array() );
	}

	/** Bearer token'lı POST; 90003 (token geçersiz) durumunda bir kez tazeleyip yineler. */
	private function authed_post( $path, array $body, array $sensitive_keys ) {
		$token = $this->get_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$response = $this->post( $path, $body, $token, $sensitive_keys );
		if ( ! is_wp_error( $response ) ) {
			$code = (int) ( $response['ResponseCode'] ?? $response['responseCode'] ?? 0 );
			if ( in_array( $code, array( 90001, 90003, 7001 ), true ) ) {
				$token = $this->get_token( true );
				if ( is_wp_error( $token ) ) {
					return $token;
				}
				$response = $this->post( $path, $body, $token, $sensitive_keys );
			}
		}
		return $response;
	}

	/**
	 * Ham POST. Yanıtı decode edilmiş dizi olarak döner.
	 *
	 * @param string      $path            API yolu.
	 * @param array       $body            İstek gövdesi.
	 * @param string|null $token           Bearer token (null: auth'suz).
	 * @param array       $sensitive_keys  Logda maskelenecek alan adları.
	 * @return array|WP_Error
	 */
	private function post( $path, array $body, $token = null, array $sensitive_keys = array() ) {
		$headers = array( 'Content-Type' => 'application/json' );
		if ( $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}

		$log_body = $body;
		foreach ( $sensitive_keys as $k ) {
			if ( isset( $log_body[ $k ] ) ) {
				$log_body[ $k ] = self::mask_card( $log_body[ $k ] );
			}
		}
		$this->logger->log( 'İstek ' . $path . ' :: ' . wp_json_encode( $log_body, JSON_UNESCAPED_UNICODE ) );

		$res = wp_remote_post( $this->base_url() . $path, array(
			'timeout' => 30,
			'headers' => $headers,
			'body'    => wp_json_encode( $body ),
		) );

		if ( is_wp_error( $res ) ) {
			$this->logger->log( 'HTTP hatası ' . $path . ' :: ' . $res->get_error_message() );
			return new WP_Error( 'mcwc_http', 'Ödeme sağlayıcıya ulaşılamadı. Lütfen tekrar deneyin.' );
		}

		$raw  = wp_remote_retrieve_body( $res );
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			$this->logger->log( 'Geçersiz yanıt ' . $path . ' :: HTTP ' . wp_remote_retrieve_response_code( $res ) . ' :: ' . substr( $raw, 0, 300 ) );
			return new WP_Error( 'mcwc_bad_response', 'Ödeme sağlayıcıdan geçersiz yanıt alındı.' );
		}

		$this->logger->log( 'Yanıt ' . $path . ' :: ' . wp_json_encode( $this->mask_response( $data ), JSON_UNESCAPED_UNICODE ) );
		return $data;
	}

	/** Yanıt logunda kart numarası alanlarını maskeler. */
	private function mask_response( array $data ) {
		foreach ( array( 'CardNo', 'cardNo' ) as $k ) {
			if ( isset( $data[ $k ] ) ) {
				$data[ $k ] = self::mask_card( $data[ $k ] );
			}
		}
		return $data;
	}
}
