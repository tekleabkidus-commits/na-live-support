<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Settings\ChangeRefused;
use App\Domain\Settings\CompanyName;
use App\Domain\Settings\Consequences;
use App\Domain\Settings\PendingChanges;
use App\Domain\Settings\QuotaBars;
use App\Domain\Settings\SettingsCatalog;
use App\Domain\Settings\SettingsPage;
use App\Domain\Settings\SettingsWriter;
use App\Domain\Settings\SignInPlaces;
use App\Domain\Settings\StartList;
use App\Models\Role;
use App\Support\Settings\SettingsRegistry;
use App\Support\Settings\SettingsRepository;
use App\Support\Values\Scalar;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Doc 16 FR-08 to FR-10 (B6-S11): the groups of settings, the search over all of them, and the doors that change one. */
final class SettingsController extends SettingsScreens
{
    public function __construct(
        private readonly SettingsPage $page,
        private readonly SettingsCatalog $catalog,
        private readonly SettingsRegistry $registry,
        private readonly SettingsRepository $settings,
        private readonly PendingChanges $pending,
    ) {}

    /** Doc 02 SEC-05: the addresses from which the people of one role may sign in. */
    public function places(Request $request, string $id, SignInPlaces $places): JsonResponse
    {
        $role = Role::query()->whereNull('deleted_at')->findOrFail($id);
        $input = $this->read($request, ['places' => ['present', 'array', 'max:200'], 'places.*' => ['nullable', 'string', 'max:60'], 'version' => ['required', 'integer']]);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        try {
            $state = $places->save($role, array_map(Scalar::text(...), array_values((array) $input['places'])), $request->integer('version'), $this->person($request), (string) $request->ip());
        } catch (ChangeRefused $refused) {
            return $this->refused($refused->reason, $refused->sentence());
        }
        if ($state !== 'saved') {
            $this->nothingChanged($request);
        }

        return new JsonResponse(['state' => $state]);
    }

    public function home(): RedirectResponse
    {
        return redirect('/admin/settings/general');
    }

    public function group(Request $request, string $group, QuotaBars $quotas, StartList $start, CompanyName $company, SignInPlaces $places): InertiaResponse
    {
        if (! in_array($group, SettingsCatalog::REGISTRY_GROUPS, true)) {
            throw new NotFoundHttpException;
        }
        $user = $this->person($request);

        return Inertia::render('Admin/Settings/Group', $this->base($request, 'Admin/Settings/Group', 'settings.screen') + [
            'group' => $group,
            'company' => $company->now(),
            'title' => (string) __('settings.group.'.$group),
            'help' => (string) __('settings.group_help.'.$group),
            'words' => ['confirm' => __('settings.confirm'), 'pending' => __('settings.pending'), 'quota' => __('settings.quota'), 'start' => __('settings.start'), 'anatomy' => __('settings.anatomy')],
            'fourEyes' => $this->pending->needed(),
            'page' => fn (): array => $this->page->group($group, $user),
            'pending' => fn (): array => $this->pending->waiting($user, ['setting.change', 'role.places']),
            'quotas' => $group === 'quotas' ? ['mark' => $quotas->mark(), 'bars' => $quotas->all()] : null,
            'places' => fn (): ?array => $group === 'security' ? ['roles' => $places->roles(), 'here' => (string) $request->ip(), 'copy' => __('settings.places')] : null,
            'start' => $group === 'general' ? $start->for($user) : null,
        ]);
    }

    public function search(Request $request): JsonResponse
    {
        $query = mb_substr((string) $request->query('q', ''), 0, 100);

        return new JsonResponse($this->page->search($query, $this->person($request)));
    }

    /** What the change will do, counted now, before anybody saves it (J08, J09). */
    public function consequence(Request $request, Consequences $consequences, SettingsWriter $writer): JsonResponse
    {
        $input = $this->read($request, ['key' => ['required', 'string', 'max:120'], 'value' => ['present']]);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        $key = Scalar::text($input['key']);
        $method = $this->registry->has($key) ? $this->catalog->find($key)['consequence'] : null;

        return new JsonResponse(['panel' => $method === null ? null : $consequences->of($method, $this->settings->get($key), $writer->typed($key, $input['value']))]);
    }

    /** Several keys, each with its own answer: one that is refused does not hold back the others (J18). */
    public function save(Request $request, SettingsWriter $writer): JsonResponse
    {
        $input = $this->read($request, [
            'changes' => ['required', 'array', 'min:1', 'max:60'],
            'changes.*.key' => ['required', 'string', 'max:120', 'distinct'],
            'changes.*.value' => ['present'],
            'changes.*.version' => ['present', 'nullable', 'integer', 'min:0'],
            'changes.*.typed' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        $results = [];
        /** @var array{key: string, value: mixed, version: ?int, typed?: ?string} $change */
        foreach ((array) $input['changes'] as $change) {
            $word = $this->registry->has($change['key']) ? $this->catalog->find($change['key'])['typed'] : null;
            // The word is asked for when the strong side is chosen (J09), and here as well, not only on the page.
            if ($word !== null && ($change['typed'] ?? null) !== $word && $this->stronger($change['key'], $writer->typed($change['key'], $change['value']))) {
                $results[] = ['key' => $change['key'], 'state' => 'refused', 'message' => (string) __('settings.confirm.type', ['word' => $word])];

                continue;
            }
            $results[] = $writer->save($change['key'], $change['value'], $change['version'], $this->person($request));
        }
        if (array_filter($results, static fn (array $r): bool => $r['state'] === 'saved') === []) {
            $this->nothingChanged($request);
        }

        return new JsonResponse(['results' => $results]);
    }

    /** On, or for somebody it did not hold for until now. */
    private function stronger(string $key, mixed $value): bool
    {
        return $value === true || (is_array($value) && array_diff(Scalar::texts($value), Scalar::texts($this->settings->get($key))) !== []);
    }

    public function reset(Request $request, SettingsWriter $writer, string $key): JsonResponse
    {
        if (! $this->registry->has($key)) {
            throw new NotFoundHttpException;
        }
        $result = $writer->reset($key, $this->person($request));
        if ($result['state'] !== 'saved') {
            $this->nothingChanged($request);
        }

        return $result['state'] === 'refused' ? $this->refused('not_editable', (string) $result['message']) : new JsonResponse($result);
    }

    /** The second person's word on a change that waits, or the first person taking it back. */
    public function decide(Request $request, string $id): JsonResponse
    {
        $input = $this->read($request, ['decision' => ['required', 'in:approved,rejected,withdrawn']]);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        /** @var 'approved'|'rejected'|'withdrawn' $decision */
        $decision = $input['decision'];
        try {
            $this->pending->decide($id, $decision, $this->person($request));
        } catch (ChangeRefused $refused) {
            return $this->refused($refused->reason, $refused->sentence());
        }

        return new JsonResponse(['message' => (string) __('settings.pending.'.$decision)]);
    }
}
