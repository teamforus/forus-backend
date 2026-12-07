<?php

namespace App\Mail\Forus;

use App\Mail\ImplementationMail;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Mail\Mailable;
use League\CommonMark\Exception\CommonMarkException;

class TransactionVerifyMail extends ImplementationMail implements ShouldQueueAfterCommit
{
    public $subject = 'A new transaction to verify';

    /**
     * @throws CommonMarkException
     * @return Mailable
     */
    public function build(): Mailable
    {
        return $this->buildSystemMail('forus_transaction_verify');
    }
}
