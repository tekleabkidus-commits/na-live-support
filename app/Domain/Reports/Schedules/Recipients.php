<?php

declare(strict_types=1);

namespace App\Domain\Reports\Schedules;

use App\Domain\Reports\Exports\ExportRights;
use App\Domain\Reports\Support\Cast;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Who gets a scheduled report: people and roles of the company, worked out anew each time, so that somebody who joins the
 * role gets the next one and somebody who left gets none. Who may not see reports is left out, and the delivery says so.
 */
final class Recipients
{
    public function __construct(private readonly TenantContext $context, private readonly ExportRights $rights) {}

    /**
     * @param  array{users: list<string>, roles: list<string>}  $to
     * @return array{people: list<User>, left_out: list<array{id: string, name: string, reason: string}>}
     */
    public function resolve(array $to): array
    {
        $people = [];
        $out = [];
        $rows = User::query()->where(static fn ($query) => $query->whereIn('id', $to['users'])->orWhereIn('role_id', $to['roles']))->orderBy('name')->orderBy('id')->get();
        foreach ($rows as $user) {
            $named = in_array($user->identifier(), $to['users'], true);
            $reason = match (true) {
                $user->isServiceAccount() => $named ? 'service' : null,
                $user->isDisabled() => $named ? 'off' : null, // a role does not promise anything to somebody who left
                ! $this->rights->mayView($user) => 'no_reports',
                default => '',
            };
            if ($reason === '') {
                $people[] = $user;
            } elseif ($reason !== null) {
                $out[] = ['id' => $user->identifier(), 'name' => Cast::str($user->getAttribute('name')) ?? '', 'reason' => $reason];
            }
        }

        return ['people' => $people, 'left_out' => $out];
    }

    /**
     * Only ids of this company survive; what somebody else's browser invented is dropped.
     *
     * @return array{users: list<string>, roles: list<string>}
     */
    public function clean(mixed $input): array
    {
        $given = Cast::map($input);
        $known = function (string $table, mixed $ids): array {
            $ids = array_values(array_filter(Cast::strings($ids), static fn (string $id): bool => preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $id) === 1));

            return $ids === [] ? [] : array_values(array_filter(DB::table($table)->where('tenant_id', $this->context->tenantId())->whereIn('id', $ids)->orderBy('name')->pluck('id')->all(), is_string(...)));
        };

        return ['users' => $known('users', $given['users'] ?? []), 'roles' => $known('roles', $given['roles'] ?? [])];
    }

    /**
     * For the search of the editor.
     *
     * @return list<array{kind: 'user'|'role', id: string, name: string, people: int, may: bool, reach: ?\App\Domain\Reports\Query\ReportViewer}>
     */
    public function choices(string $search): array
    {
        $like = '%'.addcslashes(trim($search), '%_\\').'%';
        $out = [];
        /** @var object{id: string, name: string, people: int|string} $role */
        foreach (DB::select('SELECT r.id, r.name, (SELECT count(*) FROM users u WHERE u.role_id = r.id AND u.tenant_id = r.tenant_id AND u.disabled_at IS NULL) AS people FROM roles r WHERE r.tenant_id = ? AND r.name ILIKE ? ORDER BY r.name LIMIT 10', [$this->context->tenantId(), $like]) as $role) {
            $out[] = ['kind' => 'role', 'id' => $role->id, 'name' => $role->name, 'people' => (int) $role->people, 'may' => true, 'reach' => null];
        }
        foreach (User::query()->whereNull('disabled_at')->where('name', 'ilike', $like)->orderBy('name')->orderBy('id')->limit(20)->get() as $user) {
            if (! $user->isServiceAccount()) {
                $may = $this->rights->mayView($user);
                $out[] = ['kind' => 'user', 'id' => $user->identifier(), 'name' => Cast::str($user->getAttribute('name')) ?? '', 'people' => 1, 'may' => $may, 'reach' => $may ? \App\Domain\Reports\Query\ReportViewer::of($user) : null];
            }
        }

        return $out;
    }
}
