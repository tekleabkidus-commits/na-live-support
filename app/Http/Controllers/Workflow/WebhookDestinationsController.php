<?php

declare(strict_types=1);

namespace App\Http\Controllers\Workflow;

use App\Domain\Automation\Webhooks\WebhookDeliveries;
use App\Domain\Automation\Webhooks\WebhookDestinationReader;
use App\Domain\Automation\Webhooks\WebhookDestinationRefused;
use App\Domain\Automation\Webhooks\WebhookDestinations;
use App\Domain\Automation\Webhooks\WebhookSecrets;
use App\Domain\Automation\Webhooks\WebhookSigner;
use App\Http\Controllers\Controller;
use App\Http\Middleware\VerifyWebhookSecret;
use App\Models\User;
use App\Support\Database\OwnRow;
use App\Support\Http\CursorPagination;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use App\Support\Rbac\PageCapabilities;
use App\Support\Settings\SettingsRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Doc 12 SEC-02 / EC-13 — Backoffice → Workflow → Automation → Webhook destinations (frozen B9-S13 M05): the
 * admin-managed list of addresses that rules may call, their secrets, and what became of each delivery. Reading
 * takes automation.rules.view, every change settings.edit (ADR 0091). A secret is in the answer that makes it and
 * in no other.
 */
final class WebhookDestinationsController extends Controller
{
    public function index(Request $request, WebhookDestinationReader $reader, PageCapabilities $capabilities, SettingsRepository $settings): Response
    {
        $timezone = $settings->get('tenant.display_timezone');

        return Inertia::render('Workflow/Webhooks', [
            'copy' => __('workflow.ui'),
            'can' => $capabilities->for($this->user($request), 'Workflow/Webhooks'),
            'destinations' => $reader->all(),
            'limits' => ['attempts' => WebhookDeliveries::MAX_ATTEMPTS, 'overlap_hours' => WebhookSecrets::OVERLAP_HOURS, 'name' => WebhookDestinations::MAX_NAME, 'url' => WebhookDestinations::MAX_URL],
            'headers' => [
                'signature' => VerifyWebhookSecret::SIGNATURE_HEADER, 'previous' => WebhookSigner::PREVIOUS_SIGNATURE_HEADER,
                'timestamp' => VerifyWebhookSecret::TIMESTAMP_HEADER, 'nonce' => VerifyWebhookSecret::NONCE_HEADER,
            ],
            'timezone' => is_string($timezone) && $timezone !== '' ? $timezone : 'Africa/Addis_Ababa',
        ]);
    }

    public function deliveries(Request $request, string $destinationId, WebhookDestinationReader $reader): JsonResponse
    {
        OwnRow::orNotFound('automation_webhook_destinations', $destinationId);
        $state = $request->query('state');

        return new JsonResponse($reader->deliveries(
            $destinationId, CursorPagination::fromRequest($request), in_array($state, ['queued', 'delivered', 'abandoned'], true) ? $state : null,
        ));
    }

    public function create(Request $request, WebhookDestinations $destinations): JsonResponse
    {
        return $this->door(fn (): array => $destinations->create($request->string('name')->toString(), $request->string('url')->toString(), $this->user($request)->identifier()));
    }

    public function update(Request $request, string $destinationId, WebhookDestinations $destinations): JsonResponse
    {
        OwnRow::orNotFound('automation_webhook_destinations', $destinationId);

        return $this->door(function () use ($request, $destinationId, $destinations): array {
            $changes = ($request->has('name') ? ['name' => $request->string('name')->toString()] : []) + ($request->has('active') ? ['active' => $request->boolean('active')] : []);
            if (! $destinations->update($destinationId, $changes, $this->user($request)->identifier())) {
                $request->attributes->set('audit.noop', true); // A-37: it stands like that already
            }

            return [];
        });
    }

    public function rotateSecret(Request $request, string $destinationId, WebhookDestinations $destinations): JsonResponse
    {
        OwnRow::orNotFound('automation_webhook_destinations', $destinationId);

        return $this->door(fn (): array => ['secret' => $destinations->rotateSecret($destinationId, $this->user($request)->identifier())]);
    }

    public function test(Request $request, string $destinationId, WebhookDeliveries $deliveries): JsonResponse
    {
        OwnRow::orNotFound('automation_webhook_destinations', $destinationId);

        return $this->door(function () use ($request, $destinationId, $deliveries): array {
            $id = $deliveries->test($destinationId, $this->user($request)->identifier());
            if ($id === null) {
                throw new WebhookDestinationRefused('a test of this destination is still on its way', 'test_waiting', 'test');
            }

            return ['delivery_id' => $id];
        });
    }

    public function remove(Request $request, string $destinationId, WebhookDestinations $destinations): JsonResponse
    {
        OwnRow::orNotFound('automation_webhook_destinations', $destinationId);

        return $this->door(function () use ($request, $destinationId, $destinations): array {
            $destinations->remove($destinationId, $this->user($request)->identifier());

            return [];
        });
    }

    /** @param callable(): array<string, mixed> $work */
    private function door(callable $work): JsonResponse
    {
        try {
            // The answer can hold a secret: nothing on the way may keep it.
            return new JsonResponse(['ok' => true] + $work(), headers: ['Cache-Control' => 'no-store']);
        } catch (WebhookDestinationRefused $e) {
            return ProblemDetails::response(ErrorCode::ValidationFailed, 422, $e->getMessage(), errors: $e->errors());
        }
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
