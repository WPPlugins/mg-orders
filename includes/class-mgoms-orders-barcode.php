<?php
/**
 * Code 128 (set B) barcodes as inline SVG, for printed pages: the order number on packing slips and the command cards
 * of the packing assistant (work with the scanner only). Drawn here, no library and nothing loaded from outside.
 */

defined( 'ABSPATH' ) || exit;

final class MGOMS_Orders_Barcode {

	/** Bar and space widths of the values 0–105 (Code 128), then the stop pattern. */
	const PATTERNS = array(
		'212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213', '221312', '231212',
		'112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132', '221231', '213212', '223112', '312131',
		'311222', '321122', '321221', '312212', '322112', '322211', '212123', '212321', '232121', '111323', '131123', '131321',
		'112313', '132113', '132311', '211313', '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121',
		'313121', '211331', '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
		'314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214', '112412', '122114',
		'122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111', '111242', '121142', '121241', '114212',
		'124112', '124211', '411212', '421112', '421211', '212141', '214121', '412121', '111143', '111341', '131141', '114113',
		'114311', '411113', '411311', '113141', '114131', '311141', '411131', '211412', '211214', '211232',
	);

	const START_B = 104;
	const STOP    = '2331112';

	/**
	 * Module widths of a text in Code 128 B (printable ASCII 32–126), with the check value; '' for other characters.
	 *
	 * @return string Widths: bar, space, bar… (start, data, check, stop).
	 */
	public static function widths( $text ) {
		$text = (string) $text;
		if ( '' === $text || strlen( $text ) > 40 || ! preg_match( '/^[\x20-\x7E]+$/', $text ) ) {
			return '';
		}
		$sum = self::START_B;
		$out = self::PATTERNS[ self::START_B ];
		foreach ( str_split( $text ) as $i => $char ) {
			$value = ord( $char ) - 32;
			$sum  += ( $i + 1 ) * $value;
			$out  .= self::PATTERNS[ $value ];
		}
		return $out . self::PATTERNS[ $sum % 103 ] . self::STOP;
	}

	/**
	 * The barcode as an SVG element (black bars on white, 10 modules of quiet zone on each side).
	 *
	 * @param string $text   Text to encode.
	 * @param int    $height Bar height in px.
	 * @param int    $module Width of one module in px.
	 * @return string SVG markup (safe to print) or '' when the text cannot be encoded.
	 */
	public static function svg( $text, $height = 56, $module = 2 ) {
		$widths = self::widths( $text );
		if ( '' === $widths ) {
			return '';
		}
		$module = max( 1, (int) $module );
		$height = max( 10, (int) $height );
		$x      = 10;
		$rects  = '';
		foreach ( str_split( $widths ) as $i => $w ) {
			$w = (int) $w;
			if ( 0 === $i % 2 ) {
				$rects .= sprintf( '<rect x="%d" y="0" width="%d" height="%d"/>', $x * $module, $w * $module, $height );
			}
			$x += $w;
		}
		$total = ( $x + 10 ) * $module;
		return sprintf(
			'<svg class="mgoms-orders-barcode" xmlns="http://www.w3.org/2000/svg" width="%1$d" height="%2$d" viewBox="0 0 %1$d %2$d" role="img" aria-label="%3$s"><rect width="100%%" height="100%%" fill="#fff"/><g fill="#000">%4$s</g></svg>',
			$total,
			$height,
			esc_attr( $text ),
			$rects
		);
	}
}
