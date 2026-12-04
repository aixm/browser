<?php

namespace App\Models\Aixm;

use App\Models\AixmGraphModel;
use Clickbar\Magellan\Data\Geometries\Geometry;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DatasetFeatureProperty extends AixmGraphModel
{
    protected function casts(): array
    {
        return [
            'geometry' => Geometry::class,
        ];
    }

    ##################################################################################
    # Relations
    ##################################################################################
    public function dataset_feature()
    {
        return $this->belongsTo(DatasetFeature::class);
    }

    public function parent_dataset_property()
    {
        return $this->belongsTo(DatasetFeatureProperty::class, 'parent_id');
    }

    public function property()
    {
        return $this->belongsTo(Property::class);
    }

    ##################################################################################
    # Scopes
    ##################################################################################

    ##################################################################################
    # Functions
    ##################################################################################
}
