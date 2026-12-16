<?php

namespace App\Services\MeAppApiService\Http\Controllers\Provider;

use App\Http\Controllers\Controller;
use App\Models\Enums\VoucherTransactionPaymentMethod;
use App\Services\MeAppApiService\Http\Resources\Provider\PaymentMethodResource;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PaymentMethodsController extends Controller
{
    /**
     * List payment methods for amounts collected by the provider.
     *
     * @return AnonymousResourceCollection
     */
    public function index(): AnonymousResourceCollection
    {
        return PaymentMethodResource::collection(VoucherTransactionPaymentMethod::cases());
    }
}
