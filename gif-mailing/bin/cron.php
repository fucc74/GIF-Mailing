<?php
/**
 * Per il cron di Hostinger, ogni 5 minuti:
 * php /percorso/wp-content/plugins/gif-mailing/bin/cron.php
 */

if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 403 );
	exit;
}

$dir = __DIR__;
while ( ! is_file( "$dir/wp-load.php" ) && dirname( $dir ) !== $dir ) {
	$dir = dirname( $dir );
}
if ( ! is_file( "$dir/wp-load.php" ) ) {
	fwrite( STDERR, "wp-load.php non trovato\n" );
	exit( 1 );
}
require "$dir/wp-load.php";

if ( ! class_exists( 'GIFM_Queue' ) ) {
	exit; // Plugin disattivato.
}

GIFM_Schema::maybe_upgrade();
GIFM_Automations::run();
$report = GIFM_Queue::process();
GIFM_Health::cron_ran(); // Anche con errori di invio: il cron gira.
if ( $report['error'] ) {
	fwrite( STDERR, 'GIF Mailing: ' . $report['error'] . "\n" );
	exit( 1 );
}
