<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Non invia email e non tiene l'elenco: la coda locale contiene solo le richieste
 * non ancora consegnate al motore.
 */
class GIFM_Ponte {

	const HOOK      = 'gifm_ponte_retry';
	const MAX_DAYS  = 7;
	const PER_IP    = 5; // richieste ogni 10 minuti

	public static function register( string $file ): void {
		register_activation_hook( $file, array( self::class, 'activate' ) );
		register_deactivation_hook( $file, array( self::class, 'deactivate' ) );
		add_filter( 'cron_schedules', array( self::class, 'schedules' ) );
		add_action( self::HOOK, array( self::class, 'retry' ) );
		add_shortcode( 'gif_iscrizione', array( self::class, 'form' ) );
		add_action( 'init', array( self::class, 'maybe_submit' ) );
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'gifm_ponte_coda';
	}

	public static function activate(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			'CREATE TABLE ' . self::table() . " (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				payload text NOT NULL,
				next_attempt_at bigint unsigned NOT NULL,
				created_at bigint unsigned NOT NULL,
				PRIMARY KEY  (id)
			) " . $wpdb->get_charset_collate() . ';'
		);
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, 'gifm_quarter', self::HOOK );
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	public static function schedules( $schedules ) {
		$schedules['gifm_quarter'] = array(
			'interval' => 900,
			'display'  => 'Ogni 15 minuti',
		);
		return $schedules;
	}

	private static function setting( string $name, string $default = '' ): string {
		return defined( $name ) ? (string) constant( $name ) : $default;
	}

	private static function consent_text(): string {
		return self::setting( 'GIFM_CONSENT_TEXT', 'Acconsento a ricevere la newsletter via email. Posso disiscrivermi in ogni momento.' );
	}

	/**
	 * Niente nonce: con la cache di pagina scadrebbe e il modulo smetterebbe di funzionare.
	 * Proteggono campo esca, limite per IP, consenso obbligatorio e conferma via email.
	 */
	public static function form(): string {
		$state    = isset( $_GET['gif_iscrizione'] ) ? sanitize_key( wp_unslash( $_GET['gif_iscrizione'] ) ) : '';
		$messages = array(
			'ok'     => 'Grazie! Controlla la posta e conferma l\'iscrizione.',
			'errore' => 'Controlla l\'indirizzo email, spunta il consenso e riprova.',
		);
		$html = '<div class="gif-iscrizione" id="gif-iscrizione">';
		if ( isset( $messages[ $state ] ) ) {
			$html .= '<p role="status">' . esc_html( $messages[ $state ] ) . '</p>';
		}
		$privacy = function_exists( 'get_the_privacy_policy_link' ) ? get_the_privacy_policy_link() : '';
		$html   .= '<form method="post" action="' . esc_url( add_query_arg( 'gif_signup', '1', home_url( '/' ) ) ) . '">'
			. '<input type="hidden" name="gif_page" value="' . esc_url( get_permalink() ? get_permalink() : home_url( '/' ) ) . '">'
			. '<p><label>Nome (facoltativo)<br><input type="text" name="gif_name" maxlength="100" autocomplete="given-name"></label></p>'
			. '<p><label>Email<br><input type="email" name="gif_email" required maxlength="190" autocomplete="email"></label></p>'
			. '<p style="position:absolute;left:-9999px" aria-hidden="true"><label>Lascia vuoto<input type="text" name="gif_website" tabindex="-1" autocomplete="off"></label></p>'
			. '<p><label><input type="checkbox" name="gif_consent" value="1" required> ' . esc_html( self::consent_text() ) . '</label> ' . wp_kses_post( $privacy ) . '</p>'
			. '<p><label><input type="checkbox" name="gif_tracking" value="1"> ' . esc_html( self::setting( 'GIFM_TRACKING_TEXT', 'Facoltativo: acconsento a far registrare se apro le email e clicco i link.' ) ) . '</label></p>'
			. '<p><button type="submit">Iscriviti</button></p></form></div>';
		return $html;
	}

	/** @return string ok | errore */
	public static function accept( array $post, string $ip ): string {
		if ( ! empty( $post['gif_website'] ) ) {
			return 'ok'; // Robot: nessun indizio.
		}
		$email = isset( $post['gif_email'] ) ? sanitize_email( $post['gif_email'] ) : '';
		if ( ! is_email( $email ) || empty( $post['gif_consent'] ) ) {
			return 'errore';
		}
		$key   = 'gifm_ip_' . md5( $ip );
		$count = (int) get_transient( $key );
		if ( $count >= self::PER_IP ) {
			return 'errore';
		}
		set_transient( $key, $count + 1, 600 );

		$payload = array(
			'request_id'   => bin2hex( random_bytes( 16 ) ),
			'email'        => $email,
			'first_name'   => isset( $post['gif_name'] ) ? sanitize_text_field( $post['gif_name'] ) : '',
			'consent_text' => self::consent_text(),
			'source'       => isset( $post['gif_page'] ) ? esc_url_raw( $post['gif_page'] ) : home_url( '/' ),
			'ip'           => $ip,
			'tracking'     => empty( $post['gif_tracking'] ) ? '0' : '1',
		);
		if ( 'retry' === self::deliver( $payload ) ) {
			global $wpdb;
			$saved = $wpdb->insert(
				self::table(),
				array(
					'payload'         => wp_json_encode( $payload ),
					'next_attempt_at' => time() + 600,
					'created_at'      => time(),
				)
			);
			if ( ! $saved ) {
				return 'errore';
			}
		}
		return 'ok';
	}

	/** @return string done | drop (dati rifiutati) | retry */
	public static function deliver( array $payload ): string {
		$secret = self::setting( 'GIFM_HMAC_SECRET' );
		if ( strlen( $secret ) < 32 ) {
			return 'retry';
		}
		$body     = wp_json_encode( $payload );
		$time     = (string) time();
		$nonce    = bin2hex( random_bytes( 16 ) );
		$base     = rtrim( self::setting( 'GIFM_ENGINE_URL', 'https://shop.' . preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ), '/' );
		$response = wp_remote_post(
			$base . '/wp-json/gif-mailing/v1/subscribe',
			array(
				'timeout'     => 8,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type'     => 'application/json',
					'X-GIFM-Timestamp' => $time,
					'X-GIFM-Nonce'     => $nonce,
					'X-GIFM-Signature' => hash_hmac( 'sha256', "v1\n$time\n$nonce\n$body", $secret ),
				),
				'body'        => $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			return 'retry';
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code ) {
			return 'done';
		}
		return 400 === $code ? 'drop' : 'retry';
	}

	public static function retry(): void {
		global $wpdb;
		$lock = 'gifm_p_' . md5( DB_NAME . $wpdb->prefix );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return;
		}
		try {
			$table = self::table();
			// Dopo una settimana la richiesta si butta: non si conservano indirizzi.
			$wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE created_at < %d", time() - self::MAX_DAYS * 86400 ) );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE next_attempt_at <= %d ORDER BY next_attempt_at LIMIT 10", time() ) );
			foreach ( $rows as $row ) {
				$result = self::deliver( (array) json_decode( $row->payload, true ) );
				if ( 'retry' === $result ) {
					$wpdb->update( $table, array( 'next_attempt_at' => time() + 900 ), array( 'id' => $row->id ) );
					break; // Il negozio non risponde: inutile insistere ora.
				}
				$wpdb->delete( $table, array( 'id' => $row->id ) );
			}
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	public static function maybe_submit(): void {
		if ( ! isset( $_GET['gif_signup'] ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			return;
		}
		try {
			$post   = wp_unslash( $_POST );
			$post   = array_filter( $post, 'is_string' );
			$result = self::accept( $post, (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) );
		} catch ( \Throwable $e ) {
			error_log( 'GIF Mailing Ponte: ' . $e->getMessage() );
			$post   = array();
			$result = 'errore';
		}
		$back = wp_validate_redirect( isset( $post['gif_page'] ) ? $post['gif_page'] : '', home_url( '/' ) );
		wp_safe_redirect( add_query_arg( 'gif_iscrizione', $result, $back ) . '#gif-iscrizione' );
		exit;
	}
}
