<?php
declare(strict_types=1);

namespace Familie;

use PDO;

/**
 * Anmeldung in zwei Stufen:
 *
 * 1. Gerät: einmal mit dem Familien-Passwort anmelden, danach bleibt das Gerät
 *    angemeldet (Cookie, HttpOnly, nur HTTPS). Ohne das sieht niemand im Internet etwas.
 * 2. Profil: Kinder tippen ihr Bild an. Eltern brauchen zusätzlich ihre PIN.
 *    Ohne "angemeldet bleiben" (Tablet, Küche) sperrt die Eltern-Ansicht nach
 *    einigen Minuten ohne Nutzung wieder.
 *
 * Sonderfall Küchen-Display: Ein Elternteil schaltet das Gerät einmal mit PIN in den
 * Küchenmodus. Dann zeigt es ohne Profil den Familienkalender und die Listen. Fürs
 * Budget gibt ein Elternteil kurz seine PIN ein; danach sperrt es nach wenigen Minuten
 * ohne Nutzung von selbst wieder.
 */
final class Auth
{
    public const COOKIE = 'fd_session';

    /** Fehlversuche: [Anzahl, Zeitfenster in Sekunden] */
    private const LIMITS = [
        'password' => [10, 900],
        'password-all' => [50, 3600],
        'pin' => [5, 900],
        'pin-ip' => [20, 900],
        'backup' => [5, 3600],
        'widget' => [20, 900],
    ];

    /** @var list<string> Set-Cookie-Zeilen für die Antwort */
    public array $cookies = [];

    /** @var array<string,mixed>|null */
    private ?array $session = null;
    private bool $sessionLoaded = false;

    public function __construct(
        private readonly PDO $pdo,
        private readonly Config $config,
        private readonly Request $request,
        private readonly int $now,
    ) {
    }

    // --- Gerät ------------------------------------------------------------------

    /** @return array<string,mixed> die Sitzung dieses Geräts, sonst 401 */
    public function requireDevice(): array
    {
        $session = $this->session();
        if ($session === null) {
            throw new HttpError(401, 'Bitte dieses Gerät mit dem Familien-Passwort anmelden', 'login_required');
        }
        return $session;
    }

    /** @return array<string,mixed>|null */
    public function session(): ?array
    {
        if ($this->sessionLoaded) {
            return $this->session;
        }
        $this->sessionLoaded = true;
        $token = (string) ($this->request->cookies[self::COOKIE] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM sessions WHERE token_hash = ? AND expires_at > ?');
        $stmt->execute([hash('sha256', $token), $this->now]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        // Angemeldet bleiben, solange das Gerät genutzt wird.
        $expires = $this->now + $this->config->deviceDays * 86400;
        if ($expires - (int) $row['expires_at'] > 3600) {
            $this->pdo->prepare('UPDATE sessions SET expires_at = ? WHERE token_hash = ?')->execute([$expires, $row['token_hash']]);
            $row['expires_at'] = $expires;
            $this->setCookie($token, $expires);
        }
        return $this->session = $row;
    }

    public function login(string $password): void
    {
        $ip = $this->request->ip;
        $this->throttle('password', $ip);
        $this->throttle('password-all', '*');
        if ($this->config->familyPasswordHash === '') {
            throw new HttpError(503, 'Familien-Passwort ist noch nicht eingerichtet (config.php)');
        }
        if ($password === '' || !password_verify($password, $this->config->familyPasswordHash)) {
            $this->fail('password', $ip);
            $this->fail('password-all', '*');
            throw new HttpError(401, 'Passwort stimmt nicht', 'login_required');
        }
        $token = bin2hex(random_bytes(32));
        $expires = $this->now + $this->config->deviceDays * 86400;
        $this->pdo->prepare('INSERT INTO sessions (token_hash, created_at, expires_at) VALUES (?, ?, ?)')
            ->execute([hash('sha256', $token), $this->now, $expires]);
        $this->pdo->prepare('DELETE FROM sessions WHERE expires_at <= ?')->execute([$this->now]);
        $this->setCookie($token, $expires);
        $this->sessionLoaded = false;
    }

    public function logout(): void
    {
        $session = $this->session();
        if ($session !== null) {
            $this->pdo->prepare('DELETE FROM sessions WHERE token_hash = ?')->execute([$session['token_hash']]);
        }
        $this->setCookie('', 1);
        $this->session = null;
    }

    // --- Profil -----------------------------------------------------------------

    /** @return array<string,mixed> */
    public function chooseProfile(int $profileId, string $pin, bool $remember): array
    {
        $session = $this->requireDevice();
        $profile = $this->profile($profileId);
        if ($profile === null) {
            throw new HttpError(404, 'Unbekanntes Profil');
        }
        $kitchen = (bool) $session['kitchen'];
        if ($kitchen && $profile['role'] !== 'parent') {
            throw new HttpError(409, 'Am Küchen-Display gibt es keine Kinder-Profile');
        }
        if ($profile['role'] === 'parent') {
            $this->verifyPin($profile, $session, $pin);
        }
        return $this->enterProfile($session, $profile, $remember);
    }

    /**
     * Elternteil hat sich mit Fingerabdruck/Face ID ausgewiesen (Passkeys::verify() vorher).
     * Nicht am Küchen-Display: dort bleibt die PIN.
     */
    public function enterWithPasskey(array $session, array $profile, bool $remember): array
    {
        if ((int) $session['kitchen'] || $profile['role'] !== 'parent') {
            throw new HttpError(409, 'Fingerabdruck/Face ID nur für Eltern am eigenen Handy');
        }
        return $this->enterProfile($session, $profile, $remember);
    }

    public function parentProfile(int $id): array
    {
        $profile = $this->profile($id);
        if ($profile === null || $profile['role'] !== 'parent') {
            throw new HttpError(404, 'Unbekanntes Elternprofil');
        }
        return $profile;
    }

    private function enterProfile(array $session, array $profile, bool $remember): array
    {
        $kitchen = (bool) $session['kitchen'];
        $profileId = (int) $profile['id'];
        $remember = $remember && !$kitchen;
        $until = $profile['role'] === 'parent' ? $this->parentUntil($remember, $kitchen) : null;
        $this->pdo->prepare('UPDATE sessions SET profile_id = ?, parent_until = ?, parent_remember = ? WHERE token_hash = ?')
            ->execute([$profileId, $until, (int) ($remember && $until !== null), $session['token_hash']]);
        $this->sessionLoaded = false;
        return self::publicProfile($profile);
    }

    /** Gerät mit der PIN eines Elternteils zum Küchen-Display machen. */
    public function startKitchen(int $profileId, string $pin): void
    {
        $session = $this->requireDevice();
        $profile = $this->profile($profileId);
        if ($profile === null || $profile['role'] !== 'parent') {
            throw new HttpError(403, 'Nur Eltern können das Küchen-Display einrichten');
        }
        $this->verifyPin($profile, $session, $pin);
        $this->pdo->prepare('UPDATE sessions SET kitchen = 1, profile_id = NULL, parent_until = NULL, parent_remember = 0 WHERE token_hash = ?')
            ->execute([$session['token_hash']]);
        $this->sessionLoaded = false;
    }

    /** Küchenmodus beenden; nur wenn gerade ein Elternteil mit PIN entsperrt hat. */
    public function stopKitchen(): void
    {
        $session = $this->requireDevice();
        if (!(int) $session['kitchen']) {
            throw new HttpError(409, 'Dieses Gerät ist kein Küchen-Display');
        }
        $this->requireParent();
        $this->pdo->prepare('UPDATE sessions SET kitchen = 0, profile_id = NULL, parent_until = NULL, parent_remember = 0 WHERE token_hash = ?')
            ->execute([$session['token_hash']]);
        $this->sessionLoaded = false;
    }

    public function isKitchen(): bool
    {
        $session = $this->session();
        return $session !== null && (int) $session['kitchen'] === 1;
    }

    /**
     * Wer darf Listen sehen und ändern? Eltern mit PIN und das Küchen-Display.
     * @return string Name für "hinzugefügt von"
     */
    public function requireListAccess(): string
    {
        if ($this->isKitchen()) {
            $me = $this->me();
            return $me['parent_unlocked'] ? (string) $me['profile']['name'] : 'Küche';
        }
        return (string) $this->requireParent()['name'];
    }

    /** Profil abwählen (Profil wechseln). */
    public function clearProfile(): void
    {
        $session = $this->requireDevice();
        $this->pdo->prepare('UPDATE sessions SET profile_id = NULL, parent_until = NULL, parent_remember = 0 WHERE token_hash = ?')
            ->execute([$session['token_hash']]);
        $this->sessionLoaded = false;
    }

    /**
     * Eltern-Ansicht sofort sperren; das Profil bleibt gewählt, die PIN wird wieder nötig.
     * Am Küchen-Display geht es zurück zur Küchen-Ansicht ohne Profil.
     */
    public function lock(): void
    {
        $session = $this->requireDevice();
        $profile = (int) $session['kitchen'] ? 'profile_id = NULL, ' : '';
        $this->pdo->prepare("UPDATE sessions SET {$profile}parent_until = NULL, parent_remember = 0 WHERE token_hash = ?")
            ->execute([$session['token_hash']]);
        $this->sessionLoaded = false;
    }

    /** @return array{profile: array<string,mixed>|null, parent_unlocked: bool, kitchen: bool, locks_at: int|null} */
    public function me(): array
    {
        $session = $this->requireDevice();
        $profile = $session['profile_id'] !== null ? $this->profile((int) $session['profile_id']) : null;
        $unlocked = $profile !== null && $profile['role'] === 'parent' && (int) ($session['parent_until'] ?? 0) > $this->now;
        return [
            'profile' => $profile ? self::publicProfile($profile) : null,
            'parent_unlocked' => $unlocked,
            'kitchen' => (bool) $session['kitchen'],
            // Wann die Eltern-Ansicht ohne Nutzung sperrt (Unix-Zeit), für die Anzeige am Küchen-Display
            'locks_at' => $locksAt = ($unlocked && !(int) $session['parent_remember'] ? (int) $session['parent_until'] : null),
            'locks_in' => $locksAt === null ? null : $locksAt - $this->now,   // Sekunden, unabhängig von der Uhr des Geräts
        ];
    }

    /** Wer fragt? Gewähltes Profil dieses Geräts; Eltern nur mit gültiger PIN. @return array<string,mixed> */
    public function currentProfile(): array
    {
        $session = $this->requireDevice();
        $profile = $session['profile_id'] !== null ? $this->profile((int) $session['profile_id']) : null;
        if ($profile === null) {
            throw new HttpError(401, 'Profil wählen', 'profile_required');
        }
        if ($profile['role'] === 'parent') {
            if ((int) ($session['parent_until'] ?? 0) <= $this->now) {
                throw new HttpError(401, 'Eltern-PIN nötig', 'pin_required');
            }
            if (!(int) $session['parent_remember']) {
                // Sperre schiebt sich bei jeder Nutzung nach hinten.
                $this->pdo->prepare('UPDATE sessions SET parent_until = ? WHERE token_hash = ?')
                    ->execute([$this->parentUntil(false, (bool) $session['kitchen']), $session['token_hash']]);
            }
        }
        return $profile;
    }

    public function requireParent(): array
    {
        $profile = $this->currentProfile();
        if ($profile['role'] !== 'parent') {
            throw new HttpError(403, 'Nur für Eltern');
        }
        return $profile;
    }

    // --- Handy-Widget ------------------------------------------------------------

    /** @return array<string,mixed> Elternteil, mit dessen Schlüssel (Kopfzeile X-Widget-Token) das Widget fragt; sonst 401 */
    public function widgetProfile(): array
    {
        $ip = $this->request->ip;
        $this->throttle('widget', $ip);
        $given = $this->request->header('x-widget-token');
        $row = null;
        if (preg_match('/^[a-f0-9]{64}$/', $given)) {
            $stmt = $this->pdo->prepare('SELECT w.id AS widget_id, p.* FROM widget_tokens w JOIN profiles p ON p.id = w.profile_id WHERE w.token_hash = ?');
            $stmt->execute([hash('sha256', $given)]);
            $row = $stmt->fetch() ?: null;
        }
        if ($row === null || $row['role'] !== 'parent') {
            $this->fail('widget', $ip);
            throw new HttpError(401, 'Widget ist nicht (mehr) gekoppelt', 'widget_unpaired');
        }
        $this->pdo->prepare('UPDATE widget_tokens SET last_used_at = ? WHERE id = ?')->execute([$this->now, $row['widget_id']]);
        unset($row['widget_id']);
        return $row;
    }

    // --- Backup-Schlüssel -------------------------------------------------------

    public function requireBackupToken(): void
    {
        $ip = $this->request->ip;
        $this->throttle('backup', $ip);
        $given = $this->request->header('x-backup-token');
        if ($this->config->backupTokenHash === '' || $given === ''
            || !hash_equals($this->config->backupTokenHash, hash('sha256', $given))) {
            $this->fail('backup', $ip);
            throw new HttpError(403, 'Backup-Schlüssel fehlt oder stimmt nicht');
        }
    }

    // --- Hilfen -----------------------------------------------------------------

    /** @return array<string,mixed>|null */
    private function profile(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM profiles WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** @param array<string,mixed> $p @return array<string,mixed> */
    public static function publicProfile(array $p): array
    {
        $photo = empty($p['photo']) ? null
            // ?v= wechselt mit dem Dateinamen, damit ein neues Foto nicht aus dem Browser-Speicher kommt
            : '/api/profiles/' . (int) $p['id'] . '/photo?v=' . substr(sha1((string) $p['photo']), 0, 8);
        return [
            'id' => (int) $p['id'], 'name' => $p['name'], 'role' => $p['role'], 'avatar' => $p['avatar'], 'color' => $p['color'],
            'photo' => $photo,
        ];
    }

    private function parentUntil(bool $remember, bool $kitchen = false): int
    {
        if ($kitchen) {
            return $this->now + $this->config->kitchenUnlockMinutes * 60;
        }
        return $this->now + ($remember ? $this->config->parentRememberDays * 86400 : $this->config->parentIdleMinutes * 60);
    }

    /** @param array<string,mixed> $profile @param array<string,mixed> $session */
    private function verifyPin(array $profile, array $session, string $pin): void
    {
        $key = $session['token_hash'];
        $this->throttle('pin', $key);
        $this->throttle('pin-ip', $this->request->ip);
        if (empty($profile['pin_hash'])) {
            throw new HttpError(409, 'Für dieses Profil ist noch keine PIN eingerichtet');
        }
        if (!password_verify($pin, (string) $profile['pin_hash'])) {
            $this->fail('pin', $key);
            $this->fail('pin-ip', $this->request->ip);
            throw new HttpError(401, 'PIN stimmt nicht', 'pin_required');
        }
    }

    private function throttle(string $kind, string $key): void
    {
        [$max, $window] = self::LIMITS[$kind];
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM auth_failures WHERE kind = ? AND key = ? AND at > ?');
        $stmt->execute([$kind, $key, $this->now - $window]);
        if ((int) $stmt->fetchColumn() >= $max) {
            throw new HttpError(429, 'Zu viele Fehlversuche. Bitte später noch einmal probieren.');
        }
    }

    private function fail(string $kind, string $key): void
    {
        $this->pdo->prepare('INSERT INTO auth_failures (kind, key, at) VALUES (?, ?, ?)')->execute([$kind, $key, $this->now]);
        $this->pdo->prepare('DELETE FROM auth_failures WHERE at < ?')->execute([$this->now - 86400]);
    }

    private function setCookie(string $value, int $expires): void
    {
        $parts = [
            self::COOKIE . '=' . $value,
            'Path=/',
            'Expires=' . gmdate('D, d M Y H:i:s \G\M\T', $expires),
            'HttpOnly',
            'SameSite=Strict',
        ];
        if ($this->config->secureCookies) {
            $parts[] = 'Secure';
        }
        $this->cookies = [implode('; ', $parts)];
    }
}
