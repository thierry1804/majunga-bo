<?php
/** php tests/google_login.php */
use App\Auth\GoogleIdTokenVerifier;
use App\Auth\GoogleKeysUnavailable;
use App\Auth\InvalidGoogleToken;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

require __DIR__.'/support.php';

$key = rsaKey();
$verifier = new GoogleIdTokenVerifier(googleKeys($key), new ArrayAdapter(), TEST_CLIENT_ID);

check('jeton valide : e-mail en minuscules', 'membre@example.test' === $verifier->verify(googleToken($key)));

$refused = [
    'expiré' => googleToken($key, ['exp' => time() - 120]),
    'autre destinataire' => googleToken($key, ['aud' => 'autre-application']),
    'autre émetteur' => googleToken($key, ['iss' => 'https://example.test']),
    'e-mail non vérifié' => googleToken($key, ['email_verified' => false]),
    'sans e-mail' => googleToken($key, ['email' => '']),
    'signature fausse' => googleToken(rsaKey()),
    'illisible' => 'pas-un-jeton',
];
foreach ($refused as $label => $token) {
    try {
        $verifier->verify($token);
        check("jeton refusé : $label", false);
    } catch (InvalidGoogleToken) {
        check("jeton refusé : $label", true);
    }
}

// Une panne chez nous ne doit pas passer pour un jeton refusé
$down = new GoogleIdTokenVerifier(new MockHttpClient(new MockResponse('', ['http_code' => 500])), new ArrayAdapter(), TEST_CLIENT_ID);
try {
    $down->verify(googleToken($key));
    check('clés Google injoignables : signalé comme panne', false);
} catch (\Throwable $e) {
    check('clés Google injoignables : signalé comme panne', $e instanceof GoogleKeysUnavailable);
}

exit($failures ? 1 : 0);
