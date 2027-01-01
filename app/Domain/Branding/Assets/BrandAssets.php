<?php

declare(strict_types=1);

namespace App\Domain\Branding\Assets;

use App\Domain\Branding\BrandingRefused;
use App\Domain\Conversations\Media\MediaScanner;
use App\Domain\Conversations\Media\ScanVerdict;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use GdImage;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * The pictures of a look (Doc 16 FR-01, FR-04, T-01, SEC-06; B7-S11): checked and refused at the
 * upload with the number that was wrong, scanned like every other file (Doc 04), and then never
 * changed. A new picture is a new row with a new address, so an old version of the look keeps the
 * pictures it was published with, and browsers may keep them for a year.
 *
 * @phpstan-type Asset array{id: string, kind: string, name: string, mime: string, size: int, width: ?int, height: ?int, stripped: list<string>, url: string, warning: ?string}
 */
final class BrandAssets
{
    /**
     * kind => what it takes: types, most bytes, least and most pixels of the shorter/longer side
     *
     * @var array<string, array{mimes: list<string>, bytes: int, least?: int, most: int, square?: bool}>
     */
    private const RULES = [
        'logo_light' => ['mimes' => ['image/svg+xml', 'image/png'], 'bytes' => 524_288, 'most' => 4096],
        'logo_dark' => ['mimes' => ['image/svg+xml', 'image/png'], 'bytes' => 524_288, 'most' => 4096],
        'favicon' => ['mimes' => ['image/png'], 'bytes' => 524_288, 'least' => 180, 'most' => 2048, 'square' => true],
        'login_background' => ['mimes' => ['image/png', 'image/jpeg', 'image/webp'], 'bytes' => 2_097_152, 'least' => 640, 'most' => 6000],
        'staff_picture' => ['mimes' => ['image/png', 'image/jpeg', 'image/webp'], 'bytes' => 2_097_152, 'least' => 96, 'most' => 6000],
    ];

    private const EXTENSIONS = ['image/svg+xml' => 'svg', 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    public const FAVICON_SIZES = [16, 32, 48, 180];

    private const STAFF_SIZE = 256;

    public function __construct(
        private readonly FilesystemFactory $filesystems,
        private readonly TenantContext $context,
        private readonly MediaScanner $scanner,
        private readonly SvgCleaner $cleaner,
        private readonly AuditLogger $audit,
        private readonly string $disk,
        private readonly bool $sse,
    ) {}

    /**
     * @return Asset
     *
     * @throws BrandingRefused
     */
    public function take(string $kind, UploadedFile $file, string $actorId): array
    {
        $rule = self::RULES[$kind] ?? throw new BrandingRefused('field', status: 422);
        $name = mb_substr($file->getClientOriginalName(), 0, 120);
        $bytes = (string) file_get_contents((string) $file->getRealPath());
        $size = strlen($bytes);
        if ($size === 0) {
            throw new BrandingRefused('asset_unreadable', ['file' => $name], 422);
        }
        if ($size > $rule['bytes']) {
            throw new BrandingRefused('asset_size', ['file' => $name, 'size' => self::weight($size), 'limit' => self::weight($rule['bytes'])], 422);
        }
        $mime = self::sniff($bytes);
        if (! in_array($mime, $rule['mimes'], true)) {
            throw new BrandingRefused(in_array('image/svg+xml', $rule['mimes'], true) ? 'asset_type_logo' : ($kind === 'favicon' ? 'asset_type_favicon' : 'asset_type_photo'), ['file' => $name], 422);
        }

        $stripped = [];
        if ($mime === 'image/svg+xml') {
            $clean = $this->cleaner->clean($bytes) ?? throw new BrandingRefused('asset_unreadable', ['file' => $name], 422);
            ['svg' => $bytes, 'stripped' => $stripped, 'width' => $width, 'height' => $height] = $clean;
            $size = strlen($bytes);
        } else {
            [$width, $height] = $this->measured($bytes, $name, $rule);
        }
        $this->scan($bytes, $name);

        $id = (string) Str::uuid7();
        $path = sprintf('t/%s/brand/%s.%s', $this->context->tenantId(), $id, self::EXTENSIONS[$mime]);
        $this->put($path, $bytes);
        $derivatives = match ($kind) {
            'favicon' => $this->small($id, $bytes, self::FAVICON_SIZES),
            'staff_picture' => $this->small($id, $bytes, [self::STAFF_SIZE]),
            default => $mime === 'image/svg+xml' ? [] : ['png' => $path],
        };

        DB::transaction(function () use ($id, $kind, $path, $name, $mime, $size, $width, $height, $bytes, $stripped, $derivatives, $actorId): void {
            DB::table('brand_assets')->insert([
                'id' => $id, 'tenant_id' => $this->context->tenantId(), 'kind' => $kind, 'storage_path' => $path, 'original_name' => $name, 'mime' => $mime,
                'size_bytes' => $size, 'width' => $width, 'height' => $height, 'sha256' => hash('sha256', $bytes),
                'stripped' => json_encode($stripped, JSON_THROW_ON_ERROR), 'derivatives' => json_encode((object) $derivatives, JSON_THROW_ON_ERROR), 'uploaded_by' => $actorId,
            ]);
            $this->audit->record('branding.asset_uploaded', 'brand_asset', $id, AuditActor::Staff, ['kind' => $kind, 'sha256' => hash('sha256', $bytes), 'stripped' => $stripped], actorId: $actorId);
        });

        return $this->describe([$id])[$id];
    }

    /**
     * A drawing as pixels, for the places that cannot show a drawing: most mail programs. The browser
     * that sent the drawing makes it from the cleaned file; here it only has to be a real PNG.
     *
     * Taken once, and never for a picture that a published look has: what emails show does not change
     * without a publish, and the address of a picture never answers with another one (SEC-01).
     */
    public function takePixels(string $id, UploadedFile $file, string $actorId): bool
    {
        $bytes = (string) file_get_contents((string) $file->getRealPath());
        if (strlen($bytes) > 1_048_576 || self::sniff($bytes) !== 'image/png') {
            return false;
        }
        $image = self::open($bytes);
        if ($image === null || imagesx($image) > 2400 || imagesy($image) > 1200) {
            return false;
        }
        // Written anew from its pixels: whatever else the file carried is gone.
        $png = self::png($image);

        return DB::transaction(function () use ($id, $png, $actorId): bool {
            $open = DB::table('brand_assets')->where('id', $id)->where('mime', 'image/svg+xml')->whereNull('removed_at')
                ->whereRaw("derivatives->>'png' IS NULL")->lockForUpdate()->exists();
            if (! $open || DB::table('theme_versions')->whereRaw("? IN (payload->>'logo_light', payload->>'logo_dark')", [$id])->exists()) {
                return false;
            }
            $path = $this->put(sprintf('t/%s/brand/%s-png.png', $this->context->tenantId(), $id), $png);
            DB::table('brand_assets')->where('id', $id)->update(['derivatives' => json_encode(['png' => $path], JSON_THROW_ON_ERROR)]);
            $this->audit->record('branding.asset_uploaded', 'brand_asset', $id, AuditActor::Staff, ['kind' => 'pixels', 'sha256' => hash('sha256', $png), 'stripped' => []], actorId: $actorId);

            return true;
        });
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, Asset> only those that exist and are still there
     */
    public function describe(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $found = [];
        /** @var object{id: string, kind: string, original_name: string, mime: string, size_bytes: int, width: ?int, height: ?int, stripped: string} $row */
        foreach (DB::table('brand_assets')->whereIn('id', $ids)->whereNull('removed_at')->get() as $row) {
            /** @var list<string> $stripped */
            $stripped = json_decode($row->stripped, true, 4, JSON_THROW_ON_ERROR);
            $ratio = $row->width !== null && $row->height !== null && $row->height > 0 ? $row->width / $row->height : null;
            $isLogo = str_starts_with($row->kind, 'logo_');
            $found[$row->id] = [
                'id' => $row->id, 'kind' => $row->kind, 'name' => $row->original_name, 'mime' => $row->mime, 'size' => $row->size_bytes,
                'width' => $row->width, 'height' => $row->height, 'stripped' => $stripped, 'url' => self::address($row->id),
                // The document gives a guide for the shape and no limit, so a square mark is told about and taken.
                'warning' => $isLogo && $ratio !== null && ($ratio < 2 || $ratio > 8) ? (string) __('branding.asset.shape', ['shape' => self::shape($ratio)]) : null,
            ];
        }

        return $found;
    }

    /** The one public address of a picture. It never changes and what is behind it never changes. */
    public static function address(string $id, string $size = ''): string
    {
        return '/brand/'.$id.($size === '' ? '' : '/'.$size);
    }

    /** @return array{bytes: string, mime: string}|null */
    public function read(string $id, string $size = ''): ?array
    {
        // Through its own door: a logo is asked for by a mail program or a website, where no company is known.
        /** @var object{storage_path: string, mime: string, derivatives: string}|null $row */
        $row = DB::selectOne('SELECT storage_path, mime, derivatives FROM resolve_brand_asset(?)', [$id]);
        if ($row === null) {
            return null;
        }
        /** @var array<string, string> $derivatives */
        $derivatives = json_decode($row->derivatives, true, 4, JSON_THROW_ON_ERROR);
        $path = $size === '' ? $row->storage_path : ($derivatives[$size] ?? null);
        if ($path === null) {
            return null;
        }
        try {
            $bytes = $this->disk()->get($path);
        } catch (Throwable) {
            return null;
        }

        return $bytes === null ? null : ['bytes' => $bytes, 'mime' => $size === '' || $path === $row->storage_path ? $row->mime : 'image/png'];
    }

    /**
     * A picture of this company that is not for everybody, small: a colleague's face.
     *
     * @return array{bytes: string, mime: string}|null
     */
    public function readOwn(string $id): ?array
    {
        $path = DB::table('brand_assets')->where('id', $id)->whereNull('removed_at')->selectRaw('derivatives->>? AS small', [(string) self::STAFF_SIZE])->value('small');
        $bytes = is_string($path) ? $this->disk()->get($path) : null;

        return $bytes === null ? null : ['bytes' => $bytes, 'mime' => 'image/png'];
    }

    /** Has this picture pixels that a mail program can show? */
    public function hasPixels(string $id): bool
    {
        return DB::table('brand_assets')->where('id', $id)->whereNull('removed_at')->whereRaw("derivatives->>'png' IS NOT NULL")->exists();
    }

    public function picture(string $id): ?GdImage
    {
        $read = $this->read($id);

        return $read === null ? null : self::open($read['bytes']);
    }

    /**
     * @param  array{mimes: list<string>, bytes: int, least?: int, most: int, square?: bool}  $rule
     * @return array{0: int, 1: int}
     */
    private function measured(string $bytes, string $name, array $rule): array
    {
        $size = @getimagesizefromstring($bytes);
        // The size is read before the picture is opened: a small file can hold a picture of a gigabyte.
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw new BrandingRefused('asset_unreadable', ['file' => $name], 422);
        }
        [$width, $height] = [$size[0], $size[1]];
        $said = ['file' => $name, 'width' => (string) $width, 'height' => (string) $height];
        $least = $rule['least'] ?? 1;
        if (max($width, $height) > $rule['most']) {
            throw new BrandingRefused('asset_too_large', $said + ['limit' => (string) $rule['most']], 422);
        }
        if (min($width, $height) < $least) {
            throw new BrandingRefused('asset_too_small', $said + ['limit' => (string) $least], 422);
        }
        if (($rule['square'] ?? false) && abs($width - $height) > max($width, $height) * 0.02) {
            throw new BrandingRefused('asset_not_square', $said, 422);
        }
        if (self::open($bytes) === null) {
            throw new BrandingRefused('asset_unreadable', ['file' => $name], 422);
        }

        return [$width, $height];
    }

    private function scan(string $bytes, string $name): void
    {
        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            throw new BrandingRefused('asset_scanner_away', status: 503);
        }
        fwrite($stream, $bytes);
        rewind($stream);
        try {
            $verdict = $this->scanner->scan($stream)['verdict'];
        } finally {
            fclose($stream);
        }
        match ($verdict) {
            ScanVerdict::Clean => null,
            ScanVerdict::Infected => throw new BrandingRefused('asset_infected', ['file' => $name], 422),
            ScanVerdict::Unavailable => throw new BrandingRefused('asset_scanner_away', status: 503),
        };
    }

    /**
     * @param  list<int<1, max>>  $sizes
     * @return array<array-key, string> size => where it lies
     */
    private function small(string $id, string $bytes, array $sizes): array
    {
        $image = self::open($bytes);
        $made = [];
        if ($image === null) {
            return $made;
        }
        foreach ($sizes as $size) {
            $side = min(imagesx($image), imagesy($image));
            $small = imagecreatetruecolor($size, $size);
            imagealphablending($small, false);
            imagesavealpha($small, true);
            imagecopyresampled($small, $image, 0, 0, intdiv(imagesx($image) - $side, 2), intdiv(imagesy($image) - $side, 2), $size, $size, $side, $side);
            $made[$size] = $this->put(sprintf('t/%s/brand/%s-%d.png', $this->context->tenantId(), $id, $size), self::png($small));
        }

        return $made;
    }

    private function put(string $path, string $bytes): string
    {
        $this->disk()->put($path, $bytes, $this->sse ? ['ServerSideEncryption' => 'AES256'] : []);

        return $path;
    }

    private function disk(): Filesystem
    {
        return $this->filesystems->disk($this->disk);
    }

    private static function open(string $bytes): ?GdImage
    {
        $image = @imagecreatefromstring($bytes);

        return $image === false ? null : $image;
    }

    private static function png(GdImage $image): string
    {
        imagesavealpha($image, true);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /** By what is in the file, never by its name or by what the browser says. */
    private static function sniff(string $bytes): string
    {
        return match (true) {
            str_starts_with($bytes, "\x89PNG\r\n\x1a\n") => 'image/png',
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => 'image/webp',
            preg_match('/^(\xEF\xBB\xBF)?\s*(<\?xml|<!--|<!DOCTYPE\s+svg|<svg)/i', $bytes) === 1 && stripos($bytes, '<svg') !== false => 'image/svg+xml',
            default => 'unknown',
        };
    }

    private static function weight(int $bytes): string
    {
        return $bytes >= 1_048_576 ? rtrim(rtrim(number_format($bytes / 1_048_576, 1), '0'), '.').' MB' : number_format((int) ceil($bytes / 1024)).' KB';
    }

    private static function shape(float $ratio): string
    {
        return $ratio >= 1 ? rtrim(rtrim(number_format($ratio, 1), '0'), '.').':1' : '1:'.rtrim(rtrim(number_format(1 / $ratio, 1), '0'), '.');
    }
}
