<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Controllo di consegna: record DNS del dominio mittente e identità su Amazon SES.
 * Legge soltanto: i record si aggiungono a mano nel pannello DNS.
 */
class GIFM_Dns {

	public static function domain(): string {
		return (string) substr( strrchr( GIFM_Config::from_email(), '@' ), 1 );
	}

	/** @return array{0:int,1:array} codice HTTP e risposta, solo GET */
	private static function ses_get( string $path ): array {
		$region  = GIFM_Config::get( 'GIFM_AWS_REGION' );
		$url     = "https://email.$region.amazonaws.com$path";
		$headers = GIFM_SES::sign( 'GET', $url, array(), '', GIFM_Config::get( 'GIFM_AWS_ACCESS_KEY' ), GIFM_Config::get( 'GIFM_AWS_SECRET_KEY' ), $region, 'ses', time() );
		unset( $headers['host'] );
		$response = wp_remote_get(
			$url,
			array(
				'headers' => $headers,
				'timeout' => 15,
			)
		);
		$json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return array( (int) wp_remote_retrieve_response_code( $response ), is_array( $json ) ? $json : array() );
	}

	/** @return array<int,string>|null null se il DNS non risponde */
	public static function lookup( string $name, string $type ): ?array {
		if ( ! function_exists( 'dns_get_record' ) ) {
			return null;
		}
		$types   = array(
			'TXT'   => DNS_TXT,
			'CNAME' => DNS_CNAME,
			'MX'    => DNS_MX,
		);
		$records = @dns_get_record( $name, $types[ $type ] );
		if ( false === $records ) {
			return null;
		}
		return array_map( static fn( $r ) => (string) ( $r['txt'] ?? $r['target'] ?? '' ), $records );
	}

	public static function check(): array {
		$identity = array( 0, array() );
		$account  = array( 0, array() );
		if ( GIFM_Config::ses_ready() ) {
			$identity = self::ses_get( '/v2/email/identities/' . rawurlencode( self::domain() ) );
			$account  = self::ses_get( '/v2/email/account' );
		}
		return self::evaluate( self::domain(), (string) GIFM_Config::get( 'GIFM_AWS_REGION' ), $identity, $account, array( self::class, 'lookup' ) );
	}

	/**
	 * @return array<int,array{label:string,state:string,note:string,records:array}>
	 *         state: ok | manca | ? (non verificabile); records: [tipo, nome, valore]
	 */
	public static function evaluate( string $domain, string $region, array $identity, array $account, callable $lookup ): array {
		$rows = array();
		$row  = static function ( string $label, string $state, string $note = '', array $records = array() ) use ( &$rows ) {
			$rows[] = compact( 'label', 'state', 'note', 'records' );
		};
		$find = static function ( ?array $values, string $needle ): string {
			if ( null === $values ) {
				return '?';
			}
			foreach ( $values as $value ) {
				if ( false !== stripos( $value, $needle ) ) {
					return 'ok';
				}
			}
			return 'manca';
		};

		$txt = $lookup( $domain, 'TXT' );
		$spf = array_values( array_filter( (array) $txt, static fn( $v ) => 0 === stripos( $v, 'v=spf1' ) ) );
		if ( count( $spf ) > 1 ) {
			$row( 'SPF del dominio', 'manca', 'Ci sono ' . count( $spf ) . ' record SPF: ne è ammesso uno solo, vanno uniti.' );
		} else {
			$row( 'SPF del dominio', null === $txt ? '?' : ( $spf ? 'ok' : 'manca' ), $spf ? 'Serve alla posta normale. Per SES non va modificato.' : 'Manca il record SPF della casella di posta: chiedilo al fornitore.' );
		}

		$dmarc = $find( $lookup( "_dmarc.$domain", 'TXT' ), 'v=DMARC1' );
		$row( 'DMARC', $dmarc, 'ok' === $dmarc ? 'Presente.' : 'Richiesto da Gmail e Yahoo.', 'ok' === $dmarc ? array() : array( array( 'TXT', "_dmarc.$domain", 'v=DMARC1; p=none;' ) ) );

		list( $code, $data ) = $identity;
		if ( 200 !== $code ) {
			$why = 0 === $code ? 'Configura prima SES in wp-config.php.'
				: ( 404 === $code ? "Il dominio $domain non è ancora un'identità in SES: crealo dalla console AWS."
				: ( 403 === $code ? 'La chiave AWS non ha il permesso ses:GetEmailIdentity.' : "SES ha risposto $code." ) );
			$row( 'DKIM e dominio su SES', '?', $why );
			return $rows;
		}

		$zone    = $data['DkimAttributes']['SigningHostedZone'] ?? 'dkim.amazonses.com';
		$records = array();
		$missing = 0;
		foreach ( (array) ( $data['DkimAttributes']['Tokens'] ?? array() ) as $token ) {
			$name  = "$token._domainkey.$domain";
			$value = "$token.$zone";
			if ( 'ok' !== $find( $lookup( $name, 'CNAME' ), $value ) ) {
				$records[] = array( 'CNAME', $name, $value );
				++$missing;
			}
		}
		$signed = 'SUCCESS' === ( $data['DkimAttributes']['Status'] ?? '' );
		$row( 'DKIM (firma delle email)', $signed ? 'ok' : 'manca', $signed ? 'Verificata da SES.' : ( $missing ? 'Aggiungi questi record.' : ( empty( $data['DkimAttributes']['Tokens'] ) ? 'In SES attiva Easy DKIM per il dominio.' : 'Record presenti: SES non li ha ancora verificati, può servire qualche ora.' ) ), $signed ? array() : $records );

		$from = (string) ( $data['MailFromAttributes']['MailFromDomain'] ?? '' );
		if ( '' === $from ) {
			$row( 'MAIL FROM personalizzato', 'manca', "Nella console SES imposta un MAIL FROM, per esempio posta.$domain (un sottodominio non usato)." );
		} else {
			$ok = 'SUCCESS' === ( $data['MailFromAttributes']['MailFromDomainStatus'] ?? '' );
			$row(
				'MAIL FROM (SPF di SES)',
				$ok ? 'ok' : 'manca',
				$ok ? $from : 'Aggiungi questi record al sottodominio.',
				$ok ? array() : array(
					array( 'MX (priorità 10)', $from, "feedback-smtp.$region.amazonses.com" ),
					array( 'TXT', $from, 'v=spf1 include:amazonses.com ~all' ),
				)
			);
		}

		if ( 200 === $account[0] ) {
			$live = ! empty( $account[1]['ProductionAccessEnabled'] );
			$row( 'Uscita dalla sandbox di SES', $live ? 'ok' : 'manca', $live ? 'Puoi scrivere a chiunque.' : 'Finché resti in sandbox puoi scrivere solo a indirizzi verificati: chiedi l\'accesso in produzione.' );
		}
		return $rows;
	}
}
