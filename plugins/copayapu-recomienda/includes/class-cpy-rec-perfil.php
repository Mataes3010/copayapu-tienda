<?php
/**
 * Perfil del visitante: productos vistos (cookie), carrito, compras anteriores y preferencia de
 * personalización (oposición al perfilamiento, Ley N.° 21.719).
 */

defined( 'ABSPATH' ) || exit;

final class Copayapu_Rec_Perfil {

	const COOKIE         = 'cpy_rec_vistos';
	const COOKIE_OPTOUT  = 'cpy_rec_optout';
	const META_OPTOUT    = 'cpy_rec_optout';
	const MAX_VISTOS     = 10;
	const DECAIMIENTO    = 0.85; // peso de un producto visto = 0,85^posición (el más reciente pesa 1).
	const PESO_ACTUAL    = 2.0;
	const PESO_CARRITO   = 1.2;
	const PESO_COMPRA    = 0.7;

	private static ?array $vistos = null;
	private static ?array $compras = null;

	public static function init(): void {
		add_action( 'template_redirect', [ __CLASS__, 'preferencias' ], 5 );
		add_action( 'template_redirect', [ __CLASS__, 'registrar_vista' ], 20 );
	}

	/** Productos vistos, del más reciente al más antiguo. */
	public static function vistos(): array {
		if ( null === self::$vistos ) {
			$raw          = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
			$ids          = array_filter( array_map( 'absint', explode( ',', $raw ) ) );
			self::$vistos = array_slice( array_values( array_unique( $ids ) ), 0, self::MAX_VISTOS );
		}
		return self::$vistos;
	}

	/** Al abrir una ficha de producto, se agrega al inicio de la lista de vistos. */
	public static function registrar_vista(): void {
		if ( ! is_singular( 'product' ) || self::desactivado() ) {
			return;
		}
		$id = (int) get_queried_object_id();
		if ( ! $id ) {
			return;
		}
		$v = array_values( array_diff( self::vistos(), [ $id ] ) );
		array_unshift( $v, $id );
		self::$vistos = array_slice( $v, 0, self::MAX_VISTOS );
		self::cookie( self::COOKIE, implode( ',', self::$vistos ), 30 * DAY_IN_SECONDS );
	}

	private static function cookie( string $nombre, string $valor, int $duracion ): void {
		if ( '' === $valor ) {
			unset( $_COOKIE[ $nombre ] );
		} else {
			$_COOKIE[ $nombre ] = $valor;
		}
		if ( headers_sent() ) {
			return;
		}
		setcookie( $nombre, $valor, [
			'expires'  => $duracion > 0 ? time() + $duracion : time() - YEAR_IN_SECONDS,
			'path'     => COOKIEPATH ? COOKIEPATH : '/',
			'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		] );
	}

	/** ¿El cliente se opuso a la personalización? */
	public static function desactivado(): bool {
		if ( is_user_logged_in() ) {
			return (bool) get_user_meta( get_current_user_id(), self::META_OPTOUT, true );
		}
		return ! empty( $_COOKIE[ self::COOKIE_OPTOUT ] );
	}

	/**
	 * Acciones del visitante: ?cpy_rec=borrar|desactivar|activar.
	 * Para usuarios con sesión se exige nonce (cambia datos de su cuenta). Para visitantes solo se
	 * modifican sus propias cookies, por lo que no hay riesgo de CSRF sobre datos de terceros.
	 */
	public static function preferencias(): void {
		if ( empty( $_GET['cpy_rec'] ) ) {
			return;
		}
		$accion = sanitize_key( wp_unslash( $_GET['cpy_rec'] ) );
		$volver = remove_query_arg( [ 'cpy_rec', '_cpyrec' ] );
		if ( is_user_logged_in() ) {
			$nonce = isset( $_GET['_cpyrec'] ) ? sanitize_text_field( wp_unslash( $_GET['_cpyrec'] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, 'cpy_rec_pref' ) ) {
				wp_safe_redirect( $volver );
				exit;
			}
		}
		$mensaje = '';
		switch ( $accion ) {
			case 'borrar':
				self::$vistos = [];
				self::cookie( self::COOKIE, '', 0 );
				$mensaje = 'Borramos tu historial de navegación. Las recomendaciones parten de cero.';
				break;
			case 'desactivar':
				self::$vistos = [];
				self::cookie( self::COOKIE, '', 0 );
				if ( is_user_logged_in() ) {
					update_user_meta( get_current_user_id(), self::META_OPTOUT, 1 );
				} else {
					self::cookie( self::COOKIE_OPTOUT, '1', YEAR_IN_SECONDS );
				}
				$mensaje = 'Desactivaste las recomendaciones personalizadas. Solo verás productos populares.';
				break;
			case 'activar':
				if ( is_user_logged_in() ) {
					delete_user_meta( get_current_user_id(), self::META_OPTOUT );
				} else {
					self::cookie( self::COOKIE_OPTOUT, '', 0 );
				}
				$mensaje = 'Activaste las recomendaciones personalizadas.';
				break;
		}
		if ( $mensaje && function_exists( 'wc_add_notice' ) && WC()->session ) {
			WC()->session->set_customer_session_cookie( true );
			wc_add_notice( $mensaje, 'success' );
		}
		wp_safe_redirect( $volver );
		exit;
	}

	public static function url_accion( string $accion ): string {
		$url = add_query_arg( 'cpy_rec', $accion, remove_query_arg( [ 'cpy_rec', '_cpyrec', 'add-to-cart', 'removed_item', 'undo_item' ] ) );
		if ( is_user_logged_in() ) {
			$url = add_query_arg( '_cpyrec', wp_create_nonce( 'cpy_rec_pref' ), $url );
		}
		return $url;
	}

	/** Productos en el carrito actual. */
	public static function carrito(): array {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return [];
		}
		$ids = [];
		foreach ( WC()->cart->get_cart() as $item ) {
			$ids[] = (int) $item['product_id'];
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/** Productos de los últimos pedidos del cliente con sesión iniciada. */
	public static function compras(): array {
		if ( null !== self::$compras ) {
			return self::$compras;
		}
		self::$compras = [];
		if ( ! is_user_logged_in() ) {
			return self::$compras;
		}
		$pedidos = wc_get_orders( [ 'customer_id' => get_current_user_id(), 'status' => Copayapu_Rec_Modelo::ESTADOS,
			'type' => 'shop_order', 'limit' => 5, 'orderby' => 'date', 'order' => 'DESC' ] );
		foreach ( $pedidos as $o ) {
			foreach ( $o->get_items() as $it ) {
				self::$compras[] = (int) $it->get_product_id();
			}
		}
		self::$compras = array_values( array_unique( array_filter( self::$compras ) ) );
		return self::$compras;
	}

	/**
	 * Historial ponderado del visitante para el modelo.
	 *
	 * @param int $actual Producto que se está viendo (peso alto, no depende del consentimiento).
	 */
	public static function historial( int $actual = 0 ): array {
		$h = [];
		if ( $actual ) {
			$h[ $actual ] = [ 'peso' => self::PESO_ACTUAL, 'tipo' => 'actual' ];
		}
		if ( self::desactivado() ) {
			return $h;
		}
		foreach ( self::vistos() as $pos => $id ) {
			if ( $id !== $actual ) {
				self::sumar( $h, $id, self::DECAIMIENTO ** $pos, 'visto' );
			}
		}
		foreach ( self::carrito() as $id ) {
			self::sumar( $h, $id, self::PESO_CARRITO, 'carrito' );
		}
		foreach ( self::compras() as $id ) {
			self::sumar( $h, $id, self::PESO_COMPRA, 'compra' );
		}
		return $h;
	}

	/** Acumula peso y conserva el tipo más relevante para la explicación. */
	private static function sumar( array &$h, int $id, float $peso, string $tipo ): void {
		$prioridad = [ 'actual' => 4, 'carrito' => 3, 'visto' => 2, 'compra' => 1 ];
		if ( isset( $h[ $id ] ) ) {
			$h[ $id ]['peso'] += $peso;
			if ( $prioridad[ $tipo ] > $prioridad[ $h[ $id ]['tipo'] ] ) {
				$h[ $id ]['tipo'] = $tipo;
			}
		} else {
			$h[ $id ] = [ 'peso' => $peso, 'tipo' => $tipo ];
		}
	}
}
