<?php
/** Incluso da features.php: impostazioni e controllo di consegna. */

echo "\n# Impostazioni e consegna\n";
delete_option( 'gifm_settings' );
ok( 'newsletter@example.org' === GIFM_Config::from_email() && GIFM_Config::from_name() === GIFM_Config::from_name_auto(), 'mittente predefinito' );
update_option( 'gifm_settings', array( 'from_name' => 'Redazione', 'from_name_auto' => 'Il Negozio', 'reply_to' => 'newsletter@example.org' ) );
$reset();
$add( 'prova@example.com' );
$c = GIFM_Queue::create_campaign( 0, 'mittente', 'ciao', 'semplice' );
GIFM_Queue::enqueue( $c );
$calls = array();
GIFM_Queue::process();
$sent = json_decode( $calls[0][1]['body'] ?? '', true );
ok( str_starts_with( $sent['FromEmailAddress'] ?? '', '"Redazione"' ) && array( 'newsletter@example.org' ) === ( $sent['ReplyToAddresses'] ?? null ), 'nome e risposte dalle impostazioni' );
delete_option( 'gifm_settings' );

$dns    = array(
	'example.org TXT'        => array( 'v=spf1 include:spf.titan.email ~all' ),
	'_dmarc.example.org TXT' => array(),
);
$lookup = static function ( $name, $type ) use ( &$dns ) {
	return $dns[ "$name $type" ] ?? array();
};
$states = static fn( array $rows ) => array_column( $rows, 'state', 'label' );
$rows   = GIFM_Dns::evaluate( 'example.org', 'eu-south-1', array( 0, array() ), array( 0, array() ), $lookup );
ok( 'ok' === $states( $rows )['SPF del dominio'] && 'manca' === $states( $rows )['DMARC'] && '?' === $states( $rows )['DKIM e dominio su SES'], 'senza SES: SPF e DMARC si controllano lo stesso' );
$identity = array( 200, array( 'DkimAttributes' => array( 'Status' => 'PENDING', 'Tokens' => array( 'abc', 'def' ) ), 'MailFromAttributes' => array( 'MailFromDomain' => 'posta.example.org', 'MailFromDomainStatus' => 'PENDING' ) ) );
$dns['abc._domainkey.example.org CNAME'] = array( 'abc.dkim.amazonses.com' );
$rows = GIFM_Dns::evaluate( 'example.org', 'eu-south-1', $identity, array( 200, array( 'ProductionAccessEnabled' => false ) ), $lookup );
$dkim = $rows[2];
ok( 'manca' === $dkim['state'] && array( array( 'CNAME', 'def._domainkey.example.org', 'def.dkim.amazonses.com' ) ) === $dkim['records'], 'mostra solo i record DKIM mancanti' );
ok( 'feedback-smtp.eu-south-1.amazonses.com' === $rows[3]['records'][0][2] && 'manca' === $rows[4]['state'], 'MAIL FROM e sandbox' );
$dns['example.org TXT'][] = 'v=spf1 include:amazonses.com ~all';
ok( 'manca' === $states( GIFM_Dns::evaluate( 'example.org', 'eu-south-1', array( 404, array() ), array( 0, array() ), $lookup ) )['SPF del dominio'], 'due SPF: errore' );
$reset();
$add( 'prova@example.com' );
