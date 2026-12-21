<?php

namespace App\Http\Resources;

use App\Http\Requests\BaseFormRequest;
use App\Models\Enums\ProductPaymentSource;
use App\Models\Enums\ProductPriceType;
use App\Models\Fund;
use App\Models\Product;
use App\Models\Voucher;
use App\Models\VoucherTransaction;
use App\Scopes\Builders\FundQuery;
use App\Scopes\Builders\ProductSubQuery;
use App\Services\EventLogService\Models\EventLog;
use Exception;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Collection as SupportCollection;

/**
 * @property Voucher $resource
 */
class VoucherResource extends BaseJsonResource
{
    /**
     * @var array
     */
    public const array LOAD = [
        'logs',
        'last_transaction',
        'transactions',
        'product_vouchers.fund',
        'product_vouchers.product.photos.presets',
        'product_vouchers.product_reservation',
        'reimbursements_pending',
        'fund.fund_config.implementation',
        'top_up_transactions',
        'fund.fund_payout_formulas',
    ];

    public const array LOAD_NESTED = [
        'fund.logo' => MediaCompactResource::class,
        'product.photos' => MediaResource::class,
        'product.organization' => OrganizationBasicWithPrivateResource::class,
        'product.organization.offices' => OfficeResource::class,
        'fund.organization' => OrganizationBasicWithPrivateResource::class,
        'fund.provider_organizations_approved.offices' => OfficeResource::class,
        'all_transactions' => VoucherTransactionResource::class,
        'fund.fund_physical_card_types' => FundPhysicalCardTypeResource::class,
        'physical_cards.physical_card_type' => PhysicalCardTypeResource::class,
        'voucher_records' => VoucherRecordResource::class,
    ];

    public const array LOAD_COUNT = [
        'transactions',
        'requester_payouts',
    ];

    /**
     * Transform the resource into an array.
     *
     * @param Request $request
     * @throws Exception
     * @return array
     */
    public function toArray(Request $request): array
    {
        $voucher = $this->resource;
        $physicalCard = $voucher->physical_cards[0] ?? null;

        return [
            ...$voucher->only([
                'id', 'number', 'returnable', 'address',
                'requester_payouts_count', 'expired', 'deactivated', 'type', 'external',
            ]),
            ...$this->getBaseFields($voucher),
            ...$this->getOptionalFields($voucher),
            'history' => $this->getStateHistory($voucher),
            'expire_at' => [
                'date' => $voucher->expire_at->format('Y-m-d H:i:s.00000'),
                'timeZone' => $voucher->expire_at->timezone->getName(),
            ],
            'expire_at_locale' => format_date_locale($voucher->expire_at),
            'last_active_day' => $voucher->last_active_day->format('Y-m-d'),
            'last_active_day_locale' => format_date_locale($voucher->last_active_day),
            'last_transaction_at' => $voucher->last_transaction?->created_at->format('Y-m-d'),
            'last_transaction_at_locale' => $voucher->last_transaction ? format_date_locale(
                $voucher->last_transaction->created_at
            ) : null,
            'timestamp' => $voucher->created_at->timestamp,
            'fund' => $this->getFundResource($voucher),
            'physical_card' => new PhysicalCardResource($physicalCard),
            'product_vouchers' => $this->getProductVouchers($voucher->product_vouchers),
            'query_product' => $this->queryProduct($voucher, $request->get('product_id')),
            'voucher_payout_partial_amounts' => $voucher->getPayoutPartialAmounts(),
            'voucher_payout_partial_amounts_label_type' => $voucher->getPayoutPartialAmountsLabelType(),
            'voucher_payout_has_valid_records' => $voucher->identityHasValidRecordsForPayout(),
            ...$this->getRecords($voucher),
        ];
    }

    /**
     * @param Voucher $voucher
     * @param int|null $product_id
     * @throws Exception
     * @return array|null
     */
    public function queryProduct(Voucher $voucher, ?int $product_id = null): ?array
    {
        /** @var Product|null $product */
        $product = $product_id ? ProductSubQuery::appendReservationStats([
            'voucher_id' => $voucher->id,
        ], Product::whereId($product_id))->first() : null;

        if (!$product) {
            return null;
        }

        $expire_at = $voucher->calcExpireDateForProduct($product);
        $reservable_expire_at = $expire_at?->format('Y-m-d');
        $allow_reservations = $voucher->fund->fund_config->allow_reservations;

        $reservable_enabled = $allow_reservations &&
            !$product->isPayoutInformation() &&
            $product->reservationsEnabled();

        $approval = $product->getFundProviderProduct($voucher->fund);

        $priceUser = ProductPriceType::forProduct($product)->requiresCheckoutPrice()
            ? null
            : $product->requesterPriceForApproval($approval);

        $amountExtra = '0.00';

        if ($product->paymentSourceFor($approval) === ProductPaymentSource::External) {
            $has_amount = BaseFormRequest::createFrom(request())->isWebshop() &&
                $voucher->fund->allowsExternalPayments($product) &&
                $voucher->hasMinimumBalanceForExternalPayment();
        } elseif ($priceUser === null) {
            $has_amount = true;
        } else {
            $balance = $voucher->amount_available;
            $has_amount = $balance >= $priceUser;

            if (!$has_amount && $product->reservationExtraPaymentsEnabled($voucher->fund, $balance)) {
                $amountExtra = bcsub($priceUser, $balance, 2);
            }
        }

        $limitAvailable = $product['limit_available'];
        $limitTotalAvailable = $product['limit_total_available'];

        $reservable = $reservable_enabled && ($has_amount || $amountExtra > 0) &&
            !$product->sold_out && !$product->expired &&
            ($limitAvailable === null || $limitAvailable > 0) &&
            ($limitTotalAvailable === null || $limitTotalAvailable > 0) &&
            FundQuery::whereProductsAreApprovedAndActiveFilter(Fund::whereKey($voucher->fund_id), $product)->exists();

        return [
            'reservable' => $reservable,
            'price_user' => $reservable ? $priceUser : null,
            'amount_extra' => $reservable ? $amountExtra : '0.00',
            'reservable_expire_at' => $reservable_expire_at,
            'reservable_expire_at_locale' => format_date_locale($reservable_expire_at ?? null),
        ];
    }

    /**
     * @param Voucher $voucher
     * @return array
     */
    protected function getRecords(Voucher $voucher): array
    {
        if (!$voucher->fund?->fund_config?->allow_voucher_records) {
            return [];
        }

        $records = $voucher->voucher_records->sortBy(['record_type_id']);

        return [
            'records' => VoucherRecordResource::collection($records),
            'records_title' => $voucher->getRecordsTitle(),
        ];
    }

    /**
     * @param Voucher $voucher
     * @return SupportCollection
     */
    protected function getStateHistory(Voucher $voucher): SupportCollection
    {
        $logs = $voucher->requesterHistoryLogs();

        return $logs->map(fn (EventLog $eventLog) => [
            ...$eventLog->only('id', 'event'),
            'event_locale' => $eventLog->eventDescriptionLocaleWebshop(),
            'created_at' => $eventLog->created_at->format('Y-m-d'),
            'created_at_locale' => format_date_locale($eventLog->created_at),
        ])->values();
    }

    /**
     * @param Voucher $voucher
     * @return array
     */
    protected function getBaseFields(Voucher $voucher): array
    {
        if ($voucher->isBudgetType()) {
            $amount = $voucher->amount_available_cached;
            $used = $amount == 0;
            $productResource = null;
        } elseif ($voucher->type === 'product') {
            $used = $voucher->transactions_count > 0;
            $amount = $voucher->amount;

            $productResource = [
                ...$voucher->product->only([
                    'id', 'name', 'description', 'description_html', 'price', 'price_locale',
                    'total_amount', 'sold_amount', 'organization_id',
                ]),
                ...$voucher->product->translateColumns($voucher->product->only([
                    'name', 'description_html',
                ])),
                'price_locale' => $voucher->product->priceLocale(),
                'photos' => MediaResource::collection($voucher->product->photos),
                'organization' => new OrganizationBasicWithPrivateResource($voucher->product->organization),
            ];
        } else {
            abort('Unknown voucher type!', 403);
        }

        return [
            'used' => $used,
            'product' => $productResource,
            'amount' => currency_format($amount),
            'amount_locale' => $voucher->fund->fund_config->hide_voucher_amount
                ? null
                : currency_format_locale($amount),
        ];
    }

    /**
     * @param Voucher $voucher
     * @return array
     */
    protected function getOptionalFields(Voucher $voucher): array
    {
        return [
            'offices' => $this->getOffices($voucher),
            'transactions' => $this->getTransactions($voucher),
        ];
    }

    /**
     * @param Voucher $voucher
     * @return array
     */
    protected function getFundResource(Voucher $voucher): array
    {
        $fund = $voucher->fund;
        $payoutAmount = $fund->voucherPayoutAmountForIdentityCached($voucher->identity, $voucher);

        return  [
            ...$fund->only('id', 'state', 'type'),
            ...$fund->translateColumns($fund->only(['name', 'description_short', 'how_it_works_html'])),
            'url_webshop' => $fund->fund_config->implementation->url_webshop ?? null,
            'logo' => new MediaCompactResource($fund->logo),
            'organization' => new OrganizationBasicWithPrivateResource($fund->organization),
            'allow_physical_cards' => $fund->fund_config->allow_physical_cards,
            'allow_blocking_vouchers' => $fund->fund_config->allow_blocking_vouchers,
            'fund_physical_card_types' => FundPhysicalCardTypeResource::collection($fund->fund_physical_card_types),
            ...$fund->fund_config->only([
                'allow_reimbursements', 'show_qr_code', 'allow_voucher_payouts', 'allow_voucher_payout_count',
                'hide_voucher_amount', 'allow_voucher_payout_note',
            ]),
            'allow_voucher_payout_buttons' => $fund->fund_config->getAllowedVoucherPayoutButtonsMap(),
            'voucher_payout_fixed_amount' => $payoutAmount === null ? null : currency_format($payoutAmount),
        ];
    }

    /**
     * @param Collection|Voucher[]|null $product_vouchers
     * @return Voucher[]|SupportCollection|null
     */
    protected function getProductVouchers(
        Collection|array|null $product_vouchers
    ): SupportCollection|array|null {
        return $product_vouchers?->map(fn (Voucher $product_voucher) => [
            'amount' => currency_format($product_voucher->amount),
            'amount_locale' => currency_format_locale($product_voucher->amount),
            'timestamp' => $product_voucher->created_at->timestamp,
            'product' => self::getProductDetails($product_voucher),
            'product_reservation' => $product_voucher->product_reservation?->only('id', 'code'),
            ...$this->timestamps($product_voucher, 'created_at'),
        ])->values();
    }

    /**
     * @param Voucher $product_voucher
     * @return array
     */
    protected static function getProductDetails(Voucher $product_voucher): array
    {
        return [
            ...$product_voucher->product->only([
                'id', 'name', 'description', 'total_amount',
                'sold_amount', 'product_category_id', 'organization_id',
            ]),
            'price' => currency_format($product_voucher->product->price),
            'price_locale' => $product_voucher->product->price_locale,
        ];
    }

    /**
     * @param Voucher $voucher
     * @return AnonymousResourceCollection
     */
    protected function getTransactions(Voucher $voucher): AnonymousResourceCollection
    {
        $transactions = BaseFormRequest::createFromBase(request())->isMeApp() ?
            $voucher->all_transactions->where('target', VoucherTransaction::TARGET_PROVIDER) :
            $voucher->all_transactions;

        return VoucherTransactionResource::collection($transactions);
    }

    /**
     * @param Voucher $voucher
     * @return AnonymousResourceCollection
     */
    protected function getOffices(Voucher $voucher): AnonymousResourceCollection
    {
        $offices = $voucher->isBudgetType() ?
            $voucher->fund->provider_organizations_approved->pluck('offices')->flatten() :
            $voucher->product->organization->offices;

        return OfficeResource::collection($offices);
    }
}
