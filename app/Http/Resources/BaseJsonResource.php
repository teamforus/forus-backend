<?php

namespace App\Http\Resources;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection as SupportCollection;

class BaseJsonResource extends JsonResource
{
    public const array LOAD = [];
    public const array LOAD_COUNT = [];
    public const array LOAD_MORPH = [];
    public const array LOAD_NESTED = [];

    /**
     * @var string
     */
    protected string $resource_type = 'default';

    /**
     * @var bool
     */
    private bool $collection = false;

    /**
     * @return bool
     */
    public function isCollection(): bool
    {
        return $this->collection;
    }

    /**
     * @param string|null $append
     * @return array
     */
    public static function load(?string $append = null): array
    {
        $prepend = $append ? "$append." : '';
        $loads = static::prefixLoads(static::LOAD, $prepend);

        foreach (static::LOAD_NESTED as $relation => $resourceClass) {
            $nestedRelation = $prepend . $relation;
            $resourceClasses = is_array($resourceClass) ? $resourceClass : [$resourceClass];

            $loads[] = $nestedRelation;

            foreach ($resourceClasses as $class) {
                if (is_string($class) && is_subclass_of($class, self::class)) {
                    $loads = array_merge($loads, $class::load($nestedRelation));
                }
            }
        }

        return static::uniqueLoads($loads);
    }

    /**
     * @param string|null $append
     * @return array
     */
    public static function load_count(?string $append = null): array
    {
        return $append ? array_map(function ($load) use ($append) {
            return "$append.$load";
        }, static::LOAD_COUNT) : static::LOAD_COUNT;
    }

    /**
     * @param Model|Collection|array $resource
     * @param array $attributes
     * @return static
     */
    public static function create(mixed $resource, array $attributes = []): static
    {
        if ($resource instanceof Model) {
            $resource = static::load_morph($resource)->load(static::load())->loadCount(static::load_count());
        }

        return (new static($resource))->setAttributes($attributes);
    }

    /**
     * @param Collection|SupportCollection|array $resource
     * @param array $attributes
     * @return AnonymousResourceCollection
     */
    public static function createCollection(
        Collection|SupportCollection|array $resource,
        array $attributes = []
    ): AnonymousResourceCollection {
        $collection = $resource instanceof Collection
            ? $resource
            : new Collection($resource instanceof SupportCollection ? $resource->all() : $resource);

        static::load_morph_collection($collection);
        $collection->load(static::load())->loadCount(static::load_count());

        $resourceCollection = static::collection($collection);
        $resourceCollection->collection->map(fn (self $resource) => $resource->setAttributes($attributes));

        return $resourceCollection;
    }

    /**
     * @param Builder|Relation $query
     * @param int|Request|null $request
     * @param array $attributes
     * @return AnonymousResourceCollection
     */
    public static function queryCollection(
        Relation|Builder $query,
        Request|int|null $request = null,
        array $attributes = []
    ): AnonymousResourceCollection {
        $paginationRequest = $request instanceof Request ? $request : request();

        static::withMorphCollection($query)
            ->with(static::load())
            ->withCount(static::load_count());

        $collection = self::collection($query->paginate(
            perPage: self::resolvePerPage($paginationRequest, is_int($request) ? $request : null),
            page: self::resolvePage($paginationRequest),
        ));

        $collection->collection->map(function (self $resource) use ($attributes) {
            $resource->setAttributes($attributes);
            $resource->markAsCollection();
        });

        return $collection;
    }

    /**
     * @param $resource
     * @return AnonymousResourceCollection
     */
    public static function collection($resource): AnonymousResourceCollection
    {
        $collection = parent::collection($resource);
        $collection->collection->map(fn (self $resource) => $resource->markAsCollection());

        return $collection;
    }

    /**
     * @param array $attributes
     * @return $this
     */
    public function setAttributes(array $attributes = []): static
    {
        foreach ($attributes as $key => $value) {
            $this->$key = $value;
        }

        return $this;
    }

    /**
     * @param array $loads
     * @param string $prepend
     * @return array
     */
    protected static function prefixLoads(array $loads, string $prepend): array
    {
        if ($prepend === '') {
            return $loads;
        }

        $prefixed = [];

        foreach ($loads as $key => $value) {
            if (is_int($key)) {
                $prefixed[] = $prepend . $value;
                continue;
            }

            $prefixed[$prepend . $key] = $value;
        }

        return $prefixed;
    }

    /**
     * @param array $loads
     * @return array
     */
    protected static function uniqueLoads(array $loads): array
    {
        $keyed = array_filter($loads, fn ($key) => !is_int($key), ARRAY_FILTER_USE_KEY);
        $unique = [];
        $seen = [];

        foreach ($loads as $key => $value) {
            if (!is_int($key)) {
                continue;
            }

            if (is_string($value)) {
                if (isset($keyed[$value]) || isset($seen[$value])) {
                    continue;
                }

                $seen[$value] = true;
            }

            $unique[] = $value;
        }

        return array_merge($unique, $keyed);
    }

    /**
     * @param Model $builder
     * @return Model
     */
    protected static function load_morph(Model $builder): Model
    {
        foreach (static::LOAD_MORPH as $morphKey => $morphRelations) {
            $builder->loadMorph($morphKey, $morphRelations);
        }

        return $builder;
    }

    /**
     * @param Collection $collection
     * @return Collection
     */
    protected static function load_morph_collection(Collection $collection): Collection
    {
        foreach (static::LOAD_MORPH as $morphKey => $morphRelations) {
            $collection->loadMorph($morphKey, $morphRelations);
        }

        return $collection;
    }

    /**
     * @param Relation|Builder $builder
     * @return Relation|Builder
     */
    protected static function withMorphCollection(Relation|Builder $builder): Relation|Builder
    {
        foreach (static::LOAD_MORPH as $morphKey => $morphRelations) {
            $builder->with($morphKey, fn (MorphTo $morphTo) => $morphTo->morphWith($morphRelations));
        }

        return $builder;
    }

    /**
     * @param $model
     * @param string|array $key
     * @return array
     */
    protected function timestamps($model, ...$key): array
    {
        return static::staticTimestamps($model, $key);
    }

    /**
     * @param $model
     * @param string|array $key
     * @return array
     */
    protected static function staticTimestamps($model, ...$key): array
    {
        if (is_array($key[0] ?? null) || count($key) > 1) {
            return array_reduce(is_array($key[0] ?? null) ? $key[0] : $key, function ($prev, $key) use ($model) {
                return array_merge($prev, static::staticTimestamps($model, $key));
            }, []);
        }

        return self::makeTimestampsStatic([
            $key[0] => $model[$key[0]] ?? null,
        ]);
    }

    /**
     * @param array $dates
     * @param bool $dateOnly
     * @param string|null $format
     * @return array
     */
    protected static function makeTimestampsStatic(array $dates, bool $dateOnly = false, string $format = null): array
    {
        return array_reduce(array_keys($dates), function ($out, $key) use ($dates, $format, $dateOnly) {
            $date = $dates[$key] instanceof Carbon ? $dates[$key] : null;

            return array_merge($out, [
                $key => $dateOnly ?
                    $date?->format('Y-m-d') :
                    $date?->format('Y-m-d H:i:s'),
                $key . '_locale' => $dateOnly ?
                    format_date_locale($date, $format ?: 'short_date_locale') :
                    format_datetime_locale($date, $format ?: 'short_date_time_locale'),
            ]);
        }, []);
    }

    /**
     * @param array $dates
     * @param bool $dateOnly
     * @param string|null $format
     * @return array
     */
    protected function makeTimestamps(array $dates, bool $dateOnly = false, string $format = null): array
    {
        return static::makeTimestampsStatic($dates, $dateOnly, $format);
    }

    /**
     * @param Request $request
     * @return int
     */
    private static function resolvePage(Request $request): int
    {
        return filter_var($request->input('page'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]) ?: 1;
    }

    /**
     * @param Request $request
     * @param int|null $override
     * @return int|null
     */
    private static function resolvePerPage(Request $request, ?int $override): ?int
    {
        return filter_var($override ?? $request->input('per_page'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]) ?: null;
    }

    /**
     * @return void
     */
    private function markAsCollection(): void
    {
        $this->collection = true;
    }
}
