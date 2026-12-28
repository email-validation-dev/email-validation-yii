<?php

declare(strict_types=1);

/*
 * The settings of email-validation/yii in a Yii 3 app (yiisoft/config merges this with your own config/params.php).
 * A null value takes its EV_* environment variable, then the default (EmailValidation\Yii\Settings::DEFAULTS). Keep the
 * key in the environment (EV_API_KEY), never in a committed file.
 */
return [
    'email-validation/yii' => [
        'apiKey' => null,
        'baseUrl' => null,
        'failOn' => null,
        'blockDisposable' => null,
        'failOpen' => null,
        'timeout' => null,
        'clientTimeout' => null,
        'cache' => null,
        'cacheTtl' => null,
        'logLevel' => null,
    ],
];
