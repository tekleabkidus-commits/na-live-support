<?php

declare(strict_types=1);

namespace App\Domain\Foundation\Tenancy;

use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Which staff and machine doors stay shut while a company is in emergency read-only mode
 * (Doc 01 FS-03): every one that is not a plain read, except the list below.
 *
 * A new door is shut by default. ReadOnlySweepTest walks the route list and fails when a name
 * here no longer exists. Doors outside the staff surface are not asked at all: what customers
 * write and what the channels deliver is stored as always, and so is signing in and out.
 */
final class ReadOnlyDoors
{
    public const HEADER = 'X-Read-Only';

    /** @var array<string, string> route name => why it stays open */
    public const STAY_OPEN = [
        // Signing in is not finished without them: an expired password and a required second step
        // each lead here first (Doc 02 FR-09, FR-15).
        'auth.password.change' => 'part of signing in: an expired password lets nobody further',
        'auth.2fa.begin' => 'part of signing in: a role can require the second step',
        'auth.2fa.confirm' => 'part of signing in: a role can require the second step',
        // Signing out, also on a device that is not here.
        'auth.sessions.revoke' => 'signing out, on one other device',
        'auth.sessions.revoke_others' => 'signing out, on every other device',
        // "I am still here", kept in memory only. Without it everybody looks gone after a while and
        // the rescue rule (Doc 11 FR-16) hands their tickets to others: a change nobody asked for.
        'inbox.status.heartbeat' => 'presence only; refusing it would move tickets',
        // Work in the background goes on in this mode (ADR 0089), so its stop must be in reach.
        'sms.broadcasts.cancel' => 'stops a group SMS; it starts nothing',
        // These ask a question with a body and store nothing.
        'ai.backoffice.thresholds.simulate' => 'a question: what would these limits have done',
        'ai.backoffice.thresholds.flips' => 'a question: which conversations would change',
        'customers.merge.preview' => 'a question: what would this merge do',
        'sms.gateways.resolve' => 'a question: which gateway does this number take',
        'sms.templates.validate' => 'a question: is this text correct',
        'widgets.config.validate' => 'a question: is this design correct',
        'workflow.forms.preview' => 'a question: how does this form look',
        'workflow.macros.preview' => 'a question: what does this macro write',
        'workflow.rules.dry_run' => 'a question: what would this rule do',
        'workflow.sla.example' => 'a question: when would this target end',
        // Whoever looks into a fault reads the reports: these ask for numbers with a body (Doc 15 FR-12 to FR-15).
        'reports.panel' => 'a question: the numbers of one chart',
        'reports.dashboards.preview' => 'a question: what would these widgets show',
        'reports.dashboards.offer' => 'a question: which shapes fit this number',
        'reports.dashboards.audience' => 'a question: what would these people see',
    ];

    /** @var array<string, string> one door for both directions => the field that says "stop": open to stop, shut to start again */
    public const OPEN_TO_STOP = [
        'ai.backoffice.killswitches.flip' => 'off', // the AI, for the company or a part of it
        'settings.stops.ai' => 'stopped', // the same from the page with both stops (Doc 16 B6-S16)
        'settings.stops.sends' => 'stopped', // everything that leaves, in every channel
    ];

    public function refuses(Request $request): bool
    {
        $door = $request->route()?->getName() ?? '';

        return ! $request->isMethodSafe()
            && ! isset(self::STAY_OPEN[$door])
            && ! (isset(self::OPEN_TO_STOP[$door]) && $request->boolean(self::OPEN_TO_STOP[$door]));
    }

    /** 503: nothing is wrong with the request, and the same one works later. */
    public function answer(): JsonResponse
    {
        $response = ProblemDetails::response(
            code: ErrorCode::EmergencyReadOnly,
            status: 503,
            detail: (string) __('foundation.read_only.refused'),
        );
        $response->headers->set(self::HEADER, '1');

        return $response;
    }
}
