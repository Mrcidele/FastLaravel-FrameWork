<?php

declare(strict_types=1);

return [
    // HMAC-SHA256 exigido em X-Signature nas rotas financeiras de escrita (VerifyPayloadSignatureMiddleware).
    'api_signing_secret' => env('API_SIGNING_SECRET'),

    // Segredo exclusivo do provedor de pagamentos no webhook de depósito (POST /api/v1/webhooks/deposits).
    'deposit_webhook_secret' => env('DEPOSIT_WEBHOOK_SECRET'),

    'ledger' => [
        // Chaves do HMAC-SHA256 que encadeia os lançamentos, por versão: '{"1":"base64:...","2":"..."}'.
        // Cada valor aceita "base64:..." como o APP_KEY. Para rotacionar, adicione uma versão nova e
        // aponte LEDGER_HMAC_CURRENT_VERSION para ela; as antigas continuam verificando o histórico.
        'hmac_keys' => json_decode((string) env('LEDGER_HMAC_KEYS', '{}'), true) ?? [],
        'hmac_current_version' => (int) env('LEDGER_HMAC_CURRENT_VERSION', 1),

        // Usa a biblioteca Rust via FFI quando disponível; senão, fallback em PHP com resultado idêntico.
        'native' => (bool) env('LEDGER_ENGINE_NATIVE', true),
        'engine_path' => env('LEDGER_ENGINE_PATH') ?: base_path('rust/ledger_engine/target/release/libledger_engine.so'),
    ],

    'limits' => [
        // Fuso das janelas do TransactionPolicyGuardService: dia (00:00) e período noturno (20:00–06:00).
        'timezone' => env('LIMITS_TIMEZONE', 'America/Sao_Paulo'),
    ],

    'webhooks' => [
        // Destino dos eventos do outbox; sem URL ou segredo nada é enviado (as mensagens ficam pendentes).
        'target_url' => env('WEBHOOK_TARGET_URL'),
        // Assina "{timestamp}.{corpo}" com HMAC-SHA256 (X-Webhook-Signature / X-Webhook-Timestamp).
        'signing_secret' => env('WEBHOOK_SIGNING_SECRET'),
        'timeout' => (int) env('WEBHOOK_TIMEOUT', 10),
    ],
];
