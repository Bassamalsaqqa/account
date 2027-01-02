<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Company;
use App\Models\User;
use App\Support\Assistant\WorkspaceContext;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Str;
use PHPUnit\Framework\TestCase;

final class AssistantWorkspaceContextTest extends TestCase
{
    public function test_context_is_an_opaque_session_reference_bound_to_the_current_actor_and_company(): void
    {
        $original = Container::getInstance();
        try {
            $container = new Container;
            Container::setInstance($container);
            $company = new Company(['public_id' => (string) Str::ulid()]);
            $user = new User(['public_id' => (string) Str::ulid()]);
            $tenant = $this->createStub(CompanyContext::class);
            $tenant->method('company')->willReturn($company);
            $tenant->method('hasCompany')->willReturn(true);
            $container->instance(CompanyContext::class, $tenant);
            $id = (string) Str::ulid();
            $request = Request::create('/customers/'.$id);
            $route = (new Route('GET', 'customers/{publicId}', static fn () => null))->name('customers.show')->bind($request);
            $request->setRouteResolver(static fn () => $route);
            $request->setUserResolver(static fn () => $user);
            $request->setLaravelSession(new Store('test', new ArraySessionHandler(30)));

            $context = WorkspaceContext::capture($request);
            self::assertSame('customer', $context['type']);
            self::assertTrue(Str::isUuid($context['ref'], 4));
            self::assertNotContains($id, $context);
            self::assertSame(['type' => 'customer', 'public_id' => $id], WorkspaceContext::find($request, $context['ref']));
            self::assertNull(WorkspaceContext::find($request, (string) Str::uuid()));

            $previous = $user->public_id;
            $user->public_id = (string) Str::ulid();
            self::assertNull(WorkspaceContext::find($request, $context['ref']));
            $user->public_id = $previous;
            $previous = $company->public_id;
            $company->public_id = (string) Str::ulid();
            self::assertNull(WorkspaceContext::find($request, $context['ref']));
            $company->public_id = $previous;
            $request->session()->migrate();
            self::assertNull(WorkspaceContext::find($request, $context['ref']));
        } finally {
            Container::setInstance($original);
        }
    }
}
