<?php
/** Incluso da features.php: cron fermo, errori SES, avviso giornaliero. */

echo "\n# Controllo dell'invio\n";
$reset();
foreach ( array( 'gifm_cron_last', 'gifm_send_error', 'gifm_alert_day' ) as $name ) {
	delete_option( $name );
}
$add( 'prova@example.com' );
$mails = array();
$catch = static function ( $pre, $atts ) use ( &$mails ) {
	$mails[] = $atts;
	return true;
};
add_filter( 'pre_wp_mail', $catch, 10, 2 );
$check = static function () {
	wp_cache_delete( 'gifm_alert_day', 'options' );
	GIFM_Health::check();
};

$check();
ok( ! $mails && ! GIFM_Health::problems(), 'niente in coda: cron mai partito non allarma' );
$c = GIFM_Queue::create_campaign( 0, 'x', 'ciao', 'semplice' );
GIFM_Queue::enqueue( $c );
$check();
$check();
ok( 1 === count( $mails ) && get_option( 'admin_email' ) === $mails[0]['to'] && str_contains( $mails[0]['message'], 'cron' ), 'cron fermo con coda: una sola email al giorno' );
$wpdb->query( "UPDATE $wpdb->options SET option_value = '2000-01-01' WHERE option_name = 'gifm_alert_day'" );
$check();
ok( 2 === count( $mails ), 'il giorno dopo si riavvisa' );
GIFM_Health::cron_ran();
ok( ! GIFM_Health::problems(), 'cron appena girato: nessun problema' );
update_option( 'gifm_cron_last', time() - 29 * 60 );
ok( ! GIFM_Health::problems(), '29 minuti: ancora ok' );
update_option( 'gifm_cron_last', time() - 31 * 60 );
ok( 1 === count( GIFM_Health::problems() ), '31 minuti: fermo' );
GIFM_Health::cron_ran();

$reply = 403;
GIFM_Queue::process();
$error = GIFM_Health::last_error();
ok( $error && ! $error['resolved'] && str_contains( $error['message'], '403' ) && 1 === count( GIFM_Health::problems() ), 'errore SES registrato e segnalato' );
ob_start();
wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID );
GIFM_Health::notice();
wp_set_current_user( 0 );
ok( str_contains( ob_get_clean(), '403' ), 'avviso in admin' );
$reply = 200;
GIFM_Queue::process();
ok( GIFM_Health::last_error()['resolved'] && ! GIFM_Health::problems(), 'al primo invio riuscito l\'avviso sparisce' );
GIFM_SES::send( 'estraneo@example.com', 'x', 'x', 'x' );
ok( GIFM_Health::last_error()['resolved'], 'il blocco della modalità di prova non è un errore' );
GIFM_Health::send_failed( 'vecchio' );
$old       = GIFM_Health::last_error();
$old['at'] = time() - 2 * DAY_IN_SECONDS;
update_option( 'gifm_send_error', $old );
ok( ! GIFM_Health::problems(), 'errore di due giorni fa senza coda: non insiste' );

do_action( 'init' );
ok( false !== wp_next_scheduled( 'gifm_watchdog' ) && 'gifm_15min' === wp_get_schedule( 'gifm_watchdog' ), 'controllo programmato su WP-Cron' );

delete_option( 'gifm_cron_last' );
// Copia dentro WordPress: nell'ambiente di prova il plugin è un link e lo script non lo risalirebbe.
$copy = ABSPATH . 'gifm-test-cron.php';
copy( dirname( GIFM_FILE ) . '/bin/cron.php', $copy );
exec( 'php ' . escapeshellarg( $copy ) . ' 2>&1', $out );
unlink( $copy );
wp_cache_delete( 'gifm_cron_last', 'options' );
wp_cache_delete( 'notoptions', 'options' );
ok( GIFM_Health::last_run() > time() - 60, 'bin/cron.php registra il giro' );

remove_filter( 'pre_wp_mail', $catch, 10 );
foreach ( array( 'gifm_cron_last', 'gifm_send_error', 'gifm_alert_day' ) as $name ) {
	delete_option( $name );
}
$reset();
$add( 'prova@example.com' );
