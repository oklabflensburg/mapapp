<?php

namespace App\Doctrine;

use App\Entity\NodeGroup;
use App\Entity\NodeGroupTag;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mercure\Exception\ExceptionInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * Publishes a Mercure update whenever an observation relation gains an
 * approved tag — through admin approval in the review queue or an admin's
 * own save — so connected frontends can refresh their map immediately
 * instead of waiting for the next manual reload (see NodeApprovalUpdate-
 * Listener for the node equivalent).
 *
 * The event carries just the relation's identity, never its payload: tag
 * visibility depends on the requesting user, which a broadcast cannot know.
 * Subscribers refetch /api/node-groups, where visibility is applied per
 * user. Supersession empties other relations in the same flush; the refetch
 * picks those removals up too.
 */
#[AsDoctrineListener(event: Events::onFlush, priority: -1)]
#[AsDoctrineListener(event: Events::postFlush)]
final class NodeGroupApprovalUpdateListener
{
    public const string TOPIC = 'https://accessapp/node-groups';

    /** @var list<NodeGroup> */
    private array $newlyApprovedGroups = [];

    public function __construct(
        private readonly HubInterface $hub,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        // onFlush runs once per commit; dropped state from a failed flush must
        // not leak into the next one.
        $this->newlyApprovedGroups = [];

        $unitOfWork = $args->getObjectManager()->getUnitOfWork();

        foreach ($unitOfWork->getScheduledEntityInsertions() as $entity) {
            // Admins self-approve their own saves: an approved insertion is an
            // approval too, not just a false→true update.
            if ($entity instanceof NodeGroupTag && $entity->isApproved()) {
                $this->newlyApprovedGroups[] = $entity->getGroup();
            }
        }
        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            if (!$entity instanceof NodeGroupTag) {
                continue;
            }
            [$wasApproved, $isApproved] = $unitOfWork->getEntityChangeSet($entity)['approved'] ?? [false, false];
            if ($isApproved && !$wasApproved) {
                $this->newlyApprovedGroups[] = $entity->getGroup();
            }
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $groups = $this->newlyApprovedGroups;
        $this->newlyApprovedGroups = [];

        $published = [];
        foreach ($groups as $group) {
            $id = $group->getId();
            if ($id === null || isset($published[$id])) {
                continue;
            }
            // Approving a value on a relation approves every editor's
            // observation of it there; one update per relation is enough.
            $published[$id] = true;

            try {
                $this->hub->publish(new Update(
                    self::TOPIC,
                    json_encode(['id' => $id], JSON_THROW_ON_ERROR),
                ));
            } catch (ExceptionInterface|\JsonException $exception) {
                // A hub outage must not surface as an approval failure: the
                // change is committed and frontends still work via reload.
                $this->logger->warning('Failed to publish node group approval update.', [
                    'group' => $id,
                    'exception' => $exception,
                ]);
            }
        }
    }
}
