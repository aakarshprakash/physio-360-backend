<?php

namespace App\Services\Hr;

use App\Enums\LeaveStatus;
use App\Models\LeaveRequest;
use Carbon\CarbonImmutable;

/**
 * Approved leave lookups, kept dependency-free so scheduling can consult it
 * without pulling in the whole leave workflow.
 */
class LeaveCalendar
{
    /** Local midday: "am" half-day leave ends here, "pm" starts here. */
    public const MIDDAY = '13:00';

    /** @return 'full'|'am'|'pm'|null */
    public function coverage(int $userId, CarbonImmutable $localDate): ?string
    {
        $date = $localDate->toDateString();

        $leave = LeaveRequest::query()
            ->where('user_id', $userId)
            ->where('status', LeaveStatus::Approved)
            ->overlapping($date, $date)
            ->orderByRaw('half_day IS NOT NULL') // a full-day request wins over a half day
            ->first(['half_day']);

        return $leave ? ($leave->half_day ?? 'full') : null;
    }

    /**
     * Approved leave per user and date in a window, for registers and calendars.
     *
     * @param  list<int>|null  $userIds
     * @return array<int, array<string, array{type: string, half_day: ?string, color: string, paid: bool}>>
     */
    public function between(CarbonImmutable $from, CarbonImmutable $to, ?array $userIds = null): array
    {
        $out = [];

        LeaveRequest::query()
            ->where('status', LeaveStatus::Approved)
            ->overlapping($from->toDateString(), $to->toDateString())
            ->when($userIds !== null, fn ($q) => $q->whereIn('user_id', $userIds))
            ->with('type:id,name,code,color,is_paid')
            ->get()
            ->each(function (LeaveRequest $leave) use (&$out, $from, $to) {
                $start = CarbonImmutable::parse($leave->start_date->toDateString())->max($from->startOfDay());
                $end = CarbonImmutable::parse($leave->end_date->toDateString())->min($to->startOfDay());
                for ($day = $start; $day->lessThanOrEqualTo($end); $day = $day->addDay()) {
                    $share = $leave->half_day ? 0.5 : 1.0;
                    $other = $out[$leave->user_id][$day->toDateString()] ?? null; // morning and afternoon can be two requests
                    $out[$leave->user_id][$day->toDateString()] = [
                        'type' => $other['type'] ?? $leave->type->code,
                        'half_day' => $other ? null : $leave->half_day,
                        'color' => $other['color'] ?? $leave->type->color,
                        'days' => min(1.0, ($other['days'] ?? 0.0) + $share),
                        'unpaid_days' => min(1.0, ($other['unpaid_days'] ?? 0.0) + ($leave->type->is_paid ? 0.0 : $share)),
                    ];
                }
            });

        return $out;
    }
}
