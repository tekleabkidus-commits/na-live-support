<?php

declare(strict_types=1);

namespace App\Domain\Settings\Transfer\Areas;

use App\Domain\Settings\Consequences;
use App\Domain\Settings\SettingsCatalog;
use App\Domain\Settings\SettingsWriter;
use App\Domain\Settings\SettingValue;
use App\Domain\Settings\Transfer\Area;
use App\Domain\Settings\Transfer\Configuration;
use App\Domain\Settings\Transfer\RowRefused;
use App\Domain\Settings\Transfer\Say;
use App\Models\User;
use App\Support\Settings\SettingsRegistry;
use App\Support\Tenancy\TenantContext;
use App\Support\Values\Scalar;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Every value of the settings pages. */
final class SettingsArea implements Area
{
    use Say;

    public function __construct(
        private readonly SettingsRegistry $registry,
        private readonly SettingsCatalog $catalog,
        private readonly SettingsWriter $writer,
        private readonly SettingValue $words,
        private readonly Configuration $configuration,
        private readonly Consequences $consequences,
        private readonly TenantContext $context,
    ) {}

    public function right(): string
    {
        return 'settings.edit';
    }

    public function items(array $content): array
    {
        return $content['settings'];
    }

    public function look(string $key, mixed $now, mixed $incoming, array $file): array
    {
        if (! $this->registry->has($key)) {
            return self::blocked('unknown');
        }
        $row = $this->catalog->find($key);
        if ($row['type'] === 'encrypted-string') {
            return self::blocked('secret');
        }
        if (! $this->configuration->travels($key)) {
            return self::blocked('held');
        }
        if (self::isNamed($incoming)) {
            $name = Scalar::text($incoming['named']);
            $comes = $row['control'] === 'calendar' && in_array($name, array_column($file['calendars'], 'name'), true);

            return $comes || $this->idOf($row['control'], $name) !== null ? self::ready() : self::blocked('not_here', ['name' => $name]);
        }
        try {
            $this->registry->validate($key, $incoming);
        } catch (ValidationException) {
            return self::blocked('invalid', ['sentence' => $this->words->refusal($row, $incoming)]);
        }
        if ($key === 'tenant.company_name' && $file['workspace_id'] !== $this->context->tenantId()) {
            return self::warn('other_name');
        }
        $panel = $row['consequence'] === null ? null : $this->consequences->of($row['consequence'], $now, $incoming);
        $warns = array_values(array_filter($panel['lines'] ?? [], static fn (array $line): bool => $line['tone'] === 'warn'));

        return $warns === [] && $row['typed'] === null ? self::ready() : self::warn('consequence', ['sentence' => $warns[0]['text'] ?? $panel['title'] ?? '']);
    }

    public function apply(string $key, mixed $value, array $facts, User $by): void
    {
        if (self::isNamed($value)) {
            $value = $this->idOf($this->catalog->find($key)['control'], Scalar::text($value['named'])) ?? throw new RowRefused((string) __('transfer.why.not_here', ['name' => Scalar::text($value['named'])]));
        }
        // A second person, where one is needed, has agreed to the whole list before it runs.
        $result = $this->writer->saveNow($key, $value, $by);
        if ($result['state'] !== 'saved' && $result['state'] !== 'same') {
            throw new RowRefused($result['message'] ?? (string) __('settings.shell.failed'));
        }
    }

    public function group(string $key): string
    {
        return $this->registry->has($key) ? $this->catalog->find($key)['group'] : 'general';
    }

    public function label(string $key): string
    {
        return $this->registry->has($key) ? (string) __("setting.{$key}.label") : $key;
    }

    public function say(string $key, mixed $value): string
    {
        if (self::isNamed($value)) {
            return self::short(Scalar::text($value['named']));
        }

        return $this->registry->has($key) ? self::short($this->words->say($this->catalog->find($key), $value)) : self::short(Scalar::text($value));
    }

    /** @phpstan-assert-if-true array{named: mixed} $value */
    private static function isNamed(mixed $value): bool
    {
        return is_array($value) && array_keys($value) === ['named'];
    }

    private function idOf(string $control, string $name): ?string
    {
        $table = Configuration::POINTS_AT[$control] ?? null;
        $id = $table === null ? null : DB::table($table)->where('name', $name)->orderBy('id')->value('id');

        return is_string($id) ? $id : null;
    }
}
