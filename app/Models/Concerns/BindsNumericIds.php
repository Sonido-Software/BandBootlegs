<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\ModelNotFoundException;

/** Makes an id in a URL that can't be one (`/events/abc`) a 404; Postgres errors on comparing it to a bigint. */
trait BindsNumericIds
{
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        $isId = in_array($field ?? $this->getRouteKeyName(), [$this->getKeyName(), $this->getQualifiedKeyName()], true);

        if ($isId && filter_var($value, FILTER_VALIDATE_INT) === false) {
            throw (new ModelNotFoundException)->setModel(static::class, [$value]);
        }

        return parent::resolveRouteBindingQuery($query, $value, $field);
    }
}
