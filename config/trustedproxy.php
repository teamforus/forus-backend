<?php

use Illuminate\Support\Env;

return [
    'proxies' => Env::get('TRUSTED_PROXIES') ?: [],
];
