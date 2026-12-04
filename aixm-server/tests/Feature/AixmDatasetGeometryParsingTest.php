<?php

namespace Tests\Feature;

use App\Models\Aixm\Dataset;
use App\Models\Aixm\DatasetFeature;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AixmDatasetGeometryParsingTest extends TestCase
{
    private ?Dataset $dataset = null;

    protected function tearDown(): void
    {
        $this->dataset?->delete();
        parent::tearDown();
    }

    private function parseDonlonSample(): Dataset
    {
        $this->dataset = Dataset::create([
            'name' => 'GmlGeometryParsingTest-Donlon',
            'filename' => 'Donlon.xml',
            'content_type' => 'application/xml',
            'path' => 'samples',
            'description' => 'temporary dataset for geometry parsing test',
        ]);
        $this->dataset->parse();

        return $this->dataset;
    }

    public function test_point_feature_gets_point_geometry(): void
    {
        $dataset = $this->parseDonlonSample();

        // the EKCOMBE VOR Navaid feature's own gml:id (its nested ElevatedPoint
        // carrier isn't separately identifiable by gml_id - it has no properties
        // of its own, so only the wrapping feature's row is reliably addressable).
        $navaid = DatasetFeature::where('dataset_id', $dataset->id)
            ->where('gml_id_value', 'uuid.cc271a99-e28c-49e6-86ac-53078e6e59e3')
            ->first();

        $this->assertNotNull($navaid);
        $this->assertSame('Point', $navaid->geometry_type);
        $this->assertEqualsWithDelta(-28.6416666666667, $navaid->geometry->getX(), 1e-6);
        $this->assertEqualsWithDelta(47.1366666666667, $navaid->geometry->getY(), 1e-6);
    }

    public function test_fir_boundary_gets_polygon_geometry(): void
    {
        $dataset = $this->parseDonlonSample();

        // the AMSWELL FIR Airspace feature's own gml:id.
        $fir = DatasetFeature::where('dataset_id', $dataset->id)
            ->where('gml_id_value', 'uuid.f4d5e4d4-d84a-481f-b9e3-b359e42c0dff')
            ->first();

        $this->assertNotNull($fir);
        $this->assertSame('Polygon', $fir->geometry_type);
        $this->assertNotNull($fir->geometry);
    }

    public function test_dataset_features_geometry_is_denormalized_from_properties(): void
    {
        $dataset = $this->parseDonlonSample();

        $withGeometry = DatasetFeature::where('dataset_id', $dataset->id)
            ->whereNotNull('geometry')
            ->count();

        $this->assertGreaterThan(0, $withGeometry);

        $byType = DatasetFeature::where('dataset_id', $dataset->id)
            ->whereNotNull('geometry_type')
            ->selectRaw('geometry_type, count(*) as c')
            ->groupBy('geometry_type')
            ->pluck('c', 'geometry_type');

        $this->assertArrayHasKey('Point', $byType->toArray());
        $this->assertArrayHasKey('Polygon', $byType->toArray());
    }

    public function test_corridor_airspace_buffers_centreline_by_width(): void
    {
        $dataset = $this->parseDonlonSample();

        // ACR001 alert area: a centreline Curve + a 300000 M width, no
        // horizontalProjection at all - should resolve to a buffered Polygon,
        // not the bare centreline LineString.
        $corridor = DatasetFeature::where('dataset_id', $dataset->id)
            ->where('gml_id_value', 'uuid.4fd9f4be-8c65-43f6-b083-3ced9a4b2a7f')
            ->first();

        $this->assertNotNull($corridor);
        $this->assertSame('Polygon', $corridor->geometry_type);

        $areaKm2 = DB::selectOne(
            'SELECT ST_Area(geometry::geography) / 1000000 AS area FROM dataset_features WHERE id = ?',
            [$corridor->id]
        )->area;
        // half-width 150km either side of a long route - expect a large,
        // but not absurd, area (loose bounds, just guards against a
        // regression back to zero-area/LineString or a unit-conversion bug).
        $this->assertGreaterThan(10000, $areaKm2);
        $this->assertLessThan(2000000, $areaKm2);
    }

    public function test_airspace_resolves_contributor_airspace_geometry(): void
    {
        $dataset = $this->parseDonlonSample();

        // this Airspace (own gml:id below) has two geometryComponents, BASE
        // then UNION, and *neither* carries inline horizontalProjection
        // geometry - each only has a contributorAirspace xlink:href to
        // another Airspace's own geometry (0df377fe.../010d8451...). If
        // contributor resolution isn't working, this feature ends up with
        // no geometry at all.
        $airspace = DatasetFeature::where('dataset_id', $dataset->id)
            ->where('gml_id_value', 'uuid.fdaeffb4-6897-41fb-a33d-8861c2e91e69')
            ->first();

        $this->assertNotNull($airspace);
        $this->assertSame('Polygon', $airspace->geometry_type);
        $this->assertNotNull($airspace->geometry);

        $contributor1 = DatasetFeature::where('dataset_id', $dataset->id)
            ->where('gml_identifier_value', '0df377fe-dd53-4d60-b6c4-6546ef31d26b')
            ->first();
        $contributor2 = DatasetFeature::where('dataset_id', $dataset->id)
            ->where('gml_identifier_value', '010d8451-d751-4abb-9c71-f48ad024045b')
            ->first();

        $this->assertNotNull($contributor1);
        $this->assertNotNull($contributor2);
        $this->assertSame('Polygon', $contributor1->geometry_type);
        $this->assertSame('Polygon', $contributor2->geometry_type);
    }

    public function test_reparsing_is_idempotent(): void
    {
        $dataset = $this->parseDonlonSample();
        $firstCount = DatasetFeature::where('dataset_id', $dataset->id)->whereNotNull('geometry')->count();

        $dataset->parse();
        $secondCount = DatasetFeature::where('dataset_id', $dataset->id)->whereNotNull('geometry')->count();

        $this->assertSame($firstCount, $secondCount);
    }
}
