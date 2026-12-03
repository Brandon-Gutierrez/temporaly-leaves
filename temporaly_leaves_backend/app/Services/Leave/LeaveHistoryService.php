<?php

namespace App\Services\Leave;

use App\Exceptions\ApiException;
use App\Models\LeaveReason;
use App\Models\User;
use App\Services\External\ExternalApiService;
use App\Services\External\LeaveEntry;
use Illuminate\Http\Client\ConnectionException;

/**
 * Historial de salidas de una persona según Comteco (`listOutputByItem`).
 *
 * Es la fuente de todo lo que se muestra de horas y tiempo fuera: las
 * estadísticas, el detalle de cada salida y la hora de retorno. No se mezcla
 * con la base local ni con el reloj del servidor.
 */
class LeaveHistoryService
{
    public function __construct(private ExternalApiService $api) {}

    /**
     * Las salidas de la persona con una hora de salida válida, tal como Comteco
     * las entrega (sin ordenar).
     *
     * @return list<LeaveEntry>
     *
     * @throws ApiException si Comteco no responde o responde algo irreconocible.
     */
    public function forUser(User $user): array
    {
        try {
            $response = $this->api->fast()->leaveHistory($user->item);
        } catch (ConnectionException) {
            throw ApiException::temporaryFailure('LEAVE_HISTORY_UNAVAILABLE');
        }

        $error = $response->json('error');
        $rows = $response->json('data');
        if (! $response->successful() || ! is_numeric($error) || (float) $error !== 0.0
            || ! is_array($rows) || ! array_is_list($rows)) {
            throw ApiException::temporaryFailure('LEAVE_HISTORY_UNAVAILABLE');
        }

        $entries = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $entry = LeaveEntry::fromRow($row);
            // Una fila de otra persona, sin salida legible o con un retorno que
            // no se puede leer no sirve para calcular nada: se descarta.
            if ($entry->item !== (string) $user->item || $entry->leftAt === null || $entry->returnUnreadable) {
                continue;
            }

            $entries[] = $entry;
        }

        return $entries;
    }

    /** La salida con ese identificador de solicitud, o null si Comteco no la lista. */
    public function find(User $user, string|int $requestId): ?LeaveEntry
    {
        foreach ($this->forUser($user) as $entry) {
            if ($entry->requestId === (string) $requestId) {
                return $entry;
            }
        }

        return null;
    }

    /** La salida abierta que salió más tarde, o null si no hay ninguna. */
    public function latestOpen(User $user): ?LeaveEntry
    {
        $latest = null;
        foreach ($this->forUser($user) as $entry) {
            if ($entry->isOpen() && ($latest === null || $entry->leftAt->gt($latest->leftAt))) {
                $latest = $entry;
            }
        }

        return $latest;
    }

    /**
     * Nombre de cada motivo según su código (el de Comteco si no está en el
     * catálogo local, ni siquiera retirado).
     *
     * @param  iterable<?string>  $codes
     * @return array<string, string> código => nombre
     */
    public function reasonNames(iterable $codes): array
    {
        $codes = array_values(array_unique(array_filter([...$codes], fn ($code) => $code !== null)));

        return $codes === []
            ? []
            : LeaveReason::withTrashed()->whereIn('code', $codes)->pluck('name', 'code')->all();
    }
}
