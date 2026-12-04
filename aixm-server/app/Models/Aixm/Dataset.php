<?php

namespace App\Models\Aixm;

use App\Enums\ParseStatus;
use App\Models\AixmGraphModel;
use App\Models\Auth\User;
use App\Services\Aixm\Geometry\GmlGeometryParser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use XMLReader;
use SimpleXMLElement;

class Dataset extends AixmGraphModel
{
    public $searchable = ['name', 'filename', 'description'];

    public $sortable = [
        'name' => 'name',
        'filename' => 'filename',
        'description' => 'description',
        'datasetFeaturesCount' => 'dataset_features_count',
        // sorting by a related model's column needs a join - guard the select so it stays
        // qualified (datasets.*) rather than widening into the joined table's own columns
        'user' => static function (Builder $query, string $direction) {
            if (is_null($query->getQuery()->columns)) {
                $query->select('datasets.*');
            }
            $query->leftJoin('users', 'users.id', '=', 'datasets.user_id')
                ->orderByRaw('COALESCE(users.display_name, users.email) ' . $direction);
        },
        'datasetStatus' => static function (Builder $query, string $direction) {
            if (is_null($query->getQuery()->columns)) {
                $query->select('datasets.*');
            }
            $query->leftJoin('dataset_statuses', static function ($join) {
                $join->on('dataset_statuses.dataset_id', '=', 'datasets.id')
                    ->whereRaw('dataset_statuses.id = (select max(ds2.id) from dataset_statuses ds2 where ds2.dataset_id = datasets.id)');
            })->orderBy('dataset_statuses.status', $direction);
        },
    ];
    protected $withCount = ['dataset_features'];
    public static $XmlFilesFolder = 'datasets';
    public static $FeatureParentTagName = 'hasMember';

    private ?GmlGeometryParser $geometryParser = null;

    /** @var int[] cycle guard for resolveAirspaceFeatureGeometry() */
    private array $geometryResolutionStack = [];


    ##################################################################################
    # Relations
    ##################################################################################
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function dataset_features()
    {
        return $this->hasMany(DatasetFeature::class);
    }

    public function dataset_status()
    {
        return $this->hasOne(DatasetStatus::class)->latest('id');
    }

    public function dataset_statuses()
    {
        return $this->hasMany(DatasetStatus::class);
    }

    ##################################################################################
    # Scopes
    ##################################################################################
    protected function scopeByUser(Builder $builder)
    {
        // get user this way for public routes
        $user = Auth::guard('api')->user();
        if ($user) {
            if ($user->isAdmin()) {
                // all datasets
                return $builder;
            } else {
                // user's and public datasets
                return $builder
                    ->where('user_id', '=', $user->id)
                    ->orWhere('user_id', '=', 0);
            }
        } else {
            // public datasets
            return $builder->where('user_id', '=', 0);
        }
    }

    ##################################################################################
    # Functions
    ##################################################################################
    public function getPath() {
        return self::$XmlFilesFolder . DIRECTORY_SEPARATOR . $this->path;
    }

    public function getPathWithFileName() {
        return self::$XmlFilesFolder . DIRECTORY_SEPARATOR . $this->path . DIRECTORY_SEPARATOR . $this->filename;
    }

    public static function getNewFileSubFolder() {
        $now = Date::today();
        return $now->format('Y') . DIRECTORY_SEPARATOR .
            $now->format('m') . DIRECTORY_SEPARATOR .
            $now->format('d');
    }

    public function setStatus(ParseStatus $status, string $message = '') {
        $this->dataset_statuses()->create([
            'status' => $status,
            'message' => $message
        ]);
    }

    public function parse(bool $validate = false) {
        $start = microtime(true);
        Log::channel('stderr')->info('Start parsing dataset ' . $this->name);
        $this->dataset_features()->delete();

        $reader = new XMLReader();
        $reader->open(Storage::disk('private')->path($this->getPathWithFileName()));

        if ($validate) {
            $this->setStatus(ParseStatus::VALIDATING);
            Log::channel('stderr')->info('Validating dataset ' . $this->name);
            $schema = $reader->setSchema(Storage::disk('private')->path('xsd/aixm_5_1_1_xsd/message/AIXM_BasicMessage.xsd'));
        }

        try {
            $this->setStatus(ParseStatus::PARSING);
            // reach first feature
            while ($reader->read() && $reader->localName != self::$FeatureParentTagName) {;}
            // loop features
            while ($reader->localName == self::$FeatureParentTagName) {
                $element = new SimpleXMLElement($reader->readInnerXml());
                $feature = Feature::getFeature($element->getName());
                if ($feature?->type === 'feature') {
                    // Log::channel('stderr')->info('Read feature: ' . $name);
                    $this->parseDatasetFeature($this, $feature, $element);
                }
                $reader->next(self::$FeatureParentTagName);
                unset($element);
            }
            $reader->close();
        } catch (\Exception $exception) {
            Log::channel('stderr')->error('Error parsing dataset ' . $this->name);
            Log::channel('stderr')->error($exception->getMessage());
            $this->setStatus(ParseStatus::ERROR, $exception->getMessage());
            return;
        }

        // update broken references
        $this->updateBrokenReferences();
        $this->updateDatasetFeatureGeometries();
        Log::channel('stderr')->info('Parsed ' . $this->dataset_features()->count() .
            ' features in ' . intval(round(1000 * (microtime(true) - $start))) . ' ms');
        $this->setStatus(ParseStatus::OK);

    }

    private function parseDatasetFeature($dataset, $feature, $element) {
        //Log::channel('stderr')->info('Feature: ' . $feature->name . ': ' . strval($element));
        $ns = array_keys($element->getNameSpaces())[0];
        $dataset_feature = $dataset->dataset_features()->create([
            'feature_id' => $feature->id,
            'gml_id_value' => strval($element->attributes('gml', true)->id),
            'gml_identifier_value' => strval($element->xpath('gml:identifier')[0])
        ]);
        // root feature with timeSlice
        $timeSlices = $element->xpath( $ns . ':timeSlice/'. $ns . ':' . $element->getName() . 'TimeSlice');
        if (sizeof($timeSlices) > 0) {
            $feature_node = $timeSlices[0];
            // save properties
            foreach ($feature->properties as $property) {
                if ($property->ref_feature?->type === 'choice') {
                    // properties with partly name equality
                    // choices -> property name from the beginning to "_"
                    $props = $feature_node->xpath('//' . $ns . ':*[starts-with(local-name(), "' . $property->name . '_")]');
                } else {
                    // properties with exact name equality
                    $props = $feature_node->xpath($ns . ':' . $property->name);
                }
                foreach ($props as $p) {
                    $this->parseDatasetFeatureProperty($dataset_feature, $property, $p, $ns);
                }
            }
            // parse Event extension
            $feature_node->registerXPathNamespace('event','http://www.aixm.aero/schema/5.1.1/event');
            $eventNodes = $feature_node->xpath($ns . ':extension/event:' . $feature->name . 'Extension/event:theEvent');
            //Log::channel('stderr')->info('Event Nodes: ' . strval($eventNodes));
            $eventProperty = Property::getProperty('theEvent');
            foreach ($eventNodes as $en) {
                //Log::channel('stderr')->info('Event Node: ' . $en->getName() . ': ' . $en->asXML());
                $this->parseDatasetFeatureProperty($dataset_feature, $eventProperty, $en, 'event');
            }
        }
    }

    private function parseDatasetFeatureProperty($dataset_feature, $property, $node, $ns, $parent_dataset_feature_property_id=0) {
        //Log::channel('stderr')->info('Property: ' .$property->id . ' - ' . $property->name);
        //Log::channel('stderr')->info('Property: ' .$node->getName() . ': ' . strval($node));
        $value = strval($node);
        $xlink_href = '';
        $xlink_href_type = '';
        if ($property->is_xlink) {
            $xlink = strval($node->attributes('xlink', true)->href);
            $xlink_arr = preg_split('/[:.]+/', $xlink);
            $xlink_href = array_pop($xlink_arr);
            $xlink_href_type = str_replace($xlink_href, '', $xlink);
        }
        $dataset_feature_property = $dataset_feature->dataset_feature_properties()->create([
            'parent_id' => $parent_dataset_feature_property_id,
            'property_id' => $property->id,
            'gml_id_value' => strval($node->attributes('gml', true)->id),
            'xlink_href_type' => $xlink_href_type,
            'xlink_href' => $xlink_href,
            'value' => $value,
            'uom' => $node->attributes()->uom ? strval($node->attributes()->uom) : null
        ]);

        // GML geometry carried on this property (ElevatedPoint/Curve/Surface/...):
        // the property node wraps one instance of its ref_feature, named after it
        // (e.g. <aixm:ARP><aixm:ElevatedPoint>...) - descend into that carrier node first
        if (GmlGeometryParser::isCarrier($property->ref_feature?->name)) {
            $carrierNodes = $node->xpath('./' . $ns . ':' . $property->ref_feature->name);
            if (! empty($carrierNodes)) {
                $geometry = $this->geometryParser()->parse($carrierNodes[0]);
                if ($geometry) {
                    DB::statement(
                        'UPDATE dataset_feature_properties SET geometry = ST_MakeValid(ST_GeomFromText(?, 4326)), geometry_type = ? WHERE id = ?',
                        [$geometry['wkt'], $geometry['geometry_type'], $dataset_feature_property->id]
                    );
                }
            }
        }

        // check if property has child feature/ object
        if ($property->ref_feature_id) {
            $feature = Feature::find($property->ref_feature_id);
            foreach ($feature->properties as $prop) {
                if ($prop->ref_feature?->type === 'choice') {
                    // properties with partly name equality
                    $pr = $node->xpath('.//' . $ns . ':*[starts-with(local-name(), "' . $prop->name . '_")]');
                } else {
                    // properties with exact name equality
                    $pr = $node->xpath('.//' . $ns . ':' . $prop->name);
                }
                foreach ($pr as $p) {
                    $this->parseDatasetFeatureProperty($dataset_feature, $prop, $p, $ns, $dataset_feature_property->id);
                }
            }
        }
    }

    private function geometryParser(): GmlGeometryParser {
        return $this->geometryParser ??= new GmlGeometryParser();
    }

    /**
     * Denormalizes one representative geometry per feature onto
     * dataset_features.geometry. Two passes:
     *  1. A fast bulk ST_Union of every property geometry under a feature -
     *     correct as-is for ordinary (non-Airspace) features.
     *  2. A targeted, per-feature re-combination for Airspace features that
     *     carry aixm:geometryComponent structure, which (a) respects each
     *     component's operation (BASE/UNION/SUBTR/INTERS) + operationSequence
     *     instead of blindly unioning everything, and (b) resolves
     *     aixm:contributorAirspace xlink:href references to another
     *     feature's own (possibly itself just-resolved) geometry - some
     *     real-world Airspaces carry no inline geometry at all, only
     *     contributor references.
     */
    private function updateDatasetFeatureGeometries() {
        DB::statement("
        UPDATE dataset_features df
            SET geometry = agg.geom,
                geometry_type = regexp_replace(ST_GeometryType(agg.geom), '^ST_', '')
            FROM (
                SELECT dataset_feature_id, ST_Union(geometry) AS geom
                FROM dataset_feature_properties
                WHERE geometry IS NOT NULL
                  AND dataset_feature_id IN (SELECT id FROM dataset_features WHERE dataset_id=?)
                GROUP BY dataset_feature_id
            ) agg
            WHERE df.id = agg.dataset_feature_id;
        ", [$this->id]);

        $airspaceFeatureIds = DB::table('dataset_feature_properties as dfp')
            ->join('properties as p', 'p.id', '=', 'dfp.property_id')
            ->whereIn('dfp.dataset_feature_id', $this->dataset_features()->pluck('id'))
            ->where('p.name', 'geometryComponent')
            ->distinct()
            ->pluck('dfp.dataset_feature_id');

        $this->geometryResolutionStack = [];
        foreach ($airspaceFeatureIds as $id) {
            $this->resolveAirspaceFeatureGeometry((int) $id);
        }
    }

    /**
     * Recombines one Airspace feature's geometry from its geometryComponent
     * list, applying real operation semantics instead of a blind union.
     * Recurses into contributorAirspace references (with a cycle guard),
     * so arbitrarily-chained contributor airspaces resolve regardless of the
     * order features were parsed in. Returns the resulting WKT (also written
     * to dataset_features), or the feature's already-bulk-unioned geometry
     * if it isn't an Airspace-with-components after all.
     */
    private function resolveAirspaceFeatureGeometry(int $datasetFeatureId): ?string {
        if (in_array($datasetFeatureId, $this->geometryResolutionStack, true)) {
            // circular contributorAirspace reference - fall back to whatever
            // the bulk union pass already set, rather than looping forever
            return DB::table('dataset_features')->where('id', $datasetFeatureId)
                ->selectRaw('ST_AsText(geometry) AS wkt')->value('wkt');
        }

        $datasetId = DB::table('dataset_features')->where('id', $datasetFeatureId)->value('dataset_id');
        if ($datasetId === null) {
            return null;
        }

        $this->geometryResolutionStack[] = $datasetFeatureId;
        $wkt = $this->computeAirspaceGeometryComponents($datasetFeatureId, $datasetId);
        array_pop($this->geometryResolutionStack);

        if ($wkt !== null) {
            DB::statement(
                "UPDATE dataset_features SET geometry = ST_MakeValid(ST_GeomFromText(?, 4326)),
                    geometry_type = regexp_replace(ST_GeometryType(ST_GeomFromText(?, 4326)), '^ST_', '')
                 WHERE id = ?",
                [$wkt, $wkt, $datasetFeatureId]
            );
        }

        return $wkt;
    }

    private function computeAirspaceGeometryComponents(int $datasetFeatureId, int $datasetId): ?string {
        $componentIds = $this->childPropertiesQuery($datasetId, 'dataset_feature_id', $datasetFeatureId, 'geometryComponent')
            ->orderBy('dfp.id')
            ->pluck('dfp.id');

        if ($componentIds->isEmpty()) {
            return null;
        }

        // batch-fetch every component's operation/operationSequence/theAirspaceVolume children in
        // one query instead of 3 queries per component (meaningful for airspaces with many components)
        $childRows = DB::table('dataset_feature_properties as dfp')
            ->join('properties as p', 'p.id', '=', 'dfp.property_id')
            ->join('dataset_features as df', 'df.id', '=', 'dfp.dataset_feature_id')
            ->whereIn('dfp.parent_id', $componentIds)
            ->where('df.dataset_id', $datasetId)
            ->whereIn('p.name', ['operation', 'operationSequence', 'theAirspaceVolume'])
            ->get(['dfp.id', 'dfp.parent_id', 'dfp.value', 'p.name']);
        $childrenByComponent = $childRows->groupBy('parent_id');

        $ordered = [];
        foreach ($componentIds as $index => $componentId) {
            $children = $childrenByComponent->get($componentId, collect());
            $operationRow = $children->firstWhere('name', 'operation');
            $sequenceRow = $children->firstWhere('name', 'operationSequence');
            $volumeRow = $children->firstWhere('name', 'theAirspaceVolume');

            $operation = strtoupper($operationRow ? trim((string) $operationRow->value) : 'BASE');
            $sequenceRaw = $sequenceRow ? trim((string) $sequenceRow->value) : null;
            $sequence = ($sequenceRaw !== null && is_numeric($sequenceRaw)) ? (int) $sequenceRaw : $index;

            $volumeRowId = $volumeRow?->id;
            $geometryWkt = $volumeRowId ? $this->componentGeometryWkt((int) $volumeRowId, $datasetId) : null;
            if ($geometryWkt === null) {
                continue;
            }
            $ordered[] = ['sequence' => $sequence, 'operation' => $operation, 'wkt' => $geometryWkt];
        }

        if (empty($ordered)) {
            return null;
        }

        usort($ordered, fn ($a, $b) => $a['sequence'] <=> $b['sequence']);

        $result = null;
        foreach ($ordered as $component) {
            if ($result === null) {
                // first component seeds the result regardless of its own
                // operation code (expected to be BASE, but don't assume)
                $result = $component['wkt'];
                continue;
            }
            $fn = match ($component['operation']) {
                'SUBTR' => 'ST_Difference',
                'INTERS' => 'ST_Intersection',
                default => 'ST_Union', // BASE (repeated) / UNION
            };
            $result = DB::selectOne(
                "SELECT ST_AsText({$fn}(ST_GeomFromText(?, 4326), ST_GeomFromText(?, 4326))) AS wkt",
                [$result, $component['wkt']]
            )->wkt;
        }

        return $result;
    }

    /**
     * All geometry contributing to one AirspaceVolume: its own inline
     * horizontalProjection/centreline geometry (if any), unioned with its
     * contributorAirspace's resolved geometry (if any) - some volumes carry
     * only one of the two, some carry both. A centreline paired with a width
     * (corridor airspace, e.g. an ATS route) is buffered into its actual
     * polygon extent rather than kept as a bare line.
     */
    private function componentGeometryWkt(int $volumeRowId, int $datasetId): ?string {
        $inlineRows = $this->childPropertiesQuery($datasetId, 'parent_id', $volumeRowId)
            ->whereNotNull('dfp.geometry')
            ->selectRaw('p.name, ST_AsText(dfp.geometry) AS wkt')
            ->get();

        $candidates = [];
        foreach ($inlineRows as $row) {
            if ($row->name === 'centreline') {
                $corridorWidthMeters = $this->corridorWidthMeters($datasetId, $volumeRowId);
                if ($corridorWidthMeters !== null) {
                    $candidates[] = $this->bufferLineStringWkt($row->wkt, $corridorWidthMeters / 2);

                    continue;
                }
            }
            $candidates[] = $row->wkt;
        }

        $contributorRowId = $this->childRowId($datasetId, $volumeRowId, 'contributorAirspace');
        if ($contributorRowId) {
            $xlinkHref = $this->childColumnValue($datasetId, $contributorRowId, 'theAirspace', 'xlink_href');
            if ($xlinkHref) {
                $targetId = DB::table('dataset_features')
                    ->where('dataset_id', $datasetId)
                    ->where('gml_identifier_value', $xlinkHref)
                    ->value('id');
                if ($targetId) {
                    $contributorWkt = $this->resolveContributorGeometry($datasetId, (int) $targetId);
                    if ($contributorWkt) {
                        $candidates[] = $contributorWkt;
                    }
                }
            }
        }

        if (empty($candidates)) {
            return null;
        }
        if (count($candidates) === 1) {
            return $candidates[0];
        }

        $wkt = array_shift($candidates);
        foreach ($candidates as $candidate) {
            $wkt = DB::selectOne(
                'SELECT ST_AsText(ST_Union(ST_GeomFromText(?, 4326), ST_GeomFromText(?, 4326))) AS wkt',
                [$wkt, $candidate]
            )->wkt;
        }

        return $wkt;
    }

    /**
     * Geometry for a contributorAirspace xlink target: if the target is
     * itself an Airspace-with-components, fully resolve it first (handles
     * arbitrarily-chained contributor references); otherwise its geometry
     * is already correct from the bulk union pass.
     */
    private function resolveContributorGeometry(int $datasetId, int $targetFeatureId): ?string {
        $hasComponents = $this->childPropertiesQuery($datasetId, 'dataset_feature_id', $targetFeatureId, 'geometryComponent')
            ->exists();

        if ($hasComponents) {
            $resolved = $this->resolveAirspaceFeatureGeometry($targetFeatureId);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        return DB::table('dataset_features')->where('id', $targetFeatureId)
            ->selectRaw('ST_AsText(geometry) AS wkt')->value('wkt');
    }

    /**
     * A centreline's sibling "width" property (under the same AirspaceVolume),
     * converted to meters - null if absent, so the centreline stays a bare
     * LineString for routes that genuinely have no width.
     */
    private function corridorWidthMeters(int $datasetId, int $volumeRowId): ?float {
        $row = $this->childPropertiesQuery($datasetId, 'parent_id', $volumeRowId, 'width')
            ->first(['dfp.value', 'dfp.uom']);

        if (! $row || ! is_numeric($row->value)) {
            return null;
        }

        return ((float) $row->value) * GmlGeometryParser::uomToMeters($row->uom ?? 'M');
    }

    /**
     * Buffers a LineString WKT by $halfWidthMeters on each side (flat end
     * caps, matching a corridor's real extent rather than rounded ends),
     * using a geography cast so the buffer distance is true real-world
     * meters regardless of latitude.
     */
    private function bufferLineStringWkt(string $lineStringWkt, float $halfWidthMeters): string {
        return DB::selectOne(
            "SELECT ST_AsText(
                ST_Buffer(ST_GeomFromText(?, 4326)::geography, ?, 'endcap=flat')::geometry
            ) AS wkt",
            [$lineStringWkt, $halfWidthMeters]
        )->wkt;
    }

    /**
     * Base query for a dataset_feature_properties row (joined to its property
     * name and scoped to the owning dataset_feature's dataset_id), reused by
     * every lookup below to avoid duplicating the same join/scope and to
     * guard against cross-dataset id collisions.
     */
    private function childPropertiesQuery(int $datasetId, string $column, int $id, ?string $propertyName = null) {
        $query = DB::table('dataset_feature_properties as dfp')
            ->join('properties as p', 'p.id', '=', 'dfp.property_id')
            ->join('dataset_features as df', 'df.id', '=', 'dfp.dataset_feature_id')
            ->where("dfp.$column", $id)
            ->where('df.dataset_id', $datasetId);

        if ($propertyName !== null) {
            $query->where('p.name', $propertyName);
        }

        return $query;
    }

    private function childColumnValue(int $datasetId, int $parentId, string $propertyName, string $column): ?string {
        return $this->childPropertiesQuery($datasetId, 'parent_id', $parentId, $propertyName)->value("dfp.$column");
    }

    private function childRowId(int $datasetId, int $parentId, string $propertyName): ?int {
        $id = $this->childPropertiesQuery($datasetId, 'parent_id', $parentId, $propertyName)->value('dfp.id');

        return $id !== null ? (int) $id : null;
    }

    private function childScalarValue(int $datasetId, int $parentId, string $propertyName): ?string {
        $value = $this->childColumnValue($datasetId, $parentId, $propertyName, 'value');

        return $value !== null ? trim($value) : null;
    }

    private function updateBrokenReferences() {
        /**
         * UPDATE dataset_feature_properties SET is_broken=true
         * WHERE dataset_feature_id IN (SELECT id FROM dataset_features WHERE dataset_id=2)
         * AND xlink_href<>''
         * AND xlink_href NOT IN (SELECT gml_identifier_value FROM dataset_features WHERE dataset_id=2);
         */
        DB::statement("
        UPDATE dataset_feature_properties SET is_broken=true
            WHERE dataset_feature_id IN (SELECT id FROM dataset_features WHERE dataset_id=?)
              AND xlink_href<>''
              AND xlink_href NOT IN (SELECT gml_identifier_value FROM dataset_features WHERE dataset_id=?);
        ", [$this->id, $this->id]);
    }
}
