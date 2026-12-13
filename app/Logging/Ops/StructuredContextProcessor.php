<?php

declare(strict_types=1);

namespace App\Logging\Ops;

use Illuminate\Auth\AuthManager;
use Illuminate\Contracts\Foundation\Application;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Throwable;

/**
 * Processor do canal `json_structured`: acrescenta em `extra` o canal de execução (`http`, `queue`,
 * `scheduler` ou `cli`) e o `user_id` autenticado. Só o identificador: nada de e-mail, nome ou token.
 * O `trace_id` já chega em `context` pelo `Log::shareContext()` do TraceContextMiddleware.
 *
 * Instanciado uma vez por processo (o LogManager guarda o canal); por isso o usuário é lido a cada
 * registro, nunca guardado. No Octane o AuthManager é o mesmo objeto entre requisições e tem os
 * guards esquecidos a cada uma, então o usuário de uma requisição não vaza para a seguinte.
 */
final readonly class StructuredContextProcessor implements ProcessorInterface
{
    public const string ENV = 'LOG_EXECUTION_CONTEXT';

    /** @var list<string> */
    public const array EXECUTIONS = ['http', 'queue', 'scheduler', 'cli'];

    private string $execution;

    /**
     * @param  list<string>|null  $argv  argumentos do processo (padrão: `$_SERVER['argv']`)
     * @param  string|null  $execution  força o canal (padrão: variável `LOG_EXECUTION_CONTEXT`, lida em
     *                                  tempo de execução para valer também com `config:cache`)
     */
    public function __construct(
        private Application $app,
        ?array $argv = null,
        ?string $execution = null,
    ) {
        $this->execution = self::detectExecution(
            $execution ?? (getenv(self::ENV) ?: null),
            $this->app->runningInConsole(),
            $argv ?? self::processArgv(),
        );
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        $extra = ['execution' => $this->execution];

        $userId = $this->authenticatedUserId();
        if ($userId !== null) {
            $extra['user_id'] = $userId;
        }

        return $record->with(extra: [...$record->extra, ...$extra]);
    }

    /**
     * @param  list<string>  $argv
     */
    public static function detectExecution(?string $forced, bool $runningInConsole, array $argv): string
    {
        if ($forced !== null && in_array($forced, self::EXECUTIONS, true)) {
            return $forced;
        }

        if (! $runningInConsole) {
            return 'http';
        }

        $command = $argv[1] ?? '';

        return match (true) {
            str_starts_with($command, 'queue:'), str_starts_with($command, 'horizon') => 'queue',
            str_starts_with($command, 'schedule:') => 'scheduler',
            str_starts_with($command, 'octane:'), $command === 'serve' => 'http',
            default => 'cli',
        };
    }

    /**
     * Só consulta um guard que já autenticou: nunca dispara a autenticação (consulta ao banco) a
     * partir de um log, nem cria guards fora de uma requisição.
     */
    private function authenticatedUserId(): int|string|null
    {
        if (! $this->app->resolved('auth')) {
            return null;
        }

        try {
            $auth = $this->app->make(AuthManager::class);
            if (! $auth->hasResolvedGuards()) {
                return null;
            }

            $guard = $auth->guard();
            if (! $guard->hasUser()) {
                return null;
            }

            $id = $guard->id();

            return is_int($id) || is_string($id) ? $id : null;
        } catch (Throwable) {
            return null; // o log nunca pode falhar por causa do contexto
        }
    }

    /**
     * @return list<string>
     */
    private static function processArgv(): array
    {
        $argv = $_SERVER['argv'] ?? [];

        return is_array($argv) ? array_values(array_filter($argv, is_string(...))) : [];
    }
}
