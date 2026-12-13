<?php

declare(strict_types=1);

namespace App\Console\Commands\Dev;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;

final class MakeDomainFeatureCommand extends Command
{
    /** @var string */
    protected $signature = 'make:domain-feature
        {name : Domínio/Ação em StudlyCase, ex.: Order/CreateOrder}
        {--force : Sobrescreve arquivos existentes}
        {--base-path= : Raiz onde gerar (padrão: raiz do projeto)}';

    /** @var string */
    protected $description = 'Gera FormRequest, DTO, Service, Resource e teste de uma feature seguindo as regras do CLAUDE.md';

    /** Stub → caminho relativo; {{ domain }} e {{ action }} são substituídos. */
    private const array FILES = [
        'request' => 'app/Http/Requests/{{ domain }}/{{ action }}Request.php',
        'dto' => 'app/DTOs/{{ domain }}/{{ action }}DTO.php',
        'service' => 'app/Services/{{ domain }}/{{ action }}Service.php',
        'resource' => 'app/Http/Resources/{{ domain }}/{{ domain }}Resource.php',
        'test' => 'tests/Feature/{{ domain }}/{{ action }}Test.php',
    ];

    public function handle(Filesystem $files): int
    {
        $name = $this->argument('name');
        if (preg_match('#^([A-Z][A-Za-z0-9]*)/([A-Z][A-Za-z0-9]*)$#', $name, $m) !== 1) {
            $this->components->error('Use Domínio/Ação em StudlyCase, ex.: Order/CreateOrder.');

            return self::INVALID;
        }

        $replacements = ['{{ domain }}' => $m[1], '{{ action }}' => $m[2]];
        $basePathOption = $this->option('base-path');
        $basePath = is_string($basePathOption) && $basePathOption !== '' ? rtrim($basePathOption, '/') : $this->laravel->basePath();
        $force = (bool) $this->option('force');

        foreach (self::FILES as $stub => $relative) {
            $relative = strtr($relative, $replacements);
            $target = "{$basePath}/{$relative}";

            if ($files->exists($target) && ! $force) {
                $this->components->twoColumnDetail($relative, '<fg=yellow>já existe (mantido)</>');

                continue;
            }

            $files->ensureDirectoryExists(dirname($target));
            $files->put($target, strtr($files->get($this->laravel->basePath("stubs/domain-feature/{$stub}.stub")), $replacements));
            $this->components->twoColumnDetail($relative, '<fg=green>criado</>');
        }

        $this->newLine();
        $this->components->info('Próximos passos: campos reais em rules()/DTO, repositório pela interface, Policy, rota e Controller.');

        return self::SUCCESS;
    }
}
