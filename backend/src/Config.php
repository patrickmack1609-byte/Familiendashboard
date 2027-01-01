<?php
declare(strict_types=1);

namespace Familie;

/** Einstellungen aus config.php (liegt außerhalb von public/ und wird nicht eingecheckt). */
final class Config
{
    public function __construct(
        public readonly string $dbPath,
        public readonly ?string $seedFile = null,
        public readonly string $timezone = 'Europe/Berlin',
        /** password_hash() des Familien-Passworts, mit dem ein Gerät einmalig angemeldet wird */
        public readonly string $familyPasswordHash = '',
        /** SHA-256 des Backup-Schlüssels für /api/admin/backup (leer = Backup aus) */
        public readonly string $backupTokenHash = '',
        /** Wie lange ein Gerät angemeldet bleibt (verlängert sich bei jeder Nutzung) */
        public readonly int $deviceDays = 365,
        /** Eltern-PIN ohne "angemeldet bleiben": sperrt nach so vielen Minuten ohne Nutzung */
        public readonly int $parentIdleMinutes = 10,
        /** Eltern-PIN mit "angemeldet bleiben" (eigenes Handy) */
        public readonly int $parentRememberDays = 90,
        /** Küchen-Display: Eltern-PIN (Budget) sperrt nach so vielen Minuten ohne Nutzung */
        public readonly int $kitchenUnlockMinutes = 2,
        /** Kontakt für die Push-Dienste (VAPID "sub"), z. B. mailto:familie@deine-domain.de */
        public readonly string $pushContact = '',
        /** Cookies nur über HTTPS (lokal zum Ausprobieren auf false setzen) */
        public readonly bool $secureCookies = true,
        /** Skill-ID des eigenen Alexa-Skills (amzn1.ask.skill.…); leer = Alexa aus */
        public readonly string $alexaSkillId = '',
        /** Nur für Tests: eigene Stammzertifikate statt der des Servers */
        public readonly ?string $alexaCaFile = null,
        /** Kalender-ID des Google-Kalenders „Familie“ (…@group.calendar.google.com); leer = Beispieltermine */
        public readonly string $googleCalendarId = '',
        /** Schlüsseldatei des Google-Dienstkontos (JSON), Standard: data/google-dienstkonto.json */
        public readonly string $googleKeyFile = '',
        /** Lohn-Postfach für Verdienstnachweise per Mail: host, port, user, password, senders (Adresse → Name) */
        public readonly array $payslipMail = [],
        /**
         * Termin-Postfach für Arbeitstermine aus Outlook (leer = aus), siehe docs/outlook-termine.md.
         * @var array<string,mixed>
         */
        public readonly array $appointmentMailbox = [],
        /**
         * Ein gemeinsames App-Postfach (config app_postfach) für Termine und Verdienstnachweise:
         * Termin-Abruf sieht nur Mails mit Termin (iCalendar), Lohn-Abruf nur die übrigen.
         */
        public readonly bool $sharedAppMailbox = false,
        /** Backup auf Hetzner Storage Share: url, user, password, folder (leer = aus), siehe docs/storage-share.md */
        public readonly array $storageShare = [],
        /** Schlüssel für die Claude-API (Copilot); leer = Copilot aus, siehe docs/copilot.md */
        public readonly string $aiKey = '',
        public readonly string $aiModel = 'claude-sonnet-5-6',
    ) {
    }

    /** Ordner für die Profilfotos (neben der Datenbank, nie im Git und nicht im Web). */
    /** Belege-Archiv (Fotos der Kassenzettel), nicht im Web erreichbar */
    public function receiptDir(): string
    {
        return dirname($this->dbPath) . '/belege';
    }

    /** Anhänge der laufenden Copilot-Gespräche, höchstens einen Tag, nicht im Web erreichbar */
    public function copilotDir(): string
    {
        return dirname($this->dbPath) . '/copilot';
    }

    /** Monats- und Jahresabschlüsse der Budgetplanung (Excel), nicht im Web erreichbar */
    public function planExportDir(): string
    {
        return dirname($this->dbPath) . '/budgetplanung';
    }

    /** Verdienstnachweise (PDF), nicht im Web erreichbar */
    public function payslipDir(): string
    {
        return dirname($this->dbPath) . '/verdienstnachweise';
    }

    /** Ist das Lohn-Postfach eingerichtet? */
    public function payslipMailConfigured(): bool
    {
        return ($this->payslipMail['user'] ?? '') !== '' && ($this->payslipMail['password'] ?? '') !== '' && $this->payslipSenders() !== [];
    }

    /** @return array<string,string> freigegebene Absender (klein geschrieben) → Name des Elternteils */
    public function payslipSenders(): array
    {
        $out = [];
        foreach ((array) ($this->payslipMail['senders'] ?? []) as $addr => $name) {
            if (is_string($addr) && str_contains($addr, '@') && is_string($name) && trim($name) !== '') {
                $out[strtolower(trim($addr))] = trim($name);
            }
        }
        return $out;
    }

    public function photoDir(): string
    {
        return dirname($this->dbPath) . '/fotos';
    }

    /** Fotos der Rezepte (von Cookidoo geladen): privat, nicht im Web und nicht im Git */
    public function recipePhotoDir(): string
    {
        return dirname($this->dbPath) . '/rezeptbilder';
    }

    /** Schlüsseldatei des Google-Dienstkontos (neben der Datenbank, nie im Git und nicht im Web) */
    public function googleKey(): string
    {
        return $this->googleKeyFile !== '' ? $this->googleKeyFile : dirname($this->dbPath) . '/google-dienstkonto.json';
    }

    /** Zugang zu Cookidoo (entsteht mit backend/bin/cookidoo-anmelden.php, nie im Git und nicht im Web) */
    public function cookidooKeyFile(): string
    {
        return dirname($this->dbPath) . '/cookidoo.json';
    }

    /** Schlüssel für Push-Mitteilungen (entsteht beim ersten Gebrauch). */
    public function vapidFile(): string
    {
        return dirname($this->dbPath) . '/vapid.json';
    }

    /** @return array<string,string> leer, wenn etwas fehlt oder die Adresse kein HTTPS hat */
    private static function storageShare(mixed $c): array
    {
        $c = is_array($c) ? $c : [];
        $out = ['url' => trim((string) ($c['adresse'] ?? '')), 'user' => trim((string) ($c['benutzer'] ?? '')),
            'password' => trim((string) ($c['app_passwort'] ?? '')), 'folder' => trim((string) ($c['ordner'] ?? 'Familiendashboard'), " /")];
        $secure = preg_match('#^(https://|http://(127\.0\.0\.1|localhost)(:|/|$))#', $out['url']) === 1;
        return $secure && !in_array('', $out, true) ? $out : [];
    }

    /** @param array<string,mixed> $c */
    public static function fromArray(array $c, string $root): self
    {
        $payslipMail = is_array($c['payslip_mail'] ?? null) ? $c['payslip_mail'] : [];
        $appointmentMailbox = is_array($c['termin_postfach'] ?? null) ? $c['termin_postfach'] : [];
        $app = is_array($c['app_postfach'] ?? null) ? $c['app_postfach'] : [];
        $ai = is_array($c['ki'] ?? null) ? $c['ki'] : [];
        $shared = trim((string) ($app['benutzer'] ?? '')) !== '';
        if ($shared) {
            // Ein Postfach für beides (Strato Basic hat nur zwei): Absender gelten für Termine und Lohnnachweise.
            $server = (string) ($app['server'] ?? 'imap.strato.de');
            $port = (int) ($app['port'] ?? 993);
            $absender = (array) ($app['absender'] ?? []);
            $appointmentMailbox = ['server' => $server, 'port' => $port, 'benutzer' => (string) $app['benutzer'],
                'passwort' => (string) ($app['passwort'] ?? ''), 'absender' => $absender,
                'abruf_minuten' => (int) ($app['abruf_minuten'] ?? 3)];
            $payslipMail = ['host' => $server, 'port' => $port, 'user' => (string) $app['benutzer'],
                'password' => (string) ($app['passwort'] ?? ''), 'senders' => $absender];
        }
        return new self(
            dbPath: (string) ($c['db_path'] ?? $root . '/data/familiendashboard.db'),
            seedFile: $c['seed_file'] ?? (is_file($root . '/backend/seed.json') ? $root . '/backend/seed.json' : null),
            timezone: (string) ($c['timezone'] ?? 'Europe/Berlin'),
            familyPasswordHash: (string) ($c['family_password_hash'] ?? ''),
            backupTokenHash: strtolower((string) ($c['backup_token_hash'] ?? '')),
            deviceDays: (int) ($c['device_days'] ?? 365),
            parentIdleMinutes: (int) ($c['parent_idle_minutes'] ?? 10),
            parentRememberDays: (int) ($c['parent_remember_days'] ?? 90),
            kitchenUnlockMinutes: max(1, (int) ($c['kitchen_unlock_minutes'] ?? 2)),
            pushContact: (string) ($c['push_contact'] ?? ''),
            secureCookies: (bool) ($c['secure_cookies'] ?? true),
            alexaSkillId: trim((string) ($c['alexa_skill_id'] ?? '')),
            alexaCaFile: isset($c['alexa_ca_file']) ? (string) $c['alexa_ca_file'] : null,
            googleCalendarId: trim((string) ($c['google_calendar_id'] ?? '')),
            googleKeyFile: (string) ($c['google_key_file'] ?? ''),
            payslipMail: $payslipMail,
            appointmentMailbox: $appointmentMailbox,
            sharedAppMailbox: $shared,
            storageShare: self::storageShare($c['storage_share'] ?? null),
            aiKey: trim((string) ($ai['api_schluessel'] ?? '')),
            aiModel: trim((string) ($ai['modell'] ?? '')) ?: 'claude-sonnet-5-6',
        );
    }
}
