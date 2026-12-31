<?php

namespace Tests\Feature;

use App\Models\DemoTransaction;
use App\Models\Fund;
use App\Models\FundProvider;
use App\Models\Identity;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Voucher;
use App\Models\VoucherTransaction;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Tests\Traits\MakesProductReservations;
use Tests\Traits\MakesTestFunds;
use Tests\Traits\MakesTestOrganizationOffices;
use Throwable;

class ProviderChecklistTest extends TestCase
{
    use MakesTestFunds;
    use DatabaseTransactions;
    use MakesProductReservations;
    use MakesTestOrganizationOffices;

    /**
     * @return void
     */
    public function testNewProviderHasOnlyEmployeeStepDone(): void
    {
        $this->assertChecklist($this->makeEmptyProvider(), [
            'organization' => ['logo' => false, 'website' => false, 'btw' => false],
            'offices' => ['office' => false],
            'employees' => ['employee' => true],
            'products' => ['product' => false, 'photos' => false],
            'app' => ['download' => false, 'demo_transaction' => false],
            'funds' => ['applied' => false, 'accepted' => false],
        ], done: 1, total: 11, percentage: 9);
    }

    /**
     * @return void
     */
    public function testOrganizationStep(): void
    {
        $provider = $this->makeEmptyProvider();

        $provider->update(['website' => 'https://example.com']);
        $this->assertStep($provider, 'organization', ['logo' => false, 'website' => true, 'btw' => false]);

        $provider->update(['website' => '', 'btw' => 'NL123456789B01']);
        $this->assertStep($provider, 'organization', ['logo' => false, 'website' => false, 'btw' => true]);

        $provider->update(['btw' => '']);
        $this->addLogo($provider);
        $this->assertStep($provider, 'organization', ['logo' => true, 'website' => false, 'btw' => false]);
    }

    /**
     * @return void
     */
    public function testOfficesStep(): void
    {
        $provider = $this->makeEmptyProvider();
        $this->assertStep($provider, 'offices', ['office' => false]);

        $this->makeOrganizationOffice($provider);
        $this->assertStep($provider, 'offices', ['office' => true]);
    }

    /**
     * @return void
     */
    public function testProductsStep(): void
    {
        $provider = $this->makeEmptyProvider();
        $this->assertStep($provider, 'products', ['product' => false, 'photos' => false]);

        $product = $this->makeTestProduct($provider);
        $this->assertStep($provider, 'products', ['product' => true, 'photos' => false]);

        $this->addPhoto($product);
        $this->assertStep($provider, 'products', ['product' => true, 'photos' => true]);

        // every product needs a photo
        $product2 = $this->makeTestProduct($provider);
        $this->assertStep($provider, 'products', ['product' => true, 'photos' => false]);

        $this->addPhoto($product2);
        $this->assertStep($provider, 'products', ['product' => true, 'photos' => true]);
    }

    /**
     * @return void
     */
    public function testAppStepRequiresOwnAcceptedDemoTransaction(): void
    {
        $provider = $this->makeEmptyProvider();
        $otherProvider = $this->makeEmptyProvider();

        $this->makeDemoTransaction($provider, DemoTransaction::STATE_PENDING);
        $this->makeDemoTransaction($provider, DemoTransaction::STATE_REJECTED);
        $this->makeDemoTransaction($otherProvider, DemoTransaction::STATE_ACCEPTED);
        $this->makeDemoTransaction(null, DemoTransaction::STATE_ACCEPTED);

        $this->assertStep($provider, 'app', ['download' => false, 'demo_transaction' => false]);
        $this->assertStep($otherProvider, 'app', ['download' => true, 'demo_transaction' => true]);

        $this->makeDemoTransaction($provider, DemoTransaction::STATE_ACCEPTED);
        $this->assertStep($provider, 'app', ['download' => true, 'demo_transaction' => true]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testAppStepCountsProviderPayments(): void
    {
        $provider = $this->makeEmptyProvider();
        $otherProvider = $this->makeEmptyProvider();
        $fund = $this->makeSponsorFund();
        $voucher = $this->makeTestVoucher($fund, $this->makeIdentity($this->makeUniqueEmail()));

        // a reservation can be accepted without the app
        $reservation = $this->makeReservation($voucher, $this->createProductForReservation($provider, [$fund]));
        $this->assertNotNull($reservation->acceptProvider($provider->employees[0])->voucher_transaction);

        $this->makePayment($voucher, $provider, ['initiator' => VoucherTransaction::INITIATOR_SPONSOR]);
        $this->makePayment($voucher, $provider, ['state' => VoucherTransaction::STATE_CANCELED]);
        $this->makePayment($voucher, $otherProvider);

        $this->assertStep($provider, 'app', ['download' => false, 'demo_transaction' => false]);
        $this->assertStep($otherProvider, 'app', ['download' => true, 'demo_transaction' => true]);

        $this->makePayment($voucher, $provider);
        $this->assertStep($provider, 'app', ['download' => true, 'demo_transaction' => true]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testFundsStep(): void
    {
        $provider = $this->makeEmptyProvider();
        $fund = $this->makeSponsorFund();
        $this->assertStep($provider, 'funds', ['applied' => false, 'accepted' => false]);

        $fundProvider = $this->applyToFund($provider, $fund, FundProvider::STATE_PENDING);
        $this->assertStep($provider, 'funds', ['applied' => true, 'accepted' => false]);

        $fundProvider->update(['state' => FundProvider::STATE_ACCEPTED]);
        $this->assertStep($provider, 'funds', ['applied' => true, 'accepted' => true]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testFundProductsStep(): void
    {
        $provider = $this->makeEmptyProvider();

        $fund1 = $this->makeSponsorFund(['name' => 'Fund A'], productsRequired: true);
        $fund2 = $this->makeSponsorFund(['name' => 'Fund B'], productsRequired: true);
        $fundRejected = $this->makeSponsorFund(productsRequired: true);
        $fundArchived = $this->makeSponsorFund(['archived' => true], productsRequired: true);
        $fundNotRequired = $this->makeSponsorFund();

        // not applied by this provider
        $this->makeSponsorFund(productsRequired: true);

        $this->applyToFund($provider, $fundRejected, FundProvider::STATE_REJECTED);
        $this->applyToFund($provider, $fundArchived, FundProvider::STATE_ACCEPTED);
        $this->applyToFund($provider, $fundNotRequired, FundProvider::STATE_ACCEPTED);
        $this->assertStepMissing($provider, 'fund_products');

        $this->applyToFund($provider, $fund1, FundProvider::STATE_PENDING);
        $this->applyToFund($provider, $fund2, FundProvider::STATE_ACCEPTED);
        $this->assertStep($provider, 'fund_products', ["fund_$fund1->id" => false, "fund_$fund2->id" => false]);

        $this->makeTestProduct($provider);
        $this->assertStep($provider, 'fund_products', ["fund_$fund1->id" => true, "fund_$fund2->id" => true]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testStepsAreLimitedByPermissions(): void
    {
        $provider = $this->makeEmptyProvider();
        $this->applyToFund($provider, $this->makeSponsorFund(productsRequired: true), FundProvider::STATE_PENDING);

        $permissionSteps = [
            Permission::MANAGE_ORGANIZATION => ['organization'],
            Permission::MANAGE_OFFICES => ['offices'],
            Permission::MANAGE_EMPLOYEES => ['employees'],
            Permission::MANAGE_PRODUCTS => ['products', 'fund_products'],
            Permission::SCAN_VOUCHERS => ['app'],
            Permission::MANAGE_PROVIDER_FUNDS => ['funds'],
        ];

        foreach ($permissionSteps as $permission => $steps) {
            $employee = $this->makeTestEmployeeWithPermissions($provider, [$permission]);
            $checklist = $this->getChecklist($provider, $employee->identity);

            $this->assertSame($steps, array_column($checklist['steps'], 'key'), $permission);
            $this->assertSame(array_sum(array_column($checklist['steps'], 'total')), $checklist['total'], $permission);
        }

        $this->assertSame(
            ['organization', 'offices', 'employees', 'products', 'app', 'funds', 'fund_products'],
            array_column($this->getChecklist($provider)['steps'], 'key'),
        );
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testCompletedChecklist(): void
    {
        $provider = $this->makeEmptyProvider([
            'website' => 'https://example.com',
            'btw' => 'NL123456789B01',
        ]);

        $fund = $this->makeSponsorFund(productsRequired: true);

        $this->addLogo($provider);
        $this->makeOrganizationOffice($provider);
        $this->addPhoto($this->makeTestProduct($provider));
        $this->makeDemoTransaction($provider, DemoTransaction::STATE_ACCEPTED);
        $this->applyToFund($provider, $fund, FundProvider::STATE_ACCEPTED);

        $this->assertChecklist($provider, [
            'organization' => ['logo' => true, 'website' => true, 'btw' => true],
            'offices' => ['office' => true],
            'employees' => ['employee' => true],
            'products' => ['product' => true, 'photos' => true],
            'app' => ['download' => true, 'demo_transaction' => true],
            'funds' => ['applied' => true, 'accepted' => true],
            'fund_products' => ["fund_$fund->id" => true],
        ], done: 12, total: 12, percentage: 100);
    }

    /**
     * @return void
     */
    public function testChecklistAccess(): void
    {
        $provider = $this->makeEmptyProvider();
        $otherProvider = $this->makeEmptyProvider();

        $this->makeChecklistRequest($provider, false)->assertUnauthorized();
        $this->makeChecklistRequest($provider, $otherProvider->identity)->assertForbidden();
        $this->makeChecklistRequest($provider, $provider->identity)->assertSuccessful();
    }

    /**
     * @param array $data
     * @return Organization
     */
    protected function makeEmptyProvider(array $data = []): Organization
    {
        return $this->makeTestProviderOrganization($this->makeIdentity($this->makeUniqueEmail('provider_')), [
            'website' => '',
            'btw' => '',
            ...$data,
        ]);
    }

    /**
     * @param array $fundData
     * @param bool $productsRequired
     * @throws Throwable
     * @return Fund
     */
    protected function makeSponsorFund(array $fundData = [], bool $productsRequired = false): Fund
    {
        $sponsor = $this->makeTestOrganization($this->makeIdentity($this->makeUniqueEmail('sponsor_')));

        return $this->makeTestFund($sponsor, $fundData, [
            'provider_products_required' => $productsRequired,
        ]);
    }

    /**
     * @param Organization $provider
     * @param Fund $fund
     * @param string $state
     * @return FundProvider
     */
    protected function applyToFund(Organization $provider, Fund $fund, string $state): FundProvider
    {
        return tap($this->makeTestFundProvider($provider, $fund))->update(['state' => $state]);
    }

    /**
     * @param Organization|null $provider
     * @param string $state
     * @return DemoTransaction
     */
    protected function makeDemoTransaction(?Organization $provider, string $state): DemoTransaction
    {
        return DemoTransaction::create([
            'token' => token_generator()->generate(16),
            'state' => $state,
            'organization_id' => $provider?->id,
        ]);
    }

    /**
     * @param Voucher $voucher
     * @param Organization $provider
     * @param array $attributes
     * @return VoucherTransaction
     */
    protected function makePayment(Voucher $voucher, Organization $provider, array $attributes = []): VoucherTransaction
    {
        return $voucher->makeTransaction([
            'amount' => 1,
            'organization_id' => $provider->id,
            ...$attributes,
        ]);
    }

    /**
     * @param Organization $provider
     * @return void
     */
    protected function addLogo(Organization $provider): void
    {
        $provider->logo()->create($this->makeMediaData('organization_logo', $provider));
    }

    /**
     * @param Product $product
     * @return void
     */
    protected function addPhoto(Product $product): void
    {
        $product->photos()->create($this->makeMediaData('product_photo', $product->organization));
    }

    /**
     * @param string $type
     * @param Organization $provider
     * @return array
     */
    protected function makeMediaData(string $type, Organization $provider): array
    {
        return [
            'uid' => token_generator()->generate(32),
            'ext' => 'jpg',
            'type' => $type,
            'original_name' => 'media.jpg',
            'identity_address' => $provider->identity_address,
        ];
    }

    /**
     * @param Organization $provider
     * @param Identity|false $identity
     * @return TestResponse
     */
    protected function makeChecklistRequest(Organization $provider, Identity|false $identity): TestResponse
    {
        return $this->getJson(
            "/api/v1/platform/organizations/$provider->id/provider/checklist",
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $provider
     * @param Identity|null $identity
     * @return array
     */
    protected function getChecklist(Organization $provider, ?Identity $identity = null): array
    {
        return $this->makeChecklistRequest($provider, $identity ?: $provider->identity)
            ->assertSuccessful()
            ->json('data');
    }

    /**
     * @param Organization $provider
     * @param array<string, array<string, bool>> $steps
     * @param int $done
     * @param int $total
     * @param int $percentage
     * @return void
     */
    protected function assertChecklist(
        Organization $provider,
        array $steps,
        int $done,
        int $total,
        int $percentage,
    ): void {
        $checklist = $this->getChecklist($provider);

        $this->assertSame($steps, array_map(
            fn (array $step) => array_column($step['points'], 'done', 'key'),
            array_column($checklist['steps'], null, 'key'),
        ));

        $this->assertSame($done, $checklist['done']);
        $this->assertSame($total, $checklist['total']);
        $this->assertSame($percentage, $checklist['percentage']);
    }

    /**
     * @param Organization $provider
     * @param string $key
     * @param array<string, bool> $points
     * @return void
     */
    protected function assertStep(Organization $provider, string $key, array $points): void
    {
        $step = array_column($this->getChecklist($provider)['steps'], null, 'key')[$key] ?? null;

        $this->assertNotNull($step, "Step \"$key\" is missing.");
        $this->assertSame($points, array_column($step['points'], 'done', 'key'));
        $this->assertSame(count(array_filter($points)), $step['done']);
        $this->assertSame(count($points), $step['total']);
    }

    /**
     * @param Organization $provider
     * @param string $key
     * @return void
     */
    protected function assertStepMissing(Organization $provider, string $key): void
    {
        $this->assertNotContains($key, array_column($this->getChecklist($provider)['steps'], 'key'));
    }
}
