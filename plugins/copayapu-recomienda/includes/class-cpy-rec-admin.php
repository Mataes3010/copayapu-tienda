<?php
/**
 * Panel de administración: WooCommerce > Recomendador.
 * Pestañas: Resumen (entrenamiento y pesos), Reglas de asociación, Matriz de similitud,
 * Simular cliente y ¿Cómo funciona?
 */

defined( 'ABSPATH' ) || exit;

final class Copayapu_Rec_Admin {

	const SLUG = 'cpy-recomendador';
	private static string $hook = '';

	public static function init(): void {
		add_action( 'admin_menu', [ __CLASS__, 'menu' ], 60 );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'estilos' ] );
		add_action( 'admin_post_cpy_rec_entrenar', [ __CLASS__, 'accion_entrenar' ] );
		add_action( 'admin_post_cpy_rec_guardar', [ __CLASS__, 'accion_guardar' ] );
		add_filter( 'plugin_action_links_' . plugin_basename( CPY_REC_FILE ), function ( $links ) {
			array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">Panel</a>' );
			return $links;
		} );
	}

	public static function url( string $tab = '', array $extra = [] ): string {
		$args = [ 'page' => self::SLUG ];
		if ( $tab ) {
			$args['tab'] = $tab;
		}
		return add_query_arg( array_merge( $args, $extra ), admin_url( 'admin.php' ) );
	}

	public static function menu(): void {
		self::$hook = (string) add_submenu_page( 'woocommerce', 'Recomendador Copayapu', 'Recomendador', 'manage_woocommerce', self::SLUG, [ __CLASS__, 'pagina' ] );
	}

	public static function estilos( $hook ): void {
		if ( $hook === self::$hook ) {
			wp_enqueue_style( 'cpy-rec-admin', CPY_REC_URL . 'assets/admin.css', [], CPY_REC_VERSION );
		}
	}

	public static function accion_entrenar(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'No tienes permisos para esta acción.', 403 );
		}
		check_admin_referer( 'cpy_rec_entrenar' );
		$m = Copayapu_Rec_Modelo::entrenar( 'botón «Reentrenar» del panel' );
		wp_safe_redirect( self::url( '', [ 'cpy_ok' => 'entrenado', 'ms' => $m['duracion_ms'] ] ) );
		exit;
	}

	public static function accion_guardar(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'No tienes permisos para esta acción.', 403 );
		}
		check_admin_referer( 'cpy_rec_guardar' );
		Copayapu_Rec_Modelo::guardar_ajustes( [
			'w_cf'     => isset( $_POST['w_cf'] ) ? wc_clean( wp_unslash( $_POST['w_cf'] ) ) : 0,
			'w_cb'     => isset( $_POST['w_cb'] ) ? wc_clean( wp_unslash( $_POST['w_cb'] ) ) : 0,
			'w_pop'    => isset( $_POST['w_pop'] ) ? wc_clean( wp_unslash( $_POST['w_pop'] ) ) : 0,
			'simulado' => ! empty( $_POST['simulado'] ),
			'limite'   => isset( $_POST['limite'] ) ? absint( $_POST['limite'] ) : 4,
		] );
		Copayapu_Rec_Modelo::entrenar( 'cambio de ajustes del panel' );
		wp_safe_redirect( self::url( '', [ 'cpy_ok' => 'guardado' ] ) );
		exit;
	}

	// ------------------------------------------------------------------ Página

	public static function pagina(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'resumen';
		$tabs = [ 'resumen' => 'Resumen y entrenamiento', 'reglas' => 'Reglas de asociación', 'matriz' => 'Matriz de similitud', 'simular' => 'Simular cliente', 'como' => '¿Cómo funciona?' ];
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'resumen';
		}
		$m = Copayapu_Rec_Modelo::modelo();

		echo '<div class="wrap cpy-rec-admin"><h1>Recomendador híbrido Copayapu</h1>';
		echo '<p class="cpy-lead">Filtrado colaborativo ítem-ítem con reglas de asociación + similitud de contenido TF-IDF + popularidad. Personaliza la portada, la ficha de producto y el carrito.</p>';
		$ok = isset( $_GET['cpy_ok'] ) ? sanitize_key( wp_unslash( $_GET['cpy_ok'] ) ) : '';
		if ( 'entrenado' === $ok ) {
			$ms = isset( $_GET['ms'] ) ? absint( $_GET['ms'] ) : 0;
			echo '<div class="notice notice-success is-dismissible"><p>Modelo reentrenado en ' . esc_html( (string) $ms ) . ' ms.</p></div>';
		} elseif ( 'guardado' === $ok ) {
			echo '<div class="notice notice-success is-dismissible"><p>Ajustes guardados y modelo reentrenado.</p></div>';
		}
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $k => $t ) {
			echo '<a class="nav-tab' . ( $k === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::url( $k ) ) . '">' . esc_html( $t ) . '</a>';
		}
		echo '</nav><div class="cpy-tab">';
		switch ( $tab ) {
			case 'reglas':
				self::tab_reglas( $m );
				break;
			case 'matriz':
				self::tab_matriz( $m );
				break;
			case 'simular':
				self::tab_simular( $m );
				break;
			case 'como':
				self::tab_como();
				break;
			default:
				self::tab_resumen( $m );
		}
		echo '</div></div>';
	}

	private static function tab_resumen( array $m ): void {
		$aj       = Copayapu_Rec_Modelo::ajustes();
		$w        = Copayapu_Rec_Modelo::pesos();
		$cuando   = wp_date( 'd/m/Y H:i:s', (int) $m['entrenado'] );
		$hace     = human_time_diff( (int) $m['entrenado'], time() );
		$tarjetas = [
			[ 'Último entrenamiento', $cuando, 'hace ' . $hace . ' · ' . $m['motivo'] . ' · ' . $m['duracion_ms'] . ' ms' ],
			[ 'Pedidos reales', (string) $m['n_reales'], 'canastas de pedidos en espera, en proceso o completados' ],
			[ 'Historial simulado de entrenamiento', (string) $m['n_simuladas'], $aj['simulado'] ? 'canastas simuladas incluidas (negocio ficticio)' : 'desactivado: el modelo usa solo pedidos reales' ],
			[ 'Productos en el modelo', (string) $m['n_productos'], $m['n_pares'] . ' pares con co-ocurrencia · ' . $m['n_reglas'] . ' reglas con lift > 1' ],
		];
		echo '<div class="cpy-cards">';
		foreach ( $tarjetas as [ $t, $v, $d ] ) {
			echo '<div class="cpy-card"><span class="cpy-card__t">' . esc_html( $t ) . '</span><strong class="cpy-card__v">' . esc_html( $v ) . '</strong><span class="cpy-card__d">' . esc_html( $d ) . '</span></div>';
		}
		echo '</div>';

		echo '<div class="cpy-cols"><div class="cpy-box"><h2>Entrenamiento</h2>';
		echo '<p>El modelo se reentrena solo cuando un pedido pasa a «En espera», «Procesando» o «Completado», cuando cambia el catálogo y una vez al día (wp-cron). También puedes hacerlo manualmente:</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'cpy_rec_entrenar' );
		echo '<input type="hidden" name="action" value="cpy_rec_entrenar"><button class="button button-primary">Reentrenar modelo ahora</button></form>';
		$prox = wp_next_scheduled( 'cpy_rec_entrenar_diario' );
		if ( $prox ) {
			echo '<p class="description">Próximo reentrenamiento programado: ' . esc_html( wp_date( 'd/m/Y H:i', $prox ) ) . '.</p>';
		}

		echo '<h2>Pesos del modelo híbrido</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'cpy_rec_guardar' );
		echo '<input type="hidden" name="action" value="cpy_rec_guardar"><table class="form-table" role="presentation">';
		$campos = [ 'w_cf' => 'Filtrado colaborativo (w_cf)', 'w_cb' => 'Contenido TF-IDF (w_cb)', 'w_pop' => 'Popularidad (w_pop)' ];
		foreach ( $campos as $k => $label ) {
			echo '<tr><th scope="row"><label for="' . esc_attr( $k ) . '">' . esc_html( $label ) . '</label></th><td><input type="number" step="0.05" min="0" max="1" id="' . esc_attr( $k ) . '" name="' . esc_attr( $k ) . '" value="' . esc_attr( (string) $aj[ $k ] ) . '" class="small-text"> <span class="description">normalizado: ' . esc_html( Copayapu_Rec_Modelo::num( $w[ substr( $k, 2 ) ] * 100, 0 ) ) . ' %</span></td></tr>';
		}
		echo '<tr><th scope="row">Historial simulado</th><td><label><input type="checkbox" name="simulado" value="1"' . checked( (int) $aj['simulado'], 1, false ) . '> Incluir el historial simulado de entrenamiento (' . esc_html( (string) self::total_simuladas() ) . ' canastas)</label><p class="description">Copayapu es un negocio ficticio: sin estas canastas el filtrado colaborativo solo contaría con los pedidos de prueba.</p></td></tr>';
		echo '<tr><th scope="row"><label for="limite">Productos por sección</label></th><td><input type="number" min="3" max="8" id="limite" name="limite" value="' . esc_attr( (string) $aj['limite'] ) . '" class="small-text"></td></tr>';
		echo '</table><button class="button">Guardar y reentrenar</button></form></div>';

		echo '<div class="cpy-box"><h2>Popularidad (arranque en frío)</h2><table class="widefat striped"><thead><tr><th>Producto</th><th>Canastas</th><th>Popularidad</th></tr></thead><tbody>';
		$cnt = $m['cnt'];
		arsort( $cnt );
		foreach ( array_slice( $cnt, 0, 15, true ) as $id => $v ) {
			$p = (float) ( $m['pop'][ $id ] ?? 0 );
			echo '<tr><td>' . esc_html( $m['nombres'][ $id ] ?? '#' . $id ) . '</td><td>' . esc_html( (string) $v ) . '</td><td><span class="cpy-bar"><span style="width:' . esc_attr( (string) round( $p * 100 ) ) . '%"></span></span> ' . esc_html( Copayapu_Rec_Modelo::num( $p, 2 ) ) . '</td></tr>';
		}
		echo '</tbody></table></div></div>';
	}

	private static function total_simuladas(): int {
		$archivo = CPY_REC_DIR . 'data/historial-simulado.json';
		$datos   = is_readable( $archivo ) ? json_decode( (string) file_get_contents( $archivo ), true ) : [];
		return count( (array) ( $datos['canastas'] ?? [] ) );
	}

	private static function tab_reglas( array $m ): void {
		echo '<p>Reglas de asociación <em>antecedente → consecuente</em> calculadas sobre ' . esc_html( (string) ( $m['n_reales'] + $m['n_simuladas'] ) ) . ' canastas (' . esc_html( (string) $m['n_reales'] ) . ' pedidos reales + ' . esc_html( (string) $m['n_simuladas'] ) . ' del historial simulado de entrenamiento). Se muestran las reglas con al menos 2 canastas en común, ordenadas por lift.</p>';
		echo '<ul class="cpy-def"><li><strong>Soporte</strong>: % de canastas que contienen ambos productos.</li><li><strong>Confianza</strong>: de las canastas con el antecedente, % que también tiene el consecuente.</li><li><strong>Lift</strong>: confianza ÷ popularidad del consecuente. Mayor que 1 indica que se compran juntos más de lo esperado por azar.</li></ul>';
		echo '<table class="widefat striped cpy-reglas"><thead><tr><th>#</th><th>Antecedente</th><th></th><th>Consecuente</th><th>Canastas juntos</th><th>Soporte</th><th>Confianza</th><th>Lift</th></tr></thead><tbody>';
		$i = 0;
		foreach ( $m['reglas'] as $r ) {
			if ( ++$i > 40 ) {
				break;
			}
			$clase = $r['lift'] >= 2 ? 'cpy-alto' : ( $r['lift'] > 1 ? 'cpy-medio' : 'cpy-bajo' );
			echo '<tr><td>' . esc_html( (string) $i ) . '</td><td>' . esc_html( $m['nombres'][ $r['a'] ] ?? '' ) . '</td><td>→</td><td>' . esc_html( $m['nombres'][ $r['b'] ] ?? '' ) . '</td><td>' . esc_html( (string) $r['co'] ) . '</td><td>' . esc_html( Copayapu_Rec_Modelo::num( $r['soporte'] * 100, 1 ) ) . ' %</td><td>' . esc_html( Copayapu_Rec_Modelo::num( $r['confianza'] * 100, 1 ) ) . ' %</td><td><span class="cpy-lift ' . esc_attr( $clase ) . '">' . esc_html( Copayapu_Rec_Modelo::num( $r['lift'], 2 ) ) . '</span></td></tr>';
		}
		if ( ! $m['reglas'] ) {
			echo '<tr><td colspan="8">Aún no hay suficientes canastas para calcular reglas.</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function tab_matriz( array $m ): void {
		$tipo   = isset( $_GET['tipo'] ) ? sanitize_key( wp_unslash( $_GET['tipo'] ) ) : 'hibrida';
		$tipos  = [ 'hibrida' => 'Híbrida (w_cf·CF + w_cb·CB + w_pop·Pop)', 'cf' => 'Filtrado colaborativo (coseno de co-ocurrencia)', 'cb' => 'Contenido (coseno TF-IDF)' ];
		$tipo   = isset( $tipos[ $tipo ] ) ? $tipo : 'hibrida';
		$ids    = $m['ids'];
		echo '<p>Similitud entre cada par de productos. Las filas son el producto que el cliente ve o tiene en el carrito; las columnas, el candidato a recomendar. Pasa el cursor por una celda para ver el valor.</p><p>';
		foreach ( $tipos as $k => $t ) {
			echo '<a class="button' . ( $k === $tipo ? ' button-primary' : '' ) . '" href="' . esc_url( self::url( 'matriz', [ 'tipo' => $k ] ) ) . '">' . esc_html( $t ) . '</a> ';
		}
		echo '</p><div class="cpy-matriz-wrap"><table class="cpy-matriz"><thead><tr><th></th>';
		foreach ( $ids as $n => $id ) {
			echo '<th title="' . esc_attr( $m['nombres'][ $id ] ?? '' ) . '">' . esc_html( (string) ( $n + 1 ) ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$max = 0.0;
		foreach ( $ids as $i ) {
			foreach ( $ids as $j ) {
				if ( $i !== $j ) {
					$max = max( $max, Copayapu_Rec_Modelo::similitud( $i, $j, $tipo ) );
				}
			}
		}
		$max = $max > 0 ? $max : 1;
		foreach ( $ids as $n => $i ) {
			echo '<tr><th scope="row">' . esc_html( ( $n + 1 ) . '. ' . ( $m['nombres'][ $i ] ?? '' ) ) . '</th>';
			foreach ( $ids as $j ) {
				if ( $i === $j ) {
					echo '<td class="cpy-diag"></td>';
					continue;
				}
				$v     = Copayapu_Rec_Modelo::similitud( $i, $j, $tipo );
				$alfa  = round( min( 1, $v / $max ), 2 );
				$color = $alfa > 0.55 ? '#fff' : '#1E2619';
				$tit   = ( $m['nombres'][ $i ] ?? '' ) . ' → ' . ( $m['nombres'][ $j ] ?? '' ) . ': ' . Copayapu_Rec_Modelo::num( $v, 3 );
				echo '<td style="background:rgba(70,89,31,' . esc_attr( (string) $alfa ) . ');color:' . esc_attr( $color ) . '" title="' . esc_attr( $tit ) . '">' . esc_html( $v > 0 ? Copayapu_Rec_Modelo::num( $v * 100, 0 ) : '' ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div><p class="description">Valores × 100. El color es relativo al máximo de la matriz.</p>';
	}

	private static function tab_simular( array $m ): void {
		$vistos  = isset( $_GET['vistos'] ) ? array_map( 'absint', (array) wp_unslash( $_GET['vistos'] ) ) : [];
		$carrito = isset( $_GET['carrito'] ) ? array_map( 'absint', (array) wp_unslash( $_GET['carrito'] ) ) : [];
		$vistos  = array_values( array_intersect( $vistos, $m['ids'] ) );
		$carrito = array_values( array_intersect( $carrito, $m['ids'] ) );

		echo '<p>Elige lo que «vio» y lo que tiene en el carrito un cliente imaginario y mira cómo el modelo ordena los candidatos. Es el mismo cálculo que se ejecuta en la tienda.</p>';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="tab" value="simular">';
		echo '<div class="cpy-cols"><fieldset class="cpy-box"><legend><strong>Productos vistos</strong> (el orden de la lista define la recencia: el primero marcado es el más reciente)</legend>';
		foreach ( $m['ids'] as $id ) {
			echo '<label class="cpy-check"><input type="checkbox" name="vistos[]" value="' . esc_attr( (string) $id ) . '"' . checked( in_array( $id, $vistos, true ), true, false ) . '> ' . esc_html( $m['nombres'][ $id ] ?? '' ) . '</label>';
		}
		echo '</fieldset><fieldset class="cpy-box"><legend><strong>En el carrito</strong></legend>';
		foreach ( $m['ids'] as $id ) {
			echo '<label class="cpy-check"><input type="checkbox" name="carrito[]" value="' . esc_attr( (string) $id ) . '"' . checked( in_array( $id, $carrito, true ), true, false ) . '> ' . esc_html( $m['nombres'][ $id ] ?? '' ) . '</label>';
		}
		echo '</fieldset></div><p><button class="button button-primary">Calcular recomendaciones</button> <a class="button" href="' . esc_url( self::url( 'simular' ) ) . '">Limpiar</a></p></form>';

		$hist = [];
		foreach ( $vistos as $pos => $id ) {
			$hist[ $id ] = [ 'peso' => Copayapu_Rec_Perfil::DECAIMIENTO ** $pos, 'tipo' => 'visto' ];
		}
		foreach ( $carrito as $id ) {
			$hist[ $id ] = [ 'peso' => ( $hist[ $id ]['peso'] ?? 0 ) + Copayapu_Rec_Perfil::PESO_CARRITO, 'tipo' => 'carrito' ];
		}
		$recs = Copayapu_Rec_Modelo::recomendar( $hist, array_merge( $vistos, $carrito ), 15, false );

		echo '<h2>Resultado</h2>';
		if ( $hist ) {
			echo '<p>Historial usado: ';
			$partes = [];
			foreach ( $hist as $id => $h ) {
				$partes[] = ( $m['nombres'][ $id ] ?? '' ) . ' (' . $h['tipo'] . ', peso ' . Copayapu_Rec_Modelo::num( $h['peso'], 2 ) . ')';
			}
			echo esc_html( implode( ' · ', $partes ) ) . '</p>';
		} else {
			echo '<p>Sin historial: el modelo cae en <strong>arranque en frío</strong> y ordena por popularidad.</p>';
		}
		$w = Copayapu_Rec_Modelo::pesos();
		echo '<table class="widefat striped"><thead><tr><th>#</th><th>Producto candidato</th><th>Puntaje</th><th>CF (×' . esc_html( Copayapu_Rec_Modelo::num( $w['cf'], 2 ) ) . ')</th><th>Contenido (×' . esc_html( Copayapu_Rec_Modelo::num( $w['cb'], 2 ) ) . ')</th><th>Popularidad (×' . esc_html( Copayapu_Rec_Modelo::num( $w['pop'], 2 ) ) . ')</th><th>Explicación que ve el cliente</th></tr></thead><tbody>';
		foreach ( $recs as $n => $r ) {
			echo '<tr' . ( $n < 4 ? ' class="cpy-top"' : '' ) . '><td>' . esc_html( (string) ( $n + 1 ) ) . '</td><td>' . esc_html( $m['nombres'][ $r['id'] ] ?? '' ) . '</td><td><strong>' . esc_html( Copayapu_Rec_Modelo::num( $r['puntaje'], 3 ) ) . '</strong></td><td>' . esc_html( Copayapu_Rec_Modelo::num( $r['cf'], 3 ) ) . '</td><td>' . esc_html( Copayapu_Rec_Modelo::num( $r['cb'], 3 ) ) . '</td><td>' . esc_html( Copayapu_Rec_Modelo::num( $r['pop'], 3 ) ) . '</td><td>' . esc_html( $r['motivo'] ) . '</td></tr>';
		}
		echo '</tbody></table><p class="description">Las 4 primeras filas (resaltadas) son las que se mostrarían en la portada.</p>';
	}

	private static function tab_como(): void {
		?>
		<div class="cpy-como">
			<h2>1. Datos de entrada</h2>
			<ul>
				<li><strong>Canastas</strong>: cada pedido real en espera, en proceso o completado aporta el conjunto de productos que se compraron juntos. Como Copayapu es un negocio ficticio, se suma un <strong>historial simulado de entrenamiento</strong> de 150 canastas generadas con semilla fija a partir de seis segmentos de clientes (despensa gourmet, colación y repostería, dulces nativos, regalo tradicional, canastas de regalo y regalo corporativo). Se puede desactivar en la pestaña Resumen.</li>
				<li><strong>Catálogo</strong>: categoría, etiquetas, atributos (origen y ocasión) y rango de precio de cada producto.</li>
				<li><strong>Comportamiento del visitante</strong>: los últimos 10 productos que vio (cookie propia, peso 0,85<sup>posición</sup>), lo que tiene en el carrito (peso 1,2) y, si inició sesión, lo que compró antes (peso 0,7).</li>
			</ul>
			<h2>2. Entrenamiento (fuera de línea)</h2>
			<ul>
				<li><strong>Filtrado colaborativo ítem-ítem</strong>: matriz de co-ocurrencia co(i,j) y similitud coseno <code>co(i,j) / √(n(i)·n(j))</code>.</li>
				<li><strong>Reglas de asociación</strong>: soporte, confianza y lift de cada par (como en el algoritmo Apriori para pares).</li>
				<li><strong>Contenido</strong>: vectores TF-IDF de rasgos (peso por tipo: categoría 1,0; etiqueta 0,8; atributo 0,7; precio 0,4) y similitud coseno.</li>
				<li><strong>Popularidad</strong>: frecuencia en canastas normalizada a [0, 1]; sirve para el arranque en frío.</li>
				<li>El resultado se guarda en la base de datos y se recalcula al cambiar un pedido de estado, al editar el catálogo y una vez al día.</li>
			</ul>
			<h2>3. Recomendación (en cada visita)</h2>
			<p><code>score(j) = Σ<sub>h∈H</sub> p<sub>h</sub>·[w<sub>cf</sub>·CF(h,j) + w<sub>cb</sub>·CB(h,j)] / Σ p<sub>h</sub> + w<sub>pop</sub>·Pop(j)</code></p>
			<p>Se descartan los productos que ya están en el carrito, los que se están viendo y los que no tienen stock. Cada tarjeta muestra la explicación del producto del historial que más aportó (por ejemplo, «Se compra junto con Pasas flame de Copiapó (lift 2,1)» o «Porque viste Miel multifloral…»).</p>
			<h2>4. Dónde se ve en la tienda</h2>
			<ul>
				<li><strong>Portada</strong>: «Recomendado para ti» (o «Lo más pedido» si no hay historial).</li>
				<li><strong>Ficha de producto</strong>: «Se compran juntos» (reglas de asociación) y «También te puede gustar» (híbrido personalizado). Reemplaza los productos relacionados nativos de WooCommerce.</li>
				<li><strong>Carrito</strong>: «Completa tu pedido».</li>
				<li><strong>Shortcode</strong>: <code>[copayapu_recomendados limite="4" titulo="…"]</code>.</li>
			</ul>
			<h2>5. Privacidad (Ley N.° 21.719)</h2>
			<p>El cliente puede borrar su historial o desactivar la personalización desde cada sección y desde <em>Mi cuenta</em>. Con la personalización desactivada solo se muestran productos populares y similares al que se está viendo.</p>
			<h2>Cómo demostrarlo</h2>
			<ol>
				<li>Abre la portada en una ventana de incógnito: aparece «Lo más pedido en Copayapu».</li>
				<li>Visita el Pajarete y luego la Mermelada de chañar; vuelve a la portada: ahora dice «Recomendado para ti» con explicaciones basadas en esos productos.</li>
				<li>Agrega un producto al carrito y abre el carrito: «Completa tu pedido» cambia según su contenido.</li>
				<li>Haz un pedido: el modelo se reentrena al instante (ver «Último entrenamiento» en la pestaña Resumen).</li>
			</ol>
		</div>
		<?php
	}
}
