<?php

namespace App\Models\Aixm;

use App\Models\Auth\User;
use Illuminate\Database\Eloquent\Model;

class IconTemplate extends Model
{
    protected $fillable = [
        'key',
        'user_id',
        'is_dynamic',
        'svg',
        'defaults',
    ];

    protected function casts(): array
    {
        return [
            'is_dynamic' => 'boolean',
            'defaults' => 'array',
        ];
    }

    ##################################################################################
    # Relations
    ##################################################################################
    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
