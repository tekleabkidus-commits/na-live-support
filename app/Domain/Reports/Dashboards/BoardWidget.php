<?php

declare(strict_types=1);

namespace App\Domain\Reports\Dashboards;

use App\Domain\Reports\Query\PanelSpec;
use App\Domain\Reports\Support\Cast;
use InvalidArgumentException;

/**
 * One widget on the 12-column grid (FR-13): where it stands and what it shows. Columns and rows count from 0. What it shows
 * is a PanelSpec, the shape the report pages use too; this class only knows the place.
 */
final readonly class BoardWidget
{
    /** @param array<string, mixed> $spec as it was written down; read() judges it, never this class */
    public function __construct(
        public string $id,
        public int $x,
        public int $y,
        public int $w,
        public int $h,
        public array $spec,
    ) {}

    /** @param array<string, mixed> $input */
    public static function from(array $input): self
    {
        return new self(
            Cast::str($input['id'] ?? null) ?? '',
            self::whole($input['x'] ?? null),
            self::whole($input['y'] ?? null),
            self::whole($input['w'] ?? null),
            self::whole($input['h'] ?? null),
            Cast::map($input['spec'] ?? null),
        );
    }

    /** @throws InvalidArgumentException when a filter is written that no number knows */
    public function panel(): PanelSpec
    {
        return PanelSpec::read($this->spec);
    }

    public function overlaps(self $other): bool
    {
        return $this->x < $other->x + $other->w && $other->x < $this->x + $this->w
            && $this->y < $other->y + $other->h && $other->y < $this->y + $this->h;
    }

    /** @return array{id: string, x: int, y: int, w: int, h: int, spec: array<string, mixed>} */
    public function toArray(): array
    {
        return ['id' => $this->id, 'x' => $this->x, 'y' => $this->y, 'w' => $this->w, 'h' => $this->h, 'spec' => $this->spec];
    }

    /** Something that is no whole number is no place on the grid: -1 is refused by the layout rules. */
    private static function whole(mixed $value): int
    {
        return is_int($value) ? $value : -1;
    }
}
