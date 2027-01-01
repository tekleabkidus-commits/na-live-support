<?php

declare(strict_types=1);

namespace App\Jobs\Settings;

use App\Domain\Settings\Transfer\ImportRun;
use App\Models\User;
use App\Support\Tenancy\TenantAware;
use App\Support\Values\Scalar;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Works through a list of changes from a file, away from the browser: whoever started it may leave (B6-S15 O03). */
final class RunImport implements ShouldQueue
{
    use Queueable, TenantAware;

    /** Shorter than the worker's own limit: a long list goes on in the next job instead of being cut. */
    private const SECONDS = 30;

    public int $tries = 3;

    public function __construct(public readonly string $transferId, public readonly string $userId, public readonly ?string $only = null)
    {
        $this->captureTenant();
        $this->onQueue('automation');
    }

    public function handle(ImportRun $run): void
    {
        $by = User::query()->findOrFail($this->userId);
        app()->setLocale(Scalar::text($by->getAttribute('locale')) ?: 'en');
        if (! $run->go($this->transferId, $by, $this->only, self::SECONDS)) {
            self::dispatch($this->transferId, $this->userId, $this->only);
        }
    }

    public function failed(?Throwable $e): void
    {
        $by = User::query()->find($this->userId);
        if ($by !== null) {
            app(ImportRun::class)->close($this->transferId, $by);
        }
    }
}
