<?php

declare(strict_types=1);

namespace Tests\Feature\Ops;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class OpenApiDocsTest extends TestCase
{
    use RefreshDatabase;

    public function test_spec_is_public_outside_production(): void
    {
        $response = $this->get(route('api.v1.docs.openapi'))->assertOk();

        $this->assertStringStartsWith('application/yaml', (string) $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('openapi: 3.1.0', (string) $response->getContent());
    }

    public function test_spec_requires_token_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->getJson(route('api.v1.docs.openapi'))->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());
        $this->get(route('api.v1.docs.openapi'))->assertOk();
    }

    /**
     * Cada rota da API (método + caminho) precisa estar documentada em docs/openapi.yaml.
     */
    public function test_spec_documents_every_api_route(): void
    {
        $documented = self::documentedOperations((string) file_get_contents(base_path('docs/openapi.yaml')));

        $routes = collect(RouteFacade::getRoutes()->getRoutes())
            ->filter(fn (Route $route): bool => str_starts_with($route->uri(), 'api/'))
            ->flatMap(fn (Route $route): array => array_map(
                fn (string $method): string => $method.' /'.$route->uri(),
                array_diff($route->methods(), ['HEAD']),
            ))
            ->sort()
            ->values()
            ->all();

        $this->assertNotEmpty($routes);
        $this->assertSame([], array_values(array_diff($routes, $documented)), 'Rotas sem documentação no OpenAPI.');
    }

    /**
     * @return list<string> ex.: "POST /api/v1/transfers"
     */
    private static function documentedOperations(string $yaml): array
    {
        $operations = [];
        $path = null;
        $inPaths = false;

        foreach (explode("\n", $yaml) as $line) {
            if (preg_match('/^(\S[^:]*):/', $line, $m) === 1) {
                $inPaths = $m[1] === 'paths';

                continue;
            }
            if (! $inPaths) {
                continue;
            }
            if (preg_match('#^  (/\S*):\s*$#', $line, $m) === 1) {
                $path = $m[1];
            } elseif ($path !== null && preg_match('/^    (get|post|put|patch|delete):\s*$/', $line, $m) === 1) {
                $operations[] = strtoupper($m[1]).' '.$path;
            }
        }

        return $operations;
    }
}
