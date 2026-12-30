<?php

declare(strict_types=1);

use App\Support\Tenancy\TenantContext;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;

/*
|--------------------------------------------------------------------------
| N-01 / T-05 — a service that lives as long as the process holds nothing of one job
|--------------------------------------------------------------------------
|
| The company of a request or a job lives in a SCOPED service (TenantContext): the framework makes a
| new one for each. A singleton is made once, and what it was given then it keeps. So a singleton that
| holds a scoped service, itself or through anything it holds, works for the first job only.
| The cure is `scoped()` for that service too, or asking the container at the moment of use.
|
*/

/** @return list<string> the services the container makes new for each request or job */
function scopedServices(Application $app): array
{
    /** @var list<string> $scoped */
    $scoped = (new ReflectionProperty(Container::class, 'scopedInstances'))->getValue($app);

    return array_values(array_unique($scoped));
}

/**
 * The way from this object to an object of one of these classes, or null.
 * The container itself is no way: who has it can ask at the moment of use.
 *
 * @param  list<string>  $classes
 */
function wayToOneOf(mixed $value, array $classes, string $way, SplObjectStorage $seen): ?string
{
    if (is_array($value)) {
        foreach ($value as $key => $item) {
            $found = is_object($item) || is_array($item) ? wayToOneOf($item, $classes, $way."[{$key}]", $seen) : null;
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }
    if (! is_object($value) || $value instanceof Container || $seen->offsetExists($value)) {
        return null;
    }
    $seen->offsetSet($value);
    foreach ($classes as $class) {
        if ($value instanceof $class) {
            return $way.' is '.$class;
        }
    }
    if ($value instanceof Closure) {
        $function = new ReflectionFunction($value);

        return wayToOneOf($function->getClosureUsedVariables(), $classes, $way.' use ', $seen)
            ?? wayToOneOf($function->getClosureThis(), $classes, $way.' $this', $seen);
    }
    for ($class = new ReflectionObject($value); $class !== false; $class = $class->getParentClass()) {
        foreach ($class->getProperties() as $property) {
            if ($property->isStatic() || ! $property->isInitialized($value)) {
                continue;
            }
            $found = wayToOneOf($property->getValue($value), $classes, $way.'->'.$property->getName(), $seen);
            if ($found !== null) {
                return $found;
            }
        }
    }

    return null;
}

/** @return array<string, string> singleton of ours → the way to a scoped service it holds */
function sharedServicesThatHoldAScopedOne(Application $app): array
{
    $scoped = scopedServices($app);
    $instances = (new ReflectionProperty(Container::class, 'instances'))->getValue($app);
    $ours = static fn (string $name): bool => str_starts_with($name, 'App\\') && ! in_array($name, $scoped, true);
    $names = array_filter(array_unique([
        ...array_keys(array_filter($app->getBindings(), static fn (array $binding): bool => (bool) $binding['shared'])),
        ...array_keys($instances),
    ]), $ours);

    $found = [];
    foreach ($names as $name) {
        $way = wayToOneOf($app->make($name), $scoped, $name, new SplObjectStorage);
        if ($way !== null) {
            $found[$name] = $way;
        }
    }

    return $found;
}

it('no singleton of ours holds a service that is made new for each job', function (): void {
    expect(scopedServices(app()))->toContain(TenantContext::class)
        ->and(sharedServicesThatHoldAScopedOne(app()))->toBe([]);
});

it('the check sees it: directly, in a list, and in a closure', function (Closure $make): void {
    app()->singleton('App\\Fixture\\HoldsTheContext', $make);

    expect(sharedServicesThatHoldAScopedOne(app()))->toHaveKey('App\\Fixture\\HoldsTheContext');
})->with([
    'directly' => fn (): object => new class(app(TenantContext::class))
    {
        public function __construct(private readonly TenantContext $context) {}
    },
    'in a list, two steps away' => fn (): object => (object) ['list' => ['x' => (object) ['y' => app(TenantContext::class)]]],
    'in a closure' => function (): object {
        $context = app(TenantContext::class);

        return (object) ['ask' => static fn (): ?string => $context->tenantIdOrNull()];
    },
]);

it('no class of ours is made a singleton by an attribute, where the check above would not see it', function (): void {
    $marked = [];
    /** @var SplFileInfo $file */
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php' && preg_match('/^#\[.*\bSingleton\b/m', (string) file_get_contents($file->getPathname())) === 1) {
            $marked[] = $file->getPathname();
        }
    }
    expect(class_exists(Singleton::class))->toBeTrue()->and($marked)->toBe([]);
});
