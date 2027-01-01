<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Ai\KillSwitch\KillSwitches;
use App\Domain\Modules\ModuleSwitches;
use App\Domain\Modules\StopControls;
use App\Domain\Modules\SwitchBoard;
use App\Domain\Modules\SwitchRefused;
use App\Domain\Settings\CompanyName;
use App\Support\Flags\FeatureRegistry;
use App\Support\Flags\FlagStoreUnavailable;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Doc 16 §4.4 and B6-S16: the switch board, and the one page with every stop on it. The pages
 * show finished sentences from SwitchBoard and StopControls; each door here hands one act to
 * its one writer and answers with the page's new state.
 */
final class SwitchesController extends SettingsScreens
{
    public function __construct(
        private readonly SwitchBoard $board,
        private readonly ModuleSwitches $switches,
        private readonly StopControls $stops,
        private readonly FeatureRegistry $flags,
    ) {}

    public function flags(Request $request, CompanyName $company): InertiaResponse
    {
        return Inertia::render('Admin/Settings/Flags', $this->base($request, 'Admin/Settings/Flags', 'flags.screen') + [
            'confirmCopy' => __('flags.confirm'),
            'company' => $company->now(),
            'board' => fn (): array => $this->board->page(),
        ]);
    }

    public function stops(Request $request): InertiaResponse|JsonResponse
    {
        $base = $this->base($request, 'Admin/Settings/Stops', 'flags.stops');

        /** @var array<string, bool> $can */
        $can = $base['can'];
        if (! in_array(true, $can, true)) {
            // One of three rights opens this page, each moves its own control (B6-S16): the one it is named after is asked for.
            return ProblemDetails::response(ErrorCode::Forbidden, 403, (string) __('rbac.denied', ['permission' => 'features.toggle']), extra: ['permission' => 'features.toggle']);
        }

        return Inertia::render('Admin/Settings/Stops', $base + [
            'confirmCopy' => __('flags.confirm'),
            'page' => fn (): array => $this->stops->page($can),
        ]);
    }

    /** One flip (FR-12). `confirmed` is the list the person saw; another list now means another question. */
    public function flip(Request $request, string $key): JsonResponse
    {
        $input = $this->read($request, [
            'on' => ['required', 'boolean'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:300'],
            'confirmed' => ['sometimes', 'array', 'max:20'],
            'confirmed.*' => ['string', 'max:80'],
            'typed' => ['sometimes', 'nullable', 'string', 'max:20'],
        ]);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        $on = (bool) $input['on'];
        /** @var list<string> $confirmed */
        $confirmed = array_values((array) ($input['confirmed'] ?? []));

        try {
            if ($this->flags->isRegistered($key) && $this->flags->active($key) === $on && $this->board->storeAway() === null) {
                $this->nothingChanged($request);

                return new JsonResponse(['on' => $on, 'moved' => []]);
            }
            $plan = $this->switches->flip($key, $on, $this->person($request)->identifier(), self::text($input['reason'] ?? null), $confirmed, self::text($input['typed'] ?? null));
        } catch (SwitchRefused $refused) {
            return $this->refused($refused->reason, (string) __('flags.refusal.'.$refused->reason), [
                'confirm' => in_array($refused->reason, ['confirm_list', 'confirm_last_channel'], true) ? $this->board->confirm($key, $on) : null,
            ], $refused->reason === 'unknown_switch' ? 404 : 409);
        } catch (FlagStoreUnavailable) {
            return ProblemDetails::response(ErrorCode::SwitchesUnavailable, 503, (string) __('flags.refusal.store'));
        }

        return new JsonResponse(['on' => $on, 'moved' => [$key, ...$plan->also, ...$plan->needs]]);
    }

    /** Doc 09's kill switch for a whole surface, from the page where somebody stands at two in the morning. */
    public function ai(Request $request, string $surface, KillSwitches $switches): JsonResponse
    {
        $input = $this->read($request, ['stopped' => ['required', 'boolean'], 'reason' => ['sometimes', 'nullable', 'string', 'max:300']]);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        abort_unless(in_array($surface, ['chatbot', 'copilot'], true), 404);
        $stopped = (bool) $input['stopped'];
        if ($switches->isOff($surface, null, null) === $stopped) {
            $this->nothingChanged($request);
        }
        $switches->flip($surface, null, null, $stopped, self::text($input['reason'] ?? null), $this->person($request)->identifier());

        return new JsonResponse(['stopped' => $stopped]);
    }

    public function hold(Request $request): JsonResponse
    {
        $input = $this->read($request, ['stopped' => ['required', 'boolean'], 'reason' => ['sometimes', 'nullable', 'string', 'max:300']]);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        $stopped = (bool) $input['stopped'];
        if (! $this->stops->hold($stopped, $this->person($request)->identifier(), self::text($input['reason'] ?? null))) {
            $this->nothingChanged($request);
        }

        return new JsonResponse(['stopped' => $stopped]);
    }
}
