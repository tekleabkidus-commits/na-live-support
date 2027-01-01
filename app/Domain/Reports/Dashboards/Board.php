<?php

declare(strict_types=1);

namespace App\Domain\Reports\Dashboards;

use App\Domain\Reports\Query\ReportAsk;
use App\Domain\Reports\Support\Cast;
use InvalidArgumentException;

/** A dashboard as it is stored (FR-13). It holds no number: every viewer's are read for that viewer (FR-15). */
final readonly class Board
{
    public const SHARING = ['private', 'team', 'tenant'];

    /**
     * @param  list<BoardWidget>  $widgets
     * @param  list<string>  $teamIds
     * @param  array<string, mixed>  $ask  the range and comparison it opens with
     */
    public function __construct(
        public string $id,
        public string $ownerId,
        public string $ownerName,
        public string $name,
        public array $widgets,
        public string $sharing,
        public array $teamIds,
        public TvConfig $tv,
        public array $ask,
        public int $version,
        public string $updatedAt,
    ) {}

    /** @param object{id: string, owner_id: string, owner_name: ?string, name: string, widgets: string, sharing: string, team_ids: string, tv: string, version: int|string, updated_at: string} $row */
    public static function fromRow(object $row): self
    {
        $decoded = json_decode($row->widgets, true);
        $widgets = [];
        foreach (is_array($decoded) ? $decoded : [] as $widget) {
            $widgets[] = BoardWidget::from(Cast::map($widget));
        }
        $tv = Cast::map($row->tv);

        return new self($row->id, $row->owner_id, $row->owner_name ?? '', $row->name, $widgets, $row->sharing, Cast::pgArray($row->team_ids),
            TvConfig::from($tv), Cast::map($tv['ask'] ?? null), (int) $row->version, (new \DateTimeImmutable($row->updated_at))->format(DATE_ATOM));
    }

    /** What it opens with; a range that can no longer be read opens as the last seven days. */
    public function opening(): ReportAsk
    {
        try {
            return ReportAsk::from(array_intersect_key($this->ask, array_flip(['preset', 'from', 'to', 'compare'])) + ['preset' => 'last_7_days', 'compare' => 'none']);
        } catch (InvalidArgumentException) {
            return ReportAsk::from(['preset' => 'last_7_days']);
        }
    }

    public function widget(string $id): ?BoardWidget
    {
        foreach ($this->widgets as $widget) {
            if ($widget->id === $id) {
                return $widget;
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    public function widgetArrays(): array
    {
        return array_map(static fn (BoardWidget $widget): array => $widget->toArray(), $this->widgets);
    }
}
