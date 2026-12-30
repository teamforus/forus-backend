<?php

namespace App\Models\Data;

use Carbon\CarbonImmutable;

readonly class FundVoucherCalculation
{
    /**
     * @param int $fundId
     * @param bool $hasBudgetFormulas
     * @param float|null $amount Null means there is no main voucher.
     * @param int $limitMultiplier
     * @param CarbonImmutable $expireAt
     * @param list<array{amount: string, quantity: int}> $multipleVouchers
     * @param list<array{
     *     product_id: int, amount: float, quantity: int, expire_at: CarbonImmutable
     * }> $products
     */
    public function __construct(
        public int $fundId,
        public bool $hasBudgetFormulas,
        public ?float $amount,
        public int $limitMultiplier,
        public CarbonImmutable $expireAt,
        public array $multipleVouchers,
        public array $products,
    ) {
    }

    /**
     * @return int
     */
    public function voucherCount(): int
    {
        return (int) ($this->amount !== null) +
            array_sum(array_column($this->multipleVouchers, 'quantity')) +
            array_sum(array_column($this->products, 'quantity'));
    }
}
