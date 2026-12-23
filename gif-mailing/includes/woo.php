<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Agganci a WooCommerce. Qualsiasi errore viene assorbito: il checkout non si ferma mai. */
class GIFM_Woo {

	const PAID = array( 'processing', 'completed' );

	const FIELD = 'gif-mailing/newsletter';

	public static function register(): void {
		add_action( 'woocommerce_init', array( self::class, 'checkout_field' ) );
		add_action( 'gifm_checkout_signup', array( self::class, 'checkout_signup' ), 10, 4 );
		$hooks = array(
			'woocommerce_cart_updated'                              => 'capture_cart',
			'woocommerce_store_api_cart_update_customer_from_request' => 'capture_cart',
			'woocommerce_store_api_checkout_order_processed'        => 'checkout_optin',
			'woocommerce_order_status_on-hold'                      => 'order_placed',
			'woocommerce_order_status_processing'                   => 'order_paid',
			'woocommerce_order_status_completed'                    => 'order_paid',
			'woocommerce_order_status_refunded'                     => 'order_reverted',
			'woocommerce_order_status_cancelled'                    => 'order_reverted',
			'user_register'                                         => 'user_registered',
		);
		foreach ( $hooks as $hook => $method ) {
			add_action(
				$hook,
				static function ( $arg = null ) use ( $method ) {
					try {
						self::$method( $arg );
					} catch ( \Throwable $e ) {
						error_log( 'GIF Mailing: ' . $e->getMessage() );
					}
				},
				20
			);
		}
	}

	/** Salva il carrello solo per chi è già iscritto (quindi ha dato il consenso). */
	public static function capture_cart(): void {
		if ( ! GIFM_Automations::enabled( 'abandoned_cart' ) || ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->customer ) {
			return;
		}
		$email = WC()->customer->get_billing_email();
		if ( ! $email && is_user_logged_in() ) {
			$email = wp_get_current_user()->user_email;
		}
		$names = array();
		foreach ( WC()->cart->get_cart() as $item ) {
			$names[] = $item['data']->get_name();
		}
		self::save_cart( (string) $email, $names );
	}

	public static function save_cart( string $email, array $names ): void {
		global $wpdb;
		$email = GIFM_Subscribers::normalize_email( $email );
		if ( '' === $email ) {
			return;
		}
		$table = GIFM_Schema::table( 'carts' );
		if ( ! $names ) {
			$wpdb->delete( $table, array( 'email' => $email ) );
			return;
		}
		$subscriber = GIFM_Subscribers::find( $email );
		if ( ! $subscriber || 'active' !== $subscriber->status ) {
			return;
		}
		$items = wp_json_encode( array_slice( $names, 0, 20 ) );
		// La data avanza solo se il carrello cambia: ogni visita non sposta il promemoria.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO $table (email, items, updated_at) VALUES (%s, %s, %s)
				ON DUPLICATE KEY UPDATE updated_at = IF(items = VALUES(items), updated_at, VALUES(updated_at)), items = VALUES(items)",
				$email,
				$items,
				GIFM_Subscribers::now()
			)
		);
	}

	/** Ordine pagato o in attesa di bonifico. Un pagamento fallito non passa di qui. */
	public static function order_placed( $order ): void {
		global $wpdb;
		$order = is_object( $order ) ? $order : ( function_exists( 'wc_get_order' ) ? wc_get_order( $order ) : null );
		if ( ! $order ) {
			return;
		}
		$email = GIFM_Subscribers::normalize_email( $order->get_billing_email() );
		if ( '' === $email ) {
			return;
		}
		$wpdb->delete( GIFM_Schema::table( 'carts' ), array( 'email' => $email ) );
		GIFM_Flow::stop( 'abandoned_cart', $email ); // Ha ordinato: i promemoria non servono più.
		self::skip_pending( 'abandoned_cart', $email, 'Ordine effettuato' );
	}

	private static function skip_pending( string $key, string $email, string $why ): void {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . GIFM_Schema::table( 'queue' ) . ' q JOIN ' . GIFM_Schema::table( 'campaigns' ) . " c ON c.id = q.campaign_id
				SET q.status = 'skipped', q.error = %s WHERE q.email = %s AND q.status = 'pending' AND c.auto_key LIKE %s",
				$why,
				$email,
				$wpdb->esc_like( "$key:" ) . '%'
			)
		);
	}

	/** Rimborso o annullo: si fermano le email che quell'acquisto aveva fatto partire. */
	public static function order_reverted( $order_id ): void {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		$email = $order ? GIFM_Subscribers::normalize_email( $order->get_billing_email() ) : '';
		if ( '' === $email || ! GIFM_Subscribers::find( $email ) ) {
			return;
		}
		$count = self::refresh_stats( $email );
		$stop  = array();
		if ( 0 === $count ) {
			$stop[] = 'first_purchase';
		}
		if ( $count < max( 2, (int) GIFM_Automations::settings( 'loyal' )['value'] ) ) {
			$stop[] = 'loyal';
		}
		$slug = sanitize_title( GIFM_Automations::settings( 'category' )['value'] );
		if ( '' !== $slug && ! self::bought_category( $email, $slug ) ) {
			$stop[] = 'category';
		}
		foreach ( $stop as $key ) {
			GIFM_Flow::cancel( $key, $email );
			self::skip_pending( $key, $email, 'Ordine rimborsato o annullato' );
		}
	}

	private static function bought_category( string $email, string $slug ): bool {
		$orders = wc_get_orders(
			array(
				'billing_email' => $email,
				'status'        => self::PAID,
				'limit'         => 100,
			)
		);
		foreach ( $orders as $order ) {
			foreach ( $order->get_items() as $item ) {
				if ( has_term( $slug, 'product_cat', $item->get_product_id() ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Casella facoltativa al checkout a blocchi: compare solo se accesa nelle impostazioni. */
	public static function checkout_field(): void {
		if ( ! GIFM_Config::checkout_optin() || ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		try {
			woocommerce_register_additional_checkout_field(
				array(
					'id'       => self::FIELD,
					'label'    => self::consent_text(),
					'location' => 'order',
					'type'     => 'checkbox',
				)
			);
		} catch ( \Throwable $e ) {
			error_log( 'GIF Mailing: ' . $e->getMessage() );
		}
	}

	private static function consent_text(): string {
		return (string) GIFM_Config::setting( 'GIFM_CHECKOUT_TEXT', 'checkout_text', 'Voglio ricevere la newsletter di ' . GIFM_Config::brand() . '. Posso disiscrivermi in ogni momento.' );
	}

	/** L'email di conferma parte dopo, per non rallentare il checkout. */
	public static function checkout_optin( $order ): void {
		if ( ! GIFM_Config::checkout_optin() || ! is_object( $order ) || ! $order->get_meta( '_wc_other/' . self::FIELD ) ) {
			return;
		}
		$args = array( (string) $order->get_billing_email(), (string) $order->get_billing_first_name(), (string) $order->get_customer_ip_address(), md5( 'order-' . $order->get_id() ) );
		if ( ! wp_next_scheduled( 'gifm_checkout_signup', $args ) ) {
			wp_schedule_single_event( time(), 'gifm_checkout_signup', $args );
		}
	}

	public static function checkout_signup( $email, $first_name, $ip, $request_id ): void {
		try {
			$code = GIFM_Signup::subscribe(
				array(
					'email'        => $email,
					'first_name'   => $first_name,
					'ip'           => $ip,
					'request_id'   => $request_id,
					'consent_text' => self::consent_text(),
					'source'       => function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : home_url( '/' ),
				)
			);
			if ( 503 === $code ) {
				wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'gifm_checkout_signup', array( $email, $first_name, $ip, $request_id ) );
			}
		} catch ( \Throwable $e ) {
			error_log( 'GIF Mailing: ' . $e->getMessage() );
		}
	}

	/** @return int numero di ordini pagati */
	public static function refresh_stats( string $email ): int {
		global $wpdb;
		$orders = wc_get_orders(
			array(
				'billing_email' => $email,
				'status'        => self::PAID,
				'limit'         => 100,
				'orderby'       => 'date',
				'order'         => 'DESC',
			)
		);
		$last   = $orders && $orders[0]->get_date_created() ? gmdate( 'Y-m-d H:i:s', $orders[0]->get_date_created()->getTimestamp() ) : null;
		$wpdb->update(
			GIFM_Schema::table( 'subscribers' ),
			array(
				'orders_count'      => count( $orders ),
				'last_order_at'     => $last,
				'orders_checked_at' => GIFM_Subscribers::now(),
			),
			array( 'email' => $email )
		);
		return count( $orders );
	}

	public static function order_paid( $order_id ): void {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order ) {
			return;
		}
		$email = GIFM_Subscribers::normalize_email( $order->get_billing_email() );
		if ( '' === $email || ! GIFM_Subscribers::find( $email ) ) {
			return;
		}
		self::order_placed( $order );
		self::purchase_triggers( $email, $order, self::refresh_stats( $email ) );
	}

	private static function purchase_triggers( string $email, $order, int $count ): void {
		if ( 1 === $count ) {
			GIFM_Automations::trigger( 'first_purchase', $email );
		}
		if ( $count >= max( 2, (int) GIFM_Automations::settings( 'loyal' )['value'] ) ) {
			GIFM_Automations::trigger( 'loyal', $email );
		}
		$slug = sanitize_title( GIFM_Automations::settings( 'category' )['value'] );
		if ( '' !== $slug ) {
			foreach ( $order->get_items() as $item ) {
				if ( has_term( $slug, 'product_cat', $item->get_product_id() ) ) {
					GIFM_Automations::trigger( 'category', $email, array(), $slug );
					break;
				}
			}
		}
	}

	/** Chi ha comprato e confermato l'iscrizione dopo entra comunque nelle automazioni d'acquisto. */
	public static function after_confirm( string $email ): void {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return;
		}
		$recent = wc_get_orders(
			array(
				'billing_email' => $email,
				'status'        => self::PAID,
				'limit'         => 1,
				'orderby'       => 'date',
				'order'         => 'DESC',
				'date_created'  => '>' . ( time() - GIFM_Signup::LINK_DAYS * DAY_IN_SECONDS ),
			)
		);
		if ( $recent ) {
			self::purchase_triggers( $email, $recent[0], self::refresh_stats( $email ) );
		}
	}

	public static function user_registered( $user_id ): void {
		$user = get_userdata( (int) $user_id );
		if ( $user ) {
			GIFM_Automations::trigger( 'wp_user', $user->user_email );
		}
	}
}
