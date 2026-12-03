<?php

namespace App\Services\External;

use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Http\Client\Response;
use ValueError;

/**
 * Una salida tal como la informa Comteco: la única fuente de las horas de
 * salida y retorno y del tiempo fuera que se muestran a las personas.
 *
 * Se lee igual de las tres respuestas que la traen:
 *  - registro de salida o retorno (`registerCheckout`): `data[0]` con claves en
 *    minúsculas (`id_solicitud`, `nro_item`, `cod_motivo`, `predio`,
 *    `fecha_salida`, `fecha_retorno`); `fecha_retorno` es null al salir.
 *  - consulta diaria (`checkout`): mismas claves.
 *  - historial (`listOutputByItem`): claves en mayúsculas (`ID_SOLICITUD`,
 *    `COD_EMPLEADO`, `COD_MOTIVO`, `FECHA_SALIDA`, `FECHA_RETORNO`, `PREDIO`).
 *
 * Las fechas son «Y-m-d H:i:s» en la hora de Comteco (la de la app). Todas se
 * leen con el mismo formato y zona; una fecha que no cumple se descarta en vez
 * de adivinarla. Nunca se usa el reloj del servidor ni la base local.
 */
final class LeaveEntry
{
    private const DATE_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        public readonly ?string $requestId,
        public readonly ?string $item,
        public readonly ?string $reasonCode,
        public readonly ?string $premise,
        public readonly ?Carbon $leftAt,
        public readonly ?Carbon $returnedAt,
        /** Comteco trajo una fecha de retorno, pero no se pudo leer. */
        public readonly bool $returnUnreadable = false,
    ) {}

    /** @param  array<string, mixed>  $row  Una fila de Comteco, con claves en mayúsculas o minúsculas. */
    public static function fromRow(array $row): self
    {
        $row = array_change_key_case($row, CASE_LOWER);

        $rawReturn = $row['fecha_retorno'] ?? null;
        $returnedAt = self::parseDate($rawReturn);

        return new self(
            requestId: self::text($row['id_solicitud'] ?? null),
            item: self::text($row['cod_empleado'] ?? $row['nro_item'] ?? null),
            reasonCode: self::text($row['cod_motivo'] ?? null),
            premise: self::text($row['predio'] ?? null),
            leftAt: self::parseDate($row['fecha_salida'] ?? null),
            returnedAt: $returnedAt,
            returnUnreadable: $returnedAt === null && self::text($rawReturn) !== null,
        );
    }

    /** Las filas de `data` de una respuesta de Comteco (una lista de filas o una sola fila). */
    public static function rowsOf(Response $response): array
    {
        $data = $response->json('data');
        if (! is_array($data)) {
            return [];
        }

        if (array_is_list($data)) {
            return array_values(array_filter($data, 'is_array'));
        }

        return [$data];
    }

    /**
     * La salida que Comteco devolvió al registrar una salida o un retorno.
     * Con `$requestId` (retorno) se toma esa solicitud; sin él (salida) la
     * única abierta o, si hay varias, la que salió más tarde. Null si la
     * respuesta no trae la fila.
     */
    public static function fromRegistration(Response $response, string|int|null $requestId = null): ?self
    {
        $entries = array_map(self::fromRow(...), self::rowsOf($response));

        if ($requestId !== null) {
            foreach ($entries as $entry) {
                if ($entry->requestId === (string) $requestId) {
                    return $entry;
                }
            }

            return null;
        }

        $open = array_values(array_filter($entries, fn (self $entry) => $entry->isOpen()));
        usort($open, fn (self $a, self $b) => ($b->leftAt?->getTimestamp() ?? 0) <=> ($a->leftAt?->getTimestamp() ?? 0));

        return $open[0] ?? null;
    }

    /** Sigue fuera: Comteco no tiene una fecha de retorno. */
    public function isOpen(): bool
    {
        return $this->returnedAt === null && ! $this->returnUnreadable;
    }

    /** Segundos entre la salida y el retorno, según Comteco; null si falta alguno. Nunca negativo. */
    public function secondsAway(): ?int
    {
        return self::secondsBetween($this->leftAt, $this->returnedAt);
    }

    public static function secondsBetween(?Carbon $from, ?Carbon $to): ?int
    {
        if ($from === null || $to === null) {
            return null;
        }

        return max(0, $to->getTimestamp() - $from->getTimestamp());
    }

    private static function parseDate(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            $date = Carbon::createFromFormat(self::DATE_FORMAT, $value, config('app.timezone'));
        } catch (InvalidFormatException|ValueError) {
            return null;
        }

        // Carbon corrige fechas imposibles (31 de febrero) en vez de rechazarlas.
        return $date !== false && $date->format(self::DATE_FORMAT) === $value ? $date : null;
    }

    private static function text(mixed $value): ?string
    {
        $text = is_string($value) || is_int($value) ? trim((string) $value) : '';

        return $text === '' ? null : $text;
    }
}
