<?php

namespace App\Traits;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Request;

trait Sortable
{
    /**
     * Applies ?sort=<field>&direction=<asc|desc> to the query, field validated against the
     * model's own $sortable map (field => column name, or a Closure for cases - e.g. a sort by
     * a related model's column - that need a join rather than a plain orderBy()).
     */
    public function scopeSort(Builder $query): void
    {
        $field = Request::input('sort');
        if (! $field || ! isset($this->sortable[$field])) {
            return;
        }

        $direction = strtolower((string) Request::input('direction')) === 'desc' ? 'desc' : 'asc';
        $column = $this->sortable[$field];

        if ($column instanceof Closure) {
            $column($query, $direction);
        } else {
            $query->orderBy($column, $direction);
        }
    }
}
