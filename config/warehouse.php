<?php

return [
    'allow_mysql_mock' => env('WAREHOUSE_ALLOW_MYSQL_MOCK', false),
    'allowed_target_cidrs' => array_values(array_filter(array_map(
        'trim', explode(',', env('WAREHOUSE_ALLOWED_TARGET_CIDRS', ''))
    ))),
    'connect_timeout' => 5,
    'query_timeout' => 10,
];
