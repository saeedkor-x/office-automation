<?php

declare(strict_types=1);

namespace App\Services\Tickets;

use App\Models\Ticket;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class TicketMutation
{
    public function run(Ticket $ticket, User $actor, bool $admin, Closure $operation): mixed
    {
        $ownerId = $ticket->submission?->user_id ?? abort(404);
        $paths = [];

        return DB::transaction(function () use ($ownerId, $ticket, $actor, $admin, $operation, &$paths) {
            DB::afterRollBack(function () use (&$paths) {
                if ($paths) {
                    app(PrivateFiles::class)->discard($paths);
                    $paths = [];
                }
            });
            $owner = User::lockForUpdate()->findOrFail($ownerId);
            $locked = Ticket::lockForUpdate()->findOrFail($ticket->id);
            abort_unless($admin ? Gate::forUser($actor)->allows('manage', $locked) : Gate::forUser($actor)->allows('own', $locked), $admin ? 403 : 404);
            if (! $admin) {
                abort_unless($owner->isActive(), 403);
            }

            return $operation($locked, $paths);
        });
    }
}
