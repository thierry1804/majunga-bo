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
$stamp = function () use (&$jwt) {
    return call('GET', '/api/layout', null, $jwt['editeur'])[1]['stamp'] ?? null;
};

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
    check('anonyme refusé', 401 === call('GET', '/api/layout')[0] && 401 === call('PUT', '/api/layout/draft', ['layout' => $moved, 'revision' => 0])[0] && 401 === call('POST', '/api/layout/publish', ['revision' => 0, 'stamp' => 0])[0]);
    check('simple compte refusé', 403 === call('GET', '/api/layout', null, $jwt['membre'])[0] && 403 === call('PUT', '/api/layout/draft', ['layout' => $moved, 'revision' => 0], $jwt['membre'])[0] && 403 === call('POST', '/api/layout/publish', ['revision' => 0, 'stamp' => 0], $jwt['membre'])[0] && 403 === call('GET', '/api/layout/versions/1', null, $jwt['membre'])[0]);

    [, $start] = call('GET', '/api/layout', null, $jwt['editeur']);
    check('pas encore de brouillon', null === $start['layout'] && 0 === $start['revision'] && [] === $start['versions']);
    check('rien à publier', 422 === call('POST', '/api/layout/publish', ['revision' => 0, 'stamp' => 0], $jwt['editeur'])[0]);

    [$code, $saved] = call('PUT', '/api/layout/draft', ['layout' => $moved, 'revision' => 0], $jwt['editeur']);
    check('brouillon enregistré', 200 === $code && 1 === $saved['revision']);
    check('le public ne voit pas le brouillon', [200, []] === $public());
    check('brouillon relu', $moved === call('GET', '/api/layout', null, $jwt['admin'])[1]['layout']);
    check('brouillon périmé refusé', 409 === call('PUT', '/api/layout/draft', ['layout' => $page($ids), 'revision' => 0], $jwt['admin'])[0]);
    check('publication périmée refusée', 409 === call('POST', '/api/layout/publish', ['revision' => 0, 'stamp' => 0], $jwt['admin'])[0]);

    check('publication', 200 === call('POST', '/api/layout/publish', ['revision' => 1, 'stamp' => $stamp()], $jwt['editeur'])[0]);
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
        call('POST', '/api/layout/publish', ['revision' => 2, 'stamp' => $stamp()], $jwt['editeur']);
    }
    $versions = call('GET', '/api/layout', null, $jwt['editeur'])[1]['versions'];
    check('20 versions gardées, la plus récente d\'abord', 20 === \count($versions) && $versions[0]['id'] > $versions[19]['id'] && 'editeur@layout.test' === $versions[0]['author']);
    check('une version se relit', $page($ids) === call('GET', "/api/layout/versions/{$versions[0]['id']}", null, $jwt['editeur'])[1]['layout']);
    check('version inconnue', 404 === call('GET', '/api/layout/versions/999999', null, $jwt['editeur'])[0]);

    // Sections libres
    $db->executeStatement('DELETE FROM page_layout');
    $el = fn (string $n, string $type, array $more = []) => ['id' => 'e'.str_pad($n, 8, '0', \STR_PAD_LEFT), 'type' => $type] + $more;
    $free = fn (array $columns, string $id = 's00000001') => ['id' => $id, 'type' => 'free', 'hidden' => false, 'columns' => $columns];
    $with = function (array ...$extra) use ($page, $ids) {
        $layout = $page($ids);
        array_push($layout['sections'], ...$extra);

        return $layout;
    };
    $put = function (array $layout) use (&$jwt) {
        $revision = call('GET', '/api/layout', null, $jwt['editeur'])[1]['revision'];
        $code = call('PUT', '/api/layout/draft', ['layout' => $layout, 'revision' => $revision, 'features' => 3], $jwt['editeur'])[0];

        return [$code, call('GET', '/api/layout', null, $jwt['editeur'])[1]['layout']];
    };
    $good = $with($free([
        [$el('1', 'title', ['size' => 'large', 'text' => ['fr' => 'Bonjour', 'en' => 'Hello']]), $el('2', 'text', ['html' => ['fr' => '<p>Un <strong>texte</strong></p>']])],
        [$el('3', 'image', ['file' => 'plage-abc123.webp', 'alt' => ['fr' => 'La plage']]), $el('4', 'button', ['label' => ['fr' => 'Réserver'], 'link' => '#booking']), $el('5', 'spacer', ['size' => 'm']), $el('6', 'divider')],
    ]));
    check('section libre enregistrée telle quelle', [200, $good] === $put($good));
    $empty = $with($free([[$el('1', 'image', ['file' => '', 'alt' => []]), $el('2', 'button', ['label' => [], 'link' => ''])]]));
    check('éléments pas encore remplis acceptés', 200 === $put($empty)[0]);

    [$code, $kept] = $put($with($free([[$el('1', 'text', ['html' => ['fr' => '<p onclick="x()">a<script>alert(1)</script></p><img src=x onerror=y>', 'xx' => 'autre']])]])));
    $html = $kept['sections'][6]['columns'][0][0]['html'] ?? null;
    check('texte nettoyé', 200 === $code && ['fr' => '<p>a</p>'] === $html);

    $button = fn (string $link) => $with($free([[$el('1', 'button', ['label' => ['fr' => 'x'], 'link' => $link])]]));
    foreach (['https://exemple.mg/a', 'mailto:a@b.mg', 'tel:+261340000000', '#tours'] as $link) {
        check("lien accepté : $link", 200 === $put($button($link))[0]);
    }
    $bad = [
        'lien javascript' => $button('javascript:alert(1)'),
        'lien data' => $button('data:text/html,x'),
        'ancre inconnue' => $button('#admin'),
        'lien avec espace' => $button('https://a.mg/ x'),
        'type inconnu' => $with($free([[$el('1', 'video')]])),
        'image hors dossier' => $with($free([[$el('1', 'image', ['file' => '../.env', 'alt' => []])]])),
        'image distante' => $with($free([[$el('1', 'image', ['file' => 'https://ailleurs/x.webp', 'alt' => []])]])),
        'texte non texte' => $with($free([[$el('1', 'title', ['size' => 'large', 'text' => ['fr' => ['a']]])]])),
        'titre trop long' => $with($free([[$el('1', 'title', ['size' => 'large', 'text' => ['fr' => str_repeat('a', 201)]])]])),
        'cinq colonnes' => $with($free([[], [], [], [], []])),
        'aucune colonne' => $with($free([])),
        'identifiant en double' => $with($free([[$el('1', 'divider'), $el('1', 'divider')]])),
        'identifiant libre' => $with($free([[]], 'intrus')),
        'bloc existant devenu libre' => $with($free([[]], 'hero')),
        'trop de sections' => $with(...array_map(fn ($i) => $free([[]], \sprintf('s%08d', $i)), range(1, 21))),
        'trop d\'éléments' => $with($free([array_map(fn ($i) => $el((string) $i, 'divider'), range(1, 21))])),
    ];
    foreach ($bad as $label => $layout) {
        check("refusé : $label", 422 === $put($layout)[0]);
    }

    // Tout nom que l'envoi d'image peut produire
    foreach (['-6b3159cf8905d.webp', '___-6b31.webp', str_repeat('a', 230).'.webp'] as $file) {
        check('nom d\'image accepté : '.substr($file, 0, 20), 200 === $put($with($free([[$el('1', 'image', ['file' => $file, 'alt' => []])]])))[0]);
    }
    check('adresse accentuée de moins de 500 caractères', 200 === $put($button('https://a.mg/'.str_repeat('é', 400)))[0]);
    $long = fn (string $html) => $with($free([[$el('1', 'text', ['html' => ['fr' => $html]])]]));
    [$code, $kept] = $put($long('<p>'.str_repeat("'", 49000).'</p>'));
    check('texte que le nettoyage allonge : accepté', 200 === $code);
    check('et réenregistrable tel quel', 200 === $put($kept)[0]);
    check('texte démesuré refusé', 422 === $put($long('<p>'.str_repeat('a', 300001).'</p>'))[0]);

    // Réglages de style
    $styled = fn (string $id, array $style) => ['format' => 1, 'sections' => array_map(fn ($s) => $s + ($s['id'] === $id ? ['style' => $style] : []), $page($ids)['sections'])];
    $looks = $styled('about', ['bg' => '#062626', 'space' => 'xl', 'hide' => 'phone']);
    check('style d\'un bloc gardé', [200, $looks] === $put($looks));
    check('réservation : jamais masquée sur un appareil', !isset($put($styled('booking', ['hide' => 'phone', 'bg' => '#ffffff']))[1]['sections'][5]['style']['hide']));
    check('accueil : ni fond ni marges', !isset($put($styled('hero', ['bg' => '#ffffff', 'space' => 's']))[1]['sections'][0]['style']));
    check('réglage inconnu retiré', ['bg' => '#ffffff'] === $put($styled('tours', ['bg' => '#ffffff', 'css' => 'x', 'color' => '#000000']))[1]['sections'][3]['style']);
    $rich = $with(['style' => ['bg' => '#0f4444', 'color' => '#ffffff', 'image' => 'fond-1.webp', 'space' => 'none', 'hide' => 'desktop']] + $free([[
        $el('1', 'title', ['size' => 'xl', 'text' => ['fr' => 'T'], 'style' => ['color' => '#c45c3e', 'font' => 'sans', 'align' => 'center']]),
        $el('2', 'text', ['html' => ['fr' => '<p>a</p>'], 'style' => ['size' => 'l', 'align' => 'right']]),
        $el('3', 'image', ['file' => '', 'alt' => [], 'style' => ['size' => 's', 'align' => 'center']]),
        $el('4', 'button', ['label' => [], 'link' => '', 'style' => ['color' => '#ffffff', 'size' => 'l']]),
    ]]));
    [$code, $kept] = $put($rich);
    check('section libre stylée gardée', 200 === $code && $kept['sections'][6] == $rich['sections'][6]);
    foreach ([
        'couleur libre' => ['bg' => 'red; background:url(x)'],
        'couleur courte' => ['bg' => '#fff'],
        'marge inconnue' => ['space' => '99px'],
        'masquage inconnu' => ['hide' => 'tout'],
    ] as $label => $style) {
        check("refusé : $label", 422 === $put($styled('tours', $style))[0]);
    }
    check('refusé : image de fond distante', 422 === $put($with(['style' => ['image' => 'https://a/x.webp']] + $free([[]])))[0]);
    check('refusé : police inconnue', 422 === $put($with($free([[$el('1', 'title', ['size' => 'large', 'text' => [], 'style' => ['font' => 'Comic']])]])))[0]);
    check('refusé : style non structuré', 422 === $put($with(['style' => 'x'] + $free([[]])))[0]);

    $put($looks);
    $revision = call('GET', '/api/layout', null, $jwt['editeur'])[1]['revision'];
    check('constructeur sans les styles : refusé', 409 === call('PUT', '/api/layout/draft', ['layout' => $page($ids), 'revision' => $revision, 'features' => 2], $jwt['editeur'])[0]);

    // Lignes écrites avant les textes : la disposition seule
    $db->executeStatement('DELETE FROM page_layout');
    $db->executeStatement('DELETE FROM site_content');
    $db->insert('site_content', ['content_key' => 'hero.city', 'locale' => 'fr', 'value' => 'Ancienne ville']);
    $db->insert('page_layout', ['data' => json_encode($moved), 'revision' => 0, 'published_at' => '2026-12-01 00:00:00', 'author' => 'a@layout.test']);
    $old = (int) $db->lastInsertId();
    $db->insert('page_layout', ['slot' => 'draft', 'data' => json_encode($page($ids)), 'revision' => 4]);
    check('ancienne version toujours en ligne', [200, $moved] === $public());
    [, $legacy] = call('GET', '/api/layout', null, $jwt['editeur']);
    check('ancien brouillon repris avec les textes en ligne', $page($ids) === $legacy['layout'] && 4 === $legacy['revision'] && ['fr' => ['hero.city' => 'Ancienne ville']] === $legacy['content']);
    check('ancienne version : sans textes', ['layout' => $moved, 'content' => null] === call('GET', "/api/layout/versions/$old", null, $jwt['editeur'])[1]);

    // Textes et photos : dans le brouillon, comme la disposition
    $db->executeStatement('DELETE FROM page_layout');
    $db->executeStatement('DELETE FROM site_content');
    $db->insert('site_content', ['content_key' => 'hero.title', 'locale' => 'fr', 'value' => 'En ligne']);
    $live = fn () => call('GET', '/api/public/content')[1];
    $state = fn () => call('GET', '/api/layout', null, $jwt['editeur'])[1];
    $write = fn (string $k, array $values) => call('PUT', "/api/layout/content/$k", ['values' => $values], $jwt['editeur']);
    $publish = function () use ($state, &$jwt) {
        $now = $state();

        return call('POST', '/api/layout/publish', ['revision' => $now['revision'], 'stamp' => $now['stamp']], $jwt['editeur'])[0];
    };
    $start = $state();
    check('le brouillon part de ce qui est en ligne', 'En ligne' === $start['content']['fr']['hero.title'] && $start['content'] === $start['published']['content']);
    check('rien à publier sans changement', 422 === $publish());

    check('textes : anonyme et simple compte refusés', 401 === call('PUT', '/api/layout/content/hero.title', ['values' => ['fr' => 'x']])[0] && 403 === call('PUT', '/api/layout/content/hero.title', ['values' => ['fr' => 'x']], $jwt['membre'])[0] && 403 === call('DELETE', '/api/layout/content/hero.title', null, $jwt['membre'])[0] && 403 === call('PUT', '/api/layout/content', ['content' => []], $jwt['membre'])[0] && 403 === call('POST', '/api/layout/discard', [], $jwt['membre'])[0]);
    [$code, $answer] = $write('hero.title', ['fr' => 'Brouillon']);
    check('texte enregistré dans le brouillon', 200 === $code && ['fr' => 'Brouillon'] === $answer['values']);
    check('le public lit toujours l\'ancien', 'En ligne' === $live()['fr']['hero.title']);
    check('le brouillon donne le nouveau', 'Brouillon' === $state()['content']['fr']['hero.title'] && 'En ligne' === $state()['published']['content']['fr']['hero.title']);
    check('un texte ne change pas la révision de la disposition', 0 === $state()['revision']);
    check('disposition enregistrée ensuite sans conflit', 200 === call('PUT', '/api/layout/draft', ['layout' => $moved, 'revision' => 0, 'features' => 3], $jwt['editeur'])[0] && 'Brouillon' === $state()['content']['fr']['hero.title']);
    $write('contact.phone', ['*' => '+261 34 00 000 00']);
    check('un autre champ ne touche pas au premier', 'Brouillon' === $state()['content']['fr']['hero.title']);
    check('valeur refusée : brouillon inchangé', 422 === $write('contact.email', ['*' => 'non'])[0] && !isset($state()['content']['*']['contact.email']));

    $now = $state();
    check('publier sans dire ce qu\'on a vu : refusé', 409 === call('POST', '/api/layout/publish', ['revision' => $now['revision']], $jwt['editeur'])[0]);
    $write('hero.city', ['fr' => 'Arrivé entre-temps']);
    check('brouillon changé depuis : publication refusée', 409 === call('POST', '/api/layout/publish', ['revision' => $now['revision'], 'stamp' => $now['stamp']], $jwt['editeur'])[0] && 'En ligne' === $live()['fr']['hero.title']);
    check('publication', 200 === $publish());
    check('textes et disposition en ligne ensemble', 'Brouillon' === $live()['fr']['hero.title'] && '+261 34 00 000 00' === $live()['*']['contact.phone'] && [200, $moved] === $public());
    check('la version garde les textes', 'Brouillon' === call('GET', "/api/layout/versions/{$state()['versions'][0]['id']}", null, $jwt['editeur'])[1]['content']['fr']['hero.title']);

    [$code, $old] = call('PUT', '/api/content/hero.title', ['values' => ['fr' => 'Direct']], $jwt['editeur']);
    check('ancien enregistrement direct : refusé', 409 === $code && str_contains($old['message'], 'Rechargez la page'));
    check('ancienne remise à zéro : refusée', 409 === call('DELETE', '/api/content/hero.title', null, $jwt['editeur'])[0] && 'Brouillon' === $live()['fr']['hero.title']);

    check('remise au texte d\'origine, en brouillon', 204 === call('DELETE', '/api/layout/content/hero.title', null, $jwt['editeur'])[0] && !isset($state()['content']['fr']['hero.title']) && 'Brouillon' === $live()['fr']['hero.title']);
    check('tous les textes d\'un coup (reprise d\'une version)', 200 === call('PUT', '/api/layout/content', ['content' => ['fr' => ['hero.title' => 'Repris']]], $jwt['editeur'])[0] && ['fr' => ['hero.title' => 'Repris']] === $state()['content']);
    check('lot avec une valeur refusée : rien ne change', 422 === call('PUT', '/api/layout/content', ['content' => ['fr' => ['hero.title' => 'Z', 'intrus.x' => 'y']]], $jwt['editeur'])[0] && 'Repris' === $state()['content']['fr']['hero.title']);
    // Une page déjà nettoyée est plus longue que sa saisie : elle doit pouvoir être reprise
    $legal = '<p>'.str_repeat("'", 59000).'</p>';
    $write('page.terms', ['fr' => $legal]);
    $kept = $state()['content'];
    check('longue page reprise telle quelle', 200 === call('PUT', '/api/layout/content', ['content' => $kept], $jwt['editeur'])[0]);

    $before = $state();
    call('PUT', '/api/layout/draft', ['layout' => $page($ids), 'revision' => $before['revision'], 'features' => 3], $jwt['editeur']);
    $seen = $state();
    $write('hero.city', ['fr' => 'Saisi par un collègue']);
    check('abandon sans avoir vu les derniers changements : refusé', 409 === call('POST', '/api/layout/discard', ['revision' => $seen['revision'], 'stamp' => $seen['stamp']], $jwt['editeur'])[0] && 'Saisi par un collègue' === $state()['content']['fr']['hero.city']);
    $now = $state();
    check('abandon du brouillon', 200 === call('POST', '/api/layout/discard', ['revision' => $now['revision'], 'stamp' => $now['stamp']], $jwt['editeur'])[0]);
    $after = $state();
    check('brouillon revenu à ce qui est en ligne', $moved === $after['layout'] && $after['content'] === $after['published']['content'] && $after['revision'] > $before['revision'] && $after['stamp'] > $before['stamp']);
    $db->executeStatement('DELETE FROM site_content');

    // Un constructeur d'avant les sections libres, resté ouvert, les effacerait sans le voir
    $put($good);
    $current = call('GET', '/api/layout', null, $jwt['editeur'])[1];
    [$code, $answer] = call('PUT', '/api/layout/draft', ['layout' => $page($ids), 'revision' => $current['revision']], $jwt['editeur']);
    check('ancienne version : refusée', 409 === $code && str_contains($answer['message'] ?? '', 'Rechargez la page'));
    check('les sections libres sont toujours là', $good === call('GET', '/api/layout', null, $jwt['editeur'])[1]['layout']);
} finally {
    $db->rollBack();
    $cache->delete('google_jwks');
}

exit($failures ? 1 : 0);
