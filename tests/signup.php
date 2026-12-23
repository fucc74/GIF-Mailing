<?php
/** Incluso da run.php: firma delle richieste, doppio opt-in, ponte. */

require_once dirname( __DIR__ ) . '/gif-mailing-ponte/gif-mailing-ponte.php';
GIFM_Ponte::activate();
$wpdb->query( 'TRUNCATE ' . GIFM_Ponte::table() );
$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->options WHERE option_name LIKE %s", '%gifm_ip_%' ) );
wp_cache_flush();

function signed( string $body, int $time, string $nonce, ?string $signature = null ): WP_REST_Request {
	$request = new WP_REST_Request( 'POST', '/gif-mailing/v1/subscribe' );
	$request->set_header( 'content-type', 'application/json' );
	$request->set_header( 'x-gifm-timestamp', (string) $time );
	$request->set_header( 'x-gifm-nonce', $nonce );
	$request->set_header( 'x-gifm-signature', $signature ?? hash_hmac( 'sha256', "v1\n$time\n$nonce\n$body", GIFM_HMAC_SECRET ) );
	$request->set_body( $body );
	return $request;
}

// Il ponte parla col motore attraverso il vero instradamento REST, senza rete.
$engine_down = false;
add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) use ( &$engine_down ) {
		if ( false === strpos( $url, '/gif-mailing/v1/' ) ) {
			return $pre;
		}
		if ( $engine_down ) {
			return new WP_Error( 'http', 'giù' );
		}
		$request = new WP_REST_Request( 'POST', '/gif-mailing/v1/subscribe' );
		foreach ( $args['headers'] as $name => $value ) {
			$request->set_header( $name, $value );
		}
		$request->set_body( $args['body'] );
		return array(
			'response' => array( 'code' => rest_do_request( $request )->get_status() ),
			'headers'  => array(),
			'body'     => '',
		);
	},
	20,
	3
);
// Il filtro di run.php risponde per SES; per il motore vince quello qui sopra.
$mails = function () use ( &$calls ): int {
	return count( array_filter( $calls, static fn( $c ) => str_contains( $c[0], 'amazonaws' ) ) );
};
rest_get_server();

echo "\n# Firma delle richieste\n";
$body  = '{"x":1}';
$nonce = str_repeat( 'a', 32 );
ok( 400 === rest_do_request( signed( $body, time(), $nonce ) )->get_status(), 'firma valida accettata (dati incompleti: 400)' );
ok( 401 === rest_do_request( signed( $body, time(), $nonce ) )->get_status(), 'ripetizione rifiutata' );
ok( 401 === rest_do_request( signed( $body, time() - 3600, str_repeat( 'b', 32 ) ) )->get_status(), 'scaduta rifiutata' );
ok( 401 === rest_do_request( signed( $body, time(), str_repeat( 'c', 32 ), str_repeat( '0', 64 ) ) )->get_status(), 'firma errata rifiutata' );
$tampered = signed( $body, time(), str_repeat( 'd', 32 ) );
$tampered->set_body( '{"x":2}' );
ok( 401 === rest_do_request( $tampered )->get_status(), 'corpo alterato rifiutato' );

echo "\n# Doppio opt-in\n";
$form = array(
	'gif_email'   => 'altra@example.com',
	'gif_name'    => 'Bo',
	'gif_consent' => '1',
	'gif_page'    => home_url( '/iscriviti/' ),
);
// Riparte da indirizzo nuovo.
$wpdb->delete( GIFM_Schema::table( 'subscribers' ), array( 'email' => 'altra@example.com' ) );
$wpdb->query( 'DELETE FROM ' . GIFM_Schema::table( 'events' ) . " WHERE email = 'altra@example.com'" );
$before = $mails();
$reply  = 200;
ok( 'ok' === GIFM_Ponte::accept( $form, '203.0.113.1' ) && 'unconfirmed' === status_of( 'altra@example.com' ), 'iscritto in attesa' );
ok( $mails() === $before + 1, 'una email di conferma' );
$last = json_decode( end( $calls )[1]['body'], true );
ok( ! isset( $last['Content']['Simple']['Headers'] ), 'conferma senza List-Unsubscribe' );
$sub = GIFM_Subscribers::find( 'altra@example.com' );
ok( '' !== $sub->consent_text && str_contains( $sub->consent_source, '/iscriviti/' ) && '203.0.113.1' === $sub->consent_ip, 'consenso salvato' );
ok( 200 === GIFM_Signup::handle( 'GET', $sub->confirm_token )[0] && 'unconfirmed' === status_of( 'altra@example.com' ), 'GET non conferma' );
ok( 200 === GIFM_Signup::handle( 'POST', $sub->confirm_token )[0] && 'active' === status_of( 'altra@example.com' ), 'POST conferma' );
ok( 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . GIFM_Schema::table( 'memberships' ) . ' WHERE subscriber_id = %d', $sub->id ) ), 'aggiunto alla lista' );
GIFM_Ponte::accept( $form, '203.0.113.1' );
ok( $mails() === $before + 1, 'già attivo: nessuna email' );
GIFM_Ponte::accept( array( 'gif_email' => 'via@example.com' ) + $form, '203.0.113.1' );
ok( $mails() === $before + 1 && 'unsubscribed' === status_of( 'via@example.com' ), 'disiscritto non autorizzato: nessuna email in prova' );
GIFM_Ponte::accept( array( 'gif_email' => 'estraneo@example.com' ) + $form, '203.0.113.1' );
ok( $mails() === $before + 1, 'modalità di prova: estraneo non riceve' );
ok( 'errore' === GIFM_Ponte::accept( array( 'gif_consent' => '' ) + $form, '203.0.113.2' ), 'senza consenso rifiutato' );
GIFM_Ponte::accept( $form, '203.0.113.1' );
ok( 'errore' === GIFM_Ponte::accept( $form, '203.0.113.1' ), 'limite per IP' );
$sub = GIFM_Subscribers::find( 'estraneo@example.com' );
$wpdb->update( GIFM_Schema::table( 'subscribers' ), array( 'confirm_expires_at' => '2000-01-01 00:00:00' ), array( 'id' => $sub->id ) );
ok( 410 === GIFM_Signup::handle( 'POST', $sub->confirm_token )[0], 'link scaduto' );

echo "\n# Reiscrizione\n";
$wpdb->query( 'DELETE FROM ' . GIFM_Schema::table( 'events' ) . " WHERE email = 'altra@example.com'" );
$wpdb->delete( GIFM_Schema::table( 'suppressions' ), array( 'email' => 'altra@example.com' ) );
$token_of = static fn() => (string) GIFM_Subscribers::find( 'altra@example.com' )->confirm_token;
$old      = $token_of();
GIFM_Subscribers::suppress( 'altra@example.com', 'unsubscribed' );
ok( 404 === GIFM_Signup::handle( 'POST', $old )[0], 'il vecchio link non riattiva' );
$before = $mails();
$again  = static fn() => GIFM_Signup::subscribe( array( 'email' => 'altra@example.com', 'consent_text' => 'sì', 'request_id' => bin2hex( random_bytes( 16 ) ) ) );
$again();
ok( $mails() === $before + 1 && 'unsubscribed' === status_of( 'altra@example.com' ), 'riceve la conferma, resta disiscritto' );
ok( 200 === GIFM_Signup::handle( 'POST', $token_of() )[0] && 'active' === status_of( 'altra@example.com' ) && null === GIFM_Subscribers::suppression_reason( 'altra@example.com' ), 'confermando torna attivo' );
GIFM_Subscribers::suppress( 'altra@example.com', 'unsubscribed' );
GIFM_Subscribers::suppress( 'altra@example.com', 'complained' );
$again();
ok( $mails() === $before + 1 && 'complained' === status_of( 'altra@example.com' ), 'lo spam dopo la disiscrizione blocca per sempre' );

echo "\n# Ponte: negozio giù\n";
$wpdb->delete( GIFM_Schema::table( 'subscribers' ), array( 'email' => 'altra@example.com' ) );
$wpdb->delete( GIFM_Schema::table( 'suppressions' ), array( 'email' => 'altra@example.com' ) );
$wpdb->query( 'DELETE FROM ' . GIFM_Schema::table( 'events' ) . " WHERE email = 'altra@example.com'" );
$pending = static function () use ( $wpdb ): int {
	return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . GIFM_Ponte::table() );
};
$engine_down = true;
$before      = $mails();
ok( 'ok' === GIFM_Ponte::accept( $form, '203.0.113.3' ) && 1 === $pending(), 'finisce in coda locale' );
$engine_down = false;
GIFM_Ponte::retry();
ok( 1 === $pending(), 'aspetta il suo turno' );
$wpdb->query( 'UPDATE ' . GIFM_Ponte::table() . ' SET next_attempt_at = 0' );
$payload = json_decode( $wpdb->get_var( 'SELECT payload FROM ' . GIFM_Ponte::table() ), true );
GIFM_Ponte::retry();
ok( 0 === $pending() && $mails() === $before + 1, 'consegnata e cancellata' );
GIFM_Ponte::deliver( $payload );
ok( $mails() === $before + 1, 'stessa richiesta ripetuta: nessuna seconda email' );
$reply = 403;
$wpdb->query( 'DELETE FROM ' . GIFM_Schema::table( 'events' ) . " WHERE email = 'altra@example.com'" );
ok( 'retry' === GIFM_Ponte::deliver( $payload ), 'SES non disponibile: il ponte riproverà' );
$reply = 200;
