<?php

declare(strict_types=1);

namespace App\Domain\Branding\Assets;

use App\Domain\Branding\BrandingRefused;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use App\Support\Values\Scalar;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The picture beside a colleague's name (R-D10-2). Each person puts up and takes down their own; the
 * inbox shows it to colleagues of the same company, and nobody else ever: a customer sees a name at
 * most (widget.agent_identity).
 */
final class StaffPictures
{
    public function __construct(private readonly BrandAssets $pictures, private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    /** @return array<string, string> person => address, for everybody who has one; it changes with the picture, so a browser may keep it */
    public function all(): array
    {
        $faces = [];
        foreach (DB::table('staff_pictures')->get(['user_id', 'asset_id']) as $row) {
            $faces[Scalar::text($row->user_id)] = self::address(Scalar::text($row->user_id), Scalar::text($row->asset_id));
        }

        return $faces;
    }

    public function of(string $userId): ?string
    {
        $asset = DB::table('staff_pictures')->where('user_id', $userId)->value('asset_id');

        return is_string($asset) ? self::address($userId, $asset) : null;
    }

    /** @throws BrandingRefused */
    public function put(UploadedFile $file, User $of): string
    {
        $asset = $this->pictures->take('staff_picture', $file, $of->identifier())['id'];
        DB::transaction(function () use ($of, $asset): void {
            $old = DB::table('staff_pictures')->where('user_id', $of->identifier())->lockForUpdate()->value('asset_id');
            DB::table('staff_pictures')->upsert(
                [['id' => (string) Str::uuid7(), 'tenant_id' => $this->context->tenantId(), 'user_id' => $of->identifier(), 'asset_id' => $asset]],
                ['tenant_id', 'user_id'], ['asset_id', 'updated_at' => DB::raw('clock_timestamp()')],
            );
            $this->away($old);
        });

        return self::address($of->identifier(), $asset);
    }

    public function remove(User $of): bool
    {
        return DB::transaction(function () use ($of): bool {
            $old = DB::table('staff_pictures')->where('user_id', $of->identifier())->lockForUpdate()->value('asset_id');
            if (! is_string($old)) {
                return false;
            }
            DB::table('staff_pictures')->where('user_id', $of->identifier())->delete();
            $this->away($old);
            $this->audit->record('staff.picture_removed', 'user', $of->identifier(), AuditActor::Staff, ['asset_id' => $old], actorId: $of->identifier());

            return true;
        });
    }

    /** @return array{bytes: string, mime: string}|null of a colleague: row protection keeps every other company's out */
    public function read(string $userId): ?array
    {
        $asset = DB::table('staff_pictures')->where('user_id', $userId)->value('asset_id');

        return is_string($asset) ? $this->pictures->readOwn($asset) : null;
    }

    private function away(mixed $asset): void
    {
        if (is_string($asset)) {
            DB::table('brand_assets')->where('id', $asset)->update(['removed_at' => DB::raw('clock_timestamp()')]);
        }
    }

    private static function address(string $userId, string $asset): string
    {
        return "/admin/settings/people/{$userId}/picture?v=".substr($asset, -8);
    }
}
