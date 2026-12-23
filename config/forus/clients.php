<?php

use App\Models\Implementation;

$requesterMobile = [
    Implementation::ME_APP_REQUESTER_ANDROID,
    Implementation::ME_APP_REQUESTER_IOS,
];

$providerMobile = [
    Implementation::ME_APP_PROVIDER_ANDROID,
    Implementation::ME_APP_PROVIDER_IOS,
];

return [
    'mobile' => array_merge([
        Implementation::ME_APP_ANDROID,
        Implementation::ME_APP_IOS,
        ...$requesterMobile,
        ...$providerMobile,
    ], env('DISABLE_FALLBACK_TRANSACTIONS', false) ? [] : [
        Implementation::ME_APP_DEPRECATED,
    ]),
    'requester_mobile' => $requesterMobile,
    'provider_mobile' => $providerMobile,
    'dashboards' => [
        Implementation::FRONTEND_SPONSOR_DASHBOARD,
        Implementation::FRONTEND_PROVIDER_DASHBOARD,
        Implementation::FRONTEND_VALIDATOR_DASHBOARD,
    ],
    'webshop' => [
        Implementation::FRONTEND_WEBSHOP,
    ],
    'websites' => [
        Implementation::FRONTEND_WEBSITE,
    ],
    'auth' => [
        Implementation::FRONTEND_PIN_CODE,
    ],
    'default' => null,
];
