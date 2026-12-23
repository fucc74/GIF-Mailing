<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Controllo dell'invio: cron fermo ed errori SES.
 * Gira con WP-Cron e al caricamento dell'admin, mai dal cron di sistema che deve sorvegliare.
 */
class GIFM_Health {

	const LAST_RUN = 'gifm_cron_last';
	const ERROR    = 'gifm_send_error';
	const ALERTED  = 'gifm_alert_day';
	const HOOK     = 'gifm_watchdog';
	const STALLED  = 1800; // secondi

	public static function register(): void {
		add_filter(
			'cron_schedules',
			static function ( $schedules ) {
				$schedules['gifm_15min'] = array(
					'interval' => 900,
					'display'  => 'Ogni 15 minuti (GIF Mailing)',
				);
				return $schedules;
			}
		);
		add_action( self::HOOK, array( self::class, 'check' ) );
		add_action(
			'init',
			static function () {
				if ( ! wp_next_scheduled( self::HOOK ) ) {
					wp_schedule_event( time() + 900, 'gifm_15min', self::HOOK );
				}
			}
		);
		add_action(
			'admin_init',
			static function () {
				if ( ! wp_doing_ajax() ) {
					self::check();
				}
			}
		);
		register_deactivation_hook(
			GIFM_FILE,
			static function () {
				wp_clear_scheduled_hook( self::HOOK );
			}
		);
	}

	/** Chiamata da bin/cron.php a giro concluso. */
	public static function cron_ran(): void {
		update_option( self::LAST_RUN, time(), false );
	}

	public static function last_run(): int {
		return (int) get_option( self::LAST_RUN, 0 );
	}

	/** @return array{at:int,message:string,resolved:bool}|null */
	public static function last_error(): ?array {
		$error = get_option( self::ERROR );
		return is_array( $error ) ? $error : null;
	}

	public static function send_failed( string $message ): void {
		update_option(
			self::ERROR,
			array(
				'at'       => time(),
				'message'  => mb_substr( $message, 0, 255 ),
				'resolved' => false,
			),
			false
		);
	}

	/** Un invio riuscito chiude l'errore, che resta leggibile in Impostazioni. */
	public static function send_ok(): void {
		$error = self::last_error();
		if ( $error && ! $error['resolved'] ) {
			$error['resolved'] = true;
			update_option( self::ERROR, $error, false );
		}
	}

	/** Campagne programmate o in invio, ed email non ancora partite. */
	public static function pending(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . GIFM_Schema::table( 'campaigns' ) . " WHERE status IN ('scheduled','queued')" )
			+ (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . GIFM_Schema::table( 'queue' ) . " WHERE status IN ('pending','sending')" );
	}

	/** @return string[] problemi in corso */
	public static function problems(): array {
		$problems = array();
		$pending  = self::pending();
		$last     = self::last_run();
		if ( $pending && $last < time() - self::STALLED ) {
			$problems[] = 'Il cron è fermo (' . ( $last ? 'ultimo giro: ' . self::date( $last ) : 'non ha mai girato' ) . ') e ci sono email o campagne in attesa.';
		}
		$error = self::last_error();
		// Un errore vecchio senza nulla in attesa non richiede più attenzione.
		if ( $error && ! $error['resolved'] && ( $pending || $error['at'] > time() - DAY_IN_SECONDS ) ) {
			$problems[] = 'Errore di invio del ' . self::date( $error['at'] ) . ': ' . $error['message'];
		}
		return $problems;
	}

	public static function date( int $time ): string {
		return ( new DateTimeImmutable( "@$time" ) )->setTimezone( new DateTimeZone( 'Europe/Rome' ) )->format( 'd/m/Y H:i' );
	}

	/** Al massimo un avviso al giorno, con wp_mail: se è SES a non andare, deve arrivare lo stesso. */
	public static function check(): void {
		global $wpdb;
		try {
			$problems = self::problems();
			if ( ! $problems ) {
				return;
			}
			$today = ( new DateTimeImmutable( 'now', new DateTimeZone( 'Europe/Rome' ) ) )->format( 'Y-m-d' );
			// Scrittura atomica: due richieste insieme non mandano due email.
			$claimed = $wpdb->query( $wpdb->prepare( "INSERT INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, 'off') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", self::ALERTED, $today ) );
			if ( ! $claimed ) {
				return;
			}
			wp_mail(
				get_option( 'admin_email' ),
				'GIF Mailing: l\'invio ha un problema',
				implode( "\n", $problems ) . "\n\nDettagli: " . admin_url( 'admin.php?page=gif-mailing&tab=impostazioni' )
			);
		} catch ( \Throwable $e ) {
			error_log( 'GIF Mailing: ' . $e->getMessage() );
		}
	}

	public static function notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		try {
			foreach ( self::problems() as $problem ) {
				echo '<div class="notice notice-error"><p><strong>GIF Mailing:</strong> ' . esc_html( $problem ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=gif-mailing&tab=impostazioni' ) ) . '">Dettagli</a></p></div>';
			}
		} catch ( \Throwable $e ) {
			error_log( 'GIF Mailing: ' . $e->getMessage() );
		}
	}
}
