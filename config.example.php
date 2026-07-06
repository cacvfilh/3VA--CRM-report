<?php
declare(strict_types=1);

return [
    'api_base_url' => 'https://api.wts.chat',
    'request_timeout' => 30,
    'api_max_retries' => 3,
    'api_retry_delay_ms' => 500,

    'companies' => [
        'UUID_DA_EMPRESA' => [
            'name' => 'Nome do cliente',
            'api_token' => 'Bearer-token-da-integracao-3VA',
            'authorized_user_ids' => [
                'UUID_DO_USUARIO_AUTORIZADO',
            ],
        ],
    ],
];
