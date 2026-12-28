<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class TicketErrorResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $error = match ($response->getStatusCode()) {
            401 => ['UNAUTHENTICATED', 'ابتدا وارد حساب شوید.'],
            403 => ['FORBIDDEN', 'دسترسی به این عملیات مجاز نیست.'],
            404 => ['NOT_FOUND', 'مورد درخواستی پیدا نشد.'],
            422 => ['INVALID_INPUT', 'ورودی درخواست را بررسی کنید.'],
            500 => ['TICKET_OPERATION_FAILED', 'عملیات پرونده کامل نشد.'],
            default => null,
        };
        if ($error === null) {
            return $response;
        }
        $result = ['code' => $error[0], 'message' => $error[1]];
        if ($response->getStatusCode() === 422) {
            $errors = json_decode($response->getContent(), true)['errors'] ?? [];
            $result['errors'] = $errors;
        }

        return response()->json($result, $response->getStatusCode());
    }
}
