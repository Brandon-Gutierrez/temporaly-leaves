<?php

namespace Tests\Feature;

use App\Models\LeaveReason;
use App\Models\Premise;
use App\Models\Record;
use App\Models\Role;
use App\Models\User;
use App\Support\ClientPlatform;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\SignsInWithDevice;
use Tests\TestCase;

/**
 * Estadísticas de salidas (día / semana / mes calendario) y perfil de terceros.
 * Las horas y el tiempo fuera salen solo del historial de Comteco
 * (`listOutputByItem`), no de la base local ni del reloj del servidor.
 */
class LeaveStatsTest extends TestCase
{
    use RefreshDatabase;
    use SignsInWithDevice;

    private const HISTORY_URL = 'https://comteco.test/listOutputByItem';

    private User $employee;

    private int $reasonPremiseId;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::store('file')->flush();
        config(['services.external_api.leave_history_url' => self::HISTORY_URL]);
        $role = Role::create(['name' => Role::EMPLOYEE]);
        $this->employee = User::create([
            'external_identifier' => 'e1', 'name' => 'Juan', 'item' => 2057, 'role_id' => $role->role_id,
        ]);
        $premise = Premise::create(['name' => 'Prado', 'latitude' => -17.39, 'longitude' => -66.15]);
        $reason = LeaveReason::create(['name' => 'Trámite', 'code' => 'T']);
        $this->reasonPremiseId = DB::table('reason_premise')->insertGetId([
            'reason_id' => $reason->reason_id, 'premise_id' => $premise->premise_id,
        ]);
    }

    /** Una fila del historial de Comteco, con el formato real (claves en mayúsculas). */
    private function leave(string $from, ?string $to, array $fields = []): array
    {
        return $fields + [
            'ID_SOLICITUD' => (string) random_int(1000, 999999),
            'COD_EMPLEADO' => (string) $this->employee->item,
            'COD_MOTIVO' => 'T',
            'FECHA_SALIDA' => $from,
            'FECHA_RETORNO' => $to,
            'PREDIO' => 'PRADO',
        ];
    }

    private function history(array $rows): void
    {
        Http::fake([self::HISTORY_URL.'?*' => Http::response(['error' => 0, 'data' => $rows])]);
    }

    private function stats(string $query = '')
    {
        return $this->signIn($this->employee, ClientPlatform::MOBILE)->getJson('/api/me/leave-stats'.$query);
    }

    public function test_cuenta_el_dia_la_semana_y_el_mes_del_calendario(): void
    {
        // Miércoles 15 de octubre de 2025, 14:00.
        $this->travelTo(now()->setDate(2025, 10, 15)->setTime(14, 0));
        $this->history([
            $this->leave('2025-10-15 09:00:00', '2025-10-15 09:30:00'), // hoy: 30 min
            $this->leave('2025-10-13 10:00:00', '2025-10-13 11:00:00'), // lunes de esta semana: 60 min
            $this->leave('2025-10-02 08:00:00', '2025-10-02 08:10:00'), // este mes, otra semana: 10 min
            $this->leave('2025-09-30 08:00:00', '2025-09-30 09:00:00'), // mes anterior: no cuenta
            $this->leave('2025-10-12 08:00:00', '2025-10-12 09:00:00'), // domingo anterior: semana pasada
        ]);

        $data = $this->stats()->assertOk()->json('data');

        $this->assertSame([1, 30], [$data['day']['exits'], $data['day']['minutes']]);
        $this->assertSame([2, 90], [$data['week']['exits'], $data['week']['minutes']]);
        $this->assertSame([4, 160], [$data['month']['exits'], $data['month']['minutes']]);
        $this->assertSame('2025-10-13', $data['week']['from']);
        $this->assertSame('2025-10-01', $data['month']['from']);
    }

    public function test_el_tiempo_fuera_es_el_de_comteco_aunque_la_base_local_y_el_reloj_digan_otra_cosa(): void
    {
        // Comteco: salió y volvió en 1 minuto. El servidor va 40 minutos adelantado
        // y la base local tiene una salida abierta olvidada de esa mañana.
        $this->travelTo(now()->setDate(2025, 10, 15)->setTime(14, 0));
        Record::create([
            'user_id' => $this->employee->user_id, 'reason_premise_id' => $this->reasonPremiseId,
            'leave_time' => '2025-10-15 08:00:00', 'return_time' => null,
        ]);
        $this->history([$this->leave('2025-10-15 13:19:00', '2025-10-15 13:20:00')]);

        $data = $this->stats()->assertOk()->json('data');

        $this->assertSame([1, 1], [$data['day']['exits'], $data['day']['minutes']]);
    }

    public function test_una_salida_abierta_cuenta_como_salida_pero_no_suma_minutos_hasta_que_vuelva(): void
    {
        $this->travelTo(now()->setDate(2025, 10, 15)->setTime(14, 0));
        $this->history([
            $this->leave('2025-10-15 08:00:00', '2025-10-15 08:20:00'),
            $this->leave('2025-10-15 13:00:00', null),
        ]);

        $data = $this->stats()->json('data');

        // El tiempo de la salida en curso solo existe cuando Comteco registra su retorno.
        $this->assertSame([2, 20], [$data['day']['exits'], $data['day']['minutes']]);
    }

    public function test_solo_cuenta_las_salidas_propias(): void
    {
        $this->travelTo(now()->setDate(2025, 10, 15)->setTime(14, 0));
        $this->history([
            $this->leave('2025-10-15 09:00:00', '2025-10-15 10:00:00', ['COD_EMPLEADO' => '5']),
        ]);

        $data = $this->stats()->json('data');

        $this->assertSame(0, $data['month']['exits']);
    }

    public function test_ignora_las_filas_con_fechas_ilegibles(): void
    {
        $this->travelTo(now()->setDate(2025, 10, 15)->setTime(14, 0));
        $this->history([
            $this->leave('2025-10-15 09:00:00', '2025-10-15 09:10:00'),
            $this->leave('15/10/2025 10:00', '2025-10-15 10:10:00'),
            $this->leave('2025-10-15 11:00:00', 'ayer'),
            $this->leave('2025-02-31 11:00:00', null),
        ]);

        $data = $this->stats()->json('data');

        $this->assertSame([1, 10], [$data['day']['exits'], $data['day']['minutes']]);
    }

    public function test_filtra_por_un_rango_de_fechas(): void
    {
        $this->travelTo(now()->setDate(2025, 10, 15)->setTime(14, 0));
        $this->history([
            $this->leave('2025-10-15 09:00:00', '2025-10-15 09:30:00'), // fuera del rango
            $this->leave('2025-10-13 10:00:00', '2025-10-13 11:00:00'), // 60 min
            $this->leave('2025-10-12 23:30:00', '2025-10-13 00:10:00'), // 40 min, sale el día 12
            $this->leave('2025-10-12 08:00:00', '2025-10-12 08:20:00'), // 20 min
        ]);

        $range = $this->stats('?from=2025-10-12&to=2025-10-13')->assertOk()->json('data.range');

        $this->assertSame([3, 120], [$range['exits'], $range['minutes']]);
        $this->assertSame(['2025-10-12', '2025-10-13'], [$range['from'], $range['to']]);
    }

    public function test_las_advertencias_sin_retorno_respetan_el_rango_y_omiten_hoy(): void
    {
        $this->travelTo(now()->setDate(2025, 10, 15)->setTime(14, 0));
        $this->history([
            $this->leave('2025-10-14 09:00:00', null), // ayer, sin retorno
            $this->leave('2025-10-08 09:00:00', null, ['COD_MOTIVO' => 'DESCONOCIDO']), // semana pasada, sin retorno
            $this->leave('2025-10-15 09:00:00', null), // hoy: aún puede marcar retorno
        ]);

        $inRange = $this->stats('?from=2025-10-07&to=2025-10-09')->assertOk()->json('data.range.unreturned_leaves');
        $this->assertCount(1, $inRange);
        $this->assertStringStartsWith('2025-10-08', $inRange[0]['date']);
        // Un motivo que el catálogo local no conoce se muestra con el código de Comteco.
        $this->assertSame('DESCONOCIDO', $inRange[0]['reason']);

        $withToday = $this->stats('?from=2025-10-14&to=2025-10-15')->json('data.range.unreturned_leaves');
        $this->assertCount(1, $withToday); // solo ayer; hoy se omite
        $this->assertSame('Trámite', $withToday[0]['reason']);

        $none = $this->stats('?from=2025-10-01&to=2025-10-05')->json('data.range.unreturned_leaves');
        $this->assertSame([], $none);
    }

    public function test_una_salida_anterior_a_hoy_sin_retorno_no_cuenta_ni_suma_minutos(): void
    {
        $this->travelTo(now()->setDate(2025, 10, 15)->setTime(14, 0));
        $this->history([$this->leave('2025-10-14 09:00:00', null)]);

        $data = $this->stats()->json('data');

        $this->assertSame([0, 0], [$data['week']['exits'], $data['week']['minutes']]);
    }

    public function test_reporta_un_fallo_del_historial_como_error_temporal(): void
    {
        Http::fake([self::HISTORY_URL.'?*' => Http::response('caído', 503)]);

        $this->stats()->assertStatus(502)->assertJsonPath('code', 'LEAVE_HISTORY_UNAVAILABLE');
    }

    public function test_rechaza_un_rango_invalido(): void
    {
        $client = $this->signIn($this->employee, ClientPlatform::MOBILE);

        $client->getJson('/api/me/leave-stats?from=2025-10-13&to=2025-10-12')->assertStatus(422);
        $client->getJson('/api/me/leave-stats?from=2025-10-13')->assertStatus(422);
    }

    public function test_la_web_no_usa_la_ruta_de_estadisticas_movil(): void
    {
        $this->signIn($this->employee, ClientPlatform::WEB)->getJson('/api/me/leave-stats')->assertStatus(403);
    }

    public function test_me_incluye_foto_y_cargo_del_servicio_de_terceros(): void
    {
        Http::fake(['*' => Http::response([
            'status' => 0, 'photo' => 'https://rh.example/foto.jpg', 'rolName' => 'Funcionario', 'area' => 'TI',
        ])]);

        $this->signIn($this->employee, ClientPlatform::MOBILE)->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.photo_url', 'https://rh.example/foto.jpg')
            ->assertJsonPath('user.job_title', 'Funcionario')
            ->assertJsonPath('user.area', 'TI')
            ->assertJsonPath('user.role.name', 'EMPLOYEE');
    }

    public function test_si_el_servicio_de_terceros_falla_no_hay_foto_pero_todo_funciona(): void
    {
        Http::fake(['*' => Http::response('caído', 503)]);

        $this->signIn($this->employee, ClientPlatform::MOBILE)->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.photo_url', null)
            ->assertJsonPath('user.job_title', null);
    }

    public function test_solo_se_aceptan_fotos_con_url_web(): void
    {
        Http::fake(['*' => Http::response(['status' => 0, 'photo' => 'javascript:alert(1)', 'rolName' => 'X'])]);

        $this->signIn($this->employee, ClientPlatform::MOBILE)->getJson('/api/auth/me')
            ->assertJsonPath('user.photo_url', null);
    }
}
