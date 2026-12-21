<?php

namespace App\Http\Requests\Api\Platform\Vouchers\Transactions;

use App\Exceptions\AuthorizationJsonException;
use App\Http\Requests\BaseFormRequest;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Voucher;
use App\Scopes\Builders\OrganizationQuery;
use App\Scopes\Builders\ProductQuery;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\UnauthorizedException;
use Illuminate\Validation\ValidationException;

/**
 * @property Voucher $voucher_address_or_physical_code
 */
class StoreVoucherTransactionRequest extends BaseFormRequest
{
    protected const string EXTRA_AMOUNT_FIELD = 'amount_extra_cash';

    public function __construct()
    {
        parent::__construct();
        $this->maxAttempts = 1;
        $this->decayMinutes = Config::get('forus.transactions.hard_limit') / 60;
    }

    /**
     * Determine if the user is authorized to make this request.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     * @throws AuthorizationJsonException
     * @throws HttpResponseException
     * @return bool
     */
    public function authorize(): bool
    {
        $this->throttleWithKey('to_many_attempts', $this, 'make_transaction', null, 403);

        $voucher = $this->voucher_address_or_physical_code;
        $productId = $this->input('product_id');

        if ($this->has('product_id') && ((!is_int($productId) && !is_string($productId)) ||
            filter_var($productId, FILTER_VALIDATE_INT) === false)) {
            throw ValidationException::withMessages([
                'product_id' => trans('validation.integer', ['attribute' => 'product_id']),
            ]);
        }

        $product = $voucher->isBudgetType() && $productId !== null ? Product::find($productId) : null;

        $this->validatePaymentSource($voucher, $product);

        if ($this->has('product_id') && $this->has('amount')) {
            abort(422, 'Je kan alleen `product_id` of `amount` indienen maar niet beide tegelijkertijd.');
        }

        $authorized = $productId !== null ?
            Gate::allows('useAsProviderWithProducts', [$voucher, (int) $productId]) :
            Gate::allows('useAsProvider', $voucher);

        Gate::authorize('makeTransactionThrottle', $voucher);

        return $authorized;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {
        $voucher = $this->voucher_address_or_physical_code;
        $commonRules = $this->commonRules();

        if ($voucher->isBudgetType()) {
            return [...$this->budgetVoucherRules($voucher), ...$commonRules];
        }

        if ($voucher->isProductType()) {
            return $commonRules;
        }

        throw new UnauthorizedException('Invalid voucher type.');
    }

    /**
     * @param Voucher $voucher
     * @param Product|null $product
     * @throws HttpResponseException|ValidationException
     * @return void
     */
    public function validatePaymentSource(Voucher $voucher, ?Product $product): void
    {
        if (!$voucher->supportsLegacyProductPayment($product)) {
            abort(new JsonResponse([
                'message' => trans('validation.product_reservation.external_payment_not_supported'),
            ], 422));
        }

        $isUnpricedDiscount = $voucher->product_reservation?->hasVariablePrice() ??
            ($product ?? $voucher->product)?->hasDiscountPriceType();

        if ($isUnpricedDiscount) {
            Validator::make($this->all(), [
                'product_id' => 'sometimes|integer|in:' . ($voucher->product_id ?? $product?->id),
                'amount' => 'nullable|numeric|between:0,0',
                static::EXTRA_AMOUNT_FIELD => 'nullable|numeric|between:0,0',
            ])->validate();
        }
    }

    /**
     * @param Voucher $voucher
     * @throws ValidationException
     * @return void
     */
    public function validateBudgetPayment(Voucher $voucher): void
    {
        Validator::make($this->validated(), $this->budgetVoucherRules($voucher), $this->messages())->validate();
    }

    /**
     * @return array
     */
    public function messages(): array
    {
        return [
            'amount.max' => trans('validation.voucher.not_enough_funds'),
        ];
    }

    /**
     * @return string|int|float|null
     */
    public function extraAmount(): string|int|float|null
    {
        return $this->validated(static::EXTRA_AMOUNT_FIELD);
    }

    /**
     * @return string[]
     */
    private function commonRules(): array
    {
        return [
            'note' => 'nullable|string|between:2,255',
        ];
    }

    /**
     * @param Voucher $voucher
     * @return \string[][]
     */
    private function budgetVoucherRules(Voucher $voucher): array
    {
        return [
            'product_id' => [
                $this->has('amount') ? 'nullable' : 'required',
                'in:' . implode(',', $this->getValidProducts($voucher)),
            ],
            'amount' => [
                $this->has('product_id') ? 'nullable' : 'required',
                'numeric',
                'min:.02',
                'max:' . number_format($voucher->amount_available, 2, '.', ''),
            ],
            static::EXTRA_AMOUNT_FIELD => [
                'nullable',
                'numeric',
                'min:.02',
                'max:' . number_format(
                    config('forus.transactions.max_amount_extra_cash'),
                    2,
                    '.',
                    ''
                ),
            ],
            'organization_id' => [
                $this->has('amount') ? 'required' : 'nullable',
                'exists:organizations,id',
                'in:' . $this->getValidOrganizations($voucher)->pluck('id')->implode(','),
            ],
        ];
    }

    /**
     * @param Voucher $voucher
     * @return array
     */
    private function getValidProducts(Voucher $voucher): array
    {
        return $this->filled('product_id') && $this->has('organization_id') ? ProductQuery::whereAvailableForVoucher(
            Product::whereKey($this->input('product_id')),
            $voucher,
            Organization::whereId($this->input('organization_id'))->select('id'),
            false
        )->pluck('products.id')->toArray() : [];
    }

    /**
     * @param Voucher $voucher
     * @return Builder
     */
    private function getValidOrganizations(Voucher $voucher): Builder
    {
        if (!$this->has('product_id') && !$this->has('amount')) {
            return Organization::where('id', '<', -999);
        }

        return Organization::query()->where(function (Builder $builder) use ($voucher) {
            $builder->where(function (Builder $builder) use ($voucher) {
                if ($this->has('product_id')) {
                    $builder->whereHas('products', function (Builder $builder) use ($voucher) {
                        ProductQuery::whereAvailableForVoucher($builder, $voucher, null, false);
                    });
                }

                if ($this->has('amount')) {
                    OrganizationQuery::whereHasPermissionToScanVoucher(
                        $builder,
                        $this->auth_address(),
                        $voucher
                    );
                }
            });
        });
    }
}
