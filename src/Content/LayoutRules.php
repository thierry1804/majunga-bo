<?php

namespace App\Content;

/** Ce qu'une mise en page de l'accueil peut contenir. Miroir de `src/layout/layout.ts` du front. */
final class LayoutRules
{
    private const SECTIONS = ['hero', 'trust', 'about', 'tours', 'shuttle', 'booking'];

    /**
     * La mise en page réduite à ce qui est prévu, ou null si elle n'est pas acceptable :
     * chaque section une fois, et la réservation jamais masquée (les boutons « Réserver » y mènent).
     *
     * @return array{format: 1, sections: list<array{id: string, hidden: bool}>}|null
     */
    public static function clean(mixed $layout): ?array
    {
        if (!\is_array($layout) || 1 !== ($layout['format'] ?? null) || !\is_array($layout['sections'] ?? null)) {
            return null;
        }

        $sections = [];
        foreach ($layout['sections'] as $section) {
            $id = $section['id'] ?? null;
            $hidden = $section['hidden'] ?? null;
            if (!\in_array($id, self::SECTIONS, true) || isset($sections[$id]) || !\is_bool($hidden) || ('booking' === $id && $hidden)) {
                return null;
            }
            $sections[$id] = ['id' => $id, 'hidden' => $hidden];
        }

        return \count($sections) === \count(self::SECTIONS) ? ['format' => 1, 'sections' => array_values($sections)] : null;
    }
}
