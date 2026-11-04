<?php
/**
 * Plugin Name:       MetropolCard for WooCommerce
 * Plugin URI:        https://github.com/erayusta/metropolcard-for-woocommerce
 * Description:       MetropolCard vPos-OTP ödeme yöntemi: müşteri kart numarasını girer, telefonuna gelen tek kullanımlık şifreyle (OTP) ödemeyi tamamlar. İptal/iade WooCommerce admin'inden yapılır.
 * Version:           1.1.1
 * Author:            Eray Usta
 * Author URI:        https://github.com/erayusta
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       metropolcard-for-woocommerce
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * WC requires at least: 7.0
 * Requires Plugins:  woocommerce
 */

defined( 'ABSPATH' ) || exit;

define( 'MCWC_VERSION', '1.1.1' );
define( 'MCWC_FILE', __FILE__ );
define( 'MCWC_PATH', plugin_dir_path( __FILE__ ) );
define( 'MCWC_URL', plugin_dir_url( __FILE__ ) );

// WooCommerce HPOS (custom order tables) uyumluluğu.
add_action( 'before_woocommerce_init', function () {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	}
} );

require_once MCWC_PATH . 'includes/class-mcwc-logger.php';
require_once MCWC_PATH . 'includes/class-mcwc-api-client.php';
require_once MCWC_PATH . 'includes/class-mcwc-ajax.php';
require_once MCWC_PATH . 'includes/class-mcwc-plugin.php';

add_action( 'plugins_loaded', array( 'MCWC_Plugin', 'instance' ), 11 );
