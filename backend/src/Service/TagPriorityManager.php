<?php

namespace App\Service;

use App\Api\SaveTagPrioritiesRequest;
use App\Entity\User;
use App\Entity\UserTagPriority;
use App\Repository\RoutePreferenceTagRepository;
use App\Repository\UserTagPriorityRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Stores per-user routing priorities for tags on behalf of the profile page.
 * The tags users can prioritize are the ones an admin exposes through the
 * "User settings" admin section (RoutePreferenceTag).
 */
final class TagPriorityManager
{
    public const DEFAULT_LEVEL = 'neutral';

    /**
     * @return list<string>
     */
    public static function levels(): array
    {
        return ['neutral', 'avoid', 'try_to_avoid', 'prefer', 'strongly_prefer'];
    }

    /**
     * The tags whose level produces routing rules, i.e. whose tagged nodes
     * the router must know about. Every non-neutral level counts: avoid
     * levels penalize the tagged nodes' areas, prefer levels penalize
     * everything outside them.
     *
     * @param array<string, string> $tagPriorities
     *
     * @return list<string>
     */
    public static function tagsRelevantForRouting(array $tagPriorities): array
    {
        return array_keys(array_filter(
            $tagPriorities,
            static fn (string $level): bool => $level !== self::DEFAULT_LEVEL,
        ));
    }

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserTagPriorityRepository $userTagPriorityRepository,
        private readonly RoutePreferenceTagRepository $routePreferenceTagRepository,
        private readonly StreetPartAspects $aspects,
    ) {
    }

    /**
     * The tag keys an admin exposed as route preference settings.
     *
     * @return list<string>
     */
    public function tags(): array
    {
        return array_values(array_unique([...$this->routePreferenceTagRepository->findAllTagKeys(), ...array_keys($this->aspects->preferences())]));
    }

    /**
     * The OSM road class per exposed tag, for the tags the admin mapped to
     * one; tags without a mapping have no entry. Routing adds a road_class
     * rule for every mapped tag the user does not keep neutral.
     *
     * @return array<string, string>
     */
    public function osmRoadClassesByTag(): array
    {
        return $this->routePreferenceTagRepository->findOsmRoadClassesByTag();
    }

    /**
     * Returns the user's priorities as a full tag => level map, with the
     * neutral default for tags without a stored preference. Stored
     * preferences for tags that are no longer exposed are ignored (but
     * kept, so they revive if the tag is exposed again).
     *
     * @return array<string, string>
     */
    public function getPriorities(User $user): array
    {
        $priorities = array_fill_keys($this->tags(), self::DEFAULT_LEVEL);
        foreach ($this->userTagPriorityRepository->findAllForUser($user) as $userTagPriority) {
            if (\array_key_exists($userTagPriority->getTag(), $priorities)) {
                $priorities[$userTagPriority->getTag()] = $userTagPriority->getPriority();
            }
        }

        return $priorities;
    }

    /**
     * The value the user selected for each exposed aspect preference, as a
     * preference key => value map; preferences without a selection have no
     * entry and match all their configured values (see
     * StreetPartAspects::routingAreas()).
     *
     * @return array<string, string>
     */
    public function getValues(User $user): array
    {
        $values = [];
        $tags = $this->tags();
        foreach ($this->userTagPriorityRepository->findAllForUser($user) as $userTagPriority) {
            $value = $userTagPriority->getValue();
            if ($value !== null && \in_array($userTagPriority->getTag(), $tags, true)) {
                $values[$userTagPriority->getTag()] = $value;
            }
        }

        return $values;
    }

    /**
     * Upserts (or, for the neutral default without a selected value,
     * removes) the stored priorities and returns the resulting full map,
     * like getPriorities(). Only the exposed tags are considered; priorities
     * for other tags in the request are ignored. A selected value is stored
     * only when the tag is an aspect preference offering it as an option,
     * and survives a neutral level so switching back keeps the choice.
     *
     * @return array<string, string>
     */
    public function save(User $user, SaveTagPrioritiesRequest $request): array
    {
        $tags = $this->tags();
        $options = $this->aspects->preferenceValueOptions();

        $this->entityManager->wrapInTransaction(function () use ($user, $request, $tags, $options): void {
            foreach ($tags as $tag) {
                $level = $request->priorities[$tag] ?? self::DEFAULT_LEVEL;
                $value = $request->values[$tag] ?? null;
                $value = \is_string($value) && \in_array($value, array_column($options[$tag] ?? [], 'value'), true)
                    ? $value
                    : null;
                $userTagPriority = $this->userTagPriorityRepository->findOneForUser($user, $tag);

                if ($level === self::DEFAULT_LEVEL && $value === null) {
                    if ($userTagPriority !== null) {
                        $this->entityManager->remove($userTagPriority);
                    }

                    continue;
                }

                if ($userTagPriority === null) {
                    $this->entityManager->persist(new UserTagPriority($user, $tag, $level, $value));
                } else {
                    $userTagPriority->setPriority($level);
                    $userTagPriority->setValue($value);
                }
            }
        });

        return $this->getPriorities($user);
    }
}
