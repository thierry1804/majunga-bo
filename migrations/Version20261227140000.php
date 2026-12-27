<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mise en page de l’accueil : brouillon et versions publiées';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS page_layout (id INT AUTO_INCREMENT NOT NULL, slot VARCHAR(10) DEFAULT NULL, data LONGTEXT NOT NULL, revision INT NOT NULL, published_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', author VARCHAR(180) DEFAULT NULL, UNIQUE INDEX uniq_page_layout_slot (slot), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE page_layout');
    }
}
