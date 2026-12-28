<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Ticket;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class TicketAccess
{
    public function handle(Request $request, Closure $next, string $scope): mixed
    {
        if (! $request->user()->isActive()) {
            return app(EnsureUserIsActive::class)->handle($request, $next);
        }
        $admin = $scope === 'admin';
        abort_unless($request->user()->isAdmin() === $admin, 403);
        $ticket = $request->route('ticket');
        if ($ticket !== null) {
            $ticket = $ticket instanceof Ticket ? $ticket : Ticket::findOrFail($ticket);
            abort_unless(Gate::allows($admin ? 'manage' : 'own', $ticket), 404);
            $request->route()->setParameter('ticket', $ticket);
        }

        return $next($request);
    }
}
