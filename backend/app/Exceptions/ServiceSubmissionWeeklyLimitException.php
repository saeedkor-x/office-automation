<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Raised when an authenticated user has reached the weekly submission quota.
 *
 * Rendering is explicit so the 429 response stays a clean prompt-style JSON
 * body even when application debug mode is enabled.
 */
final class ServiceSubmissionWeeklyLimitException extends RuntimeException
{
    public function __construct(public readonly int $limit)
    {
        $noun = $limit === 1 ? 'service submission' : 'service submissions';

        parent::__construct(
            "You have reached the weekly limit of {$limit} {$noun}. Please try again next week."
        );
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
        ], 429);
    }
}
