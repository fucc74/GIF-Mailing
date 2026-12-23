<?php
/**
 * Plugin Name: GIF Mailing Ponte
 * Description: Modulo di iscrizione [gif_iscrizione] che passa l'indirizzo al motore sul negozio.
 * Version: 0.2.1
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Sul sito principale un errore è il danno peggiore: codice volutamente semplice (PHP 7.4+).
if ( version_compare( PHP_VERSION, '7.4', '<' ) ) {
	return;
}

try {
	require_once __DIR__ . '/ponte.php';
	GIFM_Ponte::register( __FILE__ );
} catch ( \Throwable $e ) {
	error_log( 'GIF Mailing Ponte: ' . $e->getMessage() );
}
