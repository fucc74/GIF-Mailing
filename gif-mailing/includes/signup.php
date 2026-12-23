<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Iscrizione dal ponte (richiesta firmata) e conferma via email (doppio opt-in). */
class GIFM_Signup {

	const WINDOW       = 300; // secondi di validità della firma
	const LINK_DAYS    = 7;
	const MAILS_PER_DAY = 3;

	public static function register_route(): void {
		register_rest_route(
			'gif-mailing/v1',
			'/subscribe',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'rest' ),
				'permission_callback' => array( self::class, 'authorize' ),
			)
		);
	}

	/** @return true|WP_Error */
	public static function authorize( WP_REST_Request $request ) {
		global $wpdb;
		$secret = (string) GIFM_Config::get( 'GIFM_HMAC_SECRET' );
		if ( strlen( $secret ) < 32 ) {
			return new WP_Error( 'gifm_config', 'Non configurato.', array( 'status' => 503 ) );
		}
		$time      = (string) $request->get_header( 'x_gifm_timestamp' );
		$nonce     = (string) $request->get_header( 'x_gifm_nonce' );
		$signature = (string) $request->get_header( 'x_gifm_signature' );
		$expected  = hash_hmac( 'sha256', "v1\n$time\n$nonce\n" . $request->get_body(), $secret );
		if ( ! hash_equals( $expected, $signature )
			|| ! preg_match( '/^[a-f0-9]{32}$/', $nonce )
			|| abs( time() - (int) $time ) > self::WINDOW ) {
			return new WP_Error( 'gifm_signature', 'Firma non valida.', array( 'status' => 401 ) );
		}
		return true;
	}

	public static function rest( WP_REST_Request $request ): WP_REST_Response {
		try {
			// Qui e non nel controllo dei permessi, che WordPress può richiamare due volte.
			if ( ! self::use_nonce( (string) $request->get_header( 'x_gifm_nonce' ) ) ) {
				return new WP_REST_Response( array( 'ok' => false ), 401 );
			}
			$code = self::subscribe( (array) $request->get_json_params() );
		} catch ( \Throwable $e ) {
			error_log( 'GIF Mailing: ' . $e->getMessage() );
			$code = 503;
		}
		return new WP_REST_Response( array( 'ok' => 200 === $code ), $code );
	}

	/** La chiave primaria rifiuta una richiesta ripetuta. */
	private static function use_nonce( string $nonce ): bool {
		global $wpdb;
		GIFM_Schema::maybe_upgrade();
		$table = GIFM_Schema::table( 'nonces' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE created_at < %s", gmdate( 'Y-m-d H:i:s', time() - 2 * self::WINDOW ) ) );
		return 1 === $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $table (nonce, created_at) VALUES (%s, %s)", $nonce, GIFM_Subscribers::now() ) );
	}

	/**
	 * La risposta 200 non rivela se l'indirizzo è già iscritto o bloccato.
	 *
	 * @return int 200 gestita | 400 dati non validi | 503 riprovare più tardi
	 */
	public static function subscribe( array $data ): int {
		global $wpdb;
		$text = static function ( string $key ) use ( $data ): string {
			return isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ? trim( (string) $data[ $key ] ) : '';
		};
		$email      = GIFM_Subscribers::normalize_email( $text( 'email' ) );
		$consent    = sanitize_textarea_field( $text( 'consent_text' ) );
		$request_id = $text( 'request_id' );
		if ( '' === $email || '' === $consent || ! preg_match( '/^[a-f0-9]{32}$/', $request_id ) ) {
			return 400;
		}

		$lock = 'gifm_s_' . md5( DB_NAME . $wpdb->prefix . $email );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
			return 503;
		}
		try {
			// Chi si è disiscritto può tornare, confermando. Rimbalzi, spam e blocchi no.
			$reason = GIFM_Subscribers::suppression_reason( $email );
			if ( null !== $reason && 'unsubscribed' !== $reason ) {
				return 200;
			}
			$subscriber = GIFM_Subscribers::find( $email );
			if ( $subscriber && 'active' === $subscriber->status ) {
				return 200;
			}
			$events = GIFM_Schema::table( 'events' );
			// Stessa richiesta ritentata dal ponte: l'email è già partita.
			if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $events WHERE email = %s AND type = 'confirm_sent' AND detail = %s", $email, $request_id ) ) ) {
				return 200;
			}
			$recent = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $events WHERE email = %s AND type = 'confirm_sent' AND created_at > %s", $email, gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
			if ( $recent >= self::MAILS_PER_DAY ) {
				return 200;
			}

			$still_valid = $subscriber && $subscriber->confirm_token && $subscriber->confirm_expires_at > GIFM_Subscribers::now();
			$token       = $still_valid ? $subscriber->confirm_token : bin2hex( random_bytes( 16 ) );
			$fields      = array(
				// Il disiscritto resta tale finché non conferma.
				'status'             => $reason ?? 'unconfirmed',
				'consent_source'     => mb_substr( esc_url_raw( $text( 'source' ) ), 0, 190 ),
				'consent_ip'         => (string) ( filter_var( $text( 'ip' ), FILTER_VALIDATE_IP ) ?: '' ),
				'consent_text'       => mb_substr( $consent, 0, 2000 ),
				'consent_at'         => GIFM_Subscribers::now(),
				'confirm_token'      => $token,
				'confirm_expires_at' => gmdate( 'Y-m-d H:i:s', time() + self::LINK_DAYS * DAY_IN_SECONDS ),
				'updated_at'         => GIFM_Subscribers::now(),
				'tracking'           => '1' === $text( 'tracking' ) ? 1 : 0,
			);
			$name = mb_substr( sanitize_text_field( $text( 'first_name' ) ), 0, 100 );
			if ( '' !== $name ) {
				$fields['first_name'] = $name;
			}
			$table = GIFM_Schema::table( 'subscribers' );
			$saved = $subscriber
				? $wpdb->update( $table, $fields, array( 'id' => $subscriber->id ) )
				: $wpdb->insert(
					$table,
					$fields + array(
						'email'      => $email,
						'token'      => bin2hex( random_bytes( 16 ) ),
						'created_at' => GIFM_Subscribers::now(),
					)
				);
			if ( false === $saved ) {
				return 503;
			}

			// In modalità di prova le conferme partono solo verso gli autorizzati.
			if ( ! GIFM_Config::may_send_to( $email ) ) {
				return 200;
			}
			$sent = self::send_confirmation( $email, $token );
			// «uncertain» conta come inviata: meglio non mandarne due.
			if ( 'sent' === $sent['result'] || 'uncertain' === $sent['result'] ) {
				GIFM_Subscribers::log( $email, 'confirm_sent', $request_id );
				return 200;
			}
			GIFM_Subscribers::log( $email, 'confirm_failed', $sent['error'] );
			return 'rejected' === $sent['result'] ? 200 : 503;
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	public static function confirm_url( string $token ): string {
		return add_query_arg( 'gifm_confirm', $token, home_url( '/' ) );
	}

	private static function send_confirmation( string $email, string $token ): array {
		$url  = self::confirm_url( $token );
		$html = '<p>Hai chiesto di ricevere la newsletter di ' . esc_html( GIFM_Config::brand() ) . '.</p>'
			. '<p><a href="' . esc_url( $url ) . '">Conferma l\'iscrizione</a></p>'
			. '<p>Se non sei stato tu, ignora questa email: non riceverai altro. Il link vale ' . self::LINK_DAYS . ' giorni.</p>';
		$text = 'Hai chiesto di ricevere la newsletter di ' . GIFM_Config::brand() . ".\n\nConferma l'iscrizione: $url\n\nSe non sei stato tu, ignora questa email: non riceverai altro. Il link vale " . self::LINK_DAYS . ' giorni.';
		return GIFM_SES::send( $email, "Conferma l'iscrizione alla newsletter", $html, $text );
	}

	/** Lista a cui si iscrive chi conferma. */
	public static function signup_list_id(): int {
		global $wpdb;
		$name = (string) GIFM_Config::setting( 'GIFM_SIGNUP_LIST', 'signup_list' );
		if ( '' === $name ) {
			$lists = $wpdb->get_col( 'SELECT name FROM ' . GIFM_Schema::table( 'lists' ) . ' LIMIT 2' );
			$name  = 1 === count( $lists ) ? $lists[0] : 'Newsletter';
		}
		return GIFM_Subscribers::list_id( $name );
	}

	/**
	 * GET mostra il pulsante (gli antispam aprono i link), POST conferma.
	 *
	 * @return array{0:int,1:string}
	 */
	public static function handle( string $method, string $token, string $ip = '' ): array {
		global $wpdb;
		$table      = GIFM_Schema::table( 'subscribers' );
		$subscriber = preg_match( '/^[a-f0-9]{32}$/', $token )
			? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE confirm_token = %s", $token ) )
			: null;
		$reason = $subscriber ? GIFM_Subscribers::suppression_reason( $subscriber->email ) : null;
		if ( ! $subscriber || ( null !== $reason && 'unsubscribed' !== $reason ) ) {
			return array( 404, '<p>Link non valido.</p>' );
		}
		if ( 'active' === $subscriber->status ) {
			return array( 200, '<p>Iscrizione già confermata.</p>' );
		}
		if ( $subscriber->confirm_expires_at < GIFM_Subscribers::now() ) {
			return array( 410, '<p>Link scaduto: compila di nuovo il modulo.</p>' );
		}
		if ( 'POST' !== $method ) {
			return array( 200, '<p>Confermi l\'iscrizione alla newsletter?</p><form method="post" action="' . esc_url( self::confirm_url( $token ) ) . '"><button type="submit">Confermo</button></form>' );
		}
		$list_id = self::signup_list_id();
		if ( 'unsubscribed' === $reason ) {
			$wpdb->delete(
				GIFM_Schema::table( 'suppressions' ),
				array(
					'email'  => $subscriber->email,
					'reason' => 'unsubscribed',
				)
			);
		}
		$updated = $wpdb->update(
			$table,
			array(
				'status'     => 'active',
				'consent_at' => GIFM_Subscribers::now(),
				'consent_ip' => (string) ( filter_var( $ip, FILTER_VALIDATE_IP ) ?: $subscriber->consent_ip ),
				'updated_at' => GIFM_Subscribers::now(),
			),
			array( 'id' => $subscriber->id )
		);
		if ( false === $updated || ! $list_id ) {
			return array( 500, '<p>Errore, riprova tra poco.</p>' );
		}
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . GIFM_Schema::table( 'memberships' ) . ' (list_id, subscriber_id) VALUES (%d, %d)', $list_id, $subscriber->id ) );
		GIFM_Subscribers::log( $subscriber->email, 'confirmed' );
		try {
			GIFM_Automations::trigger( 'welcome', $subscriber->email );
			GIFM_Woo::after_confirm( $subscriber->email );
		} catch ( \Throwable $e ) {
			error_log( 'GIF Mailing: ' . $e->getMessage() );
		}
		return array( 200, '<p>Iscrizione confermata. Benvenuto!</p>' );
	}

	public static function maybe_handle(): void {
		if ( ! isset( $_GET['gifm_confirm'] ) ) {
			return;
		}
		try {
			$method                 = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ? 'POST' : 'GET';
			list( $code, $content ) = self::handle( $method, sanitize_text_field( wp_unslash( $_GET['gifm_confirm'] ) ), (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) );
		} catch ( \Throwable $e ) {
			error_log( 'GIF Mailing: ' . $e->getMessage() );
			list( $code, $content ) = array( 500, '<p>Errore, riprova tra poco.</p>' );
		}
		GIFM_Unsubscribe::output( 'Conferma iscrizione', $code, $content );
	}
}
