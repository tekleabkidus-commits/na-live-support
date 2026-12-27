<?php

declare(strict_types=1);

namespace App\Support\Operations;

use Closure;

final readonly class Check
{
    /**
     * @param  Closure(): string  $probe  returns what is fine, or throws a Finding
     * @param  string  $otherwise  what to say when the probe fails in a way nobody
     *                             foresaw: the usual cause and the setting to look at
     */
    public function __construct(public string $name, public Closure $probe, public string $otherwise) {}
}
