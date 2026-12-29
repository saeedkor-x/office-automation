<?php

declare(strict_types=1);

namespace App\Queries\Tickets;

use App\Models\Ticket;
use App\Models\User;
use App\Support\PhoneNumber;

final class TicketQueue
{
    public function page(User $actor, array $filters): array
    {
        $q = Ticket::query();
        if (! $actor->isAdmin()) {
            $q->whereHas('submission', fn ($s) => $s->where('user_id', $actor->id));
        }
        if (isset($filters['search'])) {
            $term = trim($filters['search']);
            $phone = PhoneNumber::normalize($term);
            $q->where(fn ($q) => $q->where('tracking_code', 'like', '%'.$term.'%')->orWhereHas('submission.user', fn ($u) => $u->where('name', 'like', '%'.$term.'%')->when($phone !== '', fn ($u) => $u->orWhere('phone', 'like', '%'.$phone.'%'))));
        }
        foreach (['is_paid', 'delivery_method', 'closure_kind', 'waiting_for', 'status'] as $column) {
            if (isset($filters[$column])) {
                $q->where($column, $filters[$column]);
            }
        }
        if (isset($filters['overdue'])) {
            $q->whereHas('corrections', fn ($c) => $c->whereNull('ended_at')->where('due_at', '<=', now('UTC')), $filters['overdue'] ? '>' : '=', 0);
        }
        $counts = (clone $q)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $q->with($actor->isAdmin() ? ['submission.service', 'submission.user'] : ['submission.service'])->withCount(['messages as unread_count' => fn ($m) => $m->whereNull('read_at')->where('sender_id', '<>', $actor->id)]);
        if (($filters['sort'] ?? null) === 'oldest_waiting') {
            $q->orderByRaw('case when waiting_since is null then 1 else 0 end')->orderBy('waiting_since');
        }

        return [$q->orderByDesc('tickets.id')->paginate($filters['per_page'] ?? 25)->appends($filters), $counts];
    }
}
