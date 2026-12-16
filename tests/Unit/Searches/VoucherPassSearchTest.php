<?php

namespace Tests\Unit\Searches;

use App\Models\Organization;
use App\Modules\VoucherPass\Models\VoucherPass;
use App\Modules\VoucherPass\Queries\VoucherPassQuery;
use App\Modules\VoucherPass\Searches\VoucherPassSearch;
use Illuminate\Support\Carbon;
use Tests\Traits\MakesTestVoucherPasses;
use Throwable;

class VoucherPassSearchTest extends SearchTestCase
{
    use MakesTestVoucherPasses;

    /**
     * @throws Throwable
     * @return void
     */
    public function testFiltersByState(): void
    {
        $identity = $this->makeIdentity($this->makeUniqueEmail());
        $organization = $this->makeTestOrganization($identity);
        $active = $this->makeTestVoucherPass($organization, $identity, $identity);

        $deactivated = $this->makeTestVoucherPass($organization, $identity, $identity, [
            'state' => VoucherPass::STATE_DEACTIVATED,
        ]);

        $this->assertSearchOrder(['state' => 'active'], [$active->id], $organization);
        $this->assertSearchOrder(['state' => 'deactivated'], [$deactivated->id], $organization);
        $this->assertSearchOrder([], [$deactivated->id, $active->id], $organization);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testOrdersByCreatedAt(): void
    {
        $identity = $this->makeIdentity($this->makeUniqueEmail());
        $organization = $this->makeTestOrganization($identity);
        $newer = $this->makeTestVoucherPass($organization, $identity, $identity);

        $older = $this->makeTestVoucherPass($organization, $identity, $identity, [
            'created_at' => Carbon::now()->subDay(),
        ]);

        $this->assertSearchOrder([], [$older->id, $newer->id], $organization);
        $this->assertSearchOrder(['order_by' => 'created_at'], [$newer->id, $older->id], $organization);

        $this->assertSearchOrder([
            'order_by' => 'created_at',
            'order_dir' => 'asc',
        ], [$older->id, $newer->id], $organization);

        $this->assertSearchOrder([
            'order_by' => 'created_at',
            'order_dir' => 'desc',
        ], [$newer->id, $older->id], $organization);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testOrdersById(): void
    {
        $identity = $this->makeIdentity($this->makeUniqueEmail());
        $organization = $this->makeTestOrganization($identity);
        $first = $this->makeTestVoucherPass($organization, $identity, $identity);
        $second = $this->makeTestVoucherPass($organization, $identity, $identity);

        $this->assertSearchOrder(['order_by' => 'id', 'order_dir' => 'asc'], [$first->id, $second->id], $organization);
        $this->assertSearchOrder(['order_by' => 'id', 'order_dir' => 'desc'], [$second->id, $first->id], $organization);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testOrdersEqualCreatedAtByIdDescending(): void
    {
        $identity = $this->makeIdentity($this->makeUniqueEmail());
        $organization = $this->makeTestOrganization($identity);
        $attributes = ['created_at' => Carbon::now()->startOfDay()];
        $first = $this->makeTestVoucherPass($organization, $identity, $identity, $attributes);
        $second = $this->makeTestVoucherPass($organization, $identity, $identity, $attributes);

        $this->assertSearchOrder([
            'order_by' => 'created_at',
            'order_dir' => 'asc',
        ], [$second->id, $first->id], $organization);

        $this->assertSearchOrder([
            'order_by' => 'created_at',
            'order_dir' => 'desc',
        ], [$second->id, $first->id], $organization);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testPreservesIdentityConstraint(): void
    {
        $identity = $this->makeIdentity($this->makeUniqueEmail());
        $other = $this->makeIdentity($this->makeUniqueEmail());
        $organization = $this->makeTestOrganization($identity);
        $owned = $this->makeTestVoucherPass($organization, $identity, $other);
        $received = $this->makeTestVoucherPass($organization, $other, $identity);
        $self = $this->makeTestVoucherPass($organization, $identity, $identity);

        $this->makeTestVoucherPass($organization, $other, $other);
        $this->makeTestVoucherPass($organization, $identity, $other, ['state' => VoucherPass::STATE_DEACTIVATED]);

        $search = new VoucherPassSearch([
            'state' => VoucherPass::STATE_ACTIVE,
            'order_by' => 'id',
            'order_dir' => 'asc',
        ], VoucherPassQuery::forIdentity($identity->id));

        $this->assertSame([$owned->id, $received->id, $self->id], $search->query()->pluck('id')->all());
    }

    /**
     * @param array $filters
     * @param array $expectedIds
     * @param Organization $organization
     * @return void
     */
    private function assertSearchOrder(array $filters, array $expectedIds, Organization $organization): void
    {
        $search = new VoucherPassSearch($filters, $organization->voucher_passes());

        $this->assertSame($expectedIds, $search->query()->pluck('id')->all());
    }
}
