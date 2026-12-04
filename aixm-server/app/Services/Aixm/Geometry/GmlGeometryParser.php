<?php

namespace App\Services\Aixm\Geometry;

use Illuminate\Support\Facades\Log;
use SimpleXMLElement;

/**
 * Parses the GML 3.2 geometry nested inside an AIXM geometry-carrier object
 * (ElevatedPoint/Curve/Surface and their Elevated* variants) into WKT.
 *
 * The source axis order (lat,lon vs lon,lat) depends on the carrier's
 * declared srsName - see resolveAxisSwap(). Everywhere in this class,
 * internal coordinate pairs are kept as [lon, lat] (x, y) once parsed,
 * matching WKT/GeoJSON axis order.
 */
class GmlGeometryParser
{
    public const GML_NAMESPACE = 'http://www.opengis.net/gml/3.2';

    /**
     * AIXM "object" Features that wrap raw GML geometry. Checked by name
     * against Property::ref_feature->name during parsing.
     */
    public const CARRIER_FEATURES = [
        'Point', 'ElevatedPoint',
        'Curve', 'ElevatedCurve',
        'Surface', 'ElevatedSurface',
    ];

    private const CIRCLE_SEGMENTS = 64;

    private const EARTH_RADIUS_METERS = 6371000.0;

    /**
     * Geographic CRSs whose authority defines lat,lon (northing,easting) axis
     * order - the EPSG default for geographic 2D CRSs. Keyed as
     * "AUTHORITY:CODE" after normalizeSrsName().
     */
    private const LAT_LON_CRS = [
        'EPSG:4326', // WGS 84
        'EPSG:4258', // ETRS89
        'EPSG:4269', // NAD83
        'EPSG:4267', // NAD27
        'EPSG:4230', // ED50
    ];

    /**
     * CRSs explicitly defined with lon,lat (easting,northing) axis order.
     */
    private const LON_LAT_CRS = [
        'OGC:CRS84',
        'CRS:84',
    ];

    /**
     * AIXM plain-letter unit codes (case-insensitive) and the UCUM codes
     * (case-sensitive, used verbatim e.g. "[nmi_i]") seen in real AIXM data.
     * Public: reused by Dataset for corridor (centreline + width) buffering.
     */
    public const UOM_TO_METERS = [
        'M' => 1.0,
        'KM' => 1000.0,
        'NM' => 1852.0,
        'FT' => 0.3048,
        '[NMI_I]' => 1852.0,
        '[FT_I]' => 0.3048,
        '[MI_I]' => 1609.344,
    ];

    public static function isCarrier(?string $featureName): bool
    {
        return $featureName !== null && in_array($featureName, self::CARRIER_FEATURES, true);
    }

    /**
     * @return array{wkt: string, geometry_type: string}|null
     */
    public function parse(SimpleXMLElement $node): ?array
    {
        $node->registerXPathNamespace('gml', self::GML_NAMESPACE);

        $swapAxes = $this->resolveAxisSwap($node);
        if ($swapAxes === null) {
            Log::channel('stderr')->warning(
                'GmlGeometryParser: unsupported srsName on <'.$node->getName().'>, skipping geometry'
            );

            return null;
        }

        $patchesNodes = $node->xpath('./gml:patches');
        if (! empty($patchesNodes)) {
            return $this->parseSurface($patchesNodes[0], $swapAxes);
        }

        $segmentsNodes = $node->xpath('./gml:segments');
        if (! empty($segmentsNodes)) {
            return $this->parseCurve($segmentsNodes[0], $swapAxes);
        }

        $posNodes = $node->xpath('./gml:pos');
        if (! empty($posNodes)) {
            return $this->parsePoint($posNodes[0], $swapAxes);
        }

        return null;
    }

    /**
     * The axis order a geometry's coordinates are written in is a property of
     * its declared CRS, not of the data itself - e.g. EPSG:4326 is officially
     * defined lat,lon, while OGC CRS84 is the same WGS84 datum but defined
     * lon,lat (that's the entire reason CRS84 exists as a distinct identifier).
     * No declared srsName defaults to AIXM's own default, EPSG:4326.
     *
     * @return bool|null true = swap needed (lat,lon in file), false = already
     *                   lon,lat, null = CRS not recognised
     */
    private function resolveAxisSwap(SimpleXMLElement $node): ?bool
    {
        $srsName = (string) $node->attributes()->srsName;
        if ($srsName === '') {
            return true;
        }

        $crs = $this->normalizeCrsIdentifier($srsName);
        if ($crs === null) {
            return null;
        }

        if (in_array($crs, self::LAT_LON_CRS, true)) {
            return true;
        }
        if (in_array($crs, self::LON_LAT_CRS, true)) {
            return false;
        }

        return null;
    }

    /**
     * Normalizes the handful of CRS identifier forms seen in the wild into
     * "AUTHORITY:CODE" (e.g. "EPSG:4326", "OGC:CRS84"):
     *   - urn:ogc:def:crs:<AUTHORITY>:<version>:<code>
     *   - http(s)://www.opengis.net/def/crs/<AUTHORITY>/<version>/<code>
     *   - bare "<AUTHORITY>:<code>"
     */
    private function normalizeCrsIdentifier(string $srsName): ?string
    {
        if (preg_match('#^urn:ogc:def:crs:([A-Za-z0-9]+):[^:]*:(.+)$#i', $srsName, $m)) {
            return strtoupper($m[1]).':'.strtoupper($m[2]);
        }

        if (preg_match('#^https?://www\.opengis\.net/def/crs/([A-Za-z0-9]+)/[^/]*/(.+)$#i', $srsName, $m)) {
            return strtoupper($m[1]).':'.strtoupper($m[2]);
        }

        if (preg_match('#^([A-Za-z0-9]+):(.+)$#', $srsName, $m)) {
            return strtoupper($m[1]).':'.strtoupper($m[2]);
        }

        return null;
    }

    /**
     * @return array{wkt: string, geometry_type: string}|null
     */
    private function parsePoint(SimpleXMLElement $posNode, bool $swapAxes): ?array
    {
        $coords = $this->parsePosList((string) $posNode, $swapAxes);
        if (empty($coords)) {
            return null;
        }

        return ['wkt' => $this->pointWkt($coords[0]), 'geometry_type' => 'Point'];
    }

    /**
     * @return array{wkt: string, geometry_type: string}|null
     */
    private function parseCurve(SimpleXMLElement $segmentsNode, bool $swapAxes): ?array
    {
        $coords = $this->parseSegments($segmentsNode, $swapAxes);
        if (empty($coords)) {
            return null;
        }

        return ['wkt' => $this->lineStringWkt($coords), 'geometry_type' => 'LineString'];
    }

    /**
     * @return array{wkt: string, geometry_type: string}|null
     */
    private function parseSurface(SimpleXMLElement $patchesNode, bool $swapAxes): ?array
    {
        $polygons = [];
        foreach ($patchesNode->children(self::GML_NAMESPACE) as $patch) {
            if ($patch->getName() !== 'PolygonPatch') {
                continue;
            }
            $rings = $this->parsePolygonPatch($patch, $swapAxes);
            if (! empty($rings)) {
                $polygons[] = $rings;
            }
        }

        if (empty($polygons)) {
            return null;
        }

        $geometryType = count($polygons) > 1 ? 'MultiPolygon' : 'Polygon';

        return ['wkt' => $this->polygonWkt($polygons), 'geometry_type' => $geometryType];
    }

    /**
     * @return array<int, array<int, array{0: float, 1: float}>> exterior ring + interior rings
     */
    private function parsePolygonPatch(SimpleXMLElement $patchNode, bool $swapAxes): array
    {
        $exteriorNodes = $patchNode->xpath('./gml:exterior');
        if (empty($exteriorNodes)) {
            return [];
        }

        $exterior = $this->parseRingContainer($exteriorNodes[0], $swapAxes);
        if (empty($exterior)) {
            return [];
        }

        $rings = [$exterior];
        foreach ($patchNode->xpath('./gml:interior') as $interiorNode) {
            $ring = $this->parseRingContainer($interiorNode, $swapAxes);
            if (! empty($ring)) {
                $rings[] = $ring;
            }
        }

        return $rings;
    }

    /**
     * @return array<int, array{0: float, 1: float}>
     */
    private function parseRingContainer(SimpleXMLElement $container, bool $swapAxes): array
    {
        $ringNodes = $container->xpath('./gml:Ring');
        if (! empty($ringNodes)) {
            return $this->parseRing($ringNodes[0], $swapAxes);
        }

        $linearRingNodes = $container->xpath('./gml:LinearRing');
        if (! empty($linearRingNodes)) {
            return $this->parseLinearRing($linearRingNodes[0], $swapAxes);
        }

        return [];
    }

    /**
     * @return array<int, array{0: float, 1: float}>
     */
    private function parseRing(SimpleXMLElement $ringNode, bool $swapAxes): array
    {
        $coords = [];
        foreach ($ringNode->xpath('./gml:curveMember') as $curveMember) {
            $segmentsNodes = $curveMember->xpath('.//gml:segments');
            if (empty($segmentsNodes)) {
                continue;
            }
            $coords = $this->appendChain($coords, $this->parseSegments($segmentsNodes[0], $swapAxes));
        }

        return $this->closeRing($coords);
    }

    /**
     * @return array<int, array{0: float, 1: float}>
     */
    private function parseLinearRing(SimpleXMLElement $node, bool $swapAxes): array
    {
        $posListNodes = $node->xpath('./gml:posList');
        if (! empty($posListNodes)) {
            return $this->closeRing($this->parsePosList((string) $posListNodes[0], $swapAxes));
        }

        $coords = [];
        foreach ($node->xpath('./gml:pos') as $pos) {
            $parsed = $this->parsePosList((string) $pos, $swapAxes);
            if (! empty($parsed)) {
                $coords[] = $parsed[0];
            }
        }

        return $this->closeRing($coords);
    }

    /**
     * @return array<int, array{0: float, 1: float}>
     */
    private function parseSegments(SimpleXMLElement $segmentsNode, bool $swapAxes): array
    {
        $coords = [];
        foreach ($segmentsNode->children(self::GML_NAMESPACE) as $segment) {
            $segmentCoords = $this->parseSegment($segment, $swapAxes);
            if ($segmentCoords === null) {
                Log::channel('stderr')->warning(
                    'GmlGeometryParser: unsupported curve segment <'.$segment->getName().'>, skipping'
                );

                continue;
            }
            $coords = $this->appendChain($coords, $segmentCoords);
        }

        return $coords;
    }

    /**
     * @return array<int, array{0: float, 1: float}>|null
     */
    private function parseSegment(SimpleXMLElement $segment, bool $swapAxes): ?array
    {
        return match ($segment->getName()) {
            'GeodesicString', 'LineStringSegment', 'Geodesic' => $this->parseLineSegment($segment, $swapAxes),
            'ArcByCenterPoint' => $this->parseArcByCenterPoint($segment, $swapAxes),
            'CircleByCenterPoint' => $this->parseArcByCenterPoint($segment, $swapAxes, fullCircle: true),
            default => null,
        };
    }

    /**
     * @return array<int, array{0: float, 1: float}>
     */
    private function parseLineSegment(SimpleXMLElement $segment, bool $swapAxes): array
    {
        $posListNodes = $segment->xpath('./gml:posList');
        if (! empty($posListNodes)) {
            return $this->parsePosList((string) $posListNodes[0], $swapAxes);
        }

        $coords = [];
        foreach ($segment->xpath('./gml:pos') as $pos) {
            $parsed = $this->parsePosList((string) $pos, $swapAxes);
            if (! empty($parsed)) {
                $coords[] = $parsed[0];
            }
        }

        return $coords;
    }

    /**
     * @return array<int, array{0: float, 1: float}>|null
     */
    private function parseArcByCenterPoint(SimpleXMLElement $segment, bool $swapAxes, bool $fullCircle = false): ?array
    {
        $centerParsed = [];
        $posNodes = $segment->xpath('./gml:pos');
        if (! empty($posNodes)) {
            $centerParsed = $this->parsePosList((string) $posNodes[0], $swapAxes);
        } else {
            $posListNodes = $segment->xpath('./gml:posList');
            if (! empty($posListNodes)) {
                $centerParsed = $this->parsePosList((string) $posListNodes[0], $swapAxes);
            } else {
                // center given as <gml:pointProperty><...:Point><gml:pos>...
                $wrappedPosNodes = $segment->xpath('./gml:pointProperty//gml:pos');
                if (! empty($wrappedPosNodes)) {
                    $centerParsed = $this->parsePosList((string) $wrappedPosNodes[0], $swapAxes);
                }
            }
        }
        if (empty($centerParsed)) {
            return null;
        }
        [$centerLon, $centerLat] = $centerParsed[0];

        $radiusNodes = $segment->xpath('./gml:radius');
        if (empty($radiusNodes)) {
            return null;
        }
        $radiusValue = (float) (string) $radiusNodes[0];
        $radiusUom = (string) $radiusNodes[0]->attributes()->uom;
        $radiusMeters = $radiusValue * self::uomToMeters($radiusUom);

        if ($fullCircle) {
            $startAngle = 0.0;
            $sweep = 360.0;
        } else {
            $startNodes = $segment->xpath('./gml:startAngle');
            $endNodes = $segment->xpath('./gml:endAngle');
            if (empty($startNodes) || empty($endNodes)) {
                return null;
            }
            $startAngle = (float) (string) $startNodes[0];
            $sweep = ((float) (string) $endNodes[0]) - $startAngle;
            if ($sweep <= 0) {
                $sweep += 360.0;
            }
        }

        $segmentCount = max(2, (int) round(self::CIRCLE_SEGMENTS * ($sweep / 360.0)));
        $coords = [];
        for ($i = 0; $i <= $segmentCount; $i++) {
            $bearing = $startAngle + ($sweep * $i / $segmentCount);
            $coords[] = $this->destinationPoint($centerLat, $centerLon, $bearing, $radiusMeters);
        }

        return $coords;
    }

    /**
     * @return array{0: float, 1: float} [lon, lat]
     */
    public static function uomToMeters(string $uom): float
    {
        $normalized = strtoupper($uom);
        if (isset(self::UOM_TO_METERS[$normalized])) {
            return self::UOM_TO_METERS[$normalized];
        }

        Log::channel('stderr')->warning("GmlGeometryParser: unknown uom '{$uom}', assuming meters");

        return 1.0;
    }

    private function destinationPoint(float $lat, float $lon, float $bearingDeg, float $distanceMeters): array
    {
        $angularDistance = $distanceMeters / self::EARTH_RADIUS_METERS;
        $bearing = deg2rad($bearingDeg);
        $lat1 = deg2rad($lat);
        $lon1 = deg2rad($lon);

        $lat2 = asin(
            sin($lat1) * cos($angularDistance) + cos($lat1) * sin($angularDistance) * cos($bearing)
        );
        $lon2 = $lon1 + atan2(
            sin($bearing) * sin($angularDistance) * cos($lat1),
            cos($angularDistance) - sin($lat1) * sin($lat2)
        );

        return [rad2deg($lon2), rad2deg($lat2)];
    }

    /**
     * Merge a coordinate chain onto an existing one, dropping a duplicated
     * shared boundary point (consecutive curve segments/members share an
     * endpoint).
     *
     * @param  array<int, array{0: float, 1: float}>  $existing
     * @param  array<int, array{0: float, 1: float}>  $next
     * @return array<int, array{0: float, 1: float}>
     */
    private function appendChain(array $existing, array $next): array
    {
        if (empty($existing)) {
            return $next;
        }
        if (empty($next)) {
            return $existing;
        }

        $last = end($existing);
        $first = $next[0];
        if (abs($last[0] - $first[0]) < 1e-9 && abs($last[1] - $first[1]) < 1e-9) {
            array_shift($next);
        }

        return array_merge($existing, $next);
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $coords
     * @return array<int, array{0: float, 1: float}>
     */
    private function closeRing(array $coords): array
    {
        if (count($coords) < 3) {
            return [];
        }

        $first = $coords[0];
        $last = end($coords);
        if (abs($first[0] - $last[0]) > 1e-9 || abs($first[1] - $last[1]) > 1e-9) {
            $coords[] = $first;
        }

        return $coords;
    }

    /**
     * Parses a whitespace-separated GML posList/pos string into [[lon, lat], ...]
     * pairs (WKT/GeoJSON axis order). $swapAxes = true means the source is in
     * lat,lon order (EPSG:4326) and needs swapping; false means it's already
     * lon,lat (e.g. OGC CRS84).
     *
     * @return array<int, array{0: float, 1: float}>
     */
    private function parsePosList(string $raw, bool $swapAxes): array
    {
        $numbers = array_values(array_filter(preg_split('/\s+/', trim($raw)), fn ($n) => $n !== ''));
        $numbers = array_map('floatval', $numbers);

        $coords = [];
        for ($i = 0; $i + 1 < count($numbers); $i += 2) {
            $coords[] = $swapAxes ? [$numbers[$i + 1], $numbers[$i]] : [$numbers[$i], $numbers[$i + 1]];
        }

        return $coords;
    }

    private function pointWkt(array $coord): string
    {
        return sprintf('POINT(%s %s)', $this->fmt($coord[0]), $this->fmt($coord[1]));
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $coords
     */
    private function lineStringWkt(array $coords): string
    {
        return sprintf('LINESTRING(%s)', $this->coordListWkt($coords));
    }

    /**
     * @param  array<int, array<int, array{0: float, 1: float}>>  $polygons
     */
    private function polygonWkt(array $polygons): string
    {
        if (count($polygons) === 1) {
            return sprintf('POLYGON(%s)', $this->ringsWkt($polygons[0]));
        }

        $parts = array_map(fn ($rings) => '('.$this->ringsWkt($rings).')', $polygons);

        return sprintf('MULTIPOLYGON(%s)', implode(',', $parts));
    }

    /**
     * @param  array<int, array<int, array{0: float, 1: float}>>  $rings
     */
    private function ringsWkt(array $rings): string
    {
        return implode(',', array_map(fn ($ring) => '('.$this->coordListWkt($ring).')', $rings));
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $coords
     */
    private function coordListWkt(array $coords): string
    {
        return implode(',', array_map(fn ($c) => $this->fmt($c[0]).' '.$this->fmt($c[1]), $coords));
    }

    private function fmt(float $n): string
    {
        return rtrim(rtrim(sprintf('%.9F', $n), '0'), '.');
    }
}
