<?php

declare(strict_types=1);

namespace App\Domain\Modules;

/**
 * What one flip would do, worked out before anyone confirms it (B6-S13 L04, L08).
 */
final readonly class SwitchPlan
{
    /**
     * @param  list<string>  $also  modules that move with it: its dependents when it goes off, the ones it took down when it comes back
     * @param  list<string>  $needs  modules it needs that are off now (only when switching on)
     * @param  bool  $closesLastChannel  after this no customer can write in (EC-10)
     */
    public function __construct(
        public string $key,
        public bool $on,
        public array $also,
        public array $needs,
        public bool $closesLastChannel,
    ) {}
}
