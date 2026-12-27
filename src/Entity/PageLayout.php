<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** L'accueil et les textes du site : un brouillon (`slot` = draft, voir `LayoutDraft`) et les versions publiées (`slot` vide). */
#[ORM\Entity]
#[ORM\Table(name: 'page_layout')]
#[ORM\UniqueConstraint(name: 'uniq_page_layout_slot', columns: ['slot'])]
class PageLayout
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 10, nullable: true)]
    private ?string $slot = null;

    #[ORM\Column(type: Types::TEXT)]
    private string $data;

    #[ORM\Column]
    private int $revision = 0;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $publishedAt = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $author = null;

    public static function published(string $data, string $author): self
    {
        $version = new self();
        $version->data = $data;
        $version->author = $author;
        $version->publishedAt = new \DateTimeImmutable();

        return $version;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    /** @return array<string, mixed>|null null : la disposition n'a jamais été changée */
    public function getLayout(): ?array
    {
        $data = json_decode($this->data, true);

        // Version d'avant les textes : la disposition seule
        return isset($data['format']) ? $data : ($data['layout'] ?? null);
    }

    /** @return array<string, array<string, string>>|null null : version d'avant les textes */
    public function getContent(): ?array
    {
        return json_decode($this->data, true)['content'] ?? null;
    }

    public function getPublishedAt(): ?\DateTimeImmutable
    {
        return $this->publishedAt;
    }

    public function getAuthor(): ?string
    {
        return $this->author;
    }
}
