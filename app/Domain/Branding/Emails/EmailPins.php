<?php

declare(strict_types=1);

namespace App\Domain\Branding\Emails;

use App\Domain\Branding\BrandingRefused;
use App\Domain\Branding\ThemeStore;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Settings\LocalTime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One email put back to an earlier look by itself (Doc 16 FS-02, B7-S14 N05), while the other seven
 * and the rest of the look stay. It holds until somebody ends it, over later publishes too: the look
 * that broke in a mail program is not repaired by changing a color.
 */
final class EmailPins
{
    public function __construct(
        private readonly ThemeStore $themes,
        private readonly TenantContext $context,
        private readonly AuditLogger $audit,
        private readonly LocalTime $time,
    ) {}

    /** @return array<string, array{version: int, by: ?string, at: string, published: string, publisher: ?string}> email => what it is held at */
    public function held(): array
    {
        $held = [];
        /** @var object{template_key: string, pinned_version: int, at: string, name: ?string, published: ?string, publisher: ?string} $row */
        foreach (DB::table('email_template_pins as p')->leftJoin('users as u', 'u.id', '=', 'p.pinned_by')
            ->leftJoin('theme_versions as v', 'v.version', '=', 'p.pinned_version')->leftJoin('users as w', 'w.id', '=', 'v.published_by')
            ->whereNull('p.released_at')->get(['p.template_key', 'p.pinned_version', DB::raw('p.pinned_at::text AS at'), 'u.name', DB::raw('v.published_at::text AS published'), 'w.name as publisher']) as $row) {
            $held[$row->template_key] = [
                'version' => $row->pinned_version, 'by' => $row->name, 'at' => $this->time->stamp($row->at),
                'published' => $row->published === null ? '' : $this->time->stamp($row->published), 'publisher' => $row->publisher,
            ];
        }

        return $held;
    }

    /** @throws BrandingRefused */
    public function hold(string $template, int $version, ?string $reason, User $by): void
    {
        if ($version >= $this->themes->live()['version'] || $this->themes->version($version) === null) {
            throw new BrandingRefused('no_version', status: 404);
        }
        DB::transaction(function () use ($template, $version, $reason, $by): void {
            $this->end($template, $by);
            DB::table('email_template_pins')->insert([
                'id' => (string) Str::uuid7(), 'tenant_id' => $this->context->tenantId(), 'template_key' => $template, 'pinned_version' => $version,
                'reason' => $reason, 'pinned_by' => $by->identifier(),
            ]);
            $this->audit->record('branding.email_template_pinned', 'email_template', null, AuditActor::Staff, ['template' => $template, 'pinned_version' => $version, 'reason' => $reason], actorId: $by->identifier());
        });
    }

    /** @return bool false when it was not held */
    public function release(string $template, User $by): bool
    {
        return DB::transaction(function () use ($template, $by): bool {
            $version = DB::table('email_template_pins')->where('template_key', $template)->whereNull('released_at')->value('pinned_version');
            if (! is_int($version)) {
                return false;
            }
            $this->end($template, $by);
            $this->audit->record('branding.email_template_released', 'email_template', null, AuditActor::Staff, ['template' => $template, 'pinned_version' => $version], actorId: $by->identifier());

            return true;
        });
    }

    private function end(string $template, User $by): void
    {
        DB::table('email_template_pins')->where('template_key', $template)->whereNull('released_at')->update(['released_at' => DB::raw('clock_timestamp()'), 'released_by' => $by->identifier()]);
    }
}
