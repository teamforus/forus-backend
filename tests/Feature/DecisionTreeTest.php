<?php

namespace Tests\Feature;

use App\Models\Fund;
use App\Models\Implementation;
use App\Modules\DecisionTree\Models\DecisionTree;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;
use Tests\Traits\MakesTestFunds;
use Throwable;

class DecisionTreeTest extends TestCase
{
    use DatabaseTransactions;
    use MakesTestFunds;

    /**
     * @throws Throwable
     * @return void
     */
    public function testWebshopResolvesTheSamePresetSeparatelyForEachImplementation(): void
    {
        $first = $this->makeGelrepasImplementation();
        $second = $this->makeGelrepasImplementation();

        foreach ([$first, $second] as ['implementation' => $implementation, 'funds' => $funds]) {
            $response = $this->apiGetWebshopConfigRequest($implementation);
            $response->assertOk();

            foreach ($funds as $slug => $fund) {
                $path = "decision_tree.organizationTrees.$slug";

                $response->assertJsonPath("$path.fundId", $fund->id);
                $response->assertJsonPath("$path.organizationId", $fund->organization_id);
                $response->assertJsonMissingPath("$path.applicationUrl");
            }

            foreach (['arnhem', 'duiven', 'rheden', 'rozendaal', 'westervoort'] as $slug) {
                $path = "decision_tree.organizationTrees.$slug";

                $response->assertJsonPath("$path.applicationUrl", static fn ($url) => filter_var($url, FILTER_VALIDATE_URL) !== false);
                $response->assertJsonMissingPath("$path.fundId");
            }
        }

        $first['implementation']->forceFill(['start_with_decision_tree' => false])->save();
        $this->assertTreeDisabled($first['implementation']);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testInvalidLocalDestinationDisablesTheTreeEvenWhenTvsChangesAfterCaching(): void
    {
        ['implementation' => $implementation, 'funds' => $funds] = $this->makeGelrepasImplementation();

        $fund = $funds['renkum'];
        $config = $fund->fund_config;

        $config->forceFill(['key' => 'other'])->save();
        $this->assertTreeDisabled($implementation);

        $config->forceFill(['key' => 'gelrepas_renkum', 'allow_direct_requests' => false])->save();
        $this->assertTreeDisabled($implementation);

        $config->forceFill(['allow_direct_requests' => true])->save();

        $duplicate = $this->makeTestFund($fund->organization, fundConfigsData: [
            'key' => 'gelrepas_renkum',
        ], implementation: $implementation);

        $this->assertTreeDisabled($implementation);

        $duplicate->fund_config->forceFill(['key' => 'other'])->save();

        $response = $this->apiGetWebshopConfigRequest($implementation);
        $response->assertOk()->assertJsonPath('decision_tree.organizationTrees.renkum.fundId', $fund->id);
        $this->assertTrue(Cache::has(DecisionTree::cacheKey($implementation)));

        $fund->organization->forceFill(['tvs_digid_config' => null])->save();
        $this->assertTreeDisabled($implementation);
    }

    /**
     * @throws Throwable
     * @return array{implementation: Implementation, funds: array<string, Fund>}
     */
    protected function makeGelrepasImplementation(): array
    {
        $implementation = $this->makeTestTvsImplementation();
        $implementation->forceFill(['start_with_decision_tree' => true])->save();

        $renkum = $this->makeTestFund($implementation->organization, fundConfigsData: [
            'key' => 'gelrepas_renkum',
        ], implementation: $implementation);

        $zevenaar = $this->makeTestFund($this->makeTestTvsOrganization(), fundConfigsData: [
            'key' => 'gelrepas_zevenaar',
        ], implementation: $implementation);

        $this->artisan('decision-tree:sync', [
            'implementation_id' => $implementation->id,
            'preset' => 'gelrepas',
        ])->assertSuccessful();

        return ['implementation' => $implementation, 'funds' => compact('renkum', 'zevenaar')];
    }

    /**
     * @param Implementation $implementation
     * @return void
     */
    protected function assertTreeDisabled(Implementation $implementation): void
    {
        $response = $this->apiGetWebshopConfigRequest($implementation);
        $response->assertOk()->assertJsonStructure(['decision_tree'])->assertJsonPath('decision_tree', null);
    }
}
