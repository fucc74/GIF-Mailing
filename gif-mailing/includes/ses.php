<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Amazon SES API v2 con firma SigV4, senza SDK. */
class GIFM_SES {

	/**
	 * @return array<string,string> intestazioni da inviare, compresa Authorization
	 */
	public static function sign( string $method, string $url, array $headers, string $body, string $key, string $secret, string $region, string $service, int $time ): array {
		$parts    = wp_parse_url( $url );
		$amz_date = gmdate( 'Ymd\THis\Z', $time );
		$date     = substr( $amz_date, 0, 8 );

		$headers['host']       = $parts['host'];
		$headers['x-amz-date'] = $amz_date;
		$headers               = array_change_key_case( $headers );
		ksort( $headers );
		$canonical = '';
		foreach ( $headers as $name => $value ) {
			$canonical .= $name . ':' . trim( $value ) . "\n";
		}
		$signed  = implode( ';', array_keys( $headers ) );
		$request = implode( "\n", array( $method, $parts['path'] ?? '/', $parts['query'] ?? '', $canonical, $signed, hash( 'sha256', $body ) ) );
		$scope   = "$date/$region/$service/aws4_request";
		$to_sign = implode( "\n", array( 'AWS4-HMAC-SHA256', $amz_date, $scope, hash( 'sha256', $request ) ) );

		$signing = 'AWS4' . $secret;
		foreach ( array( $date, $region, $service, 'aws4_request' ) as $step ) {
			$signing = hash_hmac( 'sha256', $step, $signing, true );
		}
		$headers['authorization'] = "AWS4-HMAC-SHA256 Credential=$key/$scope, SignedHeaders=$signed, Signature=" . hash_hmac( 'sha256', $to_sign, $signing );
		return $headers;
	}

	/**
	 * Esito: sent | retry (sicuramente non partita) | rejected (questo messaggio no)
	 * | fatal (problema di account o configurazione) | uncertain (forse partita).
	 *
	 * @return array{result:string,message_id:string,error:string}
	 */
	public static function send( string $to, string $subject, string $html, string $text, string $unsubscribe_url = '', string $from_name = '' ): array {
		$result = self::deliver( $to, $subject, $html, $text, $unsubscribe_url, $from_name );
		// Il rifiuto della modalità di prova non è un errore di SES.
		if ( 'sent' === $result['result'] ) {
			GIFM_Health::send_ok();
		} elseif ( GIFM_Config::may_send_to( $to ) ) {
			GIFM_Health::send_failed( $result['error'] );
		}
		return $result;
	}

	private static function deliver( string $to, string $subject, string $html, string $text, string $unsubscribe_url, string $from_name ): array {
		if ( ! GIFM_Config::ses_ready() ) {
			return self::outcome( 'fatal', 'SES non configurato' );
		}
		// Ultimo sbarramento: in modalità di prova nulla esce dalla lista autorizzata.
		if ( ! GIFM_Config::may_send_to( $to ) ) {
			return self::outcome( 'rejected', 'Modalità di prova: indirizzo non autorizzato' );
		}
		$region = GIFM_Config::get( 'GIFM_AWS_REGION' );
		$url    = "https://email.$region.amazonaws.com/v2/email/outbound-emails";
		$name   = str_replace( array( '"', '\\', "\r", "\n" ), '', '' === $from_name ? GIFM_Config::from_name() : $from_name );
		$from   = preg_match( '/[^\x20-\x7e]/', $name ) ? '=?UTF-8?B?' . base64_encode( $name ) . '?=' : '"' . $name . '"';

		$message = array(
				'FromEmailAddress' => $from . ' <' . GIFM_Config::from_email() . '>',
				'Destination'      => array( 'ToAddresses' => array( $to ) ),
				'Content'          => array(
					'Simple' => array(
						'Subject' => array(
							'Data'    => $subject,
							'Charset' => 'UTF-8',
						),
						'Body'    => array(
							'Html' => array(
								'Data'    => $html,
								'Charset' => 'UTF-8',
							),
							'Text' => array(
								'Data'    => $text,
								'Charset' => 'UTF-8',
							),
						),
					),
				),
			);
		if ( '' !== GIFM_Config::reply_to() ) {
			$message['ReplyToAddresses'] = array( GIFM_Config::reply_to() );
		}
		// Le email di conferma non hanno disiscrizione: non c'è ancora un'iscrizione.
		if ( '' !== $unsubscribe_url ) {
			$message['Content']['Simple']['Headers'] = array(
				array(
					'Name'  => 'List-Unsubscribe',
					'Value' => '<' . $unsubscribe_url . '>',
				),
				array(
					'Name'  => 'List-Unsubscribe-Post',
					'Value' => 'List-Unsubscribe=One-Click',
				),
			);
		}
		$body = wp_json_encode( $message );
		if ( false === $body ) {
			return self::outcome( 'rejected', 'Contenuto non codificabile' );
		}

		$headers = self::sign( 'POST', $url, array( 'content-type' => 'application/json' ), $body, GIFM_Config::get( 'GIFM_AWS_ACCESS_KEY' ), GIFM_Config::get( 'GIFM_AWS_SECRET_KEY' ), $region, 'ses', time() );
		unset( $headers['host'] );

		$response = wp_remote_post(
			$url,
			array(
				'headers'     => $headers,
				'body'        => $body,
				'timeout'     => 15,
				'redirection' => 0,
			)
		);
		if ( is_wp_error( $response ) ) {
			return self::outcome( 'uncertain', $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$json = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 === $code && ! empty( $json['MessageId'] ) ) {
			return array(
				'result'     => 'sent',
				'message_id' => (string) $json['MessageId'],
				'error'      => '',
			);
		}
		$type  = strtok( (string) wp_remote_retrieve_header( $response, 'x-amzn-errortype' ), ':' );
		$error = trim( "$code $type " . ( $json['message'] ?? '' ) );
		if ( 429 === $code ) {
			return self::outcome( 'retry', $error );
		}
		if ( 403 === $code || 404 === $code || in_array( $type, array( 'SendingPausedException', 'AccountSuspendedException', 'MailFromDomainNotVerifiedException', 'LimitExceededException' ), true ) ) {
			return self::outcome( 'fatal', $error );
		}
		return self::outcome( $code >= 400 && $code < 500 ? 'rejected' : 'uncertain', $error );
	}

	private static function outcome( string $result, string $error ): array {
		return array(
			'result'     => $result,
			'message_id' => '',
			'error'      => mb_substr( $error, 0, 255 ),
		);
	}
}
