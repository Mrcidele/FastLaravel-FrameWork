<?php

declare(strict_types=1);

namespace App\Console\Commands\Finance;

use App\Services\Finance\OutboxWebhookService;
use Illuminate\Console\Command;

final class ProcessOutboxCommand extends Command
{
    /** @var string */
    protected $signature = 'finance:process-outbox {--limit=100 : Máximo de mensagens despachadas por execução}';

    /** @var string */
    protected $description = 'Enfileira a entrega dos webhooks pendentes do outbox';

    public function handle(OutboxWebhookService $service): int
    {
        if (! $service->isConfigured()) {
            $this->components->warn('WEBHOOK_TARGET_URL/WEBHOOK_SIGNING_SECRET não configurados; nada despachado.');

            return self::SUCCESS;
        }

        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($limit === false) {
            $this->components->error('--limit deve ser um inteiro positivo.');

            return self::INVALID;
        }

        $this->components->info('Webhooks despachados: '.$service->dispatchDue($limit));

        return self::SUCCESS;
    }
}
