<?php

declare(strict_types=1);

/**
 * Upstream de caos para o circuit breaker (router do `php -S`, processo único).
 *
 *   POST /__chaos/mode  corpo "up" | "down" | "slow"  muda o modo
 *   GET  /__chaos/mode                                devolve {"mode","hits"}
 *   qualquer outra rota: up → 200, down → 500, slow → 200 após CHAOS_SLOW_MS (padrão 1500)
 *
 * "hits" conta só as requisições que chegaram aqui: com o circuito aberto o gateway não deve incrementá-lo.
 * O estado fica em CHAOS_STATE_DIR (arquivos "mode" e "hits").
 */
$stateDir = getenv('CHAOS_STATE_DIR') ?: sys_get_temp_dir();
$modeFile = $stateDir.'/mode';
$hitsFile = $stateDir.'/hits';

$mode = is_file($modeFile) ? trim((string) file_get_contents($modeFile)) : 'up';
$hits = is_file($hitsFile) ? (int) file_get_contents($hitsFile) : 0;
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

header('Content-Type: application/json');

if ($path === '/__chaos/mode') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $requested = trim((string) file_get_contents('php://input'));
        if (! in_array($requested, ['up', 'down', 'slow'], true)) {
            http_response_code(422);
            echo json_encode(['message' => 'Modo deve ser up, down ou slow.']);

            return true;
        }
        file_put_contents($modeFile, $requested);
        file_put_contents($hitsFile, '0');
        $mode = $requested;
        $hits = 0;
    }
    echo json_encode(['mode' => $mode, 'hits' => $hits]);

    return true;
}

file_put_contents($hitsFile, (string) ($hits + 1));

if ($mode === 'down') {
    http_response_code(500);
    echo json_encode(['message' => 'Upstream indisponível (caos).']);

    return true;
}

if ($mode === 'slow') {
    usleep(max(0, (int) (getenv('CHAOS_SLOW_MS') ?: 1500)) * 1000);
}

echo json_encode(['ok' => true]);

return true;
