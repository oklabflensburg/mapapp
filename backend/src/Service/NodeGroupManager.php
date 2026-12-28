<?php

namespace App\Service;

use App\Api\NodeGroupResponse;
use App\Api\RelatedNodeResponse;
use App\Api\SaveNodeGroupRequest;
use App\Api\SaveNodeGroupResult;
use App\Api\SaveUserNodeRequest;
use App\Entity\Node;
use App\Entity\NodeGroup;
use App\Entity\NodeGroupTag;
use App\Entity\User;
use App\Repository\NodeGroupRepository;
use App\Repository\NodeProviderRepository;
use App\Repository\NodeRepository;
use App\Repository\NodeTypeRepository;
use App\Repository\TagRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Persists observation relations: under the observation-relations model
 * every observation is its own node relation carrying exactly one tag and
 * its own member range (see specs/map-editing/observation-relations/
 * spec.md). A street part's corridor is the area around the member line
 * (see StreetPartArea); a single member makes a point observation.
 */
final class NodeGroupManager
{
    private const NODE_PROVIDER_OSM = 'OSM';
    private const NODE_TYPE_OSM = 'osm';
    private const DEFAULT_USER_EMAIL = 'anonymous@example.com';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly NodeRepository $nodeRepository,
        private readonly NodeTypeRepository $nodeTypeRepository,
        private readonly NodeProviderRepository $nodeProviderRepository,
        private readonly NodeGroupRepository $nodeGroupRepository,
        private readonly TagRepository $tagRepository,
        private readonly UserRepository $userRepository,
        private readonly StreetPartArea $streetPartArea,
        private readonly StreetPartAspects $aspects,
        private readonly WayObservationVocabulary $wayVocabulary,
        private readonly ObservationTranslations $observationTranslations,
    ) {
    }

    public function save(SaveNodeGroupRequest $request): SaveNodeGroupResult
    {
        return $this->entityManager->wrapInTransaction(function () use ($request): SaveNodeGroupResult {
            $group = null;
            if ($request->id !== null) {
                $group = $this->nodeGroupRepository->find($request->id);
                if ($group === null) {
                    throw new UnprocessableEntityHttpException('Node relation does not exist.');
                }
            }

            $created = $group === null;
            if ($created) {
                // An observation relation is the range of the observation it
                // carries: at least one point, even a single one for point
                // observations (no corridor then).
                if ($request->members === []) {
                    throw new UnprocessableEntityHttpException('An observation needs at least one point.');
                }
                // Saving the same observation as another editor's pending
                // one (same key/value over the same ordered range) confirms
                // that observation instead of opening a duplicate relation:
                // the admin queue then shows one pending observation whose
                // count is the number of confirming editors.
                $members = [];
                foreach ($request->memberRequests() as $reference) {
                    $members[] = $this->resolveMember($reference->id, $reference->providerNodeId, $reference->latitude, $reference->longitude);
                }
                if ($request->tags !== []) {
                    $twin = $this->findPendingTwin($members, $request->tags[0]);
                    if ($twin !== null) {
                        $group = $twin;
                        $created = false;
                    }
                }
                if ($group !== null) {
                    // The twin already covers the requested range; an editor
                    // may not touch its other content either.
                    if (!$this->currentUserIsAdmin()) {
                        foreach ($group->getGroupTags() as $entry) {
                            if ($entry->isApproved()) {
                                throw new UnprocessableEntityHttpException('Approved observations are read-only.');
                            }
                        }
                    }
                } else {
                    $group = new NodeGroup();
                    $group->setCreatedByUser($this->defaultUser());
                    $this->entityManager->persist($group);
                    foreach ($members as $node) {
                        $member = $group->addMember($node);
                        if ($member !== null) {
                            $this->entityManager->persist($member);
                        }
                    }
                }
            }

            if ($request->id !== null) {
                if (!$this->currentUserIsAdmin()) {
                    // Approval freezes the observation relation for editors;
                    // admins may still correct it.
                    foreach ($group->getGroupTags() as $entry) {
                        if ($entry->isApproved()) {
                            throw new UnprocessableEntityHttpException('Approved observations are read-only.');
                        }
                    }
                }

                // A null name keeps the current one; an empty string clears it.
                if ($request->name !== null) {
                    $trimmed = trim($request->name);
                    $group->setName($trimmed === '' ? null : $trimmed);
                }

                // The observation's range: supplied members replace the current
                // ones, so an observation can move its extent without touching
                // any other observation. The deletions flush first: the members'
                // unique constraint would otherwise see old and new rows at once.
                if ($request->members !== []) {
                    foreach ($group->getMembers()->toArray() as $member) {
                        $group->getMembers()->removeElement($member);
                        $this->entityManager->remove($member);
                    }
                    if ($group->getMembers()->count() === 0) {
                        $this->entityManager->flush();
                    }
                    foreach ($request->memberRequests() as $reference) {
                        $node = $this->resolveMember($reference->id, $reference->providerNodeId, $reference->latitude, $reference->longitude);
                        $member = $group->addMember($node);
                        if ($member !== null) {
                            $this->entityManager->persist($member);
                        }
                    }
                }
            } elseif ($request->name !== null && trim($request->name) !== '' && $group->getName() === null) {
                // A confirmation may name an unnamed pending relation; an
                // existing name is the original creator's and stays.
                $group->setName(trim($request->name));
            }

            $this->entityManager->flush();

            if ($request->tags !== []) {
                $entry = $request->tags[0];
                $this->wayVocabulary->validateRelation($group, $entry, $this->defaultUser());
                $this->aspects->validate($request->tags, $group, $this->defaultUser(), $this->currentUserIsAdmin());
                $this->assignTag($group, $entry);
                $this->observationTranslations->saveGroup($request, $group, $this->defaultUser());
            } elseif ($request->translations !== []) {
                throw new UnprocessableEntityHttpException('Translations must belong to a submitted observation.');
            }

            $group->touch();
            $this->entityManager->flush();

            return new SaveNodeGroupResult($this->toResponse($group), $created);
        });
    }

    /**
     * Deletes an observation relation; removing an observation removes its
     * relation. Only its creator (or an admin) may delete it, and only
     * while nothing on it is approved.
     */
    public function delete(NodeGroup $group): void
    {
        $this->entityManager->wrapInTransaction(function () use ($group): void {
            $user = $this->currentUser();
            if (($user === null || $group->getCreatedByUser() !== $user) && !$this->currentUserIsAdmin()) {
                throw new UnprocessableEntityHttpException('Only the creator can delete an observation relation.');
            }
            if (!$this->currentUserIsAdmin()) {
                foreach ($group->getGroupTags() as $entry) {
                    if ($entry->isApproved()) {
                        throw new UnprocessableEntityHttpException('Approved observations cannot be deleted.');
                    }
                }
            }
            $this->entityManager->remove($group);
            $this->entityManager->flush();
        });
    }

    /**
     * @return list<NodeGroupResponse>
     */
    public function listNodeGroups(): array
    {
        $user = $this->currentUser();
        $groups = array_filter(
            $this->nodeGroupRepository->findAllOrderedByRecentUpdate(),
            fn (NodeGroup $group): bool => $this->groupIsVisible($group, $user),
        );

        return array_map($this->toResponse(...), array_values($groups));
    }

    /**
     * A relation without a single approved tag is still pending review, so
     * only those who contributed to it see it listed — its creator and every
     * editor whose pending observation it carries — mirroring the node rule.
     * Admins see every relation, so the map also shows the observations
     * awaiting their review.
     */
    private function groupIsVisible(NodeGroup $group, ?User $user): bool
    {
        foreach ($group->getGroupTags() as $groupTag) {
            if ($groupTag->isApproved()) {
                return true;
            }
        }

        if ($user === null) {
            return false;
        }

        if ($this->currentUserIsAdmin() || $group->getCreatedByUser() === $user) {
            return true;
        }

        // A confirming editor holds a pending row on the relation too.
        foreach ($group->getGroupTags() as $groupTag) {
            if ($groupTag->getCreatedByUser() === $user) {
                return true;
            }
        }

        return false;
    }

    private function resolveMember(?int $id, ?string $providerNodeId, ?float $latitude, ?float $longitude): Node
    {
        if ($id !== null) {
            $node = $this->nodeRepository->find($id);
            if ($node === null) {
                throw new UnprocessableEntityHttpException('Relation member node does not exist.');
            }

            return $node;
        }

        $node = $this->nodeRepository->findOneByProvider(self::NODE_PROVIDER_OSM, $providerNodeId);
        if ($node === null) {
            $node = new Node();
            $node->setNodeType($this->nodeTypeRepository->findOrCreate(self::NODE_TYPE_OSM));
            $node->setNodeProvider($this->nodeProviderRepository->findOrCreate(self::NODE_PROVIDER_OSM));
            $node->setProviderNodeId($providerNodeId);
            $node->setLatitude($latitude);
            $node->setLongitude($longitude);
            $node->setCreatedByUser($this->defaultUser());
            $this->entityManager->persist($node);
        }

        return $node;
    }

    /**
     * Sets the relation's one observation tag. An exact echo of published
     * content — or of the user's own row — creates no new pending
     * observation; another editor's pending row with the same content is
     * *confirmed* by adding the user's own row to it (the review queue
     * counts the rows). Anything else replaces the current user's row.
     *
     * @param array{key: string, value: string} $entry
     */
    private function assignTag(NodeGroup $group, array $entry): void
    {
        $user = $this->defaultUser();
        foreach ($group->getGroupTags() as $groupTag) {
            $sameContent = $groupTag->getTag()->getKey() === $entry['key']
                && $groupTag->getTag()->getValue() === $entry['value'];
            if ($sameContent && ($groupTag->isApproved() || $groupTag->getCreatedByUser() === $user)) {
                return; // The relation already publishes exactly this content.
            }
            if ($sameContent || $groupTag->getCreatedByUser() !== $user) {
                continue;
            }
            $group->getGroupTags()->removeElement($groupTag);
            $this->entityManager->remove($groupTag);
        }

        $tag = $this->tagRepository->findOrCreate($entry['key'], $entry['value']);
        $groupTag = $group->addTag($tag, $user);
        if ($groupTag !== null) {
            // Admins approve their own additions, and echoing already
            // approved content on the same range is public, not pending.
            if ($this->currentUserIsAdmin() || $this->approvedEchoOnRange($group, $tag)) {
                $groupTag->setApproved(true);
            }
            $this->entityManager->persist($groupTag);
        }
    }

    /**
     * Finds a pending observation with the same key/value over the same
     * ordered member range: saving that observation again confirms it
     * instead of opening a duplicate relation.
     *
     * @param list<Node> $members the requested range, already resolved
     * @param array{key: string, value: string} $entry
     */
    private function findPendingTwin(array $members, array $entry): ?NodeGroup
    {
        $signature = [];
        foreach ($members as $node) {
            if ($node->getId() === null) {
                // A node that is not saved yet cannot be part of an
                // existing relation's range.
                return null;
            }
            $signature[] = 'id:'.$node->getId();
        }

        foreach ($this->nodeGroupRepository->findAllOrderedByRecentUpdate() as $other) {
            if ($this->rangeSignature($other) !== $signature) {
                continue;
            }
            foreach ($other->getGroupTags() as $groupTag) {
                if (!$groupTag->isApproved()
                    && $groupTag->getTag()->getKey() === $entry['key']
                    && $groupTag->getTag()->getValue() === $entry['value']) {
                    return $other;
                }
            }
        }

        return null;
    }

    /**
     * Whether an approved relation with the same ordered member range
     * already carries exactly this tag: the editor's echo of public content
     * creates no new pending observation.
     */
    private function approvedEchoOnRange(NodeGroup $group, \App\Entity\Tag $tag): bool
    {
        $signature = $this->rangeSignature($group);
        foreach ($this->nodeGroupRepository->findAllOrderedByRecentUpdate() as $other) {
            if ($other === $group || $this->rangeSignature($other) !== $signature) {
                continue;
            }
            foreach ($other->getGroupTags() as $entry) {
                if ($entry->isApproved() && $entry->getTag() === $tag) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A relation's range identity: the ordered member node identities.
     *
     * @return list<string>
     */
    private function rangeSignature(NodeGroup $group): array
    {
        $signature = [];
        foreach ($group->getMembers() as $member) {
            $node = $member->getNode();
            $signature[] = $node->getId() !== null
                ? 'id:'.$node->getId()
                : $node->getNodeProvider()->getName().':'.$node->getProviderNodeId();
        }

        return $signature;
    }

    private function toResponse(NodeGroup $group): NodeGroupResponse
    {
        $tags = [];
        $observations = [];
        $approved = false;
        $seen = [];
        $user = $this->currentUser();
        foreach ($group->getGroupTags() as $groupTag) {
            $approved = $approved || $groupTag->isApproved();
            if (!$this->tagIsVisible($groupTag, $user)) {
                continue;
            }
            $tag = $groupTag->getTag();
            // Several editors can hold the same observation on one relation
            // (its confirmations); it is one observation to display.
            $pair = $tag->getKey()."\0".$tag->getValue();
            if (isset($seen[$pair])) {
                continue;
            }
            $seen[$pair] = true;
            $tags[] = ['key' => $tag->getKey(), 'value' => $tag->getValue()];
            if (!$groupTag->isApproved()) {
                $observations[] = ['key' => $tag->getKey(), 'value' => $tag->getValue()];
            }
        }

        $parents = [];
        foreach ($group->getMembers() as $member) {
            $parent = $member->getNode()->getParent();
            if ($parent !== null) {
                $parents[$parent->getId()] = $this->relatedNodeResponse($parent);
            }
        }

        return new NodeGroupResponse(
            $group->getId() ?? 0,
            $group->getName(),
            $members = array_values(array_map(fn (Node $node): RelatedNodeResponse => $this->relatedNodeResponse($node), $group->getMembers()->map(static fn ($member): Node => $member->getNode())->toArray())),
            $this->streetPartArea->areaGeometry(array_map(
                static fn (RelatedNodeResponse $member): array => ['latitude' => $member->latitude, 'longitude' => $member->longitude],
                $members,
            )),
            $tags,
            $observations,
            $approved,
            $group->getCreatedAt(),
            $group->getUpdatedAt(),
            array_values($parents),
        );
    }

    private function relatedNodeResponse(Node $node): RelatedNodeResponse
    {
        $name = null;
        $tags = [];
        $user = $this->currentUser();
        foreach ($node->getNodeTags() as $nodeTag) {
            if (!$nodeTag->isApproved() && ($user === null || $nodeTag->getCreatedByUser() !== $user)) {
                continue;
            }
            $tag = $nodeTag->getTag();
            $tags[] = ['key' => $tag->getKey(), 'value' => $tag->getValue()];
            if ($tag->getKey() === 'name' && trim($tag->getValue()) !== '' && $name === null) {
                $name = $tag->getValue();
            }
        }

        return new RelatedNodeResponse(
            $node->getId(),
            $node->getNodeProvider()->getName(),
            $node->getProviderNodeId(),
            $name,
            $tags,
            $node->getLatitude(),
            $node->getLongitude(),
        );
    }

    private function defaultUser(): User
    {
        return $this->currentUser() ?? $this->userRepository->findOrCreate('Anonymous', self::DEFAULT_USER_EMAIL);
    }

    private function currentUser(): ?User
    {
        $token = $this->tokenStorage->getToken();
        $user = $token?->getUser();

        return $user instanceof User ? $user : null;
    }

    private function currentUserIsAdmin(): bool
    {
        $user = $this->currentUser();

        return $user !== null && in_array('ROLE_ADMIN', $user->getRoles(), true);
    }

    private function tagIsVisible(NodeGroupTag $groupTag, ?User $user): bool
    {
        if ($groupTag->isApproved()) {
            return true;
        }

        // Pending observations are the creator's alone — except for admins,
        // who review them on the map.
        return $user !== null && ($this->currentUserIsAdmin() || $groupTag->getCreatedByUser() === $user);
    }
}
