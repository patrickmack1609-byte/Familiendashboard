<?php

declare(strict_types=1);

namespace Familie;

use PDO;

/**
 * Entsperren der Eltern-Ansicht mit Fingerabdruck oder Face ID (Passkeys, WebAuthn).
 *
 * Der Schlüssel bleibt im Handy; der Server speichert nur den öffentlichen Teil und prüft
 * die Signatur. Die PIN bleibt immer als Ersatz (Küchen-Display, fremde Geräte, neues Handy).
 * Nur „none“-Attestierung: wir wollen wissen, dass es derselbe Schlüssel ist, nicht welches Gerät.
 *
 * Kurz zum Ablauf (https://www.w3.org/TR/webauthn-2/):
 *  - Einrichten: options() → Browser erzeugt Schlüssel → register() prüft und speichert ihn.
 *  - Entsperren: loginOptions() → Browser signiert die Challenge → verify() prüft die Signatur.
 */
final class Passkeys
{
    private const CHALLENGE_SECONDS = 300;
    private const ES256 = -7;
    private const RS256 = -257;

    public function __construct(private PDO $pdo, private Request $request)
    {
    }

    /** Domain der App (ohne Port), z. B. familie.example.de */
    public function rpId(): string
    {
        $host = strtolower($this->request->headers['host'] ?? 'localhost');
        return preg_replace('/:\d+$/', '', $host) ?? $host;
    }

    private function origin(): string
    {
        $host = strtolower($this->request->headers['host'] ?? 'localhost');
        return ($this->request->https ? 'https://' : 'http://') . $host;
    }

    /** Optionen für navigator.credentials.create() (Binärwerte base64url). */
    public function registerOptions(array $session, array $profile): array
    {
        $challenge = $this->newChallenge($session, (int) $profile['id']);
        $exclude = array_map(fn ($id) => ['type' => 'public-key', 'id' => $id],
            array_column($this->rows('SELECT credential_id FROM passkeys WHERE profile_id = ?', [$profile['id']]), 'credential_id'));
        return [
            'challenge' => $challenge,
            'rp' => ['name' => 'Familiendashboard', 'id' => $this->rpId()],
            'user' => ['id' => Push::b64u('profil-' . $profile['id']), 'name' => $profile['name'], 'displayName' => $profile['name']],
            'pubKeyCredParams' => [['type' => 'public-key', 'alg' => self::ES256], ['type' => 'public-key', 'alg' => self::RS256]],
            'authenticatorSelection' => ['authenticatorAttachment' => 'platform', 'residentKey' => 'preferred', 'userVerification' => 'required'],
            'excludeCredentials' => $exclude,
            'attestation' => 'none',
            'timeout' => self::CHALLENGE_SECONDS * 1000,
        ];
    }

    /** Antwort von navigator.credentials.create() prüfen und den öffentlichen Schlüssel speichern. */
    public function register(array $session, array $profile, array $body): array
    {
        $this->clientData($session, (int) $profile['id'], $body['clientDataJSON'] ?? '', 'webauthn.create');
        $attestation = Cbor::decode(Push::b64d((string) ($body['attestationObject'] ?? '')));
        if (!is_array($attestation) || !isset($attestation['authData']) || !is_string($attestation['authData'])) {
            throw new HttpError(400, 'attestationObject ungültig');
        }
        $auth = $this->authData($attestation['authData']);
        if (!($auth['flags'] & 0x40) || $auth['credential'] === null) {
            throw new HttpError(400, 'Kein Schlüssel in der Antwort');
        }
        [$credentialId, $cose] = $auth['credential'];
        $pem = self::coseToPem($cose);
        $id = Push::b64u($credentialId);
        if ($this->rows('SELECT 1 FROM passkeys WHERE credential_id = ?', [$id])) {
            throw new HttpError(409, 'Dieser Schlüssel ist schon eingerichtet');
        }
        $name = mb_substr(trim((string) ($body['name'] ?? '')), 0, 60) ?: self::deviceName($this->request->headers['user-agent'] ?? '');
        $this->pdo->prepare('INSERT INTO passkeys (profile_id, credential_id, public_key, sign_count, name, created_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$profile['id'], $id, $pem, $auth['signCount'], $name, time()]);
        return $this->publicRow((int) $this->pdo->lastInsertId());
    }

    /** Optionen für navigator.credentials.get() für ein Elternprofil. */
    public function loginOptions(array $session, int $profileId): array
    {
        $ids = array_column($this->rows('SELECT credential_id FROM passkeys WHERE profile_id = ?', [$profileId]), 'credential_id');
        if (!$ids) {
            throw new HttpError(404, 'Für dieses Profil ist kein Fingerabdruck/Face ID eingerichtet');
        }
        return [
            'challenge' => $this->newChallenge($session, $profileId),
            'rpId' => $this->rpId(),
            'allowCredentials' => array_map(fn ($id) => ['type' => 'public-key', 'id' => $id], $ids),
            'userVerification' => 'required',
            'timeout' => self::CHALLENGE_SECONDS * 1000,
        ];
    }

    /** Antwort von navigator.credentials.get() prüfen. Wirft bei jedem Fehler. */
    public function verify(array $session, int $profileId, array $body): void
    {
        $this->clientData($session, $profileId, $body['clientDataJSON'] ?? '', 'webauthn.get');
        $id = (string) ($body['id'] ?? '');
        $row = $this->rows('SELECT * FROM passkeys WHERE credential_id = ? AND profile_id = ?', [$id, $profileId])[0] ?? null;
        if ($row === null) {
            throw new HttpError(403, 'Unbekannter Schlüssel');
        }
        $authData = Push::b64d((string) ($body['authenticatorData'] ?? ''));
        $auth = $this->authData($authData);
        $signed = $authData . hash('sha256', Push::b64d((string) $body['clientDataJSON']), true);
        $key = openssl_pkey_get_public($row['public_key']);
        if ($key === false || openssl_verify($signed, Push::b64d((string) ($body['signature'] ?? '')), $key, OPENSSL_ALGO_SHA256) !== 1) {
            throw new HttpError(403, 'Signatur ungültig');
        }
        // Zähler: wenn das Gerät einen führt, muss er steigen (sonst wurde der Schlüssel kopiert)
        if ($auth['signCount'] !== 0 || (int) $row['sign_count'] !== 0) {
            if ($auth['signCount'] <= (int) $row['sign_count']) {
                throw new HttpError(403, 'Schlüssel-Zähler passt nicht');
            }
        }
        $this->pdo->prepare('UPDATE passkeys SET sign_count = ?, last_used_at = ? WHERE id = ?')
            ->execute([$auth['signCount'], time(), $row['id']]);
    }

    public function list(int $profileId): array
    {
        return array_map(fn ($r) => $this->publicRow((int) $r['id']),
            $this->rows('SELECT id FROM passkeys WHERE profile_id = ? ORDER BY id', [$profileId]));
    }

    public function delete(int $profileId, int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM passkeys WHERE id = ? AND profile_id = ?');
        $stmt->execute([$id, $profileId]);
        if (!$stmt->rowCount()) {
            throw new HttpError(404, 'Nicht gefunden');
        }
    }

    /** Profile, für die Passkeys eingerichtet sind (für die Profilwahl). */
    public function profileIds(): array
    {
        return array_map('intval', array_column($this->rows('SELECT DISTINCT profile_id FROM passkeys'), 'profile_id'));
    }

    // --- intern ---------------------------------------------------------------------------

    private function newChallenge(array $session, int $profileId): string
    {
        $challenge = Push::b64u(random_bytes(32));
        $this->pdo->prepare('UPDATE sessions SET challenge = ?, challenge_until = ? WHERE token_hash = ?')
            ->execute(["$profileId:$challenge", time() + self::CHALLENGE_SECONDS, $session['token_hash']]);
        return $challenge;
    }

    /** clientDataJSON prüfen: Art, Challenge (einmalig), Herkunft. */
    private function clientData(array $session, int $profileId, mixed $b64, string $type): array
    {
        $row = $this->rows('SELECT challenge, challenge_until FROM sessions WHERE token_hash = ?', [$session['token_hash']])[0] ?? [];
        // Challenge sofort verbrauchen, auch wenn die Prüfung danach fehlschlägt
        $this->pdo->prepare('UPDATE sessions SET challenge = NULL, challenge_until = NULL WHERE token_hash = ?')->execute([$session['token_hash']]);
        $data = json_decode(Push::b64d((string) $b64), true);
        if (!is_array($data)) {
            throw new HttpError(400, 'clientDataJSON ungültig');
        }
        $expected = $row['challenge'] ?? '';
        if ($expected === '' || (int) ($row['challenge_until'] ?? 0) < time()
            || !hash_equals($expected, $profileId . ':' . (string) ($data['challenge'] ?? ''))) {
            throw new HttpError(403, 'Anfrage abgelaufen, bitte noch einmal');
        }
        if (($data['type'] ?? '') !== $type) {
            throw new HttpError(400, 'Falsche Art der Anfrage');
        }
        if (($data['origin'] ?? '') !== $this->origin()) {
            throw new HttpError(403, 'Falsche Herkunft');
        }
        return $data;
    }

    /** authenticatorData zerlegen und rpIdHash sowie „Nutzer anwesend und geprüft“ kontrollieren. */
    private function authData(string $raw): array
    {
        if (strlen($raw) < 37) {
            throw new HttpError(400, 'authenticatorData zu kurz');
        }
        if (!hash_equals(hash('sha256', $this->rpId(), true), substr($raw, 0, 32))) {
            throw new HttpError(403, 'Falsche Domain');
        }
        $flags = ord($raw[32]);
        if (($flags & 0x05) !== 0x05) {   // UP (0x01) und UV (0x04)
            throw new HttpError(403, 'Fingerabdruck/Face ID nicht bestätigt');
        }
        $signCount = unpack('N', substr($raw, 33, 4))[1];
        $credential = null;
        if ($flags & 0x40) {
            if (strlen($raw) < 55) {
                throw new HttpError(400, 'authenticatorData unvollständig');
            }
            $len = unpack('n', substr($raw, 53, 2))[1];
            $credentialId = substr($raw, 55, $len);
            $offset = 55 + $len;
            $cose = Cbor::decode(substr($raw, $offset), $used);
            if (!is_array($cose)) {
                throw new HttpError(400, 'Schlüssel ungültig');
            }
            $credential = [$credentialId, $cose];
        }
        return ['flags' => $flags, 'signCount' => $signCount, 'credential' => $credential];
    }

    /** COSE-Schlüssel (ES256 oder RS256) als PEM. */
    public static function coseToPem(array $cose): string
    {
        $kty = $cose[1] ?? null;
        $alg = $cose[3] ?? null;
        if ($kty === 2 && $alg === self::ES256 && ($cose[-1] ?? null) === 1) {
            $x = $cose[-2] ?? '';
            $y = $cose[-3] ?? '';
            if (!is_string($x) || !is_string($y) || strlen($x) !== 32 || strlen($y) !== 32) {
                throw new HttpError(400, 'EC-Schlüssel ungültig');
            }
            $der = hex2bin(Push::P256_SPKI_PREFIX) . "\x04" . $x . $y;
        } elseif ($kty === 3 && $alg === self::RS256) {
            $n = $cose[-1] ?? '';
            $e = $cose[-2] ?? '';
            if (!is_string($n) || !is_string($e) || strlen($n) < 256) {
                throw new HttpError(400, 'RSA-Schlüssel ungültig');
            }
            $int = fn (string $b) => self::der(0x02, (ord($b[0]) & 0x80) ? "\0" . $b : $b);
            $rsa = self::der(0x30, $int($n) . $int($e));
            $der = self::der(0x30, hex2bin('300d06092a864886f70d0101010500') . self::der(0x03, "\0" . $rsa));
        } else {
            throw new HttpError(400, 'Nicht unterstütztes Schlüsselverfahren');
        }
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        if (openssl_pkey_get_public($pem) === false) {
            throw new HttpError(400, 'Schlüssel ungültig');
        }
        return $pem;
    }

    private static function der(int $tag, string $content): string
    {
        $len = strlen($content);
        if ($len < 128) {
            return chr($tag) . chr($len) . $content;
        }
        $bytes = ltrim(pack('N', $len), "\0");
        return chr($tag) . chr(0x80 | strlen($bytes)) . $bytes . $content;
    }

    private static function deviceName(string $ua): string
    {
        return match (true) {
            str_contains($ua, 'iPhone') => 'iPhone',
            str_contains($ua, 'iPad') => 'iPad',
            str_contains($ua, 'Android') => 'Android-Handy',
            str_contains($ua, 'Mac OS') => 'Mac',
            str_contains($ua, 'Windows') => 'Windows-PC',
            default => 'Gerät',
        };
    }

    private function publicRow(int $id): array
    {
        $r = $this->rows('SELECT id, name, created_at, last_used_at FROM passkeys WHERE id = ?', [$id])[0];
        return ['id' => (int) $r['id'], 'name' => $r['name'],
            'created_at' => date(DATE_ATOM, (int) $r['created_at']),
            'last_used_at' => $r['last_used_at'] ? date(DATE_ATOM, (int) $r['last_used_at']) : null];
    }

    private function rows(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

/** Kleiner CBOR-Leser (RFC 8949), genug für WebAuthn: Zahlen, Bytes, Text, Listen, Maps, true/false/null. */
final class Cbor
{
    public static function decode(string $data, ?int &$used = null): mixed
    {
        $pos = 0;
        $value = self::item($data, $pos, 0);
        $used = $pos;
        return $value;
    }

    private static function item(string $d, int &$p, int $depth): mixed
    {
        if ($depth > 16 || $p >= strlen($d)) {
            throw new HttpError(400, 'CBOR ungültig');
        }
        $b = ord($d[$p++]);
        $major = $b >> 5;
        $info = $b & 0x1f;
        if ($major === 7) {
            return match ($info) { 20 => false, 21 => true, 22 => null, default => throw new HttpError(400, 'CBOR-Typ nicht unterstützt') };
        }
        $n = match (true) {
            $info < 24 => $info,
            $info === 24 => ord(self::take($d, $p, 1)),
            $info === 25 => unpack('n', self::take($d, $p, 2))[1],
            $info === 26 => unpack('N', self::take($d, $p, 4))[1],
            $info === 27 => unpack('J', self::take($d, $p, 8))[1],
            default => throw new HttpError(400, 'CBOR-Länge nicht unterstützt'),
        };
        switch ($major) {
            case 0: return $n;
            case 1: return -1 - $n;
            case 2: return self::take($d, $p, $n);
            case 3: return self::take($d, $p, $n);
            case 4:
                $out = [];
                for ($i = 0; $i < $n; $i++) {
                    $out[] = self::item($d, $p, $depth + 1);
                }
                return $out;
            case 5:
                $out = [];
                for ($i = 0; $i < $n; $i++) {
                    $k = self::item($d, $p, $depth + 1);
                    if (!is_int($k) && !is_string($k)) {
                        throw new HttpError(400, 'CBOR-Schlüssel ungültig');
                    }
                    $out[$k] = self::item($d, $p, $depth + 1);
                }
                return $out;
            default:
                throw new HttpError(400, 'CBOR-Typ nicht unterstützt');
        }
    }

    private static function take(string $d, int &$p, int $n): string
    {
        if ($n < 0 || $p + $n > strlen($d)) {
            throw new HttpError(400, 'CBOR zu kurz');
        }
        $s = substr($d, $p, $n);
        $p += $n;
        return $s;
    }
}
