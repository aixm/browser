<?php

namespace App\Http\Controllers\Aixm;

use App\Http\Controllers\Controller;
use App\Http\Resources\Aixm\DatasetFeatureListResource;
use App\Http\Resources\Aixm\DatasetFeatureResource;
use App\Models\Aixm\DatasetFeature;
use App\Models\Aixm\Feature;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DatasetFeatureController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $datasetFeatures = DatasetFeature::search();
        if ($request->dataset) {
            $datasetFeatures = $datasetFeatures->where('dataset_id', $request->dataset);
        }
        $datasetFeatures = $this->applyBboxFilter($datasetFeatures, $request);
        $datasetFeatures = $datasetFeatures->paginate();
        return $this->successResponse(DatasetFeatureResource::collection($datasetFeatures));
    }

    /**
     * Restrict a DatasetFeature query to features whose denormalized geometry
     * intersects the viewport given via ?bbox=minLon,minLat,maxLon,maxLat.
     */
    private function applyBboxFilter($query, Request $request)
    {
        if (! $request->bbox) {
            return $query;
        }
        $parts = array_map('trim', explode(',', $request->bbox));
        if (count($parts) !== 4 || ! empty(array_filter($parts, fn ($p) => ! is_numeric($p)))) {
            abort(422, 'Invalid bbox parameter - expected minLon,minLat,maxLon,maxLat');
        }
        [$minLon, $minLat, $maxLon, $maxLat] = array_map('floatval', $parts);

        return $query->whereRaw(
            'ST_Intersects(geometry, ST_MakeEnvelope(?, ?, ?, ?, 4326))',
            [$minLon, $minLat, $maxLon, $maxLat]
        );
    }


    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(DatasetFeature $datasetFeature)
    {
        return $this->successResponse(DatasetFeatureResource::make($datasetFeature));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, DatasetFeature $datasetFeature)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(DatasetFeature $datasetFeature)
    {
        //
    }

    public function list(Request $request)
    {
        // get Feature searchable fields for relation sub query
        $f = new Feature();
        $fields = $f->searchable;

        $features = DatasetFeature::query()
            ->select(['feature_id', DB::raw('features.order AS order'), DB::raw('COUNT(feature_id) AS count')])
            ->leftJoin('features', 'features.id', '=', 'dataset_features.feature_id')
            ->whereHas('feature', function ($query) use ($request, $fields) {
                if ($request->search) {
                    $search = Str::of($request->search);
                    $count = count($fields);
                    for ($i = 0; $i < $count; $i++) {
                        if ($i == 0) {
                            $query->where($fields[$i], 'ilike', "%" . $search . "%");
                        } else {
                            $query->orWhere($fields[$i], 'ilike', "%" . $search . "%");
                        }
                    }
                }
            })
            ->where(function ($query) use ($request) {
                $query->where('dataset_id', $request->dataset);
                if ($request->datasets) {
                    $query->orWhereIn('dataset_id', explode(',',$request->datasets));
                }
            })
            ->groupBy(['feature_id', 'order'])
            ->orderBy('order')
            ->paginate();

        return $this->successResponse(DatasetFeatureListResource::collection($features));
    }

    public function features(Request $request)
    {
        $datasetFeatures = DatasetFeature::search()
            ->where(function ($query) use ($request) {
                $query->where('dataset_id', $request->dataset);
                if ($request->datasets) {
                    $query->orWhereIn('dataset_id', explode(',',$request->datasets));
                }
            })
            ->where([
                ['feature_id', '=', $request->feature]
            ])
            ->orWhereHas('dataset_feature_properties', function ($query) use ($request) {
                if ($request->search) {
                    $search = Str::of($request->search);
                    $query->where('value', 'ilike', "%" . $search . "%");
                }
            })
            ->where(function ($query) use ($request) {
                $query->where('dataset_id', $request->dataset);
                if ($request->datasets) {
                    $query->orWhereIn('dataset_id', explode(',',$request->datasets));
                }
            })
            ->where([
                ['feature_id', '=', $request->feature]
            ]);
        $datasetFeatures = $this->applyBboxFilter($datasetFeatures, $request)->paginate();
        return $this->successResponse(DatasetFeatureResource::collection($datasetFeatures));
    }

    /**
     * GeoJSON FeatureCollection, filtered like index()/features() (dataset,
     * datasets, feature, bbox), for direct consumption by a map client.
     */
    public function geojson(Request $request)
    {
        $datasetFeatures = DatasetFeature::query()->whereNotNull('geometry');
        if ($request->dataset) {
            $datasetFeatures->where('dataset_id', $request->dataset);
        }
        if ($request->datasets) {
            $datasetFeatures->whereIn('dataset_id', explode(',', $request->datasets));
        }
        if ($request->feature) {
            $datasetFeatures->where('feature_id', $request->feature);
        }
        $datasetFeatures = $this->applyBboxFilter($datasetFeatures, $request)->get();

        return $this->successResponse([
            'type' => 'FeatureCollection',
            'features' => $datasetFeatures->map(fn (DatasetFeature $f) => [
                'type' => 'Feature',
                'properties' => [
                    'id' => $f->id,
                    'feature_id' => $f->feature_id,
                    'gml_identifier_value' => $f->gml_identifier_value,
                ],
                'geometry' => $f->geometry,
            ]),
        ]);
    }

    /**
     * GeoJSON for an entire dataset, split into one FeatureCollection "layer"
     * per feature type, each feature carrying its full set of top-level AIXM
     * properties (not just the minimal id/feature_id/gml_identifier_value).
     */
    public function datasetGeojson(Request $request)
    {
        $datasetFeatures = DatasetFeature::where('dataset_id', $request->dataset)
            ->whereNotNull('geometry')
            ->with('feature');
        $datasetFeatures = $this->applyBboxFilter($datasetFeatures, $request)->get();

        $propertiesByFeature = $this->loadFlatProperties($datasetFeatures->pluck('id'));

        $layers = [];
        foreach ($datasetFeatures as $f) {
            $layerName = $f->feature->name ?? 'Unknown';
            $layers[$layerName] ??= ['type' => 'FeatureCollection', 'features' => []];
            $layers[$layerName]['features'][] = [
                'type' => 'Feature',
                'properties' => $this->buildGeoJsonProperties($f, $propertiesByFeature),
                'geometry' => $f->geometry,
            ];
        }

        return $this->successResponse($layers);
    }

    /**
     * GeoJSON FeatureCollection for a single feature type within a dataset,
     * with full properties (see datasetGeojson()).
     */
    public function featureGeojson(Request $request)
    {
        $datasetFeatures = DatasetFeature::where('dataset_id', $request->dataset)
            ->where('feature_id', $request->feature)
            ->whereNotNull('geometry');
        $datasetFeatures = $this->applyBboxFilter($datasetFeatures, $request)->get();

        $propertiesByFeature = $this->loadFlatProperties($datasetFeatures->pluck('id'));

        return $this->successResponse([
            'type' => 'FeatureCollection',
            'features' => $datasetFeatures->map(fn (DatasetFeature $f) => [
                'type' => 'Feature',
                'properties' => $this->buildGeoJsonProperties($f, $propertiesByFeature),
                'geometry' => $f->geometry,
            ]),
        ]);
    }

    /**
     * Bulk-loads top-level (parent_id = 0) property name/value pairs for the
     * given dataset_feature ids, grouped by dataset_feature_id - avoids N+1
     * queries when building full GeoJSON properties for many features.
     */
    private function loadFlatProperties($datasetFeatureIds)
    {
        return DB::table('dataset_feature_properties as dfp')
            ->join('properties as p', 'p.id', '=', 'dfp.property_id')
            ->whereIn('dfp.dataset_feature_id', $datasetFeatureIds)
            ->where('dfp.parent_id', 0)
            ->select('dfp.dataset_feature_id', 'p.name', 'dfp.value', 'dfp.uom')
            ->get()
            ->groupBy('dataset_feature_id');
    }

    /**
     * Flattens a DatasetFeature's top-level property values into a plain
     * GeoJSON "properties" object, keyed by property name. A property
     * occurring more than once (e.g. a repeated choice property) collects
     * into an array of values.
     */
    private function buildGeoJsonProperties(DatasetFeature $f, $propertiesByFeature): array
    {
        $properties = [
            'id' => $f->id,
            'feature_id' => $f->feature_id,
            'gml_id_value' => $f->gml_id_value,
            'gml_identifier_value' => $f->gml_identifier_value,
        ];

        foreach ($propertiesByFeature->get($f->id, collect()) as $row) {
            // properties wrapping a nested object (e.g. "ARP" -> ElevatedPoint)
            // have no scalar text of their own - strval() on them returns just
            // the whitespace between their child tags. Skip those; the useful
            // data they carry (geometry, sub-properties) is exposed elsewhere.
            $value = trim((string) $row->value);
            if ($value === '') {
                continue;
            }
            if (array_key_exists($row->name, $properties) && is_array($properties[$row->name])) {
                $properties[$row->name][] = $value;
            } elseif (array_key_exists($row->name, $properties)) {
                $properties[$row->name] = [$properties[$row->name], $value];
            } else {
                $properties[$row->name] = $value;
                // exposed alongside the value so the client can render e.g. "120 KT" for
                // a "measure"-formatted tooltip row - only set for the row's first
                // occurrence, repeated/choice properties don't carry a single unit anyway
                if (! empty($row->uom)) {
                    $properties[$row->name . 'Uom'] = $row->uom;
                }
            }
        }

        return $properties;
    }

    public function reference_to(DatasetFeature $datasetFeature)
    {
        $features = DatasetFeature::where('dataset_id',$datasetFeature->dataset_id)
            ->whereIn('gml_identifier_value', $datasetFeature->dataset_feature_properties()
                ->where([
                    ['xlink_href', '<>',''],
                    ['xlink_href', '<>',$datasetFeature->gml_identifier_value]
                ])->pluck('xlink_href')
            )->paginate();
        return $this->successResponse(DatasetFeatureResource::collection($features));
    }

    public function referenced_by(DatasetFeature $datasetFeature)
    {
        $features = DatasetFeature::whereHas('dataset_feature_properties', function ($query) use ($datasetFeature) {
            $query->where('xlink_href', '=', $datasetFeature->gml_identifier_value);
        })->paginate();
        return $this->successResponse(DatasetFeatureResource::collection($features));
    }
}
