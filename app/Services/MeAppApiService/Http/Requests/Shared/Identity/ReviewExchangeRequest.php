<?php

namespace App\Services\MeAppApiService\Http\Requests\Shared\Identity;

use App\Http\Requests\BaseFormRequest;
use App\Modules\MobileReviewAccount\Services\MobileReviewAccountService;

class ReviewExchangeRequest extends BaseFormRequest
{
    /**
     * @return bool
     */
    public function authorize(): bool
    {
        abort_unless(MobileReviewAccountService::enabled(), 404);

        return true;
    }

    /**
     * @return array
     */
    public function validationData(): array
    {
        return $this->post();
    }

    /**
     * @return array
     */
    public function rules(): array
    {
        return [
            'email' => ['required', ...$this->emailRules()],
            'password' => ['required', 'string', 'max:60'],
        ];
    }
}
