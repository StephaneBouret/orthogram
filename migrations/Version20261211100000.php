<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Numéroter les essais et garantir une seule copie active par apprenant et dictée.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->platform instanceof AbstractMySQLPlatform, 'Cette migration cible MySQL/MariaDB.');
        $this->addSql('ALTER TABLE dictation_attempt ADD number INT NOT NULL DEFAULT 1, ADD active_slot INT DEFAULT NULL');
        $this->addSql("UPDATE dictation_attempt SET active_slot = 1 WHERE state <> 'completed'");
        $this->addSql("ALTER TABLE dictation_attempt ALTER number DROP DEFAULT, DROP INDEX UNIQ_DICTATION_ATTEMPT,
            ADD UNIQUE INDEX UNIQ_DICTATION_TRY (user_id, dictation_id, number),
            ADD UNIQUE INDEX UNIQ_DICTATION_ACTIVE (user_id, dictation_id, active_slot),
            ADD CONSTRAINT CHK_DICTATION_ACTIVE CHECK ((state = 'completed' AND active_slot IS NULL)
                OR (state <> 'completed' AND active_slot IS NOT NULL AND active_slot = 1))");
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Conserver tous les essais. Voir la procédure de retour arrière.');
    }
}
