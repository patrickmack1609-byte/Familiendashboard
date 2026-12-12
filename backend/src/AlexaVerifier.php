<?php

declare(strict_types=1);

namespace Familie;

/**
 * Prüft, dass eine Anfrage wirklich von Amazon Alexa kommt (Pflicht für eigene Skills):
 * Zertifikats-Adresse, Zertifikat (gültig, für echo-api.amazon.com, Kette bis zu einer
 * vertrauenswürdigen Stelle), Signatur über den Inhalt (SHA-256) und Zeitstempel (±150 s).
 * Siehe developer.amazon.com, „Verifying that the request was sent by Alexa“.
 */
final class AlexaVerifier
{
    public const MAX_AGE = 150;
    private const SUBJECT = 'echo-api.amazon.com';

    /** @var \Closure(string):string */
    private \Closure $fetch;

    /**
     * @param string $cacheDir Ordner für heruntergeladene Zertifikate
     * @param callable(string):string|null $fetch lädt eine URL (Tests: eigenes Zertifikat)
     * @param string|null $caFile vertrauenswürdige Stammzertifikate (null = die des Servers)
     */
    public function __construct(private string $cacheDir, ?callable $fetch, private ?string $caFile, private int $now)
    {
        $this->fetch = $fetch ? \Closure::fromCallable($fetch) : self::download(...);
    }

    /** @throws HttpError 400, wenn etwas nicht stimmt */
    public function verify(string $body, string $certUrl, string $signature): array
    {
        if (!self::validCertUrl($certUrl)) {
            throw new HttpError(400, 'Zertifikats-Adresse ungültig');
        }
        $sig = base64_decode($signature, true);
        if ($sig === false || $sig === '') {
            throw new HttpError(400, 'Signatur fehlt');
        }
        $chain = $this->chain($certUrl);
        $cert = openssl_x509_read($chain[0]);
        $info = $cert ? openssl_x509_parse($cert) : false;
        if (!$info || $info['validFrom_time_t'] > $this->now || $info['validTo_time_t'] < $this->now) {
            throw new HttpError(400, 'Zertifikat abgelaufen oder ungültig');
        }
        $names = array_map('trim', explode(',', (string) ($info['extensions']['subjectAltName'] ?? '')));
        if (!in_array('DNS:' . self::SUBJECT, $names, true)) {
            throw new HttpError(400, 'Zertifikat nicht für Alexa');
        }
        if (!$this->trusted($chain)) {
            throw new HttpError(400, 'Zertifikatskette nicht vertrauenswürdig');
        }
        if (openssl_verify($body, $sig, openssl_pkey_get_public($cert), OPENSSL_ALGO_SHA256) !== 1) {
            throw new HttpError(400, 'Signatur passt nicht');
        }
        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new HttpError(400, 'Kein JSON');
        }
        $time = strtotime((string) ($data['request']['timestamp'] ?? ''));
        if ($time === false || abs($this->now - $time) > self::MAX_AGE) {
            throw new HttpError(400, 'Anfrage zu alt');
        }
        return $data;
    }

    /** https://s3.amazonaws.com(:443)/echo.api/… (Schema und Host ohne Groß/Klein, Pfad genau) */
    public static function validCertUrl(string $url): bool
    {
        $u = parse_url($url);
        if (!$u || strtolower($u['scheme'] ?? '') !== 'https' || strtolower($u['host'] ?? '') !== 's3.amazonaws.com'
            || (isset($u['port']) && (int) $u['port'] !== 443) || isset($u['user']) || isset($u['query'])) {
            return false;
        }
        $parts = [];
        foreach (explode('/', $u['path'] ?? '') as $seg) {
            if ($seg === '..') {
                array_pop($parts);
            } elseif ($seg !== '.' && $seg !== '') {
                $parts[] = $seg;
            }
        }
        return ($parts[0] ?? '') === 'echo.api' && count($parts) > 1;
    }

    /** @return list<string> PEM-Zertifikate, das signierende zuerst */
    private function chain(string $url): array
    {
        $file = $this->cacheDir . '/' . hash('sha256', $url) . '.pem';
        $pem = is_file($file) ? (string) file_get_contents($file) : '';
        if ($pem === '') {
            $pem = ($this->fetch)($url);
            if (!is_dir($this->cacheDir)) {
                @mkdir($this->cacheDir, 0750, true);
            }
            @file_put_contents($file, $pem, LOCK_EX);
        }
        preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $pem, $m);
        if (!$m[0]) {
            @unlink($file);
            throw new HttpError(400, 'Kein Zertifikat');
        }
        return $m[0];
    }

    private function trusted(array $chain): bool
    {
        $untrusted = null;
        if (count($chain) > 1) {
            $untrusted = tempnam(sys_get_temp_dir(), 'alexa');
            file_put_contents($untrusted, implode("\n", array_slice($chain, 1)));
        }
        try {
            $ok = $untrusted === null
                ? openssl_x509_checkpurpose($chain[0], X509_PURPOSE_ANY, $this->caFile ? [$this->caFile] : [])
                : openssl_x509_checkpurpose($chain[0], X509_PURPOSE_ANY, $this->caFile ? [$this->caFile] : [], $untrusted);
            return $ok === true;
        } finally {
            if ($untrusted !== null) {
                @unlink($untrusted);
            }
        }
    }

    private static function download(string $url): string
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_FOLLOWLOCATION => false]);
            $pem = curl_exec($ch);
            $ok = curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200;
            curl_close($ch);
            if (is_string($pem) && $ok) {
                return $pem;
            }
            throw new HttpError(400, 'Zertifikat nicht ladbar');
        }
        $ctx = stream_context_create(['http' => ['timeout' => 5], 'ssl' => ['verify_peer' => true]]);
        $pem = @file_get_contents($url, false, $ctx);
        if ($pem === false) {
            throw new HttpError(400, 'Zertifikat nicht ladbar');
        }
        return $pem;
    }
}
