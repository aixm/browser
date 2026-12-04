<?php

namespace App\Models\Aixm;

use App\Models\Auth\User;
use Illuminate\Database\Eloquent\Model;

class FeatureStyle extends Model
{
    protected $fillable = [
        'feature_id',
        'user_id',
        'style',
    ];

    protected function casts(): array
    {
        return [
            'style' => 'array',
        ];
    }

    ##################################################################################
    # Relations
    ##################################################################################
    public function feature()
    {
        return $this->belongsTo(Feature::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
