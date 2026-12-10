<?php

namespace App\Notifications\Identities\Voucher;

use App\Mail\Vouchers\PaymentSuccessBudgetMail;
use App\Models\Identity;
use App\Models\Voucher;
use App\Models\VoucherTransaction;
use Illuminate\Support\Arr;

/**
 * New budget voucher transaction created.
 */
class IdentityVoucherBudgetTransactionNotification extends BaseIdentityVoucherNotification
{
    protected static ?string $key = 'notifications_identities.voucher_budget_transaction';
    protected static ?string $pushKey = 'voucher.transaction';

    /**
     * @param Identity $identity
     * @return void
     */
    public function toMail(Identity $identity): void
    {
        /** @var Voucher $voucher */
        $voucher = $this->eventLog->loggable;
        $target = Arr::get($this->eventLog->data, 'voucher_transaction_target');

        if ($target !== VoucherTransaction::TARGET_PROVIDER) {
            return;
        }

        $mailable = new PaymentSuccessBudgetMail([
            ...static::getTemplateData($this->eventLog->data),
            'webshop_link' => $voucher->fund->urlWebshop(),
        ], $voucher->fund->fund_config->implementation->getEmailFrom());

        $this->sendMailNotification($identity->email, $mailable, $this->eventLog);
    }

    /**
     * @param array $eventData
     * @return array
     */
    public static function getTemplateData(array $eventData): array
    {
        $voucherAmount = $eventData['voucher_transaction_amount_voucher'] ?? null;

        if ($voucherAmount !== null) {
            $eventData['voucher_transaction_amount'] = currency_format($voucherAmount);
            $eventData['voucher_transaction_amount_locale'] = currency_format_locale($voucherAmount);
        }

        return $eventData;
    }
}
