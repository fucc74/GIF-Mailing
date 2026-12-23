# GIF Mailing: newsletter propria

Note di progetto. Dominio e nomi veri non stanno nel repository: il plugin li ricava dal sito su cui è installato.

Plugin WordPress che un giorno sostituirà MailPoet, con invio tramite Amazon SES.
Finché non lo diciamo esplicitamente, **MailPoet resta attivo** e questo progetto non invia nulla a iscritti veri.

## Come lavorare
- Parla italiano, risposte brevi, una domanda alla volta. Se un'idea è sbagliata, dillo.
- Fai una fase alla volta e fermati per la revisione.

## Ambiente
- Due WordPress separati sullo **stesso hosting condiviso Hostinger**, senza staging.
  - Sito principale (contenuti). Va tenuto leggero: un errore qui è il danno peggiore.
  - Negozio: sul sottodominio `shop.` (WooCommerce, checkout a blocchi, solo e-book).
- Mittente: casella `newsletter@` del dominio principale (esistente). Non inventare altri indirizzi.
- Cookie e consenso: Complianz su entrambi i siti.
- PHP, MySQL, niente build step né dipendenze pesanti. Verifica la versione di PHP prima di usare sintassi recenti.

## Architettura
Repository con due plugin indipendenti.

### gif-mailing/ (il motore, solo sul negozio)
- **Unico archivio** degli iscritti. Niente tabelle duplicate sull'altro sito.
- Tabelle: iscritti, liste, appartenenze, campagne, coda, eventi, indirizzi bloccati.
- Invio con API Amazon SES (firma SigV4), coda a piccoli blocchi.
- Cron vero di Hostinger (non solo WP-Cron), con blocco contro le esecuzioni sovrapposte.
- Rimbalzi e lamentele ricevuti da SNS, con verifica della firma del messaggio.
- Disiscrizione con un clic, intestazioni List-Unsubscribe e List-Unsubscribe-Post (RFC 8058).
- Conferma dell'iscrizione via email (doppio opt-in), con data, origine e testo del consenso salvati.
- Più avanti: automazioni (benvenuto con coupon, carrello abbandonato, riattivazione).

### gif-mailing-ponte/ (solo sul sito principale)
- Il modulo di iscrizione invia l'indirizzo al motore con una richiesta firmata (HMAC, con scadenza e protezione dai ripetuti).
- Se il negozio non risponde, mette l'indirizzo in una coda locale e riprova.
- Non invia email e non conserva l'elenco.
- Deve funzionare senza aggiornamenti frequenti.

## Newsletter
- Modelli fissi in HTML, **nessun editor a trascinamento**.
- Blocco «ultimi articoli» automatico, letto dal motore via REST del sito principale (/wp-json/wp/v2/posts), con cache.
- Programmazione per data e ora, fuso Europe/Rome.

## Regole non negoziabili
1. Nessuna chiave (AWS, HMAC) nel codice o nel repository. Si configurano in wp-config.php.
2. Mai due email della stessa campagna allo stesso indirizzo: vincolo univoco nel database, non solo controllo nel codice.
3. Chi è disiscritto, bloccato, rimbalzato o ha segnalato spam non riceve più nulla, anche se reimportato. Unica eccezione: chi si è disiscritto può reiscriversi dal modulo, confermando via email.
4. **Modalità di prova attiva di default**: invia solo agli indirizzi di una lista autorizzata in configurazione.
5. Nessuna modifica ai coupon WooCommerce esistenti. Se servono codici, se ne creano di nuovi.
6. Sanitizzazione, escape, nonce, controllo dei permessi e query preparate ovunque.
7. Un errore del plugin non deve bloccare il sito né il checkout.

## Cose già presenti da non rompere
- Plugin «SDF Sincronizzazione iscritti» su entrambi i siti (MailPoet, orario). Si spegne solo a migrazione finita.
- Plugin «SDF Recesso e-book» sul negozio (casella al checkout e sopra Google Pay).

## Fasi
1. Schema del database, importazione da CSV esportato da MailPoet (disiscritti compresi), disiscrizione, coda e invio SES in modalità di prova.
2. Plugin ponte e doppio opt-in.
3. Rimbalzi, lamentele e statistiche (aperture, clic).
4. Modelli di newsletter e programmazione, prova su un piccolo gruppo in parallelo a MailPoet.
5. Automazioni.
6. Migrazione completa, spegnimento di MailPoet e della sincronizzazione.

Ogni fase si chiude con test automatici su coda, disiscrizione e firma delle richieste.

## Fuori dal codice (li fa il proprietario)
Account AWS, scelta della regione europea, verifica del dominio (DKIM, SPF, DMARC su Hostinger), richiesta di uscita dalla sandbox di SES, cron nel pannello Hostinger.
Aggiornare anche l'informativa privacy quando si inizia a usare SES.
