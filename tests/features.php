<?php
/** Incluso da run.php: rimbalzi, tracciamento, modelli, programmazione, automatismi (serve WooCommerce). */

$s_table = GIFM_Schema::table( 'subscribers' );
$q_table = GIFM_Schema::table( 'queue' );
$c_table = GIFM_Schema::table( 'campaigns' );
$reset   = static function () use ( $wpdb ) {
	foreach ( array( 'subscribers', 'lists', 'memberships', 'campaigns', 'queue', 'events', 'suppressions', 'links', 'carts', 'runs' ) as $t ) {
		$wpdb->query( 'TRUNCATE ' . GIFM_Schema::table( $t ) );
	}
};
$add = static function ( string $email, int $tracking = 0 ) use ( $wpdb, $s_table ): int {
	$wpdb->insert(
		$s_table,
		array(
			'email'      => $email,
			'first_name' => 'Ada',
			'status'     => 'active',
			'tracking'   => $tracking,
			'token'      => bin2hex( random_bytes( 16 ) ),
			'consent_at' => '2020-01-01 10:00:00',
			'created_at' => GIFM_Subscribers::now(),
			'updated_at' => GIFM_Subscribers::now(),
		)
	);
	$id = (int) $wpdb->insert_id;
	$wpdb->insert( GIFM_Schema::table( 'memberships' ), array( 'list_id' => GIFM_Subscribers::list_id( 'Newsletter' ), 'subscriber_id' => $id ) );
	return $id;
};
$last_body = static function () use ( &$calls ): array {
	$ses = array_values( array_filter( $calls, static fn( $c ) => str_contains( $c[0], 'amazonaws.com/v2' ) ) );
	return json_decode( end( $ses )[1]['body'], true )['Content']['Simple'];
};
$reset();
$reply = 200;

echo "\n# Rimbalzi e lamentele (SNS)\n";
$key  = openssl_pkey_new( array( 'private_key_bits' => 2048 ) );
$csr  = openssl_csr_new( array( 'commonName' => 'sns' ), $key );
openssl_x509_export( openssl_csr_sign( $csr, null, $key, 1 ), $pem );
add_filter( 'pre_http_request', static fn( $pre, $args, $url ) => str_ends_with( $url, '.pem' ) ? array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => $pem ) : $pre, 30, 3 );
delete_transient( 'gifm_cert_' . md5( 'https://sns.eu-south-1.amazonaws.com/c.pem' ) ); // certificato rigenerato a ogni esecuzione
$sns = static function ( array $event, array $over = array() ) use ( $key ): string {
	$m = array_merge(
		array(
			'Type'             => 'Notification',
			'MessageId'        => 'x',
			'TopicArn'         => GIFM_SNS_TOPIC_ARN,
			'Message'          => wp_json_encode( $event ),
			'Timestamp'        => gmdate( 'c' ),
			'SignatureVersion' => '2',
			'SigningCertURL'   => 'https://sns.eu-south-1.amazonaws.com/c.pem',
		),
		$over
	);
	$text = '';
	foreach ( array( 'Message', 'MessageId', 'Timestamp', 'TopicArn', 'Type' ) as $k ) {
		$text .= "$k\n{$m[$k]}\n";
	}
	openssl_sign( $text, $sig, $key, OPENSSL_ALGO_SHA256 );
	$m['Signature'] = base64_encode( $sig );
	return wp_json_encode( $m );
};
$bounce = static fn( string $email, string $type = 'Permanent' ) => array( 'notificationType' => 'Bounce', 'mail' => array( 'messageId' => 'mid' ), 'bounce' => array( 'bounceType' => $type, 'bouncedRecipients' => array( array( 'emailAddress' => $email ) ) ) );
$add( 'prova@example.com' );
ok( 403 === GIFM_SNS::handle( $sns( $bounce( 'prova@example.com' ), array( 'TopicArn' => 'arn:aws:sns:eu-south-1:2:altro' ) ) ), 'topic estraneo rifiutato' );
ok( 403 === GIFM_SNS::handle( $sns( $bounce( 'prova@example.com' ), array( 'SigningCertURL' => 'https://evil.example/c.pem' ) ) ), 'certificato estraneo rifiutato' );
ok( 403 === GIFM_SNS::handle( str_replace( 'prova@', 'altro@', $sns( $bounce( 'prova@example.com' ) ) ) ) && 'active' === status_of( 'prova@example.com' ), 'messaggio alterato rifiutato' );
ok( 200 === GIFM_SNS::handle( $sns( $bounce( 'prova@example.com', 'Transient' ) ) ) && 'active' === status_of( 'prova@example.com' ), 'rimbalzo temporaneo non blocca' );
ok( 200 === GIFM_SNS::handle( $sns( $bounce( 'prova@example.com' ) ) ) && 'bounced' === status_of( 'prova@example.com' ), 'rimbalzo permanente blocca' );
$add( 'altra@example.com' );
GIFM_SNS::handle( $sns( array( 'eventType' => 'Complaint', 'complaint' => array( 'complainedRecipients' => array( array( 'emailAddress' => 'altra@example.com' ) ) ) ) ) );
ok( 'complained' === status_of( 'altra@example.com' ), 'lamentela blocca' );

echo "\n# Tracciamento\n";
$reset();
$add( 'prova@example.com', 1 );
$add( 'altra@example.com', 0 );
$list = GIFM_Subscribers::list_id( 'Newsletter' );
$c    = GIFM_Queue::create_campaign( $list, 'Ciao {{nome}}', '<p><a href="https://example.org/a?x=1&amp;y=2">link</a></p>' );
GIFM_Queue::enqueue( $c );
GIFM_Queue::process();
$tracked = $wpdb->get_row( "SELECT * FROM $q_table WHERE email = 'prova@example.com'" );
$plain   = $wpdb->get_row( "SELECT * FROM $q_table WHERE email = 'altra@example.com'" );
ok( 32 === strlen( (string) $tracked->track ) && null === $plain->track, 'traccia solo chi acconsente' );
$link = (int) $wpdb->get_var( 'SELECT id FROM ' . GIFM_Schema::table( 'links' ) );
ok( 'https://example.org/a?x=1&y=2' === GIFM_Tracking::hit( $tracked->track, $link ), 'clic va al link salvato' );
ok( null !== $wpdb->get_var( "SELECT clicked_at FROM $q_table WHERE id = $tracked->id" ), 'clic registrato' );
ok( null === GIFM_Tracking::hit( $tracked->track, 9999 ) && null === GIFM_Tracking::hit( str_repeat( '0', 32 ), $link ), 'niente reindirizzamenti arbitrari' );
$token = GIFM_Subscribers::find( 'prova@example.com' )->token;
GIFM_Unsubscribe::handle( 'POST', $token, true );
ok( 'active' === status_of( 'prova@example.com' ) && '0' === (string) GIFM_Subscribers::find( 'prova@example.com' )->tracking, 'revoca del tracciamento senza disiscrizione' );

echo "\n# Modelli e programmazione\n";
delete_transient( 'gifm_posts_2' );
add_filter(
	'pre_http_request',
	static fn( $pre, $args, $url ) => str_contains( $url, '/wp/v2/posts' ) ? array(
		'response' => array( 'code' => 200 ),
		'headers'  => array(),
		'body'     => wp_json_encode( array( array( 'link' => 'https://example.org/a/', 'title' => array( 'rendered' => 'Atget &amp; Parigi' ), 'excerpt' => array( 'rendered' => '<p>Riassunto</p>' ), 'date_gmt' => gmdate( 'Y-m-d\TH:i:s' ) ) ) ),
	) : $pre,
	40,
	3
);
$c = GIFM_Queue::create_campaign( $list, 'Modello', 'Intro', 'newsletter', 2 );
$wpdb->update( $c_table, array( 'status' => 'scheduled', 'scheduled_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ) ), array( 'id' => $c ) );
GIFM_Automations::run();
ok( 0 === queue_count( "campaign_id = $c" ), 'non parte prima dell\'ora' );
$wpdb->update( $c_table, array( 'scheduled_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'id' => $c ) );
GIFM_Automations::run();
GIFM_Queue::process();
ok( 2 === queue_count( "campaign_id = $c AND status = 'sent'" ), 'programmata inviata' );
ok( str_contains( $last_body()['Body']['Html']['Data'], 'Atget &amp; Parigi' ) && str_contains( $last_body()['Body']['Text']['Data'], 'Intro' ), 'modello con ultimi articoli' );

echo "\n# Shortcode articoli\n";
$out = GIFM_Templates::render( 'semplice', "Prima\n\n[ultimi_articoli numero=\"2\" stile=\"lista\"]\n\nDopo" );
ok( str_contains( $out, '<ul' ) && str_contains( $out, 'Atget &amp; Parigi' ) && ! str_contains( $out, 'Riassunto' ) && ! str_contains( $out, '[ultimi' ), 'lista semplice' );
ok( str_contains( GIFM_Templates::render( '', '[ultimi_articoli numero=2 stile=miniature]' ), 'role="presentation"' ), 'miniature, anche in HTML personalizzato' );
$out = GIFM_Templates::render( 'newsletter', '[ultimi_articoli numero="2"]', GIFM_Templates::latest_posts( 2 ) );
ok( 1 === substr_count( $out, '<h2' ), 'niente doppio elenco' );
$c = GIFM_Queue::create_campaign( GIFM_Subscribers::list_id( 'Newsletter' ), 'cat', '[ultimi_articoli categoria="non-esiste"]', 'semplice' );
ok( 0 === GIFM_Queue::enqueue( $c ) && 0 === queue_count( "campaign_id = $c" ), 'categoria errata: non parte' );

echo "\n# Griglia\n";
$out = GIFM_Templates::posts_html( array_fill( 0, 3, GIFM_Templates::latest_posts( 2 )[0] ), 'griglia' );
ok( 3 === substr_count( $out, '<h2' ) && 2 === substr_count( $out, 'text-align:center;font-size:0' ), 'due per riga' );
ob_start();
imagepng( imagecreatetruecolor( 800, 800 ) );
$png = ob_get_clean();
add_filter( 'pre_http_request', static fn( $pre, $args, $url ) => str_ends_with( $url, '/quadrata.png' ) ? array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => $png ) : $pre, 50, 3 );
$card = GIFM_Templates::card_image( 'https://www.example.org/quadrata.png' );
$size = getimagesize( str_replace( wp_upload_dir()['baseurl'], wp_upload_dir()['basedir'], $card ) );
ok( str_ends_with( $card, '.jpg' ) && 504 === $size[0] && 336 === $size[1], 'ritaglio 3:2 in JPEG' );
ok( 'https://evil.example/a.png' === GIFM_Templates::card_image( 'https://evil.example/a.png' ), 'non scarica da altri siti' );

echo "\n# Libri\n";
if ( ! term_exists( 'libri-di-fotografia', 'product_cat' ) ) {
	wp_insert_term( 'Libri di Fotografia', 'product_cat', array( 'slug' => 'libri-di-fotografia' ) );
}
$cat = get_term_by( 'slug', 'libri-di-fotografia', 'product_cat' )->term_id;
foreach ( wc_get_products( array( 'category' => array( 'libri-di-fotografia' ), 'limit' => -1 ) ) as $old ) {
	$old->delete( true );
}
$make = static function ( string $class, string $name ) use ( $cat ): int {
	$p = new $class();
	$p->set_name( $name );
	$p->set_regular_price( '7' );
	$p->set_short_description( 'Descrizione breve' );
	$p->set_category_ids( array( $cat ) );
	return $p->save();
};
$own   = array( $make( 'WC_Product_Simple', 'Mio uno' ), $make( 'WC_Product_Simple', 'Mio due' ) );
$other = $make( 'WC_Product_External', 'Libro Amazon' );
$out   = GIFM_Templates::render( 'semplice', "[libri id=\"{$own[1]},{$own[0]}\"]" );
ok( strpos( $out, 'Mio due' ) < strpos( $out, 'Mio uno' ) && str_contains( $out, '7' ) && str_contains( $out, 'Scopri' ), 'libri scelti, nel tuo ordine, col prezzo' );
$out = GIFM_Templates::render( 'semplice', '[libri numero="10" stile="lista"]' );
ok( str_contains( $out, 'Mio uno' ) && str_contains( $out, 'Mio due' ) && ! str_contains( $out, 'Amazon' ), 'a caso: solo i tuoi' );
$out = GIFM_Templates::render( 'semplice', '[libri numero="10" stile="lista" esterni="si"]' );
ok( str_contains( $out, 'Libro Amazon' ) && 2 === substr_count( $out, '&euro;' ) + substr_count( $out, '€' ), 'esterni su richiesta, senza prezzo' );
$frozen = GIFM_Templates::freeze_books( '[libri numero="1" stile="miniature"]' );
ok( 1 === preg_match( '/^\[libri id="\d+" numero="1" stile="miniature"\]$/', $frozen ) && GIFM_Templates::freeze_books( $frozen ) === $frozen, 'scelta casuale fissata nella bozza' );
$c = GIFM_Queue::create_campaign( GIFM_Subscribers::list_id( 'Newsletter' ), 'libri', '[libri id="999999"]', 'semplice' );
ok( 0 === GIFM_Queue::enqueue( $c ), 'id sbagliato: non parte' );

echo "\n# Modelli personalizzati\n";
update_option( 'gifm_shell_semplice', '<div class="mia">TESTATA [libri numero="1" stile="lista"] {{contenuto}} {{nome}}</div>' );
$out = GIFM_Templates::render( 'semplice', '<strong>ciao</strong> [libri&nbsp;numero="1"&nbsp;stile="lista"] <img class="aligncenter" src="x.jpg">' );
ok( str_contains( $out, 'TESTATA' ) && str_contains( $out, '<strong>ciao</strong>' ) && 2 === substr_count( $out, '<ul' ) && ! str_contains( $out, '[libri' ), 'modello modificato, shortcode nel testo e nel modello' );
ok( str_contains( $out, 'margin:0 auto" class="aligncenter"' ), 'allineamento immagini' );
delete_option( 'gifm_shell_semplice' );
ok( str_contains( GIFM_Templates::render( 'semplice', 'x' ), 'Sito di prova' ), 'ripristino originale' );

require __DIR__ . '/woo-fixes.php';

require __DIR__ . '/settings.php';

require __DIR__ . '/scheduled.php';

require __DIR__ . '/health.php';

require __DIR__ . '/duplicate.php';

echo "\n# Senza liste\n";
$reset();
ok( str_starts_with( GIFM_Subscribers::add_manual( 'prova@example.com', 'Ada' ), 'Aggiunto' ) && str_starts_with( GIFM_Subscribers::add_manual( 'estraneo@example.com', '' ), 'Aggiunto' ), 'aggiunta a mano' );
$c = GIFM_Queue::create_campaign( 0, 'a tutti', 'ciao', 'semplice' );
ok( 1 === GIFM_Queue::recipients( 0 ) && 1 === GIFM_Queue::enqueue( $c ), 'campagna a tutti senza liste, in prova solo autorizzati' );
GIFM_Subscribers::suppress( 'estraneo@example.com', 'unsubscribed' );
GIFM_Subscribers::erase( 'estraneo@example.com' );
ok( ! str_starts_with( GIFM_Subscribers::add_manual( 'estraneo@example.com', '' ), 'Aggiunto' ), 'un disiscritto non si riaggiunge a mano' );
$reset();
$add( 'prova@example.com' );

echo "\n# Automatismi\n";
$reset();
$add( 'prova@example.com' );
ok( ! GIFM_Automations::trigger( 'welcome', 'prova@example.com' ), 'spenti di default' );
ok( class_exists( 'WooCommerce' ), 'WooCommerce attivo' );
GIFM_Automations::save( 'welcome', array( 'enabled' => true, 'value' => '10' ) );
ok( GIFM_Automations::trigger( 'welcome', 'prova@example.com' ) && ! GIFM_Automations::trigger( 'welcome', 'prova@example.com' ), 'benvenuto una volta sola' );
GIFM_Queue::process();
preg_match( '/BENVENUTO-[0-9A-F]{8}/', $last_body()['Body']['Html']['Data'], $m );
$coupon = new WC_Coupon( $m[0] ?? 'nessuno' );
ok( $coupon->get_id() && 1 === $coupon->get_usage_limit() && array( 'prova@example.com' ) === $coupon->get_email_restrictions(), 'coupon nuovo, personale, monouso' );

GIFM_Automations::save( 'abandoned_cart', array( 'enabled' => true ) );
GIFM_Woo::save_cart( 'prova@example.com', array( 'Ebook <b>Atget</b>' ) );
GIFM_Woo::save_cart( 'estraneo@example.com', array( 'x' ) );
ok( 1 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . GIFM_Schema::table( 'carts' ) ), 'carrello solo per iscritti' );
GIFM_Automations::run();
ok( 0 === queue_count( "status = 'pending'" ), 'aspetta il ritardo' );
$wpdb->query( 'UPDATE ' . GIFM_Schema::table( 'carts' ) . " SET updated_at = '2000-01-01 00:00:00'" );
GIFM_Automations::run();
GIFM_Queue::process();
ok( str_contains( $last_body()['Body']['Html']['Data'], 'Ebook &lt;b&gt;Atget' ), 'promemoria carrello' );

GIFM_Automations::save( 'first_purchase', array( 'enabled' => true ) );
GIFM_Automations::save( 'loyal', array( 'enabled' => true, 'value' => '2' ) );
$term    = wp_insert_term( 'Monografie ' . wp_rand(), 'product_cat' );
$slug    = get_term( $term['term_id'] )->slug;
$product = new WC_Product_Simple();
$product->set_name( 'Ebook' );
$product->set_regular_price( '5' );
$product->set_category_ids( array( $term['term_id'] ) );
$product->save();
GIFM_Automations::save( 'category', array( 'enabled' => true, 'value' => $slug ) );
$buyer = 'prova@example.com';
foreach ( wc_get_orders( array( 'billing_email' => $buyer, 'limit' => -1 ) ) as $old ) {
	$old->delete( true );
}
$buy = static function () use ( $product, $buyer ) {
	$order = wc_create_order();
	$order->add_product( $product );
	$order->set_billing_email( $buyer );
	$order->save();
	$order->update_status( 'completed' );
};
$wpdb->query( 'TRUNCATE ' . GIFM_Schema::table( 'runs' ) );
$has = static fn( string $key ): int => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . GIFM_Schema::table( 'runs' ) . " WHERE automation = '$key'" );
$buy();
ok( 1 === $has( 'first_purchase' ) && 1 === $has( 'category' ) && 0 === $has( 'loyal' ), 'primo acquisto e categoria' );
$buy();
ok( 1 === $has( 'first_purchase' ) && 1 === $has( 'loyal' ), 'cliente fedele' );
GIFM_Automations::save( 'first_purchase', array( 'enabled' => false ) );
$wpdb->query( 'UPDATE ' . GIFM_Schema::table( 'runs' ) . " SET next_at = '2000-01-01 00:00:00' WHERE automation = 'first_purchase'" );
GIFM_Flow::run_due();
ok( 'stopped' === $wpdb->get_var( 'SELECT status FROM ' . GIFM_Schema::table( 'runs' ) . " WHERE automation = 'first_purchase'" ), 'automatismo spento: non invia' );

GIFM_Automations::save( 'anniversary', array( 'enabled' => true ) );
GIFM_Automations::save( 'lapsed', array( 'enabled' => true ) );
$rome = new DateTime( 'now', new DateTimeZone( 'Europe/Rome' ) );
$wpdb->update( $s_table, array( 'consent_at' => '2020-' . $rome->format( 'm-d' ) . ' 10:00:00', 'last_order_at' => '2000-01-01 00:00:00' ), array( 'email' => $buyer ) );
delete_option( 'gifm_daily' );
GIFM_Automations::run();
$after9 = (int) $rome->format( 'G' ) >= 9;
ok( ( $after9 ? 1 : 0 ) === $has( 'anniversary' ) && ( $after9 ? 1 : 0 ) === $has( 'lapsed' ), 'anniversario e non compra da tempo (dalle 9)' );

GIFM_Automations::save( 'digest', array( 'enabled' => true, 'value' => $rome->format( 'N' ) . ' 0' ) );
delete_option( 'gifm_digest_last' );
delete_transient( 'gifm_posts_5' );
GIFM_Automations::run();
GIFM_Automations::run();
ok( 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM $c_table WHERE auto_key LIKE 'digest:%'" ), 'notifica articoli: una a settimana' );

GIFM_Automations::save( 'reactivation', array( 'enabled' => true ) );
$reset();
$add( 'prova@example.com', 1 );
$add( 'altra@example.com', 0 );
foreach ( array( 'prova@example.com', 'altra@example.com' ) as $who ) {
	for ( $i = 1; $i <= 4; $i++ ) {
		$wpdb->insert( $q_table, array( 'campaign_id' => 900 + $i, 'subscriber_id' => 1, 'email' => $who, 'status' => 'sent', 'sent_at' => GIFM_Subscribers::now(), 'next_attempt_at' => GIFM_Subscribers::now() ) );
	}
}
( new ReflectionMethod( 'GIFM_Automations', 'reactivation' ) )->invoke( null );
ok( 1 === $has( 'reactivation' ), 'riattivazione solo per chi è tracciato' );
$wpdb->query( "UPDATE $q_table SET status = 'sent', sent_at = '" . gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS ) . "'" );
( new ReflectionMethod( 'GIFM_Automations', 'reactivation' ) )->invoke( null );
ok( 'inactive' === status_of( 'prova@example.com' ) && 'active' === status_of( 'altra@example.com' ), 'senza reazione diventa inattivo' );

echo "\n# Nome mancante\n";
ok( str_contains( GIFM_Queue::render( '<p>Ciao {{nome}},</p>', '', 'https://x' )[0], '<p>Ciao,</p>' ), 'nessun «Ciao ,»' );

require __DIR__ . '/flow.php';

echo "\n# Cancellazione dati\n";
GIFM_Subscribers::suppress( 'altra@example.com', 'unsubscribed' );
GIFM_Subscribers::erase( 'altra@example.com' );
ok( ! GIFM_Subscribers::find( 'altra@example.com' ) && 'unsubscribed' === GIFM_Subscribers::suppression_reason( 'altra@example.com' ), 'dati cancellati, blocco conservato' );
