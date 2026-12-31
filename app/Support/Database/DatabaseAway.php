<?php

declare(strict_types=1);

namespace App\Support\Database;

use Illuminate\Database\DetectsLostConnections;
use Illuminate\Support\Str;
use PDOException;
use Throwable;

/**
 * Is this error only "the database is not there right now"? One answer for the programs that run on and
 * on (lanes:supervise, outbox:relay): they wait then, and end on every other error. The queue workers ask isBehind().
 */
final class DatabaseAway
{
    use DetectsLostConnections;

    /**
     * 42P01 undefined table (before the first migrate) · 57P01 the server ends the session (a managed
     * database restarts or resizes) · 57P03 the server is starting up · 3D000 no such database yet.
     * Each met in the wild; CI's fresh database shows the last two, a warm local one never does.
     */
    private const NOT_READY = ['42P01', '57P01', '57P03', '3D000'];

    /**
     * What the framework does not know: the server ends the session, and a line that died without a word (ADR 0052).
     * The framework must not learn the last two: it would ask again what the server may have carried out.
     */
    private const SAID = ['terminating connection', 'could not receive data from server', 'could not send data to server'];

    /**
     * Not "away" for a queue job: what is missing here was never there, and the job must say so (ADR 0054).
     */
    private const MISSING = ['42P01', '3D000'];

    /**
     * For a queue job: is the database gone, or not ready, behind this error, also when somebody wrapped it?
     */
    public static function isBehind(Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof PDOException) {
                return self::isCauseOf($cause) && ! in_array(self::code($cause), self::MISSING, true);
            }
        }

        return false;
    }

    /** The code of the error; a failed CONNECTION has it only in errorInfo, getCode() is then the driver's own number. */
    public static function code(PDOException $e): string
    {
        $state = $e->errorInfo[0] ?? null;

        return is_string($state) ? $state : (string) $e->getCode();
    }

    /**
     * 08xxx = no connection. A connection that is cut while it is used comes as HY000, "general error": only
     * then, and only in the driver's own words, the sentence tells. The text of a QueryException also holds our
     * query and its values, and those can hold any sentence.
     */
    public static function isCauseOf(PDOException $e): bool
    {
        $code = self::code($e);
        if ($code !== 'HY000') {
            return in_array($code, self::NOT_READY, true) || str_starts_with($code, '08');
        }

        $driver = $e;
        while ($driver->getPrevious() instanceof PDOException) {
            $driver = $driver->getPrevious();
        }

        return Str::contains($driver->getMessage(), self::SAID) || (new self)->causedByLostConnection($driver);
    }
}
