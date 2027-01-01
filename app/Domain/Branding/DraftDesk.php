<?php

declare(strict_types=1);

namespace App\Domain\Branding;

use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Settings\LocalTime;
use App\Support\Tenancy\TenantContext;
use App\Support\Values\Scalar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The one draft of a company and who holds it (Doc 16 FR-03, EC-07; B7-S10 J06). The hold is soft:
 * it says who and since when, it ends by itself when that person's page is gone for five minutes,
 * and anybody with the right may take it over at once, which is written down. Two people never write
 * into one draft, and nobody waits for an answer at a quarter past midnight.
 *
 * @phpstan-import-type Payload from ThemePayload
 *
 * @phpstan-type Desk array{exists: bool, id: string, revision: int, base: int, changes: list<string>, saved: ?string, saved_by: ?string, holder: ?string, since: ?string, mine: bool, held: bool}
 */
final class DraftDesk
{
    private const GONE_AFTER = "interval '5 minutes'";

    public function __construct(
        private readonly ThemeStore $themes,
        private readonly TenantContext $context,
        private readonly AuditLogger $audit,
        private readonly LocalTime $time,
    ) {}

    /** @return Desk */
    public function state(User $viewer): array
    {
        /** @var object{id: string, payload: string, base_version: int, revision: int, holder_id: ?string, there: ?bool, saved: string, since: ?string, holder: ?string, saver: ?string}|null $row */
        $row = DB::table('theme_drafts as d')->leftJoin('users as h', 'h.id', '=', 'd.holder_id')->leftJoin('users as s', 's.id', '=', 'd.saved_by')
            ->first(['d.id', 'd.payload', 'd.base_version', 'd.revision', 'd.holder_id', DB::raw('d.holder_seen_at > clock_timestamp() - '.self::GONE_AFTER.' AS there'),
                DB::raw('d.saved_at::text AS saved'), DB::raw('d.holder_since::text AS since'), 'h.name as holder', 's.name as saver']);
        if ($row === null) {
            return ['exists' => false, 'id' => '', 'revision' => 0, 'base' => $this->themes->live()['version'], 'changes' => [], 'saved' => null, 'saved_by' => null, 'holder' => null, 'since' => null, 'mine' => false, 'held' => false];
        }
        $mine = $row->holder_id === $viewer->identifier();
        $held = $row->holder_id !== null && ! $mine && $row->there === true;
        $draft = ThemePayload::whole((array) json_decode($row->payload, true, 32, JSON_THROW_ON_ERROR));

        return [
            'exists' => true, 'id' => $row->id, 'revision' => $row->revision, 'base' => $row->base_version,
            'changes' => ThemePayload::differences($draft, $this->themes->live()['payload']),
            'saved' => $this->time->stamp($row->saved), 'saved_by' => $row->saver,
            'holder' => $held ? $row->holder : null, 'since' => $held && $row->since !== null ? $this->time->clock($row->since) : null,
            'mine' => $mine, 'held' => $held,
        ];
    }

    /**
     * Fields changed by the person who holds the draft; the first change makes the draft and takes it.
     *
     * @param  array<string, mixed>  $changes  field => value
     * @return array{revision: int, payload: Payload}
     *
     * @throws BrandingRefused
     */
    public function save(array $changes, User $by): array
    {
        return DB::transaction(function () use ($changes, $by): array {
            $draft = $this->hold($by, takeOver: false);
            $payload = $draft['payload'];
            foreach ($changes as $path => $value) {
                try {
                    $payload = ThemePayload::with($payload, (string) $path, $value);
                } catch (InvalidArgumentException $e) {
                    throw new BrandingRefused($e->getMessage(), ['field' => ThemeWords::field((string) $path)], 422);
                }
            }
            $this->ownPictures($payload);
            if ($payload === $draft['payload']) {
                return ['revision' => $draft['revision'], 'payload' => $payload];
            }
            DB::table('theme_drafts')->update([
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'revision' => $draft['revision'] + 1,
                'saved_by' => $by->identifier(), 'saved_at' => DB::raw('clock_timestamp()'),
            ]);

            return ['revision' => $draft['revision'] + 1, 'payload' => $payload];
        });
    }

    /** @return bool false: it was this person's already, or nobody held it */
    public function takeOver(User $by): bool
    {
        return DB::transaction(function () use ($by): bool {
            $before = DB::table('theme_drafts')->whereRaw('holder_seen_at > clock_timestamp() - '.self::GONE_AFTER)->value('holder_id');
            $this->hold($by, takeOver: true);
            if (! is_string($before) || $before === $by->identifier()) {
                return false;
            }
            $this->audit->record('branding.draft_taken_over', 'theme', null, AuditActor::Staff, ['previous_holder_id' => $before], actorId: $by->identifier());

            return true;
        });
    }

    /** The page is still open. False when somebody else has the draft by now. */
    public function stillHere(User $by): bool
    {
        return DB::table('theme_drafts')->where('holder_id', $by->identifier())->update(['holder_seen_at' => DB::raw('clock_timestamp()')]) === 1;
    }

    /** @return bool false when there was no draft */
    public function discard(User $by): bool
    {
        return DB::transaction(function () use ($by): bool {
            if (! DB::table('theme_drafts')->exists()) {
                return false;
            }
            $this->hold($by, takeOver: false);
            $base = DB::table('theme_drafts')->value('base_version');
            DB::table('theme_drafts')->delete();
            $this->audit->record('branding.draft_discarded', 'theme', null, AuditActor::Staff, ['base_version' => $base], actorId: $by->identifier());

            return true;
        });
    }

    /**
     * @return array{revision: int, payload: Payload}
     *
     * @throws BrandingRefused
     */
    private function hold(User $by, bool $takeOver): array
    {
        $this->themes->first();
        $live = $this->themes->live();
        DB::table('theme_drafts')->insertOrIgnore([
            'id' => (string) Str::uuid7(), 'tenant_id' => $this->context->tenantId(), 'payload' => json_encode($live['payload'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'base_version' => $live['version'], 'revision' => 1, 'saved_by' => $by->identifier(),
        ]);
        /** @var object{payload: string, revision: int, holder_id: ?string, there: ?bool} $row */
        $row = DB::table('theme_drafts')->lockForUpdate()->first(['payload', 'revision', 'holder_id', DB::raw('holder_seen_at > clock_timestamp() - '.self::GONE_AFTER.' AS there')]);
        $mine = $row->holder_id === $by->identifier();
        if (! $mine && ! $takeOver && $row->holder_id !== null && $row->there === true) {
            throw new BrandingRefused('held', ['person' => Scalar::text(User::query()->whereKey($row->holder_id)->value('name'))]);
        }
        DB::table('theme_drafts')->update(['holder_id' => $by->identifier(), 'holder_seen_at' => DB::raw('clock_timestamp()')] + ($mine ? [] : ['holder_since' => DB::raw('clock_timestamp()')]));

        return ['revision' => $row->revision, 'payload' => ThemePayload::whole((array) json_decode($row->payload, true, 32, JSON_THROW_ON_ERROR))];
    }

    /**
     * A picture has to be one of this company's own, and of the kind the field is for.
     *
     * @param  Payload  $payload
     */
    private function ownPictures(array $payload): void
    {
        foreach (['logo_light' => $payload['logo_light'], 'logo_dark' => $payload['logo_dark'], 'favicon' => $payload['favicon'], 'login_background' => $payload['login']['image']] as $kind => $id) {
            $wanted = str_starts_with($kind, 'logo_') ? ['logo_light', 'logo_dark'] : [$kind];
            if ($id !== null && ! DB::table('brand_assets')->where('id', $id)->whereIn('kind', $wanted)->exists()) {
                throw new BrandingRefused('field', ['field' => ThemeWords::field($kind)], 422);
            }
        }
    }
}
