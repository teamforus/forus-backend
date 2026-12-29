<?php

namespace Tests\Traits;

use App\Models\Fund;
use App\Models\Identity;
use App\Models\Voucher;
use App\Models\VoucherTransaction;
use App\Modules\VoucherPass\Models\VoucherPass;
use Throwable;

trait MakesVoucherPassContentFixtures
{
    /**
     * @param VoucherPass $pass
     * @param Fund $firstSelectedFund
     * @param Identity $owner
     * @throws Throwable
     * @return array{secondSelectedFund: Fund, olderVoucher: Voucher, newerVoucher: Voucher, expiredVoucher: Voucher}
     */
    protected function makePassVoucherPageFixture(VoucherPass $pass, Fund $firstSelectedFund, Identity $owner): array
    {
        $secondSelectedFund = $this->makeTestFund($firstSelectedFund->organization);
        $unselectedFund = $this->makeTestFund($firstSelectedFund->organization);
        $pass->explicit_funds()->attach([$firstSelectedFund->id, $secondSelectedFund->id, $unselectedFund->id]);
        $this->makeTestVoucher($unselectedFund, $owner);

        $olderVoucher = $this->makeTestVoucher($firstSelectedFund, $owner);
        $olderVoucher->forceFill(['created_at' => '2020-01-01'])->save();
        $newerVoucher = $this->makeTestVoucher($secondSelectedFund, $owner);

        $expiredVoucher = $this->makeTestVoucher($secondSelectedFund, $owner);
        $expiredVoucher->update(['expire_at' => '2020-01-02']);

        $product = $this->makeTestProduct($firstSelectedFund->organization);
        $this->makeTestProductVoucher($firstSelectedFund, $owner, productId: $product->id);
        $this->makeTestVoucher($this->makeTestFund($firstSelectedFund->organization), $owner);

        return compact('secondSelectedFund', 'olderVoucher', 'newerVoucher', 'expiredVoucher');
    }

    /**
     * @param VoucherPass $pass
     * @param Fund $fund
     * @param Identity $owner
     * @throws Throwable
     * @return array{
     *     parentVoucher: Voucher,
     *     otherCoveredVoucher: Voucher,
     *     recipientVoucher: Voucher,
     *     directTransaction: VoucherTransaction,
     *     otherVoucherTransaction: VoucherTransaction,
     *     reservationTransactionId: int,
     * }
     */
    protected function makePassReservationHistoryFixture(VoucherPass $pass, Fund $fund, Identity $owner): array
    {
        $parentVoucher = $this->makeTestVoucher($fund, $owner);
        $otherCoveredVoucher = $this->makeTestVoucher($fund, $owner);
        $recipientVoucher = $this->makeTestVoucher($fund, $pass->target_identity);

        $directTransaction = $parentVoucher->makeTransaction(['amount' => 1]);
        $directTransaction->forceFill(['created_at' => $pass->created_at->copy()->subDay()])->save();
        $otherVoucherTransaction = $otherCoveredVoucher->makeTransaction(['amount' => 2]);
        $recipientVoucher->makeTransaction(['amount' => 3]);

        $product = $this->makeTestProduct($this->makeTestProviderOrganization($this->makeIdentity()));
        $this->addProductToFund($fund, $product, false);
        $reservation = $parentVoucher->reserveProduct($product)->acceptProvider();
        $reservationTransactionId = $reservation->voucher_transaction_id;

        return compact(
            'parentVoucher',
            'otherCoveredVoucher',
            'recipientVoucher',
            'directTransaction',
            'otherVoucherTransaction',
            'reservationTransactionId',
        );
    }

    /**
     * @param VoucherPass $pass
     * @param Fund $selectedFund
     * @param Identity $owner
     * @throws Throwable
     * @return array{topUp: VoucherTransaction, debit: VoucherTransaction}
     */
    protected function makePassTransactionPeriodFixture(VoucherPass $pass, Fund $selectedFund, Identity $owner): array
    {
        $unselectedFund = $this->makeTestFund($selectedFund->organization);
        $pass->explicit_funds()->attach([$selectedFund->id, $unselectedFund->id]);

        $voucher = $this->makeTestVoucher($selectedFund, $owner);
        $unselectedFundVoucher = $this->makeTestVoucher($unselectedFund, $owner);

        $topUp = $voucher->makeTransaction(['amount' => 10, 'target' => 'top_up']);
        $debit = $voucher->makeTransaction(['amount' => 2]);

        $topUp->forceFill(['created_at' => '2025-05-01 00:00:00'])->save();
        $debit->forceFill(['created_at' => '2025-05-02 23:59:59'])->save();

        foreach (['2025-04-30 23:59:59', '2025-05-03 00:00:00'] as $outsidePeriod) {
            $voucher->makeTransaction(['amount' => 1])->forceFill(['created_at' => $outsidePeriod])->save();
        }

        $unselectedFundVoucher
            ->makeTransaction(['amount' => 2])
            ->forceFill(['created_at' => $debit->created_at])
            ->save();

        return compact('topUp', 'debit');
    }
}
