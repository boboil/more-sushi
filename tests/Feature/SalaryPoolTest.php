<?php

namespace Tests\Feature;

use App\Filament\Pages\Salary;
use App\Http\Controllers\Utils\PosterAuthController;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Role;
use App\Models\SalaryDay;
use App\Models\User;
use App\Models\WorkingHours;
use App\Services\Salary\PosterCashSync;
use App\Services\Salary\SalaryPool;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class SalaryPoolTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-09-01';

    /** Продажі Poster за днями: 'Ymd' => рядки dash.getCategoriesSales; null — помилка Poster. */
    private array $posterSales = [];

    /** Скільки разів сторінка/синк ходили в Poster. */
    private int $posterCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $poster = Mockery::mock(PosterAuthController::class);
        $poster->shouldReceive('getFinanceReport')->andReturnUsing(function (string $from, string $to) {
            $this->posterCalls++;
            $rows = array_key_exists($from, $this->posterSales) ? $this->posterSales[$from] : [];

            return $rows === null ? ['error' => 30, 'message' => 'Access token is invalid'] : ['response' => $rows];
        });
        $this->app->instance(PosterAuthController::class, $poster);
    }

    private function sale(string $category, int $revenueKopecks): array
    {
        return ['revenue' => (string) $revenueKopecks, 'profit' => '0', 'profit_netto' => '0', 'count' => '1', 'category_name' => $category, 'category_id' => '1'];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** 1 вересня з таблиці «Розрахунок_вересень»: каса 115 563, 8 людей на зміні. */
    public function test_day_matches_spreadsheet(): void
    {
        $sushi = $this->role('sushi', 'Сушист', 1.0);
        $admin = $this->role('shift_admin', 'Адміністратор', 1.0);
        $pizzaHelper = $this->role('pizza_helper', 'Помічник піццайоло', 0.85);
        $packer = $this->role('packer', 'Упаковщик', 0.7);

        $pool = app(SalaryPool::class);
        $date = CarbonImmutable::parse(self::DAY);
        $pool->setCash($date, 115563, null);

        $people = [
            ['Наконечний Д', $sushi, 12], ['Мірошніченко А', $sushi, 12], ['Борисенко А', $sushi, 5],
            ['Бабенко С', $sushi, 12], ['Ярмакович М', $admin, 12], ['Молотков О', $pizzaHelper, 12],
            ['Бессараб Ю', $packer, 12], ['Балак Вадим', $sushi, 12],
        ];
        $ids = [];
        foreach ($people as [$name, $role, $hours]) {
            $user = $this->employee($name, $role);
            $ids[$name] = $user->id;
            $pool->setHours($user->id, $date, $hours, WorkingHours::SOURCE_ADMIN, null);
        }
        // у штаті, але не працював
        $this->employee('Одарченко К', $admin);

        $report = $pool->month($date);
        $day = $report['days'][self::DAY];
        $byName = collect($report['employees'])->keyBy('name');

        $this->assertEqualsWithDelta(17334.45, $day['pool'], 0.001);
        $this->assertEqualsWithDelta(83.6, $day['weight'], 0.0001);
        $this->assertEqualsWithDelta(2488.20, $byName['Наконечний Д']['pay'], 0.01);
        $this->assertEqualsWithDelta(1036.75, $byName['Борисенко А']['pay'], 0.01);
        $this->assertEqualsWithDelta(2114.97, $byName['Молотков О']['pay'], 0.01);
        $this->assertEqualsWithDelta(1741.74, $byName['Бессараб Ю']['pay'], 0.01);
        $this->assertEqualsWithDelta(207.35, $byName['Наконечний Д']['perHour'], 0.01);
        $this->assertSame(0.0, $byName['Одарченко К']['pay']);
        $this->assertEqualsWithDelta(17334.45, $report['totals']['paid'], 0.01, 'весь фонд розподілено');
        $this->assertCount(9, $report['employees']);
    }

    public function test_cash_without_hours_is_flagged_and_percent_is_snapshotted(): void
    {
        $pool = app(SalaryPool::class);
        $pool->setCash(CarbonImmutable::parse('2026-09-02'), 10000, null);
        $pool->setPercent(20);
        $pool->setCash(CarbonImmutable::parse('2026-09-03'), 10000, null);

        $report = $pool->month(CarbonImmutable::parse(self::DAY));

        $this->assertTrue($report['days']['2026-09-02']['unallocated']);
        $this->assertEqualsWithDelta(1500, $report['days']['2026-09-02']['pool'], 0.001);
        $this->assertEqualsWithDelta(2000, $report['days']['2026-09-03']['pool'], 0.001);

        $pool->applyPercentToMonth(CarbonImmutable::parse(self::DAY), 20);
        $this->assertEqualsWithDelta(2000, $pool->month(CarbonImmutable::parse(self::DAY))['days']['2026-09-02']['pool'], 0.001);
    }

    public function test_employee_sees_and_edits_only_own_hours(): void
    {
        Carbon::setTestNow('2026-09-10 20:00:00');
        $sushi = $this->role('sushi', 'Сушист', 1.0);
        $me = $this->employee('Я', $sushi);
        $colleague = $this->employee('Колега', $sushi);
        WorkingHours::query()->create(['user_id' => $colleague->id, 'working_day' => '2026-09-10', 'hours' => 9, 'source' => 'self']);

        $this->getJson('/staff/hours')->assertUnauthorized();

        $this->actingAs($me)->withoutMiddleware(VerifyCsrfToken::class);
        $this->postJson('/staff/hours', ['date' => '2026-09-10', 'hours' => 11.5])
            ->assertOk()
            ->assertJsonPath('totalHours', 11.5)
            ->assertJsonPath('days.9.hours', 11.5)
            ->assertJsonPath('days.9.source', 'self');

        $response = $this->getJson('/staff/hours?month=2026-09')->assertOk();
        $this->assertSame(11.5, $response->json('totalHours'), 'години колеги не видно');
        $this->assertStringNotContainsString('Колега', $response->getContent());

        // не наперед і не давніше тижня
        $this->postJson('/staff/hours', ['date' => '2026-09-11', 'hours' => 8])->assertStatus(422);
        $this->postJson('/staff/hours', ['date' => '2026-09-02', 'hours' => 8])->assertStatus(422);
        $this->postJson('/staff/hours', ['date' => '2026-09-10', 'hours' => 30])->assertStatus(422);

        // години від адміністратора працівник не переписує
        app(SalaryPool::class)->setHours($me->id, CarbonImmutable::parse('2026-09-09'), 10, WorkingHours::SOURCE_ADMIN, null);
        $this->postJson('/staff/hours', ['date' => '2026-09-09', 'hours' => 12])->assertStatus(422);

        // 0 — видалити свій запис
        $this->postJson('/staff/hours', ['date' => '2026-09-10', 'hours' => 0])->assertOk()->assertJsonPath('days.9.hours', null);
        $this->assertSame(9.0, WorkingHours::query()->where('user_id', $colleague->id)->value('hours'));
    }

    public function test_employee_sees_only_own_pay(): void
    {
        Carbon::setTestNow('2026-12-10 20:00:00');
        $sushi = $this->role('sushi', 'Сушист', 1.0);
        $me = $this->employee('Я', $sushi);
        $colleague = $this->employee('Колега', $sushi);
        $cashier = $this->employee('Касир', $this->role('manager', 'кассир', 1.0));
        $pool = app(SalaryPool::class);
        $day = CarbonImmutable::parse('2026-12-09');
        $pool->setCash($day, 10000, null);               // фонд 1500
        $pool->setHours($me->id, $day, 10, WorkingHours::SOURCE_SELF, $me->id);
        $pool->setHours($colleague->id, $day, 5, WorkingHours::SOURCE_SELF, $colleague->id);

        $this->actingAs($me)->withoutMiddleware(VerifyCsrfToken::class);
        $response = $this->getJson('/staff/hours?month=2026-12')->assertOk()
            ->assertJsonPath('pay.total', 1000)
            ->assertJsonPath('pay.perHour', 100)
            ->assertJsonPath('days.8.pay', 1000)
            ->assertJsonPath('days.7.pay', null);
        $this->assertStringNotContainsString('500', $response->getContent(), 'суми колеги не видно');

        // касир, дивлячись чужий календар, грошей не бачить; свої — бачить
        $this->actingAs($cashier);
        $this->getJson('/staff/hours?month=2026-12&user_id=' . $me->id)->assertOk()->assertJsonPath('pay', null)->assertJsonPath('days.8.pay', null);
        $this->getJson('/staff/hours?month=2026-12')->assertOk()->assertJsonPath('pay.total', 0);
    }

    public function test_cashier_enters_hours_for_other_staff(): void
    {
        Carbon::setTestNow('2026-12-10 20:00:00');
        $cashier = $this->employee('Касир', $this->role('manager', 'кассир', 1.0));
        $sushi = $this->role('sushi', 'Сушист', 1.0);
        $worker = $this->employee('Працівник', $sushi);
        $other = $this->employee('Інший', $sushi);
        $pool = app(SalaryPool::class);
        $pool->setHours($worker->id, CarbonImmutable::parse('2026-12-08'), 10, WorkingHours::SOURCE_ADMIN, null);
        $pool->setHours($worker->id, CarbonImmutable::parse('2026-12-10'), 6, WorkingHours::SOURCE_ADMIN, null);

        // працівник не бачить списку і не може вносити іншим
        $this->actingAs($other)->withoutMiddleware(VerifyCsrfToken::class);
        $this->getJson('/staff/hours')->assertOk()->assertJsonPath('staff', null);
        $this->getJson('/staff/hours?user_id=' . $worker->id)->assertForbidden();
        $this->postJson('/staff/hours', ['date' => '2026-12-10', 'hours' => 5, 'user_id' => $worker->id])->assertForbidden();

        $this->actingAs($cashier);
        $staff = $this->getJson('/staff/hours')->assertOk()->json('staff');
        $this->assertEqualsCanonicalizing(['Касир', 'Працівник', 'Інший'], array_column($staff, 'name'));

        $this->getJson('/staff/hours?month=2026-12&user_id=' . $worker->id)->assertOk()
            ->assertJsonPath('name', 'Працівник')->assertJsonPath('asCashier', true)
            ->assertJsonPath('days.7.editable', false)   // 8.12 від адміністратора
            ->assertJsonPath('days.9.editable', true);   // сьогодні — можна

        // проставити порожній минулий день, змінити сьогоднішні години адміністратора
        $this->postJson('/staff/hours', ['date' => '2026-12-09', 'hours' => 11, 'user_id' => $worker->id])->assertOk()->assertJsonPath('days.8.source', 'cashier');
        $this->postJson('/staff/hours', ['date' => '2026-12-10', 'hours' => 12, 'user_id' => $worker->id])->assertOk()->assertJsonPath('days.9.hours', 12);
        $this->postJson('/staff/hours', ['date' => '2026-12-08', 'hours' => 12, 'user_id' => $worker->id])->assertStatus(422);
        $this->postJson('/staff/hours', ['date' => '2026-12-11', 'hours' => 8, 'user_id' => $worker->id])->assertStatus(422);
        $this->postJson('/staff/hours', ['date' => '2026-12-02', 'hours' => 8, 'user_id' => $worker->id])->assertStatus(422);
        $this->assertSame($cashier->id, WorkingHours::query()->where('user_id', $worker->id)->whereDate('working_day', '2026-12-09')->value('entered_by'));

        // години від касира працівник сам не переписує
        $this->actingAs($worker);
        $this->postJson('/staff/hours', ['date' => '2026-12-09', 'hours' => 4])->assertStatus(422)->assertJsonPath('message', 'Години за цей день уже вніс касир — зверніться до нього, щоб змінити.');
        $this->getJson('/staff/hours?month=2026-12')->assertOk()->assertJsonPath('totalHours', 33);
    }

    public function test_first_month_backfill_window(): void
    {
        $me = $this->employee('Я', $this->role('sushi', 'Сушист', 1.0));
        $this->actingAs($me)->withoutMiddleware(VerifyCsrfToken::class);

        // листопад — запуск: можна з 1 листопада, хоч це давніше тижня
        Carbon::setTestNow('2026-11-23 12:00:00');
        $this->getJson('/staff/hours?month=2026-11')->assertOk()->assertJsonPath('editFrom', '2026-11-01')->assertJsonPath('days.0.editable', true);
        $this->postJson('/staff/hours', ['date' => '2026-11-01', 'hours' => 8])->assertOk();
        $this->postJson('/staff/hours', ['date' => '2026-10-31', 'hours' => 8])->assertStatus(422);

        // 30.11 ще відкрито, з грудня — знову лише 7 днів
        Carbon::setTestNow('2026-11-30 23:00:00');
        $this->postJson('/staff/hours', ['date' => '2026-11-02', 'hours' => 8])->assertOk();
        Carbon::setTestNow('2026-12-01 09:00:00');
        $this->postJson('/staff/hours', ['date' => '2026-11-03', 'hours' => 8])->assertStatus(422);
        $this->postJson('/staff/hours', ['date' => '2026-11-24', 'hours' => 8])->assertOk();
    }

    public function test_admin_page_saves_day_and_keeps_self_marks(): void
    {
        Carbon::setTestNow('2026-09-05 12:00:00');
        $sushi = $this->role('sushi', 'Сушист', 1.0);
        $packer = $this->role('packer', 'Упаковщик', 0.7);
        $a = $this->employee('Анна', $sushi);
        $b = $this->employee('Богдан', $packer);
        WorkingHours::query()->create(['user_id' => $a->id, 'working_day' => '2026-09-05', 'hours' => 12, 'source' => 'self', 'entered_by' => $a->id]);

        // каса за 5.09 приходить з Poster: 15 000 + 5 000 потрібних категорій, напої «Кава» не рахуються
        $this->posterSales['20260905'] = [$this->sale('Роли', 1500000), $this->sale('ПРЕМІУМ Роли та Сети ', 500000), $this->sale('Кава', 99900)];

        $owner = $this->employee('Власник', $this->role('admin', 'Адміністратор', null));
        $this->actingAs($owner)->get('/admin/salary?month=2026-09')->assertOk()->assertSee('Анна')->assertSee('Богдан');
        $this->assertEqualsWithDelta(20000, (float) SalaryDay::query()->whereDate('date', '2026-09-05')->value('cash'), 0.001, 'каса підтягнулась при відкритті сторінки');
        $this->assertSame(5, SalaryDay::query()->count(), 'синхронізовано 1–5 вересня, без майбутніх днів');

        $page = Livewire::test(Salary::class, ['month' => '2026-09'])->mountAction('editDay', ['date' => '2026-09-05']);
        $page->assertSet('mountedActions.0.data.hours.' . $a->id, 12.0, 'години працівника підставлені у форму');
        $page->assertSet('mountedActions.0.data.cash', 20000.0);
        $this->callMounted($page, ['cash' => 1, 'hours.' . $b->id => 10]);

        $this->assertEqualsWithDelta(20000, (float) SalaryDay::query()->whereDate('date', '2026-09-05')->value('cash'), 0.001, 'касу вручну не змінити');
        $this->assertSame('self', WorkingHours::query()->where('user_id', $a->id)->value('source'), 'не змінені години лишаються «від працівника»');
        $this->assertSame('admin', WorkingHours::query()->where('user_id', $b->id)->value('source'));

        $report = app(SalaryPool::class)->month(CarbonImmutable::parse('2026-09-01'));
        // фонд 3000: Анна 12 × 1 = 12, Богдан 10 × 0.7 = 7
        $this->assertEqualsWithDelta(3000 * 12 / 19, collect($report['employees'])->firstWhere('name', 'Анна')['pay'], 0.01);
    }

    public function test_poster_sync_skips_closed_days_and_reports_failures(): void
    {
        Carbon::setTestNow('2026-09-03 10:00:00');
        $this->posterSales['20260901'] = [$this->sale('Піца', 1000000)];
        $this->posterSales['20260902'] = [$this->sale('сети', 250050)];
        $sync = app(PosterCashSync::class);

        $this->assertSame(['synced' => 3, 'failed' => []], $sync->syncMonth(CarbonImmutable::parse(self::DAY)));
        $this->assertEqualsWithDelta(2500.5, (float) SalaryDay::query()->whereDate('date', '2026-09-02')->value('cash'), 0.001);
        $this->assertEqualsWithDelta(0, (float) SalaryDay::query()->whereDate('date', '2026-09-03')->value('cash'), 0.001);

        // через годину: 1.09 і 2.09 закриті (синк 3.09 о 10:00 — пізніше ніж 06:00 наступного дня), перечитується лише сьогодні
        Carbon::setTestNow('2026-09-03 11:00:00');
        $this->posterCalls = 0;
        $this->assertSame(1, $sync->syncMonth(CarbonImmutable::parse(self::DAY))['synced']);
        $this->assertSame(1, $this->posterCalls);

        // о 05:00 4.09 вчорашній день (3.09) ще не закритий — зміна могла закритись після півночі
        Carbon::setTestNow('2026-09-04 05:00:00');
        $this->posterCalls = 0;
        $sync->syncMonth(CarbonImmutable::parse(self::DAY));
        $this->assertSame(2, $this->posterCalls, '3.09 і 4.09');

        // --force перечитує все; помилка Poster не стирає збережену касу
        $this->posterSales['20260901'] = null;
        $result = $sync->syncMonth(CarbonImmutable::parse(self::DAY), true);
        $this->assertSame(['2026-09-01'], $result['failed']);
        $this->assertEqualsWithDelta(10000, (float) SalaryDay::query()->whereDate('date', '2026-09-01')->value('cash'), 0.001);

        $this->artisan('salary:sync-cash', ['--month' => '2026-09'])->assertExitCode(0);
    }

    public function test_cashiers_get_bonus_from_salads_and_drinks(): void
    {
        Carbon::setTestNow('2026-12-02 12:00:00');
        $cashierRole = $this->role('manager', 'кассир', 1.0);
        $first = $this->employee('Касир 1', $cashierRole);
        $second = $this->employee('Касир 2', $cashierRole);
        $sushi = $this->employee('Сушист', $this->role('sushi', 'Сушист', 1.0));
        $pool = app(SalaryPool::class);
        $day = CarbonImmutable::parse('2026-12-01');
        foreach ([[$first, 10], [$second, 5], [$sushi, 15]] as [$user, $hours]) {
            $pool->setHours($user->id, $day, $hours, WorkingHours::SOURCE_ADMIN, null);
        }

        // день закрито ще до появи надбавки — має перечитатись сам
        SalaryDay::query()->create(['date' => '2026-12-01', 'cash' => 1, 'pool_percent' => 15, 'synced_at' => now()]);
        $sales = [$this->sale('Роли', 900000), $this->sale('Холодні напої', 100000), $this->sale('Салати', 2000000), $this->sale('Салати Шевченко', 5000000)];
        $this->posterSales['20261201'] = $sales;
        app(PosterCashSync::class)->syncMonth($day);

        $report = $pool->month($day);
        $byName = collect($report['employees'])->keyBy('name');

        // фонд: (9000 + 1000) × 15% = 1500; надбавка: 20000 × 1,5% + 1000 × 2% = 320
        $this->assertEqualsWithDelta(1500, $report['days']['2026-12-01']['pool'], 0.001);
        $this->assertEqualsWithDelta(320, $report['days']['2026-12-01']['bonus'], 0.001);
        $this->assertEqualsWithDelta(500 + 320 * 10 / 15, $byName['Касир 1']['pay'], 0.01);
        $this->assertEqualsWithDelta(250 + 320 * 5 / 15, $byName['Касир 2']['pay'], 0.01);
        $this->assertEqualsWithDelta(750, $byName['Сушист']['pay'], 0.01);
        $this->assertEqualsWithDelta(1820, $report['totals']['paid'], 0.02);

        $owner = $this->employee('Власник', $this->role('admin', 'Адміністратор', null));
        $this->actingAs($owner)->get('/admin/salary?month=2026-12')->assertOk()->assertSee('Надбавка касирам');

        // до грудня правило не діє, навіть якщо касу перечитати
        $this->posterSales['20261130'] = $sales;
        app(PosterCashSync::class)->syncMonth(CarbonImmutable::parse('2026-11-30'), true);
        $this->assertEqualsWithDelta(0, $pool->month(CarbonImmutable::parse('2026-11-30'))['totals']['bonus'], 0.001);
    }

    public function test_settings_and_access(): void
    {
        $role = $this->role('sushi', 'Сушист', null);
        $owner = $this->employee('Власник', $this->role('admin', 'Адміністратор', null));
        $manager = $this->employee('Менеджер', $this->role('manager', 'Менеджер', null));

        $this->actingAs($manager)->get('/admin/salary')->assertForbidden();
        $this->actingAs($manager)->get('/admin/rates')->assertNotFound();

        $this->actingAs($owner);
        $page = Livewire::test(Salary::class)->mountAction('settings');
        $this->callMounted($page, ['percent' => 12, 'apply_to_month' => false, 'roles.' . $role->id => 0.8]);

        $this->assertSame(12.0, app(SalaryPool::class)->percent());
        $this->assertSame('0.80', $role->fresh()->salary_coefficient);
    }

    /** Заповнити поля відкритої модалки і натиснути «Зберегти». */
    private function callMounted($page, array $data): void
    {
        foreach ($data as $key => $value) {
            $page->set('mountedActions.0.data.' . $key, $value);
        }
        $page->callMountedAction()->assertHasNoActionErrors()->assertSet('mountedActions', []);
    }

    private function role(string $name, string $label, ?float $coefficient): Role
    {
        return Role::query()->create(['name' => $name, 'label' => $label, 'salary_coefficient' => $coefficient]);
    }

    private function employee(string $name, Role $role): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->roles()->attach($role);

        return $user->load('roles');
    }
}
