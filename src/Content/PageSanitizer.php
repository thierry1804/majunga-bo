<?php

namespace App\Content;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/** Ne laisse passer que la mise en forme proposée par l'éditeur des pages légales. */
final class PageSanitizer
{
    /** Chaîne vide si la page ne contient aucun texte. */
    public static function clean(string $html): string
    {
        // La longueur est déjà contrôlée : on ne laisse pas le nettoyeur tronquer
        $config = (new HtmlSanitizerConfig())->withMaxInputLength(-1);
        foreach (['h2', 'h3', 'p', 'br', 'strong', 'em', 'ul', 'ol', 'li'] as $element) {
            $config = $config->allowElement($element);
        }
        $config = $config
            ->allowElement('a', ['href'])
            ->allowLinkSchemes(['https', 'http', 'mailto', 'tel'])
            ->forceAttribute('a', 'rel', 'noopener noreferrer')
            ->forceAttribute('a', 'target', '_blank');

        $clean = trim((new HtmlSanitizer($config))->sanitize($html));
        $text = html_entity_decode(strip_tags($clean), \ENT_QUOTES | \ENT_HTML5);

        return '' === preg_replace('/[\s\x{00A0}]+/u', '', $text) ? '' : $clean;
    }
}
