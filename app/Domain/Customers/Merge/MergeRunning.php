<?php

declare(strict_types=1);

namespace App\Domain\Customers\Merge;

use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;

/** MergeLock's refusal. It answers for itself, so every door says the same (C-04), also one that expects none. */
final class MergeRunning extends InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct((string) __('customers.merge.running'));
    }

    public function render(): JsonResponse
    {
        return ProblemDetails::response(ErrorCode::ValidationFailed, 422, $this->getMessage());
    }
}
