<?php

namespace App\Doctrine;

use App\Entity\Node;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Keeps the in-memory parent/child relation in sync when a parent node is
 * deleted. The database already nulls children via ON DELETE SET NULL on
 * nodes.parent_id, but Doctrine leaves managed children pointing at the
 * deleted entity, which it later reports as a detached "new" entity.
 *
 * This bites EasyAdmin's batch delete: it loads the whole selection into one
 * unit of work, then removes and flushes entities one by one. After the
 * parent's flush, a still-managed sibling references the deleted parent, and
 * the next flush fails with "A new entity was found through the relationship
 * 'App\Entity\Node#parent'". Detaching the children up front (and writing
 * the same SET NULL the database would apply) keeps every following flush
 * consistent.
 */
#[AsDoctrineListener(event: Events::onFlush)]
final class NodeParentDetachListener
{
    public function onFlush(OnFlushEventArgs $args): void
    {
        $entityManager = $args->getObjectManager();
        $unitOfWork = $entityManager->getUnitOfWork();

        foreach ($unitOfWork->getScheduledEntityDeletions() as $entity) {
            if (!$entity instanceof Node) {
                continue;
            }
            foreach ($entity->getChildren() as $child) {
                if ($unitOfWork->isScheduledForDelete($child)) {
                    continue;
                }
                $child->detachParent();
                $unitOfWork->recomputeSingleEntityChangeSet(
                    $entityManager->getClassMetadata(Node::class),
                    $child
                );
            }
        }
    }
}
