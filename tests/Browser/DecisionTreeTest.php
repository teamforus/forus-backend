<?php

namespace Tests\Browser;

use App\Models\Fund;
use App\Models\Implementation;
use App\Modules\DecisionTree\Enums\NodeType;
use App\Modules\DecisionTree\Models\DecisionNode;
use App\Modules\DecisionTree\Models\DecisionTree;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;
use Tests\Browser\Traits\HasTvsWebshop;
use Tests\DuskTestCase;
use Throwable;

class DecisionTreeTest extends DuskTestCase
{
    use HasTvsWebshop;

    /**
     * @throws Throwable
     * @return void
     */
    public function testGuestCanChangeDestinationReturnFromDigiDAndRestart(): void
    {
        $this->browseWithTvsApplicationFund(function (Browser $browser, Implementation $implementation, Fund $fund) {
            $size = $browser->driver->manage()->window()->getSize();
            $activeIds = DecisionTree::whereImplementationId($implementation->id)->whereIsActive(true)->pluck('id');

            $created = DB::transaction(function () use ($implementation, $fund, $activeIds) {
                DecisionTree::whereKey($activeIds)->toBase()->update(['is_active' => false]);
                $implementation->forceFill(['start_with_decision_tree' => true])->save();

                return $this->makeQuestionnaire($implementation, $fund);
            });

            try {
                Cache::forget(DecisionTree::cacheKey($implementation));

                $browser->resize(500, 650)->refresh();

                $browser->waitFor('.navbar-mobile-auth-button.button-primary-outline')
                    ->click('.navbar-mobile-auth-button.button-primary-outline')
                    ->waitFor('.block-decision-tree');

                $browser->press('Outside region')
                    ->waitForTextIn('.decision-tree-result', 'Not eligible')
                    ->assertNotPresent('.decision-tree-result .button');

                $browser->press('External')
                    ->waitFor('.decision-tree-result a')
                    ->assertDontSee('Not eligible')
                    ->assertAttribute('.decision-tree-result a', 'href', 'https://example.test/apply')
                    ->assertAttribute('.decision-tree-result a', 'target', '_blank');

                $browser->press('Local')
                    ->waitFor('.decision-tree-result button')
                    ->assertNotPresent('.decision-tree-result a')
                    ->scrollIntoView('.decision-tree-result button')
                    ->assertScript("document.querySelector('.app-root').scrollTop > 0")
                    ->click('.decision-tree-result button');

                $browser->waitFor('.auth-option')
                    ->assertMissing('.block-decision-tree')
                    ->assertSeeIn('.auth-heading', $fund->organization->name)
                    ->assertSeeIn('.auth-option-title', 'DigiD')
                    ->assertCount('.auth-option', 1);

                $browser->assertScript("document.querySelector('.auth-option').getBoundingClientRect().top >= 0");
                $browser->assertScript("document.querySelector('.auth-option').getBoundingClientRect().bottom <= innerHeight");

                $browser->click('.auth-pane-footer button')
                    ->waitFor('.decision-tree-result button')
                    ->assertFocused('.decision-tree-result button')
                    ->assertSeeIn('.decision-tree-step-options [aria-pressed=true]', 'Local');

                $browser->press('Opnieuw beginnen')
                    ->waitUntilMissing('.decision-tree-result')
                    ->assertNotPresent('.decision-tree-step-options [aria-pressed=true]')
                    ->assertScript("document.querySelector('.decision-tree-title').getBoundingClientRect().top >= 0");
            } finally {
                DecisionTree::whereKey($created)->delete();
                DecisionTree::whereKey($activeIds)->toBase()->update(['is_active' => true]);
                Cache::forget(DecisionTree::cacheKey($implementation));

                $browser->driver->manage()->window()->setSize($size);
            }
        });
    }

    /**
     * @param Implementation $implementation
     * @param Fund $fund
     * @return int[]
     */
    protected function makeQuestionnaire(Implementation $implementation, Fund $fund): array
    {
        $common = DecisionTree::create([
            'implementation_id' => $implementation->id,
            'slug' => 'dusk-common',
            'name' => 'Common',
            'is_common' => true,
            'start_node_key' => 'municipality',
        ]);

        $question = DecisionNode::create([
            'decision_tree_id' => $common->id,
            'key' => 'municipality',
            'type' => NodeType::Category,
            'label' => 'Municipality',
        ]);

        $common->nodes()->create([
            'key' => 'outside',
            'type' => NodeType::Result,
            'label' => 'Not eligible',
            'eligible' => false,
        ]);

        $question->options()->create([
            'label' => 'Outside region',
            'value' => 'outside',
            'next_node_key' => 'outside',
        ]);

        $created = [$common->id];

        $destinations = [
            'External' => ['application_url' => 'https://example.test/apply'],
            'Local' => ['application_fund_key' => $fund->fund_config->key],
        ];

        foreach ($destinations as $label => $destination) {
            $tree = DecisionTree::create([
                'implementation_id' => $implementation->id,
                'slug' => 'dusk-' . strtolower($label),
                'name' => $label,
                'start_node_key' => 'apply',
                ...$destination,
            ]);

            $created[] = $tree->id;

            $tree->nodes()->create([
                'key' => 'apply',
                'type' => NodeType::Result,
                'label' => 'Eligible',
                'eligible' => true,
                'show_button' => true,
            ]);

            $question->options()->create([
                'label' => $label,
                'value' => $tree->slug,
                'next_node_key' => DecisionTree::ORGANIZATION_START,
                'activates_tree_id' => $tree->id,
            ]);
        }

        return $created;
    }
}
