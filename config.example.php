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
