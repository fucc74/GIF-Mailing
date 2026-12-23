<?php
/** Incluso da features.php: automazioni a blocchi. */

$runs = GIFM_Schema::table( 'runs' );
$reset();
$wpdb->query( "TRUNCATE $runs" );
delete_option( 'gifm_automations' );
$reply = 200;
$add( 'prova@example.com' );
$due = static function () use ( $wpdb, $runs ) {
	$wpdb->query( "UPDATE $runs SET next_at = '2000-01-01 00:00:00' WHERE status = 'active'" );
	GIFM_Flow::run_due();
};
$subjects = static function () use ( $wpdb, $q_table, $c_table ): array {
	return $wpdb->get_col( "SELECT c.subject FROM $q_table q JOIN $c_table c ON c.id = q.campaign_id ORDER BY q.id" );
};
$mail = static fn( string $id, string $subject, string $body = 'testo' ) => array( 'id' => $id, 'type' => 'email', 'subject' => $subject, 'body' => $body );
$flow = array(
	$mail( 'aaaa', 'Benvenuto' ),
	array( 'id' => 'bbbb', 'type' => 'wait', 'amount' => 2, 'unit' => 'days' ),
	array( 'id' => 'cccc', 'type' => 'coupon', 'percent' => 15, 'days' => 10 ),
	$mail( 'dddd', 'Il tuo sconto', '{{coupon}}' ),
	array(
		'id'    => 'eeee',
		'type'  => 'condition',
		'test'  => 'in_list',
		'value' => 'VIP',
		'yes'   => array( $mail( 'ffff', 'Per i VIP' ) ),
		'no'    => array( array( 'id' => 'gggg', 'type' => 'list', 'do' => 'add', 'list' => 'VIP' ) ),
	),
	$mail( 'hhhh', 'Ultima' ),
);

echo "\n# Automazioni a blocchi\n";
$clean = GIFM_Flow::sanitize( array_merge( $flow, array( array( 'type' => 'boh' ), array( 'id' => 'aaaa', 'type' => 'end' ) ) ), true );
ok( 7 === count( $clean ) && 'aaaa' !== $clean[6]['id'], 'blocchi ignoti scartati, id mai doppi' );
ok( array() !== GIFM_Flow::warnings( array( $mail( 'aaaa', 'x', '{{coupon}}' ) ) ) && array() === GIFM_Flow::warnings( $flow ), 'avviso coupon mancante' );
GIFM_Automations::save( 'welcome', array( 'enabled' => true, 'steps' => GIFM_Flow::sanitize( $flow, true ) ) );
ok( GIFM_Automations::trigger( 'welcome', 'prova@example.com' ) && array( 'Benvenuto' ) === $subjects(), 'parte la prima email e si ferma all\'attesa' );
GIFM_Flow::run_due();
ok( 1 === count( $subjects() ), 'l\'attesa viene rispettata' );
$due();
ok( array( 'Benvenuto', 'Il tuo sconto', 'Ultima' ) === $subjects(), 'ramo NO, poi si prosegue dopo la condizione' );
GIFM_Queue::process();
$bodies = implode( ' ', array_map( static fn( $c ) => $c[1]['body'] ?? '', $calls ) );
preg_match_all( '/BENVENUTO-[0-9A-F]{8}/', $bodies, $found );
$coupon = new WC_Coupon( end( $found[0] ) );
ok( 15.0 === (float) $coupon->get_amount() && array( 'prova@example.com' ) === $coupon->get_email_restrictions(), 'coupon del blocco nell\'email' );
ok( 1 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . GIFM_Schema::table( 'memberships' ) . ' m JOIN ' . GIFM_Schema::table( 'lists' ) . " l ON l.id = m.list_id WHERE l.name = 'VIP'" ), 'aggiunto alla lista' );
ok( ! GIFM_Automations::trigger( 'welcome', 'prova@example.com' ) && 3 === count( $subjects() ), 'mai due volte' );

$reset();
$wpdb->query( "TRUNCATE $runs" );
$add( 'prova@example.com' );
GIFM_Subscribers::list_id( 'VIP' );
$wpdb->query( 'INSERT INTO ' . GIFM_Schema::table( 'memberships' ) . ' (list_id, subscriber_id) SELECT l.id, s.id FROM ' . GIFM_Schema::table( 'lists' ) . ' l, ' . GIFM_Schema::table( 'subscribers' ) . " s WHERE l.name = 'VIP'" );
GIFM_Automations::trigger( 'welcome', 'prova@example.com' );
$due();
ok( in_array( 'Per i VIP', $subjects(), true ), 'ramo SÌ' );

$reset();
$wpdb->query( "TRUNCATE $runs" );
$add( 'prova@example.com' );
GIFM_Automations::trigger( 'welcome', 'prova@example.com' );
GIFM_Subscribers::suppress( 'prova@example.com', 'unsubscribed' );
$due();
ok( 1 === count( $subjects() ) && 'stopped' === $wpdb->get_var( "SELECT status FROM $runs" ), 'disiscritto: il percorso si ferma' );

GIFM_Automations::save( 'abandoned_cart', array( 'enabled' => true, 'steps' => GIFM_Flow::sanitize( array( array( 'id' => 'wwww', 'type' => 'wait', 'amount' => 1, 'unit' => 'days' ), $mail( 'zzzz', 'Carrello' ) ), true ) ) );
$reset();
$wpdb->query( "TRUNCATE $runs" );
$add( 'prova@example.com' );
GIFM_Automations::trigger( 'abandoned_cart', 'prova@example.com' );
GIFM_Flow::stop( 'abandoned_cart', 'prova@example.com' );
$due();
ok( array() === $subjects(), 'ordine arrivato: niente promemoria' );

delete_option( 'gifm_automations' );
update_option( 'gifm_automations', array( 'welcome' => array( 'enabled' => true, 'value' => '10', 'body' => 'x {{coupon}}', 'subject' => 'Ciao' ) ) );
$steps = GIFM_Automations::settings( 'welcome' )['steps'];
ok( array( 'coupon', 'email' ) === array_column( $steps, 'type' ), 'impostazioni vecchie convertite in blocchi' );
delete_option( 'gifm_automations' );
