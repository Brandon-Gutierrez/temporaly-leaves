<?php

namespace Tests\Unit;

use App\Services\External\LeaveEntry;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Cómo se lee una salida de Comteco: las mismas reglas para el registro, la consulta diaria y el historial. */
class LeaveEntryTest extends TestCase
{
    public function test_lee_el_historial_con_claves_en_mayusculas(): void
    {
        $entry = LeaveEntry::fromRow([
            'ID_SOLICITUD' => '107591', 'COD_EMPLEADO' => '2886', 'COD_MOTIVO' => 'PARTICULAR',
            'FECHA_SALIDA' => '2026-11-18 10:06:40', 'FECHA_RETORNO' => '2026-11-18 10:33:08', 'PREDIO' => 'PRADO',
        ]);

        $this->assertSame('107591', $entry->requestId);
        $this->assertSame('2886', $entry->item);
        $this->assertSame('PARTICULAR', $entry->reasonCode);
        $this->assertSame('PRADO', $entry->premise);
        $this->assertSame('2026-11-18T10:06:40-04:00', $entry->leftAt->toIso8601String());
        $this->assertSame('2026-11-18T10:33:08-04:00', $entry->returnedAt->toIso8601String());
        $this->assertSame(1588, $entry->secondsAway());
        $this->assertFalse($entry->isOpen());
    }

    public function test_lee_el_registro_con_claves_en_minusculas_y_sin_retorno(): void
    {
        $entry = LeaveEntry::fromRow([
            'id_solicitud' => '107591', 'nro_item' => '2886', 'cod_motivo' => 'PARTICULAR', 'predio' => 'PRADO',
            'fecha_salida' => '2026-12-02 09:19:53', 'fecha_retorno' => null,
        ]);

        $this->assertSame('2886', $entry->item);
        $this->assertTrue($entry->isOpen());
        $this->assertNull($entry->returnedAt);
        $this->assertNull($entry->secondsAway());
    }

    public function test_una_fecha_ilegible_se_descarta_en_vez_de_adivinarla(): void
    {
        $badReturn = LeaveEntry::fromRow(['fecha_salida' => '2026-12-02 09:19:53', 'fecha_retorno' => '02/12/2026 09:20']);
        $this->assertNull($badReturn->returnedAt);
        $this->assertTrue($badReturn->returnUnreadable);
        $this->assertFalse($badReturn->isOpen());

        $this->assertNull(LeaveEntry::fromRow(['fecha_salida' => '2026-02-31 09:00:00'])->leftAt);
        $this->assertNull(LeaveEntry::fromRow(['fecha_salida' => '2026-12-02T09:19:53-04:00'])->leftAt);
        $this->assertNull(LeaveEntry::fromRow([])->leftAt);
    }

    public function test_el_tiempo_fuera_nunca_es_negativo(): void
    {
        $entry = LeaveEntry::fromRow(['fecha_salida' => '2026-12-02 10:00:00', 'fecha_retorno' => '2026-12-02 09:59:00']);

        $this->assertSame(0, $entry->secondsAway());
    }

    public function test_de_la_respuesta_del_registro_toma_la_solicitud_que_se_cerro(): void
    {
        Http::fake(['*' => Http::response(['error' => 0, 'message' => 'Ok', 'data' => [
            ['id_solicitud' => '1', 'fecha_salida' => '2026-12-02 08:00:00', 'fecha_retorno' => '2026-12-02 08:05:00'],
            ['id_solicitud' => '2', 'fecha_salida' => '2026-12-02 09:19:53', 'fecha_retorno' => '2026-12-02 09:20:31'],
        ]])]);
        $response = Http::get('https://x.test');

        $closed = LeaveEntry::fromRegistration($response, 2);
        $this->assertSame('2026-12-02T09:20:31-04:00', $closed->returnedAt->toIso8601String());
        $this->assertSame(38, $closed->secondsAway());

        $this->assertNull(LeaveEntry::fromRegistration($response, 99));
        // Al salir no hay solicitud conocida: no hay ninguna abierta, y no se adivina otra.
        $this->assertNull(LeaveEntry::fromRegistration($response));
    }

    public function test_al_salir_toma_la_solicitud_abierta_mas_reciente(): void
    {
        Http::fake(['*' => Http::response(['error' => 0, 'data' => [
            ['id_solicitud' => '1', 'fecha_salida' => '2026-12-02 08:00:00', 'fecha_retorno' => null],
            ['id_solicitud' => '2', 'fecha_salida' => '2026-12-02 09:19:53', 'fecha_retorno' => null],
        ]])]);

        $entry = LeaveEntry::fromRegistration(Http::get('https://x.test'));

        $this->assertSame('2', $entry->requestId);
    }

    public function test_acepta_una_sola_fila_en_data(): void
    {
        Http::fake(['*' => Http::response(['error' => 0, 'data' => [
            'id_solicitud' => '7', 'fecha_salida' => '2026-12-02 09:19:53', 'fecha_retorno' => null,
        ]])]);

        $this->assertSame('7', LeaveEntry::fromRegistration(Http::get('https://x.test'))->requestId);
    }
}
