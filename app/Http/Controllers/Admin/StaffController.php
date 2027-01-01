<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Auth\Staff\StaffEmailTaken;
use App\Domain\Auth\Staff\StaffInviter;
use App\Domain\Rbac\GrantExceedsActor;
use App\Domain\Rbac\RoleCeiling;
use App\Domain\Translations\Languages;
use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use App\Support\Rbac\PageCapabilities;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Staff screen (owner ruling, ADR 0022): list, add, resend an invitation.
 *
 * Unlock, disable, role change and clearing two-step sign-in are NOT here. They already exist
 * (AdminUsersController, RbacRolesController, TwoFactorAdminResetController) with their own keys, audits and rails, and
 * the page calls those doors as they are.
 */
final class StaffController extends Controller
{
    private const PER_PAGE = 50;

    public function __construct(
        private readonly StaffInviter $inviter,
        private readonly RoleCeiling $ceiling,
        private readonly PageCapabilities $capabilities,
    ) {}

    public function index(Request $request): InertiaResponse
    {
        $actor = $this->actor($request);
        $now = CarbonImmutable::now();

        /** @var array<string, array{id: string, name: string, color: string, assignable: bool}> $roles */
        $roles = [];
        foreach (Role::query()->orderBy('created_at')->orderBy('id')->get() as $role) {
            $roles[$role->identifier()] = [
                'id' => $role->identifier(),
                'name' => $role->name,
                'color' => $role->color,
                'assignable' => $this->ceiling->allows($actor, $role),
            ];
        }

        $can = $this->capabilities->for($actor, 'Admin/Staff/Staff');

        // C-05: cursor pagination. UUIDv7 ids order by creation, newest person first.
        $page = User::query()->whereNull('service_account_at')->orderByDesc('id')->cursorPaginate(self::PER_PAGE);

        $people = [];
        foreach ($page->items() as $user) {
            $roleId = $user->getAttribute('role_id');
            $people[] = [
                'id' => $user->identifier(),
                'name' => $user->getAttribute('name'),
                'email' => $user->getAttribute('email'),
                'locale' => $user->getAttribute('locale'),
                'role' => is_string($roleId) ? ($roles[$roleId] ?? null) : null,
                'status' => $this->status($user, $now),
                'is_self' => $user->identifier() === $actor->identifier(),
                // FR-08, and only for who may act on it: whose password stands alone is not news for everyone.
                'can_clear_two_factor' => $can['admin.2fa.reset'] && $user->hasTwoFactorEnabled() && $user->identifier() !== $actor->identifier(),
            ];
        }

        return Inertia::render('Admin/Staff/Staff', [
            'can' => $can,
            'copy' => __('staff.ui'),
            'chrome' => __('rbac.ui.shell'),
            'initials' => $this->initials($actor),
            'people' => $people,
            'roles' => array_values($roles),
            'languages' => app(Languages::class)->enabled(),
            'next_url' => $page->nextPageUrl(),
            'first_page' => $page->onFirstPage(),
        ]);
    }

    public function store(Request $request): Response
    {
        /** @var array{name: string, email: string, locale: string, role_id: string} $input */
        $input = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'locale' => ['required', 'string', Rule::in(app(Languages::class)->enabled())],
            'role_id' => ['required', 'string', 'uuid'],
        ], [
            // C-08: the framework's own messages exist in English only.
            'name' => (string) __('staff.error.name'),
            'email' => (string) __('staff.error.email'),
            'locale' => (string) __('staff.error.language'),
            'role_id' => (string) __('staff.error.role'),
        ]);
        // C-10: a role from another tenant does not exist here.
        $role = Role::query()->whereKey($input['role_id'])->firstOrFail();

        try {
            $result = $this->inviter->invite(
                $this->actor($request), trim($input['name']), $input['email'], $input['locale'], $role, CarbonImmutable::now(), $request,
            );
        } catch (GrantExceedsActor) {
            return ProblemDetails::response(ErrorCode::Forbidden, 403, (string) __('staff.error.role_too_strong'));
        } catch (StaffEmailTaken) {
            $message = (string) __('staff.error.email_taken');

            return ProblemDetails::response(ErrorCode::ValidationFailed, 422, $message, errors: ['email' => [$message]]);
        }

        return new JsonResponse([
            'id' => $result['user']->identifier(),
            'invitation_sent' => $result['invitation_sent'],
        ], 201);
    }

    public function resend(Request $request, string $userId): Response
    {
        $user = User::query()->whereNull('service_account_at')->whereKey($userId)->firstOrFail();

        if ($user->isDisabled() || $user->getAttribute('password_set_at') !== null) {
            return ProblemDetails::response(ErrorCode::ValidationFailed, 422, (string) __('staff.error.not_invited'));
        }

        if (! $this->inviter->send($user, CarbonImmutable::now(), $request, $this->actor($request), resend: true)) {
            return ProblemDetails::response(ErrorCode::MailUnavailable, 503, (string) __('staff.error.mail_failed'));
        }

        return new JsonResponse(['status' => 'sent']);
    }

    /** @return 'disabled'|'invited'|'locked'|'active' */
    private function status(User $user, CarbonImmutable $now): string
    {
        $lockedUntil = $user->getAttribute('locked_until');

        return match (true) {
            $user->isDisabled() => 'disabled',
            $user->getAttribute('password_set_at') === null => 'invited',
            $lockedUntil instanceof CarbonInterface && $lockedUntil->greaterThan($now) => 'locked',
            default => 'active',
        };
    }

    private function initials(User $user): string
    {
        $name = $user->getAttribute('name');
        $parts = array_values(array_filter(explode(' ', is_string($name) ? $name : '')));

        return mb_strtoupper(implode('', array_map(static fn (string $part): string => mb_substr($part, 0, 1), array_slice($parts, 0, 2))));
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
