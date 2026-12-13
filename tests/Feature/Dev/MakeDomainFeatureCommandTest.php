<?php

declare(strict_types=1);

namespace Tests\Feature\Dev;

use Illuminate\Filesystem\Filesystem;
use Tests\TestCase;

final class MakeDomainFeatureCommandTest extends TestCase
{
    private const array EXPECTED = [
        'app/Http/Requests/Order/CreateOrderRequest.php',
        'app/DTOs/Order/CreateOrderDTO.php',
        'app/Services/Order/CreateOrderService.php',
        'app/Http/Resources/Order/OrderResource.php',
        'tests/Feature/Order/CreateOrderTest.php',
    ];

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/domain-feature-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->base);

        parent::tearDown();
    }

    private function read(string $relative): string
    {
        return (string) file_get_contents("{$this->base}/{$relative}");
    }

    public function test_generates_all_layers_following_the_project_rules(): void
    {
        $this->artisan('make:domain-feature', ['name' => 'Order/CreateOrder', '--base-path' => $this->base])->assertSuccessful();

        foreach (self::EXPECTED as $relative) {
            $code = $this->read($relative);
            $this->assertStringStartsWith("<?php\n\ndeclare(strict_types=1);\n", $code, $relative);
            $this->assertStringNotContainsString('{{', $code, $relative);

            exec('php -l '.escapeshellarg("{$this->base}/{$relative}").' 2>&1', $output, $exitCode);
            $this->assertSame(0, $exitCode, implode("\n", $output));
        }

        $this->assertStringContainsString('final readonly class CreateOrderDTO', $this->read(self::EXPECTED[1]));
        $this->assertStringContainsString('final readonly class CreateOrderService', $this->read(self::EXPECTED[2]));
        $this->assertStringContainsString('DB::transaction(', $this->read(self::EXPECTED[2]));
        $this->assertStringContainsString('final class OrderResource extends JsonResource', $this->read(self::EXPECTED[3]));
        $this->assertStringContainsString('namespace Tests\Feature\Order;', $this->read(self::EXPECTED[4]));

        $request = $this->read(self::EXPECTED[0]);
        foreach (['function authorize(): bool', 'function prepareForValidation(): void', "'max:255'", 'function toDto(): CreateOrderDTO'] as $snippet) {
            $this->assertStringContainsString($snippet, $request);
        }
        $this->assertStringContainsString('$request->validated()', $this->read(self::EXPECTED[1]));
    }

    public function test_existing_files_are_kept_unless_forced(): void
    {
        $this->artisan('make:domain-feature', ['name' => 'Order/CreateOrder', '--base-path' => $this->base])->assertSuccessful();
        file_put_contents("{$this->base}/".self::EXPECTED[3], 'customizado');

        // Segunda ação do mesmo domínio reaproveita o Resource existente.
        $this->artisan('make:domain-feature', ['name' => 'Order/CancelOrder', '--base-path' => $this->base])
            ->expectsOutputToContain('já existe')
            ->assertSuccessful();
        $this->assertSame('customizado', $this->read(self::EXPECTED[3]));
        $this->assertFileExists("{$this->base}/app/Services/Order/CancelOrderService.php");

        $this->artisan('make:domain-feature', ['name' => 'Order/CreateOrder', '--base-path' => $this->base, '--force' => true])->assertSuccessful();
        $this->assertStringContainsString('class OrderResource', $this->read(self::EXPECTED[3]));
    }

    public function test_rejects_names_outside_domain_action_studly_case(): void
    {
        foreach (['Order', 'order/createOrder', 'Order/Create-Order', '../Order/CreateOrder', 'Order/Sub/Create'] as $name) {
            $this->artisan('make:domain-feature', ['name' => $name, '--base-path' => $this->base])->assertExitCode(2);
        }

        $this->assertDirectoryDoesNotExist($this->base);
    }
}
