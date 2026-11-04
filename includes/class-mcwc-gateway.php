<?php
/**
 * MetropolCard ödeme yöntemi (WC_Payment_Gateway).
 *
 * Akış: checkout'ta kart no → AJAX ile OTP gönderilir (MCWC_Ajax) → müşteri
 * OTP'yi girip siparişi verir → process_payment SaleWithOtp ile tahsil eder.
 * Kart numarası hiçbir yerde saklanmaz; siparişe yalnızca maske yazılır.
 */

defined( 'ABSPATH' ) || exit;

class MCWC_Gateway extends WC_Payment_Gateway {

	/** OTP bağlamı transient ön eki (MCWC_Ajax ile ortak). */
	const OTP_TRANSIENT_PREFIX = 'mcwc_otp_';

	/** @var MCWC_Logger */
	public $logger;

	public function __construct() {
		$this->id                 = 'metropolcard';
		$this->method_title       = 'MetropolCard';
		$this->method_description = 'MetropolCard vPos-OTP ile ödeme: müşteri kart numarasını girer, telefonuna gelen tek kullanımlık şifreyle ödemeyi onaylar.';
		$this->has_fields         = true;
		$this->supports           = array( 'products', 'refunds' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );
		$this->logger      = new MCWC_Logger( 'yes' === $this->get_option( 'debug' ) );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/** API istemcisi (güncel ayarlarla). */
	public function api() {
		return new MCWC_Api_Client( array(
			'testmode'      => $this->get_option( 'testmode' ),
			'live_url'      => $this->get_option( 'live_url' ),
			'consumer_id'   => $this->get_option( 'consumer_id' ),
			'consumer_name' => $this->get_option( 'consumer_name' ),
			'ref_no'        => $this->get_option( 'ref_no' ),
			'access_key'    => $this->get_option( 'access_key' ),
			'salt_key'      => $this->get_option( 'salt_key' ),
			'merchant_code' => $this->get_option( 'merchant_code' ),
			'terminal_code' => $this->get_option( 'terminal_code' ),
		), $this->logger );
	}

	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'       => array(
				'title'   => 'Etkinleştir',
				'type'    => 'checkbox',
				'label'   => 'MetropolCard ödemesini aktifleştir',
				'default' => 'no',
			),
			'test_users'    => array(
				'title'       => 'Test modu kullanıcıları',
				'type'        => 'text',
				'default'     => '',
				'description' => 'Boş değilse MetropolCard yalnızca burada listelenen, giriş yapmış kullanıcılara gösterilir; diğer müşteriler ödeme yöntemini hiç görmez. Canlıda kısıtlı test için kullanın. E-posta veya kullanıcı adlarını virgülle ayırın; herkese açmak için boş bırakın.',
			),
			'title'         => array(
				'title'   => 'Başlık',
				'type'    => 'text',
				'default' => 'MetropolCard',
				'desc_tip'    => true,
				'description' => 'Ödeme sayfasında müşterinin göreceği ad.',
			),
			'description'   => array(
				'title'   => 'Açıklama',
				'type'    => 'textarea',
				'default' => 'MetropolCard kart numaranızı girin; telefonunuza gelen tek kullanımlık şifreyle ödemenizi tamamlayın.',
			),
			'testmode'      => array(
				'title'       => 'Test modu',
				'type'        => 'checkbox',
				'label'       => 'Test API kullan (testapi.metropolcard.com)',
				'default'     => 'yes',
			),
			'live_url'      => array(
				'title'       => 'Canlı API adresi',
				'type'        => 'text',
				'default'     => 'https://api.metropolcard.com',
				'description' => 'MetropolCard tarafından verilen canlı ortam adresi.',
			),
			'consumer_id'   => array( 'title' => 'ConsumerId', 'type' => 'text' ),
			'consumer_name' => array( 'title' => 'ConsumerName (UserName)', 'type' => 'text' ),
			'ref_no'        => array( 'title' => 'RefNo', 'type' => 'text' ),
			'access_key'    => array( 'title' => 'AccessKey', 'type' => 'password' ),
			'salt_key'      => array(
				'title'       => 'AES Anahtarı (SaltKey)',
				'type'        => 'password',
				'description' => 'MetropolCard tarafından iletilen AES şifreleme anahtarı.',
			),
			'merchant_code' => array( 'title' => 'İş Yeri Kodu (MerchantCode)', 'type' => 'text' ),
			'terminal_code' => array( 'title' => 'Terminal Kodu (TerminalCode)', 'type' => 'text' ),
			'debug'         => array(
				'title'       => 'Hata ayıklama',
				'type'        => 'checkbox',
				'label'       => 'WooCommerce loguna yaz (kart numaraları maskelenir)',
				'default'     => 'no',
			),
		);
	}

	/** Gerekli ayarlar dolu mu? */
	public function is_configured() {
		foreach ( array( 'consumer_id', 'consumer_name', 'ref_no', 'access_key', 'salt_key', 'merchant_code', 'terminal_code' ) as $key ) {
			if ( '' === trim( (string) $this->get_option( $key ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * "Test modu kullanıcıları" listesi bu kimliğe izin veriyor mu?
	 *
	 * Saf eşleştirme kuralı: liste boşsa kısıt yoktur; doluysa kullanıcının
	 * e-postası ya da kullanıcı adı listede geçmelidir. Karşılaştırma
	 * büyük-küçük harf duyarsızdır.
	 *
	 * @param string $raw   Ayardaki ham liste (virgülle ayrılmış).
	 * @param string $email Kullanıcının e-posta adresi.
	 * @param string $login Kullanıcının kullanıcı adı.
	 * @return bool
	 */
	public static function user_matches_test_list( $raw, $email, $login ) {
		$raw = trim( (string) $raw );

		if ( '' === $raw ) {
			return true;
		}

		$allowed = array_filter( array_map( 'trim', explode( ',', mb_strtolower( $raw ) ) ) );

		return in_array( mb_strtolower( (string) $email ), $allowed, true )
			|| in_array( mb_strtolower( (string) $login ), $allowed, true );
	}

	/**
	 * Test modu kullanıcı kısıtını uygular.
	 *
	 * "Test modu kullanıcıları" ayarı boşsa herkes geçer; doluysa yalnızca
	 * listede e-postası veya kullanıcı adı bulunan giriş yapmış kullanıcılar
	 * ödeme yöntemini görebilir.
	 */
	public function is_test_user_allowed() {
		$raw = trim( (string) $this->get_option( 'test_users', '' ) );

		if ( '' === $raw ) {
			return true;
		}

		if ( ! is_user_logged_in() ) {
			return false;
		}

		$user = wp_get_current_user();

		return self::user_matches_test_list( $raw, $user->user_email, $user->user_login );
	}

	public function is_available() {
		if ( ! is_admin() && ! $this->is_test_user_allowed() ) {
			return false;
		}

		return parent::is_available() && $this->is_configured();
	}

	public function enqueue_assets() {
		if ( ! is_checkout() ) {
			return;
		}
		wp_enqueue_style( 'mcwc-checkout', MCWC_URL . 'assets/css/checkout.css', array(), MCWC_VERSION );
		wp_enqueue_script( 'mcwc-checkout', MCWC_URL . 'assets/js/checkout.js', array( 'jquery' ), MCWC_VERSION, true );
		wp_localize_script( 'mcwc-checkout', 'mcwc_params', array(
			'send_otp_url' => \WC_AJAX::get_endpoint( 'mcwc_send_otp' ),
			'nonce'        => wp_create_nonce( 'mcwc-send-otp' ),
			'i18n'         => array(
				'sending'     => 'Kod gönderiliyor…',
				'sent'        => 'Kod telefonunuza gönderildi. Lütfen aşağıya girin.',
				'send'        => 'Kod Gönder',
				'resend'      => 'Yeniden Gönder',
				'card_length' => 'Kart numarası 16 haneli olmalıdır.',
			),
		) );
	}

	/** Checkout'taki ödeme kutusu alanları. */
	public function payment_fields() {
		if ( $this->description ) {
			echo '<p>' . wp_kses_post( $this->description ) . '</p>';
		}
		if ( 'yes' === $this->get_option( 'testmode' ) ) {
			echo '<p class="mcwc-testmode-badge">TEST MODU AKTİF</p>';
		}
		?>
		<fieldset id="mcwc-fields">
			<p class="form-row form-row-wide">
				<label for="mcwc-card-number">Kart Numarası <span class="required">*</span></label>
				<input id="mcwc-card-number" name="mcwc_card_number" type="text" inputmode="numeric" autocomplete="off" maxlength="19" placeholder="•••• •••• •••• ••••" />
			</p>
			<p class="form-row form-row-wide">
				<button type="button" class="button" id="mcwc-send-otp">Kod Gönder</button>
				<span id="mcwc-otp-status" role="status" aria-live="polite"></span>
			</p>
			<p class="form-row form-row-wide mcwc-hidden" id="mcwc-wallet-row">
				<label for="mcwc-wallet">Cüzdan <span class="required">*</span></label>
				<select id="mcwc-wallet" name="mcwc_wallet"></select>
			</p>
			<p class="form-row form-row-wide mcwc-hidden" id="mcwc-otp-row">
				<label for="mcwc-otp">Tek Kullanımlık Şifre (SMS) <span class="required">*</span></label>
				<input id="mcwc-otp" name="mcwc_otp" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="10" />
			</p>
			<input type="hidden" name="mcwc_otp_ref" id="mcwc-otp-ref" value="" />
		</fieldset>
		<?php
	}

	/** Sunucu tarafı alan doğrulaması (sipariş verilirken). */
	public function validate_fields() {
		$card = preg_replace( '/\D/', '', wp_unslash( $_POST['mcwc_card_number'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$otp  = trim( wp_unslash( $_POST['mcwc_otp'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$ref  = trim( wp_unslash( $_POST['mcwc_otp_ref'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( 16 !== strlen( $card ) ) {
			wc_add_notice( 'MetropolCard: Kart numarası 16 haneli olmalıdır.', 'error' );
			return false;
		}
		if ( '' === $ref ) {
			wc_add_notice( 'MetropolCard: Önce "Kod Gönder" ile telefonunuza şifre isteyin.', 'error' );
			return false;
		}
		if ( '' === $otp ) {
			wc_add_notice( 'MetropolCard: Telefonunuza gelen tek kullanımlık şifreyi girin.', 'error' );
			return false;
		}
		return true;
	}

	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );

		$card = preg_replace( '/\D/', '', wp_unslash( $_POST['mcwc_card_number'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$otp  = trim( wp_unslash( $_POST['mcwc_otp'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$ref  = sanitize_key( wp_unslash( $_POST['mcwc_otp_ref'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$wallet_choice = sanitize_text_field( wp_unslash( $_POST['mcwc_wallet'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		// OTP bağlamını (AJAX adımında yazılmıştı) getir.
		$ctx = get_transient( self::OTP_TRANSIENT_PREFIX . $ref );
		if ( ! is_array( $ctx ) ) {
			wc_add_notice( 'MetropolCard: Şifre isteğinin süresi doldu. Lütfen yeniden kod isteyin.', 'error' );
			return array( 'result' => 'failure' );
		}

		// Kart, OTP'nin istendiği kartla aynı olmalı.
		if ( ! hash_equals( $ctx['card_hash'], hash( 'sha256', $card ) ) ) {
			wc_add_notice( 'MetropolCard: Kart numarası, kod istenen karttan farklı. Lütfen yeniden kod isteyin.', 'error' );
			return array( 'result' => 'failure' );
		}

		// OTP hangi tutar için istendiyse sipariş toplamı da o olmalı (sepet değişmiş olabilir).
		$amount = (float) $order->get_total();
		if ( abs( $amount - (float) $ctx['amount'] ) > 0.009 ) {
			delete_transient( self::OTP_TRANSIENT_PREFIX . $ref );
			wc_add_notice( 'MetropolCard: Sepet tutarı değişti. Lütfen yeniden kod isteyin.', 'error' );
			return array( 'result' => 'failure' );
		}

		// Cüzdan seçimi: müşteri seçtiyse doğrula, tek cüzdansa otomatik.
		$wallet = $this->resolve_wallet( $ctx['wallets'], $wallet_choice );
		if ( ! $wallet ) {
			wc_add_notice( 'MetropolCard: Geçerli bir cüzdan seçilemedi. Lütfen yeniden kod isteyin.', 'error' );
			return array( 'result' => 'failure' );
		}

		$sale_ref = 'MCWC-' . $order_id . '-' . time();
		$response = $this->api()->sale_with_otp( array(
			'card_no'    => $card,
			'product_id' => $wallet['ProductId'],
			'wallet_id'  => $wallet['WalletId'],
			'amount'     => $amount,
			'sale_ref'   => $sale_ref,
			'otp_ref'    => $ctx['otp_ref'],
			'otp'        => $otp,
			'branch'     => get_bloginfo( 'name' ),
		) );

		if ( is_wp_error( $response ) ) {
			wc_add_notice( 'MetropolCard: ' . $response->get_error_message(), 'error' );
			return array( 'result' => 'failure' );
		}

		$code = (int) ( $response['ResponseCode'] ?? -1 );
		if ( 0 !== $code ) {
			$msg = MCWC_Api_Client::error_message( $code, $response['ResponseMessage'] ?? '' );
			// Süresi dolan/yanlış OTP'de bağlam korunur ki müşteri yeniden kod isteyebilsin.
			if ( ! in_array( $code, array( 20222, 20223 ), true ) ) {
				delete_transient( self::OTP_TRANSIENT_PREFIX . $ref );
			}
			$order->add_order_note( 'MetropolCard ödeme reddedildi: [' . $code . '] ' . $msg );
			wc_add_notice( 'MetropolCard: ' . $msg, 'error' );
			return array( 'result' => 'failure' );
		}

		// Başarılı — bağlamı tüket, siparişi tamamla.
		delete_transient( self::OTP_TRANSIENT_PREFIX . $ref );

		$masked = MCWC_Api_Client::mask_card( $card );
		$order->update_meta_data( '_mcwc_transaction_id', (string) ( $response['TransactionId'] ?? '' ) );
		$order->update_meta_data( '_mcwc_sale_ref', $sale_ref );
		$order->update_meta_data( '_mcwc_amount', (string) $amount );
		$order->update_meta_data( '_mcwc_batch_date', current_time( 'Y-m-d' ) );
		$order->update_meta_data( '_mcwc_card_masked', $masked );
		$order->payment_complete( (string) ( $response['TransactionId'] ?? '' ) );
		$order->add_order_note( sprintf(
			'MetropolCard ödemesi alındı. Kart: %s · İşlem No: %s · Cüzdan: %s · Kalan bakiye: %s',
			$masked,
			$response['TransactionId'] ?? '-',
			self::wallet_label( $wallet ),
			isset( $response['Balance'] ) ? self::price_text( $response['Balance'] ) : '-'
		) );

		WC()->cart->empty_cart();

		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	/** Cüzdan listesinden seçilen (veya tek) cüzdanı döner. */
	/** Sipariş notu düz metin: wc_price() HTML döndürür ve notta "&#8378;" olarak kalır. */
	private static function price_text( $amount ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, 'UTF-8' );
	}

	/** Cüzdan etiketi: WalletName tek başına ayırt edici değil (hepsi "MARKET" dönebiliyor). */
	private static function wallet_label( $wallet ) {
		$name    = (string) ( $wallet['WalletName'] ?? '' );
		$product = (string) ( $wallet['ProductName'] ?? '' );
		if ( '' !== $name && '' !== $product && $name !== $product ) {
			return $name . ' – ' . $product;
		}
		return '' !== $name ? $name : ( '' !== $product ? $product : '-' );
	}

	private function resolve_wallet( $wallets, $choice ) {
		if ( ! is_array( $wallets ) || empty( $wallets ) ) {
			return null;
		}
		if ( 1 === count( $wallets ) ) {
			return $wallets[0];
		}
		// Seçim "WalletId:ProductId" biçiminde gelir: aynı WalletId birden fazla ürünle
		// dönebildiği için (örn. WalletId 1 → RESTO ve GIFTCARSI) yalnızca WalletId'ye
		// bakmak ilk eşleşmeyi, yani yanlış cüzdanı seçtiriyordu.
		$parts      = explode( ':', (string) $choice );
		$wallet_id  = $parts[0];
		$product_id = $parts[1] ?? '';

		if ( '' !== $product_id ) {
			foreach ( $wallets as $w ) {
				if ( (string) ( $w['WalletId'] ?? '' ) === (string) $wallet_id
					&& (string) ( $w['ProductId'] ?? '' ) === (string) $product_id ) {
					return $w;
				}
			}
		}

		// Eski biçimdeki (yalnızca WalletId) seçimler için geri uyumluluk.
		foreach ( $wallets as $w ) {
			if ( (string) ( $w['WalletId'] ?? '' ) === (string) $wallet_id ) {
				return $w;
			}
		}
		return null;
	}

	/**
	 * WooCommerce iadesi → Metropol Return.
	 * Aynı gün + tam tutar = İptal (1), diğer durumlar = İade (2).
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new WP_Error( 'mcwc_refund', 'Sipariş bulunamadı.' );
		}

		$transaction_id = (int) $order->get_meta( '_mcwc_transaction_id' );
		$sale_ref       = (string) $order->get_meta( '_mcwc_sale_ref' );
		$orig_amount    = (float) $order->get_meta( '_mcwc_amount' );
		$batch_date     = (string) $order->get_meta( '_mcwc_batch_date' );

		if ( ! $transaction_id || ! $sale_ref ) {
			return new WP_Error( 'mcwc_refund', 'MetropolCard işlem bilgisi bulunamadı.' );
		}

		$amount    = (float) $amount;
		$same_day  = ( current_time( 'Y-m-d' ) === $batch_date );
		$full      = ( abs( $amount - $orig_amount ) < 0.009 );
		$return_type = ( $same_day && $full ) ? 1 : 2;

		$response = $this->api()->return_sale( array(
			'sale_ref'           => $sale_ref,
			'transaction_id'     => $transaction_id,
			'transaction_amount' => $orig_amount,
			'return_amount'      => $amount,
			'return_type'        => $return_type,
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) ( $response['ResponseCode'] ?? -1 );
		if ( 0 !== $code ) {
			return new WP_Error( 'mcwc_refund', MCWC_Api_Client::error_message( $code, $response['ResponseMessage'] ?? '' ) );
		}

		$order->add_order_note( sprintf(
			'MetropolCard %s başarılı. Tutar: %s · İşlem No: %s',
			1 === $return_type ? 'iptali' : 'iadesi',
			self::price_text( $amount ),
			$response['TransactionId'] ?? $transaction_id
		) );
		return true;
	}
}
