<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use Illuminate\Support\Facades\DB;

/** Is the audit log whole, linked and sealed, and does no approved erasure stand still? (Doc 17 FS-01 to FS-04, NFR-02; Doc 18 FR-20.) Reads only. */
final class AuditChecks
{
    /** @return list<Check> */
    public function all(): array
    {
        return [
            new Check('audit log proof', $this->proof(...), 'Could not read the checks of the audit log.'),
            new Check('audit log seals', $this->seals(...), 'Could not read the seals of the audit log.'),
            new Check('erasures', $this->erasures(...), 'Could not read the erasure requests.'),
        ];
    }

    /** A break stays a problem until a later check of the same day says that it is fine. */
    private function proof(): string
    {
        /** @var object{broken: int, newest: int|null, checked: string|null} $row */
        $row = $this->row("
            SELECT count(DISTINCT v.tenant_id) FILTER (WHERE v.status = 'mismatch' AND EXISTS (
                       SELECT 1 FROM jsonb_object_keys(v.report->'breaks') AS b (day) WHERE NOT EXISTS (
                           SELECT 1 FROM audit_verifications later WHERE later.tenant_id = v.tenant_id AND later.checked_at > v.checked_at AND later.report->'days'->>b.day = 'ok'))) AS broken,
                   extract(epoch FROM max(v.checked_at) FILTER (WHERE v.status = 'mismatch'))::int AS newest,
                   max(v.checked_at)::text AS checked
              FROM audit_verifications v");
        if ($row->broken > 0) {
            throw Finding::problem(
                "The audit log of {$row->broken} company(ies) does not match its seals: an entry was changed or lost. Open docs/runbooks/audit-mismatch.md first and restore nothing before that.",
                $row->newest ?? 0,
                "የ{$row->broken} ድርጅት የኦዲት መዝገብ ከማኅተሙ ጋር አይመሳሰልም፦ መዝገብ ተቀይሯል ወይም ጠፍቷል። መጀመሪያ docs/runbooks/audit-mismatch.md ይክፈቱ።",
            );
        }

        return $row->checked === null ? 'not checked yet; the first check is tonight' : 'the last checks found no change';
    }

    /** FS-03: an erasure that stopped half way is a duty that nobody fulfils until a person goes on with it. */
    private function erasures(): string
    {
        /** @var object{stopped: int, silent: int, latest: int|null} $row */
        $row = $this->row("
            SELECT count(*) FILTER (WHERE status = 'failed') AS stopped, count(*) FILTER (WHERE status IN ('approved', 'running') AND progress_at < now() - interval '1 hour') AS silent,
                   extract(epoch FROM max(progress_at))::int AS latest
              FROM erasure_requests WHERE status IN ('approved', 'running', 'failed')");
        if ($row->stopped + $row->silent > 0) {
            $all = $row->stopped + $row->silent;
            throw Finding::problem(
                "{$all} approved erasure(s) of customer data stopped before the end. Open Backoffice, Privacy requests: the page of the request says why and has the button to go on.",
                $row->latest ?? 0,
                "የጸደቀ {$all} የደንበኛ መረጃ ስረዛ ሳይጨርስ ቆሟል። በቢሮ ገጹ \"የግላዊነት ጥያቄዎች\" ይክፈቱ፦ የጥያቄው ገጽ ምክንያቱን ይናገራል፣ ለመቀጠልም ቁልፍ አለው።",
            );
        }

        return 'none stands still';
    }

    private function seals(): string
    {
        /** @var object{waiting: int, minutes: int, unsealed: int, anchors: int} $row */
        $row = $this->row("
            SELECT (SELECT count(*) FROM audit_chain_pending) AS waiting,
                   (SELECT coalesce(extract(epoch FROM now() - min(occurred_at)) / 60, 0)::int FROM audit_chain_pending WHERE NOT adopted) AS minutes,
                   (SELECT count(*) FROM tenants t WHERE t.created_at < date_trunc('day', now() AT TIME ZONE 'UTC') AT TIME ZONE 'UTC'
                       AND NOT EXISTS (SELECT 1 FROM audit_day_seals s WHERE s.tenant_id = t.id AND s.day = (now() AT TIME ZONE 'UTC')::date - 1)) AS unsealed,
                   (SELECT count(*) FROM audit_anchors WHERE status = 'waiting' AND created_at < now() - interval '1 day') AS anchors");
        $sinceMidnight = (int) now('UTC')->startOfDay()->diffInMinutes(now('UTC'));
        if ($row->minutes > 10) {
            throw Finding::problem("{$row->waiting} audit entries wait to be linked, the oldest for {$row->minutes} minutes. Nothing is lost. Is a worker running for the queue \"audit\"?", amharic: "{$row->waiting} የኦዲት መዝገቦች ከ{$row->minutes} ደቂቃ በላይ እየጠበቁ ነው። ምንም አልጠፋም። የ\"audit\" ወረፋ ሠራተኛ እየሠራ ነው?");
        }
        if ($row->unsealed > 0 && $sinceMidnight > 60) {
            throw Finding::problem("Yesterday's audit log is not sealed for {$row->unsealed} company(ies). Is a worker running for the queue \"audit\"?", amharic: "የትናንቱ የኦዲት መዝገብ ለ{$row->unsealed} ድርጅት አልታሸገም። የ\"audit\" ወረፋ ሠራተኛ እየሠራ ነው?");
        }
        if ($row->anchors > 0) {
            throw Finding::warning("{$row->anchors} daily seal(s) have waited more than a day for the outside anchor. The seals here are valid; see docs/runbooks/audit-anchoring.md.");
        }

        return 'linked and sealed';
    }

    private function row(string $sql): object
    {
        $row = PlatformConnection::run(PlatformActor::ReconciliationJob, 'ops:doctor reads the state of the audit log', static fn (): mixed => DB::connection(PlatformConnection::NAME)->selectOne($sql));

        return is_object($row) ? $row : throw Finding::unclear('The database gave no answer about the audit log.');
    }
}
