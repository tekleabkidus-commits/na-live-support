<?php

declare(strict_types=1);

namespace App\Domain\Customers\Merge;

use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use Illuminate\Http\JsonResponse;
use PDOException;
use RuntimeException;

/** The database had no time or no connection for the merge, and nothing is saved (FS-02). Another try can help; the cause goes to the log. */
final class MergeNotDone extends RuntimeException
{
    public function __construct(PDOException $cause)
    {
        parent::__construct((string) __('customers.merge.not_done'), previous: $cause);
    }

    public function render(): JsonResponse
    {
        return ProblemDetails::response(ErrorCode::ValidationFailed, 409, $this->getMessage());
    }
}
