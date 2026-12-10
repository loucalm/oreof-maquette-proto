<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261210085440 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TEMPORARY TABLE __temp__type_diplome_version AS SELECT id, annee_universitaire, config, based_on, type_diplome_id FROM type_diplome_version');
        $this->addSql('DROP TABLE type_diplome_version');
        $this->addSql('CREATE TABLE type_diplome_version (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, annee_universitaire VARCHAR(9) NOT NULL, config CLOB NOT NULL, based_on VARCHAR(80) DEFAULT NULL, type_diplome_id INTEGER NOT NULL, canvas_sync_base CLOB DEFAULT NULL, canvas_synced_at DATETIME DEFAULT NULL, parent_version_id INTEGER DEFAULT NULL, CONSTRAINT FK_2355E753BFB8FC7 FOREIGN KEY (type_diplome_id) REFERENCES type_diplome (id) ON UPDATE NO ACTION ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_2355E75CFFA355 FOREIGN KEY (parent_version_id) REFERENCES type_diplome_version (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO type_diplome_version (id, annee_universitaire, config, based_on, type_diplome_id) SELECT id, annee_universitaire, config, based_on, type_diplome_id FROM __temp__type_diplome_version');
        $this->addSql('DROP TABLE __temp__type_diplome_version');
        $this->addSql('CREATE UNIQUE INDEX uniq_type_diplome_annee ON type_diplome_version (type_diplome_id, annee_universitaire)');
        $this->addSql('CREATE INDEX IDX_2355E753BFB8FC7 ON type_diplome_version (type_diplome_id)');
        $this->addSql('CREATE INDEX IDX_2355E75CFFA355 ON type_diplome_version (parent_version_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TEMPORARY TABLE __temp__type_diplome_version AS SELECT id, annee_universitaire, config, based_on, type_diplome_id FROM type_diplome_version');
        $this->addSql('DROP TABLE type_diplome_version');
        $this->addSql('CREATE TABLE type_diplome_version (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, annee_universitaire VARCHAR(9) NOT NULL, config CLOB NOT NULL, based_on VARCHAR(80) DEFAULT NULL, type_diplome_id INTEGER NOT NULL, CONSTRAINT FK_2355E753BFB8FC7 FOREIGN KEY (type_diplome_id) REFERENCES type_diplome (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO type_diplome_version (id, annee_universitaire, config, based_on, type_diplome_id) SELECT id, annee_universitaire, config, based_on, type_diplome_id FROM __temp__type_diplome_version');
        $this->addSql('DROP TABLE __temp__type_diplome_version');
        $this->addSql('CREATE INDEX IDX_2355E753BFB8FC7 ON type_diplome_version (type_diplome_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_type_diplome_annee ON type_diplome_version (type_diplome_id, annee_universitaire)');
    }
}
