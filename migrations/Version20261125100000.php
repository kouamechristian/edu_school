<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Assistant IA : journal des questions posées (utilisateur, établissement, outils
 * appelés, durée, tokens consommés). Nouvelle table uniquement, aucune donnée
 * existante n'est modifiée.
 */
final class Version20261125100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Assistant IA : table assistant_log';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE assistant_log (id INT AUTO_INCREMENT NOT NULL, user_id INT DEFAULT NULL, school_id INT NOT NULL, question LONGTEXT NOT NULL, tools_called JSON NOT NULL, duration_ms INT NOT NULL, input_tokens INT NOT NULL, output_tokens INT NOT NULL, api_usage JSON NOT NULL, success TINYINT(1) NOT NULL, created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', INDEX IDX_D4BEAC38A76ED395 (user_id), INDEX IDX_D4BEAC38C32A47EE (school_id), INDEX idx_assistant_log_created_at (created_at), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql('ALTER TABLE assistant_log ADD CONSTRAINT FK_D4BEAC38A76ED395 FOREIGN KEY (user_id) REFERENCES `user` (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE assistant_log ADD CONSTRAINT FK_D4BEAC38C32A47EE FOREIGN KEY (school_id) REFERENCES school (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE assistant_log DROP FOREIGN KEY FK_D4BEAC38A76ED395');
        $this->addSql('ALTER TABLE assistant_log DROP FOREIGN KEY FK_D4BEAC38C32A47EE');
        $this->addSql('DROP TABLE assistant_log');
    }
}
