<?php

declare(strict_types=1);

namespace App\Domain\Audit\Reading;

use App\Domain\Audit\Registry\AuditMatrix;
use App\Models\User;
use App\Support\Rbac\CapabilityMapProvider;

/** What one person may see of the audit log, asked fresh on every request (Doc 17 FR-06, EC-08). */
final readonly class Reader
{
    private function __construct(
        public User $user,
        /** Everything, also high-visibility entries (audit.view). */
        public bool $all,
        /** Entries about responsible gaming exist for this person (customers.rg_flag.view as well). */
        public bool $rg,
        public bool $export,
        /** May see customers' names (customers.view). */
        public bool $names,
    ) {}

    public static function of(User $user): self
    {
        $maps = app(CapabilityMapProvider::class);
        // Verdict by verdict: these three are never answered from the ten-second cache (Doc 03 R-04).
        $may = static fn (string $key): bool => $maps->verdictFor($user, $key)->allowed;

        return new self($user, $may('audit.view'), $may('customers.rg_flag.view'), $may('audit.export'), $may('customers.view'));
    }

    /** @return list<string> actions whose entries are not there for this person (Doc 08 BR-03: absence, not a lock) */
    public function absent(): array
    {
        return $this->rg ? [] : AuditMatrix::absentKeys();
    }

    /**
     * May this person know of a question that somebody else asked? One that names an action about
     * responsible gaming tells about it, also without the answer.
     *
     * @param  array<array-key, mixed>  $filters
     */
    public function mayKnow(array $filters): bool
    {
        $actions = is_array($filters['actions'] ?? null) ? $filters['actions'] : [];

        return $this->rg || array_filter($actions, static fn (mixed $key): bool => in_array($key, AuditMatrix::absentKeys(), true)) === [];
    }
}
