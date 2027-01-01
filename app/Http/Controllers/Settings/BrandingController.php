<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Branding\BrandingDesk;
use App\Domain\Branding\BrandingRefused;
use App\Domain\Branding\DraftDesk;
use App\Domain\Branding\PageLook;
use App\Domain\Branding\ThemePublisher;
use App\Domain\Branding\ThemeStore;
use App\Domain\Branding\ThemeTokens;
use App\Domain\Settings\ChangeRefused;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/** Doc 16 §4.1: the look of a company. The pages, the draft and the one step that makes it live. */
final class BrandingController extends SettingsScreens
{
    public function __construct(private readonly BrandingDesk $pages, private readonly DraftDesk $desk, private readonly ThemePublisher $publisher) {}

    public function page(Request $request, string $tab = 'identity'): InertiaResponse
    {
        abort_unless(in_array($tab, BrandingDesk::TABS, true), 404);
        $viewer = $this->person($request);

        return Inertia::render('Admin/Settings/Branding', $this->base($request, 'Admin/Settings/Branding', 'branding.screen') + $this->pages->page($tab, $viewer) + [
            'draft' => fn (): array => $this->pages->draft($viewer), 'left' => $request->session()->get('branding.left_preview') === true,
            'words' => ['pending' => __('settings.pending'), 'field' => __('branding.field'), 'pair' => __('branding.pair'), 'pair_place' => __('branding.pair_place'), 'region' => __('branding.region'),
                'region_screen' => __('branding.region_screen'), 'sender' => __('branding.sender'), 'specimen_am' => __('branding.screen.mock.said', [], 'am'), 'specimen_en' => __('branding.screen.mock.said', [], 'en')],
        ]);
    }

    /** One or more fields, as they were typed (FR-03). The answer is the draft with its checks, so the page never guesses a ratio. */
    public function save(Request $request): JsonResponse
    {
        $input = $this->read($request, ['changes' => ['required', 'array', 'max:40']]);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        /** @var array<string, mixed> $changes */
        $changes = $input['changes'];

        return $this->attempt(function () use ($request, $changes): JsonResponse {
            $this->desk->save($changes, $this->person($request));

            return new JsonResponse($this->pages->draft($this->person($request)));
        });
    }

    /** The page is still open. It also learns that somebody took the draft over. */
    public function here(Request $request): JsonResponse
    {
        $this->desk->stillHere($this->person($request));

        return new JsonResponse(['desk' => $this->desk->state($this->person($request))]);
    }

    public function takeOver(Request $request): JsonResponse
    {
        if (! $this->desk->takeOver($this->person($request))) {
            $this->nothingChanged($request);
        }

        return new JsonResponse($this->pages->draft($this->person($request)));
    }

    public function discard(Request $request): JsonResponse
    {
        return $this->attempt(function () use ($request): JsonResponse {
            if (! $this->desk->discard($this->person($request))) {
                $this->nothingChanged($request);
            }

            return new JsonResponse($this->pages->draft($this->person($request)));
        });
    }

    /** SEC-01, BR-02: the name typed by hand, and every check once more inside the act. */
    public function publish(Request $request, ThemeStore $themes): JsonResponse
    {
        $input = $this->read($request, ['draft' => ['required', 'uuid'], 'revision' => ['required', 'integer'], 'typed' => ['required', 'string', 'max:200']]);
        if ($input instanceof JsonResponse) {
            return $input;
        }

        return $this->attempt(function () use ($request, $input, $themes): JsonResponse {
            $this->mustBeTyped($input['typed'], ($themes->draft() ?? $themes->live()['payload'])['product_name']);

            return $this->done($request, $this->publisher->publish((string) self::text($input['draft']), is_numeric($input['revision']) ? (int) $input['revision'] : 0, $this->person($request)));
        });
    }

    public function version(string $version): JsonResponse
    {
        $found = $this->pages->version($this->number($version));
        abort_if($found === null, 404);

        return new JsonResponse($found);
    }

    public function rollback(Request $request, string $version, ThemeStore $themes): JsonResponse
    {
        $version = $this->number($version);
        $input = $this->read($request, ['typed' => ['required', 'string', 'max:200']]);
        if ($input instanceof JsonResponse) {
            return $input;
        }

        return $this->attempt(function () use ($request, $input, $version, $themes): JsonResponse {
            $this->mustBeTyped($input['typed'], $themes->live()['payload']['product_name']);

            return $this->done($request, $this->publisher->rollback($version, $this->person($request)));
        });
    }

    /** FR-03: this session, and only this one, sees the draft everywhere. */
    public function preview(Request $request, PageLook $look): JsonResponse
    {
        $look->startPreview($request);

        return new JsonResponse(['href' => '/']);
    }

    public function exitPreview(Request $request, PageLook $look): RedirectResponse
    {
        $look->endPreview($request);

        return redirect('/admin/settings/branding')->with('branding.left_preview', true);
    }

    /** What an open page asks for every 45 seconds: is there a new look, and which colors has it? (NFR-01, B7-S18 R06) */
    public function now(Request $request, ThemeStore $themes, ThemeTokens $tokens, PageLook $look): JsonResponse
    {
        $live = $themes->live();

        return new JsonResponse(['version' => $live['version']] + ($request->query('version') === (string) $live['version'] ? [] : [
            'css' => $tokens->css($live['payload']), 'facts' => $look->facts($live['payload'], app()->getLocale()), 'text' => (string) __('branding.swap.text', ['product' => $live['payload']['product_name']]),
        ]));
    }

    /** @param array{state: 'published'|'waiting', version: int} $made */
    private function done(Request $request, array $made): JsonResponse
    {
        if ($made['state'] === 'waiting') {
            $this->nothingChanged($request); // `change.requested` is what was written down
        }

        return new JsonResponse($made + ['history' => $this->pages->history()] + $this->pages->draft($this->person($request)));
    }

    private function mustBeTyped(mixed $typed, string $name): void
    {
        if (! is_string($typed) || mb_strtolower(trim($typed)) !== mb_strtolower(trim($name))) {
            throw new BrandingRefused('typed', ['name' => $name], 422);
        }
    }

    /** @param callable(): JsonResponse $act */
    private function attempt(callable $act): JsonResponse
    {
        try {
            return $act();
        } catch (BrandingRefused $refused) {
            return $this->refused($refused->reason, $refused->sentence(), status: $refused->status);
        } catch (ChangeRefused $refused) {
            return $this->refused($refused->reason, $refused->sentence());
        }
    }

    /** C-10: who has the right learns that there is no such look; who has not is refused before this. */
    private function number(string $version): int
    {
        abort_unless(preg_match('/^[1-9]\d{0,8}$/', $version) === 1, 404);

        return (int) $version;
    }
}
