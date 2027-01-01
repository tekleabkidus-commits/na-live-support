<?php

declare(strict_types=1);

namespace App\Domain\Settings\Transfer\Areas;

use App\Domain\Branding\Assets\BrandAssets;
use App\Domain\Branding\BrandingRefused;
use App\Domain\Branding\DraftDesk;
use App\Domain\Branding\ThemePayload;
use App\Domain\Branding\ThemeStore;
use App\Domain\Branding\ThemeWords;
use App\Domain\Settings\Transfer\Area;
use App\Domain\Settings\Transfer\RowRefused;
use App\Domain\Settings\Transfer\Say;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Values\Scalar;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;

/**
 * The look. It goes into the draft and no further: nobody's customers see a look that nobody here
 * has seen before (BR-03), and publishing has its own checks and its own page.
 */
final class LookArea implements Area
{
    use Say;

    /** field => the kind of picture it takes */
    private const PICTURES = ['logo_light' => 'logo_light', 'logo_dark' => 'logo_dark', 'favicon' => 'favicon', 'login.image' => 'login_background'];

    public function __construct(
        private readonly DraftDesk $desk,
        private readonly ThemeStore $themes,
        private readonly BrandAssets $pictures,
        private readonly AuditLogger $audit,
    ) {}

    public function right(): string
    {
        return 'branding.edit';
    }

    public function items(array $content): array
    {
        return $content['look']['fields'];
    }

    public function look(string $key, mixed $now, mixed $incoming, array $file): array
    {
        if (! isset(self::PICTURES[$key])) {
            try {
                ThemePayload::with($this->themes->live()['payload'], $key, $incoming);
            } catch (InvalidArgumentException $refused) {
                return self::blocked('invalid', ['sentence' => (string) __('branding.refusal.'.$refused->getMessage(), ['field' => ThemeWords::field($key)])]);
            }
        }

        return str_starts_with($key, 'senders.') && str_ends_with($key, '.address') && $incoming !== '' ? self::warn('sender') : self::ready();
    }

    public function apply(string $key, mixed $value, array $facts, User $by): void
    {
        $old = ThemePayload::fields($this->themes->draft() ?? $this->themes->live()['payload'])[$key] ?? null;
        try {
            $new = isset(self::PICTURES[$key]) && is_array($value) ? $this->take(self::PICTURES[$key], $value, $by) : $value;
            $this->desk->save([$key => $new], $by);
        } catch (BrandingRefused $refused) {
            throw new RowRefused($refused->sentence(), previous: $refused);
        }
        $this->audit->record('branding.draft_imported', 'theme', null, AuditActor::Staff, ['field' => $key, 'old_value' => $old, 'new_value' => $new], actorId: $by->identifier());
    }

    public function group(string $key): string
    {
        return 'branding';
    }

    public function label(string $key): string
    {
        return ThemeWords::field($key).(str_ends_with($key, '.address') && str_starts_with($key, 'senders.') ? ' @' : '');
    }

    public function say(string $key, mixed $value): string
    {
        return match (true) {
            $key === 'links' && is_array($value) => self::short(implode(', ', array_map(static fn (mixed $link): string => is_array($link) ? Scalar::text($link['url'] ?? '') : '', $value))),
            is_array($value) => self::short(Scalar::text($value['name'] ?? '')),
            default => self::short(Scalar::text($value)),
        };
    }

    /**
     * The picture goes through the same door as one from somebody's computer: cleaned, measured and scanned again.
     *
     * @param  array<array-key, mixed>  $picture
     */
    private function take(string $kind, array $picture, User $by): string
    {
        $asset = self::asFile($picture['name'] ?? '', $picture['data'] ?? '', fn (UploadedFile $file): array => $this->pictures->take($kind, $file, $by->identifier()));
        if (is_string($picture['pixels'] ?? null)) {
            self::asFile('pixels.png', $picture['pixels'], fn (UploadedFile $file): bool => $this->pictures->takePixels($asset['id'], $file, $by->identifier()));
        }

        return $asset['id'];
    }

    /**
     * @template T
     *
     * @param  callable(UploadedFile): T  $take
     * @return T
     */
    private static function asFile(mixed $name, mixed $data, callable $take): mixed
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'look');
        try {
            file_put_contents($path, (string) base64_decode(Scalar::text($data), true));

            return $take(new UploadedFile($path, Scalar::text($name), test: true));
        } finally {
            unlink($path);
        }
    }
}
