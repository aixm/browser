<?php

namespace Tests\Unit;

use App\Services\Aixm\Geometry\GmlGeometryParser;
use PHPUnit\Framework\Attributes\DataProvider;
use SimpleXMLElement;
use Tests\TestCase;

class GmlGeometryParserTest extends TestCase
{
    private const NS = 'xmlns:aixm="http://www.aixm.aero/schema/5.1.1" xmlns:gml="http://www.opengis.net/gml/3.2"';

    private function element(string $xml): SimpleXMLElement
    {
        return new SimpleXMLElement($xml);
    }

    public function test_is_carrier_matches_known_carrier_features(): void
    {
        $this->assertTrue(GmlGeometryParser::isCarrier('ElevatedPoint'));
        $this->assertTrue(GmlGeometryParser::isCarrier('Curve'));
        $this->assertTrue(GmlGeometryParser::isCarrier('Surface'));
        $this->assertFalse(GmlGeometryParser::isCarrier('AirspaceVolume'));
        $this->assertFalse(GmlGeometryParser::isCarrier(null));
    }

    public function test_parses_point_with_axis_swap(): void
    {
        $el = $this->element('<aixm:ElevatedPoint '.self::NS.' srsName="urn:ogc:def:crs:EPSG::4326" gml:id="p1">
            <gml:pos>52.618333333 -32.919999999</gml:pos>
        </aixm:ElevatedPoint>');

        $result = (new GmlGeometryParser)->parse($el);

        $this->assertSame('Point', $result['geometry_type']);
        $this->assertSame('POINT(-32.919999999 52.618333333)', $result['wkt']);
    }

    public function test_parses_curve_geodesic_string(): void
    {
        $el = $this->element('<aixm:Curve '.self::NS.' srsName="urn:ogc:def:crs:EPSG::4326" gml:id="c1">
            <gml:segments>
                <gml:GeodesicString>
                    <gml:posList>47.4 -41.6 48.0 -40.0</gml:posList>
                </gml:GeodesicString>
            </gml:segments>
        </aixm:Curve>');

        $result = (new GmlGeometryParser)->parse($el);

        $this->assertSame('LineString', $result['geometry_type']);
        $this->assertSame('LINESTRING(-41.6 47.4,-40 48)', $result['wkt']);
    }

    public function test_parses_curve_bare_geodesic_segment(): void
    {
        // AIXM also uses the un-suffixed <gml:Geodesic> segment, structurally
        // identical to GeodesicString.
        $el = $this->element('<aixm:ElevatedCurve '.self::NS.' srsName="urn:ogc:def:crs:EPSG::4326" gml:id="c1">
            <gml:segments>
                <gml:Geodesic>
                    <gml:posList>47.4 -41.6 48.0 -40.0</gml:posList>
                </gml:Geodesic>
            </gml:segments>
        </aixm:ElevatedCurve>');

        $result = (new GmlGeometryParser)->parse($el);

        $this->assertSame('LineString', $result['geometry_type']);
    }

    public function test_parses_surface_with_single_exterior_ring(): void
    {
        $el = $this->element('<aixm:Surface '.self::NS.' srsName="urn:ogc:def:crs:EPSG::4326" gml:id="s1">
            <gml:patches>
                <gml:PolygonPatch>
                    <gml:exterior>
                        <gml:Ring>
                            <gml:curveMember>
                                <gml:Curve gml:id="cm1">
                                    <gml:segments>
                                        <gml:GeodesicString>
                                            <gml:posList>0 0 0 10 10 10 10 0 0 0</gml:posList>
                                        </gml:GeodesicString>
                                    </gml:segments>
                                </gml:Curve>
                            </gml:curveMember>
                        </gml:Ring>
                    </gml:exterior>
                </gml:PolygonPatch>
            </gml:patches>
        </aixm:Surface>');

        $result = (new GmlGeometryParser)->parse($el);

        $this->assertSame('Polygon', $result['geometry_type']);
        $this->assertSame('POLYGON((0 0,10 0,10 10,0 10,0 0))', $result['wkt']);
    }

    public function test_parses_surface_with_interior_ring_hole(): void
    {
        $el = $this->element('<aixm:Surface '.self::NS.' srsName="urn:ogc:def:crs:EPSG::4326" gml:id="s1">
            <gml:patches>
                <gml:PolygonPatch>
                    <gml:exterior>
                        <gml:LinearRing>
                            <gml:posList>0 0 0 10 10 10 10 0 0 0</gml:posList>
                        </gml:LinearRing>
                    </gml:exterior>
                    <gml:interior>
                        <gml:LinearRing>
                            <gml:posList>2 2 2 4 4 4 4 2 2 2</gml:posList>
                        </gml:LinearRing>
                    </gml:interior>
                </gml:PolygonPatch>
            </gml:patches>
        </aixm:Surface>');

        $result = (new GmlGeometryParser)->parse($el);

        $this->assertSame('Polygon', $result['geometry_type']);
        $this->assertSame(
            'POLYGON((0 0,10 0,10 10,0 10,0 0),(2 2,4 2,4 4,2 4,2 2))',
            $result['wkt']
        );
    }

    public function test_full_circle_tessellates_into_64_segments(): void
    {
        $el = $this->element('<aixm:Curve '.self::NS.' srsName="urn:ogc:def:crs:EPSG::4326" gml:id="c1">
            <gml:segments>
                <gml:CircleByCenterPoint numArc="1">
                    <gml:pos>50.0 10.0</gml:pos>
                    <gml:radius uom="M">5000</gml:radius>
                </gml:CircleByCenterPoint>
            </gml:segments>
        </aixm:Curve>');

        $result = (new GmlGeometryParser)->parse($el);

        $this->assertSame('LineString', $result['geometry_type']);
        // 64 segments => 65 points => 64 commas
        $this->assertSame(64, substr_count($result['wkt'], ','));
    }

    public function test_partial_arc_tessellates_proportionally(): void
    {
        $el = $this->element('<aixm:Curve '.self::NS.' srsName="urn:ogc:def:crs:EPSG::4326" gml:id="c1">
            <gml:segments>
                <gml:ArcByCenterPoint numArc="1">
                    <gml:pos>50.0 10.0</gml:pos>
                    <gml:radius uom="M">5000</gml:radius>
                    <gml:startAngle uom="deg">0</gml:startAngle>
                    <gml:endAngle uom="deg">90</gml:endAngle>
                </gml:ArcByCenterPoint>
            </gml:segments>
        </aixm:Curve>');

        $result = (new GmlGeometryParser)->parse($el);

        // 90/360 of 64 segments => 16 segments => 17 points => 16 commas
        $this->assertSame(16, substr_count($result['wkt'], ','));
    }

    public function test_arc_center_via_point_property_reference_is_supported(): void
    {
        $el = $this->element('<aixm:Curve '.self::NS.' srsName="urn:ogc:def:crs:EPSG::4326" gml:id="c1">
            <gml:segments>
                <gml:CircleByCenterPoint numArc="1">
                    <gml:pointProperty>
                        <aixm:Point gml:id="p1">
                            <gml:pos>50.0 10.0</gml:pos>
                        </aixm:Point>
                    </gml:pointProperty>
                    <gml:radius uom="[nmi_i]">2.7</gml:radius>
                </gml:CircleByCenterPoint>
            </gml:segments>
        </aixm:Curve>');

        $result = (new GmlGeometryParser)->parse($el);

        $this->assertSame('LineString', $result['geometry_type']);
    }

    public function test_crs84_coordinates_are_not_axis_swapped(): void
    {
        $el = $this->element('<aixm:ElevatedPoint '.self::NS.' srsName="urn:ogc:def:crs:OGC:1.3:CRS84" gml:id="p1">
            <gml:pos>-32.919999999 52.618333333</gml:pos>
        </aixm:ElevatedPoint>');

        $result = (new GmlGeometryParser)->parse($el);

        $this->assertSame('POINT(-32.919999999 52.618333333)', $result['wkt']);
    }

    public function test_unsupported_crs_returns_null(): void
    {
        $el = $this->element('<aixm:ElevatedPoint '.self::NS.' srsName="urn:ogc:def:crs:EPSG::25832" gml:id="p1">
            <gml:pos>52.618333333 -32.919999999</gml:pos>
        </aixm:ElevatedPoint>');

        $result = (new GmlGeometryParser)->parse($el);

        $this->assertNull($result);
    }

    #[DataProvider('lat_lon_crs_identifier_forms')]
    public function test_recognizes_lat_lon_crs_in_various_identifier_forms(string $srsName): void
    {
        $el = $this->element('<aixm:ElevatedPoint '.self::NS.' srsName="'.$srsName.'" gml:id="p1">
            <gml:pos>52.618333333 -32.919999999</gml:pos>
        </aixm:ElevatedPoint>');

        $result = (new GmlGeometryParser)->parse($el);

        $this->assertSame('POINT(-32.919999999 52.618333333)', $result['wkt']);
    }

    public static function lat_lon_crs_identifier_forms(): array
    {
        return [
            'urn form' => ['urn:ogc:def:crs:EPSG::4326'],
            'bare authority:code form' => ['EPSG:4326'],
            'url form' => ['http://www.opengis.net/def/crs/EPSG/0/4326'],
            'another lat,lon geographic CRS (ETRS89)' => ['urn:ogc:def:crs:EPSG::4258'],
        ];
    }

    #[DataProvider('lon_lat_crs_identifier_forms')]
    public function test_recognizes_lon_lat_crs_in_various_identifier_forms(string $srsName): void
    {
        $el = $this->element('<aixm:ElevatedPoint '.self::NS.' srsName="'.$srsName.'" gml:id="p1">
            <gml:pos>-32.919999999 52.618333333</gml:pos>
        </aixm:ElevatedPoint>');

        $result = (new GmlGeometryParser)->parse($el);

        $this->assertSame('POINT(-32.919999999 52.618333333)', $result['wkt']);
    }

    public static function lon_lat_crs_identifier_forms(): array
    {
        return [
            'urn form' => ['urn:ogc:def:crs:OGC:1.3:CRS84'],
            'bare authority:code form' => ['CRS:84'],
            'url form' => ['http://www.opengis.net/def/crs/OGC/1.3/CRS84'],
        ];
    }

    public function test_unrecognized_projected_crs_returns_null(): void
    {
        // EPSG:3857 (Web Mercator) is easting,northing in meters, not lat/lon
        // at all - must not be guessed at, just skipped.
        $el = $this->element('<aixm:ElevatedPoint '.self::NS.' srsName="urn:ogc:def:crs:EPSG::3857" gml:id="p1">
            <gml:pos>52.618333333 -32.919999999</gml:pos>
        </aixm:ElevatedPoint>');

        $result = (new GmlGeometryParser)->parse($el);

        $this->assertNull($result);
    }

    public function test_unknown_curve_segment_is_skipped_not_fatal(): void
    {
        $el = $this->element('<aixm:Curve '.self::NS.' srsName="urn:ogc:def:crs:EPSG::4326" gml:id="c1">
            <gml:segments>
                <gml:CubicSpline>
                    <gml:posList>0 0 1 1</gml:posList>
                </gml:CubicSpline>
            </gml:segments>
        </aixm:Curve>');

        $result = (new GmlGeometryParser)->parse($el);

        $this->assertNull($result);
    }
}
