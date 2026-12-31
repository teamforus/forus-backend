<?php

namespace App\Modules\DecisionTree\Commands;

use App\Models\Implementation;
use App\Modules\DecisionTree\Models\DecisionNode;
use App\Modules\DecisionTree\Models\DecisionTree;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use JsonException;
use RuntimeException;
use Throwable;

class SyncDecisionTrees extends Command
{
    protected $signature = 'decision-tree:sync {implementation_id} {preset}';

    protected $description = 'Sync decision trees for an implementation from a preset';

    /**
     * @throws JsonException
     * @throws Throwable
     * @return int
     */
    public function handle(): int
    {
        $id = (string) $this->argument('implementation_id');
        $preset = $this->argument('preset');

        if (!ctype_digit($id) || !preg_match('/^[a-zA-Z0-9_-]+$/D', $preset)) {
            $this->error('Provide a numeric implementation ID and a preset name.');

            return self::FAILURE;
        }

        $definitions = [];

        foreach (glob(__DIR__ . "/../presets/$preset/*.json") as $file) {
            $data = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            $slug = $data['slug'];

            if (blank($slug) || isset($definitions[$slug])) {
                $this->error("Each tree in preset '$preset' needs a unique, non-empty slug.");

                return self::FAILURE;
            }

            $definitions[$slug] = $data;
        }

        if (collect($definitions)->where('is_common', true)->count() !== 1) {
            $this->error("Preset '$preset' must contain exactly one common tree.");

            return self::FAILURE;
        }

        $implementation = Implementation::findOrFail($id);

        DB::transaction(function () use ($implementation, $definitions) {
            $trees = [];

            foreach ($definitions as $slug => $data) {
                $trees[$slug] = DecisionTree::updateOrCreate([
                    'implementation_id' => $implementation->id,
                    'slug' => $slug,
                ], [
                    'name' => $data['name'],
                    'is_common' => $data['is_common'],
                    'is_active' => true,
                    'start_node_key' => $data['start'],
                    'application_url' => $data['application_url'] ?? null,
                    'application_fund_key' => $data['application_fund_key'] ?? null,
                ]);
            }

            foreach ($definitions as $slug => $data) {
                $this->syncNodes($trees[$slug], $data['nodes'], $trees);
            }

            DecisionTree::where('implementation_id', $implementation->id)
                ->whereNotIn('slug', array_keys($trees))
                ->update(['is_active' => false]);
        });

        Cache::forget(DecisionTree::cacheKey($implementation));
        $this->info("Synced preset '$preset' for implementation $id.");

        return self::SUCCESS;
    }

    /**
     * @param DecisionTree $tree
     * @param array $nodes
     * @param array<string, DecisionTree> $trees
     * @return void
     */
    private function syncNodes(DecisionTree $tree, array $nodes, array $trees): void
    {
        $keys = [];
        $order = 0;

        foreach ($nodes as $key => $n) {
            $key = (string) $key;
            $keys[] = $key;

            $node = DecisionNode::updateOrCreate(
                ['decision_tree_id' => $tree->id, 'key' => $key],
                [
                    'type' => $n['type'],
                    'label' => $n['label'],
                    'description' => $n['description'] ?? null,
                    'eligible' => $n['eligible'] ?? null,
                    'show_button' => $n['button'] ?? false,
                    'sort_order' => $order++,
                ],
            );

            $node->options()->delete();

            foreach ($n['options'] ?? [] as $i => $o) {
                $target = $o['tree'] ?? null;

                if ($target !== null && !isset($trees[$target])) {
                    throw new RuntimeException("Tree '$tree->slug' references missing tree '$target'.");
                }

                $node->options()->create([
                    'label' => $o['label'],
                    'value' => $o['value'],
                    'next_node_key' => $o['next'],
                    'activates_tree_id' => $target !== null ? $trees[$target]->id : null,
                    'sort_order' => $i,
                ]);
            }
        }

        // Mirror the file: drop nodes that were removed from it (their options cascade).
        $tree->nodes()->whereNotIn('key', $keys)->get()->each->delete();
    }
}
