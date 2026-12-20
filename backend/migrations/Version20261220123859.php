<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Adds the per-user selected value for an aspect preference (e.g. ">100"
 * for aspect.sidewalk-wide) to the stored tag priorities; null for tags
 * without selectable values.
 */
final class Version20261220123859 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds the nullable value column to user_tag_priorities for per-user aspect preference value selection.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user_tag_priorities ADD value VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user_tag_priorities DROP value');
    }
}
