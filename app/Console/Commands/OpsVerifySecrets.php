<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;

/**
 * Can this APP_KEY read what this database holds? (Doc 18 FR-27/SEC-05, ADR 0024.)
 *
 * Bot tokens, 2FA secrets, webhook secrets and vault_secrets rows are ciphertext under
 * APP_KEY (rulings A-19, ADR 0021). A database restored beside the wrong key looks
 * perfect — every row count matches — and cannot send one Telegram message. "A backup
 * you can't decrypt is no backup", so the restore drill and `na doctor` ask here.
 *
 * Prints counts only: never a value, never a row id.
 */
final class OpsVerifySecrets extends Command
{
    /** Every column encrypted under APP_KEY: label => [table, column]. */
    public const COLUMNS = [
        'telegram bot tokens' => ['telegram_bots', 'bot_token'],
        'two-factor secrets' => ['users', 'two_factor_secret'],
        'webhook secrets' => ['webhook_credentials', 'hmac_secret'],
        'vault secrets' => ['vault_secrets', 'ciphertext'],
    ];

    protected $signature = 'ops:verify-secrets';

    protected $description = 'Prove every secret stored in the database can be read with the current APP_KEY (Doc 18 FR-27)';

    public function handle(Encrypter $encrypter): int
    {
        $unreadable = PlatformConnection::run(
            PlatformActor::PlatformConsole,
            'Doc 18 FR-27: stored secrets are readable with this APP_KEY',
            fn (): int => $this->verifyAll($encrypter),
        );

        return $unreadable === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function verifyAll(Encrypter $encrypter): int
    {
        $unreadable = 0;

        foreach (self::COLUMNS as $label => [$table, $column]) {
            $total = 0;
            $readable = 0;

            $values = DB::connection(PlatformConnection::NAME)->table($table)
                ->whereNotNull($column)->orderBy($column)->select($column)->cursor();

            foreach ($values as $row) {
                $total++;
                $ciphertext = ((array) $row)[$column] ?? null;

                try {
                    $encrypter->decrypt(is_string($ciphertext) ? $ciphertext : '', false);
                    $readable++;
                } catch (DecryptException) {
                    $unreadable++;
                }
            }

            $this->line(sprintf('%s: %d of %d readable', $label, $readable, $total));
        }

        return $unreadable;
    }
}
