<?php

namespace Tests\Feature\AppRequester;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;
use Tests\Traits\MakesTestVoucherPasses;
use Tests\Traits\MakesTestVouchers;
use Tests\Traits\MakesVoucherPassContentFixtures;
use Throwable;

class RequesterAppVoucherPassTransactionsTest extends TestCase
{
    use DatabaseTransactions;
    use MakesTestVoucherPasses;
    use MakesTestVouchers;
    use MakesVoucherPassContentFixtures;

    /**
     * @throws Throwable
     * @return void
     */
    public function testParentVoucherHistoryIncludesItsReservationTransactions(): void
    {
        [
            'sharedPass' => $pass,
            'fund' => $fund,
            'owner' => $owner,
            'target' => $recipient,
        ] = $this->makeRequesterPassFixture();

        [
            'parentVoucher' => $parentVoucher,
            'otherCoveredVoucher' => $otherCoveredVoucher,
            'recipientVoucher' => $recipientVoucher,
            'directTransaction' => $directTransaction,
            'otherVoucherTransaction' => $otherVoucherTransaction,
            'reservationTransactionId' => $reservationTransactionId,
        ] = $this->makePassReservationHistoryFixture($pass, $fund, $owner);

        $cases = [
            [[], [$directTransaction->id, $reservationTransactionId, $otherVoucherTransaction->id]],
            [['voucher_id' => $parentVoucher->id], [$directTransaction->id, $reservationTransactionId]],
            [['voucher_id' => $recipientVoucher->id], []],
        ];

        foreach ($cases as [$filters, $expectedTransactionIds]) {
            $response = $this->apiGetRequesterAppPassTransactionsRequest($pass, $recipient, $filters)->assertOk();

            $this->assertEqualsCanonicalizing($expectedTransactionIds, $response->collect('data')->pluck('id')->all());
        }

        $voucherRows = $this->apiGetRequesterAppPassVouchersRequest($pass, $recipient)->assertOk()->collect('data');

        $this->assertEqualsCanonicalizing(
            [$parentVoucher->id, $otherCoveredVoucher->id],
            $voucherRows->pluck('id')->all(),
        );
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testDirectionAndDateFiltersKeepOnlyMatchingFundTransactions(): void
    {
        [
            'sharedPass' => $pass,
            'fund' => $selectedFund,
            'owner' => $owner,
            'target' => $recipient,
        ] = $this->makeRequesterPassFixture();

        [
            'topUp' => $topUp,
            'debit' => $debit,
        ] = $this->makePassTransactionPeriodFixture($pass, $selectedFund, $owner);

        $baseFilters = ['fund_ids' => [$selectedFund->id], 'from' => '2025-05-01', 'to' => '2025-05-02'];

        $cases = [
            ['incoming', [$topUp->id]],
            ['outgoing', [$debit->id]],
            [null, [$topUp->id, $debit->id]],
        ];

        foreach ($cases as [$direction, $expectedTransactionIds]) {
            $filters = $direction === null ? $baseFilters : [...$baseFilters, 'direction' => $direction];
            $response = $this->apiGetRequesterAppPassTransactionsRequest($pass, $recipient, $filters)->assertOk();

            $this->assertEqualsCanonicalizing($expectedTransactionIds, $response->collect('data')->pluck('id')->all());
        }
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testTransactionsAreSortedByDisplayedVoucherDebit(): void
    {
        [
            'sharedPass' => $pass,
            'fund' => $fund,
            'owner' => $owner,
            'target' => $recipient,
        ] = $this->makeRequesterPassFixture();

        $voucher = $this->makeTestVoucher($fund, $owner);

        $partialDebit = $voucher->makeTransaction(['amount' => 100, 'amount_voucher' => 25, 'amount_extra_cash' => 5]);
        $fallbackDebit = $voucher->makeTransaction(['amount' => 50]);
        $zeroDebit = $voucher->makeTransaction(['amount' => 70, 'amount_voucher' => 0]);
        $debitsInAscendingOrder = [[$zeroDebit, 0], [$partialDebit, 25], [$fallbackDebit, 50]];

        foreach ([$partialDebit, $fallbackDebit, $zeroDebit] as $index => $transaction) {
            $transaction->forceFill(['created_at' => $pass->created_at->copy()->subDays($index + 1)])->save();
        }

        foreach ($debitsInAscendingOrder as $index => [$transaction, $expectedAmount]) {
            $filters = ['order_by' => 'amount', 'order_dir' => 'asc', 'per_page' => 1, 'page' => $index + 1];

            $this
                ->apiGetRequesterAppPassTransactionsRequest($pass, $recipient, $filters)
                ->assertOk()
                ->assertJsonPath('meta.total', 3)
                ->assertJsonPath('data.0.id', $transaction->id)
                ->assertJsonPath('data.0.amount', currency_format($expectedAmount))
                ->assertJsonPath('data.0.amount_locale', currency_format_locale($expectedAmount))
                ->assertJsonPath('data.0.amount_extra_cash', currency_format($transaction->amount_extra_cash));
        }

        $filters = ['order_by' => 'amount', 'order_dir' => 'desc'];
        $response = $this->apiGetRequesterAppPassTransactionsRequest($pass, $recipient, $filters)->assertOk();

        $this->assertSame(
            [$fallbackDebit->id, $partialDebit->id, $zeroDebit->id],
            $response->collect('data')->pluck('id')->all(),
        );
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testPassHidesAmountsWhenFundHidesVoucherAmounts(): void
    {
        [
            'sharedPass' => $pass,
            'fund' => $fund,
            'owner' => $owner,
            'target' => $recipient,
        ] = $this->makeRequesterPassFixture();

        $fund->fund_config->forceFill(['hide_voucher_amount' => true])->save();
        $voucher = $this->makeTestVoucher($fund, $owner, amount: 50);
        $transaction = $voucher->makeTransaction(['amount' => 10]);

        $this
            ->apiGetRequesterAppPassVouchersRequest($pass, $recipient)
            ->assertOk()
            ->assertJsonPath('data.0.id', $voucher->id)
            ->assertJsonPath('data.0.amount', null)
            ->assertJsonPath('data.0.amount_locale', null);

        $this
            ->apiGetRequesterAppPassTransactionsRequest($pass, $recipient)
            ->assertOk()
            ->assertJsonPath('data.0.id', $transaction->id)
            ->assertJsonPath('data.0.amount', null)
            ->assertJsonPath('data.0.amount_locale', null);
    }
}
