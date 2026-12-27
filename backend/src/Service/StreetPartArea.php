<?php

namespace App\Service;

use Doctrine\DBAL\Connection;

/**
 * Street parts are node groups whose ordered members mark the course of a
 * way, e.g. the tagged part of a street. Their area is the corridor of a
 * fixed width around the member line: what the map renders and what routing
 * uses as a GraphHopper custom area (see Routing::customModelFor()).
 */
final class StreetPartArea
{
    /**
     * Half the corridor width. The corridor must reach the way's edges for
     * GraphHopper's in_<area> checks to fire, so the member nodes must sit
     * on the way they mark. GraphHopper matches the exact OSM edge geometry:
     * an area around way-aligned members still fires down to a few
     * centimeters in half-width, so 1m keeps a large safety margin while
     * the rendered corridor stays slim.
     */
    public const AREA_RADIUS_METERS = 1;

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * The corridor around the line through the ordered member coordinates as
     * a GeoJSON geometry ([lon, lat] point order), or null when the part has
     * fewer than two points. Without exclusion groups the geometry is a
     * Polygon; with them, the corridor is clipped by the exclusion area: each
     * group's lines buffer into the union of their corridors, the groups'
     * unions intersect (so several groups describe an AND condition — the
     * exclusion holds only where every group's corridor reaches), and the
     * intersection is cut out of the corridor (ST_Difference). The clipped
     * geometry may be a MultiPolygon, and is null when the exclusion area
     * covers the corridor entirely.
     *
     * @param list<array{latitude: float, longitude: float}> $points
     * @param list<list<list<array{latitude: float, longitude: float}>>> $exclusionGroups
     *        groups of lines; each group unites, the groups intersect
     *
     * @return array{type: string, coordinates: list<list<list<float>>>}|null
     */
    public function areaGeometry(array $points, array $exclusionGroups = []): ?array
    {
        if (\count($points) < 2) {
            return null;
        }

        $lineString = implode(',', array_map(
            static fn (array $point): string => $point['longitude'].' '.$point['latitude'],
            $points,
        ));

        // Buffering the geography gives the fixed width in meters; PostGIS
        // closes the ring and GeoJSON keeps the [lon, lat] order the frontend
        // and GraphHopper expect. Buffering a multilinestring dilates every
        // component line at once, i.e. the union of a group's corridors.
        $parameters = ['line' => 'LINESTRING('.$lineString.')', 'radius' => self::AREA_RADIUS_METERS];
        $buffers = [];
        foreach (array_values($exclusionGroups) as $index => $lines) {
            $rings = [];
            foreach ($lines as $line) {
                if (\count($line) >= 2) {
                    $rings[] = '('.implode(',', array_map(
                        static fn (array $point): string => $point['longitude'].' '.$point['latitude'],
                        $line,
                    )).')';
                }
            }
            if ($rings === []) {
                continue;
            }
            $name = 'exclusion_'.$index;
            $parameters[$name] = 'MULTILINESTRING('.implode(',', $rings).')';
            $buffers[] = 'ST_Buffer(ST_GeomFromText(:'.$name.', 4326)::geography, :radius)::geometry';
        }

        // Intersecting the group buffers folds an AND over the groups; with
        // one group the intersection is its buffer alone, i.e. every group's
        // lines clip the corridor in a single difference.
        $exclusion = array_shift($buffers);
        foreach ($buffers as $buffer) {
            $exclusion = 'ST_Intersection('.$exclusion.', '.$buffer.')';
        }
        $buffer = $exclusion === null
            ? 'ST_Buffer(ST_GeomFromText(:line, 4326)::geography, :radius)'
            : 'ST_Difference(
                   ST_Buffer(ST_GeomFromText(:line, 4326)::geography, :radius)::geometry,
                   '.$exclusion.'
               )';

        // A fully covered corridor clips to an empty geometry, which the
        // WHERE clause drops: fetchOne then finds no row.
        $geoJson = $this->connection->fetchOne(
            'SELECT ST_AsGeoJSON(clip.clipped) FROM (SELECT '.$buffer.' AS clipped) clip WHERE NOT ST_IsEmpty(clip.clipped::geometry)',
            $parameters,
        );

        if (!\is_string($geoJson)) {
            return null;
        }

        /** @var array{type: string, coordinates: list<list<list<float>>>}|null $geometry */
        $geometry = json_decode($geoJson, true);

        return $geometry;
    }

    /**
     * Whether the route polyline crosses the given area geometry: a GeoJSON
     * Polygon or MultiPolygon in [lon, lat] order, as areaGeometry() returns
     * it. The route points are the [lat, lon] pairs
     * Routing::findShortestFootRoute() returns; they follow the graph's own
     * edge geometry, so the check sees the same lines GraphHopper's
     * `in_<area>` conditions matched.
     *
     * @param list<list<float>> $routePoints [lat, lon] pairs along the route
     * @param array{type: string, coordinates: mixed} $geometry
     */
    public function routeCrossesArea(array $routePoints, array $geometry): bool
    {
        if (\count($routePoints) < 2) {
            return false;
        }

        $line = implode(',', array_map(
            static fn (array $point): string => $point[1].' '.$point[0],
            $routePoints,
        ));

        $crosses = $this->connection->fetchOne(
            'SELECT ST_Intersects(ST_GeomFromText(:line, 4326), ST_GeomFromGeoJSON(:area)::geometry)::int',
            ['line' => 'LINESTRING('.$line.')', 'area' => json_encode($geometry)],
        );

        return (int) $crosses === 1;
    }
}
