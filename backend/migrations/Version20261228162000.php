<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Removes emptied observation relations: supersession and decline used to
 * leave their relation behind after removing its only tag, and a nameless
 * relation without tags carries no content — yet it was still listed for its
 * creator and admins and rendered as a pending (orange) line on the map,
 * covering approved observations on the same range. Moderation now removes
 * such relations together with their observation (see TagApprovalListener and
 * TagCrudController); this migration deletes the leftovers.
 */
final class Version20261228162000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Deletes nameless node relations without tags left behind by supersession or decline.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DELETE FROM node_groups g WHERE g.name IS NULL AND NOT EXISTS (SELECT 1 FROM node_group_tags gt WHERE gt.group_id = g.id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('SELECT \' emptied relation cleanup is not reversible \'');
    }
}
