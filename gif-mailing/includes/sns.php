<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Rimbalzi e lamentele da Amazon SES via SNS, con verifica della firma. */
class GIFM_SNS {

	const SOFT_LIMIT = 5; // rimbalzi temporanei in 30 giorni prima del blocco

	public static function register_route(): void {
		register_rest_route(
			'gif-mailing/v1',
			'/sns',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'rest' ),
				'permission_callback' => '__return_true', // L'autorizzazione è la firma di SNS.
			)
		);
	}

	public static function rest( WP_REST_Request $request ): WP_REST_Response {
		try {
			$code = self::handle( (string) $request->get_body() );
		} catch ( \Throwable $e ) {
			error_log( 'GIF Mailing: ' . $e->getMessage() );
			$code = 500;
		}
		return new WP_REST_Response( array( 'ok' => 200 === $code ), $code );
	}

	private static function aws_url( string $url ): bool {
		$parts = wp_parse_url( $url );
		return isset( $parts['scheme'], $parts['host'] ) && 'https' === $parts['scheme']
			&& preg_match( '/^sns\.[a-z0-9-]+\.amazonaws\.com$/', $parts['host'] );
	}

	public static function verify( array $m ): bool {
		$topic = (string) GIFM_Config::get( 'GIFM_SNS_TOPIC_ARN' );
		// Senza il controllo del topic chiunque potrebbe firmare messaggi dal proprio account AWS.
		if ( '' === $topic || ( $m['TopicArn'] ?? '' ) !== $topic ) {
			return false;
		}
		$cert_url = (string) ( $m['SigningCertURL'] ?? '' );
		if ( ! self::aws_url( $cert_url ) || '.pem' !== substr( $cert_url, -4 ) ) {
			return false;
		}
		$keys   = 'Notification' === ( $m['Type'] ?? '' )
			? array( 'Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type' )
			: array( 'Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type' );
		$string = '';
		foreach ( $keys as $key ) {
			if ( isset( $m[ $key ] ) ) {
				$string .= "$key\n{$m[ $key ]}\n";
			}
		}
		$cache = 'gifm_cert_' . md5( $cert_url );
		$cert  = get_transient( $cache );
		if ( ! $cert ) {
			$response = wp_remote_get( $cert_url, array( 'timeout' => 10 ) );
			if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				return false;
			}
			$cert = wp_remote_retrieve_body( $response );
			set_transient( $cache, $cert, DAY_IN_SECONDS );
		}
		$key       = openssl_pkey_get_public( $cert );
		$signature = base64_decode( (string) ( $m['Signature'] ?? '' ), true );
		$algorithm = '2' === ( $m['SignatureVersion'] ?? '' ) ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1;
		return $key && $signature && 1 === openssl_verify( $string, $signature, $key, $algorithm );
	}

	public static function handle( string $body ): int {
		$m = json_decode( $body, true );
		if ( ! is_array( $m ) || count( array_filter( $m, 'is_string' ) ) !== count( $m ) || ! self::verify( $m ) ) {
			return 403;
		}
		GIFM_Schema::maybe_upgrade();
		if ( 'SubscriptionConfirmation' === $m['Type'] ) {
			if ( ! self::aws_url( (string) ( $m['SubscribeURL'] ?? '' ) ) ) {
				return 403;
			}
			$response = wp_remote_get( $m['SubscribeURL'], array( 'timeout' => 10 ) );
			return 200 === (int) wp_remote_retrieve_response_code( $response ) ? 200 : 500;
		}
		if ( 'Notification' === $m['Type'] ) {
			$event = json_decode( $m['Message'], true );
			if ( is_array( $event ) ) {
				self::apply( $event );
			}
		}
		return 200;
	}

	private static function apply( array $event ): void {
		global $wpdb;
		$type       = $event['notificationType'] ?? $event['eventType'] ?? '';
		$message_id = (string) ( $event['mail']['messageId'] ?? '' );
		$recipients = array();
		if ( 'Bounce' === $type ) {
			$recipients = $event['bounce']['bouncedRecipients'] ?? array();
		} elseif ( 'Complaint' === $type && 'not-spam' !== ( $event['complaint']['complaintFeedbackType'] ?? '' ) ) {
			$recipients = $event['complaint']['complainedRecipients'] ?? array();
		}
		foreach ( (array) $recipients as $recipient ) {
			$email = GIFM_Subscribers::normalize_email( $recipient['emailAddress'] ?? '' );
			if ( '' === $email ) {
				continue;
			}
			if ( 'Complaint' === $type ) {
				GIFM_Subscribers::suppress( $email, 'complained' );
			} elseif ( 'Permanent' === ( $event['bounce']['bounceType'] ?? '' ) ) {
				GIFM_Subscribers::suppress( $email, 'bounced' );
			} else {
				GIFM_Subscribers::log( $email, 'soft_bounce', (string) ( $event['bounce']['bounceSubType'] ?? '' ) );
				$soft = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . GIFM_Schema::table( 'events' ) . " WHERE email = %s AND type = 'soft_bounce' AND created_at > %s", $email, gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );
				if ( $soft >= self::SOFT_LIMIT ) {
					GIFM_Subscribers::suppress( $email, 'bounced' );
				}
			}
		}
		if ( $recipients && '' !== $message_id && 'Bounce' === $type ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . GIFM_Schema::table( 'queue' ) . ' SET bounced_at = %s WHERE message_id = %s', GIFM_Subscribers::now(), $message_id ) );
		}
	}
}
