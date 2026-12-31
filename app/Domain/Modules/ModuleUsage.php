<?php

declare(strict_types=1);

namespace App\Domain\Modules;

use App\Domain\Translations\Languages;
use App\Domain\Translations\ShippedTexts;
use App\Support\Tenancy\TenantContext;
use App\Support\Values\Scalar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * The live figure on every module card (Doc 16 FR-11; B6-S13 L02): the number that decides
 * whether somebody flips a switch at two in the morning.
 *
 * Counted from the tables themselves, at most once a minute for a company, each module by
 * itself and with a short leash: a figure that cannot be counted now is replaced by the last
 * one with its age, never by a blank (the design's own answer to its open question). Doc 15's
 * realtime tier can take the place of these queries without a change to the screen.
 */
final class ModuleUsage
{
    private const FRESH_SECONDS = 60;

    private const KEEP_SECONDS = 604800;

    private const LEASH_MS = 1500;

    public function __construct(private readonly TenantContext $context) {}

    /** @return array<string, array{figures: array<string, int|float>, at: int, stale: bool}> per module; a module with no figure yet is not in the list */
    public function all(): array
    {
        $held = $this->held();
        $now = time();
        $out = [];
        $changed = false;
        foreach ($this->queries() as $module => $query) {
            $known = $held[$module] ?? null;
            if ($known !== null && $now - $known['at'] < self::FRESH_SECONDS) {
                $out[$module] = $known + ['stale' => false];

                continue;
            }
            try {
                $figures = DB::transaction(static function () use ($query): array {
                    DB::statement('SET LOCAL statement_timeout = '.self::LEASH_MS);
                    $figures = $query();
                    // Inside a caller's transaction SET LOCAL outlives this block: give the time back.
                    DB::statement('SET LOCAL statement_timeout = DEFAULT');

                    return $figures;
                });
                $held[$module] = ['figures' => $figures, 'at' => $now];
                $out[$module] = $held[$module] + ['stale' => false];
                $changed = true;
            } catch (Throwable $e) {
                Log::warning('a module figure could not be counted', ['metric' => 'flags.usage_unavailable', 'module' => $module, 'exception' => $e::class]);
                if ($known !== null) {
                    $out[$module] = $known + ['stale' => true];
                }
            }
        }
        if ($changed) {
            $this->keep($held);
        }

        return $out;
    }

    /** @return array<string, int|float> */
    public function of(string $module): array
    {
        return $this->all()[$module]['figures'] ?? [];
    }

    public function staff(): int
    {
        return DB::table('users')->whereNull('disabled_at')->whereNull('service_account_at')->count();
    }

    /** Conversations of one channel, or of all, whose ticket is not finished. */
    public function openConversations(?string $channel = null): int
    {
        return DB::table('conversations')->whereNotNull('open_ticket_id')->when($channel !== null, static fn ($q) => $q->where('channel', $channel))->count();
    }

    /** @return array<string, callable(): array<string, int|float>> */
    private function queries(): array
    {
        return [
            'telegram.enabled' => fn (): array => [
                'bots' => DB::table('telegram_bots')->where('status', 'active')->count(),
                'per_day' => $this->conversationsPerDay('telegram'),
            ],
            'livechat.enabled' => fn (): array => [
                'widgets' => DB::table('widgets')->whereNull('deleted_at')->count(),
                'per_day' => $this->conversationsPerDay('webchat'),
            ],
            'sms.enabled' => static fn (): array => [
                'per_day' => self::perDay(DB::table('sms_messages')->where('is_test', false)->whereRaw("queued_at > clock_timestamp() - interval '7 days'")->count()),
                'segments' => (int) DB::table('sms_messages')->where('is_test', false)->whereNotNull('sent_at')->whereRaw("sent_at >= date_trunc('month', clock_timestamp())")->sum('segments'),
                'unsent' => DB::table('sms_messages')->whereIn('state', ['queued', 'held'])->count(),
            ],
            'ai_chatbot.enabled' => static function (): array {
                /** @var object{n: int|string, ai: int|string}|null $row */
                $row = DB::selectOne(<<<'SQL'
                    SELECT count(*) AS n, count(*) FILTER (WHERE EXISTS (
                        SELECT 1 FROM messages m WHERE m.id = t.first_response_message_id AND m.author_type = 'ai'
                    )) AS ai
                    FROM tickets t WHERE t.first_response_at > clock_timestamp() - interval '7 days'
                    SQL);
                $all = (int) ($row->n ?? 0);
                $ai = (int) ($row->ai ?? 0);

                return ['share' => $all === 0 ? 0 : (int) round(100 * $ai / $all), 'per_day' => self::perDay($ai)];
            },
            'ai_copilot.enabled' => static fn (): array => [
                'week' => DB::table('ai_decisions')->where('surface', 'copilot')->whereRaw("created_at > clock_timestamp() - interval '7 days'")->count(),
            ],
            'kb.enabled' => static fn (): array => ['articles' => DB::table('kb_articles')->whereNull('deleted_at')->count()],
            'voice.enabled' => static fn (): array => [
                'per_day' => self::perDay(DB::table('messages')->where('kind', 'voice')->whereRaw("created_at > clock_timestamp() - interval '7 days'")->count()),
            ],
            'uploads.enabled' => static fn (): array => [
                'per_day' => self::perDay(DB::table('messages')->whereIn('kind', ['photo', 'document', 'video', 'audio'])->whereRaw("created_at > clock_timestamp() - interval '7 days'")->count()),
                'gb' => round(Scalar::number(DB::table('tenant_quota_usage')->where('quota', 'storage_gb')->orderByDesc('window_start')->value('used')) / 1073741824, 1),
            ],
            'translation.enabled' => static fn (): array => [
                'missing' => array_sum(array_map(app(ShippedTexts::class)->missingIn(...), app(Languages::class)->enabled())),
            ],
            'surveys.enabled' => static fn (): array => [
                'sent' => DB::table('surveys')->count(),
                'answers' => DB::table('survey_responses')->whereRaw("created_at > clock_timestamp() - interval '30 days'")->count(),
            ],
            'sla.enabled' => static fn (): array => ['policies' => DB::table('sla_policies')->where('active', true)->count()],
            'automation.enabled' => static fn (): array => [
                'rules' => DB::table('automation_rules')->where('active', true)->count(),
                'per_day' => self::perDay(DB::table('automation_rule_executions')->where('matched', true)->whereRaw("executed_at > clock_timestamp() - interval '7 days'")->count()),
            ],
        ];
    }

    private function conversationsPerDay(string $channel): int
    {
        /** @var object{n: int|string}|null $row */
        $row = DB::selectOne(<<<'SQL'
            SELECT count(DISTINCT (m.conversation_id, date(m.created_at))) AS n
            FROM messages m JOIN conversations c ON c.id = m.conversation_id
            WHERE m.direction = 'in' AND c.channel = ? AND m.created_at > clock_timestamp() - interval '7 days'
            SQL, [$channel]);

        return self::perDay((int) ($row->n ?? 0));
    }

    private static function perDay(int $week): int
    {
        return (int) round($week / 7);
    }

    /** @return array<string, array{figures: array<string, int|float>, at: int}> */
    private function held(): array
    {
        try {
            $raw = Redis::connection('volatile')->get($this->key());
        } catch (Throwable) {
            return [];
        }
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        /** @var array<string, array{figures: array<string, int|float>, at: int}> */
        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, array{figures: array<string, int|float>, at: int}> $held */
    private function keep(array $held): void
    {
        try {
            Redis::connection('volatile')->setex($this->key(), self::KEEP_SECONDS, json_encode($held, JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            // The next question counts again.
        }
    }

    private function key(): string
    {
        return sprintf('t:%s:modules:usage', $this->context->tenantId());
    }
}
