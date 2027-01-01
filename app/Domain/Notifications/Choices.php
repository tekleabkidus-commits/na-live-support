<?php

declare(strict_types=1);

namespace App\Domain\Notifications;

use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\TenantContext;
use App\Support\Values\Scalar;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The three layers as they are stored, and the profile a person fills in for notices: phone number
 * with consent, own time zone, quick mute (Doc 16 FR-09, EC-12). The number is kept closed and is
 * only ever shown by its last four digits.
 *
 * @phpstan-import-type Cell from Resolution
 *
 * @phpstan-type Profile array{phone: ?string, consent: bool, zone: ?string, muted_until: ?CarbonImmutable}
 * @phpstan-type RoleRow array{on: ?bool, mandated: bool, reason: ?string, by: ?string, at: ?string}
 */
final class Choices
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly SettingsRepository $settings,
        private readonly StaffSms $sms,
        private readonly Encrypter $encrypter,
    ) {}

    /**
     * What happens with a notice of this family for this person now. Asked for every notice of
     * everybody (§12), so the three layers come in one read of the truth and no kept copy can be old.
     *
     * @return array<string, Cell>
     */
    public function now(string $userId, string $family): array
    {
        /** @var object{muted: ?bool, way: ?string, role_on: ?bool, mandated: ?bool, own_on: ?bool}[] $rows */
        $rows = DB::select(<<<'SQL'
            SELECT (p.muted_until > clock_timestamp()) AS muted, w.way, d.is_on AS role_on, d.is_mandated AS mandated, c.is_on AS own_on
            FROM users u
            CROSS JOIN unnest(ARRAY['in_app', 'email', 'sms']) AS w(way)
            LEFT JOIN notification_profiles p ON p.user_id = u.id
            LEFT JOIN notification_role_defaults d ON d.role_id = u.role_id AND d.family = ? AND d.channel = w.way
            LEFT JOIN notification_user_prefs c ON c.user_id = u.id AND c.family = ? AND c.channel = w.way
            WHERE u.id = ?
            SQL, [$family, $family, $userId]);
        $platform = Families::all()[$family]['on'] ?? ['in_app'];
        $role = $own = [];
        $wantsSms = in_array('sms', $platform, true);
        foreach ($rows as $row) {
            $way = Scalar::text($row->way);
            $role[$way] = ['on' => $row->role_on, 'mandated' => $row->mandated === true];
            if ($row->own_on !== null) {
                $own[$way] = $row->own_on;
            }
            $wantsSms = $wantsSms || ($way === 'sms' && ($row->role_on === true || $row->mandated === true || $row->own_on === true));
        }
        // Whether a text message can reach somebody is looked up only when a layer asks for one.
        $open = ['in_app' => true, 'email' => true, 'sms' => $wantsSms && $this->smsProblem($this->profile($userId)) === null];

        return Resolution::of($platform, $role, $own, $open, ($rows[0]->muted ?? false) === true);
    }

    /**
     * @param  Profile  $profile
     * @return array<string, bool>
     */
    public function open(array $profile): array
    {
        return ['in_app' => true, 'email' => true, 'sms' => $this->smsProblem($profile) === null];
    }

    /**
     * @param  Profile  $profile
     * @return 'module'|'gateway'|'phone'|'consent'|null why no SMS can reach this person
     */
    public function smsProblem(array $profile): ?string
    {
        return $this->sms->problem() ?? ($profile['phone'] === null ? 'phone' : ($profile['consent'] ? null : 'consent'));
    }

    /** @return array<string, array<string, RoleRow>> family => channel => what the role says */
    public function role(?string $roleId): array
    {
        if ($roleId === null) {
            return [];
        }
        $rows = DB::table('notification_role_defaults as d')->leftJoin('users as u', 'u.id', '=', 'd.mandated_by')->where('d.role_id', $roleId)
            ->get(['d.family', 'd.channel', 'd.is_on', 'd.is_mandated', 'd.mandate_reason', 'u.name', DB::raw('d.mandated_at::text AS at')]);
        $said = [];
        foreach ($rows as $row) {
            $said[Scalar::text($row->family)][Scalar::text($row->channel)] = [
                'on' => is_bool($row->is_on) ? $row->is_on : null, 'mandated' => (bool) $row->is_mandated,
                'reason' => is_string($row->mandate_reason) ? $row->mandate_reason : null, 'by' => is_string($row->name) ? $row->name : null, 'at' => is_string($row->at) ? $row->at : null,
            ];
        }

        return $said;
    }

    /** @return array<string, array<string, bool>> family => channel => what the person chose */
    public function own(string $userId): array
    {
        $chosen = [];
        foreach (DB::table('notification_user_prefs')->where('user_id', $userId)->whereNotNull('is_on')->get(['family', 'channel', 'is_on']) as $row) {
            $chosen[Scalar::text($row->family)][Scalar::text($row->channel)] = (bool) $row->is_on;
        }

        return $chosen;
    }

    /** @param ?bool $on null: follow the role again */
    public function choose(string $userId, string $family, string $channel, ?bool $on): void
    {
        DB::table('notification_user_prefs')->upsert(
            [['id' => (string) Str::uuid7(), 'tenant_id' => $this->context->tenantId(), 'user_id' => $userId, 'family' => $family, 'channel' => $channel, 'is_on' => $on]],
            ['tenant_id', 'user_id', 'family', 'channel'], ['is_on', 'updated_at' => DB::raw('clock_timestamp()')],
        );
    }

    /** @return Profile */
    public function profile(string $userId): array
    {
        $row = DB::table('notification_profiles')->where('user_id', $userId)->first(['phone', DB::raw('sms_opted_in_at IS NOT NULL AS consent'), 'timezone_name', DB::raw('extract(epoch from muted_until)::bigint AS muted')]);
        if ($row === null) {
            return ['phone' => null, 'consent' => false, 'zone' => null, 'muted_until' => null];
        }
        try {
            $phone = is_string($row->phone) ? $this->encrypter->decrypt($row->phone, false) : null;
        } catch (DecryptException) {
            $phone = null; // closed with a key that is gone: the person types it again
        }

        return [
            'phone' => is_string($phone) ? $phone : null, 'consent' => (bool) $row->consent, 'zone' => is_string($row->timezone_name) ? $row->timezone_name : null,
            'muted_until' => is_numeric($row->muted) ? CarbonImmutable::createFromTimestampUTC((int) $row->muted) : null,
        ];
    }

    /** The consent belongs to the number: with another number it is asked again (it stands beside the field). */
    public function savePhone(string $userId, ?string $phone, bool $consent): void
    {
        $this->put($userId, ['phone' => $phone === null ? null : $this->encrypter->encrypt($phone, false), 'sms_opted_in_at' => $phone !== null && $consent ? DB::raw('clock_timestamp()') : null]);
    }

    public function saveZone(string $userId, ?string $zone): void
    {
        $this->put($userId, ['timezone_name' => $zone]);
    }

    /**
     * EC-12: "for today" ends at midnight where the person is, not where the company is.
     *
     * @param  '1h'|'2h'|'today'|null  $for
     */
    public function mute(string $userId, ?string $for): ?CarbonImmutable
    {
        $now = CarbonImmutable::now($this->zone($userId));
        $until = match ($for) {
            '1h' => $now->addHour(),
            '2h' => $now->addHours(2),
            'today' => $now->endOfDay(),
            null => null,
        };
        $this->put($userId, ['muted_until' => $until?->utc()->format('Y-m-d H:i:s.uP')]);

        return $until;
    }

    public function zone(string $userId): string
    {
        $company = $this->settings->get('tenant.display_timezone');

        return $this->profile($userId)['zone'] ?? (is_string($company) && $company !== '' ? $company : 'UTC');
    }

    /** @param array<string, mixed> $values */
    private function put(string $userId, array $values): void
    {
        DB::table('notification_profiles')->upsert(
            [['id' => (string) Str::uuid7(), 'tenant_id' => $this->context->tenantId(), 'user_id' => $userId] + $values],
            ['tenant_id', 'user_id'], [...array_keys($values), 'updated_at' => DB::raw('clock_timestamp()')],
        );
    }
}
