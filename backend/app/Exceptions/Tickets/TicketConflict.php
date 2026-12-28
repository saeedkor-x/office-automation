<?php

declare(strict_types=1);

namespace App\Exceptions\Tickets;

use Illuminate\Http\JsonResponse;
use RuntimeException;

final class TicketConflict extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message = 'این عملیات با وضعیت فعلی پرونده سازگار نیست.', public readonly array $context = [])
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => $this->errorCode, 'message' => $this->getMessage()] + $this->context, 409);
    }

    public function report(): void {}
}
