<?php

namespace App\Mail\Auth;

use App\Mail\ImplementationMail;
use Carbon\Carbon;
use Illuminate\Mail\Mailable;
use League\CommonMark\Exception\CommonMarkException;

class ProviderMobileLoginMail extends ImplementationMail
{
    /**
     * @throws CommonMarkException
     * @return Mailable
     */
    public function build(): Mailable
    {
        $this->subject = __('mails.provider_mobile_login.subject');

        return $this->buildSystemMail('provider_mobile_login');
    }

    /**
     * @param array $data
     * @return array
     */
    protected function getMailExtraData(array $data): array
    {
        return [
            'time' => Carbon::now()->addHour()->translatedFormat('j F H:i'),
            'auth_button' => $this->makeButton($data['auth_link'], 'Inloggen'),
            'app_icon' => $this->headerIconImage(asset('/assets/img/email/provider-app-icon.png'), 96),
        ];
    }
}
