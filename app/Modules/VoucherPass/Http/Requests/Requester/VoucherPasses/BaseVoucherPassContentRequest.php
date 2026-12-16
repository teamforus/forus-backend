<?php

namespace App\Modules\VoucherPass\Http\Requests\Requester\VoucherPasses;

use App\Http\Requests\BaseFormRequest;
use App\Modules\VoucherPass\Models\VoucherPass;

abstract class BaseVoucherPassContentRequest extends BaseFormRequest
{
    /**
     * @return VoucherPass
     */
    public function getVoucherPass(): VoucherPass
    {
        /** @var VoucherPass $pass */
        $pass = $this->route('voucherPass');

        return $pass;
    }
}
