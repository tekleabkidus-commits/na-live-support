<?php

declare(strict_types=1);

namespace App\Domain\Reports\Sources;

use InvalidArgumentException;

/** The kinds of objects numbers are counted from, by the word in report_touches.source_type. */
final class FactSources
{
    /** @var array<string, class-string<FactSource>> */
    public const MAP = [
        TicketFacts::TYPE => TicketFacts::class,
        MessageFacts::TYPE => MessageFacts::class,
        ChatDayFacts::TYPE => ChatDayFacts::class,
        AiContactFacts::TYPE => AiContactFacts::class,
        AiDecisionFacts::TYPE => AiDecisionFacts::class,
        SurveyFacts::TYPE => SurveyFacts::class,
        SmsFactSource::TYPE => SmsFactSource::class,
        EventFacts::TYPE => EventFacts::class,
        ArticleVoteFacts::TYPE => ArticleVoteFacts::class,
        ActivityFacts::TYPE => ActivityFacts::class,
        LineDayFacts::TYPE => LineDayFacts::class,
        WidgetDayFacts::TYPE => WidgetDayFacts::class,
        PlatformDayFacts::TYPE => PlatformDayFacts::class,
        TokenFacts::TYPE => TokenFacts::class,
    ];

    /** @var array<string, FactSource> */
    private array $made = [];

    public function __construct(private readonly EventTime $time) {}

    public function get(string $type): FactSource
    {
        $class = self::MAP[$type] ?? throw new InvalidArgumentException(sprintf('no report source is called "%s"', $type));

        return $this->made[$type] ??= app()->make($class, ['time' => $this->time]);
    }

    /** What was remembered belongs to one run: the next one reads the truth again. */
    public function forget(): void
    {
        $this->time->forget();
        $this->made = [];
    }
}
