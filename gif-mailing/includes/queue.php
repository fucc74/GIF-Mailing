<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GIFM_Queue {

	const MAX_ATTEMPTS = 3;

	public static function create_campaign( int $list_id, string $subject, string $html, string $template = '', int $posts_count = 0 ): int {
		global $wpdb;
		$wpdb->insert(
			GIFM_Schema::table( 'campaigns' ),
			array(
				'list_id'    => $list_id,
				'subject'    => mb_substr( $subject, 0, 255 ),
				'html'        => $html,
				'template'    => $template,
				'posts_count' => $posts_count,
				'created_at' => GIFM_Subscribers::now(),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/** Copia in bozza: solo il contenuto scritto, senza coda, date o versione congelata. */
	public static function duplicate( int $campaign_id ): int {
		global $wpdb;
		$source = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . GIFM_Schema::table( 'campaigns' ) . " WHERE id = %d AND status <> 'auto' AND auto_key IS NULL", $campaign_id ) );
		return $source ? self::create_campaign( (int) $source->list_id, $source->subject, $source->html, $source->template, (int) $source->posts_count ) : 0;
	}

	/** Una programmata torna in bozza; la data resta, da riconfermare. */
	public static function reopen( int $campaign_id ): bool {
		global $wpdb;
		// La condizione sullo stato evita di riaprirne una che il cron ha appena accodato.
		return 1 === $wpdb->update(
			GIFM_Schema::table( 'campaigns' ),
			array(
				'status'     => 'draft',
				'final_html' => '',
			),
			array(
				'id'     => $campaign_id,
				'status' => 'scheduled',
			)
		);
	}

	/**
	 * Chi riceverebbe: iscritti attivi della lista (0 = tutti), in prova solo gli autorizzati.
	 *
	 * @return array{0:?string,1:array} clausola FROM…WHERE (null se nessuno può ricevere) e parametri
	 */
	private static function audience( int $list_id ): array {
		$sql  = 'FROM ' . GIFM_Schema::table( 'subscribers' ) . ' s ';
		$args = array();
		if ( $list_id ) {
			$sql   .= 'JOIN ' . GIFM_Schema::table( 'memberships' ) . ' m ON m.subscriber_id = s.id AND m.list_id = %d ';
			$args[] = $list_id;
		}
		$sql .= 'LEFT JOIN ' . GIFM_Schema::table( 'suppressions' ) . " x ON x.email = s.email WHERE s.status = 'active' AND x.email IS NULL";
		if ( GIFM_Config::test_mode() ) {
			$allowed = GIFM_Config::test_recipients();
			if ( ! $allowed ) {
				return array( null, array() );
			}
			$sql .= ' AND s.email IN (' . implode( ',', array_fill( 0, count( $allowed ), '%s' ) ) . ')';
			$args = array_merge( $args, $allowed );
		}
		return array( $sql, $args );
	}

	public static function recipients( int $list_id ): int {
		global $wpdb;
		list( $from, $args ) = self::audience( $list_id );
		if ( null === $from ) {
			return 0;
		}
		$query = "SELECT COUNT(*) $from";
		return (int) $wpdb->get_var( $args ? $wpdb->prepare( $query, $args ) : $query );
	}

	/**
	 * Mette in coda i destinatari attivi. In modalità di prova solo quelli autorizzati,
	 * così dopo le prove la stessa campagna può essere accodata per gli altri.
	 * Il vincolo unico (campaign_id, email) impedisce i doppioni.
	 */
	public static function enqueue( int $campaign_id ): int {
		global $wpdb;
		$campaigns = GIFM_Schema::table( 'campaigns' );
		$campaign  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $campaigns WHERE id = %d", $campaign_id ) );
		if ( ! $campaign || 'auto' === $campaign->status ) {
			return 0;
		}
		$list_id = $campaign->list_id;
		// Il contenuto si congela alla prima messa in coda: tutti ricevono lo stesso.
		if ( '' === (string) $campaign->final_html ) {
			$posts = array();
			// Con lo shortcode nel testo l'elenco automatico non serve.
			if ( $campaign->posts_count && ! preg_match( GIFM_Templates::SHORTCODE, $campaign->html ) ) {
				$posts = GIFM_Templates::latest_posts( (int) $campaign->posts_count );
				if ( ! $posts ) {
					return 0; // Meglio rimandare che spedire senza articoli.
				}
			}
			try {
				$final = GIFM_Templates::render( $campaign->template, $campaign->html, $posts );
			} catch ( RuntimeException $e ) {
				error_log( 'GIF Mailing: ' . $e->getMessage() );
				return 0;
			}
			$wpdb->update( $campaigns, array( 'final_html' => $final ), array( 'id' => $campaign_id ) );
		}
		$added = 0;
		list( $from, $args ) = self::audience( (int) $list_id );
		if ( null !== $from ) {
			$added = (int) $wpdb->query(
				$wpdb->prepare(
					'INSERT IGNORE INTO ' . GIFM_Schema::table( 'queue' ) . " (campaign_id, subscriber_id, email, next_attempt_at) SELECT %d, s.id, s.email, %s $from",
					array_merge( array( $campaign_id, GIFM_Subscribers::now() ), $args )
				)
			);
		}
		if ( $added ) {
			$wpdb->update( $campaigns, array( 'status' => 'queued' ), array( 'id' => $campaign_id ) );
		} elseif ( 'scheduled' === $campaign->status ) {
			$wpdb->update( $campaigns, array( 'status' => 'done' ), array( 'id' => $campaign_id ) );
		} elseif ( 'draft' === $campaign->status ) {
			// Nessuno in coda: al prossimo invio gli articoli si rileggono.
			$wpdb->update( $campaigns, array( 'final_html' => '' ), array( 'id' => $campaign_id ) );
		}
		return $added;
	}

	public static function lock_name(): string {
		global $wpdb;
		return 'gifm_' . md5( DB_NAME . $wpdb->prefix );
	}

	/**
	 * Invia un blocco. Il lock MySQL si libera da solo se il processo muore.
	 *
	 * @return array{locked:bool,sent:int,failed:int,skipped:int,error:string}
	 */
	public static function process( ?int $limit = null ): array {
		global $wpdb;
		$report = array(
			'locked'  => false,
			'sent'    => 0,
			'failed'  => 0,
			'skipped' => 0,
			'error'   => '',
		);
		if ( ! GIFM_Config::ses_ready() ) {
			$report['error'] = 'SES non configurato';
			// Senza chiavi la coda resta ferma: va segnalato.
			if ( GIFM_Health::pending() ) {
				GIFM_Health::send_failed( $report['error'] );
			}
			return $report;
		}
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::lock_name() ) ) ) {
			$report['locked'] = true;
			return $report;
		}
		try {
			self::run_batch( $limit ?? GIFM_Config::batch_size(), $report );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) );
		}
		return $report;
	}

	private static function run_batch( int $limit, array &$report ): void {
		global $wpdb;
		$queue     = GIFM_Schema::table( 'queue' );
		$campaigns = GIFM_Schema::table( 'campaigns' );
		$started   = time();

		// Rimasti «in invio» da un'esecuzione interrotta: forse partiti, non si ritentano.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE $queue SET status = 'uncertain', error = 'Esecuzione interrotta' WHERE status = 'sending' AND claimed_at < %s",
				gmdate( 'Y-m-d H:i:s', $started - 900 )
			)
		);

		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $queue WHERE status = 'pending' AND next_attempt_at <= %s ORDER BY id LIMIT %d", GIFM_Subscribers::now(), $limit ) );

		foreach ( $ids as $id ) {
			if ( time() - $started > 45 ) {
				break;
			}
			$claimed = $wpdb->query( $wpdb->prepare( "UPDATE $queue SET status = 'sending', claimed_at = %s WHERE id = %d AND status = 'pending'", GIFM_Subscribers::now(), $id ) );
			if ( 1 !== $claimed ) {
				continue;
			}
			$item       = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $queue WHERE id = %d", $id ) );
			$campaign   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $campaigns WHERE id = %d", $item->campaign_id ) );
			$subscriber = GIFM_Subscribers::find( $item->email );

			// Ricontrollo al momento dell'invio: può essersi disiscritto dopo l'accodamento.
			if ( ! $campaign || ! $subscriber || 'active' !== $subscriber->status
				|| null !== GIFM_Subscribers::suppression_reason( $item->email )
				|| ! GIFM_Config::may_send_to( $item->email ) ) {
				$wpdb->update( $queue, array( 'status' => 'skipped' ), array( 'id' => $id ) );
				++$report['skipped'];
				continue;
			}
			// Automatismo spento dopo l'accodamento.
			$automation = 'auto' === $campaign->status ? strtok( (string) $campaign->auto_key, ':' ) : '';
			if ( $automation && ! GIFM_Automations::enabled( $automation ) ) {
				$wpdb->update( $queue, array( 'status' => 'skipped' ), array( 'id' => $id ) );
				++$report['skipped'];
				continue;
			}
			$vars = (array) json_decode( (string) $item->vars, true );
			$url              = GIFM_Unsubscribe::url( $subscriber->token );
			$source           = '' !== (string) $campaign->final_html ? $campaign->final_html : $campaign->html;
			list( $html, $text ) = self::render( $source, $subscriber->first_name, $url, $vars );
			if ( '1' === (string) $subscriber->tracking ) {
				$track = bin2hex( random_bytes( 16 ) );
				$wpdb->update( $queue, array( 'track' => $track ), array( 'id' => $id ) );
				$html = GIFM_Tracking::decorate( $html, (int) $campaign->id, $track );
			}
			$subject = self::personalize( $campaign->subject, $subscriber->first_name );
			$sent    = GIFM_SES::send( $item->email, $subject, $html, $text, $url, 'auto' === $campaign->status ? GIFM_Config::from_name_auto() : '' );
			$stop             = false;

			switch ( $sent['result'] ) {
				case 'sent':
					$update = array(
						'status'     => 'sent',
						'sent_at'    => GIFM_Subscribers::now(),
						'message_id' => $sent['message_id'],
					);
					++$report['sent'];
					break;
				case 'retry':
					$attempts = $item->attempts + 1;
					$update   = array(
						'status'          => $attempts >= self::MAX_ATTEMPTS ? 'failed' : 'pending',
						'attempts'        => $attempts,
						'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + 300 * $attempts ),
					);
					$stop     = true; // SES chiede di rallentare.
					break;
				case 'fatal':
					$update = array( 'status' => 'pending' );
					$stop   = true;
					break;
				case 'uncertain':
					$update = array( 'status' => 'uncertain' );
					++$report['failed'];
					break;
				default:
					$update = array( 'status' => 'failed' );
					++$report['failed'];
			}
			$wpdb->update( $queue, $update + array( 'error' => $sent['error'] ), array( 'id' => $id ) );
			if ( $stop ) {
				$report['error'] = $sent['error'];
				break;
			}
			usleep( (int) ( 1000000 / GIFM_Config::rate_per_second() ) );
		}

		$wpdb->query( "UPDATE $campaigns c SET c.status = 'done' WHERE c.status = 'queued' AND NOT EXISTS (SELECT 1 FROM $queue q WHERE q.campaign_id = c.id AND q.status IN ('pending','sending'))" );
	}

	/** Senza nome non resta «Ciao ,»: sparisce anche lo spazio (e l'eventuale virgola) prima. */
	private static function personalize( string $text, string $first_name ): string {
		return '' === $first_name
			? preg_replace( '/,?\s*\{\{nome\}\}/', '', $text )
			: str_replace( '{{nome}}', $first_name, $text );
	}

	/** @return array{0:string,1:string} HTML e testo semplice, sempre con il link di disiscrizione */
	public static function render( string $html, string $first_name, string $url, array $vars = array() ): array {
		if ( false === strpos( $html, '{{unsubscribe_url}}' ) ) {
			$footer = '<p style="font-size:12px;color:#666"><a href="{{unsubscribe_url}}">Disiscriviti</a></p>';
			$pos    = strripos( $html, '</body>' );
			$html   = false === $pos ? $html . $footer : substr_replace( $html, $footer, $pos, 0 );
		}
		if ( '' === $first_name ) {
			$html = self::personalize( $html, '' );
		}
		$products = '';
		foreach ( (array) ( $vars['prodotti'] ?? array() ) as $name ) {
			$products .= '<li>' . esc_html( $name ) . '</li>';
		}
		$coupon = (string) ( $vars['coupon'] ?? '' );
		$html   = strtr(
			$html,
			array(
				'{{prodotti}}'      => $products ? "<ul>$products</ul>" : '',
				'{{link_carrello}}' => esc_url( (string) ( $vars['link_carrello'] ?? home_url( '/' ) ) ),
				'{{coupon}}'        => $coupon ? 'Il tuo codice sconto: <strong>' . esc_html( $coupon ) . '</strong>' : '',
				'{{unsubscribe_url}}' => esc_url( $url ),
				'{{nome}}'            => esc_html( $first_name ),
			)
		);
		$text = preg_replace( '#<(style|script|head)\b.*?</\1>#is', '', $html );
		$text = preg_replace( '#<a\b[^>]*>\s*<img\b[^>]*>\s*</a>#is', '', $text );
		$text = preg_replace( '#<a\b[^>]*href=(["\'])(.*?)\1[^>]*>(.*?)</a>#is', '$3 ($2)', $text );
		$text = preg_replace( '#<br\s*/?>|</(p|div|h[1-6]|li|tr)>#i', "\n", $text );
		$text = trim( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		return array( $html, $text );
	}
}
