<?php

declare(strict_types=1);

return [
    'plugins' => [
        'tags' => ['arazzo.plugins.*'],
        'operation_executor' => 'arazzo.plugins.operation-executor',
        'soap_operation_executor' => 'arazzo.plugins.soap-operation-executor',
        'rpc_operation_executor' => 'arazzo.plugins.rpc-operation-executor',
    ],

    /** @phpstan-ignore larastan.noEnvCallsOutsideOfConfig */
    'strict_schema_validation' => env('ARAZZO_STRICT_SCHEMA_VALIDATION', true),

    'idempotency' => [
        /** @phpstan-ignore larastan.noEnvCallsOutsideOfConfig */
        'enabled' => env('ARAZZO_IDEMPOTENCY_ENABLED', false),
        /** @phpstan-ignore larastan.noEnvCallsOutsideOfConfig */
        'header' => env('ARAZZO_IDEMPOTENCY_HEADER', 'Idempotency-Key'),
    ],

    'openai' => [
        /** @phpstan-ignore larastan.noEnvCallsOutsideOfConfig */
        'api_key' => env('OPENAI_API_KEY', ''),
        /** @phpstan-ignore larastan.noEnvCallsOutsideOfConfig */
        'model' => env('OPENAI_MODEL', 'gpt-4o'),
        /** @phpstan-ignore larastan.noEnvCallsOutsideOfConfig */
        'endpoint' => env('OPENAI_ENDPOINT', 'https://api.openai.com/v1/chat/completions'),
    ],

    'definitions_table' => 'arazzo_definitions',
    'executions_table' => 'arazzo_executions',
    'events_table' => 'arazzo_events',

    'pending_correlations_table' => 'arazzo_pending_correlations',

    /** @phpstan-ignore larastan.noEnvCallsOutsideOfConfig */
    'retry_ceiling' => env('ARAZZO_RETRY_CEILING', 10),

    /** @phpstan-ignore larastan.noEnvCallsOutsideOfConfig */
    'state_ttl' => env('ARAZZO_STATE_TTL', 86400),

    /** @phpstan-ignore larastan.noEnvCallsOutsideOfConfig */
    'webhook_prefix' => env('ARAZZO_WEBHOOK_PREFIX', 'api/arazzo'),
];
