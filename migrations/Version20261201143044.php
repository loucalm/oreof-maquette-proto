<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261201143044 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Formulaires recopiés : fin des variantes (parent, champs connus du parent)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM node_type WHERE parent_id IS NOT NULL') > 0,
            'Des variantes de formulaire existent encore : lancez « bin/console app:formulaires:recopier » avec le code précédent avant cette migration.',
        );
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TEMPORARY TABLE __temp__node_type AS SELECT id, "key", label, icon, family, kind, position, capabilities, locked_capabilities, validation_rules, ects_target, numbered, number_style, global_numbering, choice_transformable, code_required, element_level, system, field_settings, scope, default_entry_key, default_entry_position, copied_at, origin_id, owner_version_id FROM node_type');
        $this->addSql('DROP TABLE node_type');
        $this->addSql('CREATE TABLE node_type (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, "key" VARCHAR(64) NOT NULL, label VARCHAR(120) NOT NULL, icon VARCHAR(64) DEFAULT NULL, family VARCHAR(20) NOT NULL, kind VARCHAR(20) NOT NULL, position INTEGER NOT NULL, capabilities CLOB NOT NULL, locked_capabilities CLOB NOT NULL, validation_rules CLOB DEFAULT \'[]\' NOT NULL, ects_target INTEGER DEFAULT NULL, numbered BOOLEAN NOT NULL, number_style VARCHAR(12) NOT NULL, global_numbering BOOLEAN NOT NULL, choice_transformable BOOLEAN NOT NULL, code_required BOOLEAN NOT NULL, element_level BOOLEAN DEFAULT 0 NOT NULL, system BOOLEAN NOT NULL, field_settings CLOB NOT NULL, scope VARCHAR(20) DEFAULT NULL, default_entry_key VARCHAR(64) DEFAULT NULL, default_entry_position INTEGER DEFAULT NULL, copied_at DATETIME DEFAULT NULL, origin_id INTEGER DEFAULT NULL, owner_version_id INTEGER DEFAULT NULL, CONSTRAINT FK_4B7ADABF56A273CC FOREIGN KEY (origin_id) REFERENCES node_type (id) ON UPDATE NO ACTION ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_4B7ADABF19D6BE40 FOREIGN KEY (owner_version_id) REFERENCES type_diplome_version (id) ON UPDATE NO ACTION ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO node_type (id, "key", label, icon, family, kind, position, capabilities, locked_capabilities, validation_rules, ects_target, numbered, number_style, global_numbering, choice_transformable, code_required, element_level, system, field_settings, scope, default_entry_key, default_entry_position, copied_at, origin_id, owner_version_id) SELECT id, "key", label, icon, family, kind, position, capabilities, locked_capabilities, validation_rules, ects_target, numbered, number_style, global_numbering, choice_transformable, code_required, element_level, system, field_settings, scope, default_entry_key, default_entry_position, copied_at, origin_id, owner_version_id FROM __temp__node_type');
        $this->addSql('DROP TABLE __temp__node_type');
        $this->addSql('CREATE INDEX IDX_4B7ADABF19D6BE40 ON node_type (owner_version_id)');
        $this->addSql('CREATE INDEX IDX_4B7ADABF56A273CC ON node_type (origin_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_4B7ADABF8A90ABA9 ON node_type ("key")');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TEMPORARY TABLE __temp__node_type AS SELECT id, "key", label, icon, family, kind, position, capabilities, locked_capabilities, validation_rules, ects_target, numbered, number_style, global_numbering, choice_transformable, code_required, element_level, system, copied_at, field_settings, scope, default_entry_key, default_entry_position, origin_id, owner_version_id FROM node_type');
        $this->addSql('DROP TABLE node_type');
        $this->addSql('CREATE TABLE node_type (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, "key" VARCHAR(64) NOT NULL, label VARCHAR(120) NOT NULL, icon VARCHAR(64) DEFAULT NULL, family VARCHAR(20) NOT NULL, kind VARCHAR(20) NOT NULL, position INTEGER NOT NULL, capabilities CLOB NOT NULL, locked_capabilities CLOB NOT NULL, validation_rules CLOB DEFAULT \'[]\' NOT NULL, ects_target INTEGER DEFAULT NULL, numbered BOOLEAN NOT NULL, number_style VARCHAR(12) NOT NULL, global_numbering BOOLEAN NOT NULL, choice_transformable BOOLEAN NOT NULL, code_required BOOLEAN NOT NULL, element_level BOOLEAN DEFAULT 0 NOT NULL, system BOOLEAN NOT NULL, copied_at DATETIME DEFAULT NULL, field_settings CLOB NOT NULL, scope VARCHAR(20) DEFAULT NULL, default_entry_key VARCHAR(64) DEFAULT NULL, default_entry_position INTEGER DEFAULT NULL, origin_id INTEGER DEFAULT NULL, owner_version_id INTEGER DEFAULT NULL, known_parent_fields CLOB NOT NULL, parent_id INTEGER DEFAULT NULL, CONSTRAINT FK_4B7ADABF56A273CC FOREIGN KEY (origin_id) REFERENCES node_type (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_4B7ADABF19D6BE40 FOREIGN KEY (owner_version_id) REFERENCES type_diplome_version (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_4B7ADABF727ACA70 FOREIGN KEY (parent_id) REFERENCES node_type (id) ON UPDATE NO ACTION ON DELETE NO ACTION NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO node_type (id, "key", label, icon, family, kind, position, capabilities, locked_capabilities, validation_rules, ects_target, numbered, number_style, global_numbering, choice_transformable, code_required, element_level, system, copied_at, field_settings, scope, default_entry_key, default_entry_position, origin_id, owner_version_id) SELECT id, "key", label, icon, family, kind, position, capabilities, locked_capabilities, validation_rules, ects_target, numbered, number_style, global_numbering, choice_transformable, code_required, element_level, system, copied_at, field_settings, scope, default_entry_key, default_entry_position, origin_id, owner_version_id FROM __temp__node_type');
        $this->addSql('DROP TABLE __temp__node_type');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_4B7ADABF8A90ABA9 ON node_type ("key")');
        $this->addSql('CREATE INDEX IDX_4B7ADABF56A273CC ON node_type (origin_id)');
        $this->addSql('CREATE INDEX IDX_4B7ADABF19D6BE40 ON node_type (owner_version_id)');
        $this->addSql('CREATE INDEX IDX_4B7ADABF727ACA70 ON node_type (parent_id)');
    }
}
