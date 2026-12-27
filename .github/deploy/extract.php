<?php
/**
 * Extraction de deployment.zip sur le serveur, appelée par le workflow GitHub.
 * Les valeurs __…__ sont remplies à chaque déploiement. Le script se supprime après usage.
 */
header('Content-Type: text/plain; charset=utf-8');

$token = $_SERVER['HTTP_X_DEPLOY_TOKEN'] ?? '';
if (!hash_equals('__TOKEN_HASH__', hash('sha256', $token)) || time() > (int) '__EXPIRES__') {
    http_response_code(404);
    exit;
}

set_time_limit(0);
ignore_user_abort(true);

$root = dirname(__DIR__);
$archive = $root . '/deployment.zip';
register_shutdown_function(static function () use ($archive) {
    @unlink($archive);
    @unlink(__FILE__);
});

function fail(string $message): never
{
    http_response_code(500);
    exit("ERREUR : $message\n");
}

function removeTree(string $dir): void
{
    foreach (array_diff(scandir($dir), ['.', '..']) as $name) {
        $path = "$dir/$name";
        is_dir($path) && !is_link($path) ? removeTree($path) : unlink($path);
    }
    rmdir($dir);
}

class_exists('ZipArchive') || fail("l'extension PHP zip est absente du serveur");
$zip = new ZipArchive();
$zip->open($archive) === true || fail('deployment.zip est introuvable ou illisible');
trim((string) $zip->getFromName('BUILD')) === '__BUILD__' || fail("l'archive ne correspond pas à ce déploiement");

// La configuration du serveur n'est jamais remplacée
$files = [];
for ($i = 0; $i < $zip->numFiles; $i++) {
    $name = $zip->getNameIndex($i);
    if (preg_match('#^\.env|^var/#', $name)) {
        continue;
    }
    if (basename($name) === '.htaccess' && file_exists("$root/$name")) {
        echo "Conservé (version du serveur) : $name\n";
        continue;
    }
    $files[] = $name;
}

// Copie des fichiers remplacés (hors vendor), pour pouvoir revenir en arrière
is_dir("$root/var") || mkdir("$root/var", 0775) || fail('impossible de créer var/');
$backup = new ZipArchive();
$backup->open("$root/var/deploy-backup.zip", ZipArchive::CREATE | ZipArchive::OVERWRITE) === true
    || fail('sauvegarde impossible, rien n\'a été modifié');
foreach ($files as $name) {
    if (!str_starts_with($name, 'vendor/') && is_file("$root/$name")) {
        $backup->addFile("$root/$name", $name);
    }
}
$backup->close() || fail('sauvegarde impossible, rien n\'a été modifié');

$zip->extractTo($root, $files) || fail("extraction incomplète, vérifiez l'espace disque et les droits");
$zip->close();
echo count($files) . " fichiers extraits\n";

$cache = "$root/var/cache/prod";
if (is_dir($cache)) {
    $old = $cache . '_' . bin2hex(random_bytes(4));
    rename($cache, $old) || fail('le cache var/cache/prod ne peut pas être vidé');
    removeTree($old);
}
if (function_exists('opcache_reset')) {
    opcache_reset();
}
echo "DEPLOY_OK\n";
