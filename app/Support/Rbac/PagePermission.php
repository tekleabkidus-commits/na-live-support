<?php

declare(strict_types=1);

namespace App\Support\Rbac;

use Illuminate\Routing\Router;
use RuntimeException;

/**
 * The permission that guards a page, read from its ROUTE and never repeated: a link to a page and the
 * door behind it cannot disagree.
 */
final class PagePermission
{
    public function __construct(private readonly Router $router) {}

    public function of(string $routeName): string
    {
        foreach ($this->router->getRoutes()->getByName($routeName)?->gatherMiddleware() ?? [] as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'permission:')) {
                return substr($middleware, strlen('permission:'));
            }
        }

        throw new RuntimeException("Page {$routeName} is not a route with a permission");
    }
}
