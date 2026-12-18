<?php
declare(strict_types=1);

// Fingerabdruck/Face ID (Passkeys). Ein nachgebauter "Authenticator" erzeugt Schlüssel und
// Signaturen genau so, wie es das Handy tut (WebAuthn Level 2, Attestierung "none").

use Familie\Passkeys;
use Familie\Push;

const PK_HOST = 'familie.example.de';

/** Minimaler CBOR-Schreiber für die Testantworten. */
function cbor(mixed $v): string
{
    $head = function (int $major, int $n): string {
        if ($n < 24) return chr($major << 5 | $n);
        if ($n < 256) return chr($major << 5 | 24) . chr($n);
        if ($n < 65536) return chr($major << 5 | 25) . pack('n', $n);
        return chr($major << 5 | 26) . pack('N', $n);
    };
    if (is_int($v)) return $v >= 0 ? $head(0, $v) : $head(1, -1 - $v);
    if (is_string($v)) return $head(2, strlen($v)) . $v;               // Bytes
    if ($v instanceof Text) return $head(3, strlen($v->s)) . $v->s;    // Text
    if (is_array($v)) {
        $out = $head(5, count($v));
        foreach ($v as $k => $x) $out .= (is_int($k) ? cbor($k) : cbor(new Text($k))) . cbor($x);
        return $out;
    }
    throw new RuntimeException('cbor');
}
final class Text { public function __construct(public string $s) {} }

/** Ein Handy mit Passkey-Speicher. */
final class FakeAuthenticator
{
    public \OpenSSLAsymmetricKey $key;
    public string $credentialId;
    public int $counter = 0;
    public int $flags = 0x05;   // UP + UV

    public function __construct(public string $origin = 'https://' . PK_HOST, public string $rpId = PK_HOST)
    {
        $this->key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->credentialId = random_bytes(16);
    }

    private function clientData(string $type, string $challenge): string
    {
        return json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $this->origin, 'crossOrigin' => false]);
    }

    public function create(array $options): array
    {
        $raw = Push::rawPublic($this->key);   // 0x04 || x || y
        $cose = [1 => 2, 3 => -7, -1 => 1, -2 => substr($raw, 1, 32), -3 => substr($raw, 33, 32)];
        $authData = hash('sha256', $this->rpId, true) . chr($this->flags | 0x40) . pack('N', $this->counter)
            . str_repeat("\0", 16) . pack('n', strlen($this->credentialId)) . $this->credentialId . cbor($cose);
        return [
            'id' => Push::b64u($this->credentialId),
            'clientDataJSON' => Push::b64u($this->clientData('webauthn.create', $options['challenge'])),
            'attestationObject' => Push::b64u(cbor(['fmt' => new Text('none'), 'attStmt' => [], 'authData' => $authData])),
        ];
    }

    public function get(array $options): array
    {
        $this->counter++;
        $clientData = $this->clientData('webauthn.get', $options['challenge']);
        $authData = hash('sha256', $this->rpId, true) . chr($this->flags) . pack('N', $this->counter);
        openssl_sign($authData . hash('sha256', $clientData, true), $sig, $this->key, OPENSSL_ALGO_SHA256);
        return [
            'id' => Push::b64u($this->credentialId),
            'clientDataJSON' => Push::b64u($clientData),
            'authenticatorData' => Push::b64u($authData),
            'signature' => Push::b64u($sig),
        ];
    }
}

function pk_client($app = null): Client
{
    $c = client($app);
    $c->headers = ['Host' => PK_HOST, 'User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X)'];
    return $c;
}

/** Handy eines Elternteils mit eingerichtetem Passkey. @return array{0:Client,1:FakeAuthenticator,2:int} */
function phone_with_passkey($app): array
{
    $c = pk_client($app)->asParent();
    $opts = $c->post('/api/auth/passkey/register-options')->data();
    same(PK_HOST, $opts['rp']['id']);
    same('required', $opts['authenticatorSelection']['userVerification']);
    $phone = new FakeAuthenticator();
    $r = $c->post('/api/auth/passkey/register', $phone->create($opts));
    same(201, $r->status, $r->body);
    same('iPhone', $r->data()['name']);
    return [$c, $phone, $c->profile('parent')['id']];
}

function passkey_login(Client $c, FakeAuthenticator $phone, int $profileId, ?callable $tamper = null)
{
    $opts = $c->post('/api/auth/passkey/options', ['profile_id' => $profileId]);
    if ($opts->status !== 200) return $opts;
    $answer = $phone->get($opts->data());
    if ($tamper) $answer = $tamper($answer);
    return $c->post('/api/auth/passkey/login', ['profile_id' => $profileId] + $answer);
}

function test_passkey_register_and_unlock(): void
{
    $app = new_app();
    [$c, $phone, $pid] = phone_with_passkey($app);
    $c->post('/api/auth/lock');
    same(false, $c->get('/api/auth/me')->data()['parent_unlocked']);
    $r = passkey_login($c, $phone, $pid);
    same(200, $r->status, $r->body);
    same(true, $c->get('/api/auth/me')->data()['parent_unlocked']);
    same(200, $c->get('/api/budget')->status, 'Eltern-Ansicht offen');
    same(1, count($c->get('/api/auth/passkeys')->data()));
    // zweites Mal: Zähler steigt
    $c->post('/api/auth/lock');
    same(200, passkey_login($c, $phone, $pid)->status);
}

function test_passkey_rejects_bad_answers(): void
{
    $app = new_app();
    [$c, $phone, $pid] = phone_with_passkey($app);
    $c->post('/api/auth/lock');
    $sig = fn ($a) => ['signature' => Push::b64u(str_repeat("\x30", 70))] + $a;
    same(403, passkey_login($c, $phone, $pid, $sig)->status, 'falsche Signatur');
    $other = new FakeAuthenticator();
    $other->credentialId = $phone->credentialId;   // fremder Schlüssel mit gleicher ID
    same(403, passkey_login($c, $other, $pid)->status, 'fremder Schlüssel');
    $evil = new FakeAuthenticator('https://boese.example', PK_HOST);
    $evil->key = $phone->key; $evil->credentialId = $phone->credentialId; $evil->counter = 50;
    same(403, passkey_login($c, $evil, $pid)->status, 'falsche Herkunft');
    $wrongRp = new FakeAuthenticator('https://' . PK_HOST, 'boese.example');
    $wrongRp->key = $phone->key; $wrongRp->credentialId = $phone->credentialId; $wrongRp->counter = 60;
    same(403, passkey_login($c, $wrongRp, $pid)->status, 'falsche Domain');
    $noUv = new FakeAuthenticator();
    $noUv->key = $phone->key; $noUv->credentialId = $phone->credentialId; $noUv->counter = 70; $noUv->flags = 0x01;
    same(403, passkey_login($c, $noUv, $pid)->status, 'ohne Fingerabdruck/Face ID');
    // Wiederholung derselben Antwort (Challenge ist verbraucht)
    $opts = $c->post('/api/auth/passkey/options', ['profile_id' => $pid])->data();
    $answer = $phone->get($opts);
    same(200, $c->post('/api/auth/passkey/login', ['profile_id' => $pid] + $answer)->status);
    $c->post('/api/auth/lock');
    same(403, $c->post('/api/auth/passkey/login', ['profile_id' => $pid] + $answer)->status, 'Wiederholung');
    // Kopierter Schlüssel mit altem Zähler
    $clone = clone $phone; $clone->counter = 0;
    same(403, passkey_login($c, $clone, $pid)->status, 'Zähler');
    same(false, $c->get('/api/auth/me')->data()['parent_unlocked']);
}

function test_passkey_rules(): void
{
    $app = new_app();
    [$c, $phone, $pid] = phone_with_passkey($app);
    // Anderes Gerät ohne Anmeldung: nichts
    same(401, pk_client($app)->post('/api/auth/passkey/options', ['profile_id' => $pid])->status);
    // Kinder haben keine Passkeys
    $kid = pk_client($app)->asChild();
    same(403, $kid->post('/api/auth/passkey/register-options')->status);
    same(404, $kid->post('/api/auth/passkey/options', ['profile_id' => $kid->profile('child')['id']])->status);
    // Küchen-Display: PIN bleibt
    $kitchen = pk_client($app)->asKitchen();
    same(409, $kitchen->post('/api/auth/passkey/options', ['profile_id' => $pid])->status);
    // Profil ohne Passkey
    $other = array_values(array_filter($c->get('/api/profiles')->data(), fn ($p) => $p['role'] === 'parent' && $p['id'] !== $pid))[0];
    same(404, $c->post('/api/auth/passkey/options', ['profile_id' => $other['id']])->status);
    // Doppelt einrichten geht nicht, Löschen geht
    $opts = $c->post('/api/auth/passkey/register-options')->data();
    same([Push::b64u($phone->credentialId)], array_column($opts['excludeCredentials'], 'id'));
    same(409, $c->post('/api/auth/passkey/register', $phone->create($opts))->status);
    $id = $c->get('/api/auth/passkeys')->data()[0]['id'];
    same(['deleted' => $id], $c->delete("/api/auth/passkeys/$id")->data());
    $c->post('/api/auth/lock');
    same(404, $c->post('/api/auth/passkey/options', ['profile_id' => $pid])->status);
}

function test_cose_rsa_key(): void
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    $d = openssl_pkey_get_details($key)['rsa'];
    $pem = Passkeys::coseToPem([1 => 3, 3 => -257, -1 => $d['n'], -2 => $d['e']]);
    openssl_sign('hallo', $sig, $key, OPENSSL_ALGO_SHA256);
    same(1, openssl_verify('hallo', $sig, $pem, OPENSSL_ALGO_SHA256));
}
