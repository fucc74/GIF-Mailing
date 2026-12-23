<?php
/** Incluso da features.php: duplica e modifica. */

echo "\n# Duplica e modifica\n";
$reset();
$add( 'prova@example.com' );
$get    = static fn( int $id ) => $wpdb->get_row( "SELECT * FROM $c_table WHERE id = $id" );
$source = GIFM_Queue::create_campaign( 7, 'Originale', 'Testo {{nome}}', 'newsletter', 4 );
$wpdb->update( $c_table, array( 'status' => 'done', 'final_html' => 'CONGELATO', 'scheduled_at' => '2026-01-01 10:00:00' ), array( 'id' => $source ) );
$wpdb->insert( $q_table, array( 'campaign_id' => $source, 'subscriber_id' => 1, 'email' => 'prova@example.com', 'status' => 'sent', 'next_attempt_at' => GIFM_Subscribers::now() ) );
$copy = $get( GIFM_Queue::duplicate( $source ) );
ok( 'draft' === $copy->status && 'Originale' === $copy->subject && 'Testo {{nome}}' === $copy->html && 'newsletter' === $copy->template && 4 === (int) $copy->posts_count && 7 === (int) $copy->list_id, 'copia del contenuto, in bozza' );
ok( '' === (string) $copy->final_html && null === $copy->scheduled_at && 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM $q_table WHERE campaign_id = $copy->id" ), 'senza versione congelata, data né coda' );
$wpdb->update( $c_table, array( 'auto_key' => 'digest:2026-52' ), array( 'id' => $source ) );
ok( 0 === GIFM_Queue::duplicate( $source ), 'le automatiche non si duplicano' );

$planned = GIFM_Queue::create_campaign( 0, 'Programmata', 'ciao', 'semplice' );
$when    = gmdate( 'Y-m-d H:i:s', time() + 3600 );
$wpdb->update( $c_table, array( 'status' => 'scheduled', 'scheduled_at' => $when ), array( 'id' => $planned ) );
ok( GIFM_Queue::reopen( $planned ) && 'draft' === $get( $planned )->status && $when === $get( $planned )->scheduled_at, 'modifica: torna in bozza, data conservata' );
$wpdb->update( $c_table, array( 'scheduled_at' => '2020-01-01 00:00:00' ), array( 'id' => $planned ) );
GIFM_Automations::run();
ok( 'draft' === $get( $planned )->status && 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM $q_table WHERE campaign_id = $planned" ), 'in bozza non parte finché non la riprogrammi' );
$wpdb->update( $c_table, array( 'status' => 'queued' ), array( 'id' => $planned ) );
ok( ! GIFM_Queue::reopen( $planned ) && 'queued' === $get( $planned )->status, 'se è già in coda non si riapre' );
$reset();
$add( 'prova@example.com' );
