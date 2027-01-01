<?php
// Einstellungen des Familiendashboards.
// Kopieren nach config.php (gleicher Ordner, wird nicht eingecheckt) und ausfüllen.
// Werte erzeugen: siehe docs/setup-strato.md, Schritt 3.

return [
    // Familien-Passwort, mit dem jedes Gerät einmalig angemeldet wird.
    // Erzeugen mit:  php backend/bin/passwort-hash.php
    'family_password_hash' => '',

    // Schlüssel, mit dem der Raspberry Pi nachts das Backup abholt (optional).
    // Erzeugen mit:  php backend/bin/backup-schluessel.php   (hier nur den Hash eintragen)
    'backup_token_hash' => '',

    // Nächtliches Backup auf Hetzner Storage Share, siehe docs/storage-share.md (leer = aus).
    'storage_share' => [
        'adresse' => '',       // z. B. https://nx12345.your-storageshare.de
        'benutzer' => '',      // eigener Benutzer nur für die App, z. B. app-backup
        'app_passwort' => '',  // dort unter Einstellungen → Sicherheit erzeugt, nicht das normale Passwort
        'ordner' => 'Familiendashboard',
    ],

    'timezone' => 'Europe/Berlin',

    // Eltern-PIN ohne "angemeldet bleiben" (Tablet, Küche): Sperre nach X Minuten ohne Nutzung
    'parent_idle_minutes' => 10,
    // Küchen-Display: nach Eltern-PIN (z. B. fürs Budget) sperrt es nach X Minuten ohne Nutzung
    'kitchen_unlock_minutes' => 2,
    // Eltern-PIN mit "angemeldet bleiben" (eigenes Handy)
    'parent_remember_days' => 90,
    // Gerät bleibt so lange angemeldet (verlängert sich bei jeder Nutzung)
    'device_days' => 365,

    // Kontakt für die Push-Dienste von Google/Apple/Mozilla (Pflichtangabe bei Web-Push)
    'push_contact' => 'mailto:familie@deine-domain.de',

    // Eigener Alexa-Skill (Essensplan und Einkaufsliste per Sprache), siehe docs/alexa.md.
    // Skill-ID aus der Alexa-Konsole; leer lassen = Alexa aus.
    'alexa_skill_id' => '',

    // Copilot (Fragen und Anweisungen an eine KI, nur für Eltern), siehe docs/copilot.md. Leer = aus.
    // Schlüssel aus der Claude Console (platform.claude.com); nur hier eintragen, nie in den Chat oder ins Git.
    'ki' => [
        'api_schluessel' => '',
        'modell' => 'claude-sonnet-5-6',   // stärker, doppelt so teuer je Token: claude-opus-5-6
    ],

    // Google-Kalender „Familie“ lesen und schreiben, siehe docs/google-kalender.md.
    // Kalender-ID aus den Google-Kalender-Einstellungen (…@group.calendar.google.com); leer = Beispieltermine.
    // Die Schlüsseldatei des Dienstkontos liegt in data/google-dienstkonto.json.
    'google_calendar_id' => '',

    // Ein gemeinsames App-Postfach für Arbeitstermine (Outlook) UND Verdienstnachweise (empfohlen, weil
    // Strato Hosting Basic nur zwei Postfächer hat). Ist es ausgefüllt, gelten payslip_mail und
    // termin_postfach weiter unten nicht. Mails mit Termin gehen in den Kalender, Mails mit PDF zu den
    // Verdienstnachweisen; jede Mail wird nach dem Abholen gelöscht. Siehe docs/outlook-termine.md.
    'app_postfach' => [
        'server' => 'imap.strato.de',
        'port' => 993,
        'benutzer' => '',      // z. B. app@deine-domain.de (leer = aus)
        'passwort' => '',
        // Nur Mails von diesen Adressen werden übernommen (Arbeits- und Lohn-Absender) => Vorname wie in der App
        'absender' => [
            // 'vorname.nachname@firma.de' => 'Vorname',
        ],
    ],

    // Verdienstnachweise per Mail, siehe docs/verdienstnachweise.md.
    // Eigenes Postfach auf der Domain (im Strato-Kundenbereich anlegen); leer = aus.
    // senders: nur Mails von diesen Adressen werden übernommen (Adresse => Vorname wie in der App).
    'payslip_mail' => [
        'host' => 'imap.strato.de',
        'port' => 993,
        'user' => '',          // z. B. lohn@deine-domain.de
        'password' => '',
        'senders' => [
            // 'vorname.nachname@firma.de' => 'Vorname',
        ],
    ],

    // Arbeitstermine aus Outlook: Termin-Postfach, siehe docs/outlook-termine.md (weglassen = aus).
    // 'termin_postfach' => [
    //     'server' => 'imap.strato.de',
    //     'port' => 993,
    //     'benutzer' => 'termine@deine-domain.de',
    //     'passwort' => '',
    //     // Arbeits-Adressen => Name des Elternprofils (nur diese Absender werden übernommen)
    //     'absender' => [
    //         'vorname.nachname@firma.de' => 'Elternteil 1',
    //     ],
    //     'abruf_minuten' => 3,
    // ],

    // Nur zum Ausprobieren auf dem eigenen Rechner ohne HTTPS auf false setzen.
    'secure_cookies' => true,

    // Standard: data/familiendashboard.db neben backend/ und public/
    // 'db_path' => __DIR__ . '/data/familiendashboard.db',
];
