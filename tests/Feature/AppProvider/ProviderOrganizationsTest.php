<?php

namespace Tests\Feature\AppProvider;

use App\Models\Permission;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;
use Tests\Traits\MakesTestOrganizations;

class ProviderOrganizationsTest extends TestCase
{
    use DatabaseTransactions;
    use MakesTestOrganizations;

    /**
     * @return void
     */
    public function testListsOwnedOrganizationsAndOrganizationsWhereTheEmployeeCanScan(): void
    {
        $identity = $this->makeIdentity();
        $owned = $this->makeTestOrganization($identity, ['name' => 'West Market'], withEmployee: false);
        $workplace = $this->makeTestOrganization($this->makeIdentity(), ['name' => 'East Market']);
        $viewOnly = $this->makeTestOrganization($this->makeIdentity());

        $this->makeTestOrganization($this->makeIdentity());
        $this->makeTestEmployeeWithPermissions($workplace, [Permission::SCAN_VOUCHERS], $identity);
        $this->makeTestEmployeeWithPermissions($viewOnly, [Permission::VIEW_FUNDS], $identity);

        $response = $this->apiGetProviderOrganizations($this->makeProviderAppHeaders($identity))->assertOk();

        $this->assertSame([$workplace->id, $owned->id], $response->collect('data')->pluck('id')->all());

        $response
            ->assertJsonPath('data.0.name', $workplace->name)
            ->assertJsonPath('data.1.name', $owned->name)
            ->assertJsonStructure(['data' => ['*' => ['logo']]]);
    }
}
