<?php

namespace App\Services\Leave;

use App\Models\User;
use Carbon\Carbon;

/** Detalle de las salidas de una persona entre dos fechas, solo con lo que informa Comteco. */
class LeaveDetailService
{
    private const MAX_LEAVES_LISTED = 200;

    public function __construct(private LeaveHistoryService $history) {}

    /** @return list<array{leave_time: string, return_time: ?string, premise: ?string, reason: ?string, minutes: ?int}> */
    public function leavesInRange(User $user, Carbon $from, Carbon $to): array
    {
        $start = $from->copy()->startOfDay();
        $end = $to->copy()->endOfDay();

        $entries = array_values(array_filter(
            $this->history->forUser($user),
            fn ($entry) => $entry->leftAt->gte($start) && $entry->leftAt->lte($end),
        ));

        usort($entries, fn ($a, $b) => $b->leftAt->getTimestamp() <=> $a->leftAt->getTimestamp());
        $entries = array_slice($entries, 0, self::MAX_LEAVES_LISTED);

        $names = $this->history->reasonNames(array_map(fn ($entry) => $entry->reasonCode, $entries));

        return array_map(function ($entry) use ($names) {
            $seconds = $entry->secondsAway();

            return [
                'leave_time' => $entry->leftAt->toIso8601String(),
                'return_time' => $entry->returnedAt?->toIso8601String(),
                'premise' => $entry->premise,
                'reason' => $entry->reasonCode === null ? null : ($names[$entry->reasonCode] ?? $entry->reasonCode),
                'minutes' => $seconds === null ? null : (int) round($seconds / 60),
            ];
        }, $entries);
    }
}
