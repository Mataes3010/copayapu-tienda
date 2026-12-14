<?php
/**
 * Ubicaciones del recomendador en la tienda (render en el servidor, sin caché de página).
 *  - Portada de Storefront: «Recomendado para ti».
 *  - Ficha de producto: «Se compran juntos» y «También te puede gustar» (reemplaza los relacionados nativos).
 *  - Carrito (clásico y de bloques): «Completa tu pedido».
 *  - Mi cuenta: control de la personalización.
 *  - Shortcode [copayapu_recomendados limite="4" titulo="..."].
 */

defined( 'ABSPATH' ) || exit;

final class Copayapu_Rec_Front {

	/** Explicaciones que se imprimen bajo cada producto del bucle en curso. */
	private static array $motivos = [];
	private static int $n = 0;
	private static bool $carrito_impreso = false;

	public static function init(): void {
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'estilos' ] );
		add_action( 'wp', [ __CLASS__, 'reemplazar_relacionados' ] );
		add_action( 'woocommerce_after_single_product_summary', [ __CLASS__, 'seccion_juntos' ], 18 );
		add_action( 'woocommerce_after_single_product_summary', [ __CLASS__, 'seccion_producto' ], 20 );
		add_action( 'homepage', [ __CLASS__, 'seccion_portada' ], 15 );
		add_action( 'woocommerce_after_cart', [ __CLASS__, 'seccion_carrito_clasico' ] );
		add_filter( 'render_block_woocommerce/cart', [ __CLASS__, 'seccion_carrito_bloque' ], 10, 1 );
		add_action( 'woocommerce_after_shop_loop_item', [ __CLASS__, 'imprimir_motivo' ], 8 );
		add_action( 'woocommerce_account_dashboard', [ __CLASS__, 'panel_cuenta' ], 20 );
		add_shortcode( 'copayapu_recomendados', [ __CLASS__, 'shortcode' ] );
	}

	public static function estilos(): void {
		wp_enqueue_style( 'cpy-recomienda', CPY_REC_URL . 'assets/recomienda.css', [], CPY_REC_VERSION );
	}

	public static function reemplazar_relacionados(): void {
		if ( is_singular( 'product' ) ) {
			remove_action( 'woocommerce_after_single_product_summary', 'woocommerce_output_related_products', 20 );
		}
	}

	// ------------------------------------------------------------------ Secciones

	public static function seccion_portada(): void {
		$limite = (int) Copayapu_Rec_Modelo::ajustes()['limite'];
		$hist   = Copayapu_Rec_Perfil::historial();
		$recs   = self::completar( $hist, Copayapu_Rec_Perfil::carrito(), Copayapu_Rec_Perfil::vistos(), $limite );
		[ $titulo, $sub ] = self::textos_generales( $hist );
		echo self::seccion( 'portada', $titulo, $sub, $recs ); // phpcs:ignore WordPress.Security.EscapeOutput -- HTML escapado en seccion().
	}

	public static function seccion_juntos(): void {
		global $product;
		if ( ! $product instanceof WC_Product ) {
			return;
		}
		$recs = Copayapu_Rec_Modelo::juntos( $product->get_id(), 3 );
		echo self::seccion( 'juntos', 'Se compran juntos',
			'Productos que suelen ir en el mismo carrito, según los pedidos de la tienda y el historial simulado de entrenamiento.',
			$recs, false ); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	public static function seccion_producto(): void {
		global $product;
		if ( ! $product instanceof WC_Product ) {
			return;
		}
		$id      = $product->get_id();
		$hist    = Copayapu_Rec_Perfil::historial( $id );
		$excluir = array_merge( [ $id ], wp_list_pluck( Copayapu_Rec_Modelo::juntos( $id, 3 ), 'id' ), Copayapu_Rec_Perfil::carrito() );
		$recs    = Copayapu_Rec_Modelo::recomendar( $hist, $excluir, 3 );
		$otros   = count( $hist ) > 1;
		$sub     = $otros
			? 'Combinamos este producto con lo que viste antes y lo que llevas en el carrito.'
			: 'Productos parecidos a este por sus características y por lo que compran otros clientes.';
		echo self::seccion( 'producto', 'También te puede gustar', $sub, $recs ); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	public static function seccion_carrito_clasico(): void {
		echo self::html_carrito(); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	public static function seccion_carrito_bloque( $html ) {
		if ( is_admin() || wp_is_json_request() || ! is_cart() ) {
			return $html;
		}
		return $html . self::html_carrito();
	}

	private static function html_carrito(): string {
		if ( self::$carrito_impreso ) {
			return '';
		}
		self::$carrito_impreso = true;
		$carrito = Copayapu_Rec_Perfil::carrito();
		$hist    = Copayapu_Rec_Perfil::historial();
		$recs    = self::completar( $hist, $carrito, [], 4 );
		if ( $carrito ) {
			$titulo = 'Completa tu pedido';
			$sub    = Copayapu_Rec_Perfil::desactivado()
				? 'Productos populares de la tienda (la personalización está desactivada).'
				: 'Sugerencias calculadas en este momento a partir de lo que llevas en el carrito.';
		} else {
			[ $titulo, $sub ] = self::textos_generales( $hist );
		}
		return self::seccion( 'carrito', $titulo, $sub, $recs );
	}

	public static function shortcode( $atts ): string {
		$atts = shortcode_atts( [ 'limite' => 4, 'titulo' => '' ], $atts, 'copayapu_recomendados' );
		$hist = Copayapu_Rec_Perfil::historial();
		$recs = self::completar( $hist, Copayapu_Rec_Perfil::carrito(), Copayapu_Rec_Perfil::vistos(), max( 1, min( 8, (int) $atts['limite'] ) ) );
		[ $titulo, $sub ] = self::textos_generales( $hist );
		return self::seccion( 'shortcode', $atts['titulo'] ? (string) $atts['titulo'] : $titulo, $sub, $recs );
	}

	public static function panel_cuenta(): void {
		$off = Copayapu_Rec_Perfil::desactivado();
		echo '<div class="cpy-rec-cuenta"><h3>Recomendaciones personalizadas</h3>';
		if ( $off ) {
			echo '<p>Están <strong>desactivadas</strong>: no usamos tu navegación ni tus compras para sugerirte productos.</p>';
			echo '<p><a class="button" href="' . esc_url( Copayapu_Rec_Perfil::url_accion( 'activar' ) ) . '">Activar recomendaciones</a></p>';
		} else {
			echo '<p>Están <strong>activadas</strong>: usamos los productos que visitas, tu carrito y tus compras anteriores para sugerirte productos. Puedes oponerte en cualquier momento (Ley N.° 21.719).</p>';
			echo '<p><a class="button" href="' . esc_url( Copayapu_Rec_Perfil::url_accion( 'desactivar' ) ) . '">Desactivar personalización</a> ';
			echo '<a href="' . esc_url( Copayapu_Rec_Perfil::url_accion( 'borrar' ) ) . '">Borrar mi historial de navegación</a></p>';
		}
		echo '</div>';
	}

	// ------------------------------------------------------------------ Utilidades

	/** Recomienda excluyendo carrito y vistos; si faltan productos, completa permitiendo los vistos. */
	private static function completar( array $hist, array $carrito, array $vistos, int $limite ): array {
		$recs = Copayapu_Rec_Modelo::recomendar( $hist, array_merge( $carrito, $vistos ), $limite );
		if ( count( $recs ) < $limite ) {
			$extra = Copayapu_Rec_Modelo::recomendar( $hist, array_merge( $carrito, wp_list_pluck( $recs, 'id' ) ), $limite - count( $recs ) );
			$recs  = array_merge( $recs, $extra );
		}
		return $recs;
	}

	private static function textos_generales( array $hist ): array {
		if ( Copayapu_Rec_Perfil::desactivado() ) {
			return [ 'Lo más pedido en Copayapu', 'Mostramos productos populares porque desactivaste la personalización.' ];
		}
		if ( ! $hist ) {
			return [ 'Lo más pedido en Copayapu', 'Aún no conocemos tus gustos: visita algunos productos y esta sección se adaptará a ti en tiempo real.' ];
		}
		$fuentes = [];
		$tipos   = wp_list_pluck( $hist, 'tipo' );
		if ( in_array( 'visto', $tipos, true ) ) {
			$fuentes[] = 'los productos que viste';
		}
		if ( in_array( 'carrito', $tipos, true ) ) {
			$fuentes[] = 'tu carrito';
		}
		if ( in_array( 'compra', $tipos, true ) ) {
			$fuentes[] = 'tus compras anteriores';
		}
		$lista = count( $fuentes ) > 1 ? implode( ', ', array_slice( $fuentes, 0, -1 ) ) . ' y ' . end( $fuentes ) : ( $fuentes[0] ?? 'tu navegación' );
		return [ 'Recomendado para ti', 'Elegido por nuestro recomendador según ' . $lista . '.' ];
	}

	private static function seccion( string $tipo, string $titulo, string $sub, array $recs, bool $pie = true ): string {
		$bucle = self::bucle( $recs );
		if ( '' === $bucle ) {
			return '';
		}
		$id = 'cpy-rec-' . $tipo . '-' . ( ++self::$n );
		$h  = '<section class="cpy-rec cpy-rec--' . esc_attr( $tipo ) . '" data-cpy-rec="' . esc_attr( $tipo ) . '" aria-labelledby="' . esc_attr( $id ) . '">';
		$h .= '<div class="cpy-rec__cab"><h2 class="cpy-rec__titulo" id="' . esc_attr( $id ) . '">' . esc_html( $titulo ) . '</h2>';
		$h .= '<span class="cpy-rec__chip" title="Filtrado colaborativo + contenido TF-IDF + popularidad">Recomendador híbrido</span></div>';
		if ( $sub ) {
			$h .= '<p class="cpy-rec__sub">' . esc_html( $sub ) . '</p>';
		}
		$h .= $bucle;
		if ( $pie ) {
			$h .= self::pie();
		}
		return $h . '</section>';
	}

	private static function pie(): string {
		$privacidad = get_privacy_policy_url();
		if ( Copayapu_Rec_Perfil::desactivado() ) {
			$h = 'La personalización está desactivada. <a href="' . esc_url( Copayapu_Rec_Perfil::url_accion( 'activar' ) ) . '" rel="nofollow">Activar recomendaciones personalizadas</a>';
		} else {
			$h = 'Calculado al cargar la página con tu navegación en este dispositivo.'
				. ' <a href="' . esc_url( Copayapu_Rec_Perfil::url_accion( 'borrar' ) ) . '" rel="nofollow">Borrar mi historial</a>'
				. ' · <a href="' . esc_url( Copayapu_Rec_Perfil::url_accion( 'desactivar' ) ) . '" rel="nofollow">No personalizar</a>';
		}
		if ( $privacidad ) {
			$h .= ' · <a href="' . esc_url( $privacidad ) . '">Privacidad</a>';
		}
		return '<p class="cpy-rec__pie">' . $h . '</p>';
	}

	/** Bucle estándar de productos de WooCommerce (misma tarjeta que la tienda) con la explicación. */
	private static function bucle( array $recs ): string {
		if ( ! $recs ) {
			return '';
		}
		$loop_previo   = $GLOBALS['woocommerce_loop'] ?? null;
		self::$motivos = [];
		foreach ( $recs as $r ) {
			self::$motivos[ (int) $r['id'] ] = (string) $r['motivo'];
		}
		ob_start();
		wc_set_loop_prop( 'name', 'cpy_recomendados' );
		wc_set_loop_prop( 'columns', 4 );
		woocommerce_product_loop_start();
		foreach ( $recs as $r ) {
			$post_object = get_post( (int) $r['id'] );
			if ( ! $post_object ) {
				continue;
			}
			$GLOBALS['post'] = $post_object; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			setup_postdata( $post_object );
			wc_get_template_part( 'content', 'product' );
		}
		woocommerce_product_loop_end();
		wp_reset_postdata();
		$html          = (string) ob_get_clean();
		self::$motivos = [];
		if ( null !== $loop_previo ) {
			$GLOBALS['woocommerce_loop'] = $loop_previo; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		} else {
			wc_reset_loop();
		}
		return $html;
	}

	public static function imprimir_motivo(): void {
		global $product;
		if ( self::$motivos && $product instanceof WC_Product && isset( self::$motivos[ $product->get_id() ] ) ) {
			echo '<p class="cpy-rec__por">' . esc_html( self::$motivos[ $product->get_id() ] ) . '</p>';
		}
	}
}
