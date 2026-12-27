<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Mise en page de l'accueil : un brouillon (`slot` = draft) et les versions publiées (`slot` vide). */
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

    /** @return array<string, mixed> */
    public function getLayout(): array
    {
        return json_decode($this->data, true);
    }

    public function getData(): string
    {
        return $this->data;
    }

    public function getRevision(): int
    {
        return $this->revision;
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
