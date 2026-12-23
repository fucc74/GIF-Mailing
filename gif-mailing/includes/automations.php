<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ogni automatismo crea una campagna «auto» con chiave unica e usa la stessa coda:
 * il vincolo (campaign_id, email) impedisce i doppioni. Tutti spenti di default.
 */
class GIFM_Automations {

	const OPTION  = 'gifm_automations';
	const EXPIRED = 'gifm_expired';

	/** Oltre questo ritardo una campagna programmata non parte più da sola. */
	const MAX_DELAY = DAY_IN_SECONDS;

	/** label, oggetto, testo, ore di ritardo, [etichetta parametro, valore] */
	public static function definitions(): array {
		return array(
			'welcome'        => array( 'Benvenuto', 'Benvenuto, {{nome}}', "Grazie per esserti iscritto.\n\n{{coupon}}", 0, array( 'Sconto coupon % (0 = nessun coupon)', '0' ) ),
			'abandoned_cart' => array( 'Carrello abbandonato', 'Hai lasciato qualcosa nel carrello', "Ciao {{nome}},\n\n{{prodotti}}\n\n<a href=\"{{link_carrello}}\">Torna al carrello</a>", 3, null ),
			'first_purchase' => array( 'Dopo il primo acquisto', 'Grazie per il tuo acquisto', "Ciao {{nome}}, grazie.\n\nSe ti va, lascia una recensione.", 72, null ),
			'category'       => array( 'Acquisto da una categoria', 'Potrebbe interessarti anche', 'Ciao {{nome}},', 168, array( 'Slug della categoria prodotto', '' ) ),
			'loyal'          => array( 'Cliente fedele', 'Grazie, {{nome}}', 'Sei tra i nostri lettori più affezionati.', 24, array( 'Numero di ordini', '3' ) ),
			'lapsed'         => array( 'Non compra da tempo', 'È un po\' che non ci vediamo', 'Ciao {{nome}}, ci sono novità nel negozio.', 0, array( 'Giorni dall\'ultimo ordine', '180' ) ),
			'anniversary'    => array( 'Anniversario di iscrizione', 'Un anno insieme', 'Ciao {{nome}}, grazie di essere ancora con noi.', 0, null ),
			'wp_user'        => array( 'Nuovo utente WordPress (solo se già iscritto)', 'Il tuo account è pronto', 'Ciao {{nome}}, benvenuto.', 0, null ),
			'reactivation'   => array( 'Riattivazione (chi ha il tracciamento attivo)', 'Vuoi ancora ricevere le nostre email?', "Ciao {{nome}},\n\nse vuoi continuare, <a href=\"" . GIFM_Config::site_url() . "\">clicca qui</a>.", 0, array( 'Mesi senza aperture né clic', '6' ) ),
			'digest'         => array( 'Notifica nuovi articoli (settimanale)', 'Gli ultimi articoli', 'Ecco cosa abbiamo pubblicato.', 0, array( 'Giorno (1 = lunedì) e ora, es. 5 9', '5 9' ) ),
		);
	}

	public static function settings( string $key ): array {
		$def      = self::definitions()[ $key ];
		$saved    = get_option( self::OPTION, array() );
		$settings = array_merge(
			array(
				'enabled'     => false,
				'subject'     => $def[1],
				'body'        => $def[2],
				'delay_hours' => $def[3],
				'value'       => $def[4][1] ?? '',
				'coupon_days' => 30,
			),
			$saved[ $key ] ?? array()
		);
		if ( ! isset( $settings['steps'] ) ) {
			$settings['steps'] = self::default_steps( $key, $settings );
		}
		return $settings;
	}

	/** Schema di partenza. Gli id sono fissi finché non si salva. */
	private static function default_steps( string $key, array $s ): array {
		$steps = array();
		// Per il carrello il ritardo è un parametro dell'evento, non un blocco.
		$delay = 'abandoned_cart' === $key ? 0 : (int) $s['delay_hours'];
		if ( $delay ) {
			$steps[] = array(
				'id'     => 'wait0001',
				'type'   => 'wait',
				'amount' => 0 === $delay % 24 ? $delay / 24 : $delay,
				'unit'   => 0 === $delay % 24 ? 'days' : 'hours',
			);
		}
		if ( 'welcome' === $key && (int) $s['value'] > 0 ) {
			$steps[] = array(
				'id'      => 'coup0001',
				'type'    => 'coupon',
				'percent' => (int) $s['value'],
				'days'    => (int) $s['coupon_days'],
			);
		}
		$steps[] = array(
			'id'      => 'mail0001',
			'type'    => 'email',
			'subject' => $s['subject'],
			'body'    => 'welcome' === $key && (int) $s['value'] <= 0 ? trim( str_replace( '{{coupon}}', '', $s['body'] ) ) : $s['body'],
		);
		return $steps;
	}

	public static function save( string $key, array $settings ): void {
		$saved = (array) get_option( self::OPTION, array() );
		// Si salva solo quello che è stato scelto: lo schema di partenza non va congelato.
		$saved[ $key ] = array_merge( $saved[ $key ] ?? array(), $settings );
		update_option( self::OPTION, $saved, false );
	}

	/**
	 * Riga dell'elenco: stato dello schema e numeri d'uso.
	 *
	 * @return array{content:string,subject:string,starts:int,sent:int,opened:int,clicked:int}
	 */
	public static function summary( string $key ): array {
		global $wpdb;
		$settings = self::settings( $key );
		$mails    = 'digest' === $key ? array( $settings ) : self::emails_in_order( $settings['steps'] );
		$full  = array_values( array_filter( $mails, static fn( $m ) => '' !== $m['subject'] && '' !== trim( $m['body'] ) ) );
		$saved = (array) get_option( self::OPTION, array() );
		$mine  = isset( $saved[ $key ]['steps'] ) || isset( $saved[ $key ]['body'] );
		$q     = GIFM_Schema::table( 'queue' );
		$c     = GIFM_Schema::table( 'campaigns' );
		$like  = $wpdb->esc_like( "$key:" ) . '%';
		$stats = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS sent, COUNT(q.opened_at) AS opened, COUNT(q.clicked_at) AS clicked FROM $q q JOIN $c c ON c.id = q.campaign_id WHERE q.status = 'sent' AND c.auto_key LIKE %s", $like ) );
		$starts = 'digest' === $key
			? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $c WHERE auto_key LIKE %s", $like ) )
			: (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . GIFM_Schema::table( 'runs' ) . ' WHERE automation = %s', $key ) );
		return array(
			'content' => ! $full ? 'vuota' : ( $mine ? 'tua' : 'predefinita' ) . ', ' . count( $full ) . ' email',
			'subject' => $full[0]['subject'] ?? '',
			'starts'  => $starts,
			'sent'    => (int) $stats->sent,
			'opened'  => (int) $stats->opened,
			'clicked' => (int) $stats->clicked,
		);
	}

	private static function emails_in_order( array $steps ): array {
		$mails = array();
		foreach ( $steps as $step ) {
			if ( 'email' === $step['type'] ) {
				$mails[] = $step;
			} elseif ( 'condition' === $step['type'] ) {
				$mails = array_merge( $mails, self::emails_in_order( $step['yes'] ), self::emails_in_order( $step['no'] ) );
			}
		}
		return $mails;
	}

	public static function enabled( string $key ): bool {
		return isset( self::definitions()[ $key ] ) && (bool) self::settings( $key )['enabled'];
	}

	/** Avvia l'automazione per un iscritto attivo. */
	public static function trigger( string $key, string $email, array $vars = array(), string $occurrence = '' ): bool {
		if ( ! self::enabled( $key ) ) {
			return false;
		}
		$email      = GIFM_Subscribers::normalize_email( $email );
		$subscriber = '' === $email ? null : GIFM_Subscribers::find( $email );
		if ( ! $subscriber || 'active' !== $subscriber->status || null !== GIFM_Subscribers::suppression_reason( $email )
			|| ! GIFM_Config::may_send_to( $email ) ) {
			return false;
		}
		return GIFM_Flow::start( $key, $occurrence, $subscriber, self::settings( $key )['steps'], $vars );
	}

	/** Coupon nuovo, personale e monouso: quelli esistenti non si toccano. */
	public static function create_coupon( string $email, int $percent, int $days ): string {
		if ( ! class_exists( 'WC_Coupon' ) || $percent < 1 || $percent > 90 ) {
			return '';
		}
		$code   = 'benvenuto-' . bin2hex( random_bytes( 4 ) );
		$coupon = new WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( $percent );
		$coupon->set_usage_limit( 1 );
		$coupon->set_individual_use( true );
		$coupon->set_email_restrictions( array( $email ) );
		$coupon->set_date_expires( time() + max( 1, $days ) * DAY_IN_SECONDS );
		return $coupon->save() ? strtoupper( $code ) : '';
	}

	private static function rome(): DateTimeImmutable {
		return new DateTimeImmutable( 'now', new DateTimeZone( 'Europe/Rome' ) );
	}

	/** Chiamata dal cron prima dell'invio. Ogni parte è isolata dalle altre. */
	public static function run(): void {
		foreach ( array( 'scheduled', 'carts', 'backfill', 'daily', 'digest', 'flows' ) as $job ) {
			try {
				self::{"run_$job"}();
			} catch ( \Throwable $e ) {
				error_log( "GIF Mailing ($job): " . $e->getMessage() );
			}
		}
	}

	private static function run_flows(): void {
		GIFM_Flow::run_due();
	}

	private static function run_scheduled(): void {
		global $wpdb;
		$table = GIFM_Schema::table( 'campaigns' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, subject, scheduled_at FROM $table WHERE status = 'scheduled' AND scheduled_at <= %s", GIFM_Subscribers::now() ) );
		foreach ( $rows as $row ) {
			if ( strtotime( $row->scheduled_at . ' UTC' ) < time() - self::MAX_DELAY ) {
				self::expire( $row );
			} else {
				GIFM_Queue::enqueue( (int) $row->id );
			}
		}
	}

	/** Torna in bozza, senza coda, e resta un avviso per l'amministratore. */
	private static function expire( object $row ): void {
		global $wpdb;
		$back = $wpdb->update(
			GIFM_Schema::table( 'campaigns' ),
			array(
				'status'     => 'draft',
				'final_html' => '',
			),
			array(
				'id'     => $row->id,
				'status' => 'scheduled',
			)
		);
		if ( $back ) {
			$expired             = (array) get_option( self::EXPIRED, array() );
			$expired[ $row->id ] = $row->scheduled_at;
			update_option( self::EXPIRED, $expired, false );
		}
	}

	/**
	 * Campagne scadute ancora ferme in bozza.
	 *
	 * @return object[] id, subject, scheduled_at (UTC)
	 */
	public static function expired(): array {
		global $wpdb;
		$expired = (array) get_option( self::EXPIRED, array() );
		if ( ! $expired ) {
			return array();
		}
		$ids  = array_map( 'intval', array_keys( $expired ) );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, subject FROM ' . GIFM_Schema::table( 'campaigns' ) . " WHERE status = 'draft' AND id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				$ids
			)
		);
		foreach ( $rows as $row ) {
			$row->scheduled_at = $expired[ $row->id ];
		}
		// Riprogrammate, inviate o cancellate escono dall'elenco.
		if ( count( $rows ) !== count( $expired ) ) {
			update_option( self::EXPIRED, array_column( $rows, 'scheduled_at', 'id' ), false );
		}
		return $rows;
	}

	public static function dismiss_expired( int $campaign_id ): void {
		$expired = (array) get_option( self::EXPIRED, array() );
		unset( $expired[ $campaign_id ] );
		update_option( self::EXPIRED, $expired, false );
	}

	private static function run_carts(): void {
		global $wpdb;
		if ( ! self::enabled( 'abandoned_cart' ) ) {
			return;
		}
		$table = GIFM_Schema::table( 'carts' );
		$delay = max( 1, (int) self::settings( 'abandoned_cart' )['delay_hours'] );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE updated_at <= %s LIMIT 100", gmdate( 'Y-m-d H:i:s', time() - $delay * HOUR_IN_SECONDS ) ) );
		$link  = function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/' );
		// Al massimo un percorso a settimana per indirizzo.
		foreach ( $rows as $row ) {
			self::trigger(
				'abandoned_cart',
				$row->email,
				array(
					'prodotti'      => (array) json_decode( $row->items, true ),
					'link_carrello' => $link,
				),
				self::rome()->format( 'o-\WW' )
			);
			$wpdb->delete( $table, array( 'email' => $row->email ) );
		}
	}

	/** Recupera dagli ordini storici numero e data dell'ultimo acquisto, pochi per volta. */
	private static function run_backfill(): void {
		global $wpdb;
		if ( ! function_exists( 'wc_get_orders' ) || ! ( self::enabled( 'lapsed' ) || self::enabled( 'loyal' ) ) ) {
			return;
		}
		$emails = $wpdb->get_col( 'SELECT email FROM ' . GIFM_Schema::table( 'subscribers' ) . " WHERE orders_checked_at IS NULL AND status = 'active' LIMIT 50" );
		foreach ( $emails as $email ) {
			GIFM_Woo::refresh_stats( $email );
		}
	}

	private static function run_daily(): void {
		global $wpdb;
		$now = self::rome();
		if ( (int) $now->format( 'G' ) < 9 || get_option( 'gifm_daily' ) === $now->format( 'Y-m-d' ) ) {
			return;
		}
		update_option( 'gifm_daily', $now->format( 'Y-m-d' ), false );
		$table = GIFM_Schema::table( 'subscribers' );

		if ( self::enabled( 'anniversary' ) ) {
			$emails = $wpdb->get_col( $wpdb->prepare( "SELECT email FROM $table WHERE status = 'active' AND DATE_FORMAT(consent_at, '%%m-%%d') = %s AND YEAR(consent_at) < %d", $now->format( 'm-d' ), $now->format( 'Y' ) ) );
			foreach ( $emails as $email ) {
				self::trigger( 'anniversary', $email, array(), $now->format( 'Y' ) );
			}
		}
		if ( self::enabled( 'lapsed' ) ) {
			$days   = max( 30, (int) self::settings( 'lapsed' )['value'] );
			$emails = $wpdb->get_col( $wpdb->prepare( "SELECT email FROM $table WHERE status = 'active' AND last_order_at < %s", gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
			foreach ( $emails as $email ) {
				// Una volta per periodo di inattività: riparte solo dopo un nuovo ordine.
				self::trigger( 'lapsed', $email, array(), (string) $wpdb->get_var( $wpdb->prepare( "SELECT last_order_at FROM $table WHERE email = %s", $email ) ) );
			}
		}
		if ( self::enabled( 'reactivation' ) ) {
			self::reactivation();
		}
	}

	/** Solo chi ha il tracciamento: degli altri non si sa se leggono. */
	private static function reactivation(): void {
		global $wpdb;
		$s      = GIFM_Schema::table( 'subscribers' );
		$q      = GIFM_Schema::table( 'queue' );
		$c      = GIFM_Schema::table( 'campaigns' );
		$months = max( 3, (int) self::settings( 'reactivation' )['value'] );
		$since  = gmdate( 'Y-m-d H:i:s', time() - $months * 30 * DAY_IN_SECONDS );

		// Chi non ha reagito al richiamo dopo 30 giorni diventa inattivo.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE $s s JOIN $q q ON q.email = s.email JOIN $c c ON c.id = q.campaign_id
				SET s.status = 'inactive'
				WHERE s.status = 'active' AND s.tracking = 1 AND c.auto_key LIKE 'reactivation%%' AND q.status = 'sent'
				AND q.sent_at < %s AND NOT EXISTS (SELECT 1 FROM $q x WHERE x.email = s.email AND (x.opened_at >= q.sent_at OR x.clicked_at >= q.sent_at))",
				gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS )
			)
		);
		// Almeno 4 email ricevute nel periodo, nessuna aperta.
		$emails = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT s.email FROM $s s JOIN $q q ON q.email = s.email
				WHERE s.status = 'active' AND s.tracking = 1 AND q.status = 'sent' AND q.sent_at >= %s
				GROUP BY s.email HAVING COUNT(*) >= 4 AND SUM(q.opened_at IS NOT NULL OR q.clicked_at IS NOT NULL) = 0",
				$since
			)
		);
		foreach ( $emails as $email ) {
			// Una volta finché non torna ad aprire o cliccare.
			$seen = $wpdb->get_var( $wpdb->prepare( "SELECT MAX(GREATEST(COALESCE(opened_at, clicked_at), COALESCE(clicked_at, opened_at))) FROM $q WHERE email = %s", $email ) );
			self::trigger( 'reactivation', $email, array(), $seen ?: 'mai' );
		}
	}

	private static function run_digest(): void {
		global $wpdb;
		if ( ! self::enabled( 'digest' ) ) {
			return;
		}
		$settings           = self::settings( 'digest' );
		list( $day, $hour ) = array_pad( array_map( 'intval', preg_split( '/\s+/', trim( $settings['value'] ) ) ), 2, 9 );
		$now                = self::rome();
		if ( (int) $now->format( 'N' ) !== $day || (int) $now->format( 'G' ) < $hour ) {
			return;
		}
		$key   = 'digest:' . $now->format( 'o-\WW' );
		$table = GIFM_Schema::table( 'campaigns' );
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE auto_key = %s", $key ) ) ) {
			return;
		}
		$last  = (string) get_option( 'gifm_digest_last', gmdate( 'Y-m-d\TH:i:s', time() - 7 * DAY_IN_SECONDS ) );
		$posts = array_values( array_filter( GIFM_Templates::latest_posts( 5 ), static fn( $p ) => $p['date'] > $last ) );
		if ( ! $posts ) {
			return;
		}
		$wpdb->insert(
			$table,
			array(
				'list_id'    => 0,
				'subject'    => $settings['subject'],
				'html'       => $settings['body'],
				'final_html' => GIFM_Templates::render( 'newsletter', $settings['body'], $posts ),
				'auto_key'   => $key,
				'created_at' => GIFM_Subscribers::now(),
			)
		);
		if ( GIFM_Queue::enqueue( (int) $wpdb->insert_id ) ) {
			update_option( 'gifm_digest_last', max( array_column( $posts, 'date' ) ), false );
		}
	}
}
