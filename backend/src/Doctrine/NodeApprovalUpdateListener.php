<?php

namespace App\Doctrine;

use App\Entity\Node;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mercure\Exception\ExceptionInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * Publishes a Mercure update whenever a node transitions to approved, so
 * connected frontends can refresh their map immediately instead of waiting
 * for the next manual reload. Node approval is derived from tag approval in
 * TagApprovalListener, so this listener runs after it (lower priority) and
 * only publishes after the transaction actually committed (postFlush).
 *
 * The event carries just the node identity, never the node payload: tag
 * visibility depends on the requesting user, which a broadcast cannot know.
 * Subscribers refetch /api/nodes, where visibility is applied per user.
 */
#[AsDoctrineListener(event: Events::onFlush, priority: -1)]
#[AsDoctrineListener(event: Events::postFlush)]
final class NodeApprovalUpdateListener
{
    public const string TOPIC = 'https://accessapp/nodes';

    /** @var list<Node> */
    private array $newlyApprovedNodes = [];

    public function __construct(
        private readonly HubInterface $hub,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        // onFlush runs once per commit; dropped state from a failed flush must
        // not leak into the next one.
        $this->newlyApprovedNodes = [];

        $unitOfWork = $args->getObjectManager()->getUnitOfWork();

        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            if (!$entity instanceof Node) {
                continue;
            }
            [$wasApproved, $isApproved] = $unitOfWork->getEntityChangeSet($entity)['approved'] ?? [false, false];
            if ($isApproved && !$wasApproved) {
                $this->newlyApprovedNodes[] = $entity;
            }
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $nodes = $this->newlyApprovedNodes;
        $this->newlyApprovedNodes = [];

        foreach ($nodes as $node) {
            $id = $node->getId();
            if ($id === null) {
                continue;
            }

            try {
                $this->hub->publish(new Update(
                    self::TOPIC,
                    json_encode([
                        'id' => $id,
                        'provider' => $node->getNodeProvider()->getName(),
                        'providerNodeId' => $node->getProviderNodeId(),
                    ], JSON_THROW_ON_ERROR),
                ));
            } catch (ExceptionInterface|\JsonException $exception) {
                // A hub outage must not surface as an approval failure: the
                // change is committed and frontends still work via reload.
                $this->logger->warning('Failed to publish node approval update.', [
                    'node' => $id,
                    'exception' => $exception,
                ]);
            }
        }
    }
}
