<?php
/**
 * Plugin Name:       Copayapu Social — marketing social
 * Description:       Marketing social para WooCommerce: botones para compartir con UTM, metadatos Open Graph y Twitter Card, perfiles sociales, botón flotante de WhatsApp, atribución de ventas por campaña, enlaces con cupón automático (?cupon=) y programa de referidos «Invita a un amigo».
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            Michael Taborda Escobar (proyecto académico INACAP)
 * License:           GPL-2.0-or-later
 * Text Domain:       copayapu-social
 * WC requires at least: 9.0
 * WC tested up to:   11.3
 */

defined( 'ABSPATH' ) || exit;

define( 'CPY_SOC_VERSION', '1.0.0' );
define( 'CPY_SOC_FILE', __FILE__ );
define( 'CPY_SOC_DIR', plugin_dir_path( __FILE__ ) );
define( 'CPY_SOC_URL', plugin_dir_url( __FILE__ ) );

require_once CPY_SOC_DIR . 'includes/class-cpy-social.php';
require_once CPY_SOC_DIR . 'includes/class-cpy-social-compartir.php';
require_once CPY_SOC_DIR . 'includes/class-cpy-social-campanias.php';
require_once CPY_SOC_DIR . 'includes/class-cpy-social-admin.php';

add_action( 'before_woocommerce_init', function () {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CPY_SOC_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', CPY_SOC_FILE, true );
	}
} );

/**
 * Instalación: ajustes por defecto y cupón AMIGO10 del programa de referidos.
 * El instalador de la tienda puede llamarla directamente si activa el plugin sin el gancho de activación.
 */
function cpy_social_instalar(): void {
	if ( false === get_option( Copayapu_Social::OPCION ) ) {
		add_option( Copayapu_Social::OPCION, Copayapu_Social::ajustes_por_defecto(), '', false );
	}
	if ( class_exists( 'WC_Coupon' ) ) {
		Copayapu_Social_Campanias::crear_cupon_referidos();
	}
}
register_activation_hook( __FILE__, 'cpy_social_instalar' );

add_action( 'plugins_loaded', function () {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', function () {
			echo '<div class="notice notice-error"><p><strong>Copayapu Social</strong> necesita WooCommerce activo.</p></div>';
		} );
		return;
	}
	Copayapu_Social_Compartir::init();
	Copayapu_Social_Campanias::init();
	if ( is_admin() ) {
		Copayapu_Social_Admin::init();
	}
} );
