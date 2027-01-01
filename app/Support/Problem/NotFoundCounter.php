<?php

declare(strict_types=1);

namespace App\Support\Problem;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * C-10's security metric: one log line for each 404 on an address that carries an id.
 *
 * ResolveTenant calls it when the answer is ready and the company is still bound, so the line has the company and the
 * trace id of the answer (C-14), and no route can forget it. The label is the name of the route, never the id. It looks
 * nothing up, and a failure in here leaves the answer as it is.
 */
final class NotFoundCounter
{
    /** Routes whose value in the address is not an id. @var array<string, string> name => reason */
    public const LEFT_OUT = [
        'foundation.settings.show' => 'the value is the name of a setting',
        'foundation.settings.update' => 'the value is the name of a setting',
        'foundation.settings.reset' => 'the value is the name of a setting',
        'widget.shim' => 'a public script file; its 404 is empty on purpose',
        'widget.panel' => 'a public page file; its 404 is empty on purpose',
        'reports.api.show' => 'the value is the key of a number in the dictionary (tickets.frt.median), the same for every company',
        'reports.tv.wall' => 'the value is the signed key of a wall screen, read before a company is known; the door has its own metric',
        'reports.tv.numbers' => 'the value is the signed key of a wall screen, read before a company is known; the door has its own metric',
        'foundation.webhook.telegram' => 'the caller is a machine with a secret (Doc 02 has its own metric)',
        'foundation.webhook.sms_dlr' => 'the caller is a machine with a secret (Doc 02 has its own metric)',
        'foundation.webhook.sms_dlr_signed' => 'the caller is a machine with a secret (Doc 02 has its own metric)',
        'foundation.webhook.sms_mo' => 'the caller is a machine with a secret (Doc 02 has its own metric)',
    ];

    /** The doors of these write the line themselves. @var list<class-string> */
    private const COUNT_THEMSELVES = [
        \App\Http\Controllers\Ai\CopilotController::class,
        \App\Http\Controllers\Inbox\BulkJobsController::class,
        \App\Http\Controllers\Inbox\ComposerController::class,
        \App\Http\Controllers\Inbox\ListController::class,
        \App\Http\Controllers\Inbox\MediaController::class,
        \App\Http\Controllers\Inbox\MergeController::class,
        \App\Http\Controllers\Inbox\ThreadController::class,
        \App\Http\Controllers\Inbox\TicketActionsController::class,
        \App\Http\Controllers\Inbox\TicketOperationsController::class,
        \App\Http\Controllers\Inbox\WorkspaceController::class,
        \App\Http\Controllers\Routing\SupervisorOpsController::class,
    ];

    public static function count(Request $request, Response $response): void
    {
        try {
            $route = $request->route();
            if ($response->getStatusCode() !== 404
                || ! $route instanceof Route
                || $route->parameterNames() === []
                || isset(self::LEFT_OUT[(string) $route->getName()])
                || in_array($route->getControllerClass(), self::COUNT_THEMSELVES, true)) {
                return;
            }

            Log::info('404-pattern served', [
                'metric' => 'security.cross_tenant_probe',
                'route' => $route->getName() ?? $route->uri(),
            ]);
        } catch (Throwable) {
            // The answer is more important than the line about it.
        }
    }
}
