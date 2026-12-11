<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Clôturer les copies historiques figées, conserver chaque brouillon modifié.';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->platform instanceof AbstractMySQLPlatform, 'Cette migration cible MySQL/MariaDB.');
        $invalid = $this->connection->fetchOne("SELECT COUNT(*) FROM dictation_attempt
            WHERE state IN ('awaiting_courses', 'reviewing', 'resuming')
              AND (closed_at IS NULL OR COALESCE(corrected_copy, initial_copy) IS NULL
                   OR COALESCE(corrected_result, initial_result) IS NULL)");
        $this->abortIf((int) $invalid > 0, 'Une copie historique est incomplète. Examiner l’inventaire avant conversion.');
        $this->addSql(<<<'SQL'
            UPDATE dictation_attempt
               SET state = 'completed', finalized_at = COALESCE(finalized_at, resumed_at, closed_at),
                   revision = revision + 1, receipts = JSON_REMOVE(receipts, '$.save')
             WHERE closed_at IS NOT NULL AND COALESCE(corrected_result, initial_result) IS NOT NULL
               AND (state IN ('awaiting_courses', 'reviewing')
                    OR (state = 'resuming' AND BINARY draft = BINARY COALESCE(corrected_copy, initial_copy)))
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Restaurer la sauvegarde contrôlée avant réouverture des écritures.');
    }
}
