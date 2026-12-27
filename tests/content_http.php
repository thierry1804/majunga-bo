<?php
/**
 * php tests/content_http.php
 * Contenu du site, sur la base locale, dans une transaction annulée à la fin.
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

$content = fn () => call('GET', '/api/public/content')[1];

$db->beginTransaction();
try {
    $db->executeStatement('DELETE FROM site_content');
    $jwt = [];
    foreach (['admin' => '["ROLE_ADMIN"]', 'editeur' => '["ROLE_EDITOR"]', 'membre' => '["ROLE_USER"]'] as $who => $roles) {
        $db->insert('`user`', ['email' => "$who@contenu.test", 'roles' => $roles, 'password' => 'x']);
        $jwt[$who] = call('POST', '/api/login/google', ['credential' => googleToken($key, ['email' => "$who@contenu.test"])])[1]['token'] ?? 'aucun';
    }

    check('lecture publique, vide au départ', [200, []] === call('GET', '/api/public/content'));

    $title = ['values' => ['fr' => 'Venez voir', 'en' => 'Come and see']];
    check('anonyme refusé', 401 === call('PUT', '/api/content/hero.title', $title)[0]);
    check('simple compte refusé', 403 === call('PUT', '/api/content/hero.title', $title, $jwt['membre'])[0]);
    check('simple compte refusé : suppression', 403 === call('DELETE', '/api/content/hero.title', null, $jwt['membre'])[0]);
    foreach (['editeur', 'admin'] as $who) {
        check("$who enregistre un texte", 200 === call('PUT', '/api/content/hero.title', $title, $jwt[$who])[0]);
    }
    check('relu par le public', 'Venez voir' === ($content()['fr']['hero.title'] ?? null) && 'Come and see' === ($content()['en']['hero.title'] ?? null));

    call('PUT', '/api/content/hero.title', ['values' => ['fr' => 'Bienvenue', 'en' => '  ']], $jwt['editeur']);
    check('une langue vide ou absente revient au texte d\'origine', 'Bienvenue' === $content()['fr']['hero.title'] && !isset($content()['en']['hero.title']));

    check('coordonnée sans langue', 200 === call('PUT', '/api/content/contact.phone', ['values' => ['*' => '+261 34 00 000 00']], $jwt['editeur'])[0]);
    check('relue', '+261 34 00 000 00' === ($content()['*']['contact.phone'] ?? null));

    $refused = [
        'clé inconnue' => ['booking.title', ['fr' => 'x']],
        'langue inconnue' => ['hero.title', ['de' => 'x']],
        'coordonnée avec une langue' => ['contact.phone', ['fr' => '034']],
        'texte sans langue' => ['hero.title', ['*' => 'x']],
        'trop long' => ['hero.title', ['fr' => str_repeat('a', 2001)]],
        'e-mail invalide' => ['contact.email', ['*' => 'pas une adresse']],
        'téléphone invalide' => ['contact.phone', ['*' => 'appelez-moi']],
        'WhatsApp invalide' => ['contact.whatsapp', ['*' => '12']],
        'valeur non textuelle' => ['hero.title', ['fr' => ['x']]],
    ];
    foreach ($refused as $label => [$name, $values]) {
        check("refusé : $label", 422 === call('PUT', "/api/content/$name", ['values' => $values], $jwt['editeur'])[0]);
    }
    check('corps inattendu refusé', 422 === call('PUT', '/api/content/hero.title', ['n' => 1], $jwt['editeur'])[0]);
    check('un refus ne change rien', 'Bienvenue' === $content()['fr']['hero.title']);

    check('retour au texte d\'origine', 204 === call('DELETE', '/api/content/hero.title', null, $jwt['editeur'])[0] && !isset($content()['fr']['hero.title']));
} finally {
    $db->rollBack();
    $cache->delete('google_jwks');
}

exit($failures ? 1 : 0);
