<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Créer les exercices d’entraînement à trous et leurs références au programme.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->platform instanceof AbstractMySQLPlatform, 'Cette migration cible MySQL/MariaDB.');
        $this->addSql(<<<'SQL'
            CREATE TABLE training_exercise (
                id INT AUTO_INCREMENT NOT NULL,
                title VARCHAR(255) NOT NULL,
                instruction LONGTEXT NOT NULL,
                position INT DEFAULT 0 NOT NULL,
                published TINYINT DEFAULT 0 NOT NULL,
                content JSON NOT NULL,
                section_id INT NOT NULL,
                revision_course_id INT DEFAULT NULL,
                INDEX IDX_49BFC68BD823E37A (section_id),
                INDEX IDX_49BFC68B24510BE3 (revision_course_id),
                PRIMARY KEY (id),
                CONSTRAINT FK_49BFC68BD823E37A FOREIGN KEY (section_id) REFERENCES sections (id),
                CONSTRAINT FK_49BFC68B24510BE3 FOREIGN KEY (revision_course_id) REFERENCES courses (id) ON DELETE SET NULL
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->platform instanceof AbstractMySQLPlatform, 'Cette migration cible MySQL/MariaDB.');
        $this->addSql('DROP TABLE training_exercise');
    }
}
