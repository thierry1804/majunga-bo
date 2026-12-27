<?php

namespace App\Content;

/** Ce qui est modifiable sur le site, et les règles de chaque valeur. Miroir de `src/content/fields.ts` du front. */
final class ContentKeys
{
    public const LOCALES = ['fr', 'en', 'it'];
    /** Sans langue : une seule valeur, rangée sous « * ». */
    private const SHARED = ['about.year', 'contact.phone', 'contact.email', 'contact.whatsapp', 'contact.address', 'photo.hero', 'photo.aboutMain', 'photo.aboutSecondary'];
    /** Rubriques des fichiers de traduction du site : tout leur texte est modifiable. */
    private const NAMESPACES = 'about|booking|flights|footer|hero|language|legal|maintenance|navigation|shuttle|tours|trust|weather|welcome';

    /** Pages légales : du HTML, nettoyé avant enregistrement. */
    private const PAGES = ['page.terms', 'page.privacy'];

    public static function isPage(string $key): bool
    {
        return \in_array($key, self::PAGES, true);
    }

    private static function isText(string $key): bool
    {
        return \strlen($key) <= 100 && 1 === preg_match('/^(?:'.self::NAMESPACES.')(?:\.[A-Za-z0-9_]+)+$/', $key);
    }

    public static function exists(string $key): bool
    {
        return \in_array($key, self::SHARED, true) || self::isPage($key) || self::isText($key);
    }

    /**
     * La valeur telle qu'elle sera gardée (null : texte d'origine), ou le message qui la refuse.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function accept(string $key, string $locale, mixed $value, bool $stored = false): array
    {
        if (null !== $value && !\is_string($value)) {
            return [null, 'Valeur invalide.'];
        }
        $value = trim((string) $value);
        if ('' === $value) {
            return [null, null];
        }
        if ($error = self::check($key, $locale, $value, $stored)) {
            return [null, $error];
        }
        if (self::isPage($key)) {
            $value = PageSanitizer::clean($value);
        }

        return ['' === $value ? null : $value, null];
    }

    /** Message d'erreur, ou null si la valeur est acceptable. */
    public static function check(string $key, string $locale, string $value, bool $stored = false): ?string
    {
        $shared = \in_array($key, self::SHARED, true);
        if ($shared ? '*' !== $locale : !\in_array($locale, self::LOCALES, true)) {
            return 'Langue non reconnue pour ce champ.';
        }
        if (mb_strlen($value) > match (true) { $shared => 200, // Le nettoyage allonge le HTML (une apostrophe en fait six) : une page déjà gardée doit pouvoir revenir
            self::isPage($key) => $stored ? 400000 : 60000, default => 2000 }) {
            return 'Texte trop long.';
        }

        return match (true) {
            'contact.email' === $key && !filter_var($value, FILTER_VALIDATE_EMAIL) => 'Adresse e-mail invalide.',
            'contact.phone' === $key && !preg_match('/^\+?[\d ().-]{6,25}$/', $value) => 'Numéro de téléphone invalide.',
            'contact.whatsapp' === $key && !preg_match('/^\+?[1-9][\d ]{7,19}$/', $value) => 'Numéro WhatsApp invalide : indicatif du pays puis le numéro.',
            // Un nom de fichier déjà téléversé, jamais une adresse ni un chemin
            str_starts_with($key, 'photo.') && !preg_match('/^[A-Za-z0-9_-]+\.webp$/', $value) => 'Photo non reconnue.',
            default => null,
        };
    }
}
