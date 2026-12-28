<?php

declare(strict_types=1);

namespace App\Services\Tickets;

use App\Exceptions\ServiceSubmissionWeeklyLimitException;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

final class WeeklyQuota
{
    public function available(int $owner): bool
    {
        $week = CarbonImmutable::now(config('app.timezone'))->startOfWeek(CarbonInterface::MONDAY);
        $end = $week->addWeek();
        $submissions = DB::table('service_submissions')->where('user_id', $owner)
            ->where('created_at', '>=', $week)->where('created_at', '<', $end)->count();
        $rounds = DB::table('ticket_correction_rounds as r')
            ->join('ticket_correction_requests as cr', 'cr.id', '=', 'r.request_id')
            ->join('tickets as t', 't.id', '=', 'cr.ticket_id')
            ->join('service_submissions as s', 's.id', '=', 't.submission_id')->where('s.user_id', $owner)
            ->whereNull('r.grant_id')->where('r.created_at', '>=', $week->utc())->where('r.created_at', '<', $end->utc())->count();

        return $submissions + $rounds < $this->limit();
    }

    public function exhausted(): never
    {
        throw new ServiceSubmissionWeeklyLimitException($this->limit());
    }

    private function limit(): int
    {
        return max(1, (int) config('service_submissions.weekly_limit', 30));
    }
}
