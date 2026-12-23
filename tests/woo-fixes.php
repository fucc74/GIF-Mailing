<?php
/** Incluso da features.php: pagamenti falliti, rimborsi, ripetizioni, coupon, checkout, statistiche. */

$runs  = GIFM_Schema::table( 'runs' );
$carts = GIFM_Schema::table( 'carts' );
$clear = static function () use ( $reset, $wpdb, $runs, $carts, $add ) {
	$reset();
	$wpdb->query( "TRUNCATE $runs" );
	$wpdb->query( "TRUNCATE $carts" );
	delete_option( 'gifm_automations' );
	foreach ( wc_get_orders( array( 'billing_email' => 'prova@example.com', 'limit' => -1 ) ) as $old ) {
		$old->delete( true );
	}
	$add( 'prova@example.com' );
};
$order = static function ( string $status ) {
	$o = wc_create_order();
	$o->set_billing_email( 'prova@example.com' );
	$o->save();
	$o->update_status( $status );
	return $o;
};
$count = static fn( string $table ): int => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" );
$mail  = static fn( string $body = 'testo' ) => array( 'id' => 'mmmm', 'type' => 'email', 'subject' => 'Oggetto mio', 'body' => $body );
$wait  = array( 'id' => 'wwww', 'type' => 'wait', 'amount' => 1, 'unit' => 'days' );
$on    = static function ( string $key, array $steps ) {
	GIFM_Automations::save( $key, array( 'enabled' => true, 'steps' => GIFM_Flow::sanitize( $steps, true ) ) );
};

echo "\n# Correzioni WooCommerce\n";
$clear();
$on( 'abandoned_cart', array( $wait, $mail() ) );
GIFM_Woo::save_cart( 'prova@example.com', array( 'Libro' ) );
$failed = $order( 'pending' );
$failed->update_status( 'failed' );
ok( 1 === $count( $carts ), 'pagamento fallito: il carrello resta' );
$order( 'processing' );
ok( 0 === $count( $carts ), 'pagato: il carrello si chiude' );
GIFM_Woo::save_cart( 'prova@example.com', array( 'Libro' ) );
$order( 'on-hold' );
ok( 0 === $count( $carts ), 'bonifico in attesa: niente promemoria' );

$clear();
$on( 'first_purchase', array( $wait, $mail() ) );
$paid = $order( 'processing' );
ok( 1 === $count( $runs ), 'primo acquisto parte' );
$paid->update_status( 'refunded' );
ok( 0 === $count( $runs ), 'rimborso prima dell\'invio: percorso tolto' );
$order( 'processing' );
ok( 1 === $count( $runs ), 'al nuovo acquisto riparte' );
$clear();
$on( 'first_purchase', array( $mail(), $wait, array( 'id' => 'nnnn', 'type' => 'email', 'subject' => 'Dopo', 'body' => 'x' ) ) );
$order( 'processing' )->update_status( 'refunded' );
ok( 'stopped' === $wpdb->get_var( "SELECT status FROM $runs" ) && 'skipped' === $wpdb->get_var( "SELECT status FROM $q_table" ), 'rimborso: fermo e coda annullata' );

$clear();
$on( 'lapsed', array( $mail() ) );
$table = GIFM_Schema::table( 'subscribers' );
$daily = static function () {
	delete_option( 'gifm_daily' );
	$m = new ReflectionMethod( 'GIFM_Automations', 'run_daily' );
	$m->setAccessible( true );
	$m->invoke( null );
};
$wpdb->query( "UPDATE $table SET last_order_at = '2020-01-01 10:00:00'" );
if ( (int) wp_date( 'G', null, new DateTimeZone( 'Europe/Rome' ) ) >= 9 ) {
	$daily();
	$daily();
	ok( 1 === $count( $runs ) && '2020-01-01 10:00:00' === $wpdb->get_var( "SELECT occurrence FROM $runs" ), 'cliente fermo: una volta per periodo, non per anno' );
	$wpdb->query( "UPDATE $table SET last_order_at = '2021-01-01 10:00:00'" );
	$daily();
	ok( 2 === $count( $runs ), 'dopo un nuovo ordine può ripartire' );
}

$clear();
$on( 'welcome', array( array( 'id' => 'cccc', 'type' => 'coupon', 'percent' => 10, 'days' => 5 ), $mail( '{{coupon}} [libri categoria="non-esiste"]' ) ) );
$coupons = static fn() => (int) wp_count_posts( 'shop_coupon' )->publish;
$before  = $coupons();
GIFM_Automations::trigger( 'welcome', 'prova@example.com' );
for ( $i = 0; $i < 3; $i++ ) {
	$wpdb->query( "UPDATE $runs SET next_at = '2000-01-01 00:00:00'" );
	GIFM_Flow::run_due();
}
wp_cache_flush();
ok( $before + 1 === $coupons() && 0 === $count( $q_table ) && 'active' === $wpdb->get_var( "SELECT status FROM $runs" ), 'email non componibile: un solo coupon, riprova più tardi' );

$sum = GIFM_Automations::summary( 'welcome' );
ok( 'tua, 1 email' === $sum['content'] && 'Oggetto mio' === $sum['subject'] && 1 === $sum['starts'], 'elenco: oggetto salvato e conteggio' );
ok( str_starts_with( GIFM_Automations::summary( 'loyal' )['content'], 'predefinita' ), 'elenco: predefinita' );
$on( 'loyal', array() );
ok( 'vuota' === GIFM_Automations::summary( 'loyal' )['content'], 'elenco: vuota' );
$clear();
$on( 'abandoned_cart', array( $mail() ) );
GIFM_Automations::trigger( 'abandoned_cart', 'prova@example.com' );
GIFM_Queue::process();
ok( 1 === GIFM_Automations::summary( 'abandoned_cart' )['sent'], 'statistiche: inviate' );

echo "\n# Iscrizione al checkout\n";
$clear();
GIFM_Subscribers::erase( 'prova@example.com' );
$wpdb->query( "DELETE FROM $table WHERE email = 'prova@example.com'" );
$wpdb->query( 'TRUNCATE ' . GIFM_Schema::table( 'suppressions' ) );
$o = wc_create_order();
$o->set_billing_email( 'prova@example.com' );
$o->update_meta_data( '_wc_other/gif-mailing/newsletter', '1' );
$o->save();
GIFM_Woo::checkout_optin( $o );
ok( false === wp_next_scheduled( 'gifm_checkout_signup', array( 'prova@example.com', '', '', md5( 'order-' . $o->get_id() ) ) ), 'spenta di default' );
$on( 'first_purchase', array( $wait, $mail() ) );
$o->update_status( 'processing' );
GIFM_Woo::checkout_signup( 'prova@example.com', 'Ada', '127.0.0.1', md5( 'x' ) );
$sub = GIFM_Subscribers::find( 'prova@example.com' );
ok( $sub && 'unconfirmed' === $sub->status && 0 === $count( $runs ), 'resta da confermare' );
GIFM_Signup::handle( 'POST', $sub->confirm_token );
ok( 'active' === GIFM_Subscribers::find( 'prova@example.com' )->status && 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM $runs WHERE automation = 'first_purchase'" ), 'confermato dopo l\'acquisto: entra nel primo acquisto' );
$clear();
