<?php

declare(strict_types=1);

namespace App\Support\Flags;

use App\Support\Cache\HeldCopy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * The company's own switch positions (Doc 16 T-06; Doc 01 FR-11, ADR 0005): the table
 * `tenant_feature_flags`, read through a held copy because every request and job asks (§12).
 *
 * FS-03: while the table does not answer, every module keeps the state it had. Only a company
 * nobody ever asked about gets the registered defaults.
 */
final class TenantFlagStore
{
    private const NAME = 'flags';

    private const SHARED_SECONDS = 60;

    public function __construct(private readonly HeldCopy $held, private readonly TenantContext $context) {}

    /** @return array<string, bool> only the switches the company has set itself */
    public function positions(): array
    {
        /** @var array<string, bool> */
        return $this->held->read(self::NAME, self::SHARED_SECONDS, static function (): array {
            $flags = [];
            /** @var object{feature_key: string, is_on: bool} $row */
            foreach (DB::table('tenant_feature_flags')->get(['feature_key', 'is_on']) as $row) {
                $flags[$row->feature_key] = (bool) $row->is_on;
            }

            return $flags;
        });
    }

    /** Unix time since when the table does not answer, or null when the last read was good. */
    public function awaySince(): ?int
    {
        return $this->held->awaySince(self::NAME);
    }

    /**
     * One position, inside the caller's transaction. ModuleSwitches is the caller that audits;
     * forget() belongs after the commit.
     *
     * @throws FlagStoreUnavailable
     */
    public function write(string $key, bool $on, ?string $by = null, ?string $reason = null, ?string $cascadeFrom = null): void
    {
        try {
            DB::table('tenant_feature_flags')->upsert(
                [[
                    'id' => (string) Str::uuid7(),
                    'tenant_id' => $this->context->tenantId(), 'feature_key' => $key, 'is_on' => $on,
                    'changed_by' => $by, 'reason' => $reason, 'cascade_from' => $cascadeFrom,
                ]],
                ['tenant_id', 'feature_key'],
                ['is_on', 'changed_by', 'reason', 'cascade_from', 'changed_at' => DB::raw('clock_timestamp()')],
            );
        } catch (Throwable $e) {
            throw new FlagStoreUnavailable('the module switches cannot be written now', previous: $e);
        }
    }

    public function forget(): void
    {
        $this->held->forget(self::NAME);
    }
}
