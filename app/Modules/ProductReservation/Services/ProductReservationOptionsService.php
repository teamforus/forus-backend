<?php

namespace App\Modules\ProductReservation\Services;

use App\Models\Enums\PassReservationProfileMode;
use App\Models\Enums\WebshopWalletMode;
use App\Models\FundProviderProduct;
use App\Models\Identity;
use App\Models\Product;
use App\Models\Voucher;
use App\Modules\ProductReservation\Data\ProductReservationOptions;
use App\Modules\ProductReservation\Data\ProductReservationProfile;
use App\Modules\ProductReservation\Data\ProductReservationVoucherOption;
use App\Modules\VoucherPass\Models\VoucherPass;
use App\Modules\VoucherPass\Queries\VoucherPassQuery;
use App\Scopes\Builders\FundProviderProductQuery;
use App\Scopes\Builders\ProductSubQuery;
use App\Scopes\Builders\VoucherQuery;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

final class ProductReservationOptionsService
{
    /**
     * @param Product $product
     * @param Identity|null $viewer
     * @param WebshopWalletMode $mode
     * @param PassReservationProfileMode $profileMode
     * @throws Exception
     * @return ProductReservationOptions
     */
    public function forProduct(
        Product $product,
        ?Identity $viewer,
        WebshopWalletMode $mode,
        PassReservationProfileMode $profileMode = PassReservationProfileMode::Prefill,
    ): ProductReservationOptions {
        if (!$viewer || $product->trashed() || $product->expired || $product->isPayoutInformation()) {
            return new ProductReservationOptions();
        }

        if ($product->sold_out || !$product->reservationsEnabled()) {
            return new ProductReservationOptions();
        }

        if (!$product->unlimited_stock) {
            $product->loadCount(['product_reservations_pending', 'voucher_transactions_sold']);
        }

        $stock = $product->stock_amount;

        if ($stock !== null && $stock <= 0) {
            return new ProductReservationOptions();
        }

        $direct = $mode->allowsDirectVouchers();
        $passes = $mode->allowsPasses() ? $this->activePasses($viewer) : new Collection();

        $coverage = [];

        foreach ($passes as $pass) {
            foreach ($pass->effectiveFundIds() as $fundId) {
                $coverage[$pass->owner_identity_id][$fundId][] = $pass->id;
            }
        }

        $vouchers = $this->candidateVouchers($product, $direct ? $viewer->id : null, $coverage);

        if ($vouchers->isEmpty()) {
            return new ProductReservationOptions();
        }

        $options = $this->eligibleVouchers($product, $vouchers, $stock);
        $directIds = [];
        $passVouchers = [];

        foreach ($options as $option) {
            $voucher = $option->voucher;

            if ($direct && $voucher->identity_id === $viewer->id && empty($voucher['reservation_pass_required'])) {
                $directIds[] = $voucher->id;
            }

            foreach ($coverage[$voucher->identity_id][$voucher->fund_id] ?? [] as $passId) {
                $passVouchers[$passId][] = $voucher->id;
            }
        }

        if (!$passVouchers) {
            return new ProductReservationOptions($options, $directIds);
        }

        $locked = $profileMode->isLocked();
        $passes = $passes->whereIn('id', array_keys($passVouchers));
        $passes->load(ProductReservationProfile::relations($locked && $product->isReservationAddressFieldRequested()));

        $passOptions = [];

        foreach ($passes as $pass) {
            $passOptions[] = [
                'pass' => $pass,
                'voucher_ids' => $passVouchers[$pass->id],
                'profile' => $locked ? new ProductReservationProfile($pass, $product) : null,
            ];
        }

        return new ProductReservationOptions($options, $directIds, $passOptions);
    }

    /**
     * @param Identity $viewer
     * @return Collection<int, VoucherPass>
     */
    private function activePasses(Identity $viewer): Collection
    {
        $query = VoucherPassQuery::forIdentity($viewer->id);
        $gate = Gate::forUser($viewer);

        return VoucherPassQuery::whereEffectiveState($query, VoucherPass::STATE_ACTIVE)
            ->with(['explicit_funds:id,organization_id', 'type.funds:id,organization_id'])
            ->orderBy('id')
            ->get()
            ->filter(fn (VoucherPass $pass) => $gate->allows('viewContentRequester', $pass));
    }

    /**
     * @param Product $product
     * @param int|null $directOwnerId
     * @param array<int, array<int, list<int>>> $coverage Pass IDs by owner and fund.
     * @return Collection<int, Voucher>
     */
    private function candidateVouchers(Product $product, ?int $directOwnerId, array $coverage): Collection
    {
        if (!$directOwnerId && !$coverage) {
            return new Collection();
        }

        $query = VoucherQuery::whereReservationCandidate(Voucher::query(), $product)
            ->where(static function (Builder $query) use ($directOwnerId, $coverage) {
                if ($directOwnerId) {
                    $query->where('identity_id', $directOwnerId);
                }

                foreach ($coverage as $ownerId => $funds) {
                    $query->orWhere(static function (Builder $query) use ($ownerId, $funds) {
                        $query->where('identity_id', $ownerId)->whereIn('fund_id', array_keys($funds));
                    });
                }
            });

        VoucherQuery::addBalanceFields($query);
        VoucherQuery::withReservationActivity($query, $product->id);

        return $query->with(['fund.fund_config', 'fund.organization:id,name'])
            ->orderBy('id')
            ->get()
            ->filter(static fn (Voucher $voucher) => empty($voucher['reservation_pass_required']) ||
                isset($coverage[$voucher->identity_id][$voucher->fund_id]));
    }

    /**
     * @param Product $product
     * @param int[] $fundIds
     * @return array<int, FundProviderProduct>
     */
    private function approvalsByFund(Product $product, array $fundIds): array
    {
        return FundProviderProductQuery::whereCurrentForProduct(FundProviderProduct::query(), $product->id)
            ->join('fund_providers', 'fund_providers.id', 'fund_provider_products.fund_provider_id')
            ->where('fund_providers.organization_id', $product->organization_id)
            ->whereIn('fund_providers.fund_id', $fundIds)
            ->get(['fund_provider_products.*', 'fund_providers.fund_id'])
            ->keyBy('fund_id')
            ->all();
    }

    /**
     * @param Product $product
     * @param Collection<int, Voucher> $vouchers
     * @param int|null $stock
     * @throws Exception
     * @return list<ProductReservationVoucherOption>
     */
    private function eligibleVouchers(Product $product, Collection $vouchers, ?int $stock): array
    {
        $eligibility = ProductReservationEligibility::forRequester();
        $approvals = $this->approvalsByFund($product, $vouchers->pluck('fund_id')->unique()->all());

        $stats = ProductSubQuery::reservationStatsForVouchers($product, $vouchers->modelKeys())
            ->get(['reservation_voucher_id', 'limit_available', 'limit_total_available'])
            ->keyBy('reservation_voucher_id');

        $options = [];

        foreach ($vouchers as $voucher) {
            /** @var Product|null $limits */
            $limits = $stats->get($voucher->id);
            $approval = $approvals[$voucher->fund_id] ?? null;
            $quote = $limits ? $eligibility->getQuoteIfEligible($voucher, $product, $approval, $limits) : null;

            if (!$quote) {
                continue;
            }

            $remaining = Arr::whereNotNull([$limits['limit_available'], $limits['limit_total_available'], $stock]);

            $options[] = new ProductReservationVoucherOption(
                $voucher,
                $quote,
                $remaining ? min($remaining) : null,
                $voucher->calcExpireDateForProduct($product),
            );
        }

        return $options;
    }
}
