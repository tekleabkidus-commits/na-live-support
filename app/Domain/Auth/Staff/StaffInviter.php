<?php

declare(strict_types=1);

namespace App\Domain\Auth\Staff;

use App\Domain\Auth\Login\StaffLoginResolver;
use App\Domain\Auth\Password\InvitationIssuer;
use App\Domain\Rbac\GrantExceedsActor;
use App\Domain\Rbac\RoleCeiling;
use App\Models\Role;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Throwable;

/**
 * Creates a staff account in the INVITED state and sends its invitation (Doc 02 FR-17,
 * BR-02; ADR 0022). The one writer behind both doors: `tenant:create` (the first admin)
 * and the Staff screen (everyone after).
 *
 * NO PASSWORD ENTERS OR LEAVES THIS CLASS. The stored hash is of 64 random bytes that are
 * thrown away, `password_set_at` stays NULL (FR-17's invited marker), and the person picks
 * their own password from the emailed link.
 *
 * ACCOUNT FIRST, MAIL SECOND, on purpose: the account and its audit row commit together,
 * then the invitation goes out. If the mail queue is down the account still exists and the
 * caller is told the invitation was NOT sent, so it can be resent. The reverse order could
 * email a link to an account that never got created.
 */
final class StaffInviter
{
    /** The launch languages (C-08); the same exact set InvitationController accepts. */
    public const LANGUAGES = ['en', 'am'];

    public function __construct(
        private readonly StaffLoginResolver $emails,
        private readonly RoleCeiling $ceiling,
        private readonly InvitationIssuer $invitations,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Must run with the target tenant bound. $actor is null only for the platform console.
     *
     * @return array{user: User, invitation_sent: bool}
     *
     * @throws GrantExceedsActor
     * @throws StaffEmailTaken
     */
    public function invite(?User $actor, string $name, string $email, string $locale, Role $role, CarbonImmutable $now, Request $request): array
    {
        $user = $this->create($actor, $name, $email, $locale, $role);

        return ['user' => $user, 'invitation_sent' => $this->send($user, $now, $request, $actor)];
    }

    /** @return bool false when the invitation could not be handed to the mail queue */
    public function send(User $user, CarbonImmutable $now, Request $request, ?User $actor, bool $resend = false): bool
    {
        try {
            $this->invitations->issue($user, $now, $request, $actor?->identifier(), $resend);
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        return true;
    }

    /**
     * The account alone, with no mail. `tenant:create` uses it to hold a lock across
     * "is there an owner yet?" and the insert; everyone else calls invite().
     *
     * @throws GrantExceedsActor
     * @throws StaffEmailTaken
     */
    public function create(?User $actor, string $name, string $email, string $locale, Role $role): User
    {
        if ($actor !== null) {
            $this->ceiling->assertAllows($actor, $role);
        }

        $email = $this->emails->normalise($email);

        try {
            return DB::transaction(function () use ($actor, $name, $email, $locale, $role): User {
                $user = new User;
                $user->forceFill([
                    'name' => $name,
                    'email' => $email,
                    'locale' => $locale,
                    'password' => Hash::make(bin2hex(random_bytes(32))),
                    'password_set_at' => null,
                    'role_id' => $role->identifier(),
                ])->save();

                $this->audit->record(
                    actionKey: 'auth.user.created',
                    entity: 'user',
                    entityId: $user->identifier(),
                    actorType: $actor === null ? AuditActor::System : AuditActor::Staff,
                    payload: ['role_id' => $role->identifier(), 'locale' => $locale],
                    actorId: $actor?->identifier(),
                );

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            // The database is the arbiter (unique tenant_id + email), so two people
            // adding the same address at once cannot both win.
            throw new StaffEmailTaken('An account with this email already exists in this workspace.');
        }
    }
}
