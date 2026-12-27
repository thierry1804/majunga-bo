<?php
/**
 * php tests/layout_http.php
 * Mise en page de l'accueil, sur la base locale, dans une transaction annulée à la fin.
 */
use App\Kernel;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;

require __DIR__.'/support.php';

$_SERVER['GOOGLE_CLIENT_ID'] = $_ENV['GOOGLE_CLIENT_ID'] = TEST_CLIENT_ID;
$_SERVER['JWT_SECRET_KEY'] = $_ENV['JWT_SECRET_KEY'] = bin2hex(random_bytes(32));
$_SERVER['JWT_PASSPHRASE'] = $_ENV['JWT_PASSPHRASE'] = '';
(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');

$kernel = new Kernel('gtest', true);
$kernel->boot();
$db = $kernel->getContainer()->get('doctrine')->getConnection();
$cache = $kernel->getContainer()->get('cache.app');
$key = rsaKey();
$cache->delete('google_jwks');
$cache->get('google_jwks', fn () => json_decode(googleKeys($key)->request('GET', 'https://example.test')->getContent(), true));

function call(string $method, string $path, ?array $body = null, ?string $jwt = null): array
{
    global $kernel;
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => '10.'.random_int(0, 255).'.'.random_int(0, 255).'.'.random_int(1, 254)];
    if ($jwt) {
        $server['HTTP_AUTHORIZATION'] = "Bearer $jwt";
    }
    $response = $kernel->handle(Request::create($path, $method, [], [], [], $server, null === $body ? null : json_encode($body)));

    return [$response->getStatusCode(), json_decode((string) $response->getContent(), true) ?? []];
}

$ids = ['hero', 'trust', 'about', 'tours', 'shuttle', 'booking'];
$page = fn (array $order, array $hidden = []) => ['format' => 1, 'sections' => array_map(fn ($id) => ['id' => $id, 'hidden' => \in_array($id, $hidden, true)], $order)];
$public = fn () => call('GET', '/api/public/layout');

$db->beginTransaction();
try {
    $db->executeStatement('DELETE FROM page_layout');
    $jwt = [];
    foreach (['editeur' => '["ROLE_EDITOR"]', 'admin' => '["ROLE_ADMIN"]', 'membre' => '["ROLE_USER"]'] as $who => $roles) {
        $db->insert('`user`', ['email' => "$who@layout.test", 'roles' => $roles, 'password' => 'x']);
        $jwt[$who] = call('POST', '/api/login/google', ['credential' => googleToken($key, ['email' => "$who@layout.test"])])[1]['token'] ?? 'aucun';
    }
    $moved = $page(['hero', 'tours', 'trust', 'about', 'shuttle', 'booking'], ['trust']);

    check('rien de publié au départ', [200, []] === $public());
    check('anonyme refusé', 401 === call('GET', '/api/layout')[0] && 401 === call('PUT', '/api/layout/draft', ['layout' => $moved, 'revision' => 0])[0] && 401 === call('POST', '/api/layout/publish', ['revision' => 0])[0]);
    check('simple compte refusé', 403 === call('GET', '/api/layout', null, $jwt['membre'])[0] && 403 === call('PUT', '/api/layout/draft', ['layout' => $moved, 'revision' => 0], $jwt['membre'])[0] && 403 === call('POST', '/api/layout/publish', ['revision' => 0], $jwt['membre'])[0] && 403 === call('GET', '/api/layout/versions/1', null, $jwt['membre'])[0]);

    [, $start] = call('GET', '/api/layout', null, $jwt['editeur']);
    check('pas encore de brouillon', null === $start['layout'] && 0 === $start['revision'] && [] === $start['versions']);
    check('rien à publier', 422 === call('POST', '/api/layout/publish', ['revision' => 0], $jwt['editeur'])[0]);

    [$code, $saved] = call('PUT', '/api/layout/draft', ['layout' => $moved, 'revision' => 0], $jwt['editeur']);
    check('brouillon enregistré', 200 === $code && 1 === $saved['revision']);
    check('le public ne voit pas le brouillon', [200, []] === $public());
    check('brouillon relu', $moved === call('GET', '/api/layout', null, $jwt['admin'])[1]['layout']);
    check('brouillon périmé refusé', 409 === call('PUT', '/api/layout/draft', ['layout' => $page($ids), 'revision' => 0], $jwt['admin'])[0]);
    check('publication périmée refusée', 409 === call('POST', '/api/layout/publish', ['revision' => 0], $jwt['admin'])[0]);

    check('publication', 200 === call('POST', '/api/layout/publish', ['revision' => 1], $jwt['editeur'])[0]);
    check('visible du public', [200, $moved] === $public());

    $refused = [
        'section inconnue' => $page([...$ids, 'intrus']),
        'section en double' => $page([...$ids, 'hero']),
        'section manquante' => $page(\array_slice($ids, 1)),
        'réservation masquée' => $page($ids, ['booking']),
        'format inconnu' => ['format' => 2] + $page($ids),
        'sans sections' => ['format' => 1],
        'masqué non booléen' => ['format' => 1, 'sections' => array_map(fn ($id) => ['id' => $id, 'hidden' => 'non'], $ids)],
    ];
    foreach ($refused as $label => $layout) {
        check("refusé : $label", 422 === call('PUT', '/api/layout/draft', ['layout' => $layout, 'revision' => 1], $jwt['editeur'])[0]);
    }
    $extra = $page($ids);
    $extra['sections'][0]['script'] = '<script>';
    call('PUT', '/api/layout/draft', ['layout' => $extra, 'revision' => 1], $jwt['editeur']);
    check('rien d\'autre que le prévu n\'est gardé', $page($ids) === call('GET', '/api/layout', null, $jwt['editeur'])[1]['layout']);

    for ($i = 2; $i < 26; ++$i) {
        call('POST', '/api/layout/publish', ['revision' => 2], $jwt['editeur']);
    }
    $versions = call('GET', '/api/layout', null, $jwt['editeur'])[1]['versions'];
    check('20 versions gardées, la plus récente d\'abord', 20 === \count($versions) && $versions[0]['id'] > $versions[19]['id'] && 'editeur@layout.test' === $versions[0]['author']);
    check('une version se relit', $page($ids) === call('GET', "/api/layout/versions/{$versions[0]['id']}", null, $jwt['editeur'])[1]['layout']);
    check('version inconnue', 404 === call('GET', '/api/layout/versions/999999', null, $jwt['editeur'])[0]);
} finally {
    $db->rollBack();
    $cache->delete('google_jwks');
}

exit($failures ? 1 : 0);
