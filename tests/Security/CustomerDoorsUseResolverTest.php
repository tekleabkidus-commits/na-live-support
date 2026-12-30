<?php

declare(strict_types=1);

use App\Domain\Customers\Access\ScopedCustomer;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Doc 03 FR-03 / T-03, C-10, Doc 08 SEC-05 — every customer door reads its customer through ScopedCustomer
|--------------------------------------------------------------------------
| A SOURCE SWEEP. It fails when a new door takes a customer id and does not go through the one
| resolver, or when a controller reads a customer by id on its own.
*/

/** Calls that go through the resolver: the trait method, and the two helpers that call it first. */
const CUSTOMER_RESOLVER_CALLS = ['$this->customer(', '$this->snapshotOf(', '$this->moveSetFor('];

function customerDoorSource(string $class, string $method): string
{
    $reflection = new ReflectionMethod($class, $method);
    $lines = file((string) $reflection->getFileName());

    return implode('', array_slice($lines === false ? [] : $lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));
}

function customerDoorGoesThroughResolver(string $source): bool
{
    foreach (CUSTOMER_RESOLVER_CALLS as $call) {
        if (str_contains($source, $call)) {
            return true;
        }
    }

    return false;
}

it('every route that carries a {customerId} resolves it through the one resolver — a new door that does not is refused here', function () {
    $doors = [];
    foreach (Route::getRoutes() as $route) {
        if (! in_array('customerId', $route->parameterNames(), true)) {
            continue;
        }
        $action = $route->getActionName();
        expect(str_contains($action, '@'))->toBeTrue("a {customerId} route without a controller method: {$route->uri()}");
        [$class, $method] = explode('@', $action);
        $doors[$route->uri().' ['.implode('|', $route->methods()).']'] = customerDoorGoesThroughResolver(customerDoorSource($class, $method));
    }

    expect(count($doors))->toBeGreaterThanOrEqual(26, 'the sweep found fewer customer doors than exist — it is not looking at the routes');
    expect(array_keys(array_filter($doors, static fn (bool $ok): bool => ! $ok)))->toBe([], 'customer doors that do not use the resolver');
});

it('the two helper methods call the resolver themselves, and the positive control proves the check can fail', function () {
    expect(customerDoorSource(App\Http\Controllers\Customers\MergeController::class, 'snapshotOf'))->toContain('$this->customer($customerId)')
        ->and(customerDoorSource(App\Http\Controllers\Customers\IdentityController::class, 'moveSetFor'))->toContain('$this->customer($customerId)')
        ->and(customerDoorGoesThroughResolver('Customer::query()->findOrFail($customerId);'))->toBeFalse()
        ->and(customerDoorSource(App\Http\Controllers\Customers\Concerns\ResolvesCustomer::class, 'customer'))->toContain(ScopedCustomer::class === 'App\Domain\Customers\Access\ScopedCustomer' ? 'ScopedCustomer::class)->current(' : '');
});

it('no controller reads a customer by id on its own: Customer::find / findOrFail appear nowhere under app/Http/Controllers', function () {
    $offenders = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Http/Controllers'), FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $code = '';
        foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
            $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token;
        }
        if (preg_match('/Customer::(query\(\)->)?(find|findOrFail|findMany|whereKey)\(/', $code) === 1) {
            $offenders[] = str_replace(base_path().'/', '', $file->getPathname());
        }
    }

    expect($offenders)->toBe([]);
    expect(preg_match('/Customer::(query\(\)->)?(find|findOrFail|findMany|whereKey)\(/', 'Customer::query()->findOrFail($id)'))->toBe(1, 'positive control');
});
