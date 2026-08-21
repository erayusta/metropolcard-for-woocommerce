<?php
/**
 * Eklenti başlatıcısı: WooCommerce kontrolü, gateway ve AJAX kaydı.
 */

defined( 'ABSPATH' ) || exit;

final class MCWC_Plugin {

	/** @var MCWC_Plugin|null */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			add_action( 'admin_notices', function () {
				echo '<div class="notice notice-error"><p><strong>MetropolCard for WooCommerce:</strong> WooCommerce etkin değil. Eklentinin çalışması için WooCommerce gereklidir.</p></div>';
			} );
			return;
		}

		require_once MCWC_PATH . 'includes/class-mcwc-gateway.php';

		add_filter( 'woocommerce_payment_gateways', array( $this, 'register_gateway' ) );
		MCWC_Ajax::init();

		// Eklenti listesinde "Ayarlar" kısayolu.
		add_filter( 'plugin_action_links_' . plugin_basename( MCWC_FILE ), function ( $links ) {
			$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=metropolcard' );
			array_unshift( $links, '<a href="' . esc_url( $url ) . '">Ayarlar</a>' );
			return $links;
		} );
	}

	public function register_gateway( $gateways ) {
		$gateways[] = 'MCWC_Gateway';
		return $gateways;
	}
}
