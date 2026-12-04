<?php

namespace App\Http\Resources\Arr;

use App\Http\Resources\BaseJsonResource;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * @property-read array $resource
 */
class ExportFieldGroupArrResource extends BaseJsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param Request $request
     * @return array
     */
    public function toArray(Request $request): array
    {
        return [
            ...Arr::only($this->resource, ['key', 'name']),
            'fields' => array_map(
                fn (array $field) => Arr::only($field, ['key', 'name', 'is_record_field']),
                $this->resource['fields'],
            ),
        ];
    }
}
