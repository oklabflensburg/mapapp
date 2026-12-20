<?php

namespace App\Api;

use App\Service\TagPriorityManager;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Tag priorities from the profile page, as tag => level and tag => selected
 * value maps covering the tags an admin exposed as route preference
 * settings. Values only apply to aspect preferences offering selectable
 * values; unknown ones are ignored (see TagPriorityManager::save()).
 */
final class SaveTagPrioritiesRequest
{
    public function __construct(
        /**
         * @var array<string, string>
         */
        #[Assert\All([
            new Assert\Choice(callback: [TagPriorityManager::class, 'levels']),
        ])]
        public readonly array $priorities = [],

        /**
         * @var array<string, string>
         */
        #[Assert\All([
            new Assert\Type('string'),
            new Assert\Length(max: 255),
        ])]
        public readonly array $values = [],
    ) {
    }
}
