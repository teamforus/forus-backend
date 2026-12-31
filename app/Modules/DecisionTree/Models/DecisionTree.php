<?php

namespace App\Modules\DecisionTree\Models;

use App\Models\Fund;
use App\Models\Implementation;
use App\Models\Organization;
use App\Modules\DecisionTree\Enums\NodeType;
use App\Scopes\Builders\FundQuery;
use App\Services\DigIdService\TvsService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use stdClass;

/**
 * @property int $id
 * @property int $implementation_id
 * @property int|null $organization_id
 * @property string $slug
 * @property string $name
 * @property bool $is_common
 * @property string $start_node_key
 * @property bool $is_active
 * @property string|null $application_url
 * @property string|null $application_fund_key
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Modules\DecisionTree\Models\DecisionNode[] $nodes
 * @property-read int|null $nodes_count
 * @property-read \App\Models\Organization|null $organization
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DecisionTree newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DecisionTree newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DecisionTree query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DecisionTree whereApplicationFundKey($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DecisionTree whereApplicationUrl($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DecisionTree whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DecisionTree whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DecisionTree whereImplementationId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DecisionTree whereIsActive($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DecisionTree whereIsCommon($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DecisionTree whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DecisionTree whereOrganizationId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DecisionTree whereSlug($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DecisionTree whereStartNodeKey($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DecisionTree whereUpdatedAt($value)
 * @mixin \Eloquent
 */
class DecisionTree extends Model
{
    public const string ORGANIZATION_START = '@organization-start';

    /**
     * @var string[]
     */
    protected $fillable = [
        'slug', 'name', 'is_common', 'start_node_key', 'is_active', 'application_url',
        'application_fund_key', 'implementation_id', 'organization_id',
    ];

    /**
     * @var string[]
     */
    protected $casts = [
        'is_common' => 'boolean',
        'is_active' => 'boolean',
    ];

    /**
     * @return HasMany
     */
    public function nodes(): HasMany
    {
        return $this->hasMany(DecisionNode::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * @return BelongsTo
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @param Implementation $implementation
     * @param array $tvsOrganizations
     * @return array|null
     */
    public static function webshopConfig(Implementation $implementation, array $tvsOrganizations): ?array
    {
        if (!$implementation->start_with_decision_tree) {
            return null;
        }

        $config = Cache::remember(
            self::cacheKey($implementation),
            now()->addMinutes(10),
            fn () => self::build($implementation),
        );

        $organizationIds = $implementation->auth_page_login_digid ? array_column($tvsOrganizations, 'id') : [];

        foreach ($config['organizationTrees'] ?? [] as $tree) {
            if (isset($tree['organizationId']) && !in_array($tree['organizationId'], $organizationIds, true)) {
                return null;
            }
        }

        return $config;
    }

    /**
     * @param Implementation $implementation
     * @return string
     */
    public static function cacheKey(Implementation $implementation): string
    {
        return "decision_tree_$implementation->id";
    }

    /**
     * @param Implementation $implementation
     * @return array{errors: string[], warnings: string[]}
     */
    public static function validate(Implementation $implementation): array
    {
        $trees = self::activeTrees($implementation, ['nodes.options']);
        $commons = $trees->where('is_common', true);

        if ($commons->count() !== 1) {
            return [
                'errors' => ["Expected one active common tree for '$implementation->key', found {$commons->count()}."],
                'warnings' => [],
            ];
        }

        $errors = self::applicationFunds($implementation, $trees)['errors'];
        $warnings = [];
        $common = $commons->sole();
        $maps = $trees->mapWithKeys(fn (DecisionTree $t) => [$t->id => $t->nodes->keyBy('key')]);

        // 1. Structural checks per node.
        foreach ($trees as $tree) {
            if (!$maps[$tree->id]->has($tree->start_node_key)) {
                $errors["start:$tree->id"] = "Tree '$tree->slug': start node '$tree->start_node_key' does not exist.";
            }

            foreach ($tree->nodes as $node) {
                $where = "Tree '$tree->slug', node '$node->key'";

                if (!$tree->is_common && $maps[$common->id]->has($node->key)) {
                    $warnings[] = "$where: overrides the node with the same key in the common tree.";
                }

                if ($node->type === NodeType::Result) {
                    if ($node->eligible === null) {
                        $errors[] = "$where: result nodes need an `eligible` value.";
                    }

                    if ($node->options->isNotEmpty()) {
                        $errors[] = "$where: result nodes must not have options.";
                    }

                    continue;
                }

                if ($node->options->isEmpty()) {
                    $errors[] = "$where: {$node->type->value} node has no options.";

                    continue;
                }

                if ($node->type === NodeType::Decision) {
                    $values = $node->options->pluck('value')->sort()->values()->all();

                    if ($values !== ['no', 'yes']) {
                        $errors[] = "$where: decision nodes need exactly the options 'yes' and 'no'.";
                    }
                }
            }
        }

        // 2. Walk the graph from the common start node.
        $visited = [];
        $reached = [];
        $stack = [[$common->start_node_key, [], 'tree start']];

        while ($stack) {
            [$key, $active, $from] = array_pop($stack);

            // $active keeps activation order: the most recently activated tree supplies the organization start.
            $state = implode(',', $active) . '|' . $key;

            if (isset($visited[$state])) {
                continue;
            }

            $visited[$state] = true;

            if ($key === self::ORGANIZATION_START) {
                if (!$active) {
                    $errors["no-organization:$from"] = "No organization tree is active for '$key' used by $from.";

                    continue;
                }

                $key = $trees[end($active)]->start_node_key;
            }

            $node = null;
            $ownerId = null;

            foreach ([$common->id, ...$active] as $treeId) {
                if ($maps[$treeId]->has($key)) {
                    $node = $maps[$treeId][$key];
                    $ownerId = $treeId;
                }
            }

            if (!$node) {
                $context = $active
                    ? 'active trees: ' . implode(', ', array_map(fn ($id) => $trees[$id]->slug, $active))
                    : 'no organization tree active';

                $errors["missing:$key:$context"] = "Node '$key' does not exist ($context), referenced from $from.";

                continue;
            }

            $reached[$ownerId][$key] = true;

            if ($node->type === NodeType::Result && $node->show_button) {
                $destination = $active ? $trees[end($active)] : null;

                if (!$destination?->application_url && !$destination?->application_fund_key) {
                    $errors["button:$node->key:" . implode(',', $active)] =
                        "Result '$node->key' shows a button without an application destination (from $from).";
                }
            }

            foreach ($node->options as $option) {
                $nextActive = $active;
                $activated = $option->activates_tree_id;

                if ($activated && !$trees->has($activated)) {
                    continue;
                }

                if ($activated && !in_array($activated, $nextActive, true)) {
                    $nextActive[] = $activated;
                }

                $stack[] = [$option->next_node_key, $nextActive, "option '$option->value' of '$node->key'"];
            }
        }

        // 3. Unreachable nodes.
        foreach ($trees as $tree) {
            foreach ($tree->nodes as $node) {
                if (!isset($reached[$tree->id][$node->key])) {
                    $warnings[] = "Tree '$tree->slug': node '$node->key' is never reached.";
                }
            }
        }

        return ['errors' => array_values($errors), 'warnings' => $warnings];
    }

    /**
     * @param Implementation $implementation
     * @param string[] $with
     * @return Collection<int, DecisionTree>
     */
    private static function activeTrees(Implementation $implementation, array $with = []): Collection
    {
        return DecisionTree::query()
            ->where('implementation_id', $implementation->id)
            ->where('is_active', true)
            ->with($with)
            ->orderBy('id')
            ->get()
            ->keyBy(fn (DecisionTree $tree): int => $tree->id);
    }

    /**
     * @param Implementation $implementation
     * @return array|null
     */
    private static function build(Implementation $implementation): ?array
    {
        $trees = self::activeTrees($implementation, ['nodes.options', 'organization:id,name']);
        $commons = $trees->where('is_common', true);

        if ($commons->count() !== 1) {
            return null;
        }

        $destinations = self::applicationFunds($implementation, $trees);

        if ($destinations['errors']) {
            return null;
        }

        $organizations = [];

        foreach ($trees as $tree) {
            if (!$tree->nodes->contains('key', $tree->start_node_key)) {
                return null;
            }

            if ($tree->is_common) {
                continue;
            }

            $fund = $destinations['funds'][$tree->id] ?? null;

            if (!$fund && !$tree->application_url && $tree->nodes->contains('show_button', true)) {
                return null;
            }

            $organizations[$tree->slug] = self::serializeTree($tree, $trees, $fund);
        }

        return [
            'common' => self::serializeTree($commons->sole(), $trees),
            'organizationTrees' => $organizations ?: new stdClass(),
        ];
    }

    /**
     * @param Implementation $implementation
     * @param Collection<int, DecisionTree> $trees
     * @return array{funds: array<int, Fund>, errors: string[]}
     */
    private static function applicationFunds(Implementation $implementation, Collection $trees): array
    {
        $errors = [];
        $funds = [];
        $local = $trees->whereNotNull('application_fund_key');

        if ($local->isEmpty()) {
            return compact('funds', 'errors');
        }

        $keys = $local->pluck('application_fund_key');

        $candidates = FundQuery::whereActiveFilter(Fund::query())
            ->whereHas('fund_config', function (Builder $query) use ($implementation, $keys) {
                $query->where('implementation_id', $implementation->id)->whereIn('key', $keys);
            })
            ->with('fund_config:fund_id,key')
            ->get(['id', 'organization_id']);

        $eligibleIds = resolve(TvsService::class)->applicationFundsQuery($implementation)
            ->whereKey($candidates->modelKeys())
            ->pluck('id');

        $byKey = $candidates->groupBy('fund_config.key');

        foreach ($local as $tree) {
            $key = $tree->application_fund_key;
            $matches = $byKey->get($key, collect());

            if ($tree->organization_id !== null) {
                $matches = $matches->where('organization_id', $tree->organization_id);
            }

            if ($tree->is_common || $tree->application_url || blank($key)) {
                $errors[] = "Tree '$tree->slug' has an invalid local application destination.";

                continue;
            }

            if ($matches->count() !== 1) {
                $errors[] = "Tree '$tree->slug' needs one active fund for '$key', found {$matches->count()}.";

                continue;
            }

            $fund = $matches->first();

            if (!$eligibleIds->contains($fund->id)) {
                $errors[] = "Tree '$tree->slug' cannot use fund '$key' for direct applications through TVS.";

                continue;
            }

            $funds[$tree->id] = $fund;
        }

        return compact('funds', 'errors');
    }

    /**
     * @param DecisionTree $tree
     * @param Collection<int, DecisionTree> $trees
     * @param Fund|null $fund
     * @return array
     */
    private static function serializeTree(DecisionTree $tree, Collection $trees, ?Fund $fund = null): array
    {
        $nodes = [];

        foreach ($tree->nodes as $node) {
            $nodes[$node->key] = self::serializeNode($node, $trees);
        }

        return [
            'start' => $tree->start_node_key,
            'nodes' => $nodes ?: new stdClass(),
            ...($tree->application_url ? ['applicationUrl' => $tree->application_url] : []),
            ...($fund ? ['fundId' => $fund->id, 'organizationId' => $fund->organization_id] : []),
        ];
    }

    /**
     * @param DecisionNode $node
     * @param Collection<int, DecisionTree> $trees
     * @return array
     */
    private static function serializeNode(DecisionNode $node, Collection $trees): array
    {
        $base = [
            'type' => $node->type->value,
            'id' => $node->key,
            'label' => $node->label,
        ];

        if ($node->description) {
            $base['description'] = $node->description;
        }

        if ($node->type === NodeType::Result) {
            return $base + [
                'eligible' => (bool) $node->eligible,
                'button' => $node->show_button,
            ];
        }

        return $base + [
            'options' => $node->options->map(function (DecisionOption $option) use ($trees) {
                $data = [
                    'label' => $option->label,
                    'value' => $option->value,
                    'next' => $option->next_node_key,
                ];

                if ($option->activates_tree_id) {
                    $activated = $trees->get($option->activates_tree_id);

                    if (!$activated) {
                        return null;
                    }

                    $data['label'] = $activated->organization?->name ?? $option->label;
                    $data['tree'] = $activated->slug;
                }

                return $data;
            })->filter()->values()->all(),
        ];
    }
}
