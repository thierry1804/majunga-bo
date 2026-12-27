<?php

namespace App\Content;

/** Ce qu'une mise en page de l'accueil peut contenir. Miroir de `src/layout/layout.ts` du front. */
final class LayoutRules
{
    private const SECTIONS = ['hero', 'trust', 'about', 'tours', 'shuttle', 'booking'];
    private const LOCALES = ['fr', 'en', 'it'];
    private const ANCHORS = ['#about', '#tours', '#shuttle', '#booking'];
    private const MAX_FREE = 20;
    private const MAX_COLUMNS = 4;
    private const MAX_ELEMENTS = 20;
    private const MAX_LINE = 200;
    /** Assez pour 50 000 caractères saisis, que le nettoyage peut allonger. */
    private const MAX_HTML = 300000;
    private const COLOUR = '/^#[0-9a-f]{6}$/Di';
    private const FILE = '/^[A-Za-z0-9_-]{1,250}\.webp$/D';
    /** Ce que chaque cible accepte. Miroir de `src/layout/style.ts`. */
    private const STYLES = [
        'hero' => ['hide'],
        'booking' => ['bg', 'space'],
        'block' => ['bg', 'space', 'hide'],
        'free' => ['bg', 'color', 'image', 'space', 'hide'],
        'title' => ['color', 'font', 'align'],
        'text' => ['color', 'font', 'align', 'size'],
        'image' => ['align', 'size'],
        'button' => ['color', 'align', 'size'],
    ];
    private const SIZES = ['text' => ['s', 'l'], 'image' => ['s', 'm'], 'button' => ['l']];
    private const CHOICES = [
        'space' => ['none', 's', 'l', 'xl'],
        'hide' => ['phone', 'desktop'],
        'font' => ['display', 'sans'],
        'align' => ['left', 'center', 'right'],
    ];

    /**
     * La mise en page réduite à ce qui est prévu, ou null si elle n'est pas acceptable :
     * chaque bloc du site une fois, la réservation jamais masquée (les boutons « Réserver » y mènent),
     * et des sections libres dont les textes sont nettoyés.
     *
     * @return array{format: 1, sections: list<array<string, mixed>>}|null
     */
    public static function clean(mixed $layout): ?array
    {
        if (!\is_array($layout) || 1 !== ($layout['format'] ?? null) || !\is_array($layout['sections'] ?? null)) {
            return null;
        }

        $sections = [];
        $seen = [];
        $blocks = 0;
        foreach ($layout['sections'] as $section) {
            $id = $section['id'] ?? null;
            $hidden = $section['hidden'] ?? null;
            if (!\is_string($id) || !\is_bool($hidden) || isset($seen[$id])) {
                return null;
            }
            $seen[$id] = true;

            if ('free' === ($section['type'] ?? null)) {
                $columns = self::columns($section['columns'] ?? null, $seen);
                if (!preg_match('/^s[a-z0-9]{8}$/D', $id) || null === $columns) {
                    return null;
                }
                $style = self::style($section, 'free');
                if (null === $style) {
                    return null;
                }
                $sections[] = ['id' => $id, 'type' => 'free', 'hidden' => $hidden, 'columns' => $columns] + $style;
            } else {
                if (!\in_array($id, self::SECTIONS, true) || ('booking' === $id && $hidden)) {
                    return null;
                }
                $style = self::style($section, \in_array($id, ['hero', 'booking'], true) ? $id : 'block');
                if (null === $style) {
                    return null;
                }
                $sections[] = ['id' => $id, 'hidden' => $hidden] + $style;
                ++$blocks;
            }
        }

        return \count(self::SECTIONS) === $blocks && \count($sections) - $blocks <= self::MAX_FREE
            ? ['format' => 1, 'sections' => $sections]
            : null;
    }

    /** @param array<string, true> $seen */
    private static function columns(mixed $columns, array &$seen): ?array
    {
        if (!\is_array($columns) || !array_is_list($columns) || !$columns || \count($columns) > self::MAX_COLUMNS) {
            return null;
        }

        $clean = [];
        foreach ($columns as $column) {
            if (!\is_array($column) || !array_is_list($column) || \count($column) > self::MAX_ELEMENTS) {
                return null;
            }
            $elements = [];
            foreach ($column as $element) {
                $id = $element['id'] ?? null;
                if (!\is_string($id) || !preg_match('/^e[a-z0-9]{8}$/D', $id) || isset($seen[$id])) {
                    return null;
                }
                $seen[$id] = true;
                $content = self::content($element);
                $style = null === $content ? null : self::style($element, $element['type']);
                if (null === $content || null === $style) {
                    return null;
                }
                $elements[] = ['id' => $id, 'type' => $element['type']] + $content + $style;
            }
            $clean[] = $elements;
        }

        return $clean;
    }

    /** Les champs propres à un type d'élément, ou null s'ils ne sont pas acceptables. */
    private static function content(array $element): ?array
    {
        switch ($element['type'] ?? null) {
            case 'title':
                $text = self::texts($element['text'] ?? null, self::MAX_LINE);
                $size = $element['size'] ?? null;

                return null === $text || !\in_array($size, ['xl', 'large', 'small'], true) ? null : ['size' => $size, 'text' => $text];
            case 'text':
                $html = self::texts($element['html'] ?? null, self::MAX_HTML);

                if (null === $html) {
                    return null;
                }
                $html = array_filter(array_map(PageSanitizer::clean(...), $html));

                // Ce qui est gardé doit pouvoir être enregistré de nouveau
                return max([0, ...array_map(mb_strlen(...), array_values($html))]) > self::MAX_HTML ? null : ['html' => $html];
            case 'image':
                $file = $element['file'] ?? null;
                $alt = self::texts($element['alt'] ?? null, self::MAX_LINE);

                // Un nom de fichier du dossier d'images, jamais un chemin : ni point ni barre oblique
                return null === $alt || !\is_string($file) || !preg_match('/^([A-Za-z0-9_-]{1,250}\.webp)?$/D', $file)
                    ? null
                    : ['file' => $file, 'alt' => $alt];
            case 'button':
                $label = self::texts($element['label'] ?? null, self::MAX_LINE);
                $link = $element['link'] ?? null;

                return null === $label || !self::isLink($link) ? null : ['label' => $label, 'link' => $link];
            case 'spacer':
                $size = $element['size'] ?? null;

                return \in_array($size, ['s', 'm', 'l'], true) ? ['size' => $size] : null;
            case 'divider':
                return [];
            default:
                return null;
        }
    }

    /**
     * `['style' => …]`, vide sans réglage, ou null si une valeur n'est pas acceptable.
     * Les réglages que la cible n'a pas sont retirés.
     */
    private static function style(array $owner, string $target): ?array
    {
        $style = $owner['style'] ?? [];
        if (!\is_array($style)) {
            return null;
        }

        $clean = [];
        foreach (self::STYLES[$target] ?? [] as $key) {
            if (!isset($style[$key])) {
                continue;
            }
            $value = $style[$key];
            $ok = \is_string($value) && match ($key) {
                'bg', 'color' => 1 === preg_match(self::COLOUR, $value),
                'image' => 1 === preg_match(self::FILE, $value),
                'size' => \in_array($value, self::SIZES[$target], true),
                default => \in_array($value, self::CHOICES[$key], true),
            };
            if (!$ok) {
                return null;
            }
            $clean[$key] = $value;
        }

        return $clean ? ['style' => $clean] : [];
    }

    /** Les trois langues au plus, les vides retirées. */
    private static function texts(mixed $texts, int $max): ?array
    {
        if (!\is_array($texts)) {
            return null;
        }

        $clean = [];
        foreach (self::LOCALES as $locale) {
            $value = $texts[$locale] ?? '';
            if (!\is_string($value) || mb_strlen($value) > $max) {
                return null;
            }
            if ('' !== $value) {
                $clean[$locale] = $value;
            }
        }

        return $clean;
    }

    private static function isLink(mixed $link): bool
    {
        return \is_string($link) && mb_strlen($link) <= 500 && (
            '' === $link
            || \in_array($link, self::ANCHORS, true)
            || 1 === preg_match('#^(https?://|mailto:|tel:)[^\s"<>]+$#Di', $link)
        );
    }
}
