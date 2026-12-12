<?php

namespace App\Rules\ProductReservations;

use App\Http\Requests\BaseFormRequest;
use App\Models\Enums\ProductPaymentSource;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Voucher;
use App\Rules\BaseRule;
use App\Scopes\Builders\ProductQuery;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

class ProviderProductReservationBatchItemPermissionsRule extends BaseRule
{
    protected int $index;
    protected BaseFormRequest $request;
    protected Organization $organization;
    protected array $reservationsData;

    /**
     * ProviderProductReservationBatchItemRule constructor.
     * @param Organization $organization
     * @param array $reservationsData
     */
    public function __construct(
        Organization $organization,
        array $reservationsData = []
    ) {
        $this->request = BaseFormRequest::createFrom(request());
        $this->organization = $organization;
        $this->reservationsData = $reservationsData;
    }

    /**
     * Determine if the validation rule passes.
     *
     * @param  string  $attribute
     * @param  mixed  $value
     * @return bool
     */
    public function passes($attribute, $value): bool
    {
        // get current reservation index
        $this->index = (Arr::last(explode('.', $attribute)) ?? 0);

        /** @var Voucher|null $voucher current row voucher */
        /** @var Product|null $product current row product */
        $product = $this->reservationsData[$this->index]['product'] ?? null;
        $voucher = $this->reservationsData[$this->index]['voucher'] ?? null;
        $note = $this->reservationsData[$this->index]['note'] ?? '';

        // note has to be string
        if (!is_string($note)) {
            return $this->reject('Notitieveld mag alleen tekst bevatten.');
        }

        // product existence
        if (!$voucher) {
            return $this->reject('Tegoed niet gevonden.');
        }

        // product existence
        if (!$product) {
            return $this->reject('Aanbod niet gevonden.');
        }

        $access = Gate::inspect('availableForProviderReservation', $voucher);

        if ($access->denied()) {
            return $this->reject((string) $access ?: trans('invalid_provider'));
        }

        // validate product access
        if (($productAvailable = $this->validateProductAccess($voucher, $product)) !== true) {
            return $this->reject(is_string($productAvailable) ? $productAvailable : trans('invalid_product'));
        }

        return true;
    }

    /**
     * Get the validation error message.
     *
     * @return string
     */
    public function message(): string
    {
        return sprintf('Rij: %s: %s', $this->index + 1, ($this->messageText ?: ''));
    }

    /**
     * @param Voucher $voucher
     * @param Product $product
     * @return bool|string
     */
    protected function validateProductAccess(Voucher $voucher, Product $product): bool|string
    {
        $approval = $product->getFundProviderProduct($voucher->fund);

        if ($approval?->payment_source === ProductPaymentSource::External) {
            if (!$this->request->isDashboard()) {
                return trans('validation.product_reservation.external_payment_not_supported');
            }

            if (!$voucher->fund->allowsExternalPayments()) {
                return __('validation.external_payment_disabled');
            }

            if (!$product->supportsExternalReservation()) {
                return trans('validation.product_reservation.external_payment_product_type');
            }

            if ($approval->externalPaymentAmounts($product->price)->requiresCollection()) {
                return __('validation.product_reservation.external_payment_not_supported');
            }
        }

        if (!$product->reservationsEnabled()) {
            return trans('validation.product_reservation.reservation_not_enabled');
        }

        // The fund doesn't allow reservations
        if (!$voucher->fund->fund_config->allow_reservations) {
            return 'The fund is not allowing reservations';
        }

        // product belongs to another organization
        if ($product->organization_id !== $this->organization->id) {
            return 'Dit aanbod is niet geplaatst door uw organisatie.';
        }

        // product sold out
        if ($product->sold_out) {
            return 'Niet genoeg voorraad voor het aanbod. Het aanbod kan verhoogd worden in de beheeromgeving.';
        }

        $builder = Product::query();
        $builder = ProductQuery::whereNotInformational($builder);
        $builder = ProductQuery::approvedForFundsAndActiveFilter($builder, $voucher->fund_id);

        // check validity
        $allowed = $builder
            ->where('organization_id', $this->organization->id)
            ->where('id', '=', $product->id)
            ->exists();

        // This product was not approved for this found.
        return $allowed ?: 'Dit aanbod is niet geaccepteerd voor dit fonds.';
    }
}
