<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GET mostra un pulsante (gli antispam aprono i link da soli), POST disiscrive.
 * Il POST copre anche il clic unico RFC 8058. Il token casuale fa da autorizzazione.
 */
class GIFM_Unsubscribe {

	public static function url( string $token ): string {
		return add_query_arg( 'gifm_unsub', $token, home_url( '/' ) );
	}

	/** @return array{0:int,1:string} codice HTTP e corpo HTML */
	public static function handle( string $method, string $token, bool $only_tracking = false ): array {
		global $wpdb;
		$subscriber = GIFM_Subscribers::find_by_token( $token );
		if ( ! $subscriber ) {
			return array( 404, '<p>Link non valido.</p>' );
		}
		if ( 'POST' === $method && $only_tracking ) {
			$wpdb->update( GIFM_Schema::table( 'subscribers' ), array( 'tracking' => 0 ), array( 'id' => $subscriber->id ) );
			GIFM_Subscribers::log( $subscriber->email, 'tracking_off' );
			return array( 200, '<p>Fatto: continuerai a ricevere la newsletter, senza tracciamento.</p>' );
		}
		if ( 'POST' === $method ) {
			if ( ! GIFM_Subscribers::suppress( $subscriber->email, 'unsubscribed' ) ) {
				return array( 500, '<p>Errore, riprova tra poco.</p>' );
			}
			return array( 200, '<p>Fatto: non riceverai più la newsletter.</p>' );
		}
		$extra = '1' === (string) $subscriber->tracking
			? '<form method="post" action="' . esc_url( self::url( $token ) ) . '"><p><button type="submit" name="only_tracking" value="1">Resto iscritto, ma senza tracciamento</button></p></form>'
			: '';
		return array(
			200,
			'<p>Vuoi smettere di ricevere la newsletter?</p><form method="post" action="' . esc_url( self::url( $token ) ) . '"><button type="submit">Disiscrivimi</button></form>' . $extra,
		);
	}

	public static function maybe_handle(): void {
		if ( ! isset( $_GET['gifm_unsub'] ) ) {
			return;
		}
		try {
			$method                 = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ? 'POST' : 'GET';
			list( $code, $content ) = self::handle( $method, sanitize_text_field( wp_unslash( $_GET['gifm_unsub'] ) ), ! empty( $_POST['only_tracking'] ) );
		} catch ( \Throwable $e ) {
			error_log( 'GIF Mailing: ' . $e->getMessage() );
			list( $code, $content ) = array( 500, '<p>Errore, riprova tra poco.</p>' );
		}
		self::output( 'Disiscrizione', $code, $content );
	}

	/** Pagina pubblica minima, mai in cache. Termina la richiesta. */
	public static function output( string $title, int $code, string $content ): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
		header( 'X-LiteSpeed-Cache-Control: no-cache' );
		status_header( $code );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!DOCTYPE html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . esc_html( $title ) . '</title><style>body{font-family:sans-serif;max-width:30rem;margin:4rem auto;padding:0 1rem;text-align:center}button{font-size:1rem;padding:.7rem 1.4rem}</style></head><body>' . $content . '</body></html>'; // $content: solo stringhe fisse ed esc_url.
		exit;
	}
}
