<?php

declare(strict_types=1);

namespace App\Support\Queue;

use App\Jobs\Ai\AiOutcomeEnrichmentConsumer;
use App\Jobs\Ai\ClassifyInboundMessage;
use App\Jobs\Ai\GenerateTicketSubject;
use App\Jobs\Ai\OcrReceiptConsumer;
use App\Jobs\Ai\TranscribeVoiceConsumer;
use App\Jobs\Automation\AutomationEventConsumer;
use App\Jobs\Conversations\NormalizeInbound;
use App\Jobs\Csat\CsatArmConsumer;
use App\Jobs\Customers\BlockingCascadeConsumer;
use App\Jobs\Customers\CustomerSearchIndexer;
use App\Jobs\Customers\RollupConsumer;
use App\Jobs\Fields\CustomerFieldSeederConsumer;
use App\Jobs\Inbox\ConversationSignalConsumer;
use App\Jobs\Inbox\HealthIndicatorConsumer;
use App\Jobs\Inbox\ListProjectorConsumer;
use App\Jobs\Kb\KbIndexMaintenanceConsumer;
use App\Jobs\Kb\KbSearchIndexer;
use App\Jobs\Kb\KbTranslationStateConsumer;
use App\Jobs\Kb\KnowledgeBaseSeederConsumer;
use App\Jobs\Reports\ReportTouchConsumer;
use App\Jobs\Routing\AssigneeDeactivatedRouter;
use App\Jobs\Routing\AssignmentStatsConsumer;
use App\Jobs\Routing\AvailabilityConsumer;
use App\Jobs\Routing\RescueConsumer;
use App\Jobs\Routing\TicketCreatedRouter;
use App\Jobs\Routing\TicketReopenedRouter;
use App\Jobs\Routing\TicketTransferredRouter;
use App\Jobs\Routing\TicketUnassignedRouter;
use App\Jobs\Sla\SlaLifecycleConsumer;
use App\Jobs\Sms\Consumers\AutomationSmsRequested;
use App\Jobs\Sms\Consumers\RgFlagSmsSuppression;
use App\Jobs\Sms\Consumers\SuppressionSetSms;
use App\Jobs\Sms\Consumers\TicketAssignedSms;
use App\Jobs\Sms\Consumers\TicketClosedSms;
use App\Jobs\Sms\Consumers\TicketCreatedSms;
use App\Jobs\Sms\Consumers\TicketResolvedSms;
use App\Jobs\Telegram\RouteTelegramUpdate;
use App\Jobs\Telegram\WindowReopenConsumer;
use App\Jobs\Tickets\TicketReopenConsumer;
use App\Jobs\Webchat\ChannelHealthConsumer;
use App\Jobs\Webchat\MediaStatePush;
use App\Jobs\Webchat\PreChatConsumer;
use App\Jobs\Webchat\QueuePositionPush;

/**
 * Which jobs go back to their place in the line also when their OWN WORK was cut by a database that went away
 * (ADR 0054): those for which a second run from the start, at any later moment and after a cut at any point, ends
 * like one run. `WHY` says for each what makes it so.
 *
 * Every other job uses one of its tries then, as after any error, and goes behind the others; the next try comes only when the
 * database answers. A new consumer must be put into one of the two lists (JobsWaitForDatabaseTest).
 */
final class SafeToRunAgain
{
    /** @var array<class-string, string> */
    public const WHY = [
        RouteTelegramUpdate::class => 'It hands a message on, and the update has one place in the dedupe store: a second hand-over is dropped. A deletion skips what is deleted, a deep link is stored once, a block or unblock is told once for each update. A change of an account connection is one transaction and finds itself done; only the number behind the "many changes" notice can count it again. A pressed button counts once: when we send the first button, look here again.',
        NormalizeInbound::class => 'The dedupe place belongs to this job and lets it pass again. Row and events are one transaction, found again by the number of the message; what follows the save is made up for (fanOut again). For a company that is suspended for long only a number is kept, and that can count a message again.',
        CsatArmConsumer::class => 'Survey, message and events are one transaction with one key for each resolution.',
        OcrReceiptConsumer::class => 'The text and the mark "read" are the same single write. A second run asks the AI provider again, and pays for it again.',
        TranscribeVoiceConsumer::class => 'The transcript and the mark "done" are the same single write. A second run asks the AI provider again, and pays for it again.',
        KbSearchIndexer::class => 'It writes the whole document again from the rows of now, under a fixed id.',
        CustomerSearchIndexer::class => 'It writes the whole document again from the rows of now, under the id of the customer.',
        ReportTouchConsumer::class => 'It writes down which rows are to be counted again; naming a row twice is naming it once, and the count is made from the rows of now.',
        RollupConsumer::class => 'It counts again from the tickets and messages and never adds.',
        BlockingCascadeConsumer::class => 'One transaction under a lock for each customer: all of it happened, or nothing.',
        CustomerFieldSeederConsumer::class => 'Each field is made complete in one transaction, and one that is there is skipped.',
        ConversationSignalConsumer::class => 'It stores nothing; the signal says only "read again".',
        MediaStatePush::class => 'It stores nothing; the signal says only "read again".',
        RgFlagSmsSuppression::class => 'Each held row changes together with its event; a second run takes those that are still held.',
        SuppressionSetSms::class => 'Each held row changes together with its event; a second run takes those that are still held.',
    ];

    /** The other consumers of ConsumerRegistry: they keep the ordinary tries. @var list<class-string> */
    public const ORDINARY_TRIES = [
        AiOutcomeEnrichmentConsumer::class,
        AssigneeDeactivatedRouter::class,
        AssignmentStatsConsumer::class,
        AutomationEventConsumer::class,
        AutomationSmsRequested::class,
        AvailabilityConsumer::class,
        ChannelHealthConsumer::class,
        ClassifyInboundMessage::class,
        GenerateTicketSubject::class,
        HealthIndicatorConsumer::class,
        KbIndexMaintenanceConsumer::class,
        KbTranslationStateConsumer::class,
        KnowledgeBaseSeederConsumer::class,
        ListProjectorConsumer::class,
        PreChatConsumer::class,
        QueuePositionPush::class,
        RescueConsumer::class,
        SlaLifecycleConsumer::class,
        TicketAssignedSms::class,
        TicketClosedSms::class,
        TicketCreatedRouter::class,
        TicketCreatedSms::class,
        TicketReopenConsumer::class,
        TicketReopenedRouter::class,
        TicketResolvedSms::class,
        TicketTransferredRouter::class,
        TicketUnassignedRouter::class,
        WindowReopenConsumer::class,
    ];

    public static function holds(string $class): bool
    {
        return array_key_exists($class, self::WHY);
    }
}
