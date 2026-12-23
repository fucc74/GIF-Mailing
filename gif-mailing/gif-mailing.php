<?php
/**
 * Plugin Name: GIF Mailing
 * Description: Newsletter propria con invio tramite Amazon SES. Parte in modalità di prova.
 * Version: 0.15.0
 * Requires PHP: 8.1
 * License: GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Questo file deve restare leggibile anche da PHP vecchi: un errore qui fermerebbe il negozio.
if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
	return;
}

define( 'GIFM_FILE', __FILE__ );

try {
	foreach ( array( 'config', 'schema', 'subscribers', 'importer', 'unsubscribe', 'signup', 'sns', 'tracking', 'templates', 'automations', 'flow', 'woo', 'ses', 'dns', 'queue', 'health', 'admin' ) as $gifm_part ) {
		require_once __DIR__ . '/includes/' . $gifm_part . '.php';
	}

	register_activation_hook( __FILE__, array( 'GIFM_Schema', 'install' ) );
	add_action( 'init', array( 'GIFM_Unsubscribe', 'maybe_handle' ), 1 );
	add_action( 'init', array( 'GIFM_Signup', 'maybe_handle' ), 1 );
	add_action( 'rest_api_init', array( 'GIFM_Signup', 'register_route' ) );
	add_action( 'rest_api_init', array( 'GIFM_SNS', 'register_route' ) );
	add_action( 'init', array( 'GIFM_Tracking', 'maybe_handle' ), 1 );
	GIFM_Woo::register();
	GIFM_Health::register();
	if ( is_admin() ) {
		GIFM_Admin::register();
	}
} catch ( \Throwable $e ) {
	error_log( 'GIF Mailing: ' . $e->getMessage() );
}
