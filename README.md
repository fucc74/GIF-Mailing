# GIF Mailing

Newsletter e automazioni email per WordPress e WooCommerce, con invio tramite **Amazon SES**.

Gli iscritti restano nel tuo database, l'invio si paga a consumo e non ci sono servizi intermedi.
Niente dipendenze, niente fase di build, niente SDK.

> **Stato del progetto:** in prova. È coperto da test automatici su un WordPress locale, ma non è ancora stato usato
> per invii a iscritti veri, né verificato sulla resa nei principali programmi di posta.
> Parte in **modalità di prova** e finché non la spegni scrive solo agli indirizzi che autorizzi.

## Cosa fa

**Newsletter**
- Editor visuale e HTML, modelli modificabili, anteprima ed email di prova.
- Blocco automatico degli ultimi articoli e vetrina dei libri del negozio, con shortcode.
- Programmazione per data e ora (ora italiana), «Duplica», «Modifica» e storico degli invii.

**Automazioni a blocchi**
- Partenze: iscrizione, carrello abbandonato, acquisto, cliente fedele o fermo, anniversario, riattivazione.
- Blocchi: email, attesa, coupon personale, lista, condizione Sì/No, fine.
- Statistiche per ciascuna automazione. Tutte spente finché non le accendi.

**Iscritti e consenso**
- Doppio opt-in, con data, origine e testo del consenso salvati.
- Importazione da CSV di MailPoet, disiscritti compresi.
- Modulo sul sito dei contenuti e casella facoltativa al checkout.
- Disiscrizione con un clic (RFC 8058) e cancellazione dei dati personali.
- Aperture e clic registrati solo per chi ha acconsentito.

**Consegna e sicurezza**
- Rimbalzi e lamentele ricevuti da Amazon SNS, con verifica della firma.
- Mai due volte la stessa campagna allo stesso indirizzo: lo impedisce il database.
- Controllo dei record DNS e dell'identità SES dalla pagina Impostazioni.
- Avvisi se il cron si ferma o SES dà errore.

## Come è fatto

Il progetto è pensato per due installazioni WordPress: un sito di contenuti e un negozio sul sottodominio `shop.`.

| Plugin | Dove | A cosa serve |
|---|---|---|
| `gif-mailing/` | negozio | Il motore: archivio degli iscritti, campagne, automazioni, invio. |
| `gif-mailing-ponte/` | sito dei contenuti (facoltativo) | Modulo di iscrizione che passa l'indirizzo al negozio con una richiesta firmata (HMAC). Non conserva l'elenco e non invia email. |

Il dominio e il nome del sito si ricavano dall'installazione: il mittente predefinito è `newsletter@<dominio>`.

## Requisiti

- **Motore:** PHP 8.1 o successivo, MySQL o MariaDB, WordPress. WooCommerce per carrello, ordini, coupon, libri e checkout.
- **Ponte:** PHP 7.4 o successivo.
- Un account AWS con SES, il dominio verificato (DKIM) e l'uscita dalla sandbox per scrivere a chiunque.
- Un cron di sistema.

## Installazione

### 1. Plugin

Copia `gif-mailing/` in `wp-content/plugins/` del negozio e attivalo.

### 2. Configurazione

In `wp-config.php`:

```php
define( 'GIFM_AWS_ACCESS_KEY', '...' );
define( 'GIFM_AWS_SECRET_KEY', '...' );
define( 'GIFM_AWS_REGION', 'eu-south-1' );   // la regione di SES che hai scelto
define( 'GIFM_TEST_RECIPIENTS', 'tu@example.com' );
// La modalità di prova resta attiva finché non scrivi:
// define( 'GIFM_TEST_MODE', false );
```

Le chiavi stanno solo qui, mai nel database o nel repository.

La chiave IAM ha bisogno di `ses:SendEmail`; per il controllo dalla pagina Impostazioni anche di
`ses:GetEmailIdentity` e `ses:GetAccount`.

### 3. Cron

Ogni 5 minuti:

```
php /percorso/del/negozio/wp-content/plugins/gif-mailing/bin/cron.php
```

A ogni giro partono le campagne programmate, avanzano le automazioni e viene inviato un blocco di email
(50, modificabile con `GIFM_BATCH_SIZE`).

### 4. Rimbalzi e lamentele

1. In SNS, nella stessa regione di SES, crea un topic e aggiungi `define( 'GIFM_SNS_TOPIC_ARN', 'arn:aws:sns:...' );`.
2. Aggiungi al topic una sottoscrizione HTTPS verso `https://<negozio>/wp-json/gif-mailing/v1/sns`,
   senza «raw message delivery». Si conferma da sola.
3. In SES, sull'identità del dominio, manda le notifiche Bounce e Complaint a quel topic.

### 5. Modulo sul sito dei contenuti (facoltativo)

Installa `gif-mailing-ponte/` e metti lo shortcode `[gif_iscrizione]` in una pagina.
Serve la stessa chiave nei due `wp-config.php`, di almeno 32 caratteri (`openssl rand -hex 32`):

```php
define( 'GIFM_HMAC_SECRET', '...' );
```

Non pubblicare il modulo in modalità di prova: le conferme partono solo verso gli indirizzi autorizzati.

## Uso

Tutto è nel menu **GIF Mailing** del negozio: Campagne, Storico, Automazioni, Modelli, Iscritti, Importa, Impostazioni.

### Shortcode nelle email

```
[ultimi_articoli numero="4" stile="griglia" categoria="slug" riassunto="no"]
[libri id="12,34"]
[libri numero="4" stile="miniature" prezzo="no"]
```

Stili: `immagini`, `miniature`, `griglia`, `lista`. Senza `id`, i libri sono scelti a caso dalla categoria
`libri-di-fotografia` (si cambia con `categoria` o `GIFM_BOOK_CATEGORY`).

Segnaposto: `{{nome}}`, `{{coupon}}`, `{{prodotti}}`, `{{link_carrello}}`, `{{unsubscribe_url}}`.

### Da sapere

- Una campagna in ritardo di oltre 24 ore non parte: torna in bozza e compare un avviso.
- «Modifica» su una campagna programmata la riporta in bozza: va riprogrammata.
- Spegnendo un'automazione, i percorsi già avviati si fermano e non ripartono.
- Attivando «Non compra da tempo» partono email a tutti i clienti già fermi da quel periodo.
- La casella al checkout è spenta. Prima di accenderla togli quelle di altri plugin di newsletter.
- Per usare il tracciamento aggiorna l'informativa privacy.

### Importazione da MailPoet

Nel CSV servono almeno **Email** e **Stato Globale**; consigliati nome, cognome, stato della lista, data e IP
di conferma, origine. Il file con i dati veri non va mai nel repository.

### Impostazioni facoltative

Mittente, risposte, indirizzi di prova e casella al checkout si impostano dalla pagina Impostazioni.
Le costanti in `wp-config.php`, se presenti, hanno la precedenza.

| Costante | Uso |
|---|---|
| `GIFM_FROM_EMAIL`, `GIFM_FROM_NAME`, `GIFM_FROM_NAME_AUTO`, `GIFM_REPLY_TO` | Mittente e risposte |
| `GIFM_SITE_URL` | Sito da cui leggere gli articoli |
| `GIFM_ENGINE_URL` | (ponte) indirizzo del negozio |
| `GIFM_SIGNUP_LIST` | Lista di chi si iscrive |
| `GIFM_CHECKOUT_OPTIN`, `GIFM_CHECKOUT_TEXT` | Casella al checkout |
| `GIFM_CONSENT_TEXT`, `GIFM_TRACKING_TEXT` | (ponte) testi del modulo |
| `GIFM_BATCH_SIZE`, `GIFM_RATE_PER_SECOND` | Velocità di invio |

## Test

Servono WooCommerce attivo e un WordPress usa e getta con `WP_ENVIRONMENT_TYPE` = `local`:
**i test svuotano le tabelle `gifm_*`.**

```
WP_LOAD=/percorso/wp-load.php php tests/run.php
```

## Licenza

GPL, vedi [LICENSE](LICENSE).
