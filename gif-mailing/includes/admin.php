<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GIFM_Admin {

	const CAP  = 'manage_options';
	const TABS = array(
		'campagne'    => 'Campagne',
		'storico'     => 'Storico',
		'automazioni' => 'Automazioni',
		'modelli'     => 'Modelli',
		'iscritti'    => 'Iscritti',
		'importa'     => 'Importa',
		'impostazioni' => 'Impostazioni',
	);

	public static function register(): void {
		add_action( 'admin_init', array( 'GIFM_Schema', 'maybe_upgrade' ) );
		add_action( 'admin_notices', array( self::class, 'expired_notice' ) );
		add_action( 'admin_notices', array( 'GIFM_Health', 'notice' ) );
		add_action(
			'admin_menu',
			static function () {
				$hook = add_menu_page( 'GIF Mailing', 'GIF Mailing', self::CAP, 'gif-mailing', array( self::class, 'page' ), 'dashicons-email' );
				add_action( "load-$hook", array( self::class, 'load' ) );
			}
		);
		foreach ( array( 'import', 'campaign', 'campaign_action', 'process', 'subscriber', 'automation', 'shell', 'settings', 'view', 'dismiss' ) as $action ) {
			add_action( "admin_post_gifm_$action", array( self::class, $action ) );
		}
	}

	/** Avviso in tutto l'admin finché la campagna resta in bozza. */
	public static function expired_notice(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		try {
			foreach ( GIFM_Automations::expired() as $row ) {
				$when = ( new DateTimeImmutable( $row->scheduled_at, new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( 'Europe/Rome' ) );
				echo '<div class="notice notice-warning"><p><strong>GIF Mailing:</strong> la campagna «' . esc_html( $row->subject ) . '», prevista per il '
					. esc_html( $when->format( 'd/m/Y \a\l\l\e H:i' ) ) . ', <strong>non è partita</strong>: era in ritardo di oltre 24 ore ed è tornata in bozza. '
					. '<a href="' . esc_url( self::url( 'campagne', array( 'edit' => $row->id ) ) ) . '">Apri</a> · '
					. '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=gifm_dismiss&campaign_id=' . (int) $row->id ), 'gifm_dismiss' ) ) . '">Nascondi l\'avviso</a></p></div>';
			}
		} catch ( \Throwable $e ) {
			error_log( 'GIF Mailing: ' . $e->getMessage() );
		}
	}

	public static function dismiss(): void {
		self::guard( 'gifm_dismiss' );
		GIFM_Automations::dismiss_expired( absint( $_GET['campaign_id'] ?? 0 ) );
		wp_safe_redirect( wp_get_referer() ?: self::url( 'campagne' ) );
		exit;
	}

	/** Solo sulla nostra pagina: libreria media e, per i modelli, editor di codice. */
	public static function load(): void {
		// Le didascalie diventerebbero uno shortcode che nelle email non funziona.
		add_filter( 'disable_captions', '__return_true' );
		// Si apre sempre in Visuale, qualunque scheda si fosse usata l'ultima volta.
		add_filter( 'wp_default_editor', static fn() => 'tinymce' );
		$key = sanitize_key( $_GET['a'] ?? '' );
		if ( 'automazioni' === ( $_GET['tab'] ?? '' ) && 'digest' !== $key && isset( GIFM_Automations::definitions()[ $key ] ) ) {
			add_action(
				'admin_enqueue_scripts',
				static function () {
					$base = plugin_dir_url( GIFM_FILE ) . 'assets/';
					$time = (string) filemtime( dirname( GIFM_FILE ) . '/assets/flow.js' );
					wp_enqueue_style( 'gifm-flow', $base . 'flow.css', array(), $time );
					wp_enqueue_script( 'gifm-flow', $base . 'flow.js', array( 'editor' ), $time, true );
				}
			);
		}
		if ( 'modelli' === ( $_GET['tab'] ?? '' ) ) {
			add_action(
				'admin_enqueue_scripts',
				static function () {
					$settings = wp_enqueue_code_editor( array( 'type' => 'text/html' ) );
					if ( $settings ) {
						wp_add_inline_script( 'code-editor', 'jQuery(function(){jQuery("textarea.gifm-code").each(function(){wp.codeEditor.initialize(this,' . wp_json_encode( $settings ) . ');});});' );
					}
				}
			);
		}
	}

	/** Editor di WordPress con le schede Visuale e Codice. */
	private static function editor( string $name, string $content, bool $visual = true, string $id = '' ): void {
		wp_editor(
			$content,
			'gifm' . ( '' === $id ? $name : $id ),
			array(
				'textarea_name' => $name,
				'textarea_rows' => 16,
				'media_buttons' => true,
				'tinymce'       => $visual,
			)
		);
		echo '<p class="description">' . esc_html( GIFM_Templates::HELP ) . '</p>';
	}

	/** Mostra l'email com'è, senza salvare. Termina la richiesta. */
	private static function show_email( string $html ): void {
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'Content-Security-Policy: sandbox' ); // Nessuno script nell'anteprima.
		echo $html; // phpcs:ignore -- HTML dell'email, scritto da un amministratore.
		exit;
	}

	private static function send_test( string $html, string $subject ): string {
		$email = GIFM_Subscribers::normalize_email( self::post( 'test_email' ) );
		if ( '' === $email ) {
			return 'Indirizzo di prova non valido.';
		}
		list( $html, $text ) = GIFM_Queue::render( $html, 'Nome', home_url( '/' ), self::sample_vars() );
		$sent                = GIFM_SES::send( $email, '[PROVA] ' . str_replace( '{{nome}}', 'Nome', $subject ), $html, $text );
		return 'sent' === $sent['result'] ? "Prova inviata a $email." : 'Prova non inviata: ' . $sent['error'];
	}

	private static function sample_vars(): array {
		return array(
			'coupon'        => 'CODICE-DI-ESEMPIO',
			'prodotti'      => array( 'Titolo di un libro nel carrello' ),
			'link_carrello' => function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/' ),
		);
	}

	private static function test_field(): void {
		echo '<input type="email" name="test_email" placeholder="tua email" value="' . esc_attr( GIFM_Config::test_recipients()[0] ?? '' ) . '"> ';
		self::button( 'Salva e invia prova', 'test' );
	}

	private static function guard( string $action ): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Permesso negato.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	private static function url( string $tab, array $args = array() ): string {
		return add_query_arg(
			array(
				'page' => 'gif-mailing',
				'tab'  => $tab,
			) + $args,
			admin_url( 'admin.php' )
		);
	}

	private static function back( string $message, string $tab = 'campagne', array $args = array() ): void {
		set_transient( 'gifm_notice_' . get_current_user_id(), $message, 60 );
		wp_safe_redirect( self::url( $tab, $args ) );
		exit;
	}

	private static function post( string $key ): string {
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? (string) wp_unslash( $_POST[ $key ] ) : '';
	}

	/** HTML scritto da un amministratore: intero solo con unfiltered_html. */
	private static function post_html( string $key ): string {
		$html = self::post( $key );
		return current_user_can( 'unfiltered_html' ) ? $html : wp_kses_post( $html );
	}

	public static function import(): void {
		self::guard( 'gifm_import' );
		$file = $_FILES['csv']['tmp_name'] ?? '';
		if ( ! $file || ! is_uploaded_file( $file ) ) {
			self::back( 'Nessun file caricato.', 'importa' );
		}
		$dry    = ! empty( $_POST['dry_run'] );
		$report = GIFM_Importer::import( $file, $dry );
		if ( $report['error'] ) {
			self::back( $report['error'], 'importa' );
		}
		$counts = array();
		foreach ( $report['counts'] as $status => $n ) {
			$counts[] = "$status: $n";
		}
		self::back( sprintf( '%s: %d righe, %s. Email non valide: %d. Stati non riconosciuti (esclusi dagli invii): %d.', $dry ? 'ANTEPRIMA, nulla salvato' : 'Importato', $report['rows'], implode( ', ', $counts ), $report['invalid'], $report['unknown_status'] ), 'importa' );
	}

	/** Crea o modifica una bozza. */
	public static function campaign(): void {
		global $wpdb;
		self::guard( 'gifm_campaign' );
		$id       = absint( self::post( 'campaign_id' ) );
		$template = sanitize_key( self::post( 'template' ) );
		$data     = array(
			'list_id'     => absint( self::post( 'list_id' ) ),
			'subject'     => mb_substr( sanitize_text_field( self::post( 'subject' ) ), 0, 255 ),
			'html'        => self::post_html( 'html' ),
			'template'    => isset( GIFM_Templates::TEMPLATES[ $template ] ) ? $template : '',
			'posts_count' => 'newsletter' === $template ? min( 10, absint( self::post( 'posts_count' ) ) ) : 0,
		);
		if ( 'preview' === self::post( 'do' ) ) {
			try {
				self::show_email( GIFM_Queue::render( self::build( (object) ( $data + array( 'final_html' => '' ) ) ), 'Nome', home_url( '/' ) )[0] );
			} catch ( RuntimeException $e ) {
				wp_die( esc_html( $e->getMessage() ) );
			}
		}
		if ( '' === $data['subject'] || '' === trim( $data['html'] ) ) {
			self::back( 'Oggetto e testo sono obbligatori.' );
		}
		try {
			$data['html'] = GIFM_Templates::freeze_books( $data['html'] );
			$problem      = '';
		} catch ( RuntimeException $e ) {
			$problem = ' Attenzione: ' . $e->getMessage();
		}
		if ( $id ) {
			$data['final_html'] = '';
			$wpdb->update(
				GIFM_Schema::table( 'campaigns' ),
				$data,
				array(
					'id'     => $id,
					'status' => 'draft',
				)
			);
		} else {
			$id = GIFM_Queue::create_campaign( $data['list_id'], $data['subject'], $data['html'], $data['template'], $data['posts_count'] );
		}
		if ( 'test' === self::post( 'do' ) ) {
			try {
				$problem .= ' ' . self::send_test( self::build( (object) ( $data + array( 'final_html' => '' ) ) ), $data['subject'] );
			} catch ( RuntimeException $e ) {
				$problem .= ' Prova non inviata: ' . $e->getMessage();
			}
		}
		self::back( 'Bozza salvata.' . $problem, 'campagne', array( 'edit' => $id ) );
	}

	public static function campaign_action(): void {
		global $wpdb;
		self::guard( 'gifm_campaign_action' );
		$table    = GIFM_Schema::table( 'campaigns' );
		$id       = absint( self::post( 'campaign_id' ) );
		$campaign = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $id ) );
		if ( ! $campaign ) {
			self::back( 'Campagna non trovata.' );
		}
		switch ( self::post( 'do' ) ) {
			case 'send':
				$added = GIFM_Queue::enqueue( $id );
				self::back( "Messi in coda: $added." . ( $added || GIFM_Queue::recipients( (int) $campaign->list_id ) ? '' : ' ' . self::nobody() ), $added ? 'storico' : 'campagne' );
				break;
			case 'schedule':
				$when = DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i', self::post( 'when' ), new DateTimeZone( 'Europe/Rome' ) );
				if ( ! $when || $when->getTimestamp() < time() ) {
					self::back( 'Data non valida o passata.' );
				}
				$wpdb->update(
					$table,
					array(
						'status'       => 'scheduled',
						'scheduled_at' => gmdate( 'Y-m-d H:i:s', $when->getTimestamp() ),
					),
					array(
						'id'     => $id,
						'status' => $campaign->status,
					)
				);
				$warning = GIFM_Queue::recipients( (int) $campaign->list_id ) ? '' : ' ATTENZIONE: ' . self::nobody();
				self::back( 'Programmata per ' . $when->format( 'd/m/Y H:i' ) . ' (ora italiana).' . $warning );
				break;
			case 'duplicate':
				$copy = GIFM_Queue::duplicate( $id );
				self::back( $copy ? 'Copia creata: è una bozza, non parte da sola.' : 'Questa campagna non si può duplicare.', 'campagne', $copy ? array( 'edit' => $copy ) : array() );
				break;
			case 'edit':
				if ( ! GIFM_Queue::reopen( $id ) ) {
					self::back( 'Non è più programmata: forse è già partita.' );
				}
				self::back( 'Tornata in bozza. NON partirà finché non premi di nuovo «Programma».', 'campagne', array( 'edit' => $id ) );
				break;
			case 'unschedule':
				$wpdb->update(
					$table,
					array(
						'status'       => 'draft',
						'scheduled_at' => null,
					),
					array(
						'id'     => $id,
						'status' => 'scheduled',
					)
				);
				self::back( 'Programmazione annullata.' );
				break;
			case 'delete':
				if ( ! in_array( $campaign->status, array( 'draft', 'scheduled' ), true ) ) {
					self::back( 'Si cancellano solo bozze e programmate.' );
				}
				$wpdb->delete( $table, array( 'id' => $id ) );
				self::back( 'Cancellata.' );
				break;
		}
		self::back( 'Azione sconosciuta.' );
	}

	private static function nobody(): string {
		return GIFM_Config::test_mode()
			? 'Oggi non la riceverebbe nessuno: in modalità di prova gli indirizzi autorizzati devono essere anche iscritti attivi (scheda Iscritti).'
			: 'Oggi non la riceverebbe nessuno: non ci sono iscritti attivi.';
	}

	private static function build( $campaign ): string {
		if ( '' !== (string) $campaign->final_html ) {
			return $campaign->final_html;
		}
		$posts = $campaign->posts_count && ! preg_match( GIFM_Templates::SHORTCODE, $campaign->html ) ? GIFM_Templates::latest_posts( (int) $campaign->posts_count ) : array();
		return GIFM_Templates::render( $campaign->template, $campaign->html, $posts );
	}

	public static function process(): void {
		self::guard( 'gifm_process' );
		GIFM_Automations::run();
		$r = GIFM_Queue::process();
		if ( $r['locked'] ) {
			self::back( 'Un invio è già in corso.' );
		}
		self::back( trim( "Inviate: {$r['sent']}, fallite: {$r['failed']}, saltate: {$r['skipped']}. {$r['error']}" ) );
	}

	public static function subscriber(): void {
		self::guard( 'gifm_subscriber' );
		if ( 'add' === self::post( 'do' ) ) {
			self::back( GIFM_Subscribers::add_manual( self::post( 'email' ), sanitize_text_field( self::post( 'first_name' ) ) ), 'iscritti' );
		}
		$email = GIFM_Subscribers::normalize_email( self::post( 'email' ) );
		if ( 'delete' === self::post( 'do' ) ) {
			GIFM_Subscribers::erase( $email );
			self::back( 'Dati cancellati.', 'iscritti' );
		}
		GIFM_Subscribers::suppress( $email, 'unsubscribed' );
		self::back( 'Disiscritto.', 'iscritti' );
	}

	public static function automation(): void {
		self::guard( 'gifm_automation' );
		$key = sanitize_key( self::post( 'key' ) );
		if ( ! isset( GIFM_Automations::definitions()[ $key ] ) ) {
			self::back( 'Automatismo sconosciuto.', 'automazioni' );
		}
		$digest   = 'digest' === $key;
		$do       = self::post( 'do' );
		$settings = array(
			'enabled' => '1' === self::post( 'enabled' ),
			'value'   => sanitize_text_field( self::post( 'value' ) ),
		);
		if ( $digest ) {
			$settings['subject'] = sanitize_text_field( self::post( 'subject' ) );
			$settings['body']    = self::post_html( 'body' );
			$mail                = $settings;
		} else {
			if ( 'abandoned_cart' === $key ) {
				$settings['delay_hours'] = max( 1, min( 720, absint( self::post( 'delay_hours' ) ) ) );
			}
			$raw = json_decode( self::post( 'steps' ), true );
			if ( ! is_array( $raw ) ) {
				self::back( 'Schema non ricevuto (serve JavaScript). Nulla di salvato.', 'automazioni', array( 'a' => $key ) );
			}
			$settings['steps'] = GIFM_Flow::sanitize( $raw, current_user_can( 'unfiltered_html' ) );
			$map               = GIFM_Flow::index( $settings['steps'] );
			$mail              = $map[ sanitize_key( self::post( 'step_id' ) ) ]['step'] ?? null;
		}
		$build = static function () use ( $digest, $mail ) {
			if ( ! $mail || ! isset( $mail['body'] ) ) {
				throw new RuntimeException( 'Seleziona prima un blocco «Email».' );
			}
			return GIFM_Templates::render( $digest ? 'newsletter' : 'semplice', $mail['body'], $digest ? GIFM_Templates::latest_posts( 5 ) : array() );
		};
		if ( 'preview' === $do ) {
			try {
				self::show_email( GIFM_Queue::render( $build(), 'Nome', home_url( '/' ), self::sample_vars() )[0] );
			} catch ( RuntimeException $e ) {
				wp_die( esc_html( $e->getMessage() ) );
			}
		}
		GIFM_Automations::save( $key, $settings );
		$warnings = $digest ? array() : GIFM_Flow::warnings( $settings['steps'] );
		$message  = 'Salvato.' . ( $warnings ? ' Attenzione: ' . implode( '; ', $warnings ) . '.' : '' );
		if ( 'test' === $do ) {
			try {
				$message .= ' ' . self::send_test( $build(), $mail['subject'] );
			} catch ( RuntimeException $e ) {
				$message .= ' Prova non inviata: ' . $e->getMessage();
			}
		}
		$args = array( 'a' => $key );
		if ( ! $digest && $mail ) {
			$args['b'] = $mail['id']; // Si riapre sullo stesso blocco.
		}
		self::back( $message, 'automazioni', $args );
	}

	/** Salva o ripristina la grafica di un modello. */
	public static function shell(): void {
		self::guard( 'gifm_shell' );
		$key = sanitize_key( self::post( 'template' ) );
		if ( ! in_array( $key, array( 'newsletter', 'semplice' ), true ) || ! current_user_can( 'unfiltered_html' ) ) {
			self::back( 'Non consentito.', 'modelli' );
		}
		if ( 'reset' === self::post( 'do' ) ) {
			delete_option( "gifm_shell_$key" );
			self::back( 'Ripristinato l\'originale.', 'modelli' );
		}
		$html = self::post( 'shell' );
		if ( 'preview' === self::post( 'do' ) ) {
			self::show_email( GIFM_Queue::render( str_replace( '{{contenuto}}', '<p>Qui va il testo della campagna.</p>', $html ), 'Nome', home_url( '/' ) )[0] );
		}
		if ( false === strpos( $html, '{{contenuto}}' ) ) {
			self::back( 'Manca {{contenuto}}: senza, il testo delle email sparirebbe. Non salvato.', 'modelli' );
		}
		update_option( "gifm_shell_$key", $html, false );
		self::back( 'Modello salvato.', 'modelli' );
	}

	private static function tab_modelli(): void {
		echo '<p>La grafica attorno al testo. <code>{{contenuto}}</code> è il punto in cui entra quello che scrivi nella campagna o nell\'automazione. Vale per le email non ancora messe in coda.</p>';
		foreach ( array(
			'newsletter' => 'Newsletter con ultimi articoli (anche notifica nuovi articoli)',
			'semplice'   => 'Solo testo (anche automazioni)',
		) as $key => $label ) {
			echo '<h2>' . esc_html( $label ) . '</h2>';
			self::form_open( 'gifm_shell' );
			echo '<input type="hidden" name="template" value="' . esc_attr( $key ) . '">';
			echo '<textarea name="shell" rows="18" class="large-text code gifm-code">' . esc_textarea( GIFM_Templates::shell( $key ) ) . '</textarea><p>';
			self::button( 'Salva', 'save', 'button button-primary' );
			echo '<button type="submit" name="do" value="preview" class="button" formtarget="_blank">Anteprima</button> ';
			self::button( 'Ripristina originale', 'reset' );
			echo '</p></form>';
		}
	}

	private static function form_open( string $action, string $extra = '' ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" ' . $extra . '>'; // $extra è una stringa fissa.
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( $action );
	}

	private static function button( string $label, string $do, string $class = 'button' ): void {
		echo '<button type="submit" name="do" value="' . esc_attr( $do ) . '" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button> ';
	}

	public static function page(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$tab = sanitize_key( $_GET['tab'] ?? 'campagne' );
		$tab = isset( self::TABS[ $tab ] ) ? $tab : 'campagne';
		echo '<div class="wrap"><h1>GIF Mailing</h1>';
		$notice = get_transient( 'gifm_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 'gifm_notice_' . get_current_user_id() );
			echo '<div class="notice notice-info"><p>' . esc_html( $notice ) . '</p></div>';
		}
		$allowed = GIFM_Config::test_recipients();
		echo '<p><strong>' . ( GIFM_Config::test_mode() ? 'MODALITÀ DI PROVA' : 'INVIO REALE ATTIVO' ) . '</strong>';
		if ( GIFM_Config::test_mode() ) {
			echo ' · indirizzi autorizzati: ' . esc_html( $allowed ? implode( ', ', $allowed ) : 'nessuno' );
		}
		echo ' · SES: ' . ( GIFM_Config::ses_ready() ? 'configurato' : 'non configurato' ) . '</p><nav class="nav-tab-wrapper">';
		foreach ( self::TABS as $key => $label ) {
			echo '<a class="nav-tab' . ( $key === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::url( $key ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
		self::{"tab_$tab"}();
		echo '</div>';
	}

	public static function settings(): void {
		self::guard( 'gifm_settings' );
		$saved  = (array) get_option( GIFM_Config::OPTION, array() );
		$errors = array();
		$domain = GIFM_Dns::domain();
		foreach ( array( 'from_name', 'from_name_auto', 'signup_list', 'checkout_text' ) as $key ) {
			if ( isset( $_POST[ $key ] ) ) {
				$saved[ $key ] = sanitize_text_field( self::post( $key ) );
			}
		}
		foreach ( array( 'from_email', 'reply_to' ) as $key ) {
			if ( ! isset( $_POST[ $key ] ) ) {
				continue;
			}
			$raw   = trim( self::post( $key ) );
			$email = GIFM_Subscribers::normalize_email( $raw );
			// Il mittente deve stare sul dominio verificato, o finisce in spam.
			if ( '' !== $raw && ( '' === $email || ( 'from_email' === $key && ! str_ends_with( $email, '@' . $domain ) ) ) ) {
				$errors[] = 'from_email' === $key ? "il mittente deve essere un indirizzo @$domain" : 'indirizzo per le risposte non valido';
				continue;
			}
			$saved[ $key ] = $email;
		}
		if ( isset( $_POST['test_recipients'] ) ) {
			$list                     = array_map( array( 'GIFM_Subscribers', 'normalize_email' ), preg_split( '/[\s,;]+/', self::post( 'test_recipients' ) ) );
			$saved['test_recipients'] = array_values( array_unique( array_filter( $list ) ) );
		}
		if ( ! defined( 'GIFM_CHECKOUT_OPTIN' ) ) {
			$saved['checkout_optin'] = '1' === self::post( 'checkout_optin' );
		}
		update_option( GIFM_Config::OPTION, $saved, false );
		self::back( 'Impostazioni salvate.' . ( $errors ? ' Attenzione: ' . implode( '; ', $errors ) . ' (non modificato).' : '' ), 'impostazioni' );
	}

	/** Campo di testo; se la costante è in wp-config.php è di sola lettura. */
	private static function setting_row( string $label, string $name, string $constant, string $value, string $note = '' ): void {
		$fixed = defined( $constant );
		echo '<tr><th><label for="' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td><input type="text" class="regular-text" id="' . esc_attr( $name ) . '"'
			. ( $fixed ? ' disabled' : ' name="' . esc_attr( $name ) . '"' ) . ' value="' . esc_attr( $value ) . '">'
			. ( $fixed ? '<p class="description">Fissato in wp-config.php (' . esc_html( $constant ) . ').</p>' : ( $note ? '<p class="description">' . esc_html( $note ) . '</p>' : '' ) ) . '</td></tr>';
	}

	private static function sending_status(): void {
		$last  = GIFM_Health::last_run();
		$error = GIFM_Health::last_error();
		$ago   = $last ? GIFM_Health::date( $last ) . ' (' . (int) ( ( time() - $last ) / 60 ) . ' minuti fa)' : 'mai';
		echo '<h2>Stato dell\'invio</h2><table class="form-table">';
		echo '<tr><th>Ultimo giro del cron</th><td>' . esc_html( $ago ) . '<p class="description">Il cron di Hostinger deve eseguire bin/cron.php ogni 5 minuti.</p></td></tr>';
		echo '<tr><th>In attesa</th><td>' . (int) GIFM_Health::pending() . ' tra campagne ed email in coda</td></tr>';
		echo '<tr><th>Ultimo errore di invio</th><td>' . ( $error
			? esc_html( GIFM_Health::date( $error['at'] ) . ': ' . $error['message'] . ( $error['resolved'] ? ' (superato: dopo è partita almeno un\'email)' : '' ) )
			: 'nessuno' ) . '</td></tr></table>';
	}

	private static function tab_impostazioni(): void {
		$saved = (array) get_option( GIFM_Config::OPTION, array() );
		self::sending_status();
		self::form_open( 'gifm_settings' );
		echo '<h2>Mittente</h2><table class="form-table">';
		self::setting_row( 'Nome (newsletter)', 'from_name', 'GIFM_FROM_NAME', GIFM_Config::from_name() );
		self::setting_row( 'Nome (automazioni)', 'from_name_auto', 'GIFM_FROM_NAME_AUTO', defined( 'GIFM_FROM_NAME_AUTO' ) ? GIFM_Config::from_name_auto() : (string) ( $saved['from_name_auto'] ?? '' ), 'Vuoto = uguale alle newsletter.' );
		self::setting_row( 'Indirizzo', 'from_email', 'GIFM_FROM_EMAIL', GIFM_Config::from_email(), 'Solo @' . GIFM_Dns::domain() . '.' );
		self::setting_row( 'Risposte a', 'reply_to', 'GIFM_REPLY_TO', GIFM_Config::reply_to(), 'Vuoto = al mittente.' );
		echo '</table><h2>Prove e iscrizioni</h2><table class="form-table">';
		self::setting_row( 'Indirizzi di prova', 'test_recipients', 'GIFM_TEST_RECIPIENTS', implode( ', ', GIFM_Config::test_recipients() ), 'Separati da virgola. In modalità di prova si spedisce solo a questi.' );
		self::setting_row( 'Lista di chi si iscrive', 'signup_list', 'GIFM_SIGNUP_LIST', (string) GIFM_Config::setting( 'GIFM_SIGNUP_LIST', 'signup_list' ), 'Vuoto = l\'unica lista, o «Newsletter».' );
		echo '<tr><th>Casella al checkout</th><td><label><input type="checkbox" name="checkout_optin" value="1"' . checked( GIFM_Config::checkout_optin(), true, false ) . disabled( defined( 'GIFM_CHECKOUT_OPTIN' ), true, false ) . '> Mostra la casella di iscrizione</label>'
			. '<p class="description">In modalità di prova non accenderla: i clienti veri non riceverebbero la conferma.</p></td></tr>';
		self::setting_row( 'Testo della casella', 'checkout_text', 'GIFM_CHECKOUT_TEXT', (string) GIFM_Config::setting( 'GIFM_CHECKOUT_TEXT', 'checkout_text' ), 'Vuoto = testo standard.' );
		echo '</table>';
		submit_button( 'Salva impostazioni' );
		echo '</form><p class="description">Chiavi AWS, chiave del ponte e passaggio all\'invio reale si impostano solo in wp-config.php.</p>';

		echo '<h2>Consegna (perché non finisca in spam)</h2><p><a class="button" href="' . esc_url( self::url( 'impostazioni', array( 'check' => 1 ) ) ) . '">Controlla DNS e SES di ' . esc_html( GIFM_Dns::domain() ) . '</a></p>';
		if ( empty( $_GET['check'] ) ) {
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>Controllo</th><th>Esito</th><th>Cosa fare</th></tr></thead><tbody>';
		$states = array(
			'ok'    => '<strong style="color:#00a32a">a posto</strong>',
			'manca' => '<strong style="color:#d63638">manca</strong>',
			'?'     => 'non verificabile',
		);
		foreach ( GIFM_Dns::check() as $row ) {
			echo '<tr><td>' . esc_html( $row['label'] ) . '</td><td>' . $states[ $row['state'] ] . '</td><td>' . esc_html( $row['note'] );
			foreach ( $row['records'] as $record ) {
				echo '<p><code>' . esc_html( $record[0] ) . '</code> nome <code>' . esc_html( $record[1] ) . '</code> valore <code>' . esc_html( $record[2] ) . '</code></p>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table><p class="description">I record si aggiungono nel pannello DNS (Hostinger). Nei campi «nome» di solito va scritta solo la parte prima di .' . esc_html( GIFM_Dns::domain() ) . '.</p>';
	}

	private static function tab_importa(): void {
		echo '<h2>Importa da MailPoet</h2>';
		self::form_open( 'gifm_import', 'enctype="multipart/form-data"' );
		echo '<input type="file" name="csv" accept=".csv" required> <label><input type="checkbox" name="dry_run" value="1" checked> Solo anteprima</label> ';
		submit_button( 'Importa', 'secondary', 'submit', false );
		echo '</form>';
	}

	private static function tab_campagne(): void {
		global $wpdb;
		$table = GIFM_Schema::table( 'campaigns' );
		$edit  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d AND status = 'draft'", absint( $_GET['edit'] ?? 0 ) ) );

		echo '<h2>' . ( $edit ? 'Modifica bozza' : 'Nuova campagna' ) . '</h2>';
		self::form_open( 'gifm_campaign' );
		echo '<input type="hidden" name="campaign_id" value="' . (int) ( $edit->id ?? 0 ) . '"><p>A chi <select name="list_id"><option value="0">Tutti gli iscritti attivi</option>';
		foreach ( $wpdb->get_results( 'SELECT id, name FROM ' . GIFM_Schema::table( 'lists' ) . ' ORDER BY name' ) as $list ) {
			echo '<option value="' . (int) $list->id . '"' . selected( $edit->list_id ?? 0, $list->id, false ) . '>' . esc_html( $list->name ) . '</option>';
		}
		echo '</select> Modello <select name="template">';
		foreach ( GIFM_Templates::TEMPLATES as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $edit->template ?? 'newsletter', $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select> Ultimi articoli <input type="number" name="posts_count" min="0" max="10" value="' . (int) ( $edit->posts_count ?? 3 ) . '"></p>';
		echo '<p><input type="text" name="subject" class="large-text" placeholder="Oggetto" required value="' . esc_attr( $edit->subject ?? '' ) . '"></p>';
		// L'editor visuale rovinerebbe un documento HTML completo.
		self::editor( 'html', $edit->html ?? '', ! $edit || '' !== $edit->template );
		echo '<p>';
		self::button( 'Salva bozza', 'save', 'button button-primary' );
		echo '<button type="submit" name="do" value="preview" class="button" formtarget="_blank">Anteprima</button> ';
		self::test_field();
		echo '</p></form>';

		if ( $edit ) {
			self::form_open( 'gifm_campaign_action' );
			echo '<input type="hidden" name="campaign_id" value="' . (int) $edit->id . '"><p>Programma e invio usano la bozza salvata.';
			$planned = $edit->scheduled_at
				? ( new DateTimeImmutable( $edit->scheduled_at, new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( 'Europe/Rome' ) )->format( 'Y-m-d\TH:i' )
				: '';
			echo '</p><p><input type="datetime-local" name="when" value="' . esc_attr( $planned ) . '"> ';
			self::button( 'Programma (ora italiana)', 'schedule' );
			self::button( 'Invia adesso', 'send', 'button button-primary' );
			echo '</p></form>';
		}

		echo '<h2>Bozze e programmate</h2><table class="widefat striped"><thead><tr><th>Oggetto</th><th>Stato</th><th></th></tr></thead><tbody>';
		$rows = $wpdb->get_results( "SELECT id, subject, status, scheduled_at FROM $table WHERE status IN ('draft','scheduled') ORDER BY id DESC" );
		foreach ( $rows as $c ) {
			$status = 'scheduled' === $c->status ? 'programmata per il ' . GIFM_Health::date( strtotime( $c->scheduled_at . ' UTC' ) ) : 'bozza';
			echo '<tr><td>' . esc_html( $c->subject ) . '</td><td>' . esc_html( $status ) . '</td><td>';
			self::form_open( 'gifm_campaign_action' );
			echo '<input type="hidden" name="campaign_id" value="' . (int) $c->id . '">';
			if ( 'draft' === $c->status ) {
				echo '<a class="button" href="' . esc_url( self::url( 'campagne', array( 'edit' => $c->id ) ) ) . '">Apri</a> ';
				self::button( 'Duplica', 'duplicate' );
				self::button( 'Cancella', 'delete' );
			} else {
				self::button( 'Modifica', 'edit' );
				self::button( 'Duplica', 'duplicate' );
				self::button( 'Annulla programmazione', 'unschedule' );
			}
			echo '</form></td></tr>';
		}
		if ( ! $rows ) {
			echo '<tr><td colspan="3">Nessuna.</td></tr>';
		}
		echo '</tbody></table><p><a href="' . esc_url( self::url( 'storico' ) ) . '">Le newsletter già partite sono nello Storico &rarr;</a></p>';
		self::form_open( 'gifm_process' );
		submit_button( 'Invia un blocco ora', 'secondary' );
		echo '</form>';
	}

	/** Le newsletter partite. Le email delle automazioni hanno i numeri nella loro scheda. */
	private static function tab_storico(): void {
		global $wpdb;
		$c     = GIFM_Schema::table( 'campaigns' );
		$q     = GIFM_Schema::table( 'queue' );
		$per   = 30;
		$page  = max( 1, absint( $_GET['p'] ?? 1 ) );
		$where = "WHERE status IN ('queued','done')";
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $c $where" );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.id, c.subject, c.auto_key, c.status, c.created_at, c.scheduled_at, COUNT(q.id) AS total, MIN(q.sent_at) AS sent_at,
					SUM(q.status = 'sent') AS sent, SUM(q.status IN ('pending','sending')) AS waiting, SUM(q.status IN ('failed','uncertain')) AS failed,
					SUM(q.status = 'skipped') AS skipped, COUNT(q.opened_at) AS opened, COUNT(q.clicked_at) AS clicked, COUNT(q.bounced_at) AS bounced
				FROM (SELECT * FROM $c $where ORDER BY id DESC LIMIT %d OFFSET %d) c LEFT JOIN $q q ON q.campaign_id = c.id
				GROUP BY c.id, c.subject, c.auto_key, c.status, c.created_at, c.scheduled_at ORDER BY c.id DESC",
				$per,
				( $page - 1 ) * $per
			)
		);
		echo '<h2>Storico</h2><table class="widefat striped"><thead><tr><th>Data di invio</th><th>Oggetto</th><th>Destinatari</th><th>Inviate</th><th>Non inviate</th><th>Aperte</th><th>Cliccate</th><th>Rimbalzi</th><th></th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$missed = array_filter(
				array(
					(int) $row->waiting ? (int) $row->waiting . ' in attesa' : '',
					(int) $row->failed ? (int) $row->failed . ' fallite' : '',
					(int) $row->skipped ? (int) $row->skipped . ' saltate' : '',
				)
			);
			$view = wp_nonce_url( admin_url( 'admin-post.php?action=gifm_view&campaign_id=' . (int) $row->id ), 'gifm_view' );
			echo '<tr><td>' . esc_html( $row->sent_at ? GIFM_Health::date( strtotime( $row->sent_at . ' UTC' ) ) : ( 'queued' === $row->status ? 'in coda' : 'non inviata' ) ) . '</td>'
				. '<td>' . esc_html( $row->subject ) . '</td><td>' . (int) $row->total . '</td><td>' . (int) $row->sent . '</td>'
				. '<td>' . esc_html( $missed ? implode( ', ', $missed ) : '0' ) . '</td><td>' . (int) $row->opened . '</td><td>' . (int) $row->clicked . '</td><td>' . (int) $row->bounced . '</td><td>';
			echo '<a class="button" href="' . esc_url( $view ) . '" target="_blank">Vedi email</a> ';
			self::form_open( 'gifm_campaign_action' );
			echo '<input type="hidden" name="campaign_id" value="' . (int) $row->id . '">';
			self::button( 'Accoda i mancanti', 'send' );
			// La notifica articoli è automatica: non si duplica.
			if ( null === $row->auto_key ) {
				self::button( 'Duplica', 'duplicate' );
			}
			echo '</form></td></tr>';
		}
		if ( ! $rows ) {
			echo '<tr><td colspan="9">Non è ancora partito nulla.</td></tr>';
		}
		echo '</tbody></table><p class="description">Aperture e clic contano solo chi ha acconsentito al tracciamento.</p>';
		if ( $total > $per ) {
			echo '<p>';
			for ( $i = 1; $i <= (int) ceil( $total / $per ); $i++ ) {
				echo $i === $page ? '<strong>' . $i . '</strong> ' : '<a href="' . esc_url( self::url( 'storico', array( 'p' => $i ) ) ) . '">' . $i . '</a> ';
			}
			echo '</p>';
		}
	}

	/** L'email com'è partita (senza tracciamento, con nome di esempio). */
	public static function view(): void {
		global $wpdb;
		self::guard( 'gifm_view' );
		$campaign = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . GIFM_Schema::table( 'campaigns' ) . ' WHERE id = %d', absint( $_GET['campaign_id'] ?? 0 ) ) );
		if ( ! $campaign ) {
			wp_die( 'Campagna non trovata.' );
		}
		$html = '' !== (string) $campaign->final_html ? $campaign->final_html : $campaign->html;
		self::show_email( GIFM_Queue::render( $html, 'Nome', home_url( '/' ), self::sample_vars() )[0] );
	}

	private static function tab_automazioni(): void {
		$definitions = GIFM_Automations::definitions();
		$key         = sanitize_key( $_GET['a'] ?? '' );
		if ( ! isset( $definitions[ $key ] ) ) {
			echo '<p>Partono solo verso iscritti attivi. Clicca per modificare.</p><table class="widefat striped"><thead><tr><th>Automazione</th><th>Stato</th><th>Schema</th><th>Partita</th><th>Email inviate</th><th>Aperte</th><th>Cliccate</th></tr></thead><tbody>';
			foreach ( $definitions as $k => $def ) {
				$s   = GIFM_Automations::settings( $k );
				$sum = GIFM_Automations::summary( $k );
				echo '<tr><td><a href="' . esc_url( self::url( 'automazioni', array( 'a' => $k ) ) ) . '"><strong>' . esc_html( $def[0] ) . '</strong></a><br><span class="description">' . esc_html( $sum['subject'] ) . '</span></td>'
					. '<td>' . ( $s['enabled'] ? '<strong style="color:#00a32a">attiva</strong>' : 'spenta' ) . '</td>'
					. '<td>' . ( 'vuota' === $sum['content'] ? '<strong style="color:#d63638">vuota</strong>' : esc_html( $sum['content'] ) ) . '</td>'
					. '<td>' . (int) $sum['starts'] . '</td><td>' . (int) $sum['sent'] . '</td><td>' . (int) $sum['opened'] . '</td><td>' . (int) $sum['clicked'] . '</td></tr>';
			}
			echo '</tbody></table><p class="description">«Partita»: quante volte è scattata. Aperture e clic si contano solo per chi ha acconsentito al tracciamento.</p>';
			return;
		}
		$def    = $definitions[ $key ];
		$s      = GIFM_Automations::settings( $key );
		$digest = 'digest' === $key;
		echo '<p><a href="' . esc_url( self::url( 'automazioni' ) ) . '">&larr; Tutte le automazioni</a></p>';
		self::form_open( 'gifm_automation' );
		echo '<input type="hidden" name="key" value="' . esc_attr( $key ) . '">';
		// Il primo pulsante è quello che scatta premendo Invio: deve salvare.
		echo '<button type="submit" name="do" value="save" style="display:none" tabindex="-1"></button>';
		echo '<h2>' . esc_html( $def[0] ) . ' <label style="font-size:14px;margin-left:12px"><input type="checkbox" name="enabled" value="1"' . checked( $s['enabled'], true, false ) . '> Attiva</label></h2>';
		if ( $digest ) {
			echo '<p>' . esc_html( $def[4][0] ) . ' <input type="text" name="value" value="' . esc_attr( $s['value'] ) . '"></p>';
			echo '<p><input type="text" name="subject" class="large-text" value="' . esc_attr( $s['subject'] ) . '" required></p>';
			self::editor( 'body', $s['body'] );
		} else {
			echo '<input type="hidden" name="steps" id="gifm-steps"><input type="hidden" name="step_id" id="gifm-step-id">';
			echo '<div id="gifm-flow"><div id="gifm-canvas"></div><div id="gifm-side">';
			echo '<div id="gifm-trigger"><h2>Quando parte</h2><p>' . esc_html( GIFM_Flow::TRIGGERS[ $key ] ) . '</p>';
			if ( 'abandoned_cart' === $key ) {
				echo '<p>Carrello fermo da ore <input type="number" name="delay_hours" min="1" value="' . (int) $s['delay_hours'] . '"></p><p class="description">Se arriva l\'ordine il percorso si ferma da solo.</p>';
			} elseif ( $def[4] && 'welcome' !== $key ) {
				echo '<p>' . esc_html( $def[4][0] ) . ' <input type="text" name="value" value="' . esc_attr( $s['value'] ) . '"></p>';
			}
			if ( 'reactivation' === $key ) {
				echo '<p class="description">Chi non apre né clicca entro 30 giorni dal richiamo diventa inattivo.</p>';
			}
			echo '<p class="description">Clicca un blocco per modificarlo, «+» per aggiungerne. Le modifiche valgono dopo «Salva».</p></div>';
			echo '<div id="gifm-panel"></div><div id="gifm-mail" hidden><p><input type="text" id="gifm-subject" class="large-text" placeholder="Oggetto"></p>';
			self::editor( 'gifm_step_body', '', true, 'step' );
			echo '<p class="description">Segnaposto: {{nome}}, {{coupon}} (dopo un blocco «Crea coupon»), {{prodotti}} e {{link_carrello}} (carrello).</p></div></div></div>';
		}
		echo '<div class="gifm-bar">';
		self::button( 'Salva', 'save', 'button button-primary' );
		echo '<button type="submit" name="do" value="preview" class="button" formtarget="_blank">Anteprima email</button> ';
		self::test_field();
		echo '</div></form>';
		if ( ! $digest ) {
			$data = array(
				'steps'      => $s['steps'],
				'trigger'    => GIFM_Flow::TRIGGERS[ $key ],
				'conditions' => GIFM_Flow::CONDITIONS,
				'open'       => sanitize_key( $_GET['b'] ?? '' ),
			);
			echo '<script>window.gifmFlow=' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';</script>';
		}
	}

	private static function tab_iscritti(): void {
		global $wpdb;
		$table  = GIFM_Schema::table( 'subscribers' );
		$search = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
		echo '<h2>Iscritti</h2><ul>';
		foreach ( $wpdb->get_results( "SELECT status, COUNT(*) n FROM $table GROUP BY status" ) as $row ) {
			echo '<li>' . esc_html( $row->status ) . ': ' . (int) $row->n . '</li>';
		}
		echo '</ul><h3>Aggiungi a mano</h3><p>Solo per indirizzi che ti hanno dato il consenso, e per le tue prove.</p>';
		self::form_open( 'gifm_subscriber' );
		echo '<input type="email" name="email" placeholder="email" required> <input type="text" name="first_name" placeholder="nome"> ';
		self::button( 'Aggiungi', 'add' );
		echo '</form><h3>Cerca</h3><form method="get"><input type="hidden" name="page" value="gif-mailing"><input type="hidden" name="tab" value="iscritti"><input type="search" name="s" value="' . esc_attr( $search ) . '" placeholder="email"> ';
		submit_button( 'Cerca', 'secondary', '', false );
		echo '</form><table class="widefat striped"><thead><tr><th>Email</th><th>Nome</th><th>Stato</th><th>Consenso</th><th>Tracciamento</th><th></th></tr></thead><tbody>';
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE email LIKE %s ORDER BY id DESC LIMIT 50", '%' . $wpdb->esc_like( $search ) . '%' ) );
		foreach ( $rows as $row ) {
			echo '<tr><td>' . esc_html( $row->email ) . '</td><td>' . esc_html( "$row->first_name $row->last_name" ) . '</td><td>' . esc_html( $row->status ) . '</td><td>' . esc_html( "$row->consent_at $row->consent_source" ) . '</td><td>' . ( $row->tracking ? 'sì' : 'no' ) . '</td><td>';
			self::form_open( 'gifm_subscriber', 'onsubmit="return confirm(\'Confermi?\')"' );
			echo '<input type="hidden" name="email" value="' . esc_attr( $row->email ) . '">';
			self::button( 'Disiscrivi', 'unsubscribe' );
			self::button( 'Cancella dati', 'delete' );
			echo '</form></td></tr>';
		}
		echo '</tbody></table>';
	}
}
