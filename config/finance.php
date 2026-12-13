<?php

declare(strict_types=1);

return [
    'ledger' => [
        // Chave do HMAC-SHA256 que encadeia os lançamentos. Aceita "base64:..." como o APP_KEY.
        // Trocar a chave invalida a verificação dos lançamentos já assinados.
        'hmac_key' => env('LEDGER_HMAC_KEY'),

        // Usa a biblioteca Rust via FFI quando disponível; senão, fallback em PHP com resultado idêntico.
        'native' => (bool) env('LEDGER_ENGINE_NATIVE', true),
        'engine_path' => env('LEDGER_ENGINE_PATH') ?: base_path('rust/ledger_engine/target/release/libledger_engine.so'),
    ],
];
