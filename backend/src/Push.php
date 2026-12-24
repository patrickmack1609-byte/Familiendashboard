<?php
declare(strict_types=1);

namespace Familie;

use PDO;

/**
 * Web-Push-Mitteilungen aufs Handy (RFC 8030/8291/8292), ohne Zusatzpakete.
 *
 * Läuft auf dem Strato-Webspace ohne Hintergrunddienst: Die Mitteilung wird direkt
 * beim Speichern (neuer Wunsch, neuer Termin) an den Push-Dienst des Handys geschickt
 * (Google bei Android/Chrome, Apple bei iPhone, Mozilla bei Firefox).
 *
 * Schlüssel (VAPID) entstehen beim ersten Gebrauch in data/vapid.json.
 */
final class Push
{
    /** DER-Kopf eines öffentlichen P-256-Schlüssels; danach folgen die 65 Bytes des Punkts. */
    public const P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    /** @var \Closure(string, array<string,string>, string): int */
    private readonly \Closure $transport;

    /**
     * @param callable|null $transport (url, headers, body) => HTTP-Status; für Tests ersetzbar
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $keyFile,
        private readonly string $contact,
        private readonly int $now,
        ?callable $transport = null,
    ) {
        $this->transport = $transport ? \Closure::fromCallable($transport) : \Closure::fromCallable([self::class, 'httpPost']);
    }

    // --- Abos ---------------------------------------------------------------------

    /** @param array<string,mixed> $sub {endpoint, keys: {p256dh, auth}} */
    public function subscribe(int $profileId, array $sub): void
    {
        $endpoint = is_string($sub['endpoint'] ?? null) ? $sub['endpoint'] : '';
        $p256dh = self::b64d((string) ($sub['keys']['p256dh'] ?? ''));
        $auth = self::b64d((string) ($sub['keys']['auth'] ?? ''));
        if (!preg_match('#^https://[^\s/]+/#', $endpoint) || strlen($endpoint) > 1000 || strlen($p256dh) !== 65 || $p256dh[0] !== "\x04" || strlen($auth) !== 16) {
            throw new HttpError(400, 'Ungültiges Push-Abo');
        }
        $this->pdo->prepare('INSERT INTO push_subscriptions (profile_id, endpoint, p256dh, auth, created_at) VALUES (?, ?, ?, ?, ?)
            ON CONFLICT(endpoint) DO UPDATE SET profile_id = excluded.profile_id, p256dh = excluded.p256dh, auth = excluded.auth')
            ->execute([$profileId, $endpoint, self::b64u($p256dh), self::b64u($auth), $this->now]);
    }

    public function unsubscribe(string $endpoint): void
    {
        $this->pdo->prepare('DELETE FROM push_subscriptions WHERE endpoint = ?')->execute([$endpoint]);
    }

    public function isSubscribed(string $endpoint): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM push_subscriptions WHERE endpoint = ?');
        $stmt->execute([$endpoint]);
        return (bool) $stmt->fetchColumn();
    }

    // --- Senden -------------------------------------------------------------------

    /**
     * Mitteilung an alle Eltern-Handys, außer an die des Absenders.
     * @param array<string,mixed> $payload title, body, url, tag
     * @return int Anzahl zugestellter Mitteilungen
     */
    public function notifyParents(array $payload, ?int $exceptProfileId = null, ?int $onlyProfileId = null): int
    {
        $stmt = $this->pdo->prepare("SELECT s.* FROM push_subscriptions s JOIN profiles p ON p.id = s.profile_id
            WHERE p.role = 'parent' AND p.id IS NOT ? AND (? IS NULL OR p.id = ?)");
        $stmt->execute([$exceptProfileId, $onlyProfileId, $onlyProfileId]);
        $sent = 0;
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach ($stmt->fetchAll() as $sub) {
            try {
                $status = $this->send($sub, $json);
            } catch (\Throwable $e) {
                error_log('Push fehlgeschlagen: ' . $e->getMessage());
                continue;
            }
            if ($status === 404 || $status === 410) {
                $this->unsubscribe($sub['endpoint']);   // Handy hat das Abo beendet
            } elseif ($status >= 200 && $status < 300) {
                $sent++;
            } else {
                error_log('Push abgelehnt: HTTP ' . $status . ' von ' . parse_url($sub['endpoint'], PHP_URL_HOST));
            }
        }
        return $sent;
    }

    /** @param array<string,mixed> $sub */
    private function send(array $sub, string $payload): int
    {
        $body = self::encrypt($payload, self::b64d($sub['p256dh']), self::b64d($sub['auth']));
        $parts = parse_url($sub['endpoint']);
        $audience = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        [$jwt, $vapidPublic] = $this->vapidAuth($audience);
        return ($this->transport)($sub['endpoint'], [
            'Content-Type' => 'application/octet-stream',
            'Content-Encoding' => 'aes128gcm',
            'TTL' => '86400',
            'Urgency' => 'high',
            'Authorization' => "vapid t=$jwt, k=$vapidPublic",
        ], $body);
    }

    /**
     * Verschlüsselt eine Nachricht für ein Handy (RFC 8291, aes128gcm, ein Datensatz).
     * $local und $salt nur für den Testvektor aus dem RFC vorgeben.
     */
    public static function encrypt(string $payload, string $uaPublic, string $authSecret, ?\OpenSSLAsymmetricKey $local = null, ?string $salt = null): string
    {
        // Einmal-Schlüssel des Servers für diese Nachricht
        $local ??= openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $asPublic = self::rawPublic($local);
        $shared = openssl_pkey_derive(self::publicKeyFromRaw($uaPublic), $local, 32);
        if ($shared === false) {
            throw new \RuntimeException('ECDH fehlgeschlagen');
        }

        // RFC 8291: Schlüssel ableiten
        $ikm = self::hkdf($authSecret, $shared, "WebPush: info\0" . $uaPublic . $asPublic, 32);
        $salt ??= random_bytes(16);
        $cek = self::hkdf($salt, $ikm, "Content-Encoding: aes128gcm\0", 16);
        $nonce = self::hkdf($salt, $ikm, "Content-Encoding: nonce\0", 12);

        $tag = '';
        $cipher = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        return $salt . pack('N', 4096) . chr(65) . $asPublic . $cipher . $tag;
    }

    // --- VAPID-Schlüssel ----------------------------------------------------------

    /** Öffentlicher Schlüssel für pushManager.subscribe() (base64url). */
    public function publicKey(): string
    {
        return $this->keys()['public'];
    }

    /** @return array{0: string, 1: string} JWT und öffentlicher Schlüssel */
    private function vapidAuth(string $audience): array
    {
        $keys = $this->keys();
        $header = self::b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::b64u(json_encode(['aud' => $audience, 'exp' => $this->now + 12 * 3600, 'sub' => $this->contact], JSON_UNESCAPED_SLASHES));
        $private = openssl_pkey_get_private($keys['private']);
        if (!openssl_sign("$header.$claims", $der, $private, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('VAPID-Signatur fehlgeschlagen');
        }
        return ["$header.$claims." . self::b64u(self::derToRaw($der)), $keys['public']];
    }

    /** @return array{private: string, public: string} */
    private function keys(): array
    {
        if (is_file($this->keyFile)) {
            $keys = json_decode((string) file_get_contents($this->keyFile), true);
            if (is_array($keys) && isset($keys['private'], $keys['public'])) {
                return $keys;
            }
        }
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($key, $pem);
        $keys = ['private' => $pem, 'public' => self::b64u(self::rawPublic($key))];
        $dir = dirname($this->keyFile);
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        file_put_contents($this->keyFile, json_encode($keys), LOCK_EX);
        chmod($this->keyFile, 0600);
        return $keys;
    }

    // --- Krypto-Hilfen -------------------------------------------------------------

    /** HKDF-SHA256 mit einem Block (reicht für bis zu 32 Bytes). */
    private static function hkdf(string $salt, string $ikm, string $info, int $length): string
    {
        $prk = hash_hmac('sha256', $ikm, $salt, true);
        return substr(hash_hmac('sha256', $info . "\x01", $prk, true), 0, $length);
    }

    /** 65-Byte-Punkt (0x04 || x || y) eines EC-Schlüssels. */
    public static function rawPublic(\OpenSSLAsymmetricKey $key): string
    {
        $d = openssl_pkey_get_details($key)['ec'];
        return "\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT);
    }

    public static function publicKeyFromRaw(string $raw): \OpenSSLAsymmetricKey
    {
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin(self::P256_SPKI_PREFIX) . $raw), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            throw new \RuntimeException('Ungültiger öffentlicher Schlüssel');
        }
        return $key;
    }

    /** ECDSA-Signatur von DER (openssl) in das JWT-Format r || s umwandeln. */
    public static function derToRaw(string $der): string
    {
        $pos = 2;   // SEQUENCE, Länge
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            $len = ord($der[$pos + 1]);
            $int = ltrim(substr($der, $pos + 2, $len), "\0");
            $out .= str_pad($int, 32, "\0", STR_PAD_LEFT);
            $pos += 2 + $len;
        }
        return $out;
    }

    public static function b64u(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function b64d(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/'), true);
    }

    /** @param array<string,string> $headers */
    private static function httpPost(string $url, array $headers, string $body): int
    {
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = "$k: $v";
        }
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $lines,
                CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3,
            ]);
            curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            return $status;
        }
        $context = stream_context_create(['http' => [
            'method' => 'POST', 'header' => implode("\r\n", $lines), 'content' => $body, 'timeout' => 5, 'ignore_errors' => true,
        ]]);
        @file_get_contents($url, false, $context);
        $status = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+ (\d{3})#', $h, $m)) {
                $status = (int) $m[1];
            }
        }
        return $status;
    }
}
