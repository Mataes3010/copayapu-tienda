<?php
/**
 * Modelo del recomendador híbrido: entrenamiento y puntuación.
 *
 * Componentes:
 *  1. Filtrado colaborativo ítem-ítem: matriz de co-ocurrencia de productos en las canastas
 *     (pedidos reales + historial simulado de entrenamiento) y similitud coseno
 *     sim_cf(i,j) = co(i,j) / sqrt(n(i) · n(j)). Además se calculan reglas de asociación
 *     i → j con soporte, confianza y lift.
 *  2. Basado en contenido: cada producto es un vector TF-IDF de sus rasgos (categoría, etiquetas,
 *     atributos y rango de precio) y se compara con similitud coseno.
 *  3. Popularidad: frecuencia del producto en las canastas, normalizada a [0, 1] (arranque en frío).
 *
 * Puntaje híbrido: score(h,j) = w_cf · sim_cf(h,j) + w_cb · sim_cb(h,j) + w_pop · pop(j).
 * Para un cliente con historial H (vistos, carrito, compras) con pesos p_h:
 *   score(j) = Σ p_h · [w_cf · sim_cf(h,j) + w_cb · sim_cb(h,j)] / Σ p_h + w_pop · pop(j).
 *
 * El modelo se entrena "fuera de línea" y se guarda en la opción cpy_rec_modelo; la puntuación en
 * cada visita solo lee las matrices ya calculadas.
 */

defined( 'ABSPATH' ) || exit;

final class Copayapu_Rec_Modelo {

	const OPCION         = 'cpy_rec_modelo';
	const AJUSTES        = 'cpy_rec_ajustes';
	const SUCIO          = 'cpy_rec_sucio';
	const ESTADOS        = [ 'processing', 'completed', 'on-hold' ];
	const VERSION_MODELO = 1;

	/** Peso de cada tipo de rasgo en el vector de contenido. */
	const PESO_RASGO = [ 'cat' => 1.0, 'tag' => 0.8, 'attr' => 0.7, 'precio' => 0.4 ];

	private static ?array $modelo = null;
	private static array $disponible = [];

	public static function init(): void {
		add_action( 'cpy_rec_entrenar_diario', [ __CLASS__, 'entrenar_cron' ] );
		add_action( 'woocommerce_order_status_changed', [ __CLASS__, 'al_cambiar_estado' ], 20, 3 );
		foreach ( [ 'woocommerce_new_product', 'woocommerce_update_product', 'woocommerce_delete_product', 'woocommerce_trash_product' ] as $gancho ) {
			add_action( $gancho, [ __CLASS__, 'marcar_sucio' ] );
		}
		add_action( 'init', [ __CLASS__, 'programar_cron' ] );
	}

	/** Asegura la tarea diaria aunque el plugin se haya activado sin su gancho de activación. */
	public static function programar_cron(): void {
		if ( ! wp_next_scheduled( 'cpy_rec_entrenar_diario' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'cpy_rec_entrenar_diario' );
		}
	}

	public static function entrenar_cron(): void {
		self::entrenar( 'tarea programada diaria (wp-cron)' );
	}

	/** Reentrena al instante cuando un pedido entra o sale de los estados que cuentan como compra. */
	public static function al_cambiar_estado( $order_id, $desde, $hacia ): void {
		if ( in_array( $hacia, self::ESTADOS, true ) || in_array( $desde, self::ESTADOS, true ) ) {
			self::entrenar( sprintf( 'pedido #%d pasó a «%s»', (int) $order_id, wc_get_order_status_name( $hacia ) ) );
		}
	}

	/** Un cambio en el catálogo deja el modelo pendiente; se reentrena en la siguiente consulta. */
	public static function marcar_sucio(): void {
		update_option( self::SUCIO, 1, false );
		self::$modelo = null;
	}

	// ------------------------------------------------------------------ Ajustes

	public static function ajustes_por_defecto(): array {
		return [ 'w_cf' => 0.6, 'w_cb' => 0.3, 'w_pop' => 0.1, 'simulado' => 1, 'limite' => 4 ];
	}

	public static function ajustes(): array {
		$a = get_option( self::AJUSTES, [] );
		return wp_parse_args( is_array( $a ) ? $a : [], self::ajustes_por_defecto() );
	}

	public static function guardar_ajustes( array $datos ): void {
		$a = [
			'w_cf'     => max( 0.0, min( 1.0, (float) ( $datos['w_cf'] ?? 0 ) ) ),
			'w_cb'     => max( 0.0, min( 1.0, (float) ( $datos['w_cb'] ?? 0 ) ) ),
			'w_pop'    => max( 0.0, min( 1.0, (float) ( $datos['w_pop'] ?? 0 ) ) ),
			'simulado' => empty( $datos['simulado'] ) ? 0 : 1,
			'limite'   => max( 3, min( 8, (int) ( $datos['limite'] ?? 4 ) ) ),
		];
		if ( $a['w_cf'] + $a['w_cb'] + $a['w_pop'] <= 0 ) {
			$def        = self::ajustes_por_defecto();
			$a['w_cf']  = $def['w_cf'];
			$a['w_cb']  = $def['w_cb'];
			$a['w_pop'] = $def['w_pop'];
		}
		update_option( self::AJUSTES, $a, false );
	}

	/** Pesos normalizados para que sumen 1. */
	public static function pesos(): array {
		$a   = self::ajustes();
		$sum = $a['w_cf'] + $a['w_cb'] + $a['w_pop'];
		$sum = $sum > 0 ? $sum : 1;
		return [ 'cf' => $a['w_cf'] / $sum, 'cb' => $a['w_cb'] / $sum, 'pop' => $a['w_pop'] / $sum ];
	}

	// ------------------------------------------------------------------ Modelo

	public static function modelo(): array {
		if ( null !== self::$modelo ) {
			return self::$modelo;
		}
		$m = get_option( self::OPCION );
		if ( ! is_array( $m ) || ( $m['version'] ?? 0 ) !== self::VERSION_MODELO || get_option( self::SUCIO ) ) {
			$m = self::entrenar( is_array( $m ) ? 'cambios en el catálogo' : 'primer uso' );
		}
		self::$modelo = $m;
		return $m;
	}

	/**
	 * Entrena el modelo completo y lo guarda.
	 */
	public static function entrenar( string $motivo = 'manual' ): array {
		$t0 = microtime( true );
		$aj = self::ajustes();

		// Productos del catálogo y sus rasgos de contenido.
		$productos = wc_get_products( [ 'status' => 'publish', 'limit' => -1, 'orderby' => 'ID', 'order' => 'ASC' ] );
		$ids       = [];
		$sku_a_id  = [];
		$nombres   = [];
		$rasgos    = [];
		foreach ( $productos as $p ) {
			if ( $p->is_type( 'variation' ) ) {
				continue;
			}
			$id             = $p->get_id();
			$ids[]          = $id;
			$nombres[ $id ] = self::nombre_corto( $p->get_name() );
			$rasgos[ $id ]  = self::rasgos( $p );
			if ( $p->get_sku() ) {
				$sku_a_id[ $p->get_sku() ] = $id;
			}
		}

		// Canastas: pedidos reales + historial simulado de entrenamiento.
		$reales    = self::canastas_reales( $ids );
		$simuladas = $aj['simulado'] ? self::canastas_simuladas( $sku_a_id ) : [];
		$canastas  = array_merge( $reales, $simuladas );
		$n_total   = count( $canastas );

		$cnt = array_fill_keys( $ids, 0 );
		$co  = [];
		foreach ( $canastas as $c ) {
			$c = array_values( array_unique( array_intersect( $c, $ids ) ) );
			$n = count( $c );
			foreach ( $c as $i ) {
				++$cnt[ $i ];
			}
			for ( $a = 0; $a < $n; $a++ ) {
				for ( $b = $a + 1; $b < $n; $b++ ) {
					$i = $c[ $a ];
					$j = $c[ $b ];
					$co[ $i ][ $j ] = ( $co[ $i ][ $j ] ?? 0 ) + 1;
					$co[ $j ][ $i ] = ( $co[ $j ][ $i ] ?? 0 ) + 1;
				}
			}
		}

		// 1. Filtrado colaborativo (coseno) y reglas de asociación.
		$cf     = [];
		$lift   = [];
		$conf   = [];
		$reglas = [];
		foreach ( $co as $i => $fila ) {
			foreach ( $fila as $j => $v ) {
				$cf[ $i ][ $j ] = round( $v / sqrt( max( 1, $cnt[ $i ] ) * max( 1, $cnt[ $j ] ) ), 4 );
				$soporte        = $v / max( 1, $n_total );
				$confianza      = $v / max( 1, $cnt[ $i ] );
				$base           = $cnt[ $j ] / max( 1, $n_total );
				$l              = $base > 0 ? $confianza / $base : 0;
				$lift[ $i ][ $j ] = round( $l, 3 );
				$conf[ $i ][ $j ] = round( $confianza, 4 );
				if ( $v >= 2 ) {
					$reglas[] = [ 'a' => $i, 'b' => $j, 'co' => $v, 'soporte' => round( $soporte, 4 ), 'confianza' => round( $confianza, 4 ), 'lift' => round( $l, 3 ) ];
				}
			}
		}
		usort( $reglas, fn( $x, $y ) => [ $y['lift'], $y['confianza'] ] <=> [ $x['lift'], $x['confianza'] ] );

		// 2. Contenido: TF-IDF + coseno.
		$cb = self::similitud_contenido( $ids, $rasgos );

		// 3. Popularidad normalizada (si no hay canastas, se usan las ventas totales de WooCommerce).
		$pop = array_fill_keys( $ids, 0.0 );
		$max = $cnt ? max( $cnt ) : 0;
		if ( $max > 0 ) {
			foreach ( $cnt as $id => $v ) {
				$pop[ $id ] = round( $v / $max, 4 );
			}
		} else {
			$ventas = [];
			foreach ( $productos as $p ) {
				$ventas[ $p->get_id() ] = (int) $p->get_total_sales();
			}
			$mv = $ventas ? max( $ventas ) : 0;
			foreach ( $ids as $id ) {
				$pop[ $id ] = $mv > 0 ? round( ( $ventas[ $id ] ?? 0 ) / $mv, 4 ) : 0.0;
			}
		}

		$n_pares = 0;
		foreach ( $co as $fila ) {
			$n_pares += count( $fila );
		}

		$m = [
			'version'     => self::VERSION_MODELO,
			'entrenado'   => time(),
			'motivo'      => $motivo,
			'duracion_ms' => (int) round( ( microtime( true ) - $t0 ) * 1000 ),
			'n_productos' => count( $ids ),
			'n_reales'    => count( $reales ),
			'n_simuladas' => count( $simuladas ),
			'n_pares'     => (int) ( $n_pares / 2 ),
			'n_reglas'    => count( array_filter( $reglas, fn( $r ) => $r['lift'] > 1 ) ),
			'ids'         => $ids,
			'nombres'     => $nombres,
			'rasgos'      => $rasgos,
			'cnt'         => $cnt,
			'co'          => $co,
			'cf'          => $cf,
			'cb'          => $cb,
			'pop'         => $pop,
			'lift'        => $lift,
			'conf'        => $conf,
			'reglas'      => array_slice( $reglas, 0, 80 ),
		];
		update_option( self::OPCION, $m, false );
		delete_option( self::SUCIO );
		self::$modelo     = $m;
		self::$disponible = [];
		return $m;
	}

	/** Canastas de los pedidos reales en estados de compra (sin reembolsos). */
	private static function canastas_reales( array $ids ): array {
		$canastas  = [];
		$order_ids = wc_get_orders( [ 'status' => self::ESTADOS, 'type' => 'shop_order', 'limit' => 2000, 'return' => 'ids' ] );
		foreach ( $order_ids as $oid ) {
			$o = wc_get_order( $oid );
			if ( ! $o ) {
				continue;
			}
			$items = [];
			foreach ( $o->get_items() as $it ) {
				$pid = (int) $it->get_product_id();
				if ( $pid && in_array( $pid, $ids, true ) ) {
					$items[] = $pid;
				}
			}
			if ( $items ) {
				$canastas[] = array_values( array_unique( $items ) );
			}
		}
		return $canastas;
	}

	/** Historial simulado de entrenamiento (data/historial-simulado.json), traducido de SKU a ID. */
	private static function canastas_simuladas( array $sku_a_id ): array {
		$archivo = CPY_REC_DIR . 'data/historial-simulado.json';
		if ( ! is_readable( $archivo ) ) {
			return [];
		}
		$datos = json_decode( (string) file_get_contents( $archivo ), true );
		$out   = [];
		foreach ( (array) ( $datos['canastas'] ?? [] ) as $c ) {
			$items = [];
			foreach ( (array) ( $c['items'] ?? [] ) as $sku ) {
				if ( isset( $sku_a_id[ $sku ] ) ) {
					$items[] = $sku_a_id[ $sku ];
				}
			}
			if ( $items ) {
				$out[] = array_values( array_unique( $items ) );
			}
		}
		return $out;
	}

	/** Rasgos de contenido de un producto: "tipo|clave|etiqueta legible". */
	private static function rasgos( WC_Product $p ): array {
		$r  = [];
		$id = $p->get_id();
		foreach ( (array) get_the_terms( $id, 'product_cat' ) as $t ) {
			if ( $t instanceof WP_Term && ! in_array( $t->slug, [ 'uncategorized', 'sin-categoria' ], true ) ) {
				$r[] = 'cat|' . $t->term_id . '|' . $t->name;
			}
		}
		foreach ( (array) get_the_terms( $id, 'product_tag' ) as $t ) {
			if ( $t instanceof WP_Term ) {
				$r[] = 'tag|' . $t->term_id . '|' . $t->name;
			}
		}
		foreach ( $p->get_attributes() as $attr ) {
			if ( ! $attr instanceof WC_Product_Attribute ) {
				continue;
			}
			if ( $attr->is_taxonomy() ) {
				$etiqueta = wc_attribute_label( $attr->get_name() );
				foreach ( wc_get_product_terms( $id, $attr->get_name(), [ 'fields' => 'all' ] ) as $t ) {
					$r[] = 'attr|' . $attr->get_name() . ':' . $t->term_id . '|' . $etiqueta . ': ' . $t->name;
				}
			} else {
				foreach ( $attr->get_options() as $op ) {
					$r[] = 'attr|' . sanitize_title( $attr->get_name() ) . ':' . sanitize_title( $op ) . '|' . $attr->get_name() . ': ' . $op;
				}
			}
		}
		$precio = (float) $p->get_price();
		if ( $precio > 0 ) {
			$rango = match ( true ) {
				$precio < 5000  => 'hasta $4.999',
				$precio < 10000 => '$5.000 a $9.999',
				$precio < 30000 => '$10.000 a $29.999',
				default         => '$30.000 o más',
			};
			$r[] = 'precio|' . sanitize_title( $rango ) . '|Precio ' . $rango;
		}
		return array_values( array_unique( $r ) );
	}

	/** Similitud coseno entre vectores TF-IDF de rasgos. */
	private static function similitud_contenido( array $ids, array $rasgos ): array {
		$n  = count( $ids );
		$df = [];
		foreach ( $rasgos as $lista ) {
			foreach ( $lista as $r ) {
				$clave        = self::clave_rasgo( $r );
				$df[ $clave ] = ( $df[ $clave ] ?? 0 ) + 1;
			}
		}
		$vec = [];
		foreach ( $ids as $id ) {
			$v = [];
			foreach ( $rasgos[ $id ] ?? [] as $r ) {
				$clave       = self::clave_rasgo( $r );
				$tipo        = strtok( $r, '|' );
				$idf         = log( ( 1 + $n ) / ( 1 + $df[ $clave ] ) ) + 1;
				$v[ $clave ] = ( self::PESO_RASGO[ $tipo ] ?? 0.5 ) * $idf;
			}
			$norma = sqrt( array_sum( array_map( fn( $x ) => $x * $x, $v ) ) );
			if ( $norma > 0 ) {
				foreach ( $v as $k => $x ) {
					$v[ $k ] = $x / $norma;
				}
			}
			$vec[ $id ] = $v;
		}
		$cb = [];
		for ( $a = 0; $a < $n; $a++ ) {
			for ( $b = $a + 1; $b < $n; $b++ ) {
				$i = $ids[ $a ];
				$j = $ids[ $b ];
				$s = 0.0;
				foreach ( $vec[ $i ] as $k => $x ) {
					if ( isset( $vec[ $j ][ $k ] ) ) {
						$s += $x * $vec[ $j ][ $k ];
					}
				}
				if ( $s > 0 ) {
					$cb[ $i ][ $j ] = round( $s, 4 );
					$cb[ $j ][ $i ] = round( $s, 4 );
				}
			}
		}
		return $cb;
	}

	private static function clave_rasgo( string $r ): string {
		$partes = explode( '|', $r, 3 );
		return $partes[0] . '|' . ( $partes[1] ?? '' );
	}

	// ------------------------------------------------------------------ Puntuación

	/** Componentes de la similitud entre un producto del historial (h) y un candidato (j). */
	public static function componentes( int $h, int $j ): array {
		$m = self::modelo();
		return [
			'cf'  => (float) ( $m['cf'][ $h ][ $j ] ?? 0 ),
			'cb'  => (float) ( $m['cb'][ $h ][ $j ] ?? 0 ),
			'pop' => (float) ( $m['pop'][ $j ] ?? 0 ),
		];
	}

	/** Similitud híbrida entre dos productos (para la matriz del panel). */
	public static function similitud( int $h, int $j, string $tipo = 'hibrida' ): float {
		$c = self::componentes( $h, $j );
		if ( 'cf' === $tipo ) {
			return $c['cf'];
		}
		if ( 'cb' === $tipo ) {
			return $c['cb'];
		}
		$w = self::pesos();
		return $w['cf'] * $c['cf'] + $w['cb'] * $c['cb'] + $w['pop'] * $c['pop'];
	}

	/**
	 * Recomendaciones personalizadas.
	 *
	 * @param array $historial [id => ['peso' => float, 'tipo' => 'actual|carrito|visto|compra']].
	 * @param int[] $excluir   Productos que no se deben recomendar.
	 * @return array Lista ordenada de ['id','puntaje','cf','cb','pop','motivo','origen'].
	 */
	public static function recomendar( array $historial, array $excluir = [], int $limite = 4, bool $solo_disponibles = true ): array {
		$m     = self::modelo();
		$w     = self::pesos();
		$excl  = array_map( 'intval', $excluir );
		$cands = [];
		foreach ( $m['ids'] as $j ) {
			if ( in_array( $j, $excl, true ) || ( isset( $historial[ $j ] ) && 'actual' === $historial[ $j ]['tipo'] ) ) {
				continue;
			}
			if ( $solo_disponibles && ! self::disponible( $j ) ) {
				continue;
			}
			$pop = (float) ( $m['pop'][ $j ] ?? 0 );
			if ( ! $historial ) {
				$cands[] = [ 'id' => $j, 'puntaje' => $w['pop'] * $pop, 'cf' => 0.0, 'cb' => 0.0, 'pop' => $pop,
					'motivo' => sprintf( 'Popular: aparece en %d pedidos de Copayapu', (int) ( $m['cnt'][ $j ] ?? 0 ) ), 'origen' => 0 ];
				continue;
			}
			$suma_p = 0.0;
			$acf    = 0.0;
			$acb    = 0.0;
			$mejor  = -1.0;
			$origen = 0;
			foreach ( $historial as $h => $info ) {
				if ( $h === $j ) {
					continue;
				}
				$p       = (float) $info['peso'];
				$cf      = (float) ( $m['cf'][ $h ][ $j ] ?? 0 );
				$cb      = (float) ( $m['cb'][ $h ][ $j ] ?? 0 );
				$acf    += $p * $cf;
				$acb    += $p * $cb;
				$suma_p += $p;
				$aporte  = $p * ( $w['cf'] * $cf + $w['cb'] * $cb );
				if ( $aporte > $mejor ) {
					$mejor  = $aporte;
					$origen = (int) $h;
				}
			}
			if ( $suma_p <= 0 ) {
				continue;
			}
			$cf      = $acf / $suma_p;
			$cb      = $acb / $suma_p;
			$cands[] = [
				'id'      => $j,
				'puntaje' => $w['cf'] * $cf + $w['cb'] * $cb + $w['pop'] * $pop,
				'cf'      => $cf,
				'cb'      => $cb,
				'pop'     => $pop,
				'motivo'  => $mejor > 0 ? self::motivo( $origen, $j, $historial[ $origen ]['tipo'] ?? 'visto' ) : 'Popular entre los clientes de Copayapu',
				'origen'  => $mejor > 0 ? $origen : 0,
			];
		}
		usort( $cands, fn( $a, $b ) => [ $b['puntaje'], $a['id'] ] <=> [ $a['puntaje'], $b['id'] ] );
		return array_slice( $cands, 0, max( 0, $limite ) );
	}

	/** "Se compran juntos": productos con co-ocurrencia real (≥ 2 canastas) y lift > 1. */
	public static function juntos( int $pid, int $limite = 3 ): array {
		$m   = self::modelo();
		$out = [];
		foreach ( (array) ( $m['co'][ $pid ] ?? [] ) as $j => $v ) {
			$j    = (int) $j;
			$lift = (float) ( $m['lift'][ $pid ][ $j ] ?? 0 );
			if ( $v < 2 || $lift <= 1 || ! self::disponible( $j ) ) {
				continue;
			}
			$conf  = (float) ( $m['conf'][ $pid ][ $j ] ?? 0 );
			$out[] = [
				'id'      => $j,
				'puntaje' => (float) ( $m['cf'][ $pid ][ $j ] ?? 0 ),
				'cf'      => (float) ( $m['cf'][ $pid ][ $j ] ?? 0 ),
				'cb'      => (float) ( $m['cb'][ $pid ][ $j ] ?? 0 ),
				'pop'     => (float) ( $m['pop'][ $j ] ?? 0 ),
				'motivo'  => sprintf( 'El %s %% de los pedidos con %s también lo incluye · lift %s',
					self::num( $conf * 100, 0 ), $m['nombres'][ $pid ] ?? 'este producto', self::num( $lift, 1 ) ),
				'origen'  => $pid,
			];
		}
		usort( $out, fn( $a, $b ) => [ $b['puntaje'], $a['id'] ] <=> [ $a['puntaje'], $b['id'] ] );
		return array_slice( $out, 0, $limite );
	}

	/** Explicación legible de por qué se recomienda j a partir de h. */
	public static function motivo( int $h, int $j, string $tipo ): string {
		$m      = self::modelo();
		$w      = self::pesos();
		$nombre = $m['nombres'][ $h ] ?? 'un producto';
		$cf     = (float) ( $m['cf'][ $h ][ $j ] ?? 0 );
		$cb     = (float) ( $m['cb'][ $h ][ $j ] ?? 0 );
		$lift   = (float) ( $m['lift'][ $h ][ $j ] ?? 0 );
		if ( $w['cf'] * $cf >= $w['cb'] * $cb && ( $m['co'][ $h ][ $j ] ?? 0 ) >= 2 ) {
			return $lift > 1
				? sprintf( 'Se compra junto con %s (lift %s)', $nombre, self::num( $lift, 1 ) )
				: sprintf( 'También lo llevan quienes compran %s', $nombre );
		}
		$base = match ( $tipo ) {
			'carrito' => sprintf( 'Combina con %s, que está en tu carrito', $nombre ),
			'compra'  => sprintf( 'Porque compraste %s', $nombre ),
			'actual'  => sprintf( 'Parecido a %s', $nombre ),
			default   => sprintf( 'Porque viste %s', $nombre ),
		};
		$comun = self::rasgo_comun( $h, $j );
		return $comun ? $base . ' · ' . $comun : $base;
	}

	/** Primer rasgo compartido (categoría > atributo > precio) para enriquecer la explicación. */
	private static function rasgo_comun( int $h, int $j ): string {
		$m  = self::modelo();
		$rh = $m['rasgos'][ $h ] ?? [];
		$rj = $m['rasgos'][ $j ] ?? [];
		foreach ( [ 'cat', 'attr', 'tag' ] as $tipo ) {
			foreach ( $rh as $r ) {
				if ( strpos( $r, $tipo . '|' ) === 0 && in_array( $r, $rj, true ) ) {
					$etq = explode( '|', $r, 3 )[2] ?? '';
					return 'cat' === $tipo ? 'también en ' . $etq : 'mismo rasgo: ' . $etq;
				}
			}
		}
		return '';
	}

	public static function disponible( int $id ): bool {
		if ( ! isset( self::$disponible[ $id ] ) ) {
			$p                       = wc_get_product( $id );
			self::$disponible[ $id ] = $p && $p->is_visible() && $p->is_purchasable() && $p->is_in_stock();
		}
		return self::$disponible[ $id ];
	}

	public static function nombre_corto( string $nombre ): string {
		$n = preg_replace( '/\s+D\.\s*O\.\s+Valle del Huasco/u', '', $nombre );
		$n = preg_replace( '/\s+extra virgen/u', '', (string) $n );
		$n = preg_replace( '/\s*\((corporativa)\)/u', '', (string) $n );
		$n = trim( (string) $n );
		if ( mb_strlen( $n ) > 40 ) {
			$n = preg_replace( '/\s+\S*$/u', '', mb_substr( $n, 0, 40 ) ) . '…';
		}
		return $n;
	}

	public static function num( float $x, int $dec = 1 ): string {
		return number_format( $x, $dec, ',', '.' );
	}
}
