<?php

namespace Tests\Feature;

use App\Mail\Vouchers\SendProductVoucherMail;
use App\Mail\Vouchers\SendVoucherMail;
use App\Mail\Vouchers\ShareProductVoucherMail;
use App\Models\Fund;
use App\Models\FundConfig;
use App\Models\FundPhysicalCardType;
use App\Models\FundProvider;
use App\Models\Identity;
use App\Models\PhysicalCard;
use App\Models\PhysicalCardType;
use App\Models\Product;
use App\Models\Voucher;
use App\Models\VoucherTransaction;
use App\Scopes\Builders\FundProviderQuery;
use App\Services\IdentityProviderService\Models\IdentityProviderConnection;
use App\Services\IdentityProviderService\Models\IdentityProviderMembership;
use Carbon\Carbon;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Random\RandomException;
use Tests\TestCase;
use Tests\TestCases\VoucherTestCases;
use Tests\Traits\MakesProductReservations;
use Tests\Traits\MakesRequesterVoucherPayouts;
use Tests\Traits\MakesTestFunds;
use Tests\Traits\MakesTestIdentityProviders;
use Tests\Traits\MakesTestOrganizations;
use Tests\Traits\MakesVoucherTransaction;
use Tests\Traits\TestsReservations;
use Tests\Traits\VoucherTestTrait;
use Throwable;

class VoucherTest extends TestCase
{
    use MakesTestFunds;
    use MakesTestIdentityProviders;
    use VoucherTestTrait;
    use TestsReservations;
    use DatabaseTransactions;
    use MakesTestOrganizations;
    use MakesVoucherTransaction;
    use MakesProductReservations;
    use MakesRequesterVoucherPayouts;

    /**
     * @var string
     */
    protected string $apiUrl = '/api/v1/platform/organizations/%s/sponsor/vouchers';

    /**
     * @var string
     */
    protected string $apiBaseUrl = '/api/v1/platform';

    /**
     * @throws Throwable
     * @return void
     */
    public function testVoucherIssuanceStoresBothIssuedAddressesBeforeCreatedEvent(): void
    {
        $owner = $this->makeIdentity();
        $fund = $this->makeTestFund($this->makeTestOrganization($this->makeIdentity()));
        $voucher = $this->makeTestVoucher($fund, $owner, amount: 100, dispatchCreated: false)->refresh();
        $issued = $voucher->tokens()->orderBy('need_confirmation')->pluck('address')->all();

        $this->assertNotSame($voucher->address, $voucher->address_with_confirmation);
        $this->assertSame([$voucher->address, $voucher->address_with_confirmation], $issued);

        $voucher->dispatchCreated();
        $this->assertSame($issued, $voucher->tokens()->orderBy('need_confirmation')->pluck('address')->all());

        $this
            ->apiGetVoucherRequest($owner, $voucher)
            ->assertOk()
            ->assertJsonPath('data.address', $voucher->address);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testWebshopVoucherDetailHistoryShowsRequesterDebits(): void
    {
        $owner = $this->makeIdentity();
        $fund = $this->makeTestFund($this->makeTestOrganization($this->makeIdentity()));
        $voucher = $this->makeTestVoucher($fund, $owner);

        $partialDebit = $voucher->makeTransaction(['amount' => 100, 'amount_voucher' => 70]);
        $fallbackDebit = $voucher->makeTransaction(['amount' => 20]);
        $zeroDebit = $voucher->makeTransaction(['amount' => 30, 'amount_voucher' => 0]);

        $transactionsById = $this
            ->apiGetVoucherRequest($owner, $voucher)
            ->assertOk()
            ->collect('data.transactions')
            ->keyBy('id');

        /**
         * @var VoucherTransaction $transaction
         * @var bool $expectedAmount
         */
        foreach ([[$partialDebit, 70], [$fallbackDebit, 20], [$zeroDebit, 0]] as [$transaction, $expectedAmount]) {
            $this->assertSame(currency_format($expectedAmount), $transactionsById[$transaction->id]['amount']);
            $this->assertSame(
                currency_format_locale($expectedAmount),
                $transactionsById[$transaction->id]['amount_locale'],
            );
        }
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testWebshopListsOnlyOwnVouchersInSelectedFunds(): void
    {
        $owner = $this->makeIdentity();
        $org = $this->makeTestOrganization($this->makeIdentity());
        $firstFund = $this->makeTestFund($org);
        $secondFund = $this->makeTestFund($org);

        $firstFundVoucher = $this->makeTestVoucher($firstFund, $owner);
        $secondFundVoucher = $this->makeTestVoucher($secondFund, $owner);

        $this->makeTestVoucher($this->makeTestFund($org), $owner);
        $this->makeTestVoucher($firstFund, $this->makeIdentity());

        $headers = $this->makeWebshopHeaders($owner, $firstFund);
        $response = $this->apiGetWebshopVouchersRequest($headers, ['fund_ids' => [$firstFund->id, $secondFund->id]]);

        $this->assertEqualsCanonicalizing(
            [$firstFundVoucher->id, $secondFundVoucher->id],
            $response->assertOk()->collect('data')->pluck('id')->all(),
        );
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testVoucherCaseBudgetVouchersRegular(): void
    {
        $this->processVoucherTestCase(VoucherTestCases::$featureTestCaseBudgetVouchers);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testVoucherCaseProductVouchers(): void
    {
        $this->processVoucherTestCase(VoucherTestCases::$featureTestCaseProductVouchers);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testVoucherCaseBudgetVouchersExceedAmount(): void
    {
        $this->processVoucherTestCase(VoucherTestCases::$featureTestCaseBudgetVouchersExceedAmount);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testVoucherCaseBudgetVouchersNoBSNExceedAmount(): void
    {
        $this->processVoucherTestCase(VoucherTestCases::$featureTestCaseBudgetVouchersNoBSNExceedAmount);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testVoucherCaseProductVouchersEdgeCases(): void
    {
        $this->processVoucherTestCase(VoucherTestCases::$featureTestCaseProductVouchersEdgeCases);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testVoucherCaseSubsidyFundBudgetVouchers(): void
    {
        $this->processVoucherTestCase(VoucherTestCases::$featureTestCaseSubsidyFundBudgetVouchers);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testVoucherCaseBudgetVouchersExcludedFields(): void
    {
        $this->processVoucherTestCase(VoucherTestCases::$featureTestCaseBudgetVouchersExcludedFields);
    }

    /**
     * @throws Throwable
     */
    public function testSponsorVouchersIndexFiltersByClientUid(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);
        $employee = $organization->employees()->first();
        $matchingVoucher = $this->makeTestVoucher($fund, voucherFields: [
            'client_uid' => 'client-uid-1',
            'employee_id' => $employee->id,
        ]);

        $otherVoucher = $this->makeTestVoucher($fund, voucherFields: [
            'client_uid' => 'client-uid-2',
            'employee_id' => $employee->id,
        ]);

        $response = $this->getJson(
            sprintf($this->apiUrl, $organization->id) . '?' . http_build_query([
                'fund_id' => $fund->id,
                'type' => 'fund_voucher',
                'source' => 'all',
                'client_uid' => $matchingVoucher->client_uid,
            ]),
            $this->makeApiHeaders($organization->identity),
        );

        $response->assertSuccessful();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $matchingVoucher->id);
        $response->assertJsonMissingPath('data.1.id');

        $this->assertNotEquals($matchingVoucher->id, $otherVoucher->id);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testVoucherFundFormulaProductMultiplier(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $identity = $this->makeIdentity(email: $this->makeUniqueEmail(), bsn: 123456789);

        $fund = $this->makeTestFund($organization, [], [
            'limit_generator_amount' => 100,
            'limit_voucher_total_amount' => 100,
            'generator_ignore_fund_budget' => true,
            'allow_prevalidations' => true,
        ]);

        $this->addTestCriteriaToFund($fund);

        $prevalidation = $this->makePrevalidationForTestCriteria($organization, $fund);
        $products = $this->makeProviderAndProducts($fund);

        $this->setFundFormulaProductsForFund($fund, Arr::random($products['approved'], 3), 'test_number');

        $prevalidation->assignToIdentity($identity);
        $this->makeVoucherForFundFormulaProduct($fund, $identity);
    }

    /**
     * @throws Exception
     * @throws Throwable
     * @return void
     */
    public function testDeactivateVoucherBySponsor(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        $this->makeProviderAndProducts($fund, 1);

        $voucher = $this->makeTestVoucher($fund, identity: $this->makeIdentity());
        $product = $this->findProductForReservation($voucher);

        $reservation = $this->makeReservation($voucher, $product);
        $response = $this->makeReservationGetRequest($reservation);

        $response->assertSuccessful();

        $headers = $this->makeApiHeaders($voucher->fund->organization->identity);
        $url = $this->getSponsorApiUrl($voucher, '/deactivate');

        $response = $this->patch($url, ['note' => $this->faker->sentence()], $headers);
        $response->assertSuccessful();

        $this->assertTrue($voucher->refresh()->isDeactivated(), 'Voucher deactivation failed');

        $reservation->refresh();
        $this->assertTrue($reservation->isCanceledBySponsor(), 'Reservation cancel failed');
    }

    /**
     * @throws Exception
     * @throws Throwable
     * @return void
     */
    public function testDeactivateVoucherByRequester(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization, [], ['allow_blocking_vouchers' => true]);

        $this->makeProviderAndProducts($fund, 1);

        $voucher = $this->makeTestVoucher($fund, identity: $this->makeIdentity());
        $product = $this->findProductForReservation($voucher);

        $reservation = $this->makeReservation($voucher, $product);
        $response = $this->makeReservationGetRequest($reservation);

        $response->assertSuccessful();

        $headers = $this->makeApiHeaders($voucher->identity);
        $url = $this->getIdentityApiUrl($voucher, '/deactivate');

        $response = $this->post($url, ['note' => $this->faker->sentence()], $headers);
        $response->assertSuccessful();

        $this->assertTrue($voucher->refresh()->isDeactivated(), 'Voucher deactivation failed');

        $reservation->refresh();
        $this->assertTrue($reservation->isCanceledByClient(), 'Reservation cancel failed');
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testVoucherTransactionsIncludeRequesterPayout(): void
    {
        $requester = $this->makeIdentity($this->makeUniqueEmail(), bsn: $this->randomFakeBsn());
        $sponsorOrganization = $this->makeTestOrganization($this->makeIdentity());
        $sponsorOrganization->forceFill(['allow_profiles' => true])->save();

        $fund = $this->makePayoutEnabledFund($sponsorOrganization);
        $result = $this->makePayoutVoucherViaApplication($requester, $fund);
        $voucher = $result['voucher'];
        $fundRequest = $result['fund_request'];

        $payout = $this->apiMakePayout([
            'voucher_id' => $voucher->id,
            'amount' => '50.00',
            'fund_request_id' => $fundRequest->id,
        ], $requester);

        $voucherResponse = $this->getJson(
            $this->getIdentityApiUrl($voucher),
            $this->makeApiHeaders($requester),
        );

        $voucherResponse->assertSuccessful();
        $voucherResponse->assertJsonFragment([
            'id' => $payout->id,
            'target' => VoucherTransaction::TARGET_PAYOUT,
        ]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorCanIssueAndAssignVouchersOnlyToActiveManagedRequesters(): void
    {
        $connection = $this->makeEntraConnection($this->makeTestOrganization($this->makeIdentity()));
        $membership = $this->makeIdentityProviderRequester($connection);
        $sponsor = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($sponsor);
        $headers = $this->makeApiHeaders($sponsor->identity);

        $data = [
            'fund_id' => $fund->id,
            'assign_by_type' => 'email',
            ...$this->makeVoucherData($fund, [
                'assign_by' => 'email', 'vouchers_count' => 1,
                'replacement' => ['email' => $membership->identity->email, 'amount' => 25],
            ], [])[0],
        ];

        $issued = $this->apiMakeVoucherAsSponsor($sponsor, $fund, $data, $sponsor->identity);
        $this->assertSame($membership->identity_id, $issued->identity_id);

        $unassigned = $this->makeTestVoucher($fund, amount: 25);

        foreach ([
            IdentityProviderMembership::PROVISIONING_STATUS_DISABLED,
            IdentityProviderMembership::PROVISIONING_STATUS_DELETED,
        ] as $status) {
            $membership->update(['provisioning_status' => $status]);

            $this->postJson($this->getApiUrl($fund, '/validate'), $data, $headers)
                ->assertJsonValidationErrors(['email' => __('validation.voucher.managed_requester_inactive')]);

            $this->apiMakeVoucherAsSponsorRequest($sponsor, $fund, $data, $sponsor->identity)
                ->assertJsonValidationErrors(['email' => __('validation.voucher.managed_requester_inactive')]);

            $this->patchJson($this->getSponsorApiUrl($unassigned, '/assign'), ['email' => $data['email']], $headers)
                ->assertJsonValidationErrors(['email' => __('validation.voucher.managed_requester_inactive')]);

            $this->assertNull($unassigned->refresh()->identity_id);
            $this->assertSame(2, $fund->vouchers()->count());
        }

        $membership->update(['provisioning_status' => IdentityProviderMembership::PROVISIONING_STATUS_ACTIVE]);

        $this->patchJson($this->getSponsorApiUrl($unassigned, '/assign'), ['email' => $data['email']], $headers)->assertSuccessful();
        $this->assertSame($membership->identity_id, $unassigned->refresh()->identity_id);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testVoucherActivationRequiresActiveRequesterButAllowsPausedSso(): void
    {
        $connection = $this->makeEntraConnection($this->makeTestOrganization($this->makeIdentity()));
        $membership = $this->makeIdentityProviderRequester($connection);
        $sponsor = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($sponsor);

        $voucher = $this->makeTestVoucher($fund, $membership->identity, [
            'state' => Voucher::STATE_DEACTIVATED,
        ], amount: 25);

        foreach ([
            IdentityProviderMembership::PROVISIONING_STATUS_DISABLED,
            IdentityProviderMembership::PROVISIONING_STATUS_DELETED,
        ] as $status) {
            $membership->update(['provisioning_status' => $status]);

            $this->patchJson($this->getSponsorApiUrl($voucher, '/activate'), [
                'note' => 'Activate voucher',
            ], $this->makeApiHeaders($sponsor->identity))->assertForbidden();

            $this->assertTrue($voucher->refresh()->isDeactivated());
        }

        $membership->update(['provisioning_status' => IdentityProviderMembership::PROVISIONING_STATUS_ACTIVE]);
        $connection->update(['status' => IdentityProviderConnection::STATUS_PAUSED]);

        $this->assertAbilityActivateVoucher($voucher);
    }

    /**
     * @param Fund $fund
     * @param Identity $identity
     * @throws Throwable
     * @return void
     */
    protected function makeVoucherForFundFormulaProduct(Fund $fund, Identity $identity): void
    {
        $startDate = Carbon::now();
        $headers = $this->makeApiHeaders($this->makeIdentityProxy($fund->organization->identity));

        $amount = random_int(1, $fund->getMaxAmountPerVoucher());

        $data = array_merge([
            'fund_id' => $fund->id,
            'assign_by_type' => 'email',
            'email' => $identity->primary_email->email,
            'activate' => true,
            'limit_multiplier' => 1,
            'expire_at' => now()->addDays(30)->format('Y-m-d'),
            'note' => $this->faker()->sentence(),
            'amount' => $amount,
        ], $this->recordsFields());

        $validateResponse = $this->postJson($this->getApiUrl($fund, '/validate'), $data, $headers);
        $uploadResponse = $this->postJson($this->getApiUrl($fund), $data, $headers);

        $validateResponse->assertSuccessful();
        $uploadResponse->assertSuccessful();

        /** @var Voucher $voucher */
        $voucher = $this->getVouchersBuilder($fund, $startDate, 'budget')->first();

        $this->assertNotNull($voucher);
        $this->assertFundFormulaProductVouchersCreatedByMainVoucher($voucher);
    }

    /**
     * @throws Throwable
     */
    protected function processVoucherTestCase(array $testCase): void
    {
        Cache::clear();

        $fund = $this->findFund($testCase['fund_id']);

        $fund->fund_config->forceFill($testCase['fund_config'] ?? [])->save();
        $fund->organization->forceFill($testCase['organization'] ?? [])->save();

        $this->addTestCriteriaToFund($fund);
        $products = $this->makeProviderAndProducts($fund);

        $this->setFundFormulaProductsForFund($fund, Arr::random($products['approved'], 3), 'test_number');

        foreach ($testCase['asserts'] as $assert) {
            $this->storeVoucher($fund, $assert, $products[$assert['product'] ?? 'approved']);
        }
    }

    /**
     * @param Fund $fund
     * @param array $assert
     * @param Product[] $products
     * @throws Throwable
     * @throws RandomException
     * @return void
     */
    protected function storeVoucher(Fund $fund, array $assert, array $products): void
    {
        $assert['vouchers_count'] = 1;
        $startDate = Carbon::now();
        $headers = $this->makeApiHeaders($this->makeIdentityProxy($fund->organization->identity));

        $data = [
            'fund_id' => $fund->id,
            'assign_by_type' => $assert['assign_by'] === 'client_uid' ? 'activation_code' : $assert['assign_by'],
            ...$this->makeVoucherData($fund, $assert, $products)[0],
        ];

        $validateResponse = $this->postJson($this->getApiUrl($fund, '/validate'), $data, $headers);
        $uploadResponse = $this->postJson($this->getApiUrl($fund), $data, $headers);

        if ($assert['assert_created']) {
            $validateResponse->assertSuccessful();
            $uploadResponse->assertSuccessful();

            $vouchersBuilder = $this->getVouchersBuilder($fund, $startDate, $assert['type'] ?? 'budget');
            $this->assertVouchersCreated($vouchersBuilder, $startDate, [$data], $assert);
            $vouchersBuilder->each(fn (Voucher $voucher) => $this->deleteVoucher($voucher));
        } else {
            $validateResponse->assertJsonValidationErrors($assert['assert_errors'] ?? []);
            $uploadResponse->assertJsonValidationErrors($assert['assert_errors'] ?? []);
        }
    }

    /**
     * @param Builder $query
     * @param Carbon $startDate
     * @param array $vouchers
     * @param array $assert
     * @throws Exception
     * @throws Throwable
     * @return void
     */
    protected function checkAsSponsor(
        Builder $query,
        Carbon $startDate,
        array $vouchers,
        array $assert
    ): void {
        $createdVouchers = $query->get();
        $this->assertEquals(count($vouchers), $createdVouchers->count());

        foreach ($vouchers as $voucherArr) {
            /** @var Voucher $voucher */
            $voucher = $createdVouchers->first(fn (Voucher $item) => $item->note === $voucherArr['note']);
            $this->assertNotNull($voucher);

            if ($voucher->isPending()) {
                $this->assertAbilityActivateVoucher($voucher);
                $this->assertAbilityDeactivateVoucher($voucher);
                $this->assertAbilityReactivateVoucher($voucher);
            }

            $this->assertAbilityAssignVoucher($voucher, $assert);
            $this->assertAbilityUpdateLimitMultiplier($voucher);
            $this->assertAbilityGenerateActivationCode($voucher);

            if ($assert['type'] === 'budget') {
                Cache::clear();

                $this->assertAbilityAssignPhysicalCard($voucher);
                $this->assertAbilityRemovePhysicalCard($voucher);
                $this->assertAbilityCreatePhysicalCardRequest($voucher);
                $this->assertAbilityCreateTransactions($voucher);
                $this->assertAbilityCreateTopUp($voucher);
            }
        }
    }

    /**
     * @param Voucher $voucher
     * @param array $assert
     * @throws Throwable
     * @return void
     */
    protected function assertAbilityAssignVoucher(Voucher $voucher, array $assert): void
    {
        $voucher->refresh();

        if (!$voucher->identity) {
            $startDate = Carbon::now();
            $params = [];
            $identity = null;
            $assign_by = $assert['sponsor_assign_by'] ?? 'bsn';
            $existingIdentity = $assert['sponsor_assign_existing_identity'] ?? true;

            if ($existingIdentity) {
                if ($assign_by === 'bsn') {
                    $identity = $this->makeIdentity(bsn: $this->randomFakeBsn());
                    $params['bsn'] = $identity->record_bsn->value;
                } elseif ($assign_by === 'email') {
                    $identity = $this->makeIdentity($this->makeUniqueEmail());
                    $params['email'] = $identity->primary_email->email;
                }
            } else {
                $params[$assign_by] = match ($assign_by) {
                    'bsn' => $this->randomFakeBsn(),
                    'email' => $this->makeUniqueEmail(),
                };
            }

            $headers = $this->makeApiHeaders($voucher->fund->organization->identity);
            $url = $this->getSponsorApiUrl($voucher, '/assign');

            $response = $this->patch($url, $params, $headers);
            $response->assertSuccessful();

            $voucher->refresh();

            if ($existingIdentity) {
                $this->assertEquals($identity->address, $voucher->identity->address);

                if ($assign_by === 'email' && $voucher->isBudgetType()) {
                    $mailClass = $this->getMailableClass($voucher);
                    $this->assertMailableSent($voucher->identity->email, $mailClass, $startDate);
                }
            } else {
                match ($assign_by) {
                    'bsn' => $this->assertAssignedToNewBsn($voucher, $params),
                    'email' => $this->assertAssignedToNewEmail($voucher, $startDate),
                };
            }
        }
    }

    /**
     * @param Voucher $voucher
     * @return void
     */
    protected function assertAbilityActivateVoucher(Voucher $voucher): void
    {
        $voucher->refresh();

        $headers = $this->makeApiHeaders($voucher->fund->organization->identity);
        $url = $this->getSponsorApiUrl($voucher, '/activate');

        $response = $this->patch($url, ['note' => $this->faker->sentence()], $headers);
        $response->assertSuccessful();

        $this->assertTrue($voucher->refresh()->isActivated(), 'Voucher activation failed');
    }

    /**
     * @param Voucher $voucher
     * @return void
     */
    protected function assertAbilityDeactivateVoucher(Voucher $voucher): void
    {
        $voucher->refresh();

        $headers = $this->makeApiHeaders($voucher->fund->organization->identity);
        $url = $this->getSponsorApiUrl($voucher, '/deactivate');

        $response = $this->patch($url, ['note' => $this->faker->sentence()], $headers);
        $response->assertSuccessful();

        $this->assertTrue($voucher->refresh()->isDeactivated(), 'Voucher deactivation failed');
    }

    /**
     * @param Voucher $voucher
     * @return void
     */
    protected function assertAbilityReactivateVoucher(Voucher $voucher): void
    {
        $voucher->refresh();

        if ($voucher->isDeactivated()) {
            $headers = $this->makeApiHeaders($voucher->fund->organization->identity);
            $url = $this->getSponsorApiUrl($voucher, '/activate');

            $response = $this->patch($url, ['note' => $this->faker->sentence()], $headers);
            $response->assertSuccessful();

            $this->assertTrue($voucher->refresh()->isActivated(), 'Voucher reactivation failed');
        }
    }

    /**
     * @param Voucher $voucher
     * @throws Exception
     * @return void
     */
    protected function assertAbilityUpdateLimitMultiplier(Voucher $voucher): void
    {
        $voucher->refresh();

        $limitMultiplier = $voucher->limit_multiplier + random_int(1, 10);
        $headers = $this->makeApiHeaders($voucher->fund->organization->identity);
        $url = $this->getSponsorApiUrl($voucher);

        $response = $this->patch($url, ['limit_multiplier' => $limitMultiplier], $headers);
        $response->assertSuccessful();

        $this->assertEquals(
            $limitMultiplier,
            $voucher->refresh()->limit_multiplier,
            'Voucher update limit multiplier failed'
        );
    }

    /**
     * @param Voucher $voucher
     * @return void
     */
    protected function assertAbilityGenerateActivationCode(Voucher $voucher): void
    {
        $voucher->refresh();

        if (!$voucher->granted && !$voucher->activation_code && !$voucher->isDeactivated()) {
            $headers = $this->makeApiHeaders($voucher->fund->organization->identity);
            $url = $this->getSponsorApiUrl($voucher, '/activation-code');

            $response = $this->patch($url, [], $headers);
            $response->assertSuccessful();

            $this->assertNotEmpty(
                $voucher->refresh()->activation_code,
                'Voucher generate activation code failed'
            );
        }
    }

    /**
     * @param Voucher $voucher
     * @throws Exception
     * @return void
     */
    protected function assertAbilityCreateTransactions(Voucher $voucher): void
    {
        // make direct payment
        $voucher->fund->fund_config()->update(['allow_direct_payments' => false]);
        $this->makeDirectTransaction($voucher, false);

        $voucher->fund->fund_config()->update(['allow_direct_payments' => true]);
        $this->makeDirectTransaction($voucher);

        $voucher->fund->fund_config()->update(['vouchers_type' => FundConfig::VOUCHERS_TYPE_EXTERNAL]);
        $this->makeTransactionToProvider($voucher);

        $voucher->fund->fund_config()->update(['vouchers_type' => FundConfig::VOUCHERS_TYPE_INTERNAL]);
        $this->makeTransactionToProvider($voucher);
    }

    /**
     * @param Voucher $voucher
     * @param bool $assert
     * @throws Exception
     * @return void
     */
    protected function makeDirectTransaction(Voucher $voucher, bool $assert = true): void
    {
        $startDate = now();
        $amount = $this->makeTransactionAmount((float) $voucher->amount_available);
        $organization = $voucher->fund->organization;

        $headers = $this->makeApiHeaders($organization->identity);
        $url = sprintf($this->apiOrganizationUrl . '/sponsor/transactions', $organization->id);

        $response = $this->post($url, [
            'voucher_id' => $voucher->id,
            'target' => VoucherTransaction::TARGET_IBAN,
            'target_iban' => $this->faker()->iban('NL'),
            'target_name' => $this->makeIbanName(),
            'amount' => $amount,
        ], $headers);

        if ($assert) {
            $response->assertSuccessful();

            $transaction = VoucherTransaction::query()
                ->where('voucher_id', $voucher->id)
                ->where('created_at', '>=', $startDate)
                ->where('amount', $amount)
                ->first();

            $this->assertNotNull($transaction, 'Voucher transaction did not created');
        } else {
            $response->assertJsonValidationErrors(['target']);
        }
    }

    /**
     * @param Voucher $voucher
     * @throws Exception
     * @return void
     */
    protected function makeTransactionToProvider(Voucher $voucher): void
    {
        $startDate = now();
        $amount = $this->makeTransactionAmount((float) $voucher->amount_available);
        $organization = $voucher->fund->organization;
        $fundProvider = FundProviderQuery::whereApprovedForFundsFilter(
            FundProvider::query(),
            $voucher->fund_id,
            'allow_budget',
        )->first();

        $this->assertNotNull($fundProvider);
        $this->assertNotNull($fundProvider->organization);
        $provider = $fundProvider->organization;

        $headers = $this->makeApiHeaders($organization->identity);
        $url = sprintf($this->apiOrganizationUrl . '/sponsor/transactions', $organization->id);

        $response = $this->post($url, [
            'voucher_id' => $voucher->id,
            'target' => VoucherTransaction::TARGET_PROVIDER,
            'organization_id' => $provider->id,
            'amount' => $amount,
        ], $headers);

        $response->assertSuccessful();

        $transaction = VoucherTransaction::query()
            ->where('voucher_id', $voucher->id)
            ->where('created_at', '>=', $startDate)
            ->where('amount', $amount)
            ->first();

        $this->assertNotNull($transaction, 'Voucher transaction did not created');
    }

    /**
     * @param Voucher $voucher
     * @throws Exception
     * @return void
     */
    protected function assertAbilityCreateTopUp(Voucher $voucher): void
    {
        $fundConfig = $voucher->fund->fund_config;
        $totalAmountLimit = $fundConfig->limit_voucher_total_amount;

        $fundConfig->forceFill([
            'limit_voucher_total_amount' => max($totalAmountLimit, (float) $voucher->amount_total + 100),
        ])->save();

        try {
            $voucher->fund->fund_config()->update(['allow_voucher_top_ups' => false]);
            $this->makeTopUp($voucher, false);

            $voucher->fund->fund_config()->update(['allow_voucher_top_ups' => true]);
            $this->makeTopUp($voucher);

            $voucher->fund->fund_config()->update(['vouchers_type' => FundConfig::VOUCHERS_TYPE_EXTERNAL]);
            $this->makeTopUp($voucher);

            $voucher->fund->fund_config()->update(['vouchers_type' => FundConfig::VOUCHERS_TYPE_INTERNAL]);
            $this->makeTopUp($voucher);
        } finally {
            $fundConfig->forceFill(['limit_voucher_total_amount' => $totalAmountLimit])->save();
        }
    }

    /**
     * @param Voucher $voucher
     * @throws Exception
     * @return void
     */
    protected function assertAbilityAssignPhysicalCard(Voucher $voucher): void
    {
        $voucher->fund->fund_config()->update(['allow_physical_cards' => false]);
        $this->assignPhysicalCard($voucher, 'sponsor', false);

        $voucher->fund->fund_config()->update(['allow_physical_cards' => true]);
        $this->assignPhysicalCard($voucher);
    }

    /**
     * @param Voucher $voucher
     * @param string $as
     * @param bool $assert
     * @throws Exception
     * @return void
     */
    protected function assignPhysicalCard(
        Voucher $voucher,
        string $as = 'sponsor',
        bool $assert = true,
    ): void {
        $identity = $as === 'sponsor' ? $voucher->fund->organization->identity : $voucher->identity;
        $headers = $this->makeApiHeaders($this->makeIdentityProxy($identity));

        $url = $as === 'sponsor'
            ? $this->getSponsorApiUrlPhysicalCards($voucher)
            : $this->getIdentityApiUrl($voucher, '/physical-cards');

        $type = $this->makeFundPhysicalCardType($voucher->fund);
        $code = $this->getPhysicalCardCode($type->physical_card_type);

        $response = $this->post($url, [
            'code' => $code,
            'fund_physical_card_type_id' => $type->id,
        ], $headers);

        $exist = $voucher->physical_cards()->where('code', $code)->exists();

        if ($assert) {
            $response->assertSuccessful();
            $this->assertTrue($exist, 'Voucher assign physical card failed');
        } else {
            $response->assertForbidden();
            $this->assertFalse($exist, 'Voucher assign physical card failed');
        }
    }

    /**
     * @param Voucher $voucher
     * @throws Exception
     * @return void
     */
    protected function assertAbilityRemovePhysicalCard(Voucher $voucher): void
    {
        /** @var PhysicalCard $card */
        $card = $voucher->physical_cards()->first();
        $this->assertNotNull($card);

        $headers = $this->makeApiHeaders($voucher->fund->organization->identity);
        $url = $this->getSponsorApiUrlPhysicalCards($voucher, "/$card->id");

        $response = $this->delete($url, [], $headers);
        $response->assertSuccessful();

        $card = $voucher->physical_cards()->where('physical_cards.id', $card->id)->first();
        $this->assertNull($card, 'Voucher remove physical card failed');
    }

    /**
     * @param Voucher $voucher
     * @throws Exception
     * @return void
     */
    protected function assertAbilityCreatePhysicalCardRequest(Voucher $voucher): void
    {
        $startDate = now();
        $headers = $this->makeApiHeaders($voucher->fund->organization->identity);

        $url = sprintf(
            $this->apiOrganizationUrl . '/sponsor/vouchers/%s/physical-card-requests',
            $voucher->fund->organization->id,
            $voucher->address
        );

        $response = $this->post($url, [
            ...$this->addressFields(),
            'fund_physical_card_type_id' => $this->makeFundPhysicalCardType($voucher->fund)->id,
        ], $headers);

        $response->assertSuccessful();

        $request = $voucher->physical_card_requests()
            ->where('created_at', '>=', $startDate)
            ->first();

        $this->assertNotNull($request, 'Voucher physical request creation failed');
    }

    /**
     * @param Fund $fund
     * @return FundPhysicalCardType
     */
    protected function makeFundPhysicalCardType(Fund $fund): FundPhysicalCardType
    {
        $type = $fund->organization->physical_card_types()->create([
            'code_prefix' => '100',
            'code_block_size' => 4,
            'code_blocks' => 4,
        ]);

        return $fund->fund_physical_card_types()->create([
            'physical_card_type_id' => $type->id,
            'allow_physical_card_linking' => true,
            'allow_physical_card_requests' => true,
            'allow_physical_card_deactivation' => true,
        ]);
    }

    /**
     * @param PhysicalCardType $type
     * @throws RandomException
     * @return string
     */
    protected function getPhysicalCardCode(PhysicalCardType $type): string
    {
        do {
            $code = $type->code_prefix;
            $code .= random_int(
                intval(str_repeat('1', $type->code_block_size * $type->code_blocks - strlen($code))),
                intval(str_repeat('9', $type->code_block_size * $type->code_blocks - strlen($code))),
            );
        } while (PhysicalCard::whereCode($code)->exists());

        return $code;
    }

    /**
     * @param Builder $query
     * @param Carbon $startDate
     * @param array $vouchers
     * @param array $assert
     * @throws Exception
     * @return void
     */
    protected function checkAsIdentity(
        Builder $query,
        Carbon $startDate,
        array $vouchers,
        array $assert
    ): void {
        $createdVouchers = $query->get();
        $this->assertEquals(count($vouchers), $createdVouchers->count());

        foreach ($vouchers as $voucherArr) {
            /** @var Voucher $voucher */
            $voucher = $createdVouchers->first(fn (Voucher $item) => $item->note === $voucherArr['note']);
            $this->assertNotNull($voucher);

            if ($voucher->identity) {
                if ($voucher->isBudgetType()) {
                    Cache::clear();

                    $this->assertAbilityIdentityAssignPhysicalCard($voucher);
                    $this->assertAbilityIdentityRemovePhysicalCard($voucher);
                    $this->assertAbilityIdentityCreatePhysicalCardRequest($voucher);
                }

                $this->assertAbilityIdentityShareVoucher($voucher);
                $this->assertAbilityIdentitySendVoucherEmail($voucher);
            }
        }
    }

    /**
     * @param Voucher $voucher
     * @throws Exception
     * @return void
     */
    protected function assertAbilityIdentityAssignPhysicalCard(Voucher $voucher): void
    {
        $voucher->refresh();

        $voucher->fund->fund_config()->update(['allow_physical_cards' => false]);
        $this->assignPhysicalCard($voucher, 'identity', false);

        $voucher->fund->fund_config()->update(['allow_physical_cards' => true]);
        $this->assignPhysicalCard($voucher, 'identity');
    }

    /**
     * @param Voucher $voucher
     * @throws Exception
     * @return void
     */
    protected function assertAbilityIdentityRemovePhysicalCard(Voucher $voucher): void
    {
        $voucher->refresh();

        /** @var PhysicalCard $card */
        $card = $voucher->physical_cards()->first();
        $this->assertNotNull($card);

        $headers = $this->makeApiHeaders($this->makeIdentityProxy($voucher->identity));
        $url = $this->getIdentityApiUrl($voucher, "/physical-cards/$card->id");

        $response = $this->delete($url, [], $headers);
        $response->assertSuccessful();

        $card = $voucher->physical_cards()->where('physical_cards.id', $card->id)->first();
        $this->assertNull($card, 'Voucher remove physical card failed');
    }

    /**
     * @param Voucher $voucher
     * @throws Exception
     * @return void
     */
    protected function assertAbilityIdentityCreatePhysicalCardRequest(Voucher $voucher): void
    {
        $voucher->refresh();

        $startDate = now();
        $headers = $this->makeApiHeaders($this->makeIdentityProxy($voucher->identity));
        $url = $this->getIdentityApiUrl($voucher, '/physical-card-requests');

        $response = $this->post($url, [
            ...$this->addressFields(),
            'fund_physical_card_type_id' => $this->makeFundPhysicalCardType($voucher->fund)->id,
        ], $headers);

        $response->assertSuccessful();

        $request = $voucher->physical_card_requests()
            ->where('created_at', '>=', $startDate)
            ->first();

        $this->assertNotNull($request, 'Voucher physical request creation failed');
    }

    /**
     * @param Voucher $voucher
     * @return void
     */
    protected function assertAbilityIdentityShareVoucher(Voucher $voucher): void
    {
        $voucher->refresh();

        if ($voucher->identity->email && $voucher->isProductType()) {
            $startDate = Carbon::now();
            $headers = $this->makeApiHeaders($this->makeIdentityProxy($voucher->identity));
            $url = $this->getIdentityApiUrl($voucher, '/share');

            $response = $this->post($url, [
                'reason' => $this->faker()->sentence(),
                'send_copy' => true,
            ], $headers);
            $response->assertSuccessful();

            $this->assertMailableSent($voucher->identity->email, ShareProductVoucherMail::class, $startDate);

            if ($providerEmail = $voucher->product->organization->email) {
                $this->assertMailableSent($providerEmail, ShareProductVoucherMail::class, $startDate);
            }
        }
    }

    /**
     * @param Voucher $voucher
     * @return void
     */
    protected function assertAbilityIdentitySendVoucherEmail(Voucher $voucher): void
    {
        $voucher->refresh();

        if ($voucher->identity->email) {
            $startDate = Carbon::now();
            $headers = $this->makeApiHeaders($this->makeIdentityProxy($voucher->identity));
            $url = $this->getIdentityApiUrl($voucher, '/send-email');

            $response = $this->post($url, [], $headers);
            $response->assertSuccessful();

            $mailable = $voucher->product ? SendProductVoucherMail::class : SendVoucherMail::class;
            $this->assertMailableSent($voucher->identity->email, $mailable, $startDate);
        }
    }

    /**
     * @param Fund $fund
     * @param string $append
     * @return string
     */
    protected function getApiUrl(Fund $fund, string $append = ''): string
    {
        return sprintf($this->apiUrl, $fund->organization->id) . $append;
    }

    /**
     * @param Voucher $voucher
     * @param string $append
     * @return string
     */
    protected function getSponsorApiUrl(Voucher $voucher, string $append = ''): string
    {
        $organization = $voucher->fund->organization;

        return sprintf(
            $this->apiOrganizationUrl . '/sponsor/vouchers/%s',
            $organization->id,
            $voucher->id
        ) . $append;
    }

    /**
     * @param Voucher $voucher
     * @param string $append
     * @return string
     */
    protected function getSponsorApiUrlPhysicalCards(Voucher $voucher, string $append = ''): string
    {
        $organization = $voucher->fund->organization;

        return sprintf(
            $this->apiBaseUrl . '/sponsor/%s/vouchers/%s/physical-cards',
            $organization->id,
            $voucher->id
        ) . $append;
    }

    /**
     * @param Voucher $voucher
     * @param string $append
     * @return string
     */
    protected function getIdentityApiUrl(Voucher $voucher, string $append = ''): string
    {
        return "$this->apiBaseUrl/vouchers/$voucher->number" . $append;
    }

    /**
     * @return string[]
     */
    private function addressFields(): array
    {
        return [
            'address' => 'Test address',
            'house' => '123',
            'house_addition' => 'B',
            'postcode' => '1234 AB',
            'city' => 'Test city',
        ];
    }
}
