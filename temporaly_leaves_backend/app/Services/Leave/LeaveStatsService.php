<?php

namespace App\Services\Leave;

use App\Models\User;
use App\Services\External\LeaveEntry;
use Carbon\Carbon;

/**
 * Cuántas veces salió una persona y cuántos minutos estuvo fuera, en el día,
 * la semana (lunes a domingo) y el mes calendario en curso.
 *
 * Todo sale del historial de Comteco (`listOutputByItem`): cada salida aporta
 * su hora de salida y, si ya volvió, su hora de retorno, y el tiempo fuera es la
 * diferencia entre ambas. No se usa la base local ni el reloj del servidor para
 * medir tiempo (el reloj solo dice qué día es hoy). Una salida que sigue abierta
 * cuenta como salida pero no suma minutos hasta que Comteco registre su retorno;
 * mientras tanto la app muestra el tiempo transcurrido de esa salida aparte.
 */
class LeaveStatsService
{
    public function __construct(private LeaveHistoryService $history) {}

    /** @return array<string, array{from: string, exits: int, minutes: int}> */
    public function forUser(User $user): array
    {
        $now = now();
        $startOfToday = $now->copy()->startOfDay();
        $periods = [
            'day' => $startOfToday,
            'week' => $now->copy()->startOfWeek(Carbon::MONDAY),
            'month' => $now->copy()->startOfMonth(),
        ];

        $entries = $this->history->forUser($user);

        $stats = [];
        foreach ($periods as $name => $start) {
            $totals = $this->totals($entries, $start, null, $startOfToday);
            $stats[$name] = ['from' => $start->toDateString()] + $totals;
        }

        return $stats;
    }

    /**
     * Salidas y minutos fuera entre dos fechas (ambas incluidas). Igual que en
     * `forUser`, una salida anterior a hoy sin retorno no se cuenta.
     *
     * @return array{from: string, to: string, exits: int, minutes: int, unreturned_leaves: array}
     */
    public function forRange(User $user, Carbon $from, Carbon $to): array
    {
        $start = $from->copy()->startOfDay();
        $end = $to->copy()->endOfDay();
        $entries = $this->history->forUser($user);

        return [
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
        ] + $this->totals($entries, $start, $end, now()->startOfDay()) + [
            // Solo las del rango; las de hoy se omiten porque aún puede marcar retorno.
            'unreturned_leaves' => $this->unreturned($entries, $start, $end),
        ];
    }

    /**
     * Salidas anteriores a hoy que nunca marcaron retorno dentro del rango
     * indicado (sin rango, las del último mes).
     *
     * @return array<int, array{date: string, reason: ?string}> La más reciente primero.
     */
    public function unreturnedBeforeToday(User $user, ?Carbon $from = null, ?Carbon $to = null): array
    {
        return $this->unreturned($this->history->forUser($user), $from ?? now()->subMonth(), $to);
    }

    /**
     * @param  list<LeaveEntry>  $entries
     * @return array<int, array{date: string, reason: ?string}>
     */
    private function unreturned(array $entries, Carbon $from, ?Carbon $to): array
    {
        $startOfToday = now()->startOfDay();

        $open = array_values(array_filter($entries, fn (LeaveEntry $entry) => $entry->isOpen()
            && $entry->leftAt->lt($startOfToday)
            && $entry->leftAt->gte($from)
            && ($to === null || $entry->leftAt->lte($to))));
        usort($open, fn (LeaveEntry $a, LeaveEntry $b) => $b->leftAt->getTimestamp() <=> $a->leftAt->getTimestamp());

        $names = $this->history->reasonNames(array_map(fn (LeaveEntry $entry) => $entry->reasonCode, $open));

        return array_map(fn (LeaveEntry $entry) => [
            'date' => $entry->leftAt->toIso8601String(),
            'reason' => $entry->reasonCode === null ? null : ($names[$entry->reasonCode] ?? $entry->reasonCode),
        ], $open);
    }

    /**
     * Cantidad de salidas y minutos fuera de las salidas que empezaron entre
     * `$start` y `$end` (sin fin, hasta hoy). Una anterior a hoy sin retorno no
     * cuenta (se avisa aparte).
     *
     * @param  list<LeaveEntry>  $entries
     * @return array{exits: int, minutes: int}
     */
    private function totals(array $entries, Carbon $start, ?Carbon $end, Carbon $startOfToday): array
    {
        $exits = 0;
        $seconds = 0;

        foreach ($entries as $entry) {
            if ($entry->leftAt->lt($start) || ($end !== null && $entry->leftAt->gt($end))) {
                continue;
            }
            if ($entry->isOpen() && $entry->leftAt->lt($startOfToday)) {
                continue;
            }

            $exits++;
            $seconds += $entry->secondsAway() ?? 0;
        }

        return ['exits' => $exits, 'minutes' => (int) round($seconds / 60)];
    }
}
