<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Le chiavi stanno solo in wp-config.php. Il resto si imposta anche dalla scheda Impostazioni;
 * se una costante è definita in wp-config.php, vince lei.
 */
class GIFM_Config {

	const OPTION = 'gifm_settings';

	/** Costante se definita, altrimenti l'impostazione salvata, altrimenti il predefinito. */
	public static function setting( string $constant, string $key, $default = '' ) {
		if ( defined( $constant ) ) {
			return constant( $constant );
		}
		$saved = (array) get_option( self::OPTION, array() );
		return isset( $saved[ $key ] ) && '' !== $saved[ $key ] ? $saved[ $key ] : $default;
	}

	public static function get( string $name, $default = '' ) {
		return defined( $name ) ? constant( $name ) : $default;
	}

	/** Dominio principale, ricavato dall'indirizzo di questa installazione (senza «www.» o «shop.»). */
	public static function domain(): string {
		return (string) preg_replace( '/^(www|shop)\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/** Sito dei contenuti, da cui si leggono gli articoli. */
	public static function site_url(): string {
		return rtrim( (string) self::get( 'GIFM_SITE_URL', 'https://' . self::domain() ), '/' );
	}

	/** Nome del sito senza l'eventuale coda dopo il trattino («Nome - Negozio» diventa «Nome»). */
	public static function brand(): string {
		return (string) preg_replace( '/\s+[-–—|]\s+.*$/u', '', wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
	}

	/** Attiva di default: si spegne solo con il booleano false. */
	public static function test_mode(): bool {
		return false !== self::get( 'GIFM_TEST_MODE', true );
	}

	/** @return string[] */
	public static function test_recipients(): array {
		$list = self::setting( 'GIFM_TEST_RECIPIENTS', 'test_recipients', array() );
		if ( is_string( $list ) ) {
			$list = explode( ',', $list );
		}
		$list = array_map( array( 'GIFM_Subscribers', 'normalize_email' ), (array) $list );
		return array_values( array_unique( array_filter( $list ) ) );
	}

	public static function may_send_to( string $email ): bool {
		return ! self::test_mode()
			|| in_array( GIFM_Subscribers::normalize_email( $email ), self::test_recipients(), true );
	}

	public static function from_email(): string {
		return (string) self::setting( 'GIFM_FROM_EMAIL', 'from_email', 'newsletter@' . self::domain() );
	}

	public static function from_name(): string {
		return (string) self::setting( 'GIFM_FROM_NAME', 'from_name', self::brand() );
	}

	/** Nome mittente delle automazioni: se vuoto è quello delle newsletter. */
	public static function from_name_auto(): string {
		return (string) self::setting( 'GIFM_FROM_NAME_AUTO', 'from_name_auto', self::from_name() );
	}

	public static function reply_to(): string {
		return (string) self::setting( 'GIFM_REPLY_TO', 'reply_to' );
	}

	public static function checkout_optin(): bool {
		return true === self::setting( 'GIFM_CHECKOUT_OPTIN', 'checkout_optin', false );
	}

	public static function ses_ready(): bool {
		return '' !== self::get( 'GIFM_AWS_ACCESS_KEY' )
			&& '' !== self::get( 'GIFM_AWS_SECRET_KEY' )
			&& (bool) preg_match( '/^[a-z]{2}-[a-z]+-\d$/', (string) self::get( 'GIFM_AWS_REGION' ) );
	}

	public static function batch_size(): int {
		return max( 1, min( 500, (int) self::get( 'GIFM_BATCH_SIZE', 50 ) ) );
	}

	public static function rate_per_second(): int {
		return max( 1, (int) self::get( 'GIFM_RATE_PER_SECOND', 10 ) );
	}
}
