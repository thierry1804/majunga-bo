<?php
/** Outils communs aux scripts de test : assertions et jetons Google signés avec une clé de test. */
use Firebase\JWT\JWT;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

require dirname(__DIR__).'/vendor/autoload.php';

const TEST_CLIENT_ID = 'test-client-id';
$failures = 0;

function check(string $label, bool $ok): void
{
    global $failures;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'PASS ' : 'FAIL ').$label."\n";
}

function rsaKey(): OpenSSLAsymmetricKey
{
    return openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
}

function b64(string $bin): string
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

/** Faux serveur de clés Google, qui publie la clé publique de $key. */
function googleKeys(OpenSSLAsymmetricKey $key): MockHttpClient
{
    $rsa = openssl_pkey_get_details($key)['rsa'];
    $jwks = json_encode(['keys' => [['kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => 'test', 'n' => b64($rsa['n']), 'e' => b64($rsa['e'])]]]);

    return new MockHttpClient(fn () => new MockResponse($jwks));
}

function googleToken(OpenSSLAsymmetricKey $key, array $claims = []): string
{
    return JWT::encode($claims + [
        'iss' => 'https://accounts.google.com',
        'aud' => TEST_CLIENT_ID,
        'sub' => '1234567890',
        'email' => 'Membre@Example.test',
        'email_verified' => true,
        'iat' => time(),
        'exp' => time() + 600,
    ], $key, 'RS256', 'test');
}
