<?php
/**
 * Difusión: botones para compartir con UTM, Open Graph / Twitter Card, perfiles sociales en la
 * cabecera y el pie, botón flotante de WhatsApp y contador anónimo de clics.
 */

defined( 'ABSPATH' ) || exit;

final class Copayapu_Social_Compartir {

	public static function init(): void {
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'recursos' ] );
		add_action( 'wp_head', [ __CLASS__, 'open_graph' ], 5 );
		add_action( 'woocommerce_share', [ __CLASS__, 'botones_producto' ] );
		add_action( 'woocommerce_thankyou', [ __CLASS__, 'botones_gracias' ], 5 );
		add_action( 'wp_footer', [ __CLASS__, 'boton_whatsapp' ] );
		add_action( 'wp_ajax_cpy_social_clic', [ __CLASS__, 'ajax_clic' ] );
		add_action( 'wp_ajax_nopriv_cpy_social_clic', [ __CLASS__, 'ajax_clic' ] );
		if ( 'storefront' === get_template() ) {
			add_action( 'storefront_before_header', [ __CLASS__, 'barra_superior' ], 5 );
			add_action( 'storefront_footer', [ __CLASS__, 'pie_perfiles' ], 15 );
		} else {
			add_action( 'wp_body_open', [ __CLASS__, 'barra_superior' ], 20 );
			add_action( 'wp_footer', [ __CLASS__, 'pie_perfiles' ], 5 );
		}
	}

	public static function recursos(): void {
		wp_enqueue_style( 'cpy-social', CPY_SOC_URL . 'assets/social.css', [], CPY_SOC_VERSION );
		wp_enqueue_script( 'cpy-social', CPY_SOC_URL . 'assets/social.js', [], CPY_SOC_VERSION, [ 'in_footer' => true, 'strategy' => 'defer' ] );
		wp_localize_script( 'cpy-social', 'cpySocial', [
			'ajax'    => admin_url( 'admin-ajax.php' ),
			'copiado' => '¡Enlace copiado!',
		] );
	}

	// ------------------------------------------------------------------ Open Graph

	public static function open_graph(): void {
		if ( defined( 'WPSEO_VERSION' ) || class_exists( 'RankMath' ) || defined( 'SEOPRESS_VERSION' ) ) {
			return; // Un plugin SEO ya imprime estos metadatos.
		}
		$sitio = get_bloginfo( 'name' );
		$meta  = [
			'og:site_name' => $sitio,
			'og:locale'    => str_replace( '-', '_', get_bloginfo( 'language' ) ),
			'og:type'      => 'website',
			'og:url'       => Copayapu_Social::url_actual(),
			'og:title'     => wp_get_document_title(),
			'og:description' => get_bloginfo( 'description' ),
		];
		$imagen = self::imagen_por_defecto();

		if ( is_singular( 'product' ) ) {
			$p = wc_get_product( get_queried_object_id() );
			if ( $p ) {
				$meta['og:type']        = 'product';
				$meta['og:title']       = $p->get_name();
				$meta['og:description'] = self::recortar( $p->get_short_description() ? $p->get_short_description() : $p->get_description() );
				$meta['product:price:amount']   = wc_format_decimal( wc_get_price_to_display( $p ), wc_get_price_decimals() );
				$meta['product:price:currency'] = get_woocommerce_currency();
				$meta['product:availability']   = $p->is_in_stock() ? 'in stock' : 'out of stock';
				if ( $p->get_sku() ) {
					$meta['product:retailer_item_id'] = $p->get_sku();
				}
				if ( $p->get_image_id() ) {
					$imagen = wp_get_attachment_image_src( $p->get_image_id(), 'full' ) ?: $imagen;
				}
			}
		} elseif ( is_front_page() ) {
			$meta['og:title'] = $sitio . ' · ' . get_bloginfo( 'description' );
		} elseif ( function_exists( 'is_product_category' ) && is_product_category() ) {
			$t = get_queried_object();
			if ( $t instanceof WP_Term ) {
				$meta['og:description'] = self::recortar( $t->description ) ?: $meta['og:description'];
				$thumb                  = (int) get_term_meta( $t->term_id, 'thumbnail_id', true );
				if ( $thumb ) {
					$imagen = wp_get_attachment_image_src( $thumb, 'full' ) ?: $imagen;
				}
			}
		}

		echo "\n<!-- Copayapu Social: Open Graph y Twitter Card -->\n";
		foreach ( $meta as $k => $v ) {
			if ( '' !== (string) $v ) {
				printf( '<meta property="%s" content="%s" />' . "\n", esc_attr( $k ), esc_attr( wp_strip_all_tags( (string) $v ) ) );
			}
		}
		if ( $imagen ) {
			printf( '<meta property="og:image" content="%s" />' . "\n", esc_url( $imagen[0] ) );
			printf( '<meta property="og:image:width" content="%d" />' . "\n<meta property=\"og:image:height\" content=\"%d\" />\n", (int) $imagen[1], (int) $imagen[2] );
		}
		printf( '<meta name="twitter:card" content="%s" />' . "\n", $imagen ? 'summary_large_image' : 'summary' );
		printf( '<meta name="twitter:title" content="%s" />' . "\n", esc_attr( wp_strip_all_tags( (string) $meta['og:title'] ) ) );
		printf( '<meta name="twitter:description" content="%s" />' . "\n", esc_attr( wp_strip_all_tags( (string) $meta['og:description'] ) ) );
		if ( $imagen ) {
			printf( '<meta name="twitter:image" content="%s" />' . "\n", esc_url( $imagen[0] ) );
		}
	}

	private static function recortar( string $texto ): string {
		return wp_html_excerpt( trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $texto ) ) ), 200, '…' );
	}

	/** Banner de campaña, logo o ícono del sitio. Devuelve [url, ancho, alto] o null. */
	private static function imagen_por_defecto(): ?array {
		static $cache = false;
		if ( false !== $cache ) {
			return $cache;
		}
		$cache  = null;
		$banner = get_posts( [ 'post_type' => 'attachment', 'title' => 'Campaña Desierto Florido', 'posts_per_page' => 1, 'fields' => 'ids', 'post_status' => 'inherit' ] );
		$ids    = array_filter( [ $banner[0] ?? 0, (int) get_theme_mod( 'custom_logo' ), (int) get_option( 'site_icon' ) ] );
		foreach ( $ids as $id ) {
			$src = wp_get_attachment_image_src( (int) $id, 'full' );
			if ( $src ) {
				$cache = $src;
				break;
			}
		}
		return $cache;
	}

	// ------------------------------------------------------------------ Botones para compartir

	/**
	 * Botones para compartir una URL. Cada red recibe la URL con utm_source=<red>,
	 * utm_medium=social y utm_campaign=<campaña>.
	 */
	public static function botones( string $url, string $texto, string $campania, string $contexto, string $imagen = '', string $titulo = 'Compartir:' ): string {
		$a     = Copayapu_Social::ajustes();
		$tag   = $a['hashtag'] ? '#' . $a['hashtag'] : '';
		$u     = fn( $red ) => Copayapu_Social::con_utm( $url, $red, 'social', $campania );
		$texto = trim( $texto );
		$links = [
			'whatsapp'  => 'https://wa.me/?text=' . rawurlencode( $texto . ' ' . $u( 'whatsapp' ) ),
			'facebook'  => 'https://www.facebook.com/sharer/sharer.php?u=' . rawurlencode( $u( 'facebook' ) ),
			'x'         => 'https://twitter.com/intent/tweet?text=' . rawurlencode( trim( $texto . ' ' . $tag ) ) . '&url=' . rawurlencode( $u( 'x' ) ),
			'pinterest' => 'https://pinterest.com/pin/create/button/?url=' . rawurlencode( $u( 'pinterest' ) ) . '&media=' . rawurlencode( $imagen ) . '&description=' . rawurlencode( $texto ),
			'telegram'  => 'https://t.me/share/url?url=' . rawurlencode( $u( 'telegram' ) ) . '&text=' . rawurlencode( $texto ),
		];
		if ( ! $imagen ) {
			unset( $links['pinterest'] );
		}
		$h = '<div class="cpy-share" data-cpy-share data-contexto="' . esc_attr( $contexto ) . '"><span class="cpy-share__t">' . esc_html( $titulo ) . '</span><div class="cpy-share__lista">';
		foreach ( $links as $red => $href ) {
			$h .= '<a class="cpy-share__b cpy-share--' . esc_attr( $red ) . '" href="' . esc_url( $href ) . '" target="_blank" rel="noopener nofollow" data-cpy-red="' . esc_attr( $red ) . '" aria-label="' . esc_attr( 'Compartir en ' . Copayapu_Social::REDES[ $red ] ) . '">'
				. Copayapu_Social::icono( $red ) . '<span>' . esc_html( Copayapu_Social::REDES[ $red ] ) . '</span></a>';
		}
		$h .= '<button type="button" class="cpy-share__b cpy-share--copia" data-cpy-red="copia" data-url="' . esc_url( $u( 'copia_enlace' ) ) . '">' . Copayapu_Social::icono( 'copia' ) . '<span>Copiar enlace</span></button>';
		$h .= '<button type="button" class="cpy-share__b cpy-share--nativo" data-cpy-red="nativo" data-url="' . esc_url( $u( 'movil' ) ) . '" data-texto="' . esc_attr( $texto ) . '" hidden>' . Copayapu_Social::icono( 'nativo' ) . '<span>Compartir…</span></button>';
		return $h . '</div></div>';
	}

	public static function botones_producto(): void {
		global $product;
		if ( ! $product instanceof WC_Product ) {
			return;
		}
		$img   = $product->get_image_id() ? wp_get_attachment_image_url( $product->get_image_id(), 'full' ) : '';
		$texto = sprintf( 'Mira %s en Copayapu, sabores de Atacama:', $product->get_name() );
		echo self::botones( (string) get_permalink( $product->get_id() ), $texto, 'compartir_producto', 'producto', (string) $img, 'Comparte este producto:' ); // phpcs:ignore WordPress.Security.EscapeOutput -- escapado en botones().
	}

	public static function botones_gracias( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$primero = null;
		foreach ( $order->get_items() as $it ) {
			$primero = $it->get_product();
			if ( $primero ) {
				break;
			}
		}
		$url   = $primero ? (string) get_permalink( $primero->get_id() ) : home_url( '/' );
		$img   = $primero && $primero->get_image_id() ? (string) wp_get_attachment_image_url( $primero->get_image_id(), 'full' ) : '';
		$texto = $primero ? sprintf( 'Acabo de comprar %s en Copayapu, sabores de Atacama.', $primero->get_name() ) : 'Acabo de comprar sabores de Atacama en Copayapu.';
		echo '<section class="cpy-box-social"><h2>Comparte tu compra</h2><p>Cuéntales a tus amigos qué elegiste. Si publicas una foto con #' . esc_html( Copayapu_Social::ajustes()['hashtag'] ) . ' y dejas tu reseña, te regalamos el cupón <strong>RESENA10</strong> para tu próxima compra.</p>';
		echo self::botones( $url, $texto, 'compartir_compra', 'gracias', $img, 'Compartir en:' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '</section>';
	}

	// ------------------------------------------------------------------ Perfiles y WhatsApp

	private static function iconos_perfiles( bool $con_texto ): string {
		$h = '';
		foreach ( Copayapu_Social::perfiles() as $red => [ $etiqueta, $url, $usuario ] ) {
			$h .= '<a class="cpy-perfil cpy-perfil--' . esc_attr( $red ) . '" href="' . esc_url( $url ) . '" target="_blank" rel="noopener" data-cpy-red="perfil_' . esc_attr( $red ) . '" data-contexto="perfiles" aria-label="' . esc_attr( $etiqueta . ' de Copayapu (' . $usuario . ')' ) . '">'
				. Copayapu_Social::icono( $red ) . ( $con_texto ? '<span>' . esc_html( $usuario ) . '</span>' : '' ) . '</a>';
		}
		return $h;
	}

	public static function barra_superior(): void {
		$a = Copayapu_Social::ajustes();
		if ( ! $a['barra_superior'] || ! Copayapu_Social::perfiles() ) {
			return;
		}
		echo '<div class="cpy-barra" role="complementary" aria-label="Redes sociales de Copayapu"><div class="cpy-barra__in"><span class="cpy-barra__txt">Síguenos y comparte <strong>#' . esc_html( $a['hashtag'] ) . '</strong></span><span class="cpy-barra__redes">' . self::iconos_perfiles( true ) . '</span></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	public static function pie_perfiles(): void {
		if ( ! Copayapu_Social::perfiles() ) {
			return;
		}
		echo '<div class="cpy-pie-redes"><span>Síguenos en redes</span>' . self::iconos_perfiles( true ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	public static function boton_whatsapp(): void {
		$a = Copayapu_Social::ajustes();
		if ( ! $a['boton_flotante'] || is_admin() || ( function_exists( 'is_checkout' ) && is_checkout() ) ) {
			return;
		}
		$url = Copayapu_Social::con_utm( Copayapu_Social::url_actual(), 'whatsapp', 'social', 'boton_flotante' );
		if ( $a['whatsapp'] ) {
			$titulo = is_singular( 'product' ) ? ' sobre ' . get_the_title() : '';
			$href   = 'https://wa.me/' . $a['whatsapp'] . '?text=' . rawurlencode( $a['mensaje_wa'] . $titulo . ': ' . $url );
			$label  = 'Escríbenos';
		} else {
			$texto = is_singular( 'product' ) ? sprintf( 'Mira %s en Copayapu, sabores de Atacama:', get_the_title() ) : 'Te recomiendo Copayapu, sabores de Atacama:';
			$href  = 'https://wa.me/?text=' . rawurlencode( $texto . ' ' . $url );
			$label = 'Compartir por WhatsApp';
		}
		echo '<a class="cpy-wa" href="' . esc_url( $href ) . '" target="_blank" rel="noopener nofollow" data-cpy-red="whatsapp_flotante" data-contexto="flotante" aria-label="' . esc_attr( $label ) . '">' . Copayapu_Social::icono( 'whatsapp' ) . '<span>' . esc_html( $label ) . '</span></a>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/**
	 * Contador anónimo de clics en botones de compartir. Es un registro público sin datos personales
	 * (como un píxel de analítica): solo se aceptan valores de una lista cerrada y se limita a un
	 * registro por red cada 5 segundos por IP para evitar duplicados.
	 */
	public static function ajax_clic(): void {
		$red      = isset( $_POST['red'] ) ? sanitize_key( wp_unslash( $_POST['red'] ) ) : '';
		$contexto = isset( $_POST['contexto'] ) ? sanitize_key( wp_unslash( $_POST['contexto'] ) ) : '';
		$redes    = array_merge( array_keys( Copayapu_Social::REDES ), [ 'whatsapp_flotante', 'perfil_instagram', 'perfil_facebook', 'perfil_tiktok' ] );
		$ctxs     = [ 'producto', 'gracias', 'referidos', 'flotante', 'perfiles' ];
		if ( ! in_array( $red, $redes, true ) || ! in_array( $contexto, $ctxs, true ) ) {
			wp_send_json_error( null, 400 );
		}
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$clave = 'cpy_sc_' . md5( $ip . $red . $contexto );
		if ( ! get_transient( $clave ) ) {
			set_transient( $clave, 1, 5 );
			Copayapu_Social::contar_clic( $red, $contexto );
		}
		wp_send_json_success();
	}
}
