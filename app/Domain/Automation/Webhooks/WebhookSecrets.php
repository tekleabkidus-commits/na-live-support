<?php

declare(strict_types=1);

namespace App\Domain\Automation\Webhooks;

use App\Support\Secrets\VaultInterim;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Doc 12 SEC-02 / C-13 (ADR 0091): each destination signs with its own secret, so the receiver of one cannot
 * write a message in our name to another. The value is shown once, when it is made; the row holds a vault
 * reference. After a rotation both secrets sign for OVERLAP_HOURS (Doc 18 FR-14, "dual-validity windows").
 */
final class WebhookSecrets
{
    /** A platform limit like the retry schedule next to it (BR-05), not a setting. */
    public const OVERLAP_HOURS = 24;

    public function __construct(
        private readonly VaultInterim $vault,
        private readonly SettingsRepository $settings,
    ) {}

    /**
     * A new secret in the vault.
     *
     * @return array{ref: string, secret: string}
     */
    public function mint(string $destinationId, ?string $currentRef = null): array
    {
        $version = $currentRef !== null && preg_match('/\/v(\d+)$/', $currentRef, $m) === 1 ? (int) $m[1] + 1 : 1;
        $secret = 'whs_'.bin2hex(random_bytes(32));

        return ['ref' => $this->vault->put(sprintf('vault://webhook/%s/v%d', $destinationId, $version), $secret), 'secret' => $secret];
    }

    /**
     * Inside the caller's transaction.
     *
     * @return string the new secret, for the one answer that shows it
     */
    public function rotate(string $destinationId): string
    {
        /** @var object{secret_ref: ?string, previous_secret_ref: ?string}|null $row */
        $row = DB::table('automation_webhook_destinations')->where('id', $destinationId)->lockForUpdate()->first(['secret_ref', 'previous_secret_ref']);
        if ($row === null) {
            throw new LogicException('the destination was looked up before its secret is changed');
        }
        // Two secrets at most: a second rotation within the hours ends the oldest one.
        $this->retire($row->previous_secret_ref);
        $made = $this->mint($destinationId, $row->secret_ref);
        DB::table('automation_webhook_destinations')->where('id', $destinationId)->update([
            'secret_ref' => $made['ref'], 'previous_secret_ref' => $row->secret_ref,
            'secret_rotated_at' => DB::raw('clock_timestamp()'), 'updated_at' => DB::raw('clock_timestamp()'),
        ]);

        return $made['secret'];
    }

    public function retire(?string ...$refs): void
    {
        foreach (array_filter($refs) as $ref) {
            $this->vault->retire($ref);
        }
    }

    /**
     * The secrets this delivery is signed with: the current one first, the one before it while its hours last.
     *
     * @return list<string> empty when there is none: then nothing may be sent
     */
    public function forSigning(string $destinationId): array
    {
        /** @var object{secret_ref: ?string, previous_secret_ref: ?string, secret_rotated_at: ?string, overlap: ?bool}|null $row */
        $row = DB::table('automation_webhook_destinations')->where('id', $destinationId)->selectRaw(
            'secret_ref, previous_secret_ref, secret_rotated_at, secret_rotated_at + make_interval(hours => ?) > clock_timestamp() AS overlap',
            [self::OVERLAP_HOURS],
        )->first();
        if ($row === null) {
            return [];
        }
        $old = $row->overlap === true ? $this->value($row->previous_secret_ref) : '';
        if ($row->overlap !== true && $row->previous_secret_ref !== null) {
            $this->retire($row->previous_secret_ref);
            DB::table('automation_webhook_destinations')->where('id', $destinationId)
                ->where('previous_secret_ref', $row->previous_secret_ref)->update(['previous_secret_ref' => null]);
        }

        $current = $this->value($row->secret_ref);

        return match (true) {
            $current === '' => [],
            $old === '' => [$current],
            default => [$current, $old],
        };
    }

    /** No reference = from before the destinations had secrets of their own: the company's one. */
    private function value(?string $ref): string
    {
        if ($ref !== null) {
            return $this->vault->reveal($ref) ?? '';
        }
        $shared = $this->settings->get('tenant.outbound_webhook_secret');

        return is_string($shared) ? $shared : '';
    }
}
