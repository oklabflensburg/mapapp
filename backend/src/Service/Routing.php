<?php

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Finds walking routes through the GraphHopper routing service.
 */
final class Routing
{
    // The only routing profile configured in backend/routing/graphhopper.yml.
    // Its custom model keeps stairs passable; per-request custom models add
    // the user's tag priorities on top (see customModelFor()).
    public const PROFILE = 'foot';

    // Radius of the custom area drawn around a tagged node. GraphHopper only
    // matches ways whose edge geometry intersects the area, so a tagged node
    // must sit on (or within this distance of) the way it marks.
    private const AREA_RADIUS_METERS = 2;

    // Priority factors per level. Avoid levels penalize the tagged ways;
    // prefer levels penalize everything ELSE (the only direction
    // per-request custom models allow, see customModelFor()).
    private const FACTOR_AVOID = '0';
    private const FACTOR_TRY_TO_AVOID = '0.3';
    private const FACTOR_PREFER = '0.8';
    private const FACTOR_STRONGLY_PREFER = '0.5';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[Autowire('%env(GRAPHHOPPER_BASE_URL)%')]
        private readonly string $graphHopperBaseUrl,
    ) {
    }

    /**
     * @param array<string, string> $tagPriorities tag => priority level, as
     *                                             returned by TagPriorityManager::getPriorities()
     * @param array<string, list<array{latitude: float, longitude: float}>> $taggedNodes
     *        app nodes tagged with a prioritized tag, grouped by tag, as
     *        returned by NodeRepository::findTaggedNodeCoordinates()
     * @param array<string, string> $osmRoadClasses
     *        tag => GraphHopper road class, as returned by
     *        TagPriorityManager::osmRoadClassesByTag()
     * @param array<string, list<array{id: int, area: array}>> $groupAreas
     *        street part areas of node groups carrying a prioritized tag,
     *        grouped by tag, as returned by
     *        NodeGroupRepository::findAreaGeometriesByTagKeys(); an area
     *        geometry may be a MultiPolygon, which becomes one area per
     *        polygon (GraphHopper accepts Polygon features only)
     *
     * @return array{distance: float, time: int, points: list<list<float>>}
     *         distance in meters, time in seconds, points as [lat, lon] pairs
     *         along the route
     *
     * @throws NoRouteFoundException       when GraphHopper cannot connect the points
     * @throws RoutingUnavailableException when GraphHopper cannot be reached
     */
    public function findShortestFootRoute(float $fromLat, float $fromLon, float $toLat, float $toLon, array $tagPriorities = [], array $taggedNodes = [], array $osmRoadClasses = [], array $groupAreas = []): array
    {
        $customModel = $this->customModelFor($tagPriorities, $taggedNodes, $osmRoadClasses, $groupAreas);

        if ($customModel === null) {
            // Without tag preferences the profile's custom model applies as
            // configured in graphhopper.yml; a plain GET request is enough.
            // GraphHopper expects repeated `point` parameters, which Symfony's
            // query array encoding (point[0]=...) cannot express; the
            // coordinates are range-validated floats, so building the string
            // is safe.
            $url = sprintf(
                '%s/route?point=%.6F,%.6F&point=%.6F,%.6F&profile=%s&points_encoded=false',
                $this->graphHopperBaseUrl,
                $fromLat,
                $fromLon,
                $toLat,
                $toLon,
                self::PROFILE,
            );

            try {
                $data = $this->httpClient->request('GET', $url, ['timeout' => 15])->toArray();
            } catch (ClientExceptionInterface) {
                // GraphHopper reports unroutable point pairs as a client error;
                // any other client error cannot happen for this fixed request.
                throw new NoRouteFoundException();
            } catch (TransportExceptionInterface) {
                throw new RoutingUnavailableException();
            }
        } else {
            // Per-request custom models are only supported by POST /route;
            // the statements are appended to the profile's own custom model.
            // GraphHopper expects [lon, lat] point order here.
            $body = [
                'points' => [[$fromLon, $fromLat], [$toLon, $toLat]],
                'profile' => self::PROFILE,
                'points_encoded' => false,
                'custom_model' => $customModel,
            ];

            try {
                $data = $this->httpClient->request('POST', $this->graphHopperBaseUrl.'/route', [
                    'json' => $body,
                    'timeout' => 15,
                ])->toArray();
            } catch (ClientExceptionInterface) {
                throw new NoRouteFoundException();
            } catch (TransportExceptionInterface) {
                throw new RoutingUnavailableException();
            }
        }

        $path = $data['paths'][0] ?? null;
        if (!\is_array($path)) {
            throw new NoRouteFoundException();
        }

        // GraphHopper returns [lon, lat] pairs; the map frontend expects
        // Leaflet's [lat, lon] order.
        $points = [];
        foreach ($path['points']['coordinates'] as $coordinate) {
            $points[] = [$coordinate[1], $coordinate[0]];
        }

        return [
            'distance' => round((float) ($path['distance'] ?? 0)),
            'time' => (int) round((float) ($path['time'] ?? 0) / 1000),
            'points' => $points,
        ];
    }

    /**
     * Translates the user's tag priorities into a GraphHopper custom model
     * that is appended to the profile's custom model. Two mechanisms are used:
     *
     * - OSM encoded values: tags the admin mapped to a road class (see
     *   TagPriorityManager::osmRoadClassesByTag()) apply to OSM ways of
     *   that class, e.g. "stairs" to road_class == STEPS. Only the avoid
     *   levels can use them: per-request statements can only lower edge
     *   priority (GraphHopper rejects values above 1 with prepared
     *   landmarks), so OSM ways cannot be preferred.
     * - Custom areas: app nodes tagged with the tag each become a small
     *   polygon around their coordinates, and street parts (node groups
     *   carrying the tag) contribute the corridor around their member line
     *   (NodeGroupRepository::findAreaGeometriesByTagKeys()). Avoid levels
     *   penalize the areas; prefer levels penalize everything outside them,
     *   which is the documented way to prefer locations when boosting is
     *   impossible.
     *
     * The priorities map covers exactly the tags the admin exposed as
     * route preference settings (see TagPriorityManager::getPriorities()).
     *
     * @param array<string, string>                          $tagPriorities
     * @param array<string, list<array{latitude: float, longitude: float}>> $taggedNodes
     * @param array<string, string>                          $osmRoadClasses
     *        tag => GraphHopper road class, as returned by
     *        TagPriorityManager::osmRoadClassesByTag(); tags without an
     *        entry only apply to the tagged nodes
     * @param array<string, list<array{id: int, area: array}>> $groupAreas
     *        tag => street part areas, as returned by
     *        NodeGroupRepository::findAreaGeometriesByTagKeys()
     *
     * @return array{priority: list<array<string, string>>, areas?: array{type: string, features: list<array<string, mixed>>}}|null
     */
    public function customModelFor(array $tagPriorities, array $taggedNodes = [], array $osmRoadClasses = [], array $groupAreas = []): ?array
    {
        $statements = [];
        $features = [];

        foreach ($tagPriorities as $tag => $level) {
            $roadClass = $osmRoadClasses[$tag] ?? null;
            if ($roadClass !== null && ($level === 'avoid' || $level === 'try_to_avoid')) {
                $factor = $level === 'avoid' ? self::FACTOR_AVOID : self::FACTOR_TRY_TO_AVOID;
                $statements[] = ['if' => 'road_class == '.$roadClass, 'multiply_by' => $factor];
            }

            // One area per tagged node (a small polygon around it) and one
            // per street part carrying the tag (its corridor); all areas of
            // a tag share a single statement so the levels multiply once.
            $areaGeometries = [];
            foreach ($taggedNodes[$tag] ?? [] as $node) {
                $areaGeometries[] = ['type' => 'Polygon', 'coordinates' => [$this->areaPolygon($node['longitude'], $node['latitude'])]];
            }
            foreach ($groupAreas[$tag] ?? [] as $groupArea) {
                $areaGeometries[] = $groupArea['area'];
            }

            // GraphHopper custom areas accept Polygon features only; a
            // corridor clipped by an alternative observation can arrive as
            // a MultiPolygon (see StreetPartArea::areaGeometry), so its
            // polygons become one area each.
            $polygons = [];
            foreach ($areaGeometries as $geometry) {
                if (($geometry['type'] ?? null) === 'MultiPolygon') {
                    foreach ($geometry['coordinates'] as $polygon) {
                        $polygons[] = ['type' => 'Polygon', 'coordinates' => $polygon];
                    }
                } else {
                    $polygons[] = $geometry;
                }
            }
            $areaGeometries = $polygons;

            $areaIds = [];
            foreach (array_values($areaGeometries) as $index => $geometry) {
                $areaId = $this->areaId($tag, $index);
                $areaIds[] = $areaId;
                $features[] = [
                    'type' => 'Feature',
                    'id' => $areaId,
                    'properties' => new \stdClass(),
                    'geometry' => $geometry,
                ];
            }

            if ($areaIds === []) {
                continue;
            }

            if ($level === 'avoid' || $level === 'try_to_avoid') {
                $factor = $level === 'avoid' ? self::FACTOR_AVOID : self::FACTOR_TRY_TO_AVOID;
                // Aspect avoidance penalizes passage heavily without making
                // the corridor impassable: a matched stretch costs a hundred
                // times its length, so routes detour around it whenever a
                // reasonable alternative exists (see specs/routing/
                // aspect-route-preferences/spec.md).
                if ($level === 'avoid' && str_starts_with($tag, 'aspect.')) $factor = '0.01';
                $conditions = array_map(static fn (string $id): string => 'in_'.$id, $areaIds);
                $statements[] = ['if' => implode(' || ', $conditions), 'multiply_by' => $factor];
            } elseif ($level === 'prefer' || $level === 'strongly_prefer') {
                $factor = $level === 'prefer' ? self::FACTOR_PREFER : self::FACTOR_STRONGLY_PREFER;
                $conditions = array_map(static fn (string $id): string => '!in_'.$id, $areaIds);
                $statements[] = ['if' => implode(' && ', $conditions), 'multiply_by' => $factor];
            }
        }

        if ($statements === []) {
            return null;
        }

        $customModel = ['priority' => $statements];
        if ($features !== []) {
            $customModel['areas'] = ['type' => 'FeatureCollection', 'features' => $features];
        }

        return $customModel;
    }

    /**
     * A stable area id usable in custom model conditions (`in_<id>`), unique
     * per tag and node index within the request.
     */
    private function areaId(string $tag, int $index): string
    {
        return 'tag_'.preg_replace('/[^a-z0-9_]+/', '_', mb_strtolower($tag)).'_'.($index + 1);
    }

    /**
     * A closed octagon ring around the coordinates, [lon, lat] point order as
     * GeoJSON requires.
     *
     * @return list<list<float>>
     */
    private function areaPolygon(float $longitude, float $latitude): array
    {
        $ring = [];
        for ($i = 0; $i <= 8; ++$i) {
            $angle = (M_PI / 4) * $i;
            $ring[] = [
                $longitude + self::AREA_RADIUS_METERS * cos($angle) / (111_320 * cos(deg2rad($latitude))),
                $latitude + self::AREA_RADIUS_METERS * sin($angle) / 111_320,
            ];
        }

        return $ring;
    }
}
