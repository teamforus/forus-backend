<?php

namespace Tests\Feature\AppProvider;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class ProviderCheckoutCatalogTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * @return void
     */
    public function testCategoryPickerIncludesUnusedRootsAndExcludesChildrenAndDisabledRoots(): void
    {
        $enabledRoot = $this->makeProductCategory();
        $disabledRoot = $this->makeProductCategory();
        $child = $this->makeProductCategory($enabledRoot->id);

        Config::set('forus.product_categories.disabled_top_categories', [(string) $disabledRoot->id]);

        $headers = $this->makeProviderAppHeaders();
        $fixtureIds = [$enabledRoot->id, $disabledRoot->id, $child->id];
        $returned = collect();
        $page = 1;

        do {
            $response = $this
                ->apiGetProviderProductCategories($headers, ['page' => $page, 'per_page' => 100])
                ->assertOk();

            $returned = $returned->concat($response->collect('data')->whereIn('id', $fixtureIds)->values());
        } while (++$page <= $response->json('meta.last_page'));

        $this->assertSame([$enabledRoot->id], $returned->pluck('id')->all());

        $category = $returned->sole();

        $this->assertSame($enabledRoot->key, $category['key']);
        $this->assertSame($enabledRoot->name, $category['name']);
        $this->assertNull($category['parent_id']);
    }

    /**
     * @return void
     */
    public function testPaymentMethodPickerReturnsLocalizedNamesForCheckoutKeys(): void
    {
        $headers = [...$this->makeProviderAppHeaders($this->makeIdentity()), 'Accept-Language' => 'nl'];
        $methods = $this->apiGetProviderPaymentMethods($headers)->assertOk()->collect('data');
        $names = $methods->pluck('name', 'key');

        $this->assertCount($methods->count(), $names);
        $this->assertSame('Contant', $names->get('cash'));
        $this->assertSame('Pinpas', $names->get('card'));
        $this->assertSame('Anders', $names->get('other'));
    }
}
