<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Aperture e clic, solo per chi ha dato il consenso (linee guida del Garante sui pixel).
 * Il codice nel link è casuale, non sequenziale, e il reindirizzamento va solo a URL salvati.
 */
class GIFM_Tracking {

	public static function decorate( string $html, int $campaign_id, string $track ): string {
		global $wpdb;
		$table = GIFM_Schema::table( 'links' );
		$html  = preg_replace_callback(
			'#(<a\b[^>]*?\shref=)(["\'])(https?://.*?)\2#is',
			static function ( $m ) use ( $wpdb, $table, $campaign_id, $track ) {
				$url = html_entity_decode( $m[3], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				if ( false !== strpos( $url, 'gifm_' ) ) {
					return $m[0]; // Disiscrizione e simili non si tracciano.
				}
				$hash = md5( $url );
				$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $table (campaign_id, url_hash, url) VALUES (%d, %s, %s)", $campaign_id, $hash, $url ) );
				$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE campaign_id = %d AND url_hash = %s", $campaign_id, $hash ) );
				if ( ! $id ) {
					return $m[0];
				}
				$tracked = add_query_arg(
					array(
						'gifm_c' => $track,
						'l'      => $id,
					),
					home_url( '/' )
				);
				return $m[1] . $m[2] . esc_url( $tracked ) . $m[2];
			},
			$html
		);
		$pixel = '<img src="' . esc_url( add_query_arg( 'gifm_o', $track, home_url( '/' ) ) ) . '" width="1" height="1" alt="">';
		$pos   = strripos( $html, '</body>' );
		return false === $pos ? $html . $pixel : substr_replace( $html, $pixel, $pos, 0 );
	}

	/** Registra e restituisce l'URL di destinazione (null se il link non esiste). */
	public static function hit( string $track, int $link_id = 0 ): ?string {
		global $wpdb;
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $track ) ) {
			return null;
		}
		$queue = GIFM_Schema::table( 'queue' );
		$item  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $queue WHERE track = %s", $track ) );
		if ( ! $item ) {
			return null;
		}
		$url = null;
		if ( $link_id ) {
			$url = $wpdb->get_var( $wpdb->prepare( 'SELECT url FROM ' . GIFM_Schema::table( 'links' ) . ' WHERE id = %d AND campaign_id = %d', $link_id, $item->campaign_id ) );
			if ( null === $url ) {
				return null;
			}
		}
		$subscriber = GIFM_Subscribers::find( $item->email );
		if ( $subscriber && '1' === (string) $subscriber->tracking ) {
			$now = GIFM_Subscribers::now();
			$wpdb->query( $wpdb->prepare( "UPDATE $queue SET opened_at = COALESCE(opened_at, %s) WHERE id = %d", $now, $item->id ) );
			if ( $link_id ) {
				$wpdb->query( $wpdb->prepare( "UPDATE $queue SET clicked_at = COALESCE(clicked_at, %s) WHERE id = %d", $now, $item->id ) );
			}
		}
		return $url;
	}

	public static function maybe_handle(): void {
		if ( ! isset( $_GET['gifm_c'] ) && ! isset( $_GET['gifm_o'] ) ) {
			return;
		}
		$url = null;
		try {
			if ( isset( $_GET['gifm_c'] ) ) {
				$url = self::hit( sanitize_key( wp_unslash( $_GET['gifm_c'] ) ), absint( $_GET['l'] ?? 0 ) );
			} else {
				self::hit( sanitize_key( wp_unslash( $_GET['gifm_o'] ) ) );
			}
		} catch ( \Throwable $e ) {
			error_log( 'GIF Mailing: ' . $e->getMessage() );
		}
		nocache_headers();
		header( 'X-LiteSpeed-Cache-Control: no-cache' );
		if ( isset( $_GET['gifm_c'] ) ) {
			// La destinazione viene dal database (link scritti da noi), non dalla richiesta.
			wp_redirect( $url ? $url : home_url( '/' ), 302 );
			exit;
		}
		header( 'Content-Type: image/gif' );
		echo base64_decode( 'R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==' );
		exit;
	}
}
