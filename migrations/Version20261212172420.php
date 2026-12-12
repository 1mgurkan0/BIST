<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261212172420 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE bist_symbol (id INT AUTO_INCREMENT NOT NULL, symbol VARCHAR(20) NOT NULL, status VARCHAR(20) NOT NULL, miss_count SMALLINT DEFAULT 0 NOT NULL, first_seen_at DATETIME NOT NULL, last_seen_at DATETIME NOT NULL, inactive_at DATETIME DEFAULT NULL, INDEX IDX_BIST_SYMBOL_STATUS (status), UNIQUE INDEX UNIQ_BIST_SYMBOL_SYMBOL (symbol), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP TABLE bist_symbol');
    }
}
