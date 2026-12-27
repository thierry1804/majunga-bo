<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Contenu du site public modifiable depuis l\'admin';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS site_content (
            id INT AUTO_INCREMENT NOT NULL,
            content_key VARCHAR(100) NOT NULL,
            locale VARCHAR(2) NOT NULL,
            value LONGTEXT NOT NULL,
            UNIQUE INDEX uniq_site_content (content_key, locale),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE site_content');
    }
}
