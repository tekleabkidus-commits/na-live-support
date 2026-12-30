<?php

declare(strict_types=1);

use App\Jobs\Middleware\BindTenantContextToJob;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\RunsWithinTenant;
use App\Support\Tenancy\TenantContext;
use Symfony\Component\Finder\Finder;

/*
|--------------------------------------------------------------------------
| The bound company and the company of the database session are the same (N-01, Doc 01 T-05)
|--------------------------------------------------------------------------
|
| RlsSession writes the company again after a transaction has ended, and it takes the one the last
| write asked for. That is right only as long as every door changes both layers together.
*/

/** @return array{0: string, 1: string} the company of the context, and of the session */
function bothLayers(): array
{
    return [(string) app(TenantContext::class)->tenantIdOrNull(), (string) app(RlsSession::class)->current()];
}

/** A door that works for a while inside another company. */
function throughWithinTenant(string $tenantId, Closure $work): mixed
{
    $door = new class
    {
        use RunsWithinTenant;

        public function through(string $tenantId, Closure $work): mixed
        {
            return $this->withinTenant($tenantId, $work);
        }
    };

    return $door->through($tenantId, $work);
}

function throughTheJobDoor(string $tenantId, Closure $work): mixed
{
    $job = new class
    {
        public ?string $tenantId = null;

        public ?string $correlationId = null;
    };
    $job->tenantId = $tenantId;

    return (new BindTenantContextToJob)->handle($job, $work);
}

it('both layers name the same company inside every door and after it, also when the work fails', function (string $door, bool $boundBefore, bool $fails): void {
    $before = activateTenant(createTenant())->identifier();
    $inside = activateTenant(createTenant())->identifier();
    if ($boundBefore) {
        bindTenant($before);
    } else {
        app(TenantContext::class)->clear();
        app(RlsSession::class)->clear();
    }

    $seen = null;
    $work = static function () use (&$seen, $fails): void {
        $seen = bothLayers();
        if ($fails) {
            throw new RuntimeException('fixture: the work fails');
        }
    };
    try {
        $door === 'withinTenant' ? throughWithinTenant($inside, $work) : throughTheJobDoor($inside, $work);
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('fixture: the work fails');
    }

    expect($seen)->toBe([$inside, $inside])
        ->and(bothLayers())->toBe($boundBefore ? [$before, $before] : ['', '']);
})->with(['withinTenant', 'the job middleware'])
    ->with(['a company before' => true, 'nobody before' => false])
    ->with(['the work succeeds' => false, 'the work fails' => true]);

it('every place that writes the company of the session also binds it', function (): void {
    $only = [];
    $places = 0;
    foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
        $code = $file->getContents();
        if (preg_match('/(RlsSession::class\)|\brls)->set\(/', $code) !== 1) {
            continue;
        }
        $places++;
        // bind() and runFor() are the two ways to bind; the listener for a new connection writes what is bound.
        if (preg_match('/->(bind|runFor)\(/', $code) !== 1 && ! str_contains($code, '->set($context->tenantId()')) {
            $only[] = $file->getRelativePathname();
        }
    }

    expect($only)->toBe([])
        ->and($places)->toBeGreaterThan(15, 'the search finds the places no more');
});
