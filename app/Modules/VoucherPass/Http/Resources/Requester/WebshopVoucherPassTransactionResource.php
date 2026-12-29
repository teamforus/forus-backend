<?php

namespace App\Modules\VoucherPass\Http\Resources\Requester;

use Illuminate\Http\Request;

class WebshopVoucherPassTransactionResource extends VoucherPassTransactionResource
{
    public function toArray(Request $request): array
    {
        $transaction = $this->resource;
        $data = parent::toArray($request);

        $data['fund']['allow_voucher_payout_note'] = $transaction->voucher->fund->fund_config->allow_voucher_payout_note;
        $data['initiator'] = $transaction->initiator;
        $data['is_reimbursement'] = $transaction->reimbursement_id !== null;
        $data['reimbursement'] = null;

        return $data;
    }
}
