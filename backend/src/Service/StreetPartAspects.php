<?php

namespace App\Service;

use App\Entity\NodeGroup;
use App\Entity\NodeGroupTag;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Cross-sections are a view of ordinary, moderated relation tags. Under the
 * observation-relations model every observation is its own single-tag
 * relation (see specs/map-editing/observation-relations/spec.md), so a
 * structured key identifies one aspect of one element side: the former
 * index segment is gone.
 */
final class StreetPartAspects
{
    /**
     * Element side tokens across the cross-section, in canonical order
     * (relative to the relation's direction of travel, like OSM's
     * `:left`/`:right` suffixes; `center` is the carriageway).
     */
    public const SIDES = ['left', 'right', 'center'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly StreetPartArea $area,
        private readonly AspectCatalog $definitions,
    ) {
    }

    public function catalog(): array
    {
        return $this->definitions->read()['types'];
    }

    /**
     * The aspect segment may itself be a dotted path (`kerb.height`):
     * an aspect of an aspect, like a kerb's height on a sidewalk
     * (sidewalk.left.kerb.height).
     *
     * @return array{type: string, side: string, aspect: string}|null
     */
    public static function parse(string $key): ?array
    {
        if (!preg_match('/\A([^.\s]+)\.(left|right|center)\.((?:[^.\s]+\.)+[^.\s]+|[^.\s]+)\z/u', $key, $match) || mb_strlen($key) > 255) {
            return null;
        }

        return ['type' => $match[1], 'side' => $match[2], 'aspect' => $match[3]];
    }

    /**
     * Parses a whole-way key `<type>.<aspect>`: an aspect of the way itself,
     * which always affects all of it, so its key carries no element-side
     * segment. Which types are whole-way is a catalog decision (`sides:
     * false`), so classifying a key is the caller's job (see isStructured()
     * and routingAreas()).
     *
     * @return array{type: string, aspect: string}|null
     */
    public static function parseWholeWay(string $key): ?array
    {
if (!preg_match('/\A([^.\s]+)\.((?:[^.\s]+\.)+[^.\s]+|[^.\s]+)\z/u', $key, $match) || mb_strlen($key) > 255) {
            return null;
        }

        return ['type' => $match[1], 'aspect' => $match[2]];
    }

    /**
     * The catalog types that describe the way itself (no element sides).
     *
     * @return list<string>
     */
    private function wholeWayTypes(): array
    {
        $names = [];
        foreach ($this->catalog() as $type) {
            if (($type['sides'] ?? true) === false) {
                $names[] = $type['name'];
            }
        }

        return $names;
    }

    /**
     * Whether a key declares an aspect observation: a sided structured key,
     * a whole-way type's side-less key, or a reserved shape near the
     * grammar that must stay a validation error instead of silently
     * becoming an ordinary tag (see isStructuredKey()).
     */
    private function isStructured(string $key): bool
    {
        if (self::isStructuredKey($key)) {
            return true;
        }
        $wholeWay = self::parseWholeWay($key);

        return $wholeWay !== null && \in_array($wholeWay['type'], $this->wholeWayTypes(), true);
    }

    /**
     * Whether a key declares a cross-section position: it parses as a
     * structured key, or it carries a side token as the second dot segment
     * of a three-or-more-segment key (including the former indexed
     * `<type>.<side>.<index>.<aspect>` shape), so a typo near the
     * grammar (an extra segment, a stray side token) stays a validation
     * error instead of silently becoming an ordinary tag. Keys that parse
     * are the valid structured keys; reserved ones that do not are
     * malformed and rejected on save.
     */
    public static function isStructuredKey(string $key): bool
    {
        if (self::parse($key) !== null) {
            return true;
        }
        $segments = explode('.', $key);

        return \count($segments) >= 3 && \in_array($segments[1], self::SIDES, true);
    }

    /**
     * Validates the single tag a relation save carries against the catalog.
     * An exact echo of the relation's own observation (key and value) skips
     * validation; anything else must be a known type/aspect with an allowed
     * value.
     *
     * @param list<array{key: string, value: string}> $tags
     */
    public function validate(array $tags, NodeGroup $group, User $user, bool $admin): void
    {
        $tag = $tags[0] ?? null;
        if ($tag === null || !$this->isStructured($tag['key'])) {
            return;
        }
        $echo = false;
        foreach ($group->getGroupTags() as $entry) {
            if ($entry->getCreatedByUser() === $user && $entry->getTag()->getKey() === $tag['key'] && $entry->getTag()->getValue() === $tag['value']) {
                $echo = true;
            }
        }
        if ($echo) {
            return;
        }
        $sided = self::parse($tag['key']);
        $wholeWay = $sided === null ? self::parseWholeWay($tag['key']) : null;
        if ($sided === null && $wholeWay === null) {
            throw new UnprocessableEntityHttpException('Malformed structured tag key.');
        }
        $definitions = [];
        $wholeWayNames = [];
        foreach ($this->catalog() as $type) {
            foreach ($type['attributes'] as $attribute) {
                $definitions[$type['name']][$attribute['key']] = $attribute['values'];
            }
            if (($type['sides'] ?? true) === false) {
                $wholeWayNames[$type['name']] = true;
            }
        }
        $type = $sided !== null ? $sided['type'] : $wholeWay['type'];
        // A whole-way type observes the way itself: its key carries no
        // element side, and a sided type's key always does.
        if (isset($wholeWayNames[$type]) !== ($wholeWay !== null)) {
            throw new UnprocessableEntityHttpException('Malformed structured tag key.');
        }
        $aspect = $sided !== null ? $sided['aspect'] : $wholeWay['aspect'];
        if (!isset($definitions[$type][$aspect])
            || !\in_array($tag['value'], $definitions[$type][$aspect], true)) {
            throw new UnprocessableEntityHttpException('Unknown cross-section type, aspect or value.');
        }
    }

    public function preferences(): array
    {
        return array_column($this->definitions->read()['preferences'], 'label', 'key');
    }

    /**
     * The selectable values per aspect preference, as preference key => list
     * of {value, label} entries, in the order the catalog lists them (the
     * order the value-selection semantics rely on, see routingAreas()).
     * Labels come from the attribute's value labels, overwritten per token by
     * the preference's own labels; a token without one labels itself.
     *
     * @return array<string, list<array{value: string, label: string}>>
     */
    public function preferenceValueOptions(): array
    {
        $options = [];
        foreach ($this->definitions->read()['preferences'] as $preference) {
            $attribute = null;
            foreach ($this->catalog() as $type) {
                if ($type['name'] !== $preference['type']) {
                    continue;
                }
                foreach ($type['attributes'] as $candidate) {
                    if ($candidate['key'] === $preference['aspect']) {
                        $attribute = $candidate;
                    }
                }
            }
            if ($attribute === null) {
                continue;
            }
            // Numeric value tokens ("2") become PHP integer array keys, which
            // array_merge renumbers instead of overwriting: merge by key so
            // the preference labels replace the attribute's for the same token.
            $labels = [];
            foreach ([$attribute['labels'] ?? [], $preference['labels'] ?? []] as $source) {
                foreach ($source as $value => $label) {
                    $labels[(string) $value] = $label;
                }
            }
            $entries = [];
            foreach ($preference['values'] as $value) {
                $entries[] = ['value' => $value, 'label' => $labels[$value] ?? $value];
            }
            $options[$preference['key']] = $entries;
        }

        return $options;
    }

    /**
     * The values a preference predicate effectively matches: without a user
     * selection every configured value. With one, a range attribute matches
     * every token the selection guarantees: a "<150" threshold (narrower
     * than 1.5 m) covers itself and every token before it, a ">150"
     * threshold (wider than 1.5 m) itself and every token after it; an enum
     * attribute matches only the chosen value. A selection outside the
     * preference's values is ignored.
     *
     * @param array{key: string, label: string, type: string, aspect: string, values: list<string>, match: string} $preference
     *
     * @return list<string>
     */
    private static function effectiveValues(array $preference, ?string $kind, ?string $selected): array
    {
        $values = $preference['values'];
        if ($selected === null || !\in_array($selected, $values, true)) {
            return $values;
        }
        $index = array_search($selected, $values, true);

        if ($kind === 'range') {
            return str_starts_with($selected, '<')
                ? \array_slice($values, 0, $index + 1)
                : \array_slice($values, $index);
        }

        return [$selected];
    }

    /**
     * @param list<string> $keys
     *        preference keys to build areas for
     * @param array<string, string> $selectedValues
     *        preference key => the value the user selected for it, as stored
     *        by TagPriorityManager::getValues(); a preference without a
     *        selection uses all its configured values
     */
    public function routingAreas(array $keys, array $selectedValues = []): array
    {
        $preferences = array_filter($this->definitions->read()['preferences'], static fn ($p) => in_array($p['key'], $keys, true));
        if (!$preferences) {
            return [];
        }
        $kinds = [];
        $wholeWayTypes = $this->wholeWayTypes();
        foreach ($this->catalog() as $type) {
            foreach ($type['attributes'] as $attribute) {
                $kinds[$type['name']][$attribute['key']] = $attribute['kind'];
            }
        }

        // Approved structured tags per observation relation: each relation
        // carries exactly one tag, so its corridor describes exactly one
        // observed aspect value of one element side over exactly the
        // observation's range. The side token identifies the element: the
        // same side on another relation is the same element (a competing
        // observation), a different side is another element of the section.
        // A whole-way type's tag has no side; every observation of the type
        // is the way itself, one element without alternatives (its side
        // bucket is a fixed token, never one of the element sides).
        $areas = [];
        $groups = [];
        $typesByGroup = [];
        $sidesByGroup = [];
        $valuesByGroup = [];
        foreach ($this->em->getRepository(NodeGroupTag::class)->findBy(['approved' => true]) as $entry) {
            $key = $entry->getTag()->getKey();
            $parsed = self::parse($key);
            if ($parsed === null) {
                $wholeWay = self::parseWholeWay($key);
                if ($wholeWay === null || !\in_array($wholeWay['type'], $wholeWayTypes, true)) {
                    continue;
                }
                $parsed = ['type' => $wholeWay['type'], 'side' => null, 'aspect' => $wholeWay['aspect']];
            } elseif (\in_array($parsed['type'], $wholeWayTypes, true)) {
                continue; // A whole-way type's keys carry no element side.
            }
            $group = $entry->getGroup();
            $id = $group->getId();
            $groups[$id] = $group;
            // A whole-way observation's side bucket: the way itself, the
            // same element for every observation of the type, so another
            // observation is always a competing one, never an alternative.
            $side = $parsed['side'] ?? 'way';
            $typesByGroup[$id][$parsed['type']] = true;
            $sidesByGroup[$id][$parsed['type']][$side] = true;
            $valuesByGroup[$id][$parsed['type']][$parsed['aspect']][$entry->getTag()->getValue()][$side] = true;
        }

        // Exempt preferences produce no avoid corridor of their own: each one
        // the user rated becomes an exemption condition for the preferences
        // of the same type. A condition is satisfied along the ranges of the
        // approved observations carrying one of its effective values; the
        // conditions intersect (the exemption holds only where every
        // condition's observations reach), and a condition without any
        // adequate observation exempts nothing — unknown values are not
        // alternatives, here too.
        $exemptionsByType = [];
        foreach ($preferences as $preference) {
            if (empty($preference['exempt'])) {
                continue;
            }
            $type = $preference['type'];
            if (($exemptionsByType[$type] ?? null) === false) {
                continue; // Another condition of the type is unsatisfiable.
            }
            $values = self::effectiveValues($preference, $kinds[$type][$preference['aspect']] ?? null, $selectedValues[$preference['key']] ?? null);
            $lines = [];
            foreach ($groups as $id => $group) {
                foreach ($valuesByGroup[$id][$type][$preference['aspect']] ?? [] as $value => $sides) {
                    if (\in_array($value, $values, true)) {
                        $lines[] = $this->memberPoints($group);
                        continue 2;
                    }
                }
            }
            $lines === []
                ? $exemptionsByType[$type] = false
                : $exemptionsByType[$type][] = $lines;
        }

        foreach ($preferences as $preference) {
            if (!empty($preference['exempt'])) {
                continue; // Conditions clip corridors; they add none.
            }
            $values = self::effectiveValues($preference, $kinds[$preference['type']][$preference['aspect']] ?? null, $selectedValues[$preference['key']] ?? null);
            foreach ($groups as $id => $group) {
                if (!isset($typesByGroup[$id][$preference['type']])) {
                    // A part without any element of the type is unaffected:
                    // the preference rates the quality of available elements,
                    // not their absence.
                    continue;
                }
                $observed = $valuesByGroup[$id][$preference['type']][$preference['aspect']] ?? [];
                $matches = $preference['match'] === 'any_element'
                    ? array_intersect(array_keys($observed), $values) !== []
                    : array_diff(array_keys($observed), $values) === [];
                if (!$matches) {
                    continue;
                }
                // A no_alternative match only holds along the stretches of
                // the section that offer no other element with an explicitly
                // observed value outside the preference's values: such an
                // observation on another relation clips the matched corridor,
                // and covers it entirely when both observations picked the
                // same range. Unobserved aspects never clip (unknown values
                // are not alternatives).
                $exclusionGroups = [];
                if ($preference['match'] === 'no_alternative') {
                    $alternatives = $this->alternativeLines($id, $preference, $values, $groups, $sidesByGroup, $valuesByGroup);
                    if ($alternatives !== []) {
                        $exclusionGroups[] = $alternatives;
                    }
                }
                // The same type's rated exemption conditions clip the
                // corridor along the stretches their adequate observations
                // all reach: e.g. stairs are not avoided where an adequately
                // wide and flat ramp is observed. A type with an
                // unsatisfiable condition (false) keeps its corridors.
                $conditions = $exemptionsByType[$preference['type']] ?? [];
                foreach (\is_array($conditions) ? $conditions : [] as $lines) {
                    $exclusionGroups[] = $lines;
                }
                $geometry = $this->area->areaGeometry($this->memberPoints($group), $exclusionGroups);
                if ($geometry) {
                    $areas[$preference['key']][$id] = ['id' => $id, 'area' => $geometry];
                }
            }
        }

        return array_map(array_values(...), $areas);
    }

    /**
     * The member lines of the relations observing an alternative to the
     * given values: the same type with an approved value for the
     * aspect outside the values, on a side the matched relation does not
     * carry any element of the type on itself (another element of the
     * section). An observation of a side the matched relation also observes
     * is the same element, i.e. a competing observation, never an
     * alternative.
     *
     * @param list<string> $values the effective values of the preference
     *
     * @param array<int, NodeGroup> $groups
     * @param array<int, array<string, array<string, bool>>> $sidesByGroup
     *        group id => type => side => true
     * @param array<int, array<string, array<string, array<string, array<string, bool>>>>>> $valuesByGroup
     *        group id => type => aspect => value => side => true
     *
     * @return list<list<array{latitude: float, longitude: float}>>
     */
    private function alternativeLines(int $matchingId, array $preference, array $values, array $groups, array $sidesByGroup, array $valuesByGroup): array
    {
        $ownSides = $sidesByGroup[$matchingId][$preference['type']] ?? [];

        $lines = [];
        foreach ($groups as $id => $group) {
            foreach ($valuesByGroup[$id][$preference['type']][$preference['aspect']] ?? [] as $value => $sides) {
                if (!\in_array($value, $values, true) && array_diff_key($sides, $ownSides) !== []) {
                    $lines[] = $this->memberPoints($group);
                    continue 2;
                }
            }
        }

        return $lines;
    }

    /**
     * @return list<array{latitude: float, longitude: float}>
     */
    private function memberPoints(NodeGroup $group): array
    {
        return array_map(static fn ($member) => ['latitude' => $member->getNode()->getLatitude(), 'longitude' => $member->getNode()->getLongitude()], $group->getMembers()->toArray());
    }
}
