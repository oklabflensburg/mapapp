<?php

namespace App\Controller;

use App\Api\SaveTagPrioritiesRequest;
use App\Entity\User;
use App\Service\TagPriorityManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Per-user tag priorities set on the profile page.
 */
final class TagPriorityController extends AbstractController
{
    public function __construct(
        private readonly TagPriorityManager $tagPriorityManager,
    ) {
    }

    #[Route('/api/route-preference-tags', name: 'app_route_preference_tags', methods: ['GET'])]
    public function tags(\App\Service\StreetPartAspects $aspects): JsonResponse
    {
        // The tags an admin exposed as route preference settings; public so
        // the settings page can render the choices for anonymous visitors
        // too (their priorities stay in localStorage). Aspect preferences
        // carry their selectable values, with labels.
        return $this->json([
            'tags' => $this->tagPriorityManager->tags(),
            'labels' => $aspects->preferences(),
            'valueOptions' => $aspects->preferenceValueOptions(),
        ]);
    }

    #[Route('/api/tag-priorities', name: 'app_tag_priorities_show', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED')]
    public function show(): JsonResponse
    {
        $user = $this->getUser();
        \assert($user instanceof User);

        return $this->json([
            'priorities' => $this->tagPriorityManager->getPriorities($user),
            'values' => $this->tagPriorityManager->getValues($user),
        ]);
    }

    #[Route('/api/tag-priorities', name: 'app_tag_priorities_save', methods: ['PUT'])]
    #[IsGranted('IS_AUTHENTICATED')]
    public function save(#[MapRequestPayload] SaveTagPrioritiesRequest $request): JsonResponse
    {
        $user = $this->getUser();
        \assert($user instanceof User);

        return $this->json([
            'priorities' => $this->tagPriorityManager->save($user, $request),
            'values' => $this->tagPriorityManager->getValues($user),
        ]);
    }
}
