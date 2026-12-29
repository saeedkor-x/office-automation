<?php

declare(strict_types=1);

namespace App\Queries\Tickets;

use App\Models\User;

final class UnpaidTickets
{
    public static function apply($query): mixed
    {
        return $query->where('tickets.is_paid', false)->whereNotIn('tickets.status', ['rejected', 'cancelled']);
    }

    public static function references($query): array
    {
        return self::apply($query)->with('submission.service')->orderBy('tickets.id')->get()->map(fn ($t) => ['id' => $t->id, 'tracking_code' => $t->tracking_code, 'service_title' => $t->submission->service->title, 'status' => $t->status])->all();
    }

    public function customers(int $perPage): mixed
    {
        $page = User::whereHas('tickets', self::apply(...))->withCount(['tickets as unpaid_count' => self::apply(...)])
            ->with(['tickets' => fn ($q) => self::apply($q)->with('submission.service')->orderBy('tickets.id')])->orderBy('id')->paginate($perPage, ['id', 'name', 'phone'])->appends(['per_page' => $perPage]);

        return $page->through(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'phone' => $u->phone, 'count' => $u->unpaid_count, 'tickets' => $u->tickets->map(fn ($t) => ['id' => $t->id, 'tracking_code' => $t->tracking_code, 'service_title' => $t->submission->service->title, 'status' => $t->status])]);
    }
}
