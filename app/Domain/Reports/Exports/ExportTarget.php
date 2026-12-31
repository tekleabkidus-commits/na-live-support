<?php

declare(strict_types=1);

namespace App\Domain\Reports\Exports;

use App\Domain\Reports\Pages\ReportBook;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Domain\Reports\Support\Cast;

/** What a file is made of: a report page, a dashboard, or the full list behind one number (FR-16, EC-07). Stored as "kind:key". */
final readonly class ExportTarget
{
    private function __construct(public string $kind, public string $key, public string $side = 'value') {}

    /** @param array<string, mixed> $input {kind, key, side?} */
    public static function from(array $input): self
    {
        $kind = Cast::str($input['kind'] ?? null) ?? '';
        $key = Cast::str($input['key'] ?? null) ?? '';
        $side = Cast::str($input['side'] ?? null) ?? 'value';
        $known = match ($kind) {
            'report' => ReportBook::has($key),
            'dashboard' => preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $key) === 1,
            'list' => app(MetricRegistry::class)->has($key) && in_array($side, ['value', 'of', 'per'], true) && ! app(MetricRegistry::class)->get($key)->live(),
            default => false,
        };
        if (! $known) {
            throw new ExportRefused(ExportRefused::INVALID, 'there is nothing like that to export');
        }

        return new self($kind, $key, $kind === 'list' ? $side : 'value');
    }

    public static function read(string $stored): self
    {
        $parts = explode(':', $stored, 3);

        return self::from(['kind' => $parts[0], 'key' => $parts[1] ?? '', 'side' => $parts[2] ?? 'value']);
    }

    public function stored(): string
    {
        return $this->kind.':'.$this->key.($this->kind === 'list' ? ':'.$this->side : '');
    }

    public function dashboardId(): ?string
    {
        return $this->kind === 'dashboard' ? $this->key : null;
    }

    /** @return array{kind: string, key: string, side: string} */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'key' => $this->key, 'side' => $this->side];
    }
}
