<?php

namespace Tests\Feature;

use App\Models\Fund;
use App\Models\FundAmountPreset;
use App\Models\FundConfig;
use App\Models\FundFormula;
use App\Models\FundPayoutFormula;
use App\Models\FundRequest;
use App\Models\Identity;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\ProfileBankAccount;
use App\Models\Role;
use App\Models\Voucher;
use App\Models\VoucherTransaction;
use App\Scopes\Builders\VoucherTransactionQuery;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Arr;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Tests\Traits\MakesAssertStoreUploadedCsvFile;
use Tests\Traits\MakesProductReservations;
use Tests\Traits\MakesRequesterVoucherPayouts;
use Tests\Traits\MakesTestFunds;
use Tests\Traits\MakesTestOrganizations;
use Tests\Traits\MakesTestReimbursements;
use Tests\Traits\MakesTestVouchers;
use Throwable;

class PayoutsTest extends TestCase
{
    use MakesTestFunds;
    use DatabaseTransactions;
    use MakesTestOrganizations;
    use MakesProductReservations;
    use MakesRequesterVoucherPayouts;
    use MakesTestReimbursements;
    use MakesTestVouchers;
    use MakesAssertStoreUploadedCsvFile;

    /**
     * @throws Throwable
     * @return void
     */
    public function testFundPayoutSettingsWhileNotAllowed(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        $organization->forceFill([ 'allow_payouts' => false ])->update();

        $this->configureFundPayouts($fund);
        $this->assertPayoutsNotUpdated($fund);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testFundPayoutSettingsWhileAllowed(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        $organization->forceFill(['allow_payouts' => true])->save();

        $this->configureFundPayouts($fund);
        $this->assertPayoutsUpdated($fund);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testFundPayoutSettingsUpdatePresets(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        $organization->forceFill(['allow_payouts' => true])->save();

        $this->configureFundPayouts($fund);
        $this->assertPayoutsUpdated($fund);

        $presets = $fund->amount_presets->map(fn (FundAmountPreset $preset) => $preset->only([
            'id', 'amount', 'name',
        ]))->toArray();

        $presets[0]['name'] = 'Updated';
        $presets[0]['amount'] = '50.00';
        $presets[2] = [ 'name' => 'New', 'amount' => '100.00' ];

        $res = $this->patchJson(
            "/api/v1/platform/organizations/$fund->organization_id/funds/$fund->id",
            [ 'amount_presets' => $presets],
            $this->makeApiHeaders($this->makeIdentityProxy($fund->organization->identity)),
        );

        $res->assertSuccessful();
        $fund->refresh();

        self::assertEquals(
            array_sum(Arr::pluck($presets, 'amount')),
            $fund->amount_presets->sum('amount'),
        );
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testPayoutCreateSuccess(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        $organization->forceFill(['allow_payouts' => true])->save();

        $this->configureFundPayouts($fund);
        $this->assertPayoutsUpdated($fund);

        $data = [
            'amount' => '50.00',
            'fund_id' => $fund->id,
            'description' => 'Test description',
            'target_iban' => $this->faker()->iban(),
            'target_name' => $this->makeIbanName(),
        ];

        $res = $this->apiMakeSponsorPayoutRequest($fund, $data);

        $res->assertSuccessful();

        self::assertEquals(
            VoucherTransaction::TARGET_PAYOUT,
            VoucherTransaction::find($res->json('data.id'))->target,
        );

        self::assertEquals($data['amount'], $res->json('data.amount'));
        self::assertEquals($data['fund_id'], $res->json('data.fund.id'));
        self::assertEquals($data['description'], $res->json('data.description'));
        self::assertEquals($data['target_iban'], $res->json('data.iban_to'));
        self::assertEquals($data['target_name'], $res->json('data.iban_to_name'));
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testPayoutCreateValidationErrors(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $organization2 = $this->makeTestOrganization($this->makeIdentity());

        $fund = $this->makeTestFund($organization);
        $fund2 = $this->makeTestFund($organization2);

        $organization2->forceFill([ 'allow_payouts' => true ])->update();
        $organization->forceFill(['allow_payouts' => true])->save();

        $this->configureFundPayouts($fund);
        $this->configureFundPayouts($fund2);

        $this->assertPayoutsUpdated($fund);
        $this->assertPayoutsUpdated($fund2);

        $presets = $fund->amount_presets->pluck('id')->toArray();

        // assert can't use fund_id from another organization while correct fund id works
        $this->apiMakeSponsorPayoutRequest($fund, ['fund_id' => $fund2->id])->assertJsonValidationErrorFor('fund_id');
        $this->apiMakeSponsorPayoutRequest($fund, ['fund_id' => $fund->id])->assertJsonMissingValidationErrors('fund_id');

        // assert can't use non string for description but null is allowed
        $this->apiMakeSponsorPayoutRequest($fund, ['description' => []])->assertJsonValidationErrorFor('description');
        $this->apiMakeSponsorPayoutRequest($fund, ['description' => null])->assertJsonMissingValidationErrors('description');

        // assert can't use amount lower or higher than configured
        $this->apiMakeSponsorPayoutRequest($fund, ['amount' => 5])->assertJsonValidationErrorFor('amount');
        $this->apiMakeSponsorPayoutRequest($fund, ['amount' => 200])->assertJsonValidationErrorFor('amount');
        $this->apiMakeSponsorPayoutRequest($fund, ['amount' => 50])->assertJsonMissingValidationErrors('amount');

        // assert amount_preset_id is validated
        $this->apiMakeSponsorPayoutRequest($fund, ['amount_preset_id' => null])->assertJsonValidationErrorFor('amount_preset_id');
        $this->apiMakeSponsorPayoutRequest($fund, ['amount_preset_id' => 999])->assertJsonValidationErrorFor('amount_preset_id');
        $this->apiMakeSponsorPayoutRequest($fund, ['amount_preset_id' => $presets[0]])->assertJsonMissingValidationErrors('amount_preset_id');
        $this->apiMakeSponsorPayoutRequest($fund, ['amount_preset_id' => $presets[1]])->assertJsonMissingValidationErrors('amount_preset_id');
        $this->apiMakeSponsorPayoutRequest($fund, ['amount_preset_id' => $presets[2]])->assertJsonMissingValidationErrors('amount_preset_id');

        // assert can't use non numeric
        $this->apiMakeSponsorPayoutRequest($fund, ['amount' => []])->assertJsonValidationErrorFor('amount');
        $this->apiMakeSponsorPayoutRequest($fund, ['amount' => null])->assertJsonValidationErrorFor('amount');

        // assert can't use non iban value
        $this->apiMakeSponsorPayoutRequest($fund, ['target_iban' => 'invalid'])->assertJsonValidationErrorFor('target_iban');
        $this->apiMakeSponsorPayoutRequest($fund, ['target_iban' => null])->assertJsonValidationErrorFor('target_iban');
        $this->apiMakeSponsorPayoutRequest($fund, ['target_iban' => []])->assertJsonValidationErrorFor('target_iban');

        // assert iban_name is required and can't use non string values
        $this->apiMakeSponsorPayoutRequest($fund, ['target_name' => null])->assertJsonValidationErrorFor('target_name');
        $this->apiMakeSponsorPayoutRequest($fund, ['target_name' => []])->assertJsonValidationErrorFor('target_name');

        // assert amount is required when amount_preset_id is missing
        $this->apiMakeSponsorPayoutRequest($fund, ['amount' => null ])->assertJsonValidationErrorFor('amount');
        $this->apiMakeSponsorPayoutRequest($fund, ['amount_preset_id' => $presets[1]])->assertJsonMissingValidationErrors('amount');
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorVoucherBackedPayoutCreateWithCustomAmount(): void
    {
        $setup = $this->makeVoucherBackedPayoutSetup();
        $voucher = $setup['voucher'];
        $bankAccount = $setup['bank_account'];

        $voucher->forceFill([
            'fund_amount_preset_id' => $setup['fund']->amount_presets()->create([
                'name' => 'Source voucher preset',
                'amount' => $voucher->amount,
            ])->id,
        ])->save();

        $res = $this->storeVoucherBackedPayout($setup['fund'], $voucher, $bankAccount, [
            'amount' => '25.00',
            'description' => 'Test voucher backed payout',
        ]);

        $res->assertSuccessful();
        $res->assertJsonPath('data.amount', '25.00');
        $res->assertJsonPath('data.description', 'Test voucher backed payout');
        $res->assertJsonPath('data.funding_type', VoucherTransaction::PAYOUT_FUNDING_TYPE_VOUCHER);
        $res->assertJsonPath('data.voucher.id', $voucher->id);
        $res->assertJsonPath('data.voucher.number', $voucher->number);
        $res->assertJsonPath('data.amount_preset_id', null);
        $res->assertJsonPath('data.payment_type_locale.title', trans(
            'transaction.payment_type.voucher_payout_sponsor.title'
        ));
        $res->assertJsonPath('data.payment_type_locale.subtitle', trans(
            'transaction.payment_type.voucher_payout_sponsor.subtitle'
        ));

        $transaction = VoucherTransaction::find($res->json('data.id'));

        $this->assertNotNull($transaction);
        $this->assertEquals($voucher->id, $transaction->voucher_id);
        $this->assertEquals(VoucherTransaction::INITIATOR_SPONSOR, $transaction->initiator);
        $this->assertEquals(VoucherTransaction::TARGET_PAYOUT, $transaction->target);
        $this->assertEquals('25.00', $transaction->amount);
        $this->assertEquals('25.00', $transaction->amount_voucher);
        $this->assertEquals('profile_bank_account', $transaction->target_source_type);
        $this->assertEquals($bankAccount->id, $transaction->target_source_id);
        $this->assertEquals('75.00', $voucher->amount_available);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorVoucherBackedPayoutCreateWithPresetAmount(): void
    {
        $setup = $this->makeVoucherBackedPayoutSetup();
        $preset = $setup['fund']->amount_presets()->where('amount', '20.00')->firstOrFail();

        $res = $this->storeVoucherBackedPayout(
            $setup['fund'],
            $setup['voucher'],
            $setup['bank_account'],
            ['amount_preset_id' => $preset->id],
        );

        $res->assertSuccessful();
        $res->assertJsonPath('data.amount', '20.00');
        $res->assertJsonPath('data.amount_preset_id', null);

        $transaction = VoucherTransaction::find($res->json('data.id'));

        $this->assertNotNull($transaction);
        $this->assertEquals('20.00', $transaction->amount);
        $this->assertEquals('20.00', $transaction->amount_voucher);
        $this->assertEquals('80.00', $setup['voucher']->amount_available);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorVoucherBackedPayoutRejectsIdentityMismatch(): void
    {
        $setup = $this->makeVoucherBackedPayoutSetup();

        $otherIdentityProfile = $setup['organization']->findOrMakeProfile($this->makeIdentity(
            type: Identity::TYPE_PROFILE,
            organizationId: $setup['organization']->id,
        ));

        $otherBankAccount = $otherIdentityProfile->profile_bank_accounts()->create([
            'iban' => $this->makeIban(),
            'name' => $this->makeIbanName(),
        ]);

        $this->storeVoucherBackedPayout($setup['fund'], $setup['voucher'], $otherBankAccount, [
            'amount' => '25.00',
        ])->assertJsonValidationErrorFor('voucher_id');
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorVoucherBackedPayoutRejectsVoucherFromAnotherFund(): void
    {
        $setup = $this->makeVoucherBackedPayoutSetup();
        $otherFund = $this->makeTestFund($setup['organization']);
        $otherVoucher = $this->makeTestVoucher($otherFund, $setup['identity'], amount: 100);

        $this->storeVoucherBackedPayout($setup['fund'], $otherVoucher, $setup['bank_account'], [
            'amount' => '25.00',
        ])->assertJsonValidationErrorFor('voucher_id');
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorVoucherBackedPayoutRejectsInsufficientBalance(): void
    {
        $setup = $this->makeVoucherBackedPayoutSetup(20);

        $res = $this->storeVoucherBackedPayout(
            $setup['fund'],
            $setup['voucher'],
            $setup['bank_account'],
            ['amount' => '25.00'],
        );

        $res->assertJsonValidationErrorFor('amount');
        $res->assertJsonMissingValidationErrors('voucher_id');
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorVoucherBackedPayoutRequiresVoucherPermission(): void
    {
        $setup = $this->makeVoucherBackedPayoutSetup();
        $role = Role::create(['key' => token_generator()->generate(32)]);
        $role->attachPermissions(Permission::MANAGE_PAYOUTS);

        $employeeIdentity = $this->makeIdentity($this->makeUniqueEmail());
        $setup['organization']->addEmployee($employeeIdentity, [$role->id]);

        $this->storeVoucherBackedPayout(
            $setup['fund'],
            $setup['voucher'],
            $setup['bank_account'],
            ['amount' => '25.00'],
            $employeeIdentity,
        )->assertForbidden();

        $role->attachPermissions(Permission::VIEW_VOUCHERS);

        $this->storeVoucherBackedPayout(
            $setup['fund'],
            $setup['voucher'],
            $setup['bank_account'],
            ['amount' => '25.00'],
            $employeeIdentity,
        )->assertSuccessful();
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorVoucherBackedPayoutCancellationRestoresBalance(): void
    {
        $setup = $this->makeVoucherBackedPayoutSetup();
        $res = $this->storeVoucherBackedPayout(
            $setup['fund'],
            $setup['voucher'],
            $setup['bank_account'],
            ['amount' => '25.00'],
        );

        $res->assertSuccessful();

        $transaction = VoucherTransaction::find($res->json('data.id'));

        $this->assertNotNull($transaction);
        $this->assertEquals('75.00', $setup['voucher']->amount_available);

        $cancelRes = $this->apiCancelSponsorPayoutRequest($setup['organization'], $transaction);

        $cancelRes->assertSuccessful();
        $cancelRes->assertJsonPath('data.state', VoucherTransaction::STATE_CANCELED);
        $cancelRes->assertJsonPath('data.is_cancelable', false);

        $transaction->refresh();

        $this->assertEquals(VoucherTransaction::STATE_CANCELED, $transaction->state);
        $this->assertEquals('25.00', $transaction->amount);
        $this->assertEquals('0.00', $transaction->amount_voucher);
        $this->assertEquals('100.00', $setup['voucher']->amount_available);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorTransactionAndPayoutListsIncludeCanceledPayouts(): void
    {
        $setup = $this->makeVoucherBackedPayoutSetup();
        $organization = $setup['organization'];
        $transactions = [];

        foreach ([25, 30] as $amount) {
            $response = $this->storeVoucherBackedPayout(
                $setup['fund'],
                $setup['voucher'],
                $setup['bank_account'],
                compact('amount'),
            );

            $response->assertSuccessful();
            $transactions[] = VoucherTransaction::findOrFail($response->json('data.id'));
        }

        $this->apiCancelSponsorPayoutRequest($organization, $transactions[0])
            ->assertSuccessful()
            ->assertJsonPath('data.state', VoucherTransaction::STATE_CANCELED);

        foreach (['transactions', 'payouts'] as $endpoint) {
            foreach ([
                '' => [$transactions[0]->id, $transactions[1]->id],
                VoucherTransaction::STATE_CANCELED => [$transactions[0]->id],
                VoucherTransaction::STATE_PENDING => [$transactions[1]->id],
            ] as $state => $expectedIds) {
                $query = http_build_query($state ? compact('state') : []);

                $response = $this->getJson(
                    "/api/v1/platform/organizations/$organization->id/sponsor/$endpoint?$query",
                    $this->makeApiHeaders($organization->identity),
                );

                $response->assertSuccessful();
                $this->assertEqualsCanonicalizing($expectedIds, $response->json('data.*.id'));
            }
        }
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorVoucherBackedPayoutCannotBeUpdated(): void
    {
        $setup = $this->makeVoucherBackedPayoutSetup();
        $res = $this->storeVoucherBackedPayout(
            $setup['fund'],
            $setup['voucher'],
            $setup['bank_account'],
            ['amount' => '25.00'],
        );

        $res->assertSuccessful();
        $res->assertJsonPath('data.is_editable', false);

        $transaction = VoucherTransaction::find($res->json('data.id'));

        $this->assertNotNull($transaction);

        $this->apiUpdateSponsorPayoutRequest($setup['organization'], $transaction, [
            'amount' => '30.00',
            'target_iban' => $this->makeIban(),
            'target_name' => $this->makeIbanName(),
        ])->assertForbidden();
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorVoucherBackedPayoutRequiresStoredBankAccountSource(): void
    {
        $setup = $this->makeVoucherBackedPayoutSetup();
        $sourceFields = [
            'fund_request_id',
            'profile_bank_account_id',
            'reimbursement_id',
            'payout_transaction_id',
        ];

        $manualRes = $this->apiMakeSponsorPayoutRequest($setup['fund'], [
            'funding_type' => VoucherTransaction::PAYOUT_FUNDING_TYPE_VOUCHER,
            'voucher_id' => $setup['voucher']->id,
            'amount' => '25.00',
            'target_iban' => $this->makeIban(),
            'target_name' => $this->makeIbanName(),
        ]);

        $manualRes->assertJsonValidationErrors([
            ...$sourceFields,
            'target_iban',
            'target_name',
        ]);

        $this->apiMakeSponsorPayoutRequest($setup['fund'], [
            'funding_type' => VoucherTransaction::PAYOUT_FUNDING_TYPE_VOUCHER,
            'voucher_id' => $setup['voucher']->id,
            'amount' => '25.00',
        ])->assertJsonValidationErrors($sourceFields);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorVoucherBackedPayoutRejectsIneligibleVouchers(): void
    {
        $setup = $this->makeVoucherBackedPayoutSetup();
        $fund = $setup['fund'];
        $identity = $setup['identity'];
        $bankAccount = $setup['bank_account'];

        $deactivatedVoucher = $this->makeTestVoucher($fund, $identity, amount: 100);
        $deactivatedVoucher->forceFill(['state' => Voucher::STATE_DEACTIVATED])->save();

        $expiredVoucher = $this->makeTestVoucher(
            $fund,
            $identity,
            voucherFields: ['expire_at' => now()->subDay()],
            amount: 100,
        );

        $payoutVoucher = $this->makeTestVoucher(
            $fund,
            $identity,
            voucherFields: ['voucher_type' => Voucher::VOUCHER_TYPE_PAYOUT],
            amount: 100,
        );

        $emptyVoucher = $this->makeTestVoucher($fund, $identity, amount: 0);

        $this->assertVoucherRejectedForVoucherBackedPayout($fund, $deactivatedVoucher, $bankAccount);
        $this->assertVoucherRejectedForVoucherBackedPayout($fund, $expiredVoucher, $bankAccount);
        $this->assertVoucherRejectedForVoucherBackedPayout($fund, $payoutVoucher, $bankAccount);
        $this->assertVoucherRejectedForVoucherBackedPayout($fund, $emptyVoucher, $bankAccount);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testPayoutCreateBatchSuccess(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        $organization->forceFill(['allow_payouts' => true])->save();

        $this->configureFundPayouts($fund);
        $this->assertPayoutsUpdated($fund);

        $res = $this->apiMakeSponsorPayoutBatchRequest($fund, [
            'description' => 'Test description',
            'amount' => '50',
            'target_iban' => $this->faker()->iban(),
            'target_name' => $this->makeIbanName(),
        ]);

        $res->assertSuccessful();

        self::assertEquals(
            VoucherTransaction::TARGET_PAYOUT,
            VoucherTransaction::find($res->json('data.0.id'))?->target,
        );
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testPayoutCreateBatchValidationErrors(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());

        $fund = $this->makeTestFund($organization);

        $organization->forceFill(['allow_payouts' => true])->save();

        $this->configureFundPayouts($fund);
        $this->assertPayoutsUpdated($fund);

        $presets = $fund->amount_presets->pluck('amount')->toArray();

        // assert can't use fund_id from another organization while correct fund id works
        $this->apiMakeSponsorPayoutBatchRequest($fund, ['fund_id' => $fund->id])->assertJsonMissingValidationErrors('fund_id');

        // assert can't use non string for description but null is allowed
        $this->apiMakeSponsorPayoutBatchRequest($fund, ['description' => []])->assertJsonValidationErrorFor('payouts.0.description');
        $this->apiMakeSponsorPayoutBatchRequest($fund, ['description' => null])->assertJsonMissingValidationErrors('payouts.0.description');

        // assert can't use amount lower or higher than configured
        $this->apiMakeSponsorPayoutBatchRequest($fund, ['amount' => 5])->assertJsonValidationErrorFor('payouts.0.amount');
        $this->apiMakeSponsorPayoutBatchRequest($fund, ['amount' => 200])->assertJsonValidationErrorFor('payouts.0.amount');
        $this->apiMakeSponsorPayoutBatchRequest($fund, ['amount' => 50])->assertJsonMissingValidationErrors('payouts.0.amount');

        // assert amount_preset_id is validated
        $this->apiMakeSponsorPayoutBatchRequest($fund, ['amount_preset' => null])->assertJsonValidationErrorFor('payouts.0.amount_preset');
        $this->apiMakeSponsorPayoutBatchRequest($fund, ['amount_preset' => 999])->assertJsonValidationErrorFor('payouts.0.amount_preset');
        $this->apiMakeSponsorPayoutBatchRequest($fund, ['amount_preset' => $presets[0]])->assertJsonMissingValidationErrors('payouts.0.amount_preset');
        $this->apiMakeSponsorPayoutBatchRequest($fund, ['amount_preset' => $presets[1]])->assertJsonMissingValidationErrors('payouts.0.amount_preset');
        $this->apiMakeSponsorPayoutBatchRequest($fund, ['amount_preset' => $presets[2]])->assertJsonMissingValidationErrors('payouts.0.amount_preset');

        // assert can't use non numeric
        $this->apiMakeSponsorPayoutBatchRequest($fund, ['amount' => []])->assertJsonValidationErrorFor('payouts.0.amount');
        $this->apiMakeSponsorPayoutBatchRequest($fund, ['amount' => null])->assertJsonValidationErrorFor('payouts.0.amount');

        // assert can't use non iban value
        $this->apiMakeSponsorPayoutBatchRequest($fund, ['target_iban' => 'invalid'])->assertJsonValidationErrorFor('payouts.0.target_iban');
        $this->apiMakeSponsorPayoutBatchRequest($fund, ['target_iban' => null])->assertJsonValidationErrorFor('payouts.0.target_iban');
        $this->apiMakeSponsorPayoutBatchRequest($fund, ['target_iban' => []])->assertJsonValidationErrorFor('payouts.0.target_iban');

        // assert iban_name is required and can't use non string values
        $this->apiMakeSponsorPayoutBatchRequest($fund, ['target_name' => null])->assertJsonValidationErrorFor('payouts.0.target_name');
        $this->apiMakeSponsorPayoutBatchRequest($fund, ['target_name' => []])->assertJsonValidationErrorFor('payouts.0.target_name');

        // assert amount is required when amount_preset_id is missing
        $this->apiMakeSponsorPayoutBatchRequest($fund, ['amount' => null])->assertJsonValidationErrorFor('payouts.0.amount');
        $this->apiMakeSponsorPayoutBatchRequest($fund, ['amount_preset' => $presets[1]])->assertJsonMissingValidationErrors('payouts.0.amount');
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorPayoutsListIncludesRequesterPayout(): void
    {
        $requester = $this->makeIdentity($this->makeUniqueEmail(), bsn: $this->randomFakeBsn());
        $sponsorOrganization = $this->makeTestOrganization($this->makeIdentity());
        $sponsorOrganization->forceFill(['allow_profiles' => true])->save();

        $fund = $this->makePayoutEnabledFund($sponsorOrganization);
        $result = $this->makePayoutVoucherViaApplication($requester, $fund);
        $voucher = $result['voucher'];
        $fundRequest = $result['fund_request'];

        $transaction = $this->apiMakePayout([
            'voucher_id' => $voucher->id,
            'amount' => '50.00',
            'fund_request_id' => $fundRequest->id,
        ], $requester);

        $this->assertEquals(VoucherTransaction::INITIATOR_REQUESTER, $transaction->initiator);

        $listRes = $this->apiGetSponsorPayoutsRequest($sponsorOrganization);

        $listRes->assertSuccessful();
        $listRes->assertJsonFragment([
            'id' => $transaction->id,
            'target' => VoucherTransaction::TARGET_PAYOUT,
        ]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorPayoutBankAccountsListIncludesEligibleFundRequests(): void
    {
        $requester = $this->makeIdentity($this->makeUniqueEmail(), bsn: $this->randomFakeBsn());
        $sponsorOrganization = $this->makeTestOrganization($this->makeIdentity());

        $fund = $this->makePayoutEnabledFund($sponsorOrganization);
        $result = $this->makePayoutVoucherViaApplication($requester, $fund);
        $fundRequest = $result['fund_request'];
        $iban = $result['iban'];
        $ibanName = $result['iban_name'];

        $otherOrganization = $this->makeTestOrganization($this->makeIdentity());
        $otherFund = $this->makePayoutEnabledFund($otherOrganization);
        $otherRequester = $this->makeIdentity($this->makeUniqueEmail(), bsn: $this->randomFakeBsn());
        $otherResult = $this->makePayoutVoucherViaApplication($otherRequester, $otherFund);

        $listRes = $this->apiGetSponsorPayoutBankAccountsRequest($sponsorOrganization, ['type' => 'fund_request']);

        $listRes->assertSuccessful();
        $listRes->assertJsonFragment([
            'type' => 'fund_request',
            'type_id' => $fundRequest->id,
            'iban' => $iban,
            'iban_name' => $ibanName,
        ]);

        $listRes->assertJsonMissing([
            'type_id' => $otherResult['fund_request']->id,
        ]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorPayoutBankAccountsDoNotExposeId(): void
    {
        $requester = $this->makeIdentity($this->makeUniqueEmail(), bsn: $this->randomFakeBsn());
        $sponsorOrganization = $this->makeTestOrganization($this->makeIdentity());

        $fund = $this->makePayoutEnabledFund($sponsorOrganization);
        $result = $this->makePayoutVoucherViaApplication($requester, $fund);
        $fundRequest = $result['fund_request'];

        $listRes = $this->apiGetSponsorPayoutBankAccountsRequest($sponsorOrganization, ['type' => 'fund_request']);

        $listRes->assertSuccessful();
        $listRes->assertJsonMissing([
            'id' => $fundRequest->id,
        ]);
        $listRes->assertJsonFragment([
            'type' => 'fund_request',
            'type_id' => $fundRequest->id,
        ]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorPayoutBankAccountsRespectIdentityFilter(): void
    {
        $sponsorOrganization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makePayoutEnabledFund($sponsorOrganization);

        $requester = $this->makeIdentity($this->makeUniqueEmail(), bsn: $this->randomFakeBsn());
        $otherRequester = $this->makeIdentity($this->makeUniqueEmail(), bsn: $this->randomFakeBsn());

        $result = $this->makePayoutVoucherViaApplication($requester, $fund);
        $otherResult = $this->makePayoutVoucherViaApplication($otherRequester, $fund);

        $listRes = $this->apiGetSponsorPayoutBankAccountsRequest($sponsorOrganization, [
            'type' => 'fund_request',
            'identity_id' => $requester->id,
        ]);

        $listRes->assertSuccessful();
        $listRes->assertJsonFragment([
            'type' => 'fund_request',
            'type_id' => $result['fund_request']->id,
        ]);

        $listRes->assertJsonMissing([
            'type_id' => $otherResult['fund_request']->id,
        ]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorPayoutBankAccountsProfileBankAccountIdentityFilter(): void
    {
        $sponsorOrganization = $this->makeTestOrganization($this->makeIdentity());
        $sponsorOrganization->forceFill(['allow_profiles' => true])->save();

        $identity = $this->makeIdentity(type: Identity::TYPE_PROFILE, organizationId: $sponsorOrganization->id);
        $profile = $sponsorOrganization->findOrMakeProfile($identity);
        $profileBankAccount = $profile->profile_bank_accounts()->create([
            'iban' => $this->makeIban(),
            'name' => $this->makeIbanName(),
        ]);

        $otherIdentity = $this->makeIdentity(type: Identity::TYPE_PROFILE, organizationId: $sponsorOrganization->id);
        $otherProfile = $sponsorOrganization->findOrMakeProfile($otherIdentity);
        $otherProfileBankAccount = $otherProfile->profile_bank_accounts()->create([
            'iban' => $this->makeIban(),
            'name' => $this->makeIbanName(),
        ]);

        $listRes = $this->apiGetSponsorPayoutBankAccountsRequest($sponsorOrganization, [
            'type' => 'profile_bank_account',
            'identity_id' => $identity->id,
        ]);

        $listRes->assertSuccessful();
        $listRes->assertJsonFragment([
            'type' => 'profile_bank_account',
            'type_id' => $profileBankAccount->id,
        ]);

        $listRes->assertJsonMissing([
            'type_id' => $otherProfileBankAccount->id,
        ]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorPayoutBankAccountsReimbursementIdentityFilter(): void
    {
        $sponsorOrganization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($sponsorOrganization, fundConfigsData: ['allow_reimbursements' => true]);

        $identity = $this->makeIdentity($this->makeUniqueEmail());
        $voucher = $this->makeTestVoucher($fund, $identity, amount: 100);

        $reimbursement = $this->makeReimbursement($voucher, submit: false)
            ->assign($sponsorOrganization->employees[0])
            ->approve();

        $otherIdentity = $this->makeIdentity($this->makeUniqueEmail());
        $otherVoucher = $this->makeTestVoucher($fund, $otherIdentity, amount: 100);
        $otherReimbursement = $this->makeReimbursement($otherVoucher, submit: true);

        $listRes = $this->apiGetSponsorPayoutBankAccountsRequest($sponsorOrganization, [
            'type' => 'reimbursement',
            'identity_id' => $identity->id,
        ]);

        $listRes->assertSuccessful();
        $listRes->assertJsonFragment([
            'type' => 'reimbursement',
            'type_id' => $reimbursement->id,
        ]);

        $listRes->assertJsonMissing([
            'type_id' => $otherReimbursement->id,
        ]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorPayoutBankAccountsPayoutIdentityFilter(): void
    {
        $sponsorOrganization = $this->makeTestOrganization($this->makeIdentity());
        $sponsorOrganization->forceFill(['allow_payouts' => true])->save();
        $fund = $this->makeTestFund($sponsorOrganization);

        $identity = $this->makeIdentity($this->makeUniqueEmail());
        $voucher = $this->makeTestVoucher($fund, $identity);
        $payoutTransaction = $voucher->makeTransaction([
            'initiator' => VoucherTransaction::INITIATOR_SPONSOR,
            'target' => VoucherTransaction::TARGET_PAYOUT,
            'target_iban' => $this->makeIban(),
            'target_name' => $this->makeIbanName(),
            'amount' => '50.00',
        ]);

        $otherIdentity = $this->makeIdentity($this->makeUniqueEmail());
        $otherVoucher = $this->makeTestVoucher($fund, $otherIdentity);
        $otherPayoutTransaction = $otherVoucher->makeTransaction([
            'initiator' => VoucherTransaction::INITIATOR_SPONSOR,
            'target' => VoucherTransaction::TARGET_PAYOUT,
            'target_iban' => $this->makeIban(),
            'target_name' => $this->makeIbanName(),
            'amount' => '50.00',
        ]);

        $listRes = $this->apiGetSponsorPayoutBankAccountsRequest($sponsorOrganization, [
            'type' => 'payout',
            'identity_id' => $identity->id,
        ]);

        $listRes->assertSuccessful();
        $listRes->assertJsonFragment([
            'type' => 'payout',
            'type_id' => $payoutTransaction->id,
        ]);

        $listRes->assertJsonMissing([
            'type_id' => $otherPayoutTransaction->id,
        ]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorPayoutCreateUsesFundRequestBankAccount(): void
    {
        $requester = $this->makeIdentity($this->makeUniqueEmail(), bsn: $this->randomFakeBsn());
        $sponsorOrganization = $this->makeTestOrganization($this->makeIdentity());
        $sponsorOrganization->forceFill([
            'allow_payouts' => true,
            'allow_profiles' => true,
        ])->save();

        $fund1 = $this->makePayoutEnabledFund($sponsorOrganization);
        $fund2 = $this->makePayoutEnabledFund($sponsorOrganization);

        $this->configureFundPayouts($fund2);
        $this->assertPayoutsUpdated($fund2);

        $result = $this->makePayoutVoucherViaApplication($requester, $fund1);
        $fundRequest = $result['fund_request'];
        $iban = $result['iban'];
        $ibanName = $result['iban_name'];

        $res = $this->apiMakeSponsorPayoutRequest($fund2, [
            'amount' => '50.00',
            'description' => 'Test description',
            'fund_request_id' => $fundRequest->id,
        ]);

        $res->assertSuccessful();
        $res->assertJsonPath('data.fund.id', $fund2->id);
        $res->assertJsonPath('data.iban_to', $iban);
        $res->assertJsonPath('data.iban_to_name', $ibanName);

        $transaction = VoucherTransaction::find($res->json('data.id'));
        $this->assertNotNull($transaction);
        $this->assertEquals(VoucherTransaction::INITIATOR_SPONSOR, $transaction->initiator);
        $this->assertEquals($iban, $transaction->getTargetIban());
        $this->assertEquals($ibanName, $transaction->getTargetName());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorPayoutBankAccountsListIncludesProfileBankAccounts(): void
    {
        $sponsorOrganization = $this->makeTestOrganization($this->makeIdentity());
        $sponsorOrganization->forceFill(['allow_profiles' => true])->save();

        $identity = $this->makeIdentity(type: Identity::TYPE_PROFILE, organizationId: $sponsorOrganization->id);
        $profile = $sponsorOrganization->findOrMakeProfile($identity);
        $profileBankAccount = $profile->profile_bank_accounts()->create([
            'iban' => $this->makeIban(),
            'name' => $this->makeIbanName(),
        ]);

        $otherOrganization = $this->makeTestOrganization($this->makeIdentity());
        $otherOrganization->forceFill(['allow_profiles' => true])->save();

        $otherIdentity = $this->makeIdentity(type: Identity::TYPE_PROFILE, organizationId: $otherOrganization->id);
        $otherProfile = $otherOrganization->findOrMakeProfile($otherIdentity);
        $otherProfileBankAccount = $otherProfile->profile_bank_accounts()->create([
            'iban' => $this->makeIban(),
            'name' => $this->makeIbanName(),
        ]);

        $listRes = $this->apiGetSponsorPayoutBankAccountsRequest($sponsorOrganization, [
            'type' => 'profile_bank_account',
        ]);

        $listRes->assertSuccessful();
        $listRes->assertJsonFragment([
            'type' => 'profile_bank_account',
            'type_id' => $profileBankAccount->id,
            'iban' => $profileBankAccount->iban,
            'iban_name' => $profileBankAccount->name,
        ]);

        $listRes->assertJsonMissing([
            'type_id' => $otherProfileBankAccount->id,
        ]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorPayoutBankAccountsListIncludesReimbursements(): void
    {
        $sponsorOrganization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($sponsorOrganization, fundConfigsData: ['allow_reimbursements' => true]);
        $identity = $this->makeIdentity($this->makeUniqueEmail());
        $voucher = $this->makeTestVoucher($fund, $identity, amount: 100);

        $reimbursement = $this->makeReimbursement($voucher, submit: false)
            ->assign($sponsorOrganization->employees[0])
            ->approve();

        $otherOrganization = $this->makeTestOrganization($this->makeIdentity());
        $otherFund = $this->makeTestFund($otherOrganization, fundConfigsData: ['allow_reimbursements' => true]);
        $otherIdentity = $this->makeIdentity($this->makeUniqueEmail());
        $otherVoucher = $this->makeTestVoucher($otherFund, $otherIdentity, amount: 100);
        $otherReimbursement = $this->makeReimbursement($otherVoucher, submit: true);

        $listRes = $this->apiGetSponsorPayoutBankAccountsRequest($sponsorOrganization, ['type' => 'reimbursement']);

        $listRes->assertSuccessful();
        $listRes->assertJsonFragment([
            'type' => 'reimbursement',
            'type_id' => $reimbursement->id,
            'iban' => $reimbursement->iban,
            'iban_name' => $reimbursement->iban_name,
        ]);

        $listRes->assertJsonMissing([
            'type_id' => $otherReimbursement->id,
        ]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorPayoutBankAccountsListIncludesPayoutTransactions(): void
    {
        $sponsorOrganization = $this->makeTestOrganization($this->makeIdentity());
        $sponsorOrganization->forceFill(['allow_payouts' => true])->save();
        $fund = $this->makeTestFund($sponsorOrganization);
        $identity = $this->makeIdentity($this->makeUniqueEmail());
        $voucher = $this->makeTestVoucher($fund, $identity);

        $iban = $this->makeIban();
        $ibanName = $this->makeIbanName();
        $payoutTransaction = $voucher->makeTransaction([
            'initiator' => VoucherTransaction::INITIATOR_SPONSOR,
            'target' => VoucherTransaction::TARGET_PAYOUT,
            'target_iban' => $iban,
            'target_name' => $ibanName,
            'amount' => '50.00',
        ]);

        $otherOrganization = $this->makeTestOrganization($this->makeIdentity());
        $otherOrganization->forceFill(['allow_payouts' => true])->save();
        $otherFund = $this->makeTestFund($otherOrganization);
        $otherIdentity = $this->makeIdentity($this->makeUniqueEmail());
        $otherVoucher = $this->makeTestVoucher($otherFund, $otherIdentity);

        $otherIban = $this->makeIban();
        $otherIbanName = $this->makeIbanName();
        $otherPayoutTransaction = $otherVoucher->makeTransaction([
            'initiator' => VoucherTransaction::INITIATOR_SPONSOR,
            'target' => VoucherTransaction::TARGET_PAYOUT,
            'target_iban' => $otherIban,
            'target_name' => $otherIbanName,
            'amount' => '50.00',
        ]);

        $listRes = $this->apiGetSponsorPayoutBankAccountsRequest($sponsorOrganization, ['type' => 'payout']);

        $listRes->assertSuccessful();
        $listRes->assertJsonFragment([
            'type' => 'payout',
            'type_id' => $payoutTransaction->id,
            'iban' => $iban,
            'iban_name' => $ibanName,
        ]);

        $listRes->assertJsonMissing([
            'type_id' => $otherPayoutTransaction->id,
        ]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorPayoutCreateUsesProfileBankAccount(): void
    {
        $sponsorOrganization = $this->makeTestOrganization($this->makeIdentity());
        $sponsorOrganization->forceFill([
            'allow_payouts' => true,
            'allow_profiles' => true,
        ])->save();

        $fund = $this->makePayoutEnabledFund($sponsorOrganization);
        $this->configureFundPayouts($fund);
        $this->assertPayoutsUpdated($fund);

        $identity = $this->makeIdentity(type: Identity::TYPE_PROFILE, organizationId: $sponsorOrganization->id);
        $profile = $sponsorOrganization->findOrMakeProfile($identity);
        $iban = $this->makeIban();
        $ibanName = $this->makeIbanName();
        $profileBankAccount = $profile->profile_bank_accounts()->create([
            'iban' => $iban,
            'name' => $ibanName,
        ]);

        $res = $this->apiMakeSponsorPayoutRequest($fund, [
            'amount' => '50.00',
            'description' => 'Test description',
            'profile_bank_account_id' => $profileBankAccount->id,
        ]);

        $res->assertSuccessful();
        $res->assertJsonPath('data.fund.id', $fund->id);
        $res->assertJsonPath('data.iban_to', $iban);
        $res->assertJsonPath('data.iban_to_name', $ibanName);

        $transaction = VoucherTransaction::find($res->json('data.id'));
        $this->assertNotNull($transaction);
        $this->assertEquals(VoucherTransaction::INITIATOR_SPONSOR, $transaction->initiator);
        $this->assertEquals($iban, $transaction->getTargetIban());
        $this->assertEquals($ibanName, $transaction->getTargetName());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorPayoutCreateUsesReimbursementBankAccount(): void
    {
        $sponsorOrganization = $this->makeTestOrganization($this->makeIdentity());
        $sponsorOrganization->forceFill(['allow_payouts' => true])->save();

        $fund1 = $this->makeTestFund($sponsorOrganization, fundConfigsData: ['allow_reimbursements' => true]);
        $fund2 = $this->makePayoutEnabledFund($sponsorOrganization);
        $this->configureFundPayouts($fund2);
        $this->assertPayoutsUpdated($fund2);

        $identity = $this->makeIdentity($this->makeUniqueEmail());
        $voucher = $this->makeTestVoucher($fund1, $identity, amount: 100);
        $reimbursement = $this->makeReimbursement($voucher, submit: false)
            ->assign($sponsorOrganization->employees[0])
            ->approve();

        $iban = $reimbursement->iban;
        $ibanName = $reimbursement->iban_name;

        $res = $this->apiMakeSponsorPayoutRequest($fund2, [
            'amount' => '50.00',
            'description' => 'Test description',
            'reimbursement_id' => $reimbursement->id,
        ]);

        $res->assertSuccessful();
        $res->assertJsonPath('data.fund.id', $fund2->id);
        $res->assertJsonPath('data.iban_to', $iban);
        $res->assertJsonPath('data.iban_to_name', $ibanName);

        $transaction = VoucherTransaction::find($res->json('data.id'));
        $this->assertNotNull($transaction);
        $this->assertEquals(VoucherTransaction::INITIATOR_SPONSOR, $transaction->initiator);
        $this->assertEquals($iban, $transaction->getTargetIban());
        $this->assertEquals($ibanName, $transaction->getTargetName());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorPayoutCreateUsesPayoutTransactionBankAccount(): void
    {
        $sponsorOrganization = $this->makeTestOrganization($this->makeIdentity());
        $sponsorOrganization->forceFill(['allow_payouts' => true])->save();

        $fund1 = $this->makeTestFund($sponsorOrganization);
        $fund2 = $this->makePayoutEnabledFund($sponsorOrganization);
        $this->configureFundPayouts($fund2);
        $this->assertPayoutsUpdated($fund2);

        $identity = $this->makeIdentity($this->makeUniqueEmail());
        $voucher = $this->makeTestVoucher($fund1, $identity);

        $iban = $this->makeIban();
        $ibanName = $this->makeIbanName();
        $previousPayoutTransaction = $voucher->makeTransaction([
            'initiator' => VoucherTransaction::INITIATOR_SPONSOR,
            'target' => VoucherTransaction::TARGET_PAYOUT,
            'target_iban' => $iban,
            'target_name' => $ibanName,
            'amount' => '50.00',
        ]);

        $res = $this->apiMakeSponsorPayoutRequest($fund2, [
            'amount' => '50.00',
            'description' => 'Test description',
            'payout_transaction_id' => $previousPayoutTransaction->id,
        ]);

        $res->assertSuccessful();
        $res->assertJsonPath('data.fund.id', $fund2->id);
        $res->assertJsonPath('data.iban_to', $iban);
        $res->assertJsonPath('data.iban_to_name', $ibanName);

        $transaction = VoucherTransaction::find($res->json('data.id'));
        $this->assertNotNull($transaction);
        $this->assertEquals(VoucherTransaction::INITIATOR_SPONSOR, $transaction->initiator);
        $this->assertEquals($iban, $transaction->getTargetIban());
        $this->assertEquals($ibanName, $transaction->getTargetName());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorPayoutBankAccountIdValidation(): void
    {
        $sponsorOrganization = $this->makeTestOrganization($this->makeIdentity());
        $sponsorOrganization->forceFill(['allow_payouts' => true, 'allow_profiles' => true])->save();
        $fund = $this->makePayoutEnabledFund($sponsorOrganization);
        $this->configureFundPayouts($fund);
        $this->assertPayoutsUpdated($fund);

        $otherOrganization = $this->makeTestOrganization($this->makeIdentity());
        $otherOrganization->forceFill(['allow_profiles' => true])->save();
        $otherIdentity = $this->makeIdentity(type: Identity::TYPE_PROFILE, organizationId: $otherOrganization->id);
        $otherProfile = $otherOrganization->findOrMakeProfile($otherIdentity);
        $otherProfileBankAccount = $otherProfile->profile_bank_accounts()->create([
            'iban' => $this->makeIban(),
            'name' => $this->makeIbanName(),
        ]);

        $otherFund = $this->makeTestFund($otherOrganization, fundConfigsData: ['allow_reimbursements' => true]);
        $otherVoucherIdentity = $this->makeIdentity($this->makeUniqueEmail());
        $otherVoucher = $this->makeTestVoucher($otherFund, $otherVoucherIdentity, amount: 100);
        $otherReimbursement = $this->makeReimbursement($otherVoucher, submit: true);

        $otherPayoutVoucher = $this->makeTestVoucher($otherFund, $otherVoucherIdentity);
        $otherPayoutTransaction = $otherPayoutVoucher->makeTransaction([
            'initiator' => VoucherTransaction::INITIATOR_SPONSOR,
            'target' => VoucherTransaction::TARGET_PAYOUT,
            'target_iban' => $this->makeIban(),
            'target_name' => $this->makeIbanName(),
            'amount' => '50.00',
        ]);

        // Test invalid profile_bank_account_id (wrong organization)
        $this->apiMakeSponsorPayoutRequest($fund, [
            'profile_bank_account_id' => $otherProfileBankAccount->id,
        ])->assertJsonValidationErrorFor('profile_bank_account_id');

        // Test invalid reimbursement_id (wrong organization)
        $this->apiMakeSponsorPayoutRequest($fund, [
            'reimbursement_id' => $otherReimbursement->id,
        ])->assertJsonValidationErrorFor('reimbursement_id');

        // Test invalid payout_transaction_id (wrong organization)
        $this->apiMakeSponsorPayoutRequest($fund, [
            'payout_transaction_id' => $otherPayoutTransaction->id,
        ])->assertJsonValidationErrorFor('payout_transaction_id');

        // Test non-existent IDs
        $this->apiMakeSponsorPayoutRequest($fund, [
            'profile_bank_account_id' => 99999,
        ])->assertJsonValidationErrorFor('profile_bank_account_id');

        $this->apiMakeSponsorPayoutRequest($fund, [
            'reimbursement_id' => 99999,
        ])->assertJsonValidationErrorFor('reimbursement_id');

        $this->apiMakeSponsorPayoutRequest($fund, [
            'payout_transaction_id' => 99999,
        ])->assertJsonValidationErrorFor('payout_transaction_id');

        // Test that when bank account ID is provided, manual IBAN/name are not required
        $identity = $this->makeIdentity(type: Identity::TYPE_PROFILE, organizationId: $sponsorOrganization->id);
        $profile = $sponsorOrganization->findOrMakeProfile($identity);
        $profileBankAccount = $profile->profile_bank_accounts()->create([
            'iban' => $this->makeIban(),
            'name' => $this->makeIbanName(),
        ]);

        $this->apiMakeSponsorPayoutRequest($fund, [
            'profile_bank_account_id' => $profileBankAccount->id,
        ])->assertJsonMissingValidationErrors(['target_iban', 'target_name']);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorPayoutTargetSourceStoredForBankAccountSources(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $organization->forceFill([
            'allow_payouts' => true,
            'allow_profiles' => true,
        ])->save();

        $fund = $this->makePayoutEnabledFund($organization, fundConfigsData: [
            'allow_direct_payments' => true,
            'allow_reimbursements' => true,
        ]);

        $this->configureFundPayouts($fund);
        $this->assertPayoutsUpdated($fund);

        $profileIdentity = $this->makeIdentity(type: Identity::TYPE_PROFILE, organizationId: $organization->id);
        $profile = $organization->findOrMakeProfile($profileIdentity);
        $profileBankAccount = $profile->profile_bank_accounts()->create([
            'iban' => $this->makeIban(),
            'name' => $this->makeIbanName(),
        ]);
        $identity = $this->makeIdentity($this->makeUniqueEmail(), bsn: $this->randomFakeBsn());
        $result = $this->makePayoutVoucherViaApplication($identity, $fund);
        $fundRequest = $result['fund_request'];

        $reimbursementIdentity = $this->makeIdentity($this->makeUniqueEmail());
        $reimbursementVoucher = $this->makeTestVoucher($fund, $reimbursementIdentity, amount: 100);

        $reimbursement = $this
            ->makeReimbursement($reimbursementVoucher, submit: true)
            ->assign($organization->employees[0])
            ->approve();

        $payoutIdentity = $this->makeIdentity($this->makeUniqueEmail());
        $payoutVoucher = $this->makeTestVoucher($fund, $payoutIdentity);
        $previousPayoutTransaction = $payoutVoucher->makeTransaction([
            'initiator' => VoucherTransaction::INITIATOR_SPONSOR,
            'target' => VoucherTransaction::TARGET_PAYOUT,
            'target_iban' => $this->makeIban(),
            'target_name' => $this->makeIbanName(),
            'amount' => '50.00',
        ]);

        $cases = [
            [
                'field' => 'profile_bank_account_id',
                'id' => $profileBankAccount->id,
                'type' => 'profile_bank_account',
                'model' => $profileBankAccount,
            ],
            [
                'field' => 'fund_request_id',
                'id' => $fundRequest->id,
                'type' => 'fund_request',
            ],
            [
                'field' => 'reimbursement_id',
                'id' => $reimbursement->id,
                'type' => 'reimbursement',
            ],
            [
                'field' => 'payout_transaction_id',
                'id' => $previousPayoutTransaction->id,
                'type' => 'voucher_transaction',
            ],
        ];

        foreach ($cases as $case) {
            $res = $this->apiMakeSponsorPayoutRequest($fund, [
                'amount' => '25.00',
                $case['field'] => $case['id'],
            ]);

            $res->assertSuccessful();

            $transaction = VoucherTransaction::find($res->json('data.id'));

            $this->assertEquals($case['type'], $transaction->target_source_type);
            $this->assertEquals($case['id'], $transaction->target_source_id);
            $this->assertEquals($case['id'], $transaction->target_source->getKey());
        }
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorPayoutBankAccountsApiRequiresType(): void
    {
        $sponsorOrganization = $this->makeTestOrganization($this->makeIdentity());

        // Test missing type parameter
        $listRes = $this->apiGetSponsorPayoutBankAccountsRequest($sponsorOrganization);

        $listRes->assertJsonValidationErrorFor('type');

        // Test invalid type value
        $listRes = $this->apiGetSponsorPayoutBankAccountsRequest($sponsorOrganization, ['type' => 'invalid']);

        $listRes->assertJsonValidationErrorFor('type');
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorTransactionsListIncludesRequesterPayoutForVoucher(): void
    {
        $requester = $this->makeIdentity($this->makeUniqueEmail(), bsn: $this->randomFakeBsn());
        $sponsorOrganization = $this->makeTestOrganization($this->makeIdentity());
        $sponsorOrganization->forceFill([
            'allow_profiles' => true,
            'show_provider_transactions' => false,
        ])->save();

        $fund = $this->makePayoutEnabledFund($sponsorOrganization);
        $result = $this->makePayoutVoucherViaApplication($requester, $fund);
        $voucher = $result['voucher'];
        $fundRequest = $result['fund_request'];

        $payout = $this->apiMakePayout([
            'voucher_id' => $voucher->id,
            'amount' => '50.00',
            'fund_request_id' => $fundRequest->id,
        ], $requester);

        $listRes = $this->getJson(
            "/api/v1/platform/organizations/$sponsorOrganization->id/sponsor/transactions?voucher_id=$voucher->id",
            $this->makeApiHeaders($this->makeIdentityProxy($sponsorOrganization->identity)),
        );

        $listRes->assertSuccessful();
        $listRes->assertJsonFragment([
            'id' => $payout->id,
            'target' => VoucherTransaction::TARGET_PAYOUT,
        ]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSponsorIdentityShowsPayoutBankAccount(): void
    {
        $fundRequest = $this->makePayoutFundRequest();
        $fundRequest = $this->approveFundRequest($fundRequest);
        $organization = $fundRequest->fund->organization;
        $identity = $fundRequest->identity;

        $transaction = $fundRequest->vouchers[0]?->transactions[0];
        $this->assertNotNull($transaction);
        $this->assertEquals(VoucherTransaction::TARGET_PAYOUT, $transaction->target);

        $res = $this->getJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/identities/$identity->id",
            $this->makeApiHeaders($this->makeIdentityProxy($organization->identity)),
        );

        $res->assertSuccessful();
        $res->assertJsonFragment([
            'type' => 'payout',
            'type_id' => $transaction->id,
            'iban' => $transaction->target_iban,
            'name' => $transaction->target_name,
        ]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testPayoutFundRequestUsingFormula(): void
    {
        $fundRequest = $this->makePayoutFundRequest();
        $fundRequest = $this->approveFundRequest($fundRequest);

        $this->assertFundRequestGeneratedPayout($fundRequest);

        self::assertEquals(
            $fundRequest->fund->fund_formulas->where('type', FundFormula::TYPE_FIXED)->sum('amount'),
            $fundRequest->vouchers[0]?->transactions[0]?->amount,
        );
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testPayoutFundRequestUsingCustomAmount(): void
    {
        $fundRequest = $this->makePayoutFundRequest();
        $fundRequest = $this->approveFundRequest($fundRequest, ['amount' => 75]);

        $this->assertFundRequestGeneratedPayout($fundRequest);

        self::assertEquals(75, $fundRequest->vouchers[0]?->transactions[0]?->amount);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testPayoutFundRequestUsingCustomAmountWhenFormulaIsMissing(): void
    {
        $fundRequest = $this->makePayoutFundRequest();
        $fundRequest->fund->fund_formulas()->delete();

        $fundRequest = $this->approveFundRequest($fundRequest, ['amount' => 75]);
        $this->assertFundRequestGeneratedPayout($fundRequest);

        self::assertEquals(75, $fundRequest->vouchers[0]?->transactions[0]?->amount);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testPayoutFundRequestUsingCustomPreset(): void
    {
        $fundRequest = $this->makePayoutFundRequest();

        $fundRequest = $this->approveFundRequest($fundRequest, [
            'fund_amount_preset_id' => $fundRequest->fund->amount_presets[1]->id,
        ]);

        $this->assertFundRequestGeneratedPayout($fundRequest);

        self::assertEquals(
            $fundRequest->fund->amount_presets[1]->amount,
            $fundRequest->vouchers[0]?->transactions[0]?->amount,
        );
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testPayoutDelayTime(): void
    {
        $fundRequest = $this->makePayoutFundRequest();
        $fundRequest = $this->approveFundRequest($fundRequest);
        $organization = $fundRequest->fund->organization;

        $this->assertFundRequestGeneratedPayout($fundRequest);

        $transaction = $fundRequest->vouchers[0]?->transactions[0];

        self::assertTrue($transaction->transfer_at->isTomorrow());
        self::assertEquals(0, VoucherTransactionQuery::whereAvailableForBulking(
            VoucherTransaction::whereId($transaction->id),
        )->count());

        $res = $this->apiUpdateSponsorPayoutRequest($organization, $transaction, ['skip_transfer_delay' => true]);

        $res->assertSuccessful();
        $transaction->refresh();

        self::assertTrue($transaction->transfer_at->isToday());
        self::assertEquals(1, VoucherTransactionQuery::whereAvailableForBulking(
            VoucherTransaction::whereId($transaction->id),
        )->count());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testPayoutCancel(): void
    {
        $fundRequest = $this->makePayoutFundRequest();
        $fundRequest = $this->approveFundRequest($fundRequest);
        $organization = $fundRequest->fund->organization;

        $this->assertFundRequestGeneratedPayout($fundRequest);

        $transaction = $fundRequest->vouchers[0]?->transactions[0];

        self::assertEquals(VoucherTransaction::STATE_PENDING, $transaction->state);

        $res = $this->apiCancelSponsorPayoutRequest($organization, $transaction);

        $res->assertSuccessful();
        $transaction->refresh();

        self::assertEquals(VoucherTransaction::STATE_CANCELED, $transaction->state);
    }

    /**
     * @throws Throwable
     */
    public function testPayoutAmountWithoutAnyValidRecords(): void
    {
        $requester = $this->makeIdentity($this->makeUniqueEmail(), bsn: $this->randomFakeBsn());
        $sponsorOrganization = $this->makeTestOrganization($this->makeIdentity());
        $sponsorOrganization->forceFill(['allow_profiles' => true])->save();

        $fund = $this->makePayoutEnabledFund($sponsorOrganization, fundConfigsData: [
            'allow_voucher_records' => true,
            'allow_voucher_payouts_partial' => true,
        ]);

        $recordKey = 'payout_partial_' . token_generator()->generate(6);
        $recordType = $this->ensureNumberRecordType($sponsorOrganization, $recordKey);

        $fund->fund_payout_formulas()->create([
            'type' => FundPayoutFormula::TYPE_MULTIPLY,
            'amount' => 50,
            'record_type_key' => $recordKey,
        ]);

        $voucher = $fund->makeVoucher(identity: $requester, amount: 200);

        $bankAccount = $sponsorOrganization->findOrMakeProfile($requester)->profile_bank_accounts()->create([
            'iban' => $this->makeIban(),
            'name' => $this->makeIbanName(),
        ]);

        $data = [
            'voucher_id' => $voucher->id,
            'amount' => '50.00',
            'profile_bank_account_id' => $bankAccount->id,
        ];

        $this->apiMakePayoutRequest($data, $requester)->assertForbidden();

        $this->apiGetVoucherRequest($requester, $voucher)
            ->assertSuccessful()
            ->assertJsonPath('data.voucher_payout_has_valid_records', false);

        $voucher->voucher_records()->create([
            'record_type_id' => $recordType->id,
            'value' => 3,
        ]);

        $this->apiGetVoucherRequest($requester, $voucher)
            ->assertSuccessful()
            ->assertJsonPath('data.voucher_payout_has_valid_records', true);

        $this->apiMakePayout($data, $requester);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testPayoutBatchStoreUploadedCsvFile(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        $organization->forceFill(['allow_payouts' => true])->save();

        $this->configureFundPayouts($fund);
        $this->assertPayoutsUpdated($fund);

        $data = [
            'description' => 'Test description',
            'amount' => '50',
            'target_iban' => $this->faker()->iban(),
            'target_name' => $this->makeIbanName(),
        ];

        $this->apiMakeSponsorPayoutBatchRequest($fund, $data, appendFileData: true)->assertSuccessful();

        $employee = $organization->findEmployee($organization->identity);
        $log = $this->assertLogCreated($employee, $employee::EVENT_UPLOADED_PAYOUTS, 1);

        $this->assertLoggedUploadedFileContent($log, [$data]);
    }

    /**
     * @param Fund $fund
     * @return void
     */
    protected function configureFundPayouts(Fund $fund): void
    {
        $res = $this->patchJson(
            "/api/v1/platform/organizations/$fund->organization_id/funds/$fund->id",
            $this->getFundPayoutConfigs(),
            $this->makeApiHeaders($this->makeIdentityProxy($fund->organization->identity)),
        );

        $res->assertSuccessful();
        $fund->refresh();
    }

    /**
     * @param Fund $fund
     * @return void
     */
    protected function configureFundFundRequestPayouts(Fund $fund): void
    {
        $fund->fund_config->forceFill([
            'outcome_type' => FundConfig::OUTCOME_TYPE_PAYOUT,
            'iban_record_key' => 'iban',
            'iban_name_record_key' => 'iban_name',
        ])->save();

        $fund->organization->forceFill([
            'allow_payouts' => true,
            'fund_request_resolve_policy' => Organization::FUND_REQUEST_POLICY_AUTO_REQUESTED,
        ])->save();

        $this->configureFundPayouts($fund);
        $this->assertPayoutsUpdated($fund);

        $fund->syncCriteria([
            ['record_type_key' => 'iban', 'operator' => '*', 'value' => '', 'show_attachment' => false],
            ['record_type_key' => 'iban_name', 'operator' => '*', 'value' => '', 'show_attachment' => false],
        ]);

        $fund->refresh();
    }

    /**
     * @param Fund $fund
     * @return void
     */
    protected function assertPayoutsNotUpdated(Fund $fund): void
    {
        self::assertNull($fund->fund_config->custom_amount_min);
        self::assertNull($fund->fund_config->custom_amount_max);
        self::assertFalse($fund->fund_config->allow_preset_amounts);
        self::assertFalse($fund->fund_config->allow_preset_amounts_validator);
        self::assertFalse($fund->fund_config->allow_custom_amounts);
        self::assertFalse($fund->fund_config->allow_custom_amounts_validator);
        self::assertEmpty($fund->amount_presets->toArray());
    }

    /**
     * @param Fund $fund
     * @return void
     */
    protected function assertPayoutsUpdated(Fund $fund): void
    {
        $configs = $this->getFundPayoutConfigs();

        self::assertEquals($configs['custom_amount_min'], $fund->fund_config->custom_amount_min);
        self::assertEquals($configs['custom_amount_max'], $fund->fund_config->custom_amount_max);
        self::assertEquals($configs['allow_preset_amounts'], $fund->fund_config->allow_preset_amounts);
        self::assertEquals($configs['allow_preset_amounts_validator'], $fund->fund_config->allow_preset_amounts_validator);
        self::assertEquals($configs['allow_custom_amounts'], $fund->fund_config->allow_custom_amounts);
        self::assertEquals($configs['allow_custom_amounts_validator'], $fund->fund_config->allow_custom_amounts_validator);

        self::assertEquals(
            array_sum(Arr::pluck($configs['amount_presets'], 'amount')),
            $fund->amount_presets->sum('amount'),
        );
    }

    /**
     * @return array
     */
    protected function getFundPayoutConfigs(): array
    {
        return [
            'custom_amount_min' => '10.00',
            'custom_amount_max' => '100.00',
            'allow_preset_amounts' => true,
            'allow_preset_amounts_validator' => true,
            'allow_custom_amounts' => true,
            'allow_custom_amounts_validator' => true,
            'amount_presets' => [
                ['name' => 'Preset #1', 'amount' => '10.00'],
                ['name' => 'Preset #2', 'amount' => '20.00'],
                ['name' => 'Preset #3', 'amount' => '30.00'],
            ],
        ];
    }

    /**
     * @param int $voucherAmount
     * @throws Throwable
     * @return array{
     *     organization: Organization,
     *     fund: Fund,
     *     identity: Identity,
     *     bank_account: ProfileBankAccount,
     *     voucher: Voucher
     * }
     */
    protected function makeVoucherBackedPayoutSetup(int $voucherAmount = 100): array
    {
        $organization = $this->makeTestOrganization($this->makeIdentity(), [
            'allow_payouts' => true,
            'allow_profiles' => true,
        ]);
        $fund = $this->makePayoutEnabledFund($organization);

        $this->configureFundPayouts($fund);

        $identity = $this->makeIdentity(type: Identity::TYPE_PROFILE, organizationId: $organization->id);
        $bankAccount = $organization->findOrMakeProfile($identity)->profile_bank_accounts()->create([
            'iban' => $this->makeIban(),
            'name' => $this->makeIbanName(),
        ]);

        return [
            'organization' => $organization,
            'fund' => $fund,
            'identity' => $identity,
            'bank_account' => $bankAccount,
            'voucher' => $this->makeTestVoucher($fund, $identity, amount: $voucherAmount),
        ];
    }

    /**
     * @param Fund $fund
     * @param Voucher $voucher
     * @param ProfileBankAccount $bankAccount
     * @param array $data
     * @param Identity|null $identity
     * @return TestResponse
     */
    protected function storeVoucherBackedPayout(
        Fund $fund,
        Voucher $voucher,
        ProfileBankAccount $bankAccount,
        array $data,
        ?Identity $identity = null,
    ): TestResponse {
        return $this->apiMakeSponsorPayoutRequest($fund, [
            'funding_type' => VoucherTransaction::PAYOUT_FUNDING_TYPE_VOUCHER,
            'voucher_id' => $voucher->id,
            'profile_bank_account_id' => $bankAccount->id,
            ...$data,
        ], $identity);
    }

    /**
     * @param Fund $fund
     * @param Voucher $voucher
     * @param ProfileBankAccount $bankAccount
     * @return void
     */
    protected function assertVoucherRejectedForVoucherBackedPayout(
        Fund $fund,
        Voucher $voucher,
        ProfileBankAccount $bankAccount,
    ): void {
        $this->storeVoucherBackedPayout($fund, $voucher, $bankAccount, [
            'amount' => '25.00',
        ])->assertJsonValidationErrorFor('voucher_id');
    }

    /**
     * @throws Throwable
     * @return FundRequest
     */
    protected function makePayoutFundRequest(): FundRequest
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);
        $this->configureFundFundRequestPayouts($fund);

        $recordTypes = $fund->criteria->pluck('id', 'record_type.key');

        return $this->makeFundRequest($fund, [
            ['fund_criterion_id' => $recordTypes['iban'], 'value' => $this->faker()->iban(), 'files' => null],
            ['fund_criterion_id' => $recordTypes['iban_name'], 'value' => 'John doe', 'files' => null],
        ]);
    }

    /**
     * @param Fund $fund
     * @param array $records
     * @return FundRequest
     */
    protected function makeFundRequest(Fund $fund, array $records): FundRequest
    {
        $requester = $this->makeIdentity(email: $this->makeUniqueEmail(), bsn: 123456789);
        $requesterIdentityAuth = $this->makeApiHeaders($requester);

        // make the fund request
        $response = $this->postJson("/api/v1/platform/funds/$fund->id/requests", [
            'contact_information' => 'Test info',
            'records' => $records,
        ], $requesterIdentityAuth);

        $response->assertSuccessful();
        $fundRequest = FundRequest::find($response->json('data.id'));

        self::assertNotNull($fundRequest);

        return $fundRequest;
    }

    /**
     * @param FundRequest $fundRequest
     * @param array $data
     * @return FundRequest
     */
    protected function approveFundRequest(FundRequest $fundRequest, array $data = []): FundRequest
    {
        $employee = $fundRequest->fund->organization->employees[0];

        $this->apiFundRequestAssignRequest($fundRequest, $employee)->assertSuccessful();
        $this->apiFundRequestApproveRequest($fundRequest, $employee, $data)->assertSuccessful();

        return $fundRequest;
    }

    /**
     * @param FundRequest $fundRequest
     * @return void
     */
    protected function assertFundRequestGeneratedPayout(FundRequest $fundRequest): void
    {
        $voucher = $fundRequest->vouchers[0];
        $transaction = $voucher?->transactions[0];

        self::assertNotNull($voucher);
        self::assertNotNull($transaction);
        self::assertEquals(VoucherTransaction::TARGET_PAYOUT, $transaction?->target);
    }
}
