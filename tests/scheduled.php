<?php
/** Incluso da features.php: campagne programmate in ritardo. */

echo "\n# Campagne scadute\n";
$reset();
delete_option( 'gifm_expired' );
delete_option( 'gifm_daily' );
$add( 'prova@example.com' );
$plan = static function ( string $subject, int $ago ) use ( $wpdb, $c_table ): int {
	$id = GIFM_Queue::create_campaign( 0, $subject, 'ciao', 'semplice' );
	$wpdb->update( $c_table, array( 'status' => 'scheduled', 'scheduled_at' => gmdate( 'Y-m-d H:i:s', time() - $ago ) ), array( 'id' => $id ) );
	return $id;
};
$status = static fn( int $id ) => $wpdb->get_var( "SELECT status FROM $c_table WHERE id = $id" );
$queued = static fn( int $id ) => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $q_table WHERE campaign_id = $id" );

$recent = $plan( 'In orario', 23 * HOUR_IN_SECONDS );
$old    = $plan( 'Vecchia <b>', 25 * HOUR_IN_SECONDS );
// Primo giro in assoluto del cron: nessuno stato salvato.
GIFM_Automations::run();
ok( 'queued' === $status( $recent ) && 1 === $queued( $recent ), '23 ore di ritardo: parte' );
ok( 'draft' === $status( $old ) && 0 === $queued( $old ), '25 ore di ritardo: torna in bozza, niente coda' );
$list = GIFM_Automations::expired();
ok( 1 === count( $list ) && $old === (int) $list[0]->id && '' !== $list[0]->scheduled_at, 'segnata per l\'avviso con la data prevista' );
GIFM_Automations::run();
ok( 'draft' === $status( $old ) && 0 === $queued( $old ), 'al giro dopo non riparte' );

$user = get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0];
wp_set_current_user( $user->ID );
ob_start();
GIFM_Admin::expired_notice();
$html = ob_get_clean();
ok( str_contains( $html, 'Vecchia &lt;b&gt;' ) && preg_match( '#\d{2}/\d{2}/\d{4} alle \d{2}:\d{2}#', $html ), 'avviso con oggetto (con escape) e data' );
wp_set_current_user( 0 );
ob_start();
GIFM_Admin::expired_notice();
ok( '' === ob_get_clean(), 'chi non è amministratore non lo vede' );

$wpdb->update( $c_table, array( 'status' => 'scheduled', 'scheduled_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ) ), array( 'id' => $old ) );
ok( array() === GIFM_Automations::expired() && array() === get_option( 'gifm_expired' ), 'riprogrammata: l\'avviso sparisce' );
$old2 = $plan( 'Altra', 3 * DAY_IN_SECONDS );
GIFM_Automations::run();
GIFM_Automations::dismiss_expired( $old2 );
ok( array() === GIFM_Automations::expired(), 'avviso nascosto' );
delete_option( 'gifm_expired' );
$reset();
$add( 'prova@example.com' );
