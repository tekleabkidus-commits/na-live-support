<?php

declare(strict_types=1);

use App\Http\Middleware\ResolveTenant;
use App\Models\User;
use App\Support\Problem\NotFoundCounter;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Doc 01 SEC-06 / C-04 / C-10: every address that carries an id is asked with an id that does not exist. It answers 404
 * in one form and writes the security metric once. A new route that answers something else has to be named here, with
 * the reason; a route in no list is asked too.
 */

/** Routes with a value in the address that are not our doors for an id. @return array<string, string> name => reason */
function notFoundLeftOut(): array
{
    return NotFoundCounter::LEFT_OUT + [
        'horizon.index' => 'a package page, behind its own gate',
        'storage.local' => 'a file address of the framework, signed',
        'storage.local.upload' => 'a file address of the framework, signed',
        'auth.widget.preflight' => 'the browser asks for the rules of any address',
    ];
}

/** They check the body first, so an empty body is refused (422, or back to the page) before any id is looked at. @return list<string> */
function notFoundBodyFirst(): array
{
    return [
        'auth.2fa.admin_reset', 'inbox.ai.copilot.sent', 'inbox.composer.draft', 'inbox.composer.note', 'inbox.composer.reply',
        'inbox.composer.transition', 'inbox.queue.broadcast', 'inbox.queue.pull_in', 'inbox.selections.execute',
        'inbox.status.force', 'inbox.ticket.assign', 'inbox.ticket.deescalate', 'inbox.ticket.escalate', 'inbox.ticket.priority',
        'inbox.ticket.reassign', 'inbox.ticket.reopen', 'inbox.ticket.spam', 'inbox.ticket.split', 'inbox.ticket.subject',
        'inbox.ticket.tags.add', 'inbox.ticket.tags.remove', 'inbox.ticket.transfer', 'inbox.ticket.unspam',
        'inbox.views.share', 'inbox.views.update', 'kb.ai.faq', 'kb.ai.simplify', 'kb.articles.move',
        'kb.articles.variants.store', 'kb.categories.destroy', 'kb.categories.reassign', 'kb.editor.autosave',
        'kb.feedback.note', 'kb.review.comment', 'kb.versions.diff', 'kb.workflow.request_changes', 'kb.workflow.visibility',
        'org.department.delete', 'org.queue.delete', 'org.screens.department.access', 'org.screens.department.reorder',
        'org.screens.queue.member.add', 'org.screens.queue.member.remove', 'org.screens.team.member.add',
        'org.screens.team.member.remove', 'sms.optouts.restore', 'widget.forms.steps', 'workflow.forms.publish',
    ];
}

/** They say "unknown" with 422 for every id they do not find, in the company or not. @return list<string> */
function notFoundSaidWith422(): array
{
    return [
        'org.screens.department.update', 'org.screens.queue.deactivate', 'org.screens.queue.update', 'workflow.destinations.update',
        'workflow.fields.deactivate', 'workflow.fields.update', 'workflow.forms.update',
        'workflow.hours.holiday.add', 'workflow.hours.holiday.remove', 'workflow.hours.update', 'workflow.keyword_sets.update',
        'workflow.macros.preview', 'workflow.macros.update', 'workflow.rules.activate', 'workflow.rules.deactivate',
        'workflow.rules.reorder', 'workflow.rules.update', 'workflow.sla.update',
    ];
}

/** They answer 200 with an empty list, a zero or the word "unknown". @return list<string> */
function notFoundAnsweredEmpty(): array
{
    return [
        'ai.backoffice.persona.preview_show', 'kb.articles.feedback', 'kb.articles.stats', 'kb.categories.impact',
        'kb.editor.lock.acquire', 'kb.editor.lock.heartbeat', 'kb.editor.lock.release', 'kb.editor.lock.takeover',
        'kb.resolve.citation', 'kb.resolve.slug', 'kb.review.comments', 'kb.versions.history', 'org.restructure.progress',
        'workflow.fields.reactivate', 'workflow.fields.where_used', 'workflow.forms.preview',
    ];
}

/** 404 with a code of their own in the same form, or a page. @return array<string, string> name => code */
function notFoundOwnCode(): array
{
    return [
        'auth.sessions.revoke' => 'validation_failed',
        'inbox.views.destroy' => 'view_not_found', 'inbox.views.unshare' => 'view_not_found', 'inbox.views.duplicate' => 'view_not_found',
        'inbox.deeplink.ticket' => 'page', 'inbox.deeplink.conversation' => 'page',
    ];
}

/** Lines of the security metric. @return Closure(): list<array<string, mixed>> the lines since the last call */
function notFoundLines(): Closure
{
    $lines = [];
    Event::listen(MessageLogged::class, static function (MessageLogged $log) use (&$lines): void {
        if (($log->context['metric'] ?? null) === 'security.cross_tenant_probe') {
            $lines[] = $log->context;
        }
    });

    return static function () use (&$lines): array {
        [$since, $lines] = [$lines, []];

        return $since;
    };
}

/** @return list<RoutingRoute> every route with a value in the address, but those that are left out */
function notFoundRoutes(bool $widget): array
{
    return array_values(array_filter(
        iterator_to_array(Route::getRoutes(), false),
        static fn (RoutingRoute $route): bool => $route->parameterNames() !== []
            && ! str_starts_with($route->uri(), 'horizon/api')
            && ! isset(notFoundLeftOut()[(string) $route->getName()])
            && str_starts_with($route->uri(), 'api/widget/') === $widget,
    ));
}

/** What a door did with an id that does not exist, or null when it is what its list says. @param list<array<string, mixed>> $lines */
function notFoundProblem(RoutingRoute $route, string $id, Illuminate\Testing\TestResponse $answer, array $lines): ?string
{
    $name = (string) $route->getName();
    $status = $answer->getStatusCode();
    $expected = match (true) {
        in_array($name, notFoundBodyFirst(), true) => [302, 422],
        in_array($name, notFoundSaidWith422(), true) => [422],
        in_array($name, notFoundAnsweredEmpty(), true) => [200],
        default => [404],
    };
    if (! in_array($status, $expected, true)) {
        return "{$name}: status {$status}";
    }
    if (count($lines) !== ($status === 404 ? 1 : 0)) {
        return "{$name}: ".count($lines).' line(s) of the metric';
    }
    if (str_contains((string) json_encode($lines), $id)) {
        return "{$name}: the id is in the log line";
    }
    if ($status !== 404 || (notFoundOwnCode()[$name] ?? '') === 'page') {
        return null;
    }
    $body = json_decode((string) $answer->getContent(), true);
    $keys = ['type', 'title', 'status', 'code', 'detail', 'errors', 'trace_id'];

    return is_array($body) && array_diff($keys, array_keys($body)) === [] && $body['code'] === (notFoundOwnCode()[$name] ?? 'resource_not_found')
        && ! str_contains((string) $answer->getContent(), 'App\\')
        ? null : "{$name}: not the C-04 form";
}

it('answers every staff address with an unknown id in one form, and counts it once', function (): void {
    config(['app.debug' => false]);
    [$tenant] = ticketFixture('open');
    activateTenant($tenant);
    $actor = ticketActor(array_column(require base_path('registries/permissions.php'), 'key'), 'Fixture Every Right');
    $lines = notFoundLines();

    $problems = [];
    $asked = [];
    foreach (notFoundRoutes(widget: false) as $route) {
        $id = (string) Str::uuid7();
        $method = array_values(array_diff($route->methods(), ['HEAD']))[0];
        $address = 'https://localhost/'.preg_replace('/\{\w+\??\}/', $id, $route->uri());
        $lines();
        // These look at the id only when there is something to change.
        $body = match (true) {
            in_array($route->getName(), ['kb.categories.update', 'workflow.fields.update'], true) => ['position' => 1],
            str_starts_with((string) $route->getName(), 'workflow.') => ['name' => 'Fixture'],
            default => [],
        };
        $answer = $this->actingAs($actor, 'staff')->json($method, $address, $body);
        $problems[] = notFoundProblem($route, $id, $answer, $lines());
        $asked[] = (string) $route->getName();
        bindTenant($tenant->identifier());
    }

    expect(array_values(array_filter($problems)))->toBe([])
        ->and(count($asked))->toBeGreaterThan(200)
        // The lists name only routes that exist.
        ->and(array_diff([...notFoundBodyFirst(), ...notFoundSaidWith422(), ...notFoundAnsweredEmpty(), ...array_keys(notFoundOwnCode())], [...$asked, 'widget.forms.steps']))->toBe([]);
});

it('does the same on the addresses of the website chat', function (): void {
    config(['app.debug' => false]);
    [$tenant, , $key] = widgetFixture();
    activateTenant($tenant);
    $session = widgetSession($key)->assertCreated();
    $cookie = visitorCookieFrom($session);
    $lines = notFoundLines();

    $problems = [];
    foreach ($routes = notFoundRoutes(widget: true) as $route) {
        $id = (string) Str::uuid7();
        resetWidgetClient();
        $lines();
        $answer = $this->withHeaders(['Authorization' => 'Bearer '.$key, 'Origin' => WIDGET_ORIGIN, 'X-Visitor-Token' => $session->json('token')])
            ->withUnencryptedCookie('nlw_visitor', $cookie)->withCredentials()
            ->json(array_values(array_diff($route->methods(), ['HEAD']))[0], 'https://localhost/'.preg_replace('/\{\w+\??\}/', $id, str_replace('{index}', '0', $route->uri())));
        $problems[] = notFoundProblem($route, $id, $answer, $lines());
    }

    expect(array_values(array_filter($problems)))->toBe([])
        ->and(count($routes))->toBe(5);
});

it('reaches every one of these addresses through the step that counts', function (): void {
    foreach ([...notFoundRoutes(widget: false), ...notFoundRoutes(widget: true)] as $route) {
        expect(collect(app('router')->gatherRouteMiddleware($route))->contains(
            static fn (mixed $step): bool => is_string($step) && str_starts_with($step, ResolveTenant::class),
        ))->toBeTrue((string) $route->getName());
    }
});

it('answers an id of another company with the same status, headers, body and number of queries', function (string $method, string $path, string $kind): void {
    config(['app.debug' => false]);
    $company = static function (): array {
        [$tenant, , $ticket] = ticketFixture('open');
        activateTenant($tenant);

        return ['tenant' => $tenant->identifier(), 'customer' => (string) $ticket->customer_id, 'user' => User::factory()->create()->identifier()];
    };
    $other = $company();
    $company();
    $actor = ticketActor(array_column(require base_path('registries/permissions.php'), 'key'), 'Fixture Every Right');
    $lines = notFoundLines();
    $queries = 0;
    DB::listen(static function () use (&$queries): void {
        $queries++;
    });

    $ask = function (string $id) use ($actor, $method, $path, $lines, &$queries): array {
        $lines();
        $queries = 0;
        $answer = $this->actingAs($actor, 'staff')->json($method, 'https://localhost'.str_replace('{id}', $id, $path));
        $headers = array_diff_key($answer->headers->all(), array_flip(['date', 'set-cookie']));
        $headers = json_decode((string) preg_replace("/'nonce-[^']+'/", 'nonce', (string) json_encode($headers, JSON_UNESCAPED_SLASHES)), true);
        $body = (array) json_decode((string) $answer->getContent(), true);
        $trace = $body['trace_id'];
        unset($body['trace_id']);

        return [$answer->getStatusCode(), $headers, $body, $queries, $lines(), $trace];
    };
    $ask((string) Str::uuid7()); // the first request also fills caches
    [$unknown, $foreign] = [$ask((string) Str::uuid7()), $ask($other[$kind])];

    expect(array_slice($foreign, 0, 5))->toEqual(array_slice($unknown, 0, 5))
        ->and($foreign[0])->toBe(404)
        ->and($foreign[2])->toBe(['type' => '/problems/resource_not_found', 'title' => $foreign[2]['title'], 'status' => 404, 'code' => 'resource_not_found', 'detail' => 'not found', 'errors' => []])
        ->and($foreign[4])->toHaveCount(1)
        ->and($foreign[5])->not->toBe($unknown[5]);
})->with([
    'customer panel' => ['GET', '/api/staff/customers/{id}/panel', 'customer'],
    'customer note' => ['POST', '/api/staff/customers/{id}/notes', 'customer'],
    'customer merge preview' => ['POST', '/api/staff/customers/{id}/merge-preview', 'customer'],
    'effective rights of a person' => ['GET', '/api/staff/admin/users/{id}/effective', 'user'],
    'unlock a person' => ['POST', '/api/staff/admin/users/{id}/unlock', 'user'],
]);

it('keeps the normal page for a person who opens an address in the browser, Inertia visits too', function (array $headers): void {
    config(['app.debug' => false]);
    [$tenant] = ticketFixture('open');
    activateTenant($tenant);
    $actor = ticketActor(['webchat.widgets.view'], 'Fixture Pages');
    $lines = notFoundLines();

    $answer = $this->actingAs($actor, 'staff')->get('https://localhost/admin/widgets/'.Str::uuid7().'/edit', $headers);

    $answer->assertNotFound();
    expect((string) $answer->headers->get('Content-Type'))->toStartWith('text/html')
        ->and($lines())->toHaveCount(1);
})->with([
    'a page' => [['Accept' => 'text/html']],
    'an Inertia visit' => [['Accept' => 'text/html, application/xhtml+xml', 'X-Requested-With' => 'XMLHttpRequest', 'X-Inertia' => 'true']],
]);

it('counts neither an address that does not exist nor an answer that found something', function (): void {
    config(['app.debug' => false]);
    [$tenant, , $ticket] = ticketFixture('open');
    activateTenant($tenant);
    $actor = ticketActor(['customers.view'], 'Fixture Reader');
    $lines = notFoundLines();

    $this->actingAs($actor, 'staff')->getJson('https://localhost/api/staff/no-such-address/'.Str::uuid7())
        ->assertNotFound()->assertJsonPath('code', 'resource_not_found');
    $this->actingAs($actor, 'staff')->getJson('https://localhost/api/staff/customers/'.$ticket->customer_id.'/panel')->assertOk();
    expect($lines())->toBe([]);
});

it('gives the same answer when the log cannot be written, and the line has the company and the trace id of the answer', function (): void {
    config(['app.debug' => false]);
    [$tenant] = ticketFixture('open');
    activateTenant($tenant);
    $actor = ticketActor(['customers.view'], 'Fixture Reader');
    $log = storage_path('logs/not-found-'.Str::random(8).'.log');
    config(['logging.default' => 'fixture_not_found', 'logging.channels.fixture_not_found' => ['path' => $log] + config('logging.channels.single')]);
    $ask = fn () => $this->actingAs($actor, 'staff')->getJson('https://localhost/api/staff/customers/'.Str::uuid7().'/panel');

    try {
        $written = $ask()->assertNotFound();
        $line = collect(explode("\n", (string) file_get_contents($log)))->first(static fn (string $l): bool => str_contains($l, 'security.cross_tenant_probe'));
        expect($line)->toContain($tenant->identifier())->toContain((string) $written->json('trace_id'));

        Event::listen(MessageLogged::class, static function (MessageLogged $entry): void {
            if (($entry->context['metric'] ?? null) === 'security.cross_tenant_probe') {
                throw new RuntimeException('fixture: the log cannot be written');
            }
        });
        $broken = $ask()->assertNotFound();
        expect(array_diff_key($broken->json(), ['trace_id' => true]))->toBe(array_diff_key($written->json(), ['trace_id' => true]));
    } finally {
        @unlink($log);
    }
});
