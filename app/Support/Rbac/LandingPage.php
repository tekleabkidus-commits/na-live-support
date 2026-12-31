<?php

declare(strict_types=1);

namespace App\Support\Rbac;

use App\Models\User;
use Illuminate\Routing\Router;
use RuntimeException;

/**
 * Where a signed-in person starts: the inbox when they may open it, otherwise
 * the first page below that they may. Someone who may open none of them still
 * has their own Security page, which needs no permission.
 *
 * The permission is read from the ROUTE, never repeated here, so this answer
 * and the door behind it cannot disagree. LandingPageTest fails when a staff
 * page is guarded by a permission no page below covers.
 */
final class LandingPage
{
    /** Route names, in the order they are tried. */
    public const PAGES = [
        'inbox.workspace',
        'customers.directory.page',
        'reports.home',
        'reports.live',
        'reports.schedules',
        'reports.dashboards.new',
        'conversations.dead_letters.index',
        'org.screens.organization',
        'staff.screens.index',
        'rbac.screens.roles',
        'telegram.screens.bots',
        'telegram.screens.connections',
        'telegram.screens.window', // not the menu page: that one is a 404 until a bot is connected
        'workflow.hub',
        'workflow.sla',
        'workflow.forms',
        'workflow.fields',
        'workflow.macros',
        'widgets.screens.index',
        'sms.screens.templates',
        'sms.screens.gateways',
        'sms.screens.broadcasts',
        'sms.screens.optouts',
        'sms.screens.settings',
        'tags.screens.manager',
        'ai.backoffice.supervisor',
        'ai.backoffice.persona',
        'ai.backoffice.thresholds',
        'ai.backoffice.guardrails',
        'ai.backoffice.providers',
        'ai.backoffice.killswitches',
    ];

    public const FALLBACK = 'auth.security.page';

    public function __construct(
        private readonly CapabilityMapProvider $maps,
        private readonly Router $router,
    ) {}

    /** The route name of the page this person starts on. */
    public function for(User $user): string
    {
        foreach (self::PAGES as $name) {
            if ($this->maps->verdictFor($user, $this->permissionOf($name))->allowed) {
                return $name;
            }
        }

        return self::FALLBACK;
    }

    private function permissionOf(string $name): string
    {
        foreach ($this->router->getRoutes()->getByName($name)?->gatherMiddleware() ?? [] as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'permission:')) {
                return substr($middleware, strlen('permission:'));
            }
        }

        throw new RuntimeException("Landing page {$name} is not a route with a permission");
    }
}
