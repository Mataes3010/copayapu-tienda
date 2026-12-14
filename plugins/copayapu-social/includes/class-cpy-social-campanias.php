<?php
/**
 * Campañas: atribución de primer contacto (UTM y referido), cupón automático por enlace (?cupon=)
 * y programa de referidos «Invita a un amigo» con el cupón AMIGO10.
 */

defined( 'ABSPATH' ) || exit;

final class Copayapu_Social_Campanias {

	const COOKIE          = 'cpy_origen';
	const DURACION        = 30 * DAY_IN_SECONDS;
	const CUPON_REFERIDOS = 'AMIGO10';
	const CAMPOS          = [ 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'ref' ];

	private static ?array $origen = null;

	public static function init(): void {
		add_action( 'wp_loaded', [ __CLASS__, 'capturar' ], 20 );
		add_action( 'woocommerce_add_to_cart', [ __CLASS__, 'aplicar_pendiente_silencioso' ], 20 );
		add_action( 'woocommerce_checkout_order_created', [ __CLASS__, 'guardar_en_pedido' ] );
		add_action( 'woocommerce_store_api_checkout_order_processed', [ __CLASS__, 'guardar_en_pedido' ] );
		add_action( 'woocommerce_admin_order_data_after_order_details', [ __CLASS__, 'mostrar_en_pedido' ] );
		add_action( 'woocommerce_thankyou', [ __CLASS__, 'referidos_gracias' ], 6 );
		add_action( 'woocommerce_account_dashboard', [ __CLASS__, 'referidos_cuenta' ], 30 );
		add_action( 'admin_init', [ __CLASS__, 'asegurar_cupon' ] );
	}

	// ------------------------------------------------------------------ Atribución

	private static function es_visita(): bool {
		return ! is_admin() && ! wp_doing_ajax() && ! wp_doing_cron() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) && ! ( defined( 'WP_CLI' ) && WP_CLI );
	}

	/** Lee el origen guardado (cookie de primer contacto o sesión de WooCommerce). */
	public static function origen(): array {
		if ( null !== self::$origen ) {
			return self::$origen;
		}
		$datos = [];
		if ( ! empty( $_COOKIE[ self::COOKIE ] ) ) {
			$json  = json_decode( wp_unslash( $_COOKIE[ self::COOKIE ] ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- se sanea campo por campo.
			$datos = is_array( $json ) ? $json : [];
		} elseif ( function_exists( 'WC' ) && WC()->session ) {
			$s     = WC()->session->get( 'cpy_origen' );
			$datos = is_array( $s ) ? $s : [];
		}
		self::$origen = self::sanear( $datos );
		return self::$origen;
	}

	private static function sanear( array $d ): array {
		$out = [];
		foreach ( array_merge( self::CAMPOS, [ 'cupon', 'landing' ] ) as $k ) {
			if ( isset( $d[ $k ] ) && '' !== $d[ $k ] && is_scalar( $d[ $k ] ) ) {
				$out[ $k ] = substr( sanitize_text_field( (string) $d[ $k ] ), 0, 'landing' === $k ? 200 : 80 );
			}
		}
		if ( isset( $d['fecha'] ) ) {
			$out['fecha'] = absint( $d['fecha'] );
		}
		return $out;
	}

	private static function guardar_origen( array $datos ): void {
		self::$origen = self::sanear( $datos );
		$valor        = (string) wp_json_encode( self::$origen );
		$_COOKIE[ self::COOKIE ] = $valor;
		if ( ! headers_sent() ) {
			setcookie( self::COOKIE, $valor, [
				'expires'  => time() + self::DURACION,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			] );
		}
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( 'cpy_origen', self::$origen );
		}
	}

	/** Captura UTM/referido (primer contacto, 30 días) y el cupón de la URL. */
	public static function capturar(): void {
		if ( ! self::es_visita() ) {
			return;
		}
		$utm = [];
		foreach ( self::CAMPOS as $k ) {
			if ( ! empty( $_GET[ $k ] ) ) {
				$utm[ $k ] = sanitize_text_field( wp_unslash( $_GET[ $k ] ) );
			}
		}
		$cupon = ! empty( $_GET['cupon'] ) ? wc_format_coupon_code( sanitize_text_field( wp_unslash( $_GET['cupon'] ) ) ) : '';
		if ( $utm || $cupon ) {
			$actual = self::origen();
			if ( ! $actual ) {
				$path  = isset( $_SERVER['REQUEST_URI'] ) ? (string) strtok( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), '?' ) : '/';
				$nuevo = $utm + [ 'landing' => $path, 'fecha' => time() ];
				if ( $cupon ) {
					$nuevo['cupon'] = $cupon;
				}
				self::guardar_origen( $nuevo );
			} elseif ( $cupon && empty( $actual['cupon'] ) ) {
				$actual['cupon'] = $cupon;
				self::guardar_origen( $actual );
			}
		}
		if ( $cupon ) {
			self::recibir_cupon( $cupon );
		}
	}

	// ------------------------------------------------------------------ Cupón por enlace

	private static function recibir_cupon( string $codigo ): void {
		if ( ! WC()->session || ! WC()->cart ) {
			return;
		}
		$id = wc_get_coupon_id_by_code( $codigo );
		if ( ! $id || 'publish' !== get_post_status( $id ) ) {
			wc_add_notice( sprintf( 'El cupón %s no existe o ya no está vigente.', strtoupper( $codigo ) ), 'error' );
			return;
		}
		WC()->session->set_customer_session_cookie( true );
		WC()->session->set( 'cpy_cupon_pendiente', $codigo );
		self::aplicar_pendiente( true );
	}

	public static function aplicar_pendiente_silencioso(): void {
		self::aplicar_pendiente( false );
	}

	/** Aplica el cupón guardado en cuanto el carrito tiene productos válidos para la promoción. */
	public static function aplicar_pendiente( bool $avisar ): void {
		if ( ! WC()->session || ! WC()->cart ) {
			return;
		}
		$codigo = (string) WC()->session->get( 'cpy_cupon_pendiente', '' );
		if ( '' === $codigo ) {
			return;
		}
		$etiqueta = strtoupper( $codigo );
		if ( WC()->cart->has_discount( $codigo ) ) {
			WC()->session->set( 'cpy_cupon_pendiente', null );
			if ( $avisar ) {
				wc_add_notice( sprintf( 'El cupón %s ya está aplicado en tu carrito.', $etiqueta ), 'notice' );
			}
			return;
		}
		if ( WC()->cart->is_empty() ) {
			if ( $avisar ) {
				wc_add_notice( sprintf( 'Guardamos tu cupón %s: se aplicará automáticamente cuando agregues productos al carrito.', $etiqueta ), 'success' );
			}
			return;
		}
		$coupon = new WC_Coupon( $codigo );
		$valido = ( new WC_Discounts( WC()->cart ) )->is_coupon_valid( $coupon );
		if ( is_wp_error( $valido ) ) {
			if ( $avisar ) {
				wc_add_notice( sprintf( 'Guardamos tu cupón %s: se aplicará cuando tu carrito cumpla las condiciones de la promoción.', $etiqueta ), 'notice' );
			}
			return;
		}
		if ( WC()->cart->apply_coupon( $codigo ) ) {
			WC()->session->set( 'cpy_cupon_pendiente', null );
		}
	}

	// ------------------------------------------------------------------ Pedido

	/** Guarda el origen de la venta en el pedido (checkout clásico y de bloques). */
	public static function guardar_en_pedido( $order ): void {
		if ( ! $order instanceof WC_Order || $order->get_meta( '_cpy_origen_guardado' ) ) {
			return;
		}
		$o = self::origen();
		foreach ( $o as $k => $v ) {
			$order->update_meta_data( '_cpy_' . $k, $v );
		}
		$order->update_meta_data( '_cpy_origen_guardado', $o ? 'campania' : 'directo' );
		$order->save();
	}

	public static function mostrar_en_pedido( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$tipo = $order->get_meta( '_cpy_origen_guardado' );
		echo '<div class="form-field form-field-wide cpy-origen-pedido"><h3>Origen de la venta (Copayapu Social)</h3>';
		if ( ! $tipo ) {
			echo '<p>Sin datos: el pedido no se creó desde la tienda.</p></div>';
			return;
		}
		if ( 'directo' === $tipo ) {
			echo '<p>Visita directa (sin enlace de campaña, red social ni referido).</p></div>';
			return;
		}
		$etiquetas = [ 'utm_source' => 'Fuente', 'utm_medium' => 'Medio', 'utm_campaign' => 'Campaña', 'utm_content' => 'Contenido', 'ref' => 'Referido por', 'cupon' => 'Cupón del enlace', 'landing' => 'Página de entrada', 'fecha' => 'Primer contacto' ];
		echo '<p>';
		foreach ( $etiquetas as $k => $label ) {
			$v = $order->get_meta( '_cpy_' . $k );
			if ( '' === (string) $v ) {
				continue;
			}
			if ( 'fecha' === $k ) {
				$v = wp_date( 'd/m/Y H:i', (int) $v );
			}
			echo '<strong>' . esc_html( $label ) . ':</strong> ' . esc_html( (string) $v ) . '<br>';
		}
		echo '</p></div>';
	}

	// ------------------------------------------------------------------ Referidos

	/** Crea el cupón AMIGO10 si no existe (10 %, uso individual, una vez por cliente). */
	public static function crear_cupon_referidos(): void {
		if ( wc_get_coupon_id_by_code( self::CUPON_REFERIDOS ) ) {
			update_option( 'cpy_social_cupon_ok', 1, false );
			return;
		}
		$c = new WC_Coupon();
		$c->set_code( self::CUPON_REFERIDOS );
		$c->set_discount_type( 'percent' );
		$c->set_amount( 10 );
		$c->set_individual_use( true );
		$c->set_usage_limit_per_user( 1 );
		$c->set_description( 'Programa de referidos «Invita a un amigo» (Copayapu Social): 10 % en la primera compra del amigo invitado.' );
		$c->save();
		update_option( 'cpy_social_cupon_ok', 1, false );
	}

	public static function asegurar_cupon(): void {
		if ( ! get_option( 'cpy_social_cupon_ok' ) && current_user_can( 'manage_woocommerce' ) ) {
			self::crear_cupon_referidos();
		}
	}

	public static function enlace_referido( string $ref ): string {
		return Copayapu_Social::con_utm( home_url( '/' ), 'referido', 'referral', 'invita_amigo', [
			'cupon' => self::CUPON_REFERIDOS,
			'ref'   => rawurlencode( $ref ),
		] );
	}

	private static function caja_referidos( string $ref ): string {
		$url   = self::enlace_referido( $ref );
		$texto = 'Te regalo 10 % de descuento en Copayapu, sabores de Atacama. Usa mi enlace:';
		$h     = '<section class="cpy-box-social cpy-referidos"><h2>Invita a un amigo</h2>';
		$h    .= '<p>Comparte tu enlace personal: tu amigo recibe <strong>10 % de descuento</strong> en su primera compra (cupón ' . esc_html( self::CUPON_REFERIDOS ) . ', se aplica solo al abrir el enlace) y nosotros sabemos que llegó gracias a ti.</p>';
		$h    .= '<p class="cpy-ref-url"><input type="text" readonly value="' . esc_attr( $url ) . '" aria-label="Tu enlace de referido" onclick="this.select()"></p>';
		$h    .= '<div class="cpy-share" data-cpy-share data-contexto="referidos"><div class="cpy-share__lista">';
		$h    .= '<a class="cpy-share__b cpy-share--whatsapp" href="' . esc_url( 'https://wa.me/?text=' . rawurlencode( $texto . ' ' . $url ) ) . '" target="_blank" rel="noopener nofollow" data-cpy-red="whatsapp">' . Copayapu_Social::icono( 'whatsapp' ) . '<span>Enviar por WhatsApp</span></a>';
		$h    .= '<a class="cpy-share__b cpy-share--facebook" href="' . esc_url( 'https://www.facebook.com/sharer/sharer.php?u=' . rawurlencode( $url ) ) . '" target="_blank" rel="noopener nofollow" data-cpy-red="facebook">' . Copayapu_Social::icono( 'facebook' ) . '<span>Facebook</span></a>';
		$h    .= '<button type="button" class="cpy-share__b cpy-share--copia" data-cpy-red="copia" data-url="' . esc_url( $url ) . '">' . Copayapu_Social::icono( 'copia' ) . '<span>Copiar enlace</span></button>';
		$h    .= '<button type="button" class="cpy-share__b cpy-share--nativo" data-cpy-red="nativo" data-url="' . esc_url( $url ) . '" data-texto="' . esc_attr( $texto ) . '" hidden>' . Copayapu_Social::icono( 'nativo' ) . '<span>Compartir…</span></button>';
		return $h . '</div></div></section>';
	}

	public static function referidos_gracias( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$ref = $order->get_customer_id() ? 'U' . $order->get_customer_id() : 'P' . $order->get_id();
		echo self::caja_referidos( $ref ); // phpcs:ignore WordPress.Security.EscapeOutput -- escapado en caja_referidos().
	}

	public static function referidos_cuenta(): void {
		echo self::caja_referidos( 'U' . get_current_user_id() ); // phpcs:ignore WordPress.Security.EscapeOutput
	}
}
