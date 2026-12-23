<?php
/**
 * Test su un WordPress usa e getta: WP_LOAD=/percorso/wp-load.php php tests/run.php
 * SVUOTA le tabelle gifm_*: mai su un sito vero.
 */

if ( 'cli' !== PHP_SAPI || ! getenv( 'WP_LOAD' ) ) {
	exit( "Uso: WP_LOAD=... php tests/run.php\n" );
}
define( 'GIFM_AWS_ACCESS_KEY', 'AKIDEXAMPLE' );
define( 'GIFM_AWS_SECRET_KEY', 'finta' );
define( 'GIFM_AWS_REGION', 'eu-south-1' );
define( 'GIFM_TEST_RECIPIENTS', 'prova@example.com, altra@example.com' );
define( 'GIFM_RATE_PER_SECOND', 1000 );
define( 'GIFM_SNS_TOPIC_ARN', 'arn:aws:sns:eu-south-1:1:gifm' );
define( 'GIFM_HMAC_SECRET', str_repeat( 'k', 40 ) );
require getenv( 'WP_LOAD' );
// Dominio e nome finti: il plugin li ricava dal sito.
add_filter( 'option_home', static fn() => 'https://shop.example.org' );
add_filter( 'option_blogname', static fn() => 'Sito di prova - Negozio' );
if ( ! class_exists( 'GIFM_Queue' ) ) {
	require dirname( __DIR__ ) . '/gif-mailing/gif-mailing.php';
}
global $wpdb;
if ( 'local' !== wp_get_environment_type() ) {
	exit( "Serve define('WP_ENVIRONMENT_TYPE','local') in wp-config.php.\n" );
}

$failures = 0;
function ok( $condition, string $what ): void {
	global $failures;
	if ( ! $condition ) {
		++$failures;
		echo "FALLITO: $what\n";
	} else {
		echo "ok: $what\n";
	}
}
function status_of( string $email ): string {
	return (string) GIFM_Subscribers::find( $email )?->status;
}
function queue_count( string $where = '1=1' ): int {
	global $wpdb;
	return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . GIFM_Schema::table( 'queue' ) . " WHERE $where" );
}

$calls = array();
$reply = 200;
add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) use ( &$calls, &$reply ) {
		$calls[] = array( $url, $args );
		if ( 0 === $reply ) {
			return new WP_Error( 'http', 'timeout' );
		}
		return array(
			'response' => array( 'code' => $reply ),
			'headers'  => array(),
			'body'     => 200 === $reply ? '{"MessageId":"m-' . count( $calls ) . '"}' : '{"message":"no"}',
		);
	},
	10,
	3
);

GIFM_Schema::install();
delete_option( 'gifm_automations' );
foreach ( array( 'runs', 'links', 'carts', 'nonces', 'subscribers', 'lists', 'memberships', 'campaigns', 'queue', 'events', 'suppressions' ) as $t ) {
	$wpdb->query( 'TRUNCATE ' . GIFM_Schema::table( $t ) );
}

echo "\n# Firma SigV4 (vettore ufficiale AWS get-vanilla)\n";
$h = GIFM_SES::sign( 'GET', 'https://example.amazonaws.com/', array(), '', 'AKIDEXAMPLE', 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY', 'us-east-1', 'service', gmmktime( 12, 36, 0, 8, 30, 2015 ) );
ok( str_ends_with( $h['authorization'], 'SignedHeaders=host;x-amz-date, Signature=5fa00fa31553b73ebf1942676e86291e8372ff2a2260956d9b8aae1d763fbf31' ), 'firma corretta' );

echo "\n# Importazione\n";
$csv = __DIR__ . '/fixtures/mailpoet.csv';
$r   = GIFM_Importer::import( $csv, true );
ok( 9 === $r['rows'] && ! GIFM_Subscribers::find( 'prova@example.com' ), 'anteprima non salva' );
$r = GIFM_Importer::import( $csv );
ok( '' === $r['error'] && 1 === $r['invalid'] && 1 === $r['unknown_status'], 'conteggi' );
ok( 'active' === status_of( 'altra@example.com' ), 'email in minuscolo' );
ok( 'unsubscribed' === status_of( 'via@example.com' ) && 'unsubscribed' === GIFM_Subscribers::suppression_reason( 'via@example.com' ), 'disiscritto bloccato' );
ok( 'bounced' === status_of( 'rimbalzo@example.com' ), 'rimbalzato' );
ok( 'unconfirmed' === status_of( 'strano@example.com' ), 'stato ignoto escluso' );
ok( '=cmd' === GIFM_Subscribers::find( 'altra@example.com' )->last_name, 'apostrofo antiformula rimosso' );
$bad = tempnam( sys_get_temp_dir(), 'gifm' );
file_put_contents( $bad, "Email,Nome\nx@example.com,X\n" );
ok( '' !== GIFM_Importer::import( $bad )['error'], 'senza stato globale rifiuta' );
file_put_contents( $bad, "Email;Stato Globale;Lista\nvia@example.com;subscribed;Newsletter\n" );
GIFM_Importer::import( $bad );
ok( 'unsubscribed' === status_of( 'via@example.com' ), 'la reimportazione non riattiva' );
unlink( $bad );

echo "\n# Coda\n";
$list = GIFM_Subscribers::list_id( 'Newsletter' );
$id   = GIFM_Queue::create_campaign( $list, 'Oggetto è', '<p>Ciao {{nome}}</p>' );
ok( 2 === GIFM_Queue::enqueue( $id ), 'in prova solo gli autorizzati' );
ok( 0 === GIFM_Queue::enqueue( $id ) && 2 === queue_count(), 'nessun doppione' );
$wpdb->suppress_errors( true );
ok( false === $wpdb->insert( GIFM_Schema::table( 'queue' ), array( 'campaign_id' => $id, 'subscriber_id' => 999, 'email' => 'PROVA@example.com', 'next_attempt_at' => GIFM_Subscribers::now() ) ), 'vincolo unico nel database' );
$wpdb->suppress_errors( false );

$other = mysqli_connect( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME );
mysqli_query( $other, "SELECT GET_LOCK('" . GIFM_Queue::lock_name() . "', 0)" );
ok( GIFM_Queue::process()['locked'] && 0 === count( $calls ), 'esecuzioni sovrapposte bloccate' );
mysqli_query( $other, "SELECT RELEASE_LOCK('" . GIFM_Queue::lock_name() . "')" );
mysqli_close( $other );

$r = GIFM_Queue::process();
ok( 2 === $r['sent'] && 2 === count( $calls ), 'inviate 2' );
GIFM_Queue::process();
ok( 2 === count( $calls ), 'non reinvia' );
list( $url, $args ) = $calls[0];
$body = json_decode( $args['body'], true );
ok( 'https://email.eu-south-1.amazonaws.com/v2/email/outbound-emails' === $url && str_starts_with( $args['headers']['authorization'], 'AWS4-HMAC-SHA256 ' ), 'richiesta SES firmata' );
ok( 'List-Unsubscribe=One-Click' === $body['Content']['Simple']['Headers'][1]['Value'], 'intestazioni RFC 8058' );
ok( str_contains( $body['Content']['Simple']['Body']['Html']['Data'], 'gifm_unsub=' ) && str_contains( $body['Content']['Simple']['Body']['Text']['Data'], 'Ciao ' . GIFM_Subscribers::find( $body['Destination']['ToAddresses'][0] )->first_name ), 'link di disiscrizione e testo' );
ok( 'done' === $wpdb->get_var( 'SELECT status FROM ' . GIFM_Schema::table( 'campaigns' ) . " WHERE id = $id" ), 'campagna chiusa' );

foreach ( array( array( 429, 'pending' ), array( 403, 'pending' ), array( 400, 'failed' ), array( 500, 'uncertain' ), array( 0, 'uncertain' ) ) as list( $reply, $expected ) ) {
	$c = GIFM_Queue::create_campaign( $list, "esito $reply", 'x' );
	GIFM_Queue::enqueue( $c );
	GIFM_Queue::process( 1 );
	ok( 1 === queue_count( "campaign_id = $c AND status = '$expected' AND (error <> '')" ), "risposta $reply -> $expected" );
	$wpdb->delete( GIFM_Schema::table( 'queue' ), array( 'campaign_id' => $c ) );
}
$reply = 200;
ok( 'rejected' === GIFM_SES::send( 'estraneo@example.com', 's', 'h', 't', 'https://x' )['result'], 'il client SES rifiuta i non autorizzati' );

$c = GIFM_Queue::create_campaign( $list, 'interrotta', 'x' );
GIFM_Queue::enqueue( $c );
$wpdb->query( 'UPDATE ' . GIFM_Schema::table( 'queue' ) . " SET status = 'sending', claimed_at = '2000-01-01 00:00:00' WHERE campaign_id = $c" );
$before = count( $calls );
GIFM_Queue::process();
ok( 2 === queue_count( "campaign_id = $c AND status = 'uncertain'" ) && count( $calls ) === $before, 'invio interrotto non ritentato' );

echo "\n# Disiscrizione\n";
$c = GIFM_Queue::create_campaign( $list, 'dopo', 'x' );
GIFM_Queue::enqueue( $c );
$token = GIFM_Subscribers::find( 'prova@example.com' )->token;
ok( 404 === GIFM_Unsubscribe::handle( 'POST', str_repeat( '0', 32 ) )[0], 'token sconosciuto' );
ok( 200 === GIFM_Unsubscribe::handle( 'GET', $token )[0] && 'active' === status_of( 'prova@example.com' ), 'GET non disiscrive' );
ok( 200 === GIFM_Unsubscribe::handle( 'POST', $token )[0] && 'unsubscribed' === status_of( 'prova@example.com' ), 'POST disiscrive' );
GIFM_Unsubscribe::handle( 'POST', $token );
ok( 1 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . GIFM_Schema::table( 'events' ) . " WHERE email = 'prova@example.com'" ), 'evento registrato una volta' );
ok( 1 === queue_count( "campaign_id = $c AND status = 'skipped'" ), 'tolto dalla coda' );
ok( 1 === GIFM_Queue::process()['sent'], 'riceve solo chi resta' );
GIFM_Importer::import( $csv );
ok( 'unsubscribed' === status_of( 'prova@example.com' ), 'reimportato resta disiscritto' );
$c = GIFM_Queue::create_campaign( $list, 'nuova', 'x' );
ok( 1 === GIFM_Queue::enqueue( $c ), 'non torna in coda' );

require __DIR__ . '/signup.php';
require __DIR__ . '/features.php';

echo $failures ? "\n$failures test falliti\n" : "\nTutto ok\n";
exit( $failures ? 1 : 0 );
