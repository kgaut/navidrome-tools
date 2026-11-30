<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Issue #325: cache of the MusicBrainz artist searches made by
 * `app:aliases:musicbrainz`, so the unmatched artists are not all searched
 * again every night.
 */
final class Version20261130120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add musicbrainz_artist_search_cache (#325).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE musicbrainz_artist_search_cache (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, artist_key VARCHAR(512) NOT NULL, candidates CLOB NOT NULL, checked_at DATETIME NOT NULL)');
        $this->addSql('CREATE UNIQUE INDEX uniq_mb_artist_search_key ON musicbrainz_artist_search_cache (artist_key)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE musicbrainz_artist_search_cache');
    }
}
