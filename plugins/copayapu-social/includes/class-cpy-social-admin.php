<?php
/**
 * Panel WooCommerce > Marketing social: ventas por fuente/medio/campaña, clics en compartir,
 * generador de enlaces de campaña y ajustes de perfiles.
 */

defined( 'ABSPATH' ) || exit;

final class Copayapu_Social_Admin {

	const SLUG = 'cpy-marketing-social';
	private static string $hook = '';

	public static function init(): void {
		add_action( 'admin_menu', [ __CLASS__, 'menu' ], 61 );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'recursos' ] );
		add_action( 'admin_post_cpy_social_guardar', [ __CLASS__, 'guardar' ] );
		add_action( 'admin_post_cpy_social_reiniciar', [ __CLASS__, 'reiniciar_clics' ] );
		add_filter( 'plugin_action_links_' . plugin_basename( CPY_SOC_FILE ), function ( $links ) {
			array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">Panel</a>' );
			return $links;
		} );
	}

	public static function url( array $extra = [] ): string {
		return add_query_arg( array_merge( [ 'page' => self::SLUG ], $extra ), admin_url( 'admin.php' ) );
	}

	public static function menu(): void {
		self::$hook = (string) add_submenu_page( 'woocommerce', 'Marketing social Copayapu', 'Marketing social', 'manage_woocommerce', self::SLUG, [ __CLASS__, 'pagina' ] );
	}

	public static function recursos( $hook ): void {
		if ( $hook === self::$hook ) {
			wp_enqueue_style( 'cpy-social-admin', CPY_SOC_URL . 'assets/admin.css', [], CPY_SOC_VERSION );
			wp_enqueue_script( 'cpy-social-admin', CPY_SOC_URL . 'assets/admin.js', [], CPY_SOC_VERSION, true );
		}
	}

	public static function guardar(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'No tienes permisos para esta acción.', 403 );
		}
		check_admin_referer( 'cpy_social_guardar' );
		$campos = [ 'instagram', 'facebook', 'tiktok', 'whatsapp', 'mensaje_wa', 'hashtag', 'barra_superior', 'boton_flotante' ];
		$datos  = [];
		foreach ( $campos as $c ) {
			$datos[ $c ] = isset( $_POST[ $c ] ) ? sanitize_text_field( wp_unslash( $_POST[ $c ] ) ) : '';
		}
		Copayapu_Social::guardar_ajustes( $datos );
		wp_safe_redirect( self::url( [ 'cpy_ok' => 1 ] ) . '#ajustes' );
		exit;
	}

	public static function reiniciar_clics(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'No tienes permisos para esta acción.', 403 );
		}
		check_admin_referer( 'cpy_social_reiniciar' );
		delete_option( Copayapu_Social::CLICS );
		wp_safe_redirect( self::url() . '#clics' );
		exit;
	}

	/** Agrupa los pedidos por fuente / medio / campaña. */
	private static function ventas_por_origen(): array {
		$pedidos = wc_get_orders( [ 'type' => 'shop_order', 'status' => [ 'processing', 'completed', 'on-hold' ], 'limit' => 500, 'orderby' => 'date', 'order' => 'DESC' ] );
		$filas   = [];
		$tot     = [ 'pedidos' => 0, 'ingresos' => 0.0, 'atribuidos' => 0, 'ingresos_atr' => 0.0, 'referidos' => 0 ];
		foreach ( $pedidos as $o ) {
			$fuente = (string) $o->get_meta( '_cpy_utm_source' );
			$medio  = (string) $o->get_meta( '_cpy_utm_medium' );
			$camp   = (string) $o->get_meta( '_cpy_utm_campaign' );
			$via    = 'Copayapu Social';
			if ( '' === $fuente && 'campania' === $o->get_meta( '_cpy_origen_guardado' ) ) {
				// Llegó por un enlace con cupón o de referido, sin parámetros UTM.
				$cupon  = strtoupper( (string) $o->get_meta( '_cpy_cupon' ) );
				$fuente = $o->get_meta( '_cpy_ref' ) ? 'referido' : 'enlace con cupón';
				$medio  = $o->get_meta( '_cpy_ref' ) ? 'referral' : '';
				$camp   = $cupon ? 'cupón ' . $cupon : '';
			}
			if ( '' === $fuente ) {
				// Respaldo: atribución nativa de WooCommerce (sourcebuster).
				$fuente = (string) $o->get_meta( '_wc_order_attribution_utm_source' );
				$medio  = (string) $o->get_meta( '_wc_order_attribution_utm_medium' );
				$camp   = (string) $o->get_meta( '_wc_order_attribution_utm_campaign' );
				$via    = 'Atribución WooCommerce';
				if ( '' === $fuente ) {
					$tipo   = (string) $o->get_meta( '_wc_order_attribution_source_type' );
					$fuente = match ( $tipo ) {
						'typein'  => '(directo)',
						'organic' => '(buscador)',
						'referral' => '(sitio de referencia)',
						'admin'   => '(creado en el panel)',
						default   => $o->get_meta( '_cpy_origen_guardado' ) ? '(directo)' : '(sin dato: pedido de ejemplo)',
					};
					$via = '—';
				}
			}
			$total = (float) $o->get_total();
			$clave = $fuente . '|' . $medio . '|' . $camp;
			if ( ! isset( $filas[ $clave ] ) ) {
				$filas[ $clave ] = [ 'fuente' => $fuente, 'medio' => $medio, 'campania' => $camp, 'via' => $via, 'pedidos' => 0, 'ingresos' => 0.0, 'cupones' => [] ];
			}
			++$filas[ $clave ]['pedidos'];
			$filas[ $clave ]['ingresos'] += $total;
			foreach ( $o->get_coupon_codes() as $cc ) {
				$filas[ $clave ]['cupones'][ strtoupper( $cc ) ] = true;
			}
			++$tot['pedidos'];
			$tot['ingresos'] += $total;
			if ( '' !== $medio || '' !== $camp ) {
				++$tot['atribuidos'];
				$tot['ingresos_atr'] += $total;
			}
			if ( $o->get_meta( '_cpy_ref' ) ) {
				++$tot['referidos'];
			}
		}
		uasort( $filas, fn( $a, $b ) => $b['ingresos'] <=> $a['ingresos'] );
		return [ $filas, $tot ];
	}

	public static function pagina(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		[ $filas, $tot ] = self::ventas_por_origen();
		$clics = get_option( Copayapu_Social::CLICS, [] );
		$clics = is_array( $clics ) ? $clics : [];
		$n_cl  = 0;
		foreach ( $clics as $ctx ) {
			$n_cl += array_sum( (array) $ctx );
		}
		$a = Copayapu_Social::ajustes();

		echo '<div class="wrap cpy-soc-admin"><h1>Marketing social Copayapu</h1>';
		echo '<p class="cpy-lead">Mide qué redes, campañas e influencers traen ventas. Cada enlace que se comparte desde la tienda lleva parámetros UTM; el primer contacto se guarda 30 días y se copia al pedido al comprar.</p>';
		if ( isset( $_GET['cpy_ok'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>Ajustes guardados.</p></div>';
		}

		$tarjetas = [
			[ 'Pedidos con campaña', $tot['atribuidos'] . ' de ' . $tot['pedidos'], 'llegaron por un enlace con UTM o de referido' ],
			[ 'Ventas atribuidas', wp_strip_all_tags( wc_price( $tot['ingresos_atr'] ) ), 'de ' . wp_strip_all_tags( wc_price( $tot['ingresos'] ) ) . ' en total' ],
			[ 'Clics en compartir', (string) $n_cl, 'botones de la ficha, la confirmación y WhatsApp' ],
			[ 'Ventas por referidos', (string) $tot['referidos'], 'pedidos con enlace «Invita a un amigo»' ],
		];
		echo '<div class="cpy-cards">';
		foreach ( $tarjetas as [ $t, $v, $d ] ) {
			echo '<div class="cpy-card"><span class="cpy-card__t">' . esc_html( $t ) . '</span><strong class="cpy-card__v">' . esc_html( $v ) . '</strong><span class="cpy-card__d">' . esc_html( $d ) . '</span></div>';
		}
		echo '</div>';

		// Ventas por origen.
		echo '<div class="cpy-box"><h2>Ventas por fuente, medio y campaña</h2><table class="widefat striped"><thead><tr><th>Fuente</th><th>Medio</th><th>Campaña</th><th>Pedidos</th><th>Ingresos</th><th>Cupones usados</th><th>Dato tomado de</th></tr></thead><tbody>';
		foreach ( $filas as $f ) {
			echo '<tr><td><strong>' . esc_html( $f['fuente'] ) . '</strong></td><td>' . esc_html( $f['medio'] ?: '—' ) . '</td><td>' . esc_html( $f['campania'] ?: '—' ) . '</td><td>' . esc_html( (string) $f['pedidos'] ) . '</td><td>' . wp_kses_post( wc_price( $f['ingresos'] ) ) . '</td><td>' . esc_html( $f['cupones'] ? implode( ', ', array_keys( $f['cupones'] ) ) : '—' ) . '</td><td>' . esc_html( $f['via'] ) . '</td></tr>';
		}
		if ( ! $filas ) {
			echo '<tr><td colspan="7">Aún no hay pedidos.</td></tr>';
		}
		echo '</tbody></table></div>';

		// Clics.
		echo '<div class="cpy-cols"><div class="cpy-box" id="clics"><h2>Clics en botones de compartir</h2><table class="widefat striped"><thead><tr><th>Red / botón</th><th>Ficha de producto</th><th>Confirmación</th><th>Referidos</th><th>Flotante y perfiles</th><th>Total</th></tr></thead><tbody>';
		$nombres = Copayapu_Social::REDES + [ 'whatsapp_flotante' => 'WhatsApp (botón flotante)', 'perfil_instagram' => 'Perfil de Instagram', 'perfil_facebook' => 'Perfil de Facebook', 'perfil_tiktok' => 'Perfil de TikTok' ];
		foreach ( $nombres as $red => $label ) {
			$c = (array) ( $clics[ $red ] ?? [] );
			if ( ! $c ) {
				continue;
			}
			$otros = (int) ( $c['flotante'] ?? 0 ) + (int) ( $c['perfiles'] ?? 0 );
			echo '<tr><td>' . esc_html( $label ) . '</td><td>' . esc_html( (string) ( $c['producto'] ?? 0 ) ) . '</td><td>' . esc_html( (string) ( $c['gracias'] ?? 0 ) ) . '</td><td>' . esc_html( (string) ( $c['referidos'] ?? 0 ) ) . '</td><td>' . esc_html( (string) $otros ) . '</td><td><strong>' . esc_html( (string) array_sum( $c ) ) . '</strong></td></tr>';
		}
		if ( ! $clics ) {
			echo '<tr><td colspan="6">Todavía no hay clics registrados.</td></tr>';
		}
		echo '</tbody></table><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="cpy-mini">';
		wp_nonce_field( 'cpy_social_reiniciar' );
		echo '<input type="hidden" name="action" value="cpy_social_reiniciar"><button class="button-link">Reiniciar contadores</button></form></div>';

		// Generador de enlaces.
		$cupones = get_posts( [ 'post_type' => 'shop_coupon', 'post_status' => 'publish', 'posts_per_page' => 50, 'orderby' => 'title', 'order' => 'ASC' ] );
		echo '<div class="cpy-box" id="generador"><h2>Generador de enlaces de campaña</h2><p>Crea el enlace para una publicación, un influencer o una campaña. Si eliges un cupón, se aplica solo al abrir el enlace.</p>';
		echo '<div class="cpy-gen" data-cpy-gen><p><label>Página de destino<br><input type="url" class="regular-text" data-k="url" value="' . esc_attr( home_url( '/' ) ) . '"></label></p>';
		echo '<p><label>Red o fuente (utm_source)<br><select data-k="utm_source"><option>instagram</option><option>facebook</option><option>tiktok</option><option>whatsapp</option><option>influencer</option><option>email</option><option>google</option></select></label> ';
		echo '<label>Medio (utm_medium)<br><select data-k="utm_medium"><option>social</option><option>influencer</option><option>paid_social</option><option>email</option><option>referral</option></select></label></p>';
		echo '<p><label>Campaña (utm_campaign)<br><input type="text" data-k="utm_campaign" value="desierto_florido"></label> <label>Contenido (opcional)<br><input type="text" data-k="utm_content" placeholder="reel_canastas"></label></p>';
		echo '<p><label>Cupón automático<br><select data-k="cupon"><option value="">Sin cupón</option>';
		foreach ( $cupones as $c ) {
			echo '<option value="' . esc_attr( $c->post_title ) . '">' . esc_html( strtoupper( $c->post_title ) ) . '</option>';
		}
		echo '</select></label></p><p><input type="text" class="large-text code" readonly data-salida aria-label="Enlace generado"></p><p><button type="button" class="button button-primary" data-copiar>Copiar enlace</button> <a class="button" href="#" target="_blank" rel="noopener" data-probar>Probar enlace</a></p></div></div></div>';

		// Enlaces sugeridos.
		$sugeridos = [
			[ 'Instagram · campaña Desierto Florido', 'instagram', 'social', 'desierto_florido', 'FLORIDO15', get_term_link( 'canastas-de-regalo', 'product_cat' ) ],
			[ 'Influencer @camila (código de referido)', 'influencer', 'influencer', 'microinfluencers', 'CAMILA10', home_url( '/' ) ],
			[ 'TikTok · reseñas con #' . $a['hashtag'], 'tiktok', 'social', 'resenas_ugc', 'RESENA10', home_url( '/' ) ],
			[ 'Programa «Invita a un amigo»', 'referido', 'referral', 'invita_amigo', Copayapu_Social_Campanias::CUPON_REFERIDOS, home_url( '/' ) ],
		];
		echo '<div class="cpy-box"><h2>Enlaces de campaña listos para usar</h2><table class="widefat striped"><thead><tr><th>Uso</th><th>Enlace</th><th></th></tr></thead><tbody>';
		foreach ( $sugeridos as [ $uso, $src, $med, $camp, $cupon, $dest ] ) {
			if ( is_wp_error( $dest ) ) {
				$dest = home_url( '/' );
			}
			$extra = wc_get_coupon_id_by_code( $cupon ) ? [ 'cupon' => $cupon ] : [];
			$link  = Copayapu_Social::con_utm( (string) $dest, $src, $med, $camp, $extra );
			echo '<tr><td>' . esc_html( $uso ) . '</td><td><code class="cpy-link">' . esc_html( $link ) . '</code></td><td><button type="button" class="button" data-copiar-texto="' . esc_attr( $link ) . '">Copiar</button></td></tr>';
		}
		echo '</tbody></table></div>';

		// Ajustes.
		echo '<div class="cpy-box" id="ajustes"><h2>Perfiles y botones</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'cpy_social_guardar' );
		echo '<input type="hidden" name="action" value="cpy_social_guardar"><table class="form-table" role="presentation">';
		$campos = [ 'instagram' => 'Usuario de Instagram', 'facebook' => 'Página de Facebook', 'tiktok' => 'Usuario de TikTok', 'whatsapp' => 'WhatsApp de la tienda (solo números, con código de país)', 'mensaje_wa' => 'Mensaje inicial de WhatsApp', 'hashtag' => 'Hashtag de la marca (sin #)' ];
		foreach ( $campos as $k => $label ) {
			echo '<tr><th scope="row"><label for="cpy_' . esc_attr( $k ) . '">' . esc_html( $label ) . '</label></th><td><input type="text" class="regular-text" id="cpy_' . esc_attr( $k ) . '" name="' . esc_attr( $k ) . '" value="' . esc_attr( (string) $a[ $k ] ) . '">';
			if ( 'whatsapp' === $k ) {
				echo '<p class="description">Vacío: el botón flotante abre WhatsApp para compartir la página con un contacto (negocio ficticio sin número real).</p>';
			}
			echo '</td></tr>';
		}
		echo '<tr><th scope="row">Mostrar</th><td><label><input type="checkbox" name="barra_superior" value="1"' . checked( (int) $a['barra_superior'], 1, false ) . '> Barra superior con perfiles sociales</label><br><label><input type="checkbox" name="boton_flotante" value="1"' . checked( (int) $a['boton_flotante'], 1, false ) . '> Botón flotante de WhatsApp</label></td></tr>';
		echo '</table><button class="button button-primary">Guardar ajustes</button></form></div>';

		echo '<div class="cpy-box"><h2>¿Cómo aporta cada mecanismo?</h2><ul class="cpy-def">';
		echo '<li><strong>Captación</strong>: botones para compartir con UTM, metadatos Open Graph (la publicación muestra foto, nombre y precio), enlaces de campaña con cupón automático y perfiles en la cabecera y el pie.</li>';
		echo '<li><strong>Interacción</strong>: botón flotante de WhatsApp, hashtag de marca y cupón RESENA10 por reseña con foto.</li>';
		echo '<li><strong>Fidelización</strong>: programa «Invita a un amigo» desde la confirmación de compra y Mi cuenta (cupón AMIGO10 para el amigo).</li>';
		echo '<li><strong>Medición</strong>: cada pedido guarda fuente, medio, campaña, referido y cupón del enlace (ver el recuadro «Origen de la venta» en el detalle del pedido).</li>';
		echo '</ul></div></div>';
	}
}
