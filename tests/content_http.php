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

/** Enregistre dans le brouillon puis publie, comme le fait l'écran « Modifier le site ». */
function edit(string $method, string $path, ?array $body = null, ?string $jwt = null): array
{
    $answer = call($method, str_replace('/api/content/', '/api/layout/content/', $path), $body, $jwt);
    if ($answer[0] < 300) {
        [, $draft] = call('GET', '/api/layout', null, $jwt);
        call('POST', '/api/layout/publish', ['revision' => $draft['revision'], 'stamp' => $draft['stamp']], $jwt);
    }

    return $answer;
}

$db->beginTransaction();
try {
    $db->executeStatement('DELETE FROM site_content');
    $db->executeStatement('DELETE FROM page_layout');
    $jwt = [];
    foreach (['admin' => '["ROLE_ADMIN"]', 'editeur' => '["ROLE_EDITOR"]', 'membre' => '["ROLE_USER"]'] as $who => $roles) {
        $db->insert('`user`', ['email' => "$who@contenu.test", 'roles' => $roles, 'password' => 'x']);
        $jwt[$who] = call('POST', '/api/login/google', ['credential' => googleToken($key, ['email' => "$who@contenu.test"])])[1]['token'] ?? 'aucun';
    }

    check('lecture publique, vide au départ', [200, []] === call('GET', '/api/public/content'));

    $title = ['values' => ['fr' => 'Venez voir', 'en' => 'Come and see']];
    check('anonyme refusé', 401 === edit('PUT', '/api/content/hero.title', $title)[0]);
    check('simple compte refusé', 403 === edit('PUT', '/api/content/hero.title', $title, $jwt['membre'])[0]);
    check('simple compte refusé : suppression', 403 === edit('DELETE', '/api/content/hero.title', null, $jwt['membre'])[0]);
    foreach (['editeur', 'admin'] as $who) {
        check("$who enregistre un texte", 200 === edit('PUT', '/api/content/hero.title', $title, $jwt[$who])[0]);
    }
    check('relu par le public', 'Venez voir' === ($content()['fr']['hero.title'] ?? null) && 'Come and see' === ($content()['en']['hero.title'] ?? null));

    edit('PUT', '/api/content/hero.title', ['values' => ['fr' => 'Bienvenue']], $jwt['editeur']);
    check('une langue non envoyée est gardée', 'Bienvenue' === $content()['fr']['hero.title'] && 'Come and see' === ($content()['en']['hero.title'] ?? null));
    [, $saved] = edit('PUT', '/api/content/hero.title', ['values' => ['en' => null]], $jwt['editeur']);
    check('une langue à null revient au texte d\'origine', !isset($content()['en']['hero.title']) && 'Bienvenue' === $content()['fr']['hero.title']);
    check('la réponse donne tout ce qui reste', ['fr' => 'Bienvenue'] === ($saved['values'] ?? null));

    check('coordonnée sans langue', 200 === edit('PUT', '/api/content/contact.phone', ['values' => ['*' => '+261 34 00 000 00']], $jwt['editeur'])[0]);
    check('relue', '+261 34 00 000 00' === ($content()['*']['contact.phone'] ?? null));

    check('photo enregistrée', 200 === edit('PUT', '/api/content/photo.hero', ['values' => ['*' => 'IMG-2026-6a1b2c.webp']], $jwt['editeur'])[0] && 'IMG-2026-6a1b2c.webp' === ($content()['*']['photo.hero'] ?? null));

    $tooBig = new \Symfony\Component\HttpFoundation\File\UploadedFile(__FILE__, 'photo.jpg', 'image/jpeg', \UPLOAD_ERR_INI_SIZE, true);
    $upload = $kernel->handle(Request::create('/api/images/upload', 'POST', [], [], ['image' => $tooBig], ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => "Bearer {$jwt['editeur']}"]));
    check('photo que PHP rejette : message clair', 400 === $upload->getStatusCode() && str_contains((string) $upload->getContent(), 'lourde'));

    $dirty = '<h2>Annulation</h2><p onclick="vol()">Gratuite <strong>48 h</strong> avant.<script>alert(1)</script></p>'
        .'<p><a href="javascript:alert(1)">piège</a> <a href="https://madabooking.mg">site</a> <a href="mailto:info@madabooking.mg">écrire</a></p><ul><li>Un</li></ul><img src=x onerror=alert(1)><iframe src="https://x.test"></iframe>';
    [$code, $page] = edit('PUT', '/api/content/page.terms', ['values' => ['fr' => $dirty]], $jwt['editeur']);
    $html = $content()['fr']['page.terms'] ?? '';
    check('page légale enregistrée', 200 === $code && str_contains($html, '<h2>Annulation</h2>') && str_contains($html, '<strong>48 h</strong>') && str_contains($html, '<li>Un</li>'));
    check('rien d\'exécutable ne passe', !preg_match('/script|onclick|onerror|javascript:|<iframe|<img|alert/i', $html));
    check('les liens sûrs restent, ouverts à part', str_contains($html, 'href="https://madabooking.mg"') && str_contains($html, 'href="mailto:info') && str_contains($html, 'rel="noopener noreferrer"'));
    check('la réponse est le texte nettoyé', $html === ($page['values']['fr'] ?? null));
    $long = '<p>'.str_repeat('a', 30000).'</p>';
    edit('PUT', '/api/content/page.privacy', ['values' => ['fr' => $long]], $jwt['editeur']);
    check('un long texte n\'est pas tronqué', $long === ($content()['fr']['page.privacy'] ?? null));
    check('page démesurée refusée', 422 === edit('PUT', '/api/content/page.terms', ['values' => ['fr' => '<p>'.str_repeat('a', 61000).'</p>']], $jwt['editeur'])[0]);
    edit('PUT', '/api/content/page.privacy', ['values' => ['fr' => '<p></p><p> </p>']], $jwt['editeur']);
    check('page sans texte : retirée', !isset($content()['fr']['page.privacy']));

    // La production (PHP 8.2) analyse le HTML autrement que PHP 8.4
    foreach (['du serveur' => null, 'de PHP 8.2' => new \Symfony\Component\HtmlSanitizer\Parser\MastermindsParser()] as $which => $parser) {
        $out = \App\Content\PageSanitizer::clean('<ol start="3"><li><p>Trois</p></li></ol><p onclick="x()">ok<script>alert(1)</script></p>', $parser);
        check("analyseur $which : numérotation gardée, script retiré", '<ol start="3"><li><p>Trois</p></li></ol><p>ok</p>' === $out);
    }

    foreach (['shuttle.importantInfo.items.0', 'booking.form.seatsLeft_one', 'flights.title', 'booking.form.errors.disabled'] as $any) {
        check("tout texte du site : $any", 200 === edit('PUT', "/api/content/$any", ['values' => ['fr' => 'x']], $jwt['editeur'])[0]);
    }

    $refused = [
        'rubrique inconnue' => ['intrus.title', ['fr' => 'x']],
        'rubrique seule' => ['booking', ['fr' => 'x']],
        'clé trop longue' => ['booking.'.str_repeat('a', 100), ['fr' => 'x']],
        'langue inconnue' => ['hero.title', ['de' => 'x']],
        'coordonnée avec une langue' => ['contact.phone', ['fr' => '034']],
        'texte sans langue' => ['hero.title', ['*' => 'x']],
        'trop long' => ['hero.title', ['fr' => str_repeat('a', 2001)]],
        'e-mail invalide' => ['contact.email', ['*' => 'pas une adresse']],
        'téléphone invalide' => ['contact.phone', ['*' => 'appelez-moi']],
        'WhatsApp invalide' => ['contact.whatsapp', ['*' => '12']],
        'WhatsApp sans indicatif' => ['contact.whatsapp', ['*' => '032 64 782 91']],
        'photo : adresse externe' => ['photo.hero', ['*' => 'https://ailleurs.test/x.webp']],
        'photo : chemin' => ['photo.aboutMain', ['*' => '../secret.webp']],
        'photo avec une langue' => ['photo.aboutSecondary', ['fr' => 'a.webp']],
        'valeur non textuelle' => ['hero.title', ['fr' => ['x']]],
    ];
    foreach ($refused as $label => [$name, $values]) {
        check("refusé : $label", 422 === edit('PUT', "/api/content/$name", ['values' => $values], $jwt['editeur'])[0]);
    }
    check('corps inattendu refusé', 422 === edit('PUT', '/api/content/hero.title', ['n' => 1], $jwt['editeur'])[0]);
    check('un refus ne change rien', 'Bienvenue' === $content()['fr']['hero.title']);

    edit('PUT', '/api/content/contact.phone', ['values' => ['*' => '+261 34 99 888 77']], $jwt['editeur']);
    $brand = (new \App\Service\BrandContacts($kernel->getContainer()->get('doctrine')->getManager()))->all();
    check('les e-mails reprennent le numéro personnalisé', '+261 34 99 888 77' === $brand['phone'] && '+261349988877' === $brand['phoneLink']);
    check('et gardent le reste d\'origine', 'info@madabooking.mg' === $brand['email'] && 'https://wa.me/261326478291' === $brand['whatsappUrl']);
    check('retour au texte d\'origine', 204 === edit('DELETE', '/api/content/hero.title', null, $jwt['editeur'])[0] && !isset($content()['fr']['hero.title']));
} finally {
    $db->rollBack();
    $cache->delete('google_jwks');
}

exit($failures ? 1 : 0);
