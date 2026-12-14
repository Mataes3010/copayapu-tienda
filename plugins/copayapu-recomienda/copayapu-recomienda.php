<?php
/**
 * Plugin Name:       Copayapu Recomienda — recomendador híbrido
 * Description:       Sistema de recomendación híbrido para WooCommerce: filtrado colaborativo ítem-ítem con reglas de asociación, similitud de contenido TF-IDF y popularidad. Personaliza la portada, la ficha de producto y el carrito según la navegación, el carrito y el historial de compras del cliente.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            Michael Taborda Escobar (proyecto académico INACAP)
 * License:           GPL-2.0-or-later
 * Text Domain:       copayapu-recomienda
 * WC requires at least: 9.0
 * WC tested up to:   11.3
 */

defined( 'ABSPATH' ) || exit;

define( 'CPY_REC_VERSION', '1.0.0' );
define( 'CPY_REC_FILE', __FILE__ );
define( 'CPY_REC_DIR', plugin_dir_path( __FILE__ ) );
define( 'CPY_REC_URL', plugin_dir_url( __FILE__ ) );

require_once CPY_REC_DIR . 'includes/class-cpy-rec-modelo.php';
require_once CPY_REC_DIR . 'includes/class-cpy-rec-perfil.php';
require_once CPY_REC_DIR . 'includes/class-cpy-rec-front.php';
require_once CPY_REC_DIR . 'includes/class-cpy-rec-admin.php';

// Compatibilidad declarada con pedidos HPOS y con el carrito/checkout de bloques.
add_action( 'before_woocommerce_init', function () {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CPY_REC_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', CPY_REC_FILE, true );
	}
} );

/**
 * Instalación: programa el reentrenamiento diario y entrena el modelo por primera vez.
 * El instalador de la tienda puede llamarla directamente si activa el plugin sin el gancho de activación.
 */
function cpy_rec_instalar(): void {
	if ( ! wp_next_scheduled( 'cpy_rec_entrenar_diario' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'cpy_rec_entrenar_diario' );
	}
	if ( class_exists( 'WooCommerce' ) && function_exists( 'wc_get_products' ) ) {
		Copayapu_Rec_Modelo::entrenar( 'instalación del plugin' );
	}
}
register_activation_hook( __FILE__, 'cpy_rec_instalar' );

register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( 'cpy_rec_entrenar_diario' );
} );

add_action( 'plugins_loaded', function () {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', function () {
			echo '<div class="notice notice-error"><p><strong>Copayapu Recomienda</strong> necesita WooCommerce activo.</p></div>';
		} );
		return;
	}
	Copayapu_Rec_Modelo::init();
	Copayapu_Rec_Perfil::init();
	Copayapu_Rec_Front::init();
	if ( is_admin() ) {
		Copayapu_Rec_Admin::init();
	}
} );
