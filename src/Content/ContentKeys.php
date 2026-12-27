<?php

namespace App\Content;

/** Ce qui est modifiable sur le site, et les règles de chaque valeur. Miroir de `src/content/fields.ts` du front. */
final class ContentKeys
{
    public const LOCALES = ['fr', 'en', 'it'];
    /** Sans langue : une seule valeur, rangée sous « * ». */
    private const SHARED = ['about.year', 'contact.phone', 'contact.email', 'contact.whatsapp', 'contact.address', 'photo.hero', 'photo.aboutMain', 'photo.aboutSecondary'];
    private const TRANSLATED = [
        'hero.title', 'hero.city', 'hero.subtitle', 'hero.discoverTours', 'hero.bookShuttle',
        'about.sectionTitle', 'about.intro', 'about.distinction', 'about.since',
        'about.mission.title', 'about.mission.description', 'about.experience.title', 'about.experience.description',
        'trust.since2015', 'trust.since2015Detail', 'trust.localGuides', 'trust.localGuidesDetail',
        'trust.reliableShuttle', 'trust.reliableShuttleDetail', 'trust.languages', 'trust.languagesDetail',
        'footer.tagline', 'footer.ctaTitle', 'footer.ctaDescription', 'footer.ctaButton',
    ];

    /** Pages légales : du HTML, nettoyé avant enregistrement. */
    private const PAGES = ['page.terms', 'page.privacy'];

    public static function isPage(string $key): bool
    {
        return \in_array($key, self::PAGES, true);
    }

    public static function exists(string $key): bool
    {
        return \in_array($key, self::SHARED, true) || \in_array($key, self::TRANSLATED, true) || self::isPage($key);
    }

    /** Message d'erreur, ou null si la valeur est acceptable. */
    public static function check(string $key, string $locale, string $value): ?string
    {
        $shared = \in_array($key, self::SHARED, true);
        if ($shared ? '*' !== $locale : !\in_array($locale, self::LOCALES, true)) {
            return 'Langue non reconnue pour ce champ.';
        }
        if (mb_strlen($value) > match (true) { $shared => 200, self::isPage($key) => 60000, default => 2000 }) {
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
