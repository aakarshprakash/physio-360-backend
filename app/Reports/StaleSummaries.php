<?php

namespace App\Reports;

use App\Models\Appointment;
use App\Models\DailySummary;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Payment;
use App\Tenancy\TenantScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Drops the stored totals of a past day when something on it changes: a
 * backdated or credited invoice, a late payment, a visit completed days later.
 * The next report works the day out again.
 */
class StaleSummaries
{
    /** Per model: the branch column, the date column, and the other columns reports add up. */
    private const WATCHED = [
        Invoice::class => ['branch_id', 'issue_date', ['status', 'total_minor', 'amount_credited_minor']],
        Payment::class => ['branch_id', 'received_at', ['amount_minor']],
        Appointment::class => ['branch_id', 'starts_at', ['status']],
        Patient::class => ['primary_branch_id', 'created_at', []],
    ];

    public static function register(): void
    {
        foreach (self::WATCHED as $model => [$branch, $date, $others]) {
            $model::saved(function (Model $record) use ($branch, $date, $others) {
                if ($record->isDirty([$branch, $date, ...$others])) {
                    $now = $record->getAttributes();
                    self::drop((int) $now['tenant_id'], $now[$branch] ?? null, $now[$date] ?? null);
                    self::drop((int) $now['tenant_id'], $record->getRawOriginal($branch), $record->getRawOriginal($date)); // where it was before
                }
            });
        }
    }

    private static function drop(int $tenantId, ?int $branchId, ?string $at): void
    {
        $at = $at ? CarbonImmutable::parse($at) : null;
        if (! $branchId || ! $at || $at->isAfter(now()->addDay())) {
            return; // not on any day yet, or on one that has no total yet
        }

        // A day each side, as clinics' days start at other times than UTC's. After commit, so that a report
        // running now cannot store the old figures again.
        DB::afterCommit(fn () => DailySummary::query()->withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $tenantId)->where('branch_id', $branchId)
            ->whereBetween('date', [$at->subDay()->toDateString(), $at->addDay()->toDateString()])
            ->delete());
    }
}
