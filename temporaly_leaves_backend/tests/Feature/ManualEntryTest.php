<?php

namespace Tests\Feature;

use App\Models\LeaveReason;
use App\Models\Premise;
use App\Models\Record;
use App\Models\Role;
use App\Models\User;
use App\Repositories\UserRepository;
use App\Services\Leave\LeaveLimitService;
use App\Support\ClientPlatform;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Tests\Concerns\SignsInWithDevice;
use Tests\TestCase;

/** Ingreso manual (item + carnet) desde la pantalla del responsable. Todo el servicio externo se simula. */
class ManualEntryTest extends TestCase
{
    use RefreshDatabase;
    use SignsInWithDevice;

    private User $manager;

    private Premise $premise;

    private int $reasonPremiseId;

    /** @var array<string, callable> */
    private array $external = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.external_api' => [
            'key' => 'k',
            'login_url' => 'https://ext.test/login',
            'login_carnet_url' => 'https://ext.test/login-carnet',
            'employee_url' => 'https://ext.test/employee',
            'reasons_url' => 'https://ext.test/reasons',
            'checkout_url' => 'https://ext.test/checkout',
            'register_checkout_url' => 'https://ext.test/register',
            'leave_history_url' => 'https://ext.test/history',
        ]]);

        $employee = Role::create(['name' => Role::EMPLOYEE]);
        $managerRole = Role::create(['name' => Role::MANAGE_PREMISE]);
        $this->premise = Premise::create(['name' => 'Prado', 'latitude' => -17.39, 'longitude' => -66.15]);
        $this->manager = User::create([
            'external_identifier' => 'm', 'name' => 'Marta', 'item' => 9, 'role_id' => $managerRole->role_id,
            'username' => 'marta', 'password' => bcrypt('x'), 'premise_id' => $this->premise->premise_id,
        ]);
        $reason = LeaveReason::create(['name' => 'Trámite', 'code' => 'T']);
        $this->reasonPremiseId = DB::table('reason_premise')->insertGetId([
            'reason_id' => $reason->reason_id, 'premise_id' => $this->premise->premise_id,
        ]);
        unset($employee);

        $this->fakeExternal();
    }

    private function fakeExternal(array $overrides = []): void
    {
        $this->external = array_merge([
            'carnet' => fn () => Http::response(['error' => 0, 'message' => 'OK', 'data' => ['item' => '2057', 'documento' => '1234567', 'nombre' => 'Juan Pérez']]),
            'employee' => fn () => Http::response(['status' => 0, 'name' => 'Juan Pérez', 'item' => 2057]),
            'checkout' => fn () => Http::response(['error' => -1, 'data' => []]),
            // Salida: Comteco responde con la solicitud abierta (sin fecha de retorno).
            'register' => fn () => Http::response(self::registered('2026-03-02 08:15:30', null)),
            'history' => fn () => Http::response(['error' => 0, 'data' => []]),
        ], $overrides);

        $routes = [
            'carnet' => 'https://ext.test/login-carnet',
            'employee' => 'https://ext.test/employee',
            'checkout' => 'https://ext.test/checkout',
            'register' => 'https://ext.test/register',
            'history' => 'https://ext.test/history',
        ];

        Http::fake(function (HttpRequest $request) use ($routes) {
            foreach ($routes as $key => $url) {
                if (str_starts_with($request->url(), $url)) {
                    return ($this->external[$key])($request);
                }
            }

            return Http::response(['status' => 1]);
        });
    }

    /** Respuesta real de registerCheckout: la solicitud con sus dos fechas. */
    private static function registered(string $leftAt, ?string $returnedAt, string $requestId = '77'): array
    {
        return [
            'error' => 0,
            'message' => 'Ok',
            'data' => [[
                'id_solicitud' => $requestId,
                'nro_item' => '2057',
                'cod_motivo' => 'T',
                'predio' => 'PRADO',
                'fecha_salida' => $leftAt,
                'fecha_retorno' => $returnedAt,
            ]],
        ];
    }

    private function asManager()
    {
        return $this->signIn($this->manager, ClientPlatform::WEB);
    }

    private function validateEntry(array $body = [])
    {
        return $this->asManager()->postJson('/api/manager/manual-entry/validate', $body + ['item' => '2057', 'carnet' => '1234567']);
    }

    public function test_valida_item_y_carnet_y_entrega_los_motivos_del_predio(): void
    {
        Redis::shouldReceive('setex')->once();
        Redis::shouldReceive('ttl')->andReturn(40);

        $this->validateEntry()->assertOk()
            ->assertJsonPath('action', 'showReasons')
            ->assertJsonPath('person', 'Juan Pérez')
            ->assertJsonPath('premise', 'Prado')
            ->assertJsonPath('reasons', ['Trámite'])
            ->assertJsonStructure(['leaveTicket', 'leaveTicketTTL']);

        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://ext.test/login-carnet'
            && $r['in_item'] === '2057' && $r['in_documento'] === '1234567');
        // La persona se crea localmente con lo que devolvió el sistema externo.
        $this->assertDatabaseHas('users', ['item' => 2057, 'name' => 'Juan Pérez', 'external_identifier' => 'manual-2057']);
    }

    public function test_marca_los_motivos_que_la_persona_ya_agoto(): void
    {
        Redis::shouldReceive('setex')->once();
        Redis::shouldReceive('ttl')->andReturn(40);

        $person = User::create([
            'external_identifier' => 'p', 'name' => 'Juan Pérez', 'item' => 2057,
            'role_id' => Role::where('name', Role::EMPLOYEE)->value('role_id'),
        ]);
        Record::create([
            'user_id' => $person->user_id, 'reason_premise_id' => $this->reasonPremiseId,
            'leave_time' => now()->startOfDay()->addHour(), 'return_time' => now()->startOfDay()->addHours(2),
        ]);
        app(LeaveLimitService::class)->savePolicy('day', null, 'day', 'general', 1);

        $this->validateEntry()->assertOk()
            ->assertJsonPath('reasons', ['Trámite'])
            ->assertJsonPath('blocked_reasons.0.name', 'Trámite')
            ->assertJsonPath('blocked_reasons.0.limit', 1);
    }

    public function test_item_o_carnet_incorrectos_se_rechazan(): void
    {
        $this->fakeExternal(['carnet' => fn () => Http::response(['error' => 1, 'message' => 'Verifique Nro ITEM y/o Nro Documento'])]);

        $this->validateEntry()->assertStatus(422)->assertJsonPath('code', 'MANUAL_ENTRY_INVALID');
        $this->assertDatabaseMissing('users', ['item' => 2057]);
    }

    public function test_quien_entro_manualmente_puede_luego_iniciar_sesion_sin_duplicarse(): void
    {
        $role = Role::firstWhere('name', Role::EMPLOYEE);
        $manual = User::create(['external_identifier' => 'manual-2057', 'name' => 'Juan Pérez', 'item' => 2057, 'role_id' => $role->role_id]);

        $user = app(UserRepository::class)->upsertFromExternal('tok-real', 'Juan Pérez', '2057');

        $this->assertSame($manual->user_id, $user->user_id);
        $this->assertSame('tok-real', $user->fresh()->external_identifier);
        $this->assertSame(1, User::where('item', 2057)->count());
    }

    public function test_servicio_externo_caido_devuelve_error_temporal(): void
    {
        $this->fakeExternal(['carnet' => fn () => throw new ConnectionException('x')]);

        $this->validateEntry()->assertStatus(502)->assertJsonPath('code', 'MANUAL_ENTRY_SERVICE_UNAVAILABLE');
    }

    public function test_si_ya_esta_fuera_registra_su_retorno(): void
    {
        $role = Role::firstWhere('name', Role::EMPLOYEE);
        $person = User::create(['external_identifier' => 'tok-2057', 'name' => 'Juan Pérez', 'item' => 2057, 'role_id' => $role->role_id]);
        $record = Record::create([
            'user_id' => $person->user_id, 'reason_premise_id' => $this->reasonPremiseId,
            'leave_time' => '2026-03-02 07:00:05', 'return_time' => null,
        ]);
        $this->fakeExternal([
            'checkout' => fn () => Http::response(self::registered('2026-03-02 08:14:30', null)),
            'register' => fn () => Http::response(self::registered('2026-03-02 08:14:30', '2026-03-02 08:15:30')),
        ]);

        // Ambas horas y el tiempo fuera son las de Comteco, no la de la base
        // local (que dice 07:00:05 y daría más de una hora).
        $this->validateEntry()->assertOk()
            ->assertJsonPath('action', 'showHome')
            ->assertJsonPath('left_at', '2026-03-02T08:14:30-04:00')
            ->assertJsonPath('returned_at', '2026-03-02T08:15:30-04:00')
            ->assertJsonPath('seconds_away', 60);

        $this->assertSame('2026-03-02 08:15:30', $record->fresh()->return_time);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://ext.test/register'
            && $r['in_id_solicitud'] == 77 && $r['in_predio'] === 'PRADO');
    }

    public function test_el_tiempo_fuera_no_depende_del_reloj_del_servidor_ni_de_la_base_local(): void
    {
        // El servidor está 40 minutos adelantado respecto a Comteco.
        $this->travelTo(now()->setDate(2026, 3, 2)->setTime(8, 55, 0));
        $role = Role::firstWhere('name', Role::EMPLOYEE);
        $person = User::create(['external_identifier' => 'tok-2057', 'name' => 'Juan Pérez', 'item' => 2057, 'role_id' => $role->role_id]);
        Record::create([
            'user_id' => $person->user_id, 'reason_premise_id' => $this->reasonPremiseId,
            'leave_time' => '2026-03-02 08:10:00', 'return_time' => null,
        ]);
        $this->fakeExternal([
            'checkout' => fn () => Http::response(self::registered('2026-03-02 08:14:30', null)),
            'register' => fn () => Http::response(self::registered('2026-03-02 08:14:30', '2026-03-02 08:15:30')),
        ]);

        $this->validateEntry()->assertOk()
            ->assertJsonPath('left_at', '2026-03-02T08:14:30-04:00')
            ->assertJsonPath('returned_at', '2026-03-02T08:15:30-04:00')
            ->assertJsonPath('seconds_away', 60);
    }

    public function test_si_el_registro_no_trae_la_hora_se_consulta_el_historial_de_comteco(): void
    {
        $role = Role::firstWhere('name', Role::EMPLOYEE);
        $person = User::create(['external_identifier' => 'tok-2057', 'name' => 'Juan Pérez', 'item' => 2057, 'role_id' => $role->role_id]);
        Record::create([
            'user_id' => $person->user_id, 'reason_premise_id' => $this->reasonPremiseId,
            'leave_time' => '2026-03-02 08:14:30', 'return_time' => null,
        ]);
        $this->fakeExternal([
            'checkout' => fn () => Http::response(self::registered('2026-03-02 08:14:30', null)),
            'register' => fn () => Http::response(['error' => 0, 'message' => 'Ok', 'data' => []]),
            'history' => fn () => Http::response(['error' => 0, 'data' => [
                ['ID_SOLICITUD' => '12', 'COD_EMPLEADO' => '2057', 'COD_MOTIVO' => 'T',
                    'FECHA_SALIDA' => '2026-03-01 09:00:00', 'FECHA_RETORNO' => '2026-03-01 09:05:00', 'PREDIO' => 'PRADO'],
                ['ID_SOLICITUD' => '77', 'COD_EMPLEADO' => '2057', 'COD_MOTIVO' => 'T',
                    'FECHA_SALIDA' => '2026-03-02 08:14:30', 'FECHA_RETORNO' => '2026-03-02 08:16:00', 'PREDIO' => 'PRADO'],
            ]]),
        ]);

        $this->validateEntry()->assertOk()
            ->assertJsonPath('left_at', '2026-03-02T08:14:30-04:00')
            ->assertJsonPath('returned_at', '2026-03-02T08:16:00-04:00')
            ->assertJsonPath('seconds_away', 90);
    }

    public function test_si_comteco_no_informa_la_hora_no_se_inventa_ninguna(): void
    {
        $role = Role::firstWhere('name', Role::EMPLOYEE);
        $person = User::create(['external_identifier' => 'tok-2057', 'name' => 'Juan Pérez', 'item' => 2057, 'role_id' => $role->role_id]);
        $record = Record::create([
            'user_id' => $person->user_id, 'reason_premise_id' => $this->reasonPremiseId,
            'leave_time' => '2026-03-02 07:00:05', 'return_time' => null,
        ]);
        $this->fakeExternal([
            'checkout' => fn () => Http::response(['error' => 0, 'data' => [['id_solicitud' => 77]]]),
            'register' => fn () => Http::response(['error' => 0, 'message' => 'Ok', 'data' => []]),
            'history' => fn () => Http::response('caído', 503),
        ]);

        $this->validateEntry()->assertOk()
            ->assertJsonPath('action', 'showHome')
            ->assertJsonPath('left_at', null)
            ->assertJsonPath('returned_at', null)
            ->assertJsonPath('seconds_away', null);

        // El retorno sí queda cerrado en la base local (solo es un registro interno).
        $this->assertNotNull($record->fresh()->return_time);
    }

    public function test_con_varias_solicitudes_en_la_respuesta_se_usa_la_que_se_cerro(): void
    {
        $role = Role::firstWhere('name', Role::EMPLOYEE);
        $person = User::create(['external_identifier' => 'tok-2057', 'name' => 'Juan Pérez', 'item' => 2057, 'role_id' => $role->role_id]);
        Record::create([
            'user_id' => $person->user_id, 'reason_premise_id' => $this->reasonPremiseId,
            'leave_time' => '2026-03-02 08:14:30', 'return_time' => null,
        ]);
        $this->fakeExternal([
            'checkout' => fn () => Http::response(self::registered('2026-03-02 10:00:00', null)),
            'register' => fn () => Http::response(['error' => 0, 'message' => 'Ok', 'data' => [
                ['id_solicitud' => '5', 'fecha_salida' => '2026-03-02 07:00:00', 'fecha_retorno' => '2026-03-02 07:30:00'],
                ['id_solicitud' => '77', 'fecha_salida' => '2026-03-02 10:00:00', 'fecha_retorno' => '2026-03-02 10:02:00'],
            ]]),
        ]);

        $this->validateEntry()->assertOk()
            ->assertJsonPath('left_at', '2026-03-02T10:00:00-04:00')
            ->assertJsonPath('returned_at', '2026-03-02T10:02:00-04:00')
            ->assertJsonPath('seconds_away', 120);
    }

    public function test_confirmar_registra_la_salida_con_el_motivo_elegido(): void
    {
        $role = Role::firstWhere('name', Role::EMPLOYEE);
        $person = User::create(['external_identifier' => 'tok-2057', 'name' => 'Juan Pérez', 'item' => 2057, 'role_id' => $role->role_id]);
        Redis::shouldReceive('get')->with('leave-ticket:tk-1')->andReturn(json_encode([
            'user_id' => $person->user_id, 'premise_id' => $this->premise->premise_id,
        ]));
        Redis::shouldReceive('del')->once()->with('leave-ticket:tk-1');

        $this->asManager()->postJson('/api/manager/manual-entry/confirm', [
            'item' => '2057', 'leaveTicket' => 'tk-1', 'reason' => 'Trámite',
        ])->assertOk()
            ->assertJsonPath('status', 0)
            ->assertJsonPath('left_at', '2026-03-02T08:15:30-04:00');

        $this->assertDatabaseHas('records', ['user_id' => $person->user_id, 'return_time' => null]);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://ext.test/register'
            && $r['in_motivo'] === 'T' && $r['in_predio'] === 'PRADO');
    }

    public function test_el_comprobante_de_otra_persona_no_sirve(): void
    {
        $role = Role::firstWhere('name', Role::EMPLOYEE);
        User::create(['external_identifier' => 'tok-2057', 'name' => 'Juan Pérez', 'item' => 2057, 'role_id' => $role->role_id]);
        $other = User::create(['external_identifier' => 'o', 'name' => 'Otro', 'item' => 5, 'role_id' => $role->role_id]);
        Redis::shouldReceive('get')->with('leave-ticket:tk-1')->andReturn(json_encode([
            'user_id' => $other->user_id, 'premise_id' => $this->premise->premise_id,
        ]));

        $this->asManager()->postJson('/api/manager/manual-entry/confirm', [
            'item' => '2057', 'leaveTicket' => 'tk-1', 'reason' => 'Trámite',
        ])->assertStatus(403);

        $this->assertDatabaseCount('records', 0);
    }

    public function test_solo_el_responsable_en_la_web_puede_usarlo(): void
    {
        $role = Role::firstWhere('name', Role::EMPLOYEE);
        $employee = User::create(['external_identifier' => 'e', 'name' => 'E', 'item' => 3, 'role_id' => $role->role_id]);

        $this->signIn($employee, ClientPlatform::MOBILE)
            ->postJson('/api/manager/manual-entry/validate', ['item' => '2057', 'carnet' => '1'])
            ->assertStatus(403);
    }

    public function test_valida_el_formato_del_item(): void
    {
        $this->validateEntry(['item' => 'abc'])->assertStatus(422);
        $this->validateEntry(['carnet' => ''])->assertStatus(422);
    }
}
