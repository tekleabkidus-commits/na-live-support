<?php

declare(strict_types=1);

namespace App\Domain\Branding;

use App\Domain\Settings\CompanyName;
use App\Support\Cache\HeldCopy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reads the looks of a company (Doc 16 FR-03, T-01, FS-01): the published one from its held copy,
 * because every page asks for it; the others from the table. Only ThemePublisher writes a version.
 *
 * @phpstan-import-type Payload from ThemePayload
 */
final class ThemeStore
{
    private const HELD = 'theme';

    private const SHARED_SECONDS = 3600;

    public function __construct(
        private readonly HeldCopy $held,
        private readonly TenantContext $context,
        private readonly CompanyName $company,
    ) {}

    /** @return array{version: int, payload: Payload} */
    public function live(): array
    {
        $held = $this->held->read(self::HELD, self::SHARED_SECONDS, function (): array {
            $row = DB::table('theme_versions')->orderByDesc('version')->first(['version', 'payload']);

            // The name is a setting of the company as well (General); there is one value, and this is where the look reads it.
            return ['version' => $row === null ? 0 : $row->version, 'payload' => $row === null ? null : json_decode(is_string($row->payload) ? $row->payload : '', true, 32, JSON_THROW_ON_ERROR), 'company' => $this->company->now()];
        });
        $company = is_string($held['company'] ?? null) ? $held['company'] : '';
        $payload = is_array($held['payload'] ?? null) ? ThemePayload::whole($held['payload']) : ThemePayload::first($company);
        if ($company !== '') {
            $payload['company_name'] = $company;
        }

        return ['version' => is_int($held['version'] ?? null) ? $held['version'] : 0, 'payload' => $payload];
    }

    /** Is the look that is shown an older copy, or none, because its table does not answer? (FS-01) */
    public function away(): ?int
    {
        return $this->held->awaySince(self::HELD);
    }

    public function forget(): void
    {
        $this->held->forget(self::HELD);
    }

    /** @return Payload|null */
    public function version(int $version): ?array
    {
        $raw = DB::table('theme_versions')->where('version', $version)->value('payload');

        return is_string($raw) ? ThemePayload::whole((array) json_decode($raw, true, 32, JSON_THROW_ON_ERROR)) : null;
    }

    /** @return Payload|null */
    public function draft(): ?array
    {
        $raw = DB::table('theme_drafts')->value('payload');

        return is_string($raw) ? ThemePayload::whole((array) json_decode($raw, true, 32, JSON_THROW_ON_ERROR)) : null;
    }

    /**
     * The first version is what a company had from its first day. It is written down when somebody
     * first opens or changes the look, so the history starts with it (B7-S20 T05).
     */
    public function first(): void
    {
        if (DB::table('theme_versions')->exists()) {
            return;
        }
        DB::table('theme_versions')->insertOrIgnore([
            'id' => (string) Str::uuid7(), 'tenant_id' => $this->context->tenantId(), 'version' => 1, 'kind' => 'seed',
            'payload' => json_encode(ThemePayload::first($this->company->now()), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
        $this->forget();
    }

    /** @return list<array{version: int, kind: string, restored: ?int, changes: list<string>, at: string, by: ?string}> newest first */
    public function history(int $most = 100): array
    {
        $rows = [];
        /** @var object{version: int, kind: string, restored_version: ?int, changes: string, at: string, name: ?string} $row */
        foreach (DB::table('theme_versions as v')->join('tenants as t', 't.id', '=', 'v.tenant_id')->leftJoin('users as u', 'u.id', '=', 'v.published_by')->orderByDesc('v.version')->limit($most)
            ->get(['v.version', 'v.kind', 'v.restored_version', 'v.changes', DB::raw("(CASE v.kind WHEN 'seed' THEN t.created_at ELSE v.published_at END)::text AS at"), 'u.name']) as $row) {
            /** @var list<string> $changes */
            $changes = json_decode($row->changes, true, 4, JSON_THROW_ON_ERROR);
            $rows[] = ['version' => $row->version, 'kind' => $row->kind, 'restored' => $row->restored_version, 'changes' => $changes, 'at' => $row->at, 'by' => $row->name];
        }

        return $rows;
    }
}
