<?php
/**
 * Plugin Name: Copayapu Instalador
 * Description: Arma la tienda Copayapu en un hosting compartido sin consola: instala WooCommerce, Storefront y Webpay Plus, carga el catálogo, los envíos, los cupones y los plugins propios (recomendador y marketing social). Se ejecuta paso a paso desde Herramientas → Instalar Copayapu.
 * Version: 1.0.0
 * Author: Michael Taborda Escobar (proyecto académico INACAP)
 * Requires at least: 6.8
 * Requires PHP: 8.1
 * Text Domain: copayapu-instalador
 */

defined( 'ABSPATH' ) || exit;

define( 'CPYI_DIR', plugin_dir_path( __FILE__ ) );

/** Pasos del instalador, en el orden en que se ejecutan. */
function cpyi_pasos() {
	return [
		'woocommerce'  => 'Instalar y activar WooCommerce',
		'storefront'   => 'Instalar y activar el tema Storefront',
		'transbank'    => 'Instalar y activar Webpay Plus (Transbank)',
		'idioma'       => 'Idioma del sitio: español de Chile',
		'traducciones' => 'Traducciones de WordPress, WooCommerce y Storefront',
		'sitio'        => 'Nombre del sitio, zona horaria y enlaces permanentes',
		'script_01'    => '01 · Tienda: moneda, impuestos, envíos y páginas legales',
		'script_02'    => '02 · Catálogo: 15 productos, categorías, atributos y reseñas',
		'script_03'    => '03 · Operación: cupones, clientes, pedidos y menús',
		'script_04'    => '04 · Ajustes visuales del tema',
		'script_05'    => '05 · Webpay Plus en ambiente de integración',
		'propios'      => 'Plugins propios: recomendador y marketing social',
		'aviso'        => 'Aviso de tienda de demostración',
		'final'        => 'Cierre: reglas de enlaces, entrenamiento del recomendador y limpieza',
	];
}

add_action( 'admin_menu', function () {
	add_management_page( 'Instalar Copayapu', 'Instalar Copayapu', 'manage_options', 'copayapu-instalador', 'cpyi_pagina' );
} );

/** Pantalla del instalador. */
function cpyi_pagina() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$hechos = get_option( 'cpyi_hechos', [] );
	$nonce  = wp_create_nonce( 'cpyi_paso' );
	?>
	<div class="wrap">
		<h1>Instalar la tienda Copayapu</h1>
		<p>Ejecuta los pasos en orden. Cada paso es una petición corta para no superar el tiempo máximo del hosting compartido; si alguno falla, se puede repetir solo ese paso.</p>
		<p><button class="button button-primary" id="cpyi-todo">Ejecutar todos los pendientes</button></p>
		<table class="widefat striped" style="max-width:980px">
			<thead><tr><th>Paso</th><th>Estado</th><th></th></tr></thead>
			<tbody>
			<?php foreach ( cpyi_pasos() as $clave => $nombre ) : ?>
				<tr data-paso="<?php echo esc_attr( $clave ); ?>">
					<td><?php echo esc_html( $nombre ); ?></td>
					<td class="cpyi-estado"><?php echo isset( $hechos[ $clave ] ) ? '✅ Listo (' . esc_html( $hechos[ $clave ] ) . ')' : '—'; ?></td>
					<td><button class="button cpyi-uno">Ejecutar</button></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<h2>Registro</h2>
		<pre id="cpyi-log" style="background:#1d2327;color:#e5e5e5;padding:12px;max-width:980px;max-height:420px;overflow:auto;white-space:pre-wrap"></pre>
	</div>
	<script>
	(function () {
		const nonce = <?php echo wp_json_encode( $nonce ); ?>;
		const log = document.getElementById('cpyi-log');
		const escribir = (t) => { log.textContent += t + '\n'; log.scrollTop = log.scrollHeight; };
		async function ejecutar(fila) {
			const paso = fila.dataset.paso, celda = fila.querySelector('.cpyi-estado');
			celda.textContent = '⏳ Ejecutando…';
			escribir('▶ ' + paso);
			try {
				const cuerpo = new URLSearchParams({ action: 'cpyi_paso', paso, _ajax_nonce: nonce });
				const r = await fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: cuerpo });
				const texto = await r.text();
				let j; try { j = JSON.parse(texto); } catch (e) { throw new Error('Respuesta no válida (HTTP ' + r.status + '): ' + texto.slice(0, 400)); }
				if (!j.success) { throw new Error((j.data && j.data.mensaje) || 'Error desconocido'); }
				celda.textContent = '✅ Listo (' + j.data.hora + ')';
				if (j.data.salida) { escribir(j.data.salida.trim()); }
				return true;
			} catch (e) {
				celda.textContent = '❌ ' + e.message;
				escribir('✖ ' + e.message);
				return false;
			}
		}
		document.querySelectorAll('.cpyi-uno').forEach(b => b.addEventListener('click', (ev) => { ev.preventDefault(); ejecutar(b.closest('tr')); }));
		document.getElementById('cpyi-todo').addEventListener('click', async (ev) => {
			ev.preventDefault();
			for (const fila of document.querySelectorAll('tr[data-paso]')) {
				if (fila.querySelector('.cpyi-estado').textContent.startsWith('✅')) { continue; }
				if (!(await ejecutar(fila))) { escribir('Instalación detenida. Corrige el error y vuelve a ejecutar.'); return; }
			}
			escribir('Instalación completa. Abre la tienda en una pestaña nueva para revisarla.');
		});
	})();
	</script>
	<?php
}

add_action( 'wp_ajax_cpyi_paso', function () {
	check_ajax_referer( 'cpyi_paso' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( [ 'mensaje' => 'Se necesita una cuenta de administrador.' ], 403 );
	}
	$paso = sanitize_key( wp_unslash( $_POST['paso'] ?? '' ) );
	if ( ! isset( cpyi_pasos()[ $paso ] ) ) {
		wp_send_json_error( [ 'mensaje' => 'Paso desconocido.' ], 400 );
	}
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}
	wp_raise_memory_limit( 'admin' );
	ob_start();
	try {
		$resultado = call_user_func( 'cpyi_paso_' . $paso );
	} catch ( Throwable $e ) {
		$resultado = new WP_Error( 'cpyi', $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ')' );
	}
	$salida = ob_get_clean();
	if ( is_wp_error( $resultado ) ) {
		wp_send_json_error( [ 'mensaje' => $resultado->get_error_message(), 'salida' => $salida ] );
	}
	$hechos          = get_option( 'cpyi_hechos', [] );
	$hechos[ $paso ] = wp_date( 'd/m H:i' );
	update_option( 'cpyi_hechos', $hechos, false );
	wp_send_json_success( [ 'hora' => $hechos[ $paso ], 'salida' => trim( $salida . "\n" . ( is_string( $resultado ) ? $resultado : '' ) ) ] );
} );

/* ---------- Utilidades ---------- */

function cpyi_incluir_admin() {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/misc.php';
	require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
	require_once ABSPATH . 'wp-admin/includes/theme.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
}

/** Instala un plugin desde WordPress.org (si falta) y lo activa ejecutando su rutina de activación. */
function cpyi_plugin( $slug, $archivo ) {
	cpyi_incluir_admin();
	$ruta = $slug . '/' . $archivo;
	if ( ! file_exists( WP_PLUGIN_DIR . '/' . $ruta ) ) {
		$api = plugins_api( 'plugin_information', [ 'slug' => $slug, 'fields' => [ 'sections' => false ] ] );
		if ( is_wp_error( $api ) ) {
			return $api;
		}
		$skin = new WP_Ajax_Upgrader_Skin();
		$up   = new Plugin_Upgrader( $skin );
		$ok   = $up->install( $api->download_link );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		if ( ! $ok ) {
			$errores = $skin->get_errors();
			return is_wp_error( $errores ) && $errores->has_errors() ? $errores : new WP_Error( 'cpyi', 'No se pudo instalar ' . $slug . '.' );
		}
		echo 'Instalado ' . esc_html( $slug ) . ' ' . esc_html( $api->version ) . "\n";
	}
	if ( ! file_exists( WP_PLUGIN_DIR . '/' . $ruta ) ) {
		// El archivo principal no se llama como se esperaba: se busca por su cabecera.
		wp_clean_plugins_cache( false );
		$encontrados = get_plugins( '/' . $slug );
		if ( ! $encontrados ) {
			return new WP_Error( 'cpyi', 'No se encontró el archivo principal de ' . $slug . '.' );
		}
		$ruta = $slug . '/' . array_key_first( $encontrados );
	}
	if ( ! is_plugin_active( $ruta ) ) {
		$act = activate_plugin( $ruta );
		if ( is_wp_error( $act ) ) {
			return $act;
		}
	}
	return 'Activo: ' . $ruta;
}

/** Ejecuta uno de los scripts de configuración del proyecto (los mismos que usan Docker y Playground). */
function cpyi_script( $archivo ) {
	if ( ! class_exists( 'WooCommerce' ) ) {
		return new WP_Error( 'cpyi', 'WooCommerce no está activo; ejecuta primero el paso 1.' );
	}
	if ( ! defined( 'CPY_ASSETS' ) ) {
		define( 'CPY_ASSETS', CPYI_DIR . 'datos/assets/' );
	}
	if ( ! defined( 'CPY_SETUP' ) ) {
		define( 'CPY_SETUP', CPYI_DIR . 'datos/setup/' );
	}
	cpyi_incluir_admin();
	require CPYI_DIR . 'datos/setup/' . $archivo;
	return '';
}

/* ---------- Pasos ---------- */

function cpyi_paso_woocommerce() {
	$r = cpyi_plugin( 'woocommerce', 'woocommerce.php' );
	delete_transient( '_wc_activation_redirect' );
	update_option( 'woocommerce_onboarding_profile', [ 'skipped' => true ] );
	update_option( 'woocommerce_coming_soon', 'no' );
	return $r;
}

function cpyi_paso_storefront() {
	cpyi_incluir_admin();
	if ( ! wp_get_theme( 'storefront' )->exists() ) {
		$api = themes_api( 'theme_information', [ 'slug' => 'storefront', 'fields' => [ 'sections' => false ] ] );
		if ( is_wp_error( $api ) ) {
			return $api;
		}
		$up = new Theme_Upgrader( new WP_Ajax_Upgrader_Skin() );
		$ok = $up->install( $api->download_link );
		if ( is_wp_error( $ok ) || ! $ok ) {
			return is_wp_error( $ok ) ? $ok : new WP_Error( 'cpyi', 'No se pudo instalar Storefront.' );
		}
	}
	switch_theme( 'storefront' );
	return 'Tema activo: ' . wp_get_theme()->get( 'Name' ) . ' ' . wp_get_theme()->get( 'Version' );
}

function cpyi_paso_transbank() {
	return cpyi_plugin( 'transbank-webpay-plus-rest', 'webpay-rest.php' );
}

function cpyi_paso_idioma() {
	cpyi_incluir_admin();
	require_once ABSPATH . 'wp-admin/includes/translation-install.php';
	$ok = wp_download_language_pack( 'es_CL' );
	if ( ! $ok ) {
		return new WP_Error( 'cpyi', 'No se pudo descargar el paquete de idioma es_CL.' );
	}
	update_option( 'WPLANG', 'es_CL' );
	return 'Idioma del sitio: es_CL';
}

function cpyi_paso_traducciones() {
	cpyi_incluir_admin();
	wp_clean_update_cache();
	wp_update_plugins();
	wp_update_themes();
	$pendientes = wp_get_translation_updates();
	if ( ! $pendientes ) {
		return 'No hay traducciones pendientes.';
	}
	$up = new Language_Pack_Upgrader( new Automatic_Upgrader_Skin() );
	$up->bulk_upgrade( $pendientes );
	return 'Traducciones instaladas: ' . implode( ', ', array_map( fn( $t ) => $t->slug . ' (' . $t->language . ')', $pendientes ) );
}

function cpyi_paso_sitio() {
	update_option( 'blogname', 'Copayapu, Sabores de Atacama' );
	update_option( 'blogdescription', 'Productos de los valles de Copiapó y del Huasco' );
	update_option( 'timezone_string', 'America/Santiago' );
	update_option( 'date_format', 'd/m/Y' );
	update_option( 'blog_public', '0' ); // Negocio ficticio: que no lo indexen los buscadores.
	global $wp_rewrite;
	$wp_rewrite->set_permalink_structure( '/%postname%/' );
	flush_rewrite_rules( true );
	return 'Sitio configurado.';
}

function cpyi_paso_script_01() { return cpyi_script( '01-configuracion.php' ); }
function cpyi_paso_script_02() { return cpyi_script( '02-catalogo.php' ); }
function cpyi_paso_script_03() { return cpyi_script( '03-operacion.php' ); }
function cpyi_paso_script_04() { return cpyi_script( '04-ajustes-visuales.php' ); }
function cpyi_paso_script_05() { return cpyi_script( '05-pagos.php' ); }

/** Copia los plugins propios incluidos en el paquete y los activa. */
function cpyi_paso_propios() {
	cpyi_incluir_admin();
	if ( ! WP_Filesystem() ) {
		return new WP_Error( 'cpyi', 'No hay acceso directo al sistema de archivos.' );
	}
	$salida = [];
	foreach ( glob( CPYI_DIR . 'incluidos/*', GLOB_ONLYDIR ) as $origen ) {
		$slug    = basename( $origen );
		$destino = WP_PLUGIN_DIR . '/' . $slug;
		wp_mkdir_p( $destino );
		$copia = copy_dir( $origen, $destino );
		if ( is_wp_error( $copia ) ) {
			return $copia;
		}
		wp_clean_plugins_cache( false );
		$encontrados = get_plugins( '/' . $slug );
		if ( ! $encontrados ) {
			return new WP_Error( 'cpyi', 'No se encontró el archivo principal de ' . $slug . '.' );
		}
		$ruta = $slug . '/' . array_key_first( $encontrados );
		if ( ! is_plugin_active( $ruta ) ) {
			$act = activate_plugin( $ruta );
			if ( is_wp_error( $act ) ) {
				return $act;
			}
		}
		$salida[] = 'Activo: ' . $ruta;
	}
	return implode( "\n", $salida );
}

/** Franja superior que aclara que es un proyecto académico con un negocio ficticio. */
function cpyi_paso_aviso() {
	update_option( 'woocommerce_demo_store', 'no' );
	wp_mkdir_p( WP_CONTENT_DIR . '/mu-plugins' );
	$codigo = <<<'PHP'
<?php
/**
 * Plugin Name: Copayapu - Aviso de demostración
 * Description: Franja superior que explica que la tienda es un proyecto académico con un negocio ficticio.
 */
add_action( 'wp_body_open', function () {
	if ( is_admin() ) { return; }
	echo '<div class="cpy-demo" role="note"><strong>Tienda de demostración · Proyecto académico INACAP.</strong> Copayapu es un negocio ficticio: no se venden ni se despachan productos. Para probar la compra usa Webpay Plus en modo de pruebas o «Transferencia bancaria».</div>';
} );
add_action( 'wp_head', function () {
	echo '<style>.cpy-demo{background:#2F3D14;color:#EEF2E2;font-size:14px;line-height:1.45;padding:10px 16px;text-align:center}.cpy-demo strong{color:#fff}</style>';
} );
PHP;
	file_put_contents( WP_CONTENT_DIR . '/mu-plugins/copayapu-aviso-demo.php', $codigo );
	return 'Aviso de demostración instalado.';
}

function cpyi_paso_final() {
	delete_transient( '_wc_activation_redirect' );
	update_option( 'woocommerce_coming_soon', 'no' );
	update_option( 'woocommerce_task_list_hidden', 'yes' );
	/** Los plugins propios engancharse aquí (por ejemplo, para entrenar el recomendador). */
	do_action( 'cpy_instalador_final' );
	flush_rewrite_rules( true );
	if ( function_exists( 'wc_delete_product_transients' ) ) {
		wc_delete_product_transients();
	}
	return 'Listo. Tienda disponible en ' . home_url( '/' );
}
