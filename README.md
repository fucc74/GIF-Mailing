# GIF Mailing

## Installazione (negozio)
Copia `gif-mailing/` in `wp-content/plugins/` e attivalo.

In `wp-config.php`:

```php
define( 'GIFM_AWS_ACCESS_KEY', '...' );
define( 'GIFM_AWS_SECRET_KEY', '...' );
define( 'GIFM_AWS_REGION', '...' );            // regione europea di SES
define( 'GIFM_TEST_RECIPIENTS', 'tu@example.com' );
// Modalità di prova attiva finché non scrivi esplicitamente:
// define( 'GIFM_TEST_MODE', false );
```

Cron di Hostinger, ogni 5 minuti:

```
php /home/UTENTE/domains/DOMINIO/public_html/wp-content/plugins/gif-mailing/bin/cron.php
```

La chiave IAM deve avere solo il permesso `ses:SendEmail`.

## Export da MailPoet
Seleziona almeno **Email** e **Stato Globale**; consigliati Nome, Cognome, Stato della lista,
data e IP di conferma, origine. Il file vero non va mai nel repository.

## Rimbalzi e lamentele
1. In SNS (stessa regione di SES) crea un topic e metti l'ARN in `wp-config.php`: `define( 'GIFM_SNS_TOPIC_ARN', 'arn:aws:sns:...' );`
2. Aggiungi al topic una sottoscrizione HTTPS verso `https://<negozio>/wp-json/gif-mailing/v1/sns` (senza «raw message delivery»). Si conferma da sola.
3. In SES, sull'identità del dominio, manda le notifiche di Bounce e Complaint a quel topic.

## Uso
- **Campagne:** bozza, anteprima, prova, poi «Programma» o «Invia adesso». Serve il cron.
- **Casella al checkout:** spenta. Si accende con `define( 'GIFM_CHECKOUT_OPTIN', true );` (testo: `GIFM_CHECKOUT_TEXT`).
  Facoltativa, con conferma via email. Prima togli l'eventuale casella di MailPoet, o i clienti ne vedono due.
  L'email di conferma passa da WP-Cron.
- **Campagne programmate:** se al momento dell'invio il ritardo supera le 24 ore (cron fermo), la campagna non parte:
  torna in bozza e compare un avviso in admin.
- **Controllo dell'invio:** in Impostazioni ci sono ultimo giro del cron e ultimo errore. Se il cron è fermo da oltre
  30 minuti con qualcosa in attesa, o SES dà errore, compare un avviso in admin e parte al massimo un'email al giorno
  all'amministratore con `wp_mail`. Il controllo usa WP-Cron e il caricamento dell'admin.
- **Duplica e Modifica:** «Duplica» crea una bozza uguale (senza coda né numeri). «Modifica» su una programmata la
  riporta in bozza con la data già scritta: va riconfermata con «Programma».
- **Storico:** newsletter partite, con data, destinatari, numeri ed email consultabile.
- **Impostazioni:** mittente, risposte, indirizzi di prova, casella al checkout e controllo DNS/SES.
  Le costanti in `wp-config.php`, se presenti, hanno la precedenza. Per il controllo la chiave AWS ha bisogno anche di
  `ses:GetEmailIdentity` e `ses:GetAccount`.
- **Automazioni:** tutte spente di default. Accendile una alla volta.
  Schema a blocchi (email, attesa, coupon, lista, condizione, fine): a sinistra lo schema, a destra il blocco scelto.
  Spegnendone una, i percorsi già avviati si fermano e non ripartono.
  Attivando «Non compra da tempo» partono email a tutti i clienti già fermi da quel periodo.
- **Tracciamento:** solo con consenso (casella facoltativa nel modulo, o «Consenso al tracciamento» nell'export MailPoet). Aggiorna l'informativa privacy.
- Facoltativa: `GIFM_SITE_URL` (sito da cui leggere gli articoli).

## Test
Serve anche WooCommerce attivo sul WordPress di prova.
Su un WordPress usa e getta (`WP_ENVIRONMENT_TYPE` = `local`): svuota le tabelle `gifm_*`.

```
WP_LOAD=/percorso/wp-load.php php tests/run.php
```

## Iscrizioni (fase 2)
Sul **sito principale** installa `gif-mailing-ponte/` e metti lo shortcode `[gif_iscrizione]` in una pagina.

Chiave condivisa, identica nei due `wp-config.php` (almeno 32 caratteri, es. `openssl rand -hex 32`):

```php
define( 'GIFM_HMAC_SECRET', '...' );
```

Facoltative: `GIFM_CONSENT_TEXT` e `GIFM_ENGINE_URL` (principale), `GIFM_SIGNUP_LIST` (negozio).

**Non pubblicare il modulo finché sei in modalità di prova:** le conferme partono solo verso gli indirizzi autorizzati.
