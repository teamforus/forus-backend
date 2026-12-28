<?php

namespace Tests\Feature;

use App\Models\Fund;
use App\Models\FundProductLimit;
use App\Models\FundProvider;
use App\Models\Identity;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductReservation;
use App\Models\Role;
use App\Models\Voucher;
use App\Scopes\Builders\ProductSubQuery;
use Exception;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Traits\MakesProductReservations;
use Tests\Traits\MakesTestFundProductLimits;
use Tests\Traits\MakesTestFunds;
use Throwable;

class FundProductLimitTest extends TestCase
{
    use MakesTestFunds;
    use DatabaseTransactions;
    use MakesProductReservations;
    use MakesTestFundProductLimits;

    /**
     * @throws Throwable
     * @return void
     */
    public function testShowFundProductLimitEndpointAuthorization(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity(), [
            'allow_fund_product_limits' => true,
        ]);
        $fund = $this->makeTestFund($organization);
        $fundProductLimit = $this->makeFundProductLimit($fund);

        $otherOrganization = $this->makeTestOrganization($this->makeIdentity(), [
            'allow_fund_product_limits' => true,
        ]);
        $otherFund = $this->makeTestFund($otherOrganization);
        $otherFundProductLimit = $this->makeFundProductLimit($otherFund);

        $this->apiGetFundProductLimitRequest($organization, $fundProductLimit, $organization->identity)
            ->assertSuccessful()
            ->assertJsonPath('data.id', $fundProductLimit->id);

        $this->apiGetFundProductLimitRequest($organization, $otherFundProductLimit, $organization->identity)
            ->assertForbidden();
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testIndexFundFilterAllowsManageProvidersPermission(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity(), [
            'allow_fund_product_limits' => true,
        ]);
        $fund = $this->makeTestFund($organization);
        $fundProductLimit = $this->makeFundProductLimit($fund);

        $role = Role::create(['key' => token_generator()->generate(32)]);
        $role->attachPermissions([Permission::MANAGE_PROVIDERS]);

        $employeeIdentity = $this->makeIdentity($this->makeUniqueEmail());
        $organization->addEmployee($employeeIdentity, [$role->id]);

        $this->apiGetFundProductLimitsRequest($organization, ['fund_id' => $fund->id], $employeeIdentity)
            ->assertSuccessful()
            ->assertJsonPath('data.0.id', $fundProductLimit->id);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testIndexOnlyReturnsAvailableFundProductLimits(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity(), [
            'allow_fund_product_limits' => true,
        ]);

        $fund = $this->makeTestFund($organization);
        $fundProductLimit = $this->makeFundProductLimit($fund);

        $externalFund = $this->makeTestFund($organization, ['external' => true]);
        $this->makeFundProductLimit($externalFund);

        $unconfiguredFund = $this->makeTestFund($organization, [], ['is_configured' => false]);
        $this->makeFundProductLimit($unconfiguredFund);

        $closedFund = $this->makeTestFund($organization);
        $closedFund->update(['state' => Fund::STATE_CLOSED]);
        $this->makeFundProductLimit($closedFund);

        $this->apiGetFundProductLimitsRequest($organization, [], $organization->identity)
            ->assertSuccessful()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $fundProductLimit->id);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testStoreValidatesProductsForSelectedFund(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity(), [
            'allow_fund_product_limits' => true,
        ]);

        $fund = $this->makeTestFund($organization);
        $otherFund = $this->makeTestFund($organization);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $product = $this->createProductForReservation($provider, [$otherFund]);

        $this->apiMakeFundProductLimitRequest(
            $organization,
            [
                'fund_id' => $fund->id,
                'state' => FundProductLimit::STATE_ACTIVE,
                'type' => FundProductLimit::SCOPE_ONLY_SELECTED,
                'limit' => 1,
                'products' => [$product->id],
            ],
            $organization->identity,
        )->assertJsonValidationErrorFor('products.0');
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testStoreAcceptsOnlyApprovedProductsForSelectedFund(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity(), [
            'allow_fund_product_limits' => true,
        ]);
        $fund = $this->makeTestFund($organization);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $product = $this->makeTestProduct($provider);

        $product->fund_providers()->firstOrCreate([
            'organization_id' => $provider->id,
            'fund_id' => $fund->id,
            'state' => FundProvider::STATE_PENDING,
            'allow_budget' => true,
            'allow_products' => true,
        ]);

        $this->apiMakeFundProductLimitRequest(
            $organization,
            [
                'fund_id' => $fund->id,
                'state' => FundProductLimit::STATE_ACTIVE,
                'type' => FundProductLimit::SCOPE_ONLY_SELECTED,
                'limit' => 1,
                'products' => [$product->id],
            ],
            $organization->identity,
        )->assertJsonValidationErrorFor('products.0');
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testStorePersistsFundProductLimitProducts(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity(), [
            'allow_fund_product_limits' => true,
        ]);
        $fund = $this->makeTestFund($organization);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $product = $this->createProductForReservation($provider, [$fund]);

        $response = $this->apiMakeFundProductLimitRequest(
            $organization,
            [
                'fund_id' => $fund->id,
                'state' => FundProductLimit::STATE_ACTIVE,
                'type' => FundProductLimit::SCOPE_ONLY_SELECTED,
                'limit' => 2,
                'products' => [$product->id],
            ],
            $organization->identity,
        )
            ->assertSuccessful()
            ->assertJsonPath('data.fund_id', $fund->id)
            ->assertJsonPath('data.products.0.id', $product->id);

        $fundProductLimit = FundProductLimit::find($response->json('data.id'));

        $this->assertNotNull($fundProductLimit);
        $this->assertSame($fund->id, $fundProductLimit->fund_id);
        $this->assertSame(FundProductLimit::STATE_ACTIVE, $fundProductLimit->state);
        $this->assertSame(FundProductLimit::SCOPE_ONLY_SELECTED, $fundProductLimit->type);
        $this->assertEquals(2, $fundProductLimit->limit);
        $this->assertSame([$product->id], $fundProductLimit->products()->pluck('products.id')->all());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testUpdatePersistsFundProductLimitProducts(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity(), [
            'allow_fund_product_limits' => true,
        ]);
        $fund = $this->makeTestFund($organization);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $productA = $this->createProductForReservation($provider, [$fund]);
        $productB = $this->createProductForReservation($provider, [$fund]);
        $fundProductLimit = $this->makeFundProductLimit(
            $fund,
            FundProductLimit::SCOPE_ONLY_SELECTED,
            1,
            [$productA->id],
        );

        $this->apiUpdateFundProductLimitRequest(
            $organization,
            $fundProductLimit,
            [
                'fund_id' => $fund->id,
                'state' => FundProductLimit::STATE_INACTIVE,
                'type' => FundProductLimit::SCOPE_ONLY_SELECTED,
                'limit' => 2,
                'products' => [$productB->id],
            ],
            $organization->identity,
        )
            ->assertSuccessful()
            ->assertJsonPath('data.state', FundProductLimit::STATE_INACTIVE)
            ->assertJsonPath('data.products.0.id', $productB->id);

        $fundProductLimit->refresh();

        $this->assertSame($fund->id, $fundProductLimit->fund_id);
        $this->assertSame(FundProductLimit::STATE_INACTIVE, $fundProductLimit->state);
        $this->assertSame(FundProductLimit::SCOPE_ONLY_SELECTED, $fundProductLimit->type);
        $this->assertEquals(2, $fundProductLimit->limit);
        $this->assertSame([$productB->id], $fundProductLimit->products()->pluck('products.id')->all());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testUnavailableFundProductLimitsAreDenied(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity(), [
            'allow_fund_product_limits' => true,
        ]);

        $externalFund = $this->makeTestFund($organization, ['external' => true]);
        $unconfiguredFund = $this->makeTestFund($organization, [], ['is_configured' => false]);
        $closedFund = $this->makeTestFund($organization);
        $closedFund->update(['state' => Fund::STATE_CLOSED]);

        foreach ([$externalFund, $unconfiguredFund, $closedFund] as $fund) {
            $fundProductLimit = $this->makeFundProductLimit($fund);

            $this->apiGetFundProductLimitRequest($organization, $fundProductLimit, $organization->identity)
                ->assertForbidden();
            $this->apiUpdateFundProductLimitRequest($organization, $fundProductLimit, [
                'fund_id' => $fund->id,
                'state' => FundProductLimit::STATE_ACTIVE,
                'type' => FundProductLimit::SCOPE_ALL_EXCEPT_SELECTED,
                'limit' => 1,
                'products' => [],
            ], $organization->identity)->assertForbidden();
            $this->apiDeleteFundProductLimitRequest($organization, $fundProductLimit, $organization->identity)
                ->assertForbidden();

            $this->assertNotNull($fundProductLimit->fresh());
        }
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testFundProductLimitCountsReservationsWithinFundOnly(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fundA = $this->makeTestFund($organization);
        $fundB = $this->makeTestFund($organization);

        $voucherA = $fundA->makeVoucher($organization->identity, [
            'state' => Voucher::STATE_ACTIVE,
        ], amount: 10000);
        $voucherB = $fundB->makeVoucher($organization->identity, [
            'state' => Voucher::STATE_ACTIVE,
        ], amount: 10000);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $productA = $this->createProductForReservation($provider, [$fundA]);
        $productB = $this->createProductForReservation($provider, [$fundA]);
        $otherFundProduct = $this->createProductForReservation($provider, [$fundB]);

        $this->makeFundProductLimit($fundA);

        $this->createReservation($voucherB, $otherFundProduct);
        $this->createReservation($voucherA, $productA);
        $this->createReservation($voucherA, $productB, false);
    }

    /**
     * Make 3 products (A,B,C)
     * Assert reservation is available for all
     * Create fund product limit scope ONLY_SELECTED and two products (A,B) with limit 1
     * Reserve product A
     * Assert product B not available to reserve
     * Assert product C is available as it not in limit
     * Assert product A can still be reserved (if voucher has limit_multiplier = 2).
     * @throws Throwable
     * @return void
     */
    public function testFundProductLimitCaseScopeOnlySelected(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        $voucher = $fund->makeVoucher($fund->organization->identity, [
            'state' => Voucher::STATE_ACTIVE,
        ], amount: 10000, limitMultiplier: 2);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $productA = $this->createProductForReservation($provider, [$fund]);
        $productB = $this->createProductForReservation($provider, [$fund]);
        $productC = $this->createProductForReservation($provider, [$fund]);

        DB::beginTransaction();
        $this->createReservation($voucher, $productA);
        $this->createReservation($voucher, $productB);
        $this->createReservation($voucher, $productC);
        DB::rollBack();

        $this->makeFundProductLimit($fund, FundProductLimit::SCOPE_ONLY_SELECTED, 1, [$productA->id, $productB->id]);

        $this->createReservation($voucher, $productA);
        $this->createReservation($voucher, $productB, false);
        $this->createReservation($voucher, $productC);
        $this->createReservation($voucher, $productA);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testDirectPurchaseConsumesOneDistinctProductSlot(): void
    {
        Config::set('forus.transactions.hard_limit', 0);

        $fund = $this->makeTestFund($this->makeTestOrganization($this->makeIdentity()));
        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $owner = $this->makeIdentity();
        $voucher = $this->makeTestVoucher($fund, $owner, amount: 200, limitMultiplier: 3);
        $otherVoucher = $this->makeTestVoucher($fund, $owner, amount: 200);
        $headers = $this->makeWebshopHeaders($owner, $fund);
        $productA = $this->createProductForReservation($provider, [$fund]);
        $productB = $this->createProductForReservation($provider, [$fund]);
        $productC = $this->createProductForReservation($provider, [$fund]);

        $this->makeFundProductLimit($fund, FundProductLimit::SCOPE_ONLY_SELECTED, 2, [
            $productA->id, $productB->id, $productC->id,
        ]);

        $seller = $provider->identity;
        $this->makeProviderVoucherTransaction($voucher, $provider, ['product_id' => $productA->id], $seller);
        $this->createReservation($voucher, $productA);
        $this->makeProviderVoucherTransaction($voucher, $provider, ['product_id' => $productB->id], $seller);

        $this
            ->apiGetReservationOptionsRequest($productC->id, $headers)
            ->assertOk()
            ->assertJsonPath('data.direct_voucher_ids', [$otherVoucher->id]);

        $this
            ->makeReservationStoreRequest($voucher, $productC)
            ->assertUnprocessable()
            ->assertJsonPath('errors.product_id.0', __('validation.product_reservation.no_identity_stock'));

        $this
            ->makeProviderVoucherTransactionRequest($voucher, $provider, ['product_id' => $productC->id], $seller)
            ->assertUnprocessable()
            ->assertJsonValidationErrorFor('product_id');

        $this->assertFalse($voucher->transactions()->where('product_id', $productC->id)->exists());
        $this->createReservation($voucher, $productA);
    }

    /**
     * Product B passes preflight, but another booking consumes its fund allowance before submission.
     *
     * @throws Throwable
     * @return void
     */
    public function testReservationLockRefusesReachedFundProductLimit(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        $voucher = $fund->makeVoucher($fund->organization->identity, [
            'state' => Voucher::STATE_ACTIVE,
        ], amount: 10000, limitMultiplier: 2);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $productA = $this->createProductForReservation($provider, [$fund]);
        $productB = $this->createProductForReservation($provider, [$fund]);
        $productC = $this->createProductForReservation($provider, [$fund]);

        $this->makeFundProductLimit($fund, FundProductLimit::SCOPE_ONLY_SELECTED, 1, [$productA->id, $productB->id]);

        $headers = $this->makeWebshopHeaders($organization->identity, $fund);
        $fields = $this->reservationFields($productB, $voucher);

        $this->apiValidateReservationFieldsRequest($fields, $headers)->assertSuccessful();
        $this->createReservation($voucher, $productA);

        $this
            ->apiStoreProductReservationRequest($fields, $headers)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors([
                'product_id' => __('validation.product_reservation.no_identity_stock'),
            ]);

        $this->assertDatabaseMissing('product_reservations', [
            'voucher_id' => $voucher->id,
            'product_id' => $productB->id,
        ]);

        $this->createReservation($voucher, $productA);
        $this->createReservation($voucher, $productC);
    }

    /**
     * Make 4 products (A,B,C,D)
     * Create fund product limit scope ALL_EXCEPT_SELECTED and one product (A) with limit 2
     * Reserve product A (as it excluded)
     * Assert product B available to reserve and reserve it
     * Assert product C available to reserve and reserve it
     * Assert product D is not available to reserve.
     * @throws Throwable
     * @return void
     */
    public function testFundProductLimitCaseScopeAllExceptSelected(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        $voucher = $fund->makeVoucher($fund->organization->identity, [
            'state' => Voucher::STATE_ACTIVE,
        ], amount: 10000);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $productA = $this->createProductForReservation($provider, [$fund]);
        $productB = $this->createProductForReservation($provider, [$fund]);
        $productC = $this->createProductForReservation($provider, [$fund]);
        $productD = $this->createProductForReservation($provider, [$fund]);

        $this->makeFundProductLimit($fund, FundProductLimit::SCOPE_ALL_EXCEPT_SELECTED, 2, [$productA->id]);

        $this->createReservation($voucher, $productA);
        $this->createReservation($voucher, $productB);
        $this->createReservation($voucher, $productC);
        $this->createReservation($voucher, $productD, false);
    }

    /**
     * Make 3 products (A,B,C)
     * Create fund product limit scope ALL_EXCEPT_SELECTED with limit 2
     * Reserve products A and B
     * Assert product A can still be reserved again because it is already counted
     * Assert product C is not available because it would add a third distinct product.
     * @throws Throwable
     * @return void
     */
    public function testFundProductLimitCaseScopeAllExceptSelectedAllowsRepeatReservation(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        $voucher = $fund->makeVoucher($fund->organization->identity, [
            'state' => Voucher::STATE_ACTIVE,
        ], amount: 10000, limitMultiplier: 2);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $productA = $this->createProductForReservation($provider, [$fund]);
        $productB = $this->createProductForReservation($provider, [$fund]);
        $productC = $this->createProductForReservation($provider, [$fund]);

        $this->makeFundProductLimit($fund, FundProductLimit::SCOPE_ALL_EXCEPT_SELECTED, 2);

        $this->createReservation($voucher, $productA);
        $this->createReservation($voucher, $productB);
        $this->createReservation($voucher, $productA);
        $this->createReservation($voucher, $productC, false);
    }

    /**
     * Make 4 products (A,B,C,D)
     * Create fund product limit scope ONLY_SELECTED and products (A,B,D) with limit 2
     * Create fund product limit scope ONLY_SELECTED and products (A,B,C) with limit 1
     * Reserve product A
     * Assert product B is not available to reserve (as it’s part of limit #2)
     * Assert product C is not available to reserve (as it’s part of limit #2)
     * Assert product D is available to reserve (as part of limits #1).
     * @throws Throwable
     * @return void
     */
    public function testFundProductLimitCaseTwoLimits(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        $voucher = $fund->makeVoucher($fund->organization->identity, [
            'state' => Voucher::STATE_ACTIVE,
        ], amount: 10000);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $productA = $this->createProductForReservation($provider, [$fund]);
        $productB = $this->createProductForReservation($provider, [$fund]);
        $productC = $this->createProductForReservation($provider, [$fund]);
        $productD = $this->createProductForReservation($provider, [$fund]);

        $this->makeFundProductLimit(
            $fund,
            FundProductLimit::SCOPE_ONLY_SELECTED,
            2,
            [$productA->id, $productB->id, $productD->id],
        );
        $this->makeFundProductLimit(
            $fund,
            FundProductLimit::SCOPE_ONLY_SELECTED,
            1,
            [$productA->id, $productB->id, $productC->id],
        );

        $this->createReservation($voucher, $productA);
        $this->createReservation($voucher, $productB, false);
        $this->createReservation($voucher, $productC, false);
        $this->createReservation($voucher, $productD);
    }

    /**
     * Make 4 products (A,B,C,D)
     * Create fund product limit scope ALL_EXCEPT_SELECTED and products (A,B) with limit 2
     * Create fund product limit scope ONLY_SELECTED and products (A,B,C) with limit 1
     * Reserve product A
     * Assert product B is not available to reserve (as it’s part of limit #2)
     * Assert product C is not available to reserve (as it’s part of limit #2)
     * Assert product D is available to reserve (as part of limits #1).
     * @throws Throwable
     * @return void
     */
    public function testFundProductLimitCaseTwoDifferentScopes(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        $voucher = $fund->makeVoucher($fund->organization->identity, [
            'state' => Voucher::STATE_ACTIVE,
        ], amount: 10000);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $productA = $this->createProductForReservation($provider, [$fund]);
        $productB = $this->createProductForReservation($provider, [$fund]);
        $productC = $this->createProductForReservation($provider, [$fund]);
        $productD = $this->createProductForReservation($provider, [$fund]);

        $this->makeFundProductLimit(
            $fund,
            FundProductLimit::SCOPE_ALL_EXCEPT_SELECTED,
            2,
            [$productA->id, $productB->id],
        );
        $this->makeFundProductLimit(
            $fund,
            FundProductLimit::SCOPE_ONLY_SELECTED,
            1,
            [$productA->id, $productB->id, $productC->id],
        );

        $this->createReservation($voucher, $productA);
        $this->createReservation($voucher, $productB, false);
        $this->createReservation($voucher, $productC, false);
        $this->createReservation($voucher, $productD);
    }

    /**
     * Make 3 products (A,B,C)
     * Create fund product limit scope ONLY_SELECTED and two products (A,B) with limit 1
     * Reserve product A, assert that product B not available to reserve
     * Cancel Reservation for product A
     * Assert product B is available to reserve and reserve it
     * Assert product C is available as it not in limit.
     * @throws Throwable
     * @return void
     */
    public function testFundProductLimitCaseCanceledReservation(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        $voucher = $fund->makeVoucher($fund->organization->identity, [
            'state' => Voucher::STATE_ACTIVE,
        ], amount: 10000);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $productA = $this->createProductForReservation($provider, [$fund]);
        $productB = $this->createProductForReservation($provider, [$fund]);
        $productC = $this->createProductForReservation($provider, [$fund]);

        $this->makeFundProductLimit($fund, FundProductLimit::SCOPE_ONLY_SELECTED, 1, [$productA->id, $productB->id]);

        $reservationA = $this->createReservation($voucher, $productA);
        $this->createReservation($voucher, $productB, false);

        $reservationA->rejectOrCancelProvider($organization->employees()->first());
        $this->createReservation($voucher, $productB);
        $this->createReservation($voucher, $productC);
    }

    /**
     * Make 3 products (A,B,C)
     * Create fund product limit scope ONLY_SELECTED and two products (A,B) with limit 1
     * Create fund product limit scope ONLY_SELECTED and two products (A,C) with limit 1
     * Reserve product A
     * Assert product B not available to reserve (as part of limit 1)
     * Assert product C not available to reserve (as part of limit 2)
     * Deactivate limit 1
     * Assert product B is available to reserve.
     * @throws Throwable
     * @return void
     */
    public function testFundProductLimitCaseLimitDeactivate(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        $voucher = $fund->makeVoucher($fund->organization->identity, [
            'state' => Voucher::STATE_ACTIVE,
        ], amount: 10000);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $productA = $this->createProductForReservation($provider, [$fund]);
        $productB = $this->createProductForReservation($provider, [$fund]);
        $productC = $this->createProductForReservation($provider, [$fund]);

        $limit1 = $this->makeFundProductLimit(
            $fund,
            FundProductLimit::SCOPE_ONLY_SELECTED,
            1,
            [$productA->id, $productB->id],
        );
        $this->makeFundProductLimit($fund, FundProductLimit::SCOPE_ONLY_SELECTED, 1, [$productA->id, $productC->id]);

        $this->createReservation($voucher, $productA);
        $this->createReservation($voucher, $productB, false);
        $this->createReservation($voucher, $productC, false);

        $limit1->update(['state' => FundProductLimit::STATE_INACTIVE]);

        $this->createReservation($voucher, $productB);
    }

    /**
     * Create fund product limit by amount (budget) with limit 50.50
     * Assert limit_by and formatted limit are returned
     * Update the limit without limit_by and assert it stays limited by amount
     * Assert decimal limit is not accepted when limited by products.
     * @throws Throwable
     * @return void
     */
    public function testStoreAndUpdateFundProductLimitByAmount(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity(), [
            'allow_fund_product_limits' => true,
        ]);

        $fund = $this->makeTestFund($organization);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $product = $this->createProductForReservation($provider, [$fund]);

        $data = [
            'fund_id' => $fund->id,
            'state' => FundProductLimit::STATE_ACTIVE,
            'type' => FundProductLimit::SCOPE_ONLY_SELECTED,
            'products' => [$product->id],
        ];

        $response = $this->apiMakeFundProductLimitRequest($organization, [
            ...$data,
            'limit_by' => FundProductLimit::LIMIT_BY_AMOUNT,
            'limit' => 50.5,
        ], $organization->identity)
            ->assertSuccessful()
            ->assertJsonPath('data.limit_by', FundProductLimit::LIMIT_BY_AMOUNT)
            ->assertJsonPath('data.limit', '50.50')
            ->assertJsonPath('data.limit_locale', '€ 50,50');

        $fundProductLimit = FundProductLimit::find($response->json('data.id'));

        $this->apiUpdateFundProductLimitRequest($organization, $fundProductLimit, [
            ...$data,
            'limit' => 70.25,
        ], $organization->identity)
            ->assertSuccessful()
            ->assertJsonPath('data.limit_by', FundProductLimit::LIMIT_BY_AMOUNT)
            ->assertJsonPath('data.limit', '70.25');

        $this->apiUpdateFundProductLimitRequest($organization, $fundProductLimit, [
            ...$data,
            'limit_by' => FundProductLimit::LIMIT_BY_PRODUCTS,
            'limit' => 1.5,
        ], $organization->identity)->assertJsonValidationErrorFor('limit');

        $this->apiUpdateFundProductLimitRequest($organization, $fundProductLimit, [
            ...$data,
            'limit_by' => FundProductLimit::LIMIT_BY_PRODUCTS,
            'limit' => 2,
        ], $organization->identity)
            ->assertSuccessful()
            ->assertJsonPath('data.limit_by', FundProductLimit::LIMIT_BY_PRODUCTS)
            ->assertJsonPath('data.limit', 2);
    }

    /**
     * Two €40 products share a €100 limit. Reserving one leaves room for one unit of the other.
     *
     * @throws Throwable
     * @return void
     */
    public function testProductAvailabilityReflectsRemainingAmountLimit(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);
        $voucher = $fund->makeVoucher(
            $organization->identity,
            ['state' => Voucher::STATE_ACTIVE],
            amount: 200,
            limitMultiplier: 3,
        );

        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $product1 = $this->createProductForReservation($provider, [$fund], 40);
        $product2 = $this->createProductForReservation($provider, [$fund], 40);

        $this->makeFundProductLimit(
            $fund,
            FundProductLimit::SCOPE_ONLY_SELECTED,
            100,
            [$product1->id, $product2->id],
            FundProductLimit::LIMIT_BY_AMOUNT,
        );

        $headers = $this->makeWebshopHeaders($organization->identity, $fund);
        $options = fn () => $this->apiGetReservationOptionsRequest($product2->id, $headers)->assertOk();

        $options()->assertJsonPath('data.vouchers.0.remaining_uses', 2);

        $this->createReservation($voucher, $product1);
        $options()->assertJsonPath('data.vouchers.0.remaining_uses', 1);

        $this->createReservation($voucher, $product2);
        $options()->assertJsonPath('data.vouchers', []);
        $this->assertSame(0, $this->getProductFundLimitAvailable($organization->identity, $fund, $product2));

        $this
            ->makeReservationStoreRequest($voucher, $product2)
            ->assertUnprocessable()
            ->assertJsonPath('errors.product_id.0', __('validation.product_reservation.no_identity_stock'));
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSubsidizedReservationConsumesOnlyVoucherDebit(): void
    {
        $sponsor = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($sponsor);
        $voucher = $fund->makeVoucher($this->makeIdentity(), amount: 200);
        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $subsidized = $this->createProductForReservation($provider, [$fund], 100);
        $regular = $this->createProductForReservation($provider, [$fund], 30);
        $other = $this->createProductForReservation($provider, [$fund], 1);

        $subsidized->getFundProviderProduct($fund)->update(['payment_type' => 'subsidy', 'amount' => 30]);
        $this->makeFundProductLimit($fund, limit: 100, limitBy: FundProductLimit::LIMIT_BY_AMOUNT);

        $reservation = $this->createReservation($voucher, $subsidized);
        $this->assertSame('70.00', $reservation->amount_voucher);
        $this->createReservation($voucher, $regular);
        $this->assertSame('100.00', $voucher->fresh()->amount_available);

        $this
            ->makeReservationStoreRequest($voucher, $other)
            ->assertUnprocessable()
            ->assertJsonPath('errors.product_id.0', __('validation.product_reservation.no_identity_stock'));
    }

    /**
     * Two €30 vouchers cannot pay for one €40 product when extra payments are disabled.
     *
     * @throws Throwable
     * @return void
     */
    public function testProductAvailabilityRequiresOneVoucherWithSufficientBalance(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);
        $voucher1 = $fund->makeVoucher($organization->identity, ['state' => Voucher::STATE_ACTIVE], amount: 30);
        $voucher2 = $fund->makeVoucher($organization->identity, ['state' => Voucher::STATE_ACTIVE], amount: 30);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $product = $this->createProductForReservation($provider, [$fund], 40);
        $product->update(['reservation_extra_payments' => Product::RESERVATION_EXTRA_PAYMENT_NO]);

        foreach ([$voucher1, $voucher2] as $voucher) {
            $this
                ->makeReservationStoreRequest($voucher, $product)
                ->assertUnprocessable()
                ->assertJsonPath('errors.product_id.0', __('validation.product_reservation.not_enough_voucher_funds'));
        }

        $headers = $this->makeWebshopHeaders($organization->identity, $fund);

        $this->apiGetReservationOptionsRequest($product->id, $headers)->assertOk()->assertJsonPath('data.vouchers', []);
    }

    /**
     * The same voucher must have enough balance and remaining product allowance.
     *
     * @throws Throwable
     * @return void
     */
    public function testProductAvailabilityRequiresBalanceAndAllowanceOnTheSameVoucher(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);
        $voucher1 = $fund->makeVoucher($organization->identity, ['state' => Voucher::STATE_ACTIVE], amount: 100);
        $voucher2 = $fund->makeVoucher($organization->identity, ['state' => Voucher::STATE_ACTIVE], amount: 30);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $product1 = $this->createProductForReservation($provider, [$fund], 40);
        $product2 = $this->createProductForReservation($provider, [$fund], 40);
        $product2->update(['reservation_extra_payments' => Product::RESERVATION_EXTRA_PAYMENT_NO]);

        $this->makeFundProductLimit($fund, FundProductLimit::SCOPE_ONLY_SELECTED, 1, [$product1->id, $product2->id]);
        $this->createReservation($voucher1, $product1);

        $this
            ->makeReservationStoreRequest($voucher1, $product2)
            ->assertUnprocessable()
            ->assertJsonPath('errors.product_id.0', __('validation.product_reservation.no_identity_stock'));

        $this
            ->makeReservationStoreRequest($voucher2, $product2)
            ->assertUnprocessable()
            ->assertJsonPath('errors.product_id.0', __('validation.product_reservation.not_enough_voucher_funds'));

        $headers = $this->makeWebshopHeaders($organization->identity, $fund);

        $this
            ->apiGetReservationOptionsRequest($product2->id, $headers)
            ->assertOk()
            ->assertJsonPath('data.vouchers', []);
    }

    /**
     * Make products A (20), B (30), C (20) and D (40) out of the limit
     * Create fund product limit by amount scope ONLY_SELECTED and products (A,B,C) with limit 50
     * Reserve product A two times (40)
     * Assert products A, B and C are not available to reserve (exceeds 50)
     * Assert product D is available as it not in limit.
     * @throws Throwable
     * @return void
     */
    public function testFundProductLimitByAmountSameProductTwice(): void
    {
        [$voucher, $productA, $productB, $productC, $productD] = $this->makeFundProductLimitByAmountCase();

        $this->createReservation($voucher, $productA);
        $this->createReservation($voucher, $productA);
        $this->createReservation($voucher, $productA, false);
        $this->createReservation($voucher, $productB, false);
        $this->createReservation($voucher, $productC, false);
        $this->createReservation($voucher, $productD);
    }

    /**
     * Make products A (20), B (30), C (20) and D (40) out of the limit
     * Create fund product limit by amount scope ONLY_SELECTED and products (A,B,C) with limit 50
     * Reserve product A and product B (50)
     * Assert products C and A are not available to reserve (exceeds 50).
     * @throws Throwable
     * @return void
     */
    public function testFundProductLimitByAmountBudgetReached(): void
    {
        [$voucher, $productA, $productB, $productC] = $this->makeFundProductLimitByAmountCase();

        $this->createReservation($voucher, $productA);
        $this->createReservation($voucher, $productB);
        $this->createReservation($voucher, $productC, false);
        $this->createReservation($voucher, $productA, false);
    }

    /**
     * Make products A (20), B (30), C (20) and D (40) out of the limit
     * Create fund product limit by amount scope ONLY_SELECTED and products (A,B,C) with limit 50
     * Reserve product B, assert it is not available to reserve again (exceeds 50)
     * Cancel reservation for product B
     * Assert product B is available to reserve again.
     * @throws Throwable
     * @return void
     */
    public function testFundProductLimitByAmountCanceledReservation(): void
    {
        [$voucher, , $productB] = $this->makeFundProductLimitByAmountCase();

        $reservation = $this->createReservation($voucher, $productB);
        $this->createReservation($voucher, $productB, false);

        $reservation->cancelByClient();
        $this->createReservation($voucher, $productB);
    }

    /**
     * Make products A (20), B (30), C (20) and D (40)
     * Create fund product limit by amount scope ALL_EXCEPT_SELECTED and product (A) with limit 60
     * Reserve products B and C (50)
     * Assert product D is not available to reserve (exceeds 60)
     * Assert product A is available as it excluded from the limit.
     * @throws Throwable
     * @return void
     */
    public function testFundProductLimitByAmountScopeAllExceptSelected(): void
    {
        [$voucher, $productA, $productB, $productC, $productD] = $this->makeFundProductLimitByAmountCase(
            FundProductLimit::SCOPE_ALL_EXCEPT_SELECTED,
            60,
        );

        $this->createReservation($voucher, $productB);
        $this->createReservation($voucher, $productC);
        $this->createReservation($voucher, $productD, false);
        $this->createReservation($voucher, $productA);
    }

    /**
     * Make 2 vouchers for the same identity in one fund and 2 products (A,B)
     * Create fund product limit scope ONLY_SELECTED and products (A,B) with limit 1
     * Reserve product A with voucher #1
     * Assert product B is not available to reserve with voucher #1
     * Assert product B is available to reserve with voucher #2 (limits are applied per voucher)
     * Assert product A is not available to reserve with voucher #2.
     * @throws Throwable
     * @return void
     */
    public function testFundProductLimitCaseTwoVouchers(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        $voucher1 = $fund->makeVoucher($organization->identity, [
            'state' => Voucher::STATE_ACTIVE,
        ], amount: 10000);

        $voucher2 = $fund->makeVoucher($organization->identity, [
            'state' => Voucher::STATE_ACTIVE,
        ], amount: 10000);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $productA = $this->createProductForReservation($provider, [$fund]);
        $productB = $this->createProductForReservation($provider, [$fund]);

        $this->makeFundProductLimit($fund, FundProductLimit::SCOPE_ONLY_SELECTED, 1, [$productA->id, $productB->id]);

        $this->createReservation($voucher1, $productA);
        $this->createReservation($voucher1, $productB, false);
        $this->createReservation($voucher2, $productB);
        $this->createReservation($voucher2, $productA, false);
    }

    /**
     * Make voucher #1 for identity and 3 products (A,B,C)
     * Create fund product limit scope ONLY_SELECTED and products (A,B,C) with limit 1
     * Reserve product A with voucher #1
     * Assert the first voucher has no remaining allowance for product C
     * Make voucher #2 for the same identity in the same fund
     * Assert product C has limit available for the fund (voucher #2 can still be used)
     * Reserve product B with voucher #2
     * Assert product C has no limit available for the fund (both vouchers reached the limit).
     * @throws Throwable
     * @return void
     */
    public function testFundProductLimitCaseTwoVouchersProductFunds(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        $voucher1 = $fund->makeVoucher($organization->identity, [
            'state' => Voucher::STATE_ACTIVE,
        ], amount: 10000);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $productA = $this->createProductForReservation($provider, [$fund]);
        $productB = $this->createProductForReservation($provider, [$fund]);
        $productC = $this->createProductForReservation($provider, [$fund]);

        $this->makeFundProductLimit($fund, FundProductLimit::SCOPE_ONLY_SELECTED, 1, [
            $productA->id, $productB->id, $productC->id,
        ]);

        $this->createReservation($voucher1, $productA);
        $this->assertEquals(0, $this->getProductFundLimitAvailable($organization->identity, $fund, $productC));

        $voucher2 = $fund->makeVoucher($organization->identity, [
            'state' => Voucher::STATE_ACTIVE,
        ], amount: 10000);

        $this->assertGreaterThan(0, $this->getProductFundLimitAvailable($organization->identity, $fund, $productC));

        $this->createReservation($voucher2, $productB);
        $this->assertEquals(0, $this->getProductFundLimitAvailable($organization->identity, $fund, $productC));
    }

    /**
     * Make 2 vouchers for the same identity in one fund and 2 products (1,2)
     * Set both voucher multipliers to 1 and product #1 allowance to 1 per voucher
     * Create fund product limit scope ONLY_SELECTED and products (1,2) with limit 1
     * Reserve product #1 with voucher #1
     * Reserve product #2 with voucher #2
     * Assert product #1 is not available with voucher #1 (product allowance reached)
     * Assert product #1 is not available with voucher #2 (fund product limit reached)
     * Assert product #1 has no limit available for the fund across both vouchers.
     * @throws Throwable
     * @return void
     */
    public function testFundProductLimitAvailabilityRequiresVoucherWithRemainingProductAllowance(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        $voucher1 = $fund->makeVoucher($organization->identity, [
            'state' => Voucher::STATE_ACTIVE,
        ], amount: 10000, limitMultiplier: 1);

        $voucher2 = $fund->makeVoucher($organization->identity, [
            'state' => Voucher::STATE_ACTIVE,
        ], amount: 10000, limitMultiplier: 1);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $product1 = $this->createProductForReservation($provider, [$fund]);
        $product2 = $this->createProductForReservation($provider, [$fund]);

        $product1->getFundProviderProduct($fund)->update([
            'limit_per_identity' => 1,
            'limit_per_identity_unlimited' => false,
        ]);

        $this->makeFundProductLimit($fund, FundProductLimit::SCOPE_ONLY_SELECTED, 1, [$product1->id, $product2->id]);

        $this->createReservation($voucher1, $product1);
        $this->createReservation($voucher2, $product2);
        $this->createReservation($voucher1, $product1, false);
        $this->createReservation($voucher2, $product1, false);

        $this->assertSame(0, $this->getProductFundLimitAvailable($organization->identity, $fund, $product1));
    }

    /**
     * @param Voucher $voucher
     * @param Product $product
     * @param bool $assertCreated
     * @return ProductReservation|null
     */
    public function createReservation(
        Voucher $voucher,
        Product $product,
        bool $assertCreated = true,
    ): ?ProductReservation {
        $fields = [
            'first_name' => $this->faker->firstName(),
            'last_name' => $this->faker->lastName(),
        ];

        $response = $this->makeReservationStoreRequest($voucher, $product, $fields);

        if ($assertCreated) {
            $response->assertSuccessful();

            $reservation = ProductReservation::find($response->json('data.id'));
            $this->assertNotNull($reservation);

            return $reservation;
        }

        // if $assertCreated = false we assert validation error for 'product_id'
        // because limits must be reached and validation for this product fail
        $response->assertJsonValidationErrorFor('product_id');

        return null;
    }

    /**
     * @param Identity $identity
     * @param Fund $fund
     * @param Product $product
     * @throws Exception
     * @return int|null
     */
    protected function getProductFundLimitAvailable(Identity $identity, Fund $fund, Product $product): ?int
    {
        return ProductSubQuery::appendReservationStats([
            'identity_id' => $identity->id,
            'fund_id' => $fund->id,
        ], Product::whereKey($product->id))->value('limit_available');
    }

    /**
     * Make products A (20), B (30), C (20) and D (40)
     * Create fund product limit by amount with given scope and limit:
     * ONLY_SELECTED - products (A,B,C) are limited, ALL_EXCEPT_SELECTED - product (A) is excluded.
     * @param string $type
     * @param int $limit
     * @throws Throwable
     * @return array
     */
    protected function makeFundProductLimitByAmountCase(
        string $type = FundProductLimit::SCOPE_ONLY_SELECTED,
        int $limit = 50,
    ): array {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        // limit multiplier allows to reserve the same product more than once
        $voucher = $fund->makeVoucher($fund->organization->identity, [
            'state' => Voucher::STATE_ACTIVE,
        ], amount: 10000, limitMultiplier: 3);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $productA = $this->createProductForReservation($provider, [$fund], 20);
        $productB = $this->createProductForReservation($provider, [$fund], 30);
        $productC = $this->createProductForReservation($provider, [$fund], 20);
        $productD = $this->createProductForReservation($provider, [$fund], 40);

        $this->makeFundProductLimit(
            $fund,
            $type,
            $limit,
            $type === FundProductLimit::SCOPE_ONLY_SELECTED
                ? [$productA->id, $productB->id, $productC->id]
                : [$productA->id],
            FundProductLimit::LIMIT_BY_AMOUNT,
        );

        return [$voucher, $productA, $productB, $productC, $productD];
    }
}
