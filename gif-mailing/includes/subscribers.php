<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GIFM_Subscribers {

	/** Stati definitivi: nessuna importazione li può annullare. */
	const SUPPRESSED = array( 'unsubscribed', 'bounced', 'complained', 'blocked' );

	public static function normalize_email( $email ): string {
		$email = strtolower( trim( (string) $email ) );
		return ( strlen( $email ) <= 190 && is_email( $email ) ) ? $email : '';
	}

	public static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	public static function find( string $email ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . GIFM_Schema::table( 'subscribers' ) . ' WHERE email = %s', $email ) );
	}

	public static function find_by_token( string $token ) {
		global $wpdb;
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
			return null;
		}
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . GIFM_Schema::table( 'subscribers' ) . ' WHERE token = %s', $token ) );
	}

	public static function suppression_reason( string $email ): ?string {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SELECT reason FROM ' . GIFM_Schema::table( 'suppressions' ) . ' WHERE email = %s', $email ) );
	}

	public static function log( string $email, string $type, string $detail = '', ?int $campaign_id = null ): void {
		global $wpdb;
		$wpdb->insert(
			GIFM_Schema::table( 'events' ),
			array(
				'email'       => $email,
				'campaign_id' => $campaign_id,
				'type'        => $type,
				'detail'      => mb_substr( $detail, 0, 255 ),
				'created_at'  => self::now(),
			)
		);
	}

	/** Blocca un indirizzo per sempre. Ripetibile senza effetti doppi. */
	public static function suppress( string $email, string $reason ): bool {
		global $wpdb;
		$email = self::normalize_email( $email );
		if ( '' === $email || ! in_array( $reason, self::SUPPRESSED, true ) ) {
			return false;
		}
		$added = $wpdb->query(
			$wpdb->prepare(
				// Un blocco più grave (rimbalzo, spam) sostituisce la semplice disiscrizione.
				'INSERT INTO ' . GIFM_Schema::table( 'suppressions' ) . " (email, reason, created_at) VALUES (%s, %s, %s)
				ON DUPLICATE KEY UPDATE reason = IF(reason = 'unsubscribed', VALUES(reason), reason)",
				$email,
				$reason,
				self::now()
			)
		);
		if ( false === $added ) {
			return false;
		}
		$wpdb->update(
			GIFM_Schema::table( 'subscribers' ),
			array(
				'status'        => self::suppression_reason( $email ),
				'confirm_token' => null, // Un vecchio link di conferma non deve riattivare.
				'updated_at'    => self::now(),
			),
			array( 'email' => $email )
		);
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . GIFM_Schema::table( 'queue' ) . " SET status = 'skipped', error = %s WHERE email = %s AND status = 'pending'",
				$reason,
				$email
			)
		);
		if ( $added ) {
			self::log( $email, $reason );
		}
		return true;
	}

	public static function list_id( string $name ): int {
		global $wpdb;
		$table = GIFM_Schema::table( 'lists' );
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $table (name) VALUES (%s)", $name ) );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE name = %s", $name ) );
	}

	/** Aggiunta a mano da un amministratore. Chi è bloccato o disiscritto resta tale. */
	public static function add_manual( string $email, string $first_name ): string {
		global $wpdb;
		$email = self::normalize_email( $email );
		if ( '' === $email ) {
			return 'Indirizzo non valido.';
		}
		if ( null !== self::suppression_reason( $email ) ) {
			return 'Indirizzo disiscritto o bloccato: non si può aggiungere (può reiscriversi dal modulo).';
		}
		if ( self::find( $email ) ) {
			return 'È già in elenco.';
		}
		$wpdb->insert(
			GIFM_Schema::table( 'subscribers' ),
			array(
				'email'          => $email,
				'first_name'     => mb_substr( $first_name, 0, 100 ),
				'status'         => 'active',
				'token'          => bin2hex( random_bytes( 16 ) ),
				'consent_at'     => self::now(),
				'consent_source' => 'aggiunto a mano',
				'created_at'     => self::now(),
				'updated_at'     => self::now(),
			)
		);
		return $wpdb->insert_id ? 'Aggiunto.' : 'Errore, non aggiunto.';
	}

	/**
	 * Cancella i dati personali. Se l'indirizzo era bloccato resta solo il blocco,
	 * così una reimportazione non lo riattiva.
	 */
	public static function erase( string $email ): void {
		global $wpdb;
		$subscriber = self::find( $email );
		if ( ! $subscriber ) {
			return;
		}
		$wpdb->delete( GIFM_Schema::table( 'memberships' ), array( 'subscriber_id' => $subscriber->id ) );
		$wpdb->delete( GIFM_Schema::table( 'events' ), array( 'email' => $email ) );
		$wpdb->delete( GIFM_Schema::table( 'carts' ), array( 'email' => $email ) );
		$wpdb->delete( GIFM_Schema::table( 'runs' ), array( 'email' => $email ) );
		// Le righe di coda restano per le statistiche, senza l'indirizzo.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . GIFM_Schema::table( 'queue' ) . " SET status = IF(status = 'pending', 'skipped', status), email = CONCAT('cancellato-', id), vars = NULL WHERE email = %s",
				$email
			)
		);
		$wpdb->delete( GIFM_Schema::table( 'subscribers' ), array( 'id' => $subscriber->id ) );
	}
}
