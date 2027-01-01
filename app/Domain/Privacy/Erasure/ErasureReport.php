<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Erasure;

use App\Domain\Audit\Reading\SealStates;
use App\Support\Documents\PdfDocument;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;

/**
 * The verification report of an erasure (Doc 17 FR-15, BR-03): what went, what stayed and why,
 * until when backups still hold it, and the audit entries that prove each step.
 *
 * It is written to be handed to the customer or a regulator, so it names no member of staff.
 * The seals are looked up when it is opened: the day of an erasure is sealed after it.
 *
 * @phpstan-import-type Plan from ErasureScope
 *
 * @phpstan-type Report array{reference: string, customer: string, source: string, scope: string, merged_scope: string|null, profiles: int, conversations: int, requested_at: string, approved_at: string, started_at: string, completed_at: string, classes: list<array{class: string, before: int, after: int}>, kept: list<array{key: string, kind: string, count: int|null, text: string}>, hold: array{decided: bool, note: string, at: string, holds: int}|null, backups_expired_by: string, backup_days: int, entries: list<array{id: string, action: string, at: string, day: string, stage: string|null, seal?: string}>}
 */
final class ErasureReport
{
    private const TIME = "to_char(%s AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"')";

    public function __construct(private readonly BackupExpiry $backups, private readonly SealStates $seals, private readonly ErasurePlanner $planner, private readonly TenantContext $context) {}

    /**
     * @param  Plan  $plan  as it was carried out, which can differ from what was reviewed: a hold that
     *                      was decided about later keeps more
     * @return Report
     */
    public function assemble(string $requestId, array $plan): array
    {
        /** @var object{reference: string, customer_id: string, source: string, scope: string, merged_scope: string|null, retained: string|null, hold_decision: string|null, requested_at: string, approved_at: string, started_at: string, completed_at: string} $row */
        $row = DB::table('erasure_requests')->where('id', $requestId)->first(['reference', 'customer_id', 'source', 'scope', 'merged_scope', 'retained', 'hold_decision', ...array_map(
            static fn (string $as, string $sql) => DB::raw(sprintf(self::TIME, $sql)." AS {$as}"), ['requested_at', 'approved_at', 'started_at', 'completed_at'], ['requested_at', 'decided_at', 'started_at', 'clock_timestamp()'])]);

        $classes = [];
        /** @var list<object{before_counts: string|null, after_counts: string|null}> $stages */
        $stages = DB::table('erasure_stages')->where('erasure_request_id', $requestId)->orderBy('position')->get(['before_counts', 'after_counts'])->all();
        foreach ($stages as $stage) {
            /** @var array<string, int> $after */
            $after = json_decode($stage->after_counts ?? '{}', true);
            /** @var array<string, int> $before */
            $before = json_decode($stage->before_counts ?? '{}', true);
            foreach ($before as $class => $count) {
                $classes[$class] = ['class' => $class, 'before' => ($classes[$class]['before'] ?? 0) + $count, 'after' => ($classes[$class]['after'] ?? 0) + ($after[$class] ?? 0)];
            }
        }
        /** @var array{note?: string, at?: string, holds?: list<mixed>}|null $hold */
        $hold = $row->hold_decision === null ? null : json_decode($row->hold_decision, true);

        return [
            'reference' => $row->reference, 'customer' => 'C-'.strtoupper(substr($row->customer_id, -8)), 'source' => $row->source, 'scope' => $row->scope,
            'merged_scope' => count($plan['customers']) === 1 && $row->merged_scope === 'record_only' ? 'record_only' : null, 'profiles' => count($plan['customers']), 'conversations' => count($plan['conversations']),
            'requested_at' => $row->requested_at, 'approved_at' => $row->approved_at, 'started_at' => $row->started_at, 'completed_at' => $row->completed_at,
            'classes' => array_values($classes), 'kept' => $this->planner->kept($plan, $row->retained),
            'hold' => $hold === null ? null : ['decided' => true, 'note' => $hold['note'] ?? '', 'at' => $hold['at'] ?? '', 'holds' => count($hold['holds'] ?? [])],
            'backups_expired_by' => $this->backups->fullyExpiredBy(CarbonImmutable::parse($row->completed_at))->toDateString(), 'backup_days' => $this->backups->days(),
            'entries' => [], // read when it is opened, with their seals
        ];
    }

    /**
     * @param  Report  $report
     * @return Report the report with every entry of the erasure and the seal of its day
     */
    public function withEntries(string $requestId, array $report): array
    {
        /** @var list<object{id: string, action: string, at: string, day: string, stage: string|null}> $rows */
        $rows = DB::table('audit_log')->where('entity', 'erasure_request')->where('entity_id', $requestId)->where('action_key', '<>', 'erasure.report_downloaded')->orderBy('occurred_at')->orderBy('id')->limit(200)
            ->get(['id', 'action_key AS action', DB::raw(sprintf(self::TIME, 'occurred_at').' AS at'), DB::raw("(occurred_at AT TIME ZONE 'UTC')::date::text AS day"), DB::raw("payload->>'stage' AS stage")])->all();
        $states = $this->seals->of(array_values(array_unique(array_column($rows, 'day'))));

        return ['entries' => array_map(static fn (object $r): array => ['id' => $r->id, 'action' => $r->action, 'at' => $r->at, 'day' => $r->day, 'stage' => $r->stage, 'seal' => $states[$r->day]['state'] ?? 'pending'], $rows)] + $report;
    }

    /**
     * The document, in the company's language, with an English annex when that is another one and
     * it is asked for (section 14).
     *
     * @param  Report  $report  with its entries
     */
    public function html(array $report, bool $annex): string
    {
        $language = DB::table('tenants')->where('id', $this->context->tenantId())->value('default_language_code');
        $language = in_array($language, ['en', 'am'], true) ? $language : 'en';
        $company = DB::table('tenants')->where('id', $this->context->tenantId())->value('name');
        $now = App::getLocale();
        try {
            App::setLocale($language);
            $title = (string) __('privacy.report.title', ['reference' => $report['reference']]);
            $body = $this->body($report, is_string($company) ? $company : '');
            if ($annex && $language !== 'en') {
                App::setLocale('en');
                $body .= '<div lang="en"><h1>'.e((string) __('privacy.report.annex')).'</h1>'.$this->body($report, is_string($company) ? $company : '').'</div>';
                App::setLocale($language);
            }

            return PdfDocument::html($title, $body, $language, (string) __('privacy.report.mark', ['reference' => $report['reference'], 'at' => self::time($report['completed_at'])]));
        } finally {
            App::setLocale($now);
        }
    }

    /** @param Report $report */
    private function body(array $report, string $company): string
    {
        $t = self::say(...);
        /** @var array<string, string> $phrases */
        $phrases = (array) __('audit_actions');
        $facts = [
            [$t('company'), $company], [$t('customer'), $report['customer']], [$t('source'), (string) __('privacy.source.'.$report['source'])],
            [$t('scope'), (string) __('privacy.scope.'.($report['merged_scope'] ?? $report['scope']))], [$t('requested'), self::time($report['requested_at'])], [$t('approved'), self::time($report['approved_at']).' · '.$t('second_person')],
            [$t('finished'), self::time($report['completed_at'])],
        ];
        $html = '<p>'.e($t('lead')).'</p>'.PdfDocument::table([$t('what'), $t('value')], $facts);
        $html .= '<h2>'.e($t('erased')).'</h2><p>'.e($t('erased_lead')).'</p>'.PdfDocument::table([$t('class'), $t('before'), $t('after')], array_map(static fn (array $c): array => [(string) __('privacy.class.'.$c['class']), $c['before'], $c['after']], $report['classes']));
        $html .= '<h2>'.e($t('kept')).'</h2><p>'.e($t('kept_lead')).'</p>'.PdfDocument::table([$t('class'), $t('count'), $t('why')], array_map(static fn (array $k): array => [(string) __('privacy.kept.'.$k['key'].'.title'), $k['count'] ?? '–', self::reason($k)], $report['kept']));
        if ($report['hold'] !== null) {
            $html .= '<h2>'.e($t('hold')).'</h2><p>'.e($t('hold_body', ['count' => $report['hold']['holds'], 'at' => self::time($report['hold']['at'])])).'</p><p>'.e($report['hold']['note']).'</p>';
        }
        $html .= '<h2>'.e($t('backups')).'</h2><p>'.e($t('backups_body', ['day' => $report['backups_expired_by'], 'days' => $report['backup_days']])).'</p>';
        $html .= '<h2>'.e($t('proof')).'</h2><p>'.e($t('proof_lead')).'</p>'.PdfDocument::table([$t('time'), $t('step'), $t('entry'), $t('seal')],
            array_map(static fn (array $e): array => [self::time($e['at']), ($phrases[$e['action']] ?? $e['action']).($e['stage'] === null ? '' : ': '.__('privacy.stage.'.$e['stage'])), $e['id'], $t('seal_'.($e['seal'] ?? 'pending'))], $report['entries']));

        return $html;
    }

    /**
     * A reason nobody changed is said in the language of the page; one in somebody's words stays.
     *
     * @param  array{key: string, text: string}  $kept
     */
    private static function reason(array $kept): string
    {
        $key = 'privacy.kept.'.$kept['key'].'.reason';

        return in_array($kept['text'], [__($key, [], 'en'), __($key, [], 'am')], true) ? (string) __($key) : $kept['text'];
    }

    /** @param array<string, string|int> $values */
    private static function say(string $key, array $values = []): string
    {
        return (string) __('privacy.report.'.$key, $values);
    }

    private static function time(string $at): string
    {
        return $at === '' ? '–' : str_replace(['T', 'Z'], [' ', ' UTC'], $at);
    }
}
