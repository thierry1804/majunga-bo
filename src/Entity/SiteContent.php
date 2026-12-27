<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Texte du site public personnalisé depuis l'admin. Sans ligne, le site garde son texte d'origine. */
#[ORM\Entity]
#[ORM\Table(name: 'site_content')]
#[ORM\UniqueConstraint(name: 'uniq_site_content', columns: ['content_key', 'locale'])]
class SiteContent
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column(name: 'content_key', length: 100)]
        private string $key,
        /** fr, en, it, ou * pour ce qui n'a pas de langue. */
        #[ORM\Column(length: 2)]
        private string $locale,
        #[ORM\Column(type: Types::TEXT)]
        private string $value,
    ) {
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function setValue(string $value): void
    {
        $this->value = $value;
    }
}
