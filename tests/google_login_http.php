<?php
/**
 * php tests/google_login_http.php
 * Appelle l'application sur la base locale, dans une transaction annulée à la fin.
 */
use App\Kernel;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;

require __DIR__.'/support.php';

$_SERVER['GOOGLE_CLIENT_ID'] = $_ENV['GOOGLE_CLIENT_ID'] = TEST_CLIENT_ID;
$_SERVER['JWT_SECRET_KEY'] = $_ENV['JWT_SECRET_KEY'] = bin2hex(random_bytes(32));
$_SERVER['JWT_PASSPHRASE'] = $_ENV['JWT_PASSPHRASE'] = '';
(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');

function call(Kernel $kernel, string $method, string $path, ?array $body = null, ?string $ip = null, ?string $jwt = null): array
{
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => $ip ?? '10.'.random_int(0, 255).'.'.random_int(0, 255).'.'.random_int(1, 254)];
    if ($jwt) {
        $server['HTTP_AUTHORIZATION'] = "Bearer $jwt";
    }
    $response = $kernel->handle(Request::create($path, $method, [], [], [], $server, $body ? json_encode($body) : null));

    return [$response->getStatusCode(), json_decode($response->getContent(), true) ?? []];
}

// Environnement à part : son cache ne se mélange pas à celui du développement
$kernel = new Kernel('gtest', true);
$kernel->boot();
$db = $kernel->getContainer()->get('doctrine')->getConnection();
$cache = $kernel->getContainer()->get('cache.app');
$key = rsaKey();
$cache->delete('google_jwks');
$cache->get('google_jwks', fn () => json_decode(googleKeys($key)->request('GET', 'https://example.test')->getContent(), true));

$users = fn () => (int) $db->fetchOne('SELECT COUNT(*) FROM `user`');
$db->beginTransaction();
try {
    $db->insert('`user`', ['email' => 'Membre@Example.test', 'roles' => '["ROLE_ADMIN"]', 'password' => 'x']);
    $before = $users();

    [$status, $body] = call($kernel, 'POST', '/api/login/google', ['credential' => googleToken($key, ['email' => 'membre@example.TEST'])]);
    check('utilisateur enregistré : 200 et jeton, casse ignorée', 200 === $status && !empty($body['token']));
    [$status, $me] = call($kernel, 'GET', '/api/me', jwt: $body['token'] ?? 'aucun');
    check('le jeton ouvre /api/me avec le rôle', 200 === $status && in_array('ROLE_ADMIN', $me['user']['roles'] ?? [], true));

    [$status, $body] = call($kernel, 'POST', '/api/login/google', ['credential' => googleToken($key, ['email' => 'inconnu@example.test'])]);
    check('e-mail inconnu : 401 et message', 401 === $status && 'Aucun compte n\'est associé à cette adresse Google.' === ($body['message'] ?? null));
    check('e-mail inconnu : aucun compte créé', $users() === $before);

    $db->insert('`user`', ['email' => 'josé@example.test', 'roles' => '["ROLE_ADMIN"]', 'password' => 'x']);
    [$status] = call($kernel, 'POST', '/api/login/google', ['credential' => googleToken($key, ['email' => 'jose@example.test'])]);
    check('adresse qui ne diffère que par un accent : 401', 401 === $status);
    [$status] = call($kernel, 'POST', '/api/login/google', ['credential' => googleToken($key, ['email' => 'josé@example.test'])]);
    check('adresse accentuée exacte : 200', 200 === $status);
    $before = $users();

    [$status, $body] = call($kernel, 'POST', '/api/login/google', ['credential' => 'pas-un-jeton']);
    check('jeton refusé : 401 et message', 401 === $status && 'Connexion Google refusée.' === ($body['message'] ?? null));
    [$status] = call($kernel, 'POST', '/api/login/google', ['credential' => ['tableau']]);
    check('corps inattendu : 401', 401 === $status);

    $ip = '192.0.2.'.random_int(1, 254);
    $statuses = [];
    for ($i = 0; $i < 6; ++$i) {
        $statuses[] = call($kernel, 'POST', '/api/login/google', ['credential' => 'x'], $ip)[0];
    }
    check('6e essai en une minute : 429', [401, 401, 401, 401, 401, 429] === $statuses);

    [$status] = call($kernel, 'POST', '/api/register', ['email' => 'intrus@example.test', 'password' => 'Secret123!']);
    check('/api/register fermé : 404', 404 === $status);
    check('/api/register : aucun compte créé', $users() === $before);
} finally {
    $db->rollBack();
    $cache->delete('google_jwks');
}
$kernel->shutdown();

$_SERVER['GOOGLE_CLIENT_ID'] = $_ENV['GOOGLE_CLIENT_ID'] = '';
$kernel = new Kernel('gtest', true);
[$status] = call($kernel, 'POST', '/api/login/google', ['credential' => 'x']);
check('sans identifiant client : 503', 503 === $status);

exit($failures ? 1 : 0);
