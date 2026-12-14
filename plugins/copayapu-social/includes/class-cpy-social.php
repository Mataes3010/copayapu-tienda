<?php
/**
 * Ajustes y utilidades comunes de Copayapu Social (redes, íconos y enlaces).
 */

defined( 'ABSPATH' ) || exit;

final class Copayapu_Social {

	const OPCION = 'cpy_social_ajustes';
	const CLICS  = 'cpy_social_clics';

	/** Redes para compartir y su etiqueta visible. */
	const REDES = [
		'whatsapp'  => 'WhatsApp',
		'facebook'  => 'Facebook',
		'x'         => 'X',
		'pinterest' => 'Pinterest',
		'telegram'  => 'Telegram',
		'copia'     => 'Copiar enlace',
		'nativo'    => 'Compartir (móvil)',
	];

	public static function ajustes_por_defecto(): array {
		return [
			'instagram'      => 'copayapu.saboresdeatacama',
			'facebook'       => 'copayapu.saboresdeatacama',
			'tiktok'         => 'copayapu.saboresdeatacama',
			'whatsapp'       => '',
			'mensaje_wa'     => 'Hola Copayapu, tengo una consulta',
			'hashtag'        => 'SaboresDeAtacama',
			'barra_superior' => 1,
			'boton_flotante' => 1,
		];
	}

	public static function ajustes(): array {
		$a = get_option( self::OPCION, [] );
		return wp_parse_args( is_array( $a ) ? $a : [], self::ajustes_por_defecto() );
	}

	public static function guardar_ajustes( array $d ): void {
		$usuario = fn( $v ) => substr( (string) preg_replace( '/[^A-Za-z0-9._-]/', '', ltrim( trim( (string) $v ), '@' ) ), 0, 60 );
		update_option( self::OPCION, [
			'instagram'      => $usuario( $d['instagram'] ?? '' ),
			'facebook'       => $usuario( $d['facebook'] ?? '' ),
			'tiktok'         => $usuario( $d['tiktok'] ?? '' ),
			'whatsapp'       => substr( (string) preg_replace( '/\D/', '', (string) ( $d['whatsapp'] ?? '' ) ), 0, 15 ),
			'mensaje_wa'     => substr( sanitize_text_field( (string) ( $d['mensaje_wa'] ?? '' ) ), 0, 160 ),
			'hashtag'        => substr( (string) preg_replace( '/[^\p{L}\p{N}_]/u', '', (string) ( $d['hashtag'] ?? '' ) ), 0, 40 ),
			'barra_superior' => empty( $d['barra_superior'] ) ? 0 : 1,
			'boton_flotante' => empty( $d['boton_flotante'] ) ? 0 : 1,
		], false );
	}

	/** Perfiles sociales configurados: [red => [etiqueta, url, usuario]]. */
	public static function perfiles(): array {
		$a   = self::ajustes();
		$out = [];
		if ( $a['instagram'] ) {
			$out['instagram'] = [ 'Instagram', 'https://www.instagram.com/' . rawurlencode( $a['instagram'] ) . '/', '@' . $a['instagram'] ];
		}
		if ( $a['facebook'] ) {
			$out['facebook'] = [ 'Facebook', 'https://www.facebook.com/' . rawurlencode( $a['facebook'] ), $a['facebook'] ];
		}
		if ( $a['tiktok'] ) {
			$out['tiktok'] = [ 'TikTok', 'https://www.tiktok.com/@' . rawurlencode( $a['tiktok'] ), '@' . $a['tiktok'] ];
		}
		return $out;
	}

	/** Agrega parámetros UTM a una URL. */
	public static function con_utm( string $url, string $fuente, string $medio, string $campania, array $extra = [] ): string {
		return add_query_arg( array_merge( [
			'utm_source'   => rawurlencode( $fuente ),
			'utm_medium'   => rawurlencode( $medio ),
			'utm_campaign' => rawurlencode( $campania ),
		], $extra ), $url );
	}

	/** URL "canónica" de la página actual (sin parámetros), para compartir. */
	public static function url_actual(): string {
		if ( is_singular() ) {
			return (string) get_permalink();
		}
		if ( function_exists( 'is_shop' ) && is_shop() ) {
			return (string) wc_get_page_permalink( 'shop' );
		}
		if ( is_category() || is_tag() || is_tax() ) {
			$link = get_term_link( get_queried_object() );
			return is_wp_error( $link ) ? home_url( '/' ) : (string) $link;
		}
		return home_url( '/' );
	}

	/** Íconos SVG en línea (sin dependencias externas). */
	public static function icono( string $red ): string {
		$p = [
			'whatsapp'  => '<path fill="currentColor" d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2Zm0 18.2a8.2 8.2 0 0 1-4.2-1.2l-.3-.2-3 .8.8-2.9-.2-.3A8.2 8.2 0 1 1 12 20.2Zm4.5-6.1c-.2-.1-1.5-.7-1.7-.8s-.4-.1-.6.1l-.8 1c-.1.2-.3.2-.5.1a6.7 6.7 0 0 1-3.3-2.9c-.2-.4.2-.4.7-1.3.1-.2 0-.3 0-.4l-.8-1.8c-.2-.5-.4-.4-.6-.4h-.5a1 1 0 0 0-.7.3 3 3 0 0 0-.9 2.2 5.2 5.2 0 0 0 1.1 2.7 11.8 11.8 0 0 0 4.5 4c1.7.7 2.3.8 3.2.6.5-.1 1.5-.6 1.7-1.2s.2-1.1.1-1.2l-.4-.3Z"/>',
			'facebook'  => '<path fill="currentColor" d="M14 8h3V4h-3c-2.8 0-5 2.2-5 5v2H6v4h3v9h4v-9h3l1-4h-4V9c0-.6.4-1 1-1Z"/>',
			'x'         => '<path fill="currentColor" d="M18.9 2H22l-7.5 8.6L23 22h-6.8l-5.3-7-6.1 7H1.7l8-9.2L1 2h7l4.8 6.4L18.9 2Zm-1.2 18h1.9L7.4 3.9H5.4L17.7 20Z"/>',
			'pinterest' => '<path fill="currentColor" d="M12 2a10 10 0 0 0-3.6 19.3c-.1-.8-.2-2 0-2.9l1.2-5s-.3-.6-.3-1.5c0-1.4.8-2.4 1.8-2.4.9 0 1.3.6 1.3 1.4 0 .9-.5 2.1-.8 3.3-.2 1 .5 1.8 1.5 1.8 1.8 0 3.1-1.9 3.1-4.6 0-2.4-1.7-4.1-4.2-4.1-2.9 0-4.6 2.2-4.6 4.4 0 .9.3 1.8.8 2.3l.1.3-.3 1.2c0 .2-.2.3-.4.2-1.3-.6-2.1-2.5-2.1-4 0-3.3 2.4-6.3 6.9-6.3 3.6 0 6.4 2.6 6.4 6 0 3.6-2.3 6.5-5.4 6.5-1.1 0-2.1-.6-2.4-1.2l-.7 2.5c-.2.9-.9 2.1-1.3 2.8A10 10 0 1 0 12 2Z"/>',
			'telegram'  => '<path fill="currentColor" d="m21.9 4.3-3.2 14.7c-.2 1-.9 1.3-1.7.8l-4.8-3.5-2.3 2.2c-.3.3-.5.5-1 .5l.3-4.9 8.9-8c.4-.3-.1-.5-.6-.2L6.5 13l-4.7-1.5c-1-.3-1-1 .2-1.5l18.6-7.1c.9-.3 1.6.2 1.3 1.4Z"/>',
			'instagram' => '<rect x="3" y="3" width="18" height="18" rx="5" fill="none" stroke="currentColor" stroke-width="2"/><circle cx="12" cy="12" r="4.2" fill="none" stroke="currentColor" stroke-width="2"/><circle cx="17.4" cy="6.6" r="1.3" fill="currentColor"/>',
			'tiktok'    => '<path fill="currentColor" d="M16.6 2h-3.3v13.2a2.9 2.9 0 1 1-2.9-2.9c.3 0 .6 0 .9.1V9a6.3 6.3 0 1 0 5.3 6.2V8.6a7.9 7.9 0 0 0 4.4 1.4V6.7a4.4 4.4 0 0 1-4.4-4.7Z"/>',
			'copia'     => '<path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"/>',
			'nativo'    => '<circle cx="18" cy="5" r="2.6" fill="currentColor"/><circle cx="6" cy="12" r="2.6" fill="currentColor"/><circle cx="18" cy="19" r="2.6" fill="currentColor"/><path stroke="currentColor" stroke-width="1.8" d="m8.3 10.8 7.4-4.3M8.3 13.2l7.4 4.3"/>',
		];
		return '<svg class="cpy-ico" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false">' . ( $p[ $red ] ?? '' ) . '</svg>';
	}

	/** Suma un clic en un botón de compartir (contador anónimo para el panel). */
	public static function contar_clic( string $red, string $contexto ): void {
		$c = get_option( self::CLICS, [] );
		$c = is_array( $c ) ? $c : [];
		$c[ $red ][ $contexto ] = (int) ( $c[ $red ][ $contexto ] ?? 0 ) + 1;
		update_option( self::CLICS, $c, false );
	}
}
