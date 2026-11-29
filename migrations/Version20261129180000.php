<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mémoriser les scores des exercices à trous de l’espace Entraînement.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->platform instanceof AbstractMySQLPlatform, 'Cette migration cible MySQL/MariaDB.');
        $this->addSql(<<<'SQL'
            CREATE TABLE training_exercise_attempt (
                id VARCHAR(32) NOT NULL,
                user_id INT NOT NULL,
                exercise_id INT NOT NULL,
                submitted_at DATETIME NOT NULL,
                score INT NOT NULL,
                total INT NOT NULL,
                PRIMARY KEY (id),
                INDEX IDX_73474BBEA76ED395 (user_id),
                INDEX IDX_73474BBEE934951A (exercise_id),
                CONSTRAINT FK_73474BBEA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE,
                CONSTRAINT FK_73474BBEE934951A FOREIGN KEY (exercise_id) REFERENCES training_exercise (id) ON DELETE CASCADE
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->platform instanceof AbstractMySQLPlatform, 'Cette migration cible MySQL/MariaDB.');
        $this->addSql('DROP TABLE training_exercise_attempt');
    }
}
