<?php
/**
 * Utalvány-PDF szolgáltatás: a voucher rekordból determinisztikus PDF-et állít elő
 * (kép + szöveg + QR a sorszámból). A PDF nem tartalmaz időbélyeget/véletlent, így
 * bármikor bit-azonosan újragenerálható — ezért nem tároljuk, hanem igény szerint
 * (e-mail csatolás / admin letöltés) állítjuk elő.
 *
 * A `pgv_use_builtin_pdf` szűrővel kikapcsolható (ha a meglévő HTML→PDF rendszer
 * veszi át a kézbesítést a `pgv_voucher_issued` hookon).
 *
 * @package Pomodoro_Gift_Vouchers
 */

defined( 'ABSPATH' ) || exit;

class PGV_Voucher_PDF {

	/**
	 * Használjuk-e a beépített PDF-et?
	 */
	public static function enabled() {
		return (bool) apply_filters( 'pgv_use_builtin_pdf', true );
	}

	/**
	 * Az utalványhoz választott kép fájlja — tűrőképesen.
	 *
	 * Átépített / átköltöztetett webshopnál a régi hivatkozások elcsúszhatnak:
	 *  1) a kép-azonosító (képkészlet-sor) már nem létezik → a kép NEVE alapján
	 *     keressük meg ugyanabban az egységben;
	 *  2) a melléklet fájlja nincs a megszokott helyén (pl. a média CDN-re / külső
	 *     tárhelyre költözött, vagy csak a méretezett változat maradt meg) → az
	 *     eredeti, a „large”, végül a melléklet URL-jéről letöltött példány.
	 * Ha így sem lesz kép, hibát jelzünk (a POLYMAIND-vezérlőpult látja), hogy ne
	 * csendben készüljön kép nélküli utalvány.
	 */
	public static function image_path( array $voucher ) {
		if ( empty( $voucher['image_id'] ) && empty( $voucher['image_name'] ) ) {
			return ''; // nem választottak képet
		}
		$img  = ! empty( $voucher['image_id'] ) ? PGV_Images::get( (int) $voucher['image_id'] ) : null;
		$name = trim( (string) ( $voucher['image_name'] ?? '' ) );
		// Átépítés után ugyanaz az azonosító egy MÁSIK képre mutathat — ha a név nem
		// egyezik, a név a mérvadó (azt választotta a vásárló).
		if ( $img && '' !== $name && '' !== trim( (string) $img['title'] ) && trim( (string) $img['title'] ) !== $name ) {
			$img = PGV_Images::find_by_title( $name, (string) ( $voucher['unit_slug'] ?? '' ) ) ?: $img;
		}
		if ( ! $img && '' !== $name ) {
			$img = PGV_Images::find_by_title( (string) $voucher['image_name'], (string) ( $voucher['unit_slug'] ?? '' ) );
		}
		if ( ! $img ) {
			self::report_missing( $voucher, 'a kiválasztott kép nincs a képkészletben' );
			return '';
		}
		$path = self::attachment_path( (int) $img['attachment_id'] );
		if ( '' === $path ) {
			self::report_missing( $voucher, 'a kép fájlja nem érhető el (melléklet #' . (int) $img['attachment_id'] . ')' );
		}
		return $path;
	}

	/** Egy melléklet olvasható fájlja: eredeti → méretezett → letöltött másolat. */
	public static function attachment_path( $attachment_id ) {
		if ( $attachment_id <= 0 ) {
			return '';
		}
		$cands = array();
		if ( function_exists( 'wp_get_original_image_path' ) ) {
			$cands[] = wp_get_original_image_path( $attachment_id );
		}
		$cands[] = get_attached_file( $attachment_id );
		if ( function_exists( 'image_get_intermediate_size' ) ) {
			foreach ( array( 'large', 'medium_large' ) as $size ) {
				$mid = image_get_intermediate_size( $attachment_id, $size );
				if ( $mid && ! empty( $mid['path'] ) ) {
					$up      = wp_get_upload_dir();
					$cands[] = trailingslashit( $up['basedir'] ) . $mid['path'];
				}
			}
		}
		foreach ( $cands as $c ) {
			if ( $c && is_string( $c ) && @is_readable( $c ) ) { // phpcs:ignore
				return $c;
			}
		}

		// Végső eset: a melléklet URL-je (pl. CDN-re költöztetett média) — ideiglenes fájlba.
		$src = wp_get_attachment_image_src( $attachment_id, 'large' );
		$url = $src ? (string) $src[0] : (string) wp_get_attachment_url( $attachment_id );
		if ( '' === $url ) {
			return '';
		}
		$key  = 'pgv_imgdl_' . md5( $url );
		$tmp  = trailingslashit( get_temp_dir() ) . $key . '.img';
		if ( @is_readable( $tmp ) && filesize( $tmp ) > 0 ) { // phpcs:ignore
			return $tmp;
		}
		$r = wp_remote_get( $url, array( 'timeout' => 15 ) );
		if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
			return '';
		}
		$body = wp_remote_retrieve_body( $r );
		if ( '' === $body || false === @file_put_contents( $tmp, $body ) ) { // phpcs:ignore
			return '';
		}
		return $tmp;
	}

	private static function report_missing( array $voucher, $why ) {
		do_action(
			'pgv_error',
			'pdf_kep',
			'Az utalvány PDF-je kép nélkül készült: ' . $why . '.',
			array( 'serial' => (string) ( $voucher['serial'] ?? '' ), 'image_id' => (int) ( $voucher['image_id'] ?? 0 ), 'image_name' => (string) ( $voucher['image_name'] ?? '' ) ),
			'warning'
		);
	}

	/**
	 * A QR tartalma (a HANDOVER szerint „QR a sorszámból”).
	 */
	public static function qr_data( array $voucher ) {
		return apply_filters( 'pgv_qr_data', $voucher['serial'], $voucher );
	}

	/**
	 * PDF bájtok egy voucherhez.
	 */
	public static function bytes( array $voucher ) {
		$unit_name = PGV_Settings::get( 'unit_name', get_bloginfo( 'name' ) );

		$image_path = self::image_path( $voucher );

		// Logó (egységenként feltölthető a beállításokban).
		$logo_path = '';
		$logo_id   = (int) PGV_Settings::get( 'logo_attachment_id', 0 );
		if ( $logo_id ) {
			$logo_path = self::attachment_path( $logo_id );
		}

		return PGV_PDF::voucher_pdf( $voucher, self::qr_data( $voucher ), $unit_name, $image_path, $logo_path );
	}

	/**
	 * PDF ideiglenes fájlba írása (e-mail csatoláshoz). A hívó törölje utána.
	 *
	 * @return string|WP_Error Az abszolút fájl-útvonal.
	 */
	public static function to_temp_file( array $voucher ) {
		$bytes = self::bytes( $voucher );
		$name  = 'ajandekutalvany-' . sanitize_file_name( $voucher['serial'] ) . '.pdf';
		$path  = trailingslashit( get_temp_dir() ) . $name;

		$ok = file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( false === $ok ) {
			return new WP_Error( 'pgv_pdf_tmp', __( 'A PDF ideiglenes mentése sikertelen.', 'pomodoro-gift-vouchers' ) );
		}
		return $path;
	}

	/**
	 * PDF streamelése letöltésként (admin).
	 */
	public static function stream( array $voucher ) {
		$bytes    = self::bytes( $voucher );
		$filename = 'ajandekutalvany-' . sanitize_file_name( $voucher['serial'] ) . '.pdf';

		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . strlen( $bytes ) );
		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}
}
