<?php

declare(strict_types=1);

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Doc 01 SEC-06 / C-10: an id that comes with a request is looked up before it is saved. The app connection reads
 * the rows of the bound company only, so an id that is not there is unknown, whatever the reason.
 */
final class OwnRow
{
    /** Tables whose rows are marked as deleted; a deleted one is not there either. */
    private const SOFT_DELETED = ['departments', 'queues', 'teams', 'automation_webhook_destinations'];

    public static function exists(string $table, mixed $id): bool
    {
        if (! is_string($id) || ! Str::isUuid($id)) {
            return false;
        }

        return DB::table($table)->where('id', $id)
            ->when(in_array($table, self::SOFT_DELETED, true), static fn ($query) => $query->whereNull('deleted_at'))
            ->exists();
    }

    /** For the id in an address: 404 (C-10), before anything else of the request is read. */
    public static function orNotFound(string $table, string $id): void
    {
        if (! self::exists($table, $id)) {
            throw new NotFoundHttpException;
        }
    }
}
