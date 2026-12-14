<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Issue #341: last retry of each unmatched couple by the catch-up rotation of
 * expired misses, so a couple that misses without leaving a negative in the
 * cache is not put back in the queue on every run.
 */
final class Version20261214100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add unmatched_retry (#341).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE unmatched_retry (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, artist_norm VARCHAR(512) NOT NULL, title_norm VARCHAR(512) NOT NULL, retried_at DATETIME NOT NULL)');
        $this->addSql('CREATE UNIQUE INDEX uniq_unmatched_retry_couple ON unmatched_retry (artist_norm, title_norm)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE unmatched_retry');
    }
}
