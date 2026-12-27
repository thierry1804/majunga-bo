<?php
/**
 * php tests/roles_http.php
 * Droits par profil, sur la base locale, dans une transaction annulée à la fin.
 * L'éditeur fait tout, sauf les paramètres et les utilisateurs.
 */
use App\Kernel;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;

require __DIR__.'/support.php';

$_SERVER['GOOGLE_CLIENT_ID'] = $_ENV['GOOGLE_CLIENT_ID'] = TEST_CLIENT_ID;
$_SERVER['JWT_SECRET_KEY'] = $_ENV['JWT_SECRET_KEY'] = bin2hex(random_bytes(32));
$_SERVER['JWT_PASSPHRASE'] = $_ENV['JWT_PASSPHRASE'] = '';
$_SERVER['MAILER_DSN'] = $_ENV['MAILER_DSN'] = 'null://null';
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
    $type = 'PATCH' === $method ? 'application/merge-patch+json' : 'application/json';
    $server = ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => '10.'.random_int(0, 255).'.'.random_int(0, 255).'.'.random_int(1, 254)];
    if ($jwt) {
        $server['HTTP_AUTHORIZATION'] = "Bearer $jwt";
    }
    $response = $kernel->handle(Request::create($path, $method, [], [], [], $server, null === $body ? null : json_encode($body)));

    return [$response->getStatusCode(), json_decode((string) $response->getContent(), true) ?? []];
}

$tour = ['title' => 'Essai', 'description' => 'Essai', 'price' => '10', 'duration' => '1 jour', 'highlights' => []];
$shuttle = ['departureTime' => '06:00:00', 'arrivalTime' => '06:45:00', 'route' => 'Essai', 'price' => '10'];
$booking = ['serviceType' => 'custom_shuttle', 'userName' => 'Essai', 'userEmail' => 'client@example.test', 'bookingDate' => '2030-01-01', 'participants' => 1, 'totalPrice' => '10'];

$db->beginTransaction();
try {
    $jwt = [];
    foreach (['admin' => '["ROLE_ADMIN"]', 'editeur' => '["ROLE_EDITOR"]', 'membre' => '["ROLE_USER"]'] as $who => $roles) {
        $db->insert('`user`', ['email' => "$who@roles.test", 'roles' => $roles, 'password' => 'x']);
        $jwt[$who] = call('POST', '/api/login/google', ['credential' => googleToken($key, ['email' => "$who@roles.test"])])[1]['token'] ?? 'aucun';
    }
    $memberId = $db->fetchOne('SELECT id FROM `user` WHERE email = ?', ['membre@roles.test']);

    // Circuits, navettes, réservations : éditeur et admin oui, simple utilisateur non
    foreach (['editeur', 'admin'] as $who) {
        foreach (['tours' => $tour, 'shuttle_schedules' => $shuttle] as $resource => $data) {
            [$status, $created] = call('POST', "/api/$resource", $data, $jwt[$who]);
            check("$who crée ($resource)", 201 === $status);
            $item = "/api/$resource/".($created['id'] ?? 'absent');
            check("membre ne modifie pas ($resource)", 403 === call('PATCH', $item, ['isActive' => false], $jwt['membre'])[0]);
            $change = 'tours' === $resource ? ['isActive' => false] : ['isActive' => false, 'departureTime' => '06:00:00', 'arrivalTime' => '06:45:00'];
            check("$who modifie ($resource)", 200 === call('PATCH', $item, $change, $jwt[$who])[0]);
            if ('tours' === $resource) {
                check("$who gère les photos d'un circuit", 200 === call('PUT', "$item/images", ['imageUrls' => []], $jwt[$who])[0]);
                check('membre ne gère pas les photos', 403 === call('PUT', "$item/images", ['imageUrls' => []], $jwt['membre'])[0]);
            }
            check("membre ne supprime pas ($resource)", 403 === call('DELETE', $item, null, $jwt['membre'])[0]);
            check("$who supprime ($resource)", 204 === call('DELETE', $item, null, $jwt[$who])[0]);
            check("membre ne crée pas ($resource)", 403 === call('POST', "/api/$resource", $data, $jwt['membre'])[0]);
        }

        [, $created] = call('POST', '/api/bookings', $booking, $jwt['membre']);
        $item = '/api/bookings/'.($created['id'] ?? 'absent');
        check('membre ne confirme pas une réservation', 403 === call('PATCH', $item, ['status' => 'confirmed'], $jwt['membre'])[0]);
        check("$who confirme une réservation", 200 === call('PATCH', $item, ['status' => 'confirmed'], $jwt[$who])[0]);
        check("$who supprime une réservation", 204 === call('DELETE', $item, null, $jwt[$who])[0]);
    }

    // Images : envoi et suppression pour les éditeurs et les admins. Aucun fichier n'est touché.
    $image = '/api/images/essai-absent.webp';
    check('membre refusé : envoi d\'image', 403 === call('POST', '/api/images/upload', null, $jwt['membre'])[0]);
    check('membre refusé : suppression d\'image', 403 === call('DELETE', $image, null, $jwt['membre'])[0]);
    foreach (['editeur', 'admin'] as $who) {
        check("$who peut envoyer une image", 400 === call('POST', '/api/images/upload', null, $jwt[$who])[0]);
        check("$who peut supprimer une image", 404 === call('DELETE', $image, null, $jwt[$who])[0]);
    }
    check('anonyme refusé : envoi', 401 === call('POST', '/api/images/upload')[0]);
    check('anonyme refusé : suppression', 401 === call('DELETE', $image)[0]);
    check('lecture des images toujours publique', 404 === call('GET', $image)[0]);

    // Utilisateurs et paramètres : admin seulement
    $setting = ['key' => 'essai_roles', 'value' => '1', 'valueType' => 'string', 'category' => 'general', 'isPublic' => false];
    [$status, $created] = call('POST', '/api/site_settings', $setting, $jwt['admin']);
    check('admin crée un paramètre', 201 === $status);
    $settingItem = '/api/site_settings/'.($created['id'] ?? 'absent');
    $user = ['email' => 'nouveau@roles.test', 'roles' => ['ROLE_ADMIN'], 'password' => 'Secret123!'];
    $refused = [
        'liste des utilisateurs' => ['GET', '/api/users', null],
        'créer un utilisateur' => ['POST', '/api/users', $user],
        'modifier un utilisateur' => ['PATCH', "/api/users/$memberId", ['roles' => ['ROLE_ADMIN']]],
        'supprimer un utilisateur' => ['DELETE', "/api/users/$memberId", null],
        'promouvoir un utilisateur' => ['POST', "/api/users/$memberId/promote", ['role' => 'ROLE_ADMIN']],
        'créer un paramètre' => ['POST', '/api/site_settings', ['key' => 'essai_refus'] + $setting],
        'modifier un paramètre' => ['PATCH', $settingItem, ['value' => '2']],
        'supprimer un paramètre' => ['DELETE', $settingItem, null],
    ];
    foreach ($refused as $label => [$method, $path, $body]) {
        check("éditeur refusé : $label", 403 === call($method, $path, $body, $jwt['editeur'])[0]);
    }
} finally {
    $db->rollBack();
    $cache->delete('google_jwks');
}

exit($failures ? 1 : 0);
