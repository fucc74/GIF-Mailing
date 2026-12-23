<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Automazioni a blocchi. Lo schema è un albero (le condizioni hanno i rami yes/no);
 * ogni iscritto ha un «percorso» che ricorda il prossimo blocco da eseguire.
 * I doppioni sono impediti dal database: un percorso per evento, una riga di coda per blocco email.
 */
class GIFM_Flow {

	const MAX_BLOCKS = 40;
	const MAX_DEPTH  = 4;

	const TRIGGERS = array(
		'welcome'        => 'Iscrizione confermata',
		'abandoned_cart' => 'Carrello abbandonato',
		'first_purchase' => 'Primo acquisto',
		'category'       => 'Acquisto da una categoria',
		'loyal'          => 'Cliente fedele (numero di ordini)',
		'lapsed'         => 'Non compra da tempo',
		'anniversary'    => 'Anniversario di iscrizione',
		'wp_user'        => 'Nuovo utente WordPress',
		'reactivation'   => 'Non apre da mesi',
	);

	const CONDITIONS = array(
		'bought_since'    => 'Ha comprato dopo l\'inizio',
		'bought_product'  => 'Ha comprato il prodotto (ID)',
		'bought_category' => 'Ha comprato dalla categoria (slug)',
		'orders_min'      => 'Ha fatto almeno N ordini',
		'in_list'         => 'È nella lista (nome)',
		'opened'          => 'Ha aperto l\'email precedente',
		'clicked'         => 'Ha cliccato l\'email precedente',
	);

	public static function new_id(): string {
		return bin2hex( random_bytes( 4 ) );
	}

	/** Ripulisce quello che arriva dal browser: solo tipi e campi previsti. */
	public static function sanitize( $steps, bool $trusted_html, int $depth = 0, array &$seen = array() ): array {
		$clean = array();
		foreach ( is_array( $steps ) ? $steps : array() as $step ) {
			if ( ! is_array( $step ) || count( $seen ) >= self::MAX_BLOCKS ) {
				continue;
			}
			$get  = static fn( string $k ): string => isset( $step[ $k ] ) && is_scalar( $step[ $k ] ) ? (string) $step[ $k ] : '';
			$type = $get( 'type' );
			$id   = preg_match( '/^[a-z0-9]{4,16}$/', $get( 'id' ) ) && ! isset( $seen[ $get( 'id' ) ] ) ? $get( 'id' ) : self::new_id();
			$item = array(
				'id'   => $id,
				'type' => $type,
			);
			switch ( $type ) {
				case 'email':
					$item['subject'] = mb_substr( sanitize_text_field( $get( 'subject' ) ), 0, 255 );
					$item['body']    = $trusted_html ? $get( 'body' ) : wp_kses_post( $get( 'body' ) );
					break;
				case 'wait':
					$item['amount'] = max( 1, min( 365, (int) $get( 'amount' ) ) );
					$item['unit']   = 'days' === $get( 'unit' ) ? 'days' : 'hours';
					break;
				case 'coupon':
					$item['percent'] = max( 1, min( 90, (int) $get( 'percent' ) ) );
					$item['days']    = max( 1, min( 365, (int) $get( 'days' ) ) );
					break;
				case 'list':
					$item['do']   = 'remove' === $get( 'do' ) ? 'remove' : 'add';
					$item['list'] = mb_substr( sanitize_text_field( $get( 'list' ) ), 0, 190 );
					break;
				case 'condition':
					if ( $depth >= self::MAX_DEPTH ) {
						continue 2;
					}
					$item['test']  = isset( self::CONDITIONS[ $get( 'test' ) ] ) ? $get( 'test' ) : 'bought_since';
					$item['value'] = sanitize_text_field( $get( 'value' ) );
					break;
				case 'end':
					break;
				default:
					continue 2;
			}
			$seen[ $id ] = true;
			if ( 'condition' === $type ) {
				$item['yes'] = self::sanitize( $step['yes'] ?? array(), $trusted_html, $depth + 1, $seen );
				$item['no']  = self::sanitize( $step['no'] ?? array(), $trusted_html, $depth + 1, $seen );
			}
			$clean[] = $item;
		}
		return $clean;
	}

	/** Appiattisce l'albero: per ogni blocco quale viene dopo. */
	public static function index( array $steps, ?string $after = null, array &$map = array() ): array {
		foreach ( $steps as $i => $step ) {
			$next = isset( $steps[ $i + 1 ] ) ? $steps[ $i + 1 ]['id'] : $after;
			$node = array(
				'step' => $step,
				'next' => $next,
			);
			if ( 'condition' === $step['type'] ) {
				$node['yes'] = $step['yes'] ? $step['yes'][0]['id'] : $next;
				$node['no']  = $step['no'] ? $step['no'][0]['id'] : $next;
				self::index( $step['yes'], $next, $map );
				self::index( $step['no'], $next, $map );
			}
			$map[ $step['id'] ] = $node;
		}
		return $map;
	}

	/** Problemi da segnalare al salvataggio. */
	public static function warnings( array $steps, bool $has_coupon = false ): array {
		$warnings = array();
		foreach ( $steps as $step ) {
			if ( 'coupon' === $step['type'] ) {
				$has_coupon = true;
			} elseif ( 'email' === $step['type'] ) {
				if ( '' === $step['subject'] || '' === trim( $step['body'] ) ) {
					$warnings[] = 'un\'email è senza oggetto o testo (non verrà inviata)';
				}
				if ( ! $has_coupon && false !== strpos( $step['body'], '{{coupon}}' ) ) {
					$warnings[] = 'un\'email usa {{coupon}} senza un blocco «Crea coupon» prima';
				}
			} elseif ( 'condition' === $step['type'] ) {
				$warnings = array_merge( $warnings, self::warnings( $step['yes'], $has_coupon ), self::warnings( $step['no'], $has_coupon ) );
			}
		}
		return array_values( array_unique( $warnings ) );
	}

	/** Avvia il percorso (una sola volta per evento) ed esegue subito quello che può. */
	public static function start( string $key, string $occurrence, object $subscriber, array $steps, array $vars ): bool {
		global $wpdb;
		if ( ! $steps ) {
			return false;
		}
		$table = GIFM_Schema::table( 'runs' );
		$new   = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO $table (automation, occurrence, subscriber_id, email, step_id, next_at, vars, started_at) VALUES (%s, %s, %d, %s, %s, %s, %s, %s)",
				$key,
				mb_substr( $occurrence, 0, 60 ),
				$subscriber->id,
				$subscriber->email,
				$steps[0]['id'],
				GIFM_Subscribers::now(),
				wp_json_encode( $vars ),
				GIFM_Subscribers::now()
			)
		);
		if ( 1 !== $new ) {
			return false;
		}
		self::advance( (int) $wpdb->insert_id );
		return true;
	}

	/** Chiamata dal cron. */
	public static function run_due(): void {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . GIFM_Schema::table( 'runs' ) . " WHERE status = 'active' AND next_at <= %s ORDER BY next_at LIMIT 200", GIFM_Subscribers::now() ) );
		foreach ( $ids as $id ) {
			try {
				self::advance( (int) $id );
			} catch ( \Throwable $e ) {
				error_log( 'GIF Mailing: ' . $e->getMessage() );
			}
		}
	}

	public static function stop( string $key, string $email ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . GIFM_Schema::table( 'runs' ) . " SET status = 'stopped' WHERE automation = %s AND email = %s AND status = 'active'", $key, $email ) );
	}

	/** Ferma il percorso; se non aveva ancora spedito nulla lo toglie, così potrà ripartire. */
	public static function cancel( string $key, string $email ): void {
		global $wpdb;
		$table = GIFM_Schema::table( 'runs' );
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT id, vars FROM $table WHERE automation = %s AND email = %s", $key, $email ) ) as $run ) {
			if ( false === strpos( (string) $run->vars, 'last_campaign' ) ) {
				$wpdb->delete( $table, array( 'id' => $run->id ) );
			} else {
				$wpdb->update( $table, array( 'status' => 'stopped' ), array( 'id' => $run->id ) );
			}
		}
	}

	private static function advance( int $run_id ): void {
		global $wpdb;
		$table = GIFM_Schema::table( 'runs' );
		$lock  = 'gifm_r_' . md5( DB_NAME . $wpdb->prefix . $run_id );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return;
		}
		try {
			$run = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d AND status = 'active' AND next_at <= %s", $run_id, GIFM_Subscribers::now() ) );
			if ( ! $run ) {
				return;
			}
			$subscriber = GIFM_Subscribers::find( $run->email );
			if ( ! GIFM_Automations::enabled( $run->automation ) || ! $subscriber || 'active' !== $subscriber->status
				|| null !== GIFM_Subscribers::suppression_reason( $run->email ) || ! GIFM_Config::may_send_to( $run->email ) ) {
				$wpdb->update( $table, array( 'status' => 'stopped' ), array( 'id' => $run_id ) );
				return;
			}
			$map   = self::index( GIFM_Automations::settings( $run->automation )['steps'] );
			$vars  = (array) json_decode( (string) $run->vars, true );
			$at    = $run->step_id;
			$state = 'done';
			$next  = GIFM_Subscribers::now();
			for ( $i = 0; $i <= self::MAX_BLOCKS && null !== $at; $i++ ) {
				if ( ! isset( $map[ $at ] ) ) {
					$state = 'stopped'; // Blocco tolto dallo schema.
					break;
				}
				$node = $map[ $at ];
				$step = $node['step'];
				$here = $at;
				$at   = $node['next'];
				if ( 'end' === $step['type'] ) {
					break;
				}
				if ( 'wait' === $step['type'] ) {
					if ( null !== $at ) {
						$state = 'active';
						$next  = gmdate( 'Y-m-d H:i:s', time() + $step['amount'] * ( 'days' === $step['unit'] ? DAY_IN_SECONDS : HOUR_IN_SECONDS ) );
					}
					break;
				}
				if ( 'email' === $step['type'] ) {
					try {
						$campaign = self::queue_email( $run, $step, $subscriber, $vars );
					} catch ( \Throwable $e ) {
						// Libri o articoli non disponibili: si riprova tra un'ora, con lo stesso coupon.
						error_log( 'GIF Mailing: ' . $e->getMessage() );
						$vars['retries'] = (int) ( $vars['retries'] ?? 0 ) + 1;
						$state           = $vars['retries'] >= 48 ? 'failed' : 'active';
						$next            = gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS );
						$at              = $here;
						break;
					}
					unset( $vars['retries'] );
					if ( $campaign ) {
						$vars['last_campaign'] = $campaign;
					}
				} elseif ( 'coupon' === $step['type'] ) {
					$vars['coupon'] = GIFM_Automations::create_coupon( $run->email, $step['percent'], $step['days'] );
					if ( '' === $vars['coupon'] ) {
						$state = 'failed'; // Meglio fermarsi che promettere uno sconto che non c'è.
						break;
					}
				} elseif ( 'list' === $step['type'] && '' !== $step['list'] ) {
					$row = array(
						'list_id'       => GIFM_Subscribers::list_id( $step['list'] ),
						'subscriber_id' => $subscriber->id,
					);
					if ( 'add' === $step['do'] ) {
						$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . GIFM_Schema::table( 'memberships' ) . ' (list_id, subscriber_id) VALUES (%d, %d)', $row['list_id'], $row['subscriber_id'] ) );
					} else {
						$wpdb->delete( GIFM_Schema::table( 'memberships' ), $row );
					}
				} elseif ( 'condition' === $step['type'] ) {
					$at = self::test( $step, $run, $subscriber, $vars ) ? $node['yes'] : $node['no'];
				}
				// Si salva dopo ogni blocco: se qualcosa si rompe non si rifà ciò che è fatto.
				$wpdb->update(
					$table,
					array(
						'step_id' => (string) $at,
						'vars'    => wp_json_encode( $vars ),
					),
					array( 'id' => $run_id )
				);
			}
			$wpdb->update(
				$table,
				array(
					'status'  => $state,
					'step_id' => (string) $at,
					'next_at' => $next,
					'vars'    => wp_json_encode( $vars ),
				),
				array( 'id' => $run_id )
			);
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/** @return int id della campagna del blocco, 0 se l'email è incompleta */
	private static function queue_email( object $run, array $step, object $subscriber, array $vars ): int {
		global $wpdb;
		if ( '' === $step['subject'] || '' === trim( $step['body'] ) ) {
			return 0;
		}
		$table    = GIFM_Schema::table( 'campaigns' );
		$auto_key = implode( ':', array( $run->automation, '' === $run->occurrence ? '-' : md5( $run->occurrence ), $step['id'] ) );
		$html     = GIFM_Templates::render( 'semplice', $step['body'] );
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $table (list_id, subject, html, final_html, status, auto_key, created_at) VALUES (0, %s, '', '', 'auto', %s, %s)", $step['subject'], $auto_key, GIFM_Subscribers::now() ) );
		$wpdb->update(
			$table,
			array(
				'subject'    => $step['subject'],
				'html'       => $step['body'],
				'final_html' => $html,
			),
			array( 'auto_key' => $auto_key )
		);
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE auto_key = %s", $auto_key ) );
		unset( $vars['last_campaign'] );
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . GIFM_Schema::table( 'queue' ) . ' (campaign_id, subscriber_id, email, next_attempt_at, vars) VALUES (%d, %d, %s, %s, %s)', $id, $subscriber->id, $run->email, GIFM_Subscribers::now(), wp_json_encode( $vars ) ) );
		return $id;
	}

	private static function test( array $step, object $run, object $subscriber, array $vars ): bool {
		global $wpdb;
		$value = trim( $step['value'] );
		switch ( $step['test'] ) {
			case 'in_list':
				return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . GIFM_Schema::table( 'memberships' ) . ' m JOIN ' . GIFM_Schema::table( 'lists' ) . ' l ON l.id = m.list_id WHERE m.subscriber_id = %d AND l.name = %s', $subscriber->id, $value ) );
			case 'opened':
			case 'clicked':
				// Senza consenso al tracciamento non si sa: la risposta è «No».
				$column = 'opened' === $step['test'] ? 'opened_at' : 'clicked_at';
				return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . GIFM_Schema::table( 'queue' ) . " WHERE campaign_id = %d AND email = %s AND $column IS NOT NULL", (int) ( $vars['last_campaign'] ?? 0 ), $run->email ) );
		}
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return false;
		}
		$query = array(
			'billing_email' => $run->email,
			'status'        => GIFM_Woo::PAID,
			'limit'         => 100,
		);
		if ( 'bought_since' === $step['test'] ) {
			$query['date_created'] = '>=' . strtotime( $run->started_at . ' UTC' );
		}
		$orders = wc_get_orders( $query );
		if ( 'bought_since' === $step['test'] ) {
			return (bool) $orders;
		}
		if ( 'orders_min' === $step['test'] ) {
			return count( $orders ) >= max( 1, (int) $value );
		}
		foreach ( $orders as $order ) {
			foreach ( $order->get_items() as $item ) {
				if ( 'bought_product' === $step['test'] ? (int) $value === (int) $item->get_product_id() : has_term( sanitize_title( $value ), 'product_cat', $item->get_product_id() ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
