<?php

namespace Tests\Feature;

use Livewire\Mechanisms\HandleRequests\EndpointResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

final class LivewireAssetTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function requests(): iterable
    {
        foreach (['GET', 'HEAD'] as $method) {
            yield "$method standard" => [$method, false];
            yield "$method CSP" => [$method, true];
        }
    }

    #[DataProvider('requests')]
    public function test_production_serves_scripts_and_denies_maps(string $method, bool $csp): void
    {
        $script = EndpointResolver::scriptPath(minified: ! config('app.debug'));
        $this->app->detectEnvironment(fn () => 'production');
        config(['app.debug' => false, 'livewire.csp_safe' => $csp]);

        $response = $this->call($method, $script)->assertOk()->baseResponse;
        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertSame($csp ? 'livewire.csp.min.js' : 'livewire.min.js', $response->getFile()->getFilename());

        $this->call($method, EndpointResolver::mapPath($csp).'?id=test')->assertNotFound();
    }

    public function test_local_debug_maps_remain_available(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        config(['app.debug' => true]);

        foreach ([false, true] as $csp) {
            $this->get(EndpointResolver::mapPath($csp))->assertOk();
        }
    }
}
