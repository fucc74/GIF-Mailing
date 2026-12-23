<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Importa il CSV esportato da MailPoet (intestazioni italiane o inglesi). */
class GIFM_Importer {

	const COLUMNS = array(
		'email'        => array( 'email', 'e-mail' ),
		'first_name'   => array( 'first name', 'nome' ),
		'last_name'    => array( 'last name', 'cognome' ),
		'status'       => array( 'global status', 'stato globale', 'global_status' ),
		'list_status'  => array( 'list status', 'stato della lista', 'list_status' ),
		'list'         => array( 'list', 'lista' ),
		'created_at'   => array( 'subscription time', 'created_at' ),
		'confirmed_at' => array( 'confirmation time', 'confirmed_at' ),
		'confirmed_ip' => array( 'confirmation ip', 'confirmed_ip' ),
		'ip'           => array( 'subscription ip', 'subscribed_ip' ),
		'source'       => array( 'subscription source', 'source' ),
		'tracking'     => array( 'tracking consent', 'consenso al tracciamento', 'tracking_consent' ),
	);

	const STATUSES = array(
		'subscribed'   => 'active',
		'unconfirmed'  => 'unconfirmed',
		'inactive'     => 'inactive',
		'unsubscribed' => 'unsubscribed',
		'bounced'      => 'bounced',
	);

	/** @return array{error:string,rows:int,invalid:int,unknown_status:int,counts:array<string,int>} */
	public static function import( string $path, bool $dry_run = false ): array {
		$report = array(
			'error'          => '',
			'rows'           => 0,
			'invalid'        => 0,
			'unknown_status' => 0,
			'counts'         => array(),
		);
		$handle = fopen( $path, 'r' );
		if ( ! $handle ) {
			$report['error'] = 'File illeggibile.';
			return $report;
		}
		$first = (string) fgets( $handle );
		$first = preg_replace( '/^\xEF\xBB\xBF/', '', $first );
		$sep   = substr_count( $first, ';' ) > substr_count( $first, ',' ) ? ';' : ',';
		$map   = array();
		foreach ( str_getcsv( rtrim( $first, "\r\n" ), $sep, '"', '' ) as $i => $header ) {
			foreach ( self::COLUMNS as $key => $aliases ) {
				if ( in_array( mb_strtolower( trim( $header ) ), $aliases, true ) ) {
					$map[ $key ] = $i;
				}
			}
		}
		// Senza stato globale non si distingue un disiscritto: meglio rifiutare tutto.
		if ( ! isset( $map['email'], $map['status'] ) ) {
			$report['error'] = 'Mancano le colonne «Email» e/o «Stato Globale». Selezionale nell\'export di MailPoet. Intestazioni trovate: ' . trim( $first );
			fclose( $handle );
			return $report;
		}

		$seen = array();
		while ( false !== ( $row = fgetcsv( $handle, null, $sep, '"', '' ) ) ) {
			if ( array( null ) === $row ) {
				continue;
			}
			++$report['rows'];
			$data = array();
			foreach ( self::COLUMNS as $key => $aliases ) {
				$value        = isset( $map[ $key ] ) ? (string) ( $row[ $map[ $key ] ] ?? '' ) : '';
				$data[ $key ] = trim( preg_replace( "/^'(?=[=+\-@])/", '', $value ) );
			}
			$email = GIFM_Subscribers::normalize_email( $data['email'] );
			if ( '' === $email ) {
				++$report['invalid'];
				continue;
			}
			$status = self::STATUSES[ strtolower( $data['status'] ) ] ?? null;
			if ( null === $status ) {
				++$report['unknown_status'];
				$status = 'unconfirmed'; // Nel dubbio non riceve nulla.
			}
			if ( ! isset( $seen[ $email ] ) || in_array( $status, GIFM_Subscribers::SUPPRESSED, true ) ) {
				$seen[ $email ] = $status;
			}
			if ( ! $dry_run ) {
				self::save( $email, $status, $data );
			}
		}
		fclose( $handle );
		$report['counts'] = array_count_values( $seen );
		return $report;
	}

	private static function save( string $email, string $status, array $data ): void {
		global $wpdb;
		$table    = GIFM_Schema::table( 'subscribers' );
		$existing = GIFM_Subscribers::find( $email );
		$fields   = array(
			'first_name' => mb_substr( sanitize_text_field( $data['first_name'] ), 0, 100 ),
			'last_name'  => mb_substr( sanitize_text_field( $data['last_name'] ), 0, 100 ),
			'status'     => GIFM_Subscribers::suppression_reason( $email ) ?? $status,
			'updated_at' => GIFM_Subscribers::now(),
		);
		// Tracciamento solo con consenso esplicito.
		if ( '' !== $data['tracking'] ) {
			$fields['tracking'] = 'granted' === strtolower( $data['tracking'] ) ? 1 : 0;
		}

		if ( $existing ) {
			$wpdb->update( $table, $fields, array( 'id' => $existing->id ) );
			$id = (int) $existing->id;
		} else {
			$date = $data['confirmed_at'] ?: $data['created_at'];
			$wpdb->insert(
				$table,
				$fields + array(
					'email'          => $email,
					'token'          => bin2hex( random_bytes( 16 ) ),
					'consent_at'     => preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $date ) ? $date : null,
					'consent_source' => mb_substr( 'mailpoet:' . sanitize_text_field( $data['source'] ), 0, 190 ),
					'consent_ip'     => (string) ( filter_var( $data['confirmed_ip'] ?: $data['ip'], FILTER_VALIDATE_IP ) ?: '' ),
					'created_at'     => GIFM_Subscribers::now(),
				)
			);
			$id = (int) $wpdb->insert_id;
		}

		if ( in_array( $status, GIFM_Subscribers::SUPPRESSED, true ) ) {
			GIFM_Subscribers::suppress( $email, $status );
		}

		// MailPoet scrive «Not In Segment» per chi non ha liste: non è una lista.
		$list = mb_substr( sanitize_text_field( $data['list'] ), 0, 190 );
		if ( ! $id || '' === $list || in_array( strtolower( $list ), array( 'not in segment', 'non in un segmento' ), true ) ) {
			return;
		}
		$list_id = GIFM_Subscribers::list_id( $list );
		if ( '' === $data['list_status'] || 'subscribed' === strtolower( $data['list_status'] ) ) {
			$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . GIFM_Schema::table( 'memberships' ) . ' (list_id, subscriber_id) VALUES (%d, %d)', $list_id, $id ) );
		} else {
			$wpdb->delete(
				GIFM_Schema::table( 'memberships' ),
				array(
					'list_id'       => $list_id,
					'subscriber_id' => $id,
				)
			);
		}
	}
}
