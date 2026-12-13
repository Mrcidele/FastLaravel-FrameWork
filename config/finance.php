<?php

declare(strict_types=1);

return [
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
];
