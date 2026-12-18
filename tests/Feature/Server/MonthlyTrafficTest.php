<?php

namespace Tests\Feature\Server;

use App\Http\Controllers\V2\Admin\Server\ManageController;
use App\Http\Controllers\V2\Admin\StatController;
use App\Http\Controllers\V2\Server\ServerController;
use App\Jobs\StatServerJob;
use App\Models\Server;
use App\Models\StatServer;
use App\Models\StatUser;
use App\Models\StatUserServer;
use App\Models\User;
use App\Services\ServerService;
use App\Services\StatisticalService;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MonthlyTrafficTest extends TestCase
{
    use RefreshDatabase;

    public function createApplication()
    {
        $app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $app->afterBootstrapping(LoadConfiguration::class, function ($app) {
            $socket = getenv('XBOARD_MONTHLY_TRAFFIC_TEST_MYSQL_SOCKET');
            $app->instance('env', 'testing');
            $app['config']->set([
                'database.default' => $socket ? 'mysql' : 'sqlite',
                'database.connections.sqlite.database' => ':memory:',
                'database.connections.mysql.url' => null,
                'database.connections.mysql.unix_socket' => $socket ?: '',
                'database.connections.mysql.database' => 'xboard_monthly_phpunit',
                'database.connections.mysql.username' => 'root',
                'database.connections.mysql.password' => '',
                'cache.default' => 'array',
                'session.driver' => 'array',
                'queue.default' => 'sync',
                'app.key' => 'base64:' . base64_encode(str_repeat('a', 32)),
            ]);
        });
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock(StatisticalService::class);
    }

    private function node(string $name, array $attributes = []): Server
    {
        return Server::create($attributes + [
            'name' => $name,
            'type' => 'vless',
            'rate' => 1.5,
            'host' => 'node.example.test',
            'port' => '443',
            'server_port' => 443,
            'show' => true,
            'group_ids' => ['5'],
            'u' => 1000,
            'd' => 1000,
        ]);
    }

    private function customer(): User
    {
        return User::findOrFail(DB::table('v2_user')->insertGetId([
            'email' => 'customer@example.test',
            'password' => 'test',
            'token' => Str::random(32),
            'uuid' => (string) Str::uuid(),
            'group_id' => 5,
            'created_at' => time(),
            'updated_at' => time(),
        ]));
    }

    private function nodes(): array
    {
        return collect(json_decode(app(ManageController::class)->getNodes(new Request())->getContent(), true)['data'])
            ->keyBy('id')->all();
    }

    private function delivered(User $user): array
    {
        $servers = ServerService::getAvailableServers($user);
        $this->assertTrue(array_is_list($servers));

        return array_column($servers, 'id');
    }

    private function addServerStat(int $nodeId, int $when, int $u, int $d): void
    {
        StatServer::create([
            'server_id' => $nodeId, 'server_type' => 'vless', 'record_type' => 'd',
            'record_at' => $when, 'u' => $u, 'd' => $d,
        ]);
    }

    public function test_monthly_totals_limits_and_single_and_batch_reset(): void
    {
        $customer = $this->customer();
        $first = $this->node('Capped', ['transfer_enable' => 100, 'sort' => 1]);
        $second = $this->node('Unlimited', ['transfer_enable' => 0, 'sort' => 2]);
        $third = $this->node('Under cap', ['transfer_enable' => 10, 'sort' => 3]);
        $deleted = $this->node('Deleted');
        $deleted->delete();
        $this->node('Hidden', ['show' => false]);
        $this->node('Other group', ['group_ids' => ['6']]);

        $start = strtotime(date('Y-m-01'));
        $this->addServerStat($first->id, $start, 30, 70);
        $this->addServerStat($second->id, $start, 100, 100);
        $this->addServerStat($first->id, $start - 1, 150, 150);
        $this->addServerStat($first->id, time() + 3600, 150, 150);
        $this->addServerStat($deleted->id, $start, 150, 150);

        $listed = $this->nodes();
        $dashboard = app(StatController::class)->getStats()['data']['monthTraffic'];
        $this->assertEquals(['upload' => 130, 'download' => 170, 'total' => 300], $dashboard);
        $this->assertEquals($dashboard['upload'], array_sum(array_column($listed, 'u')));
        $this->assertEquals($dashboard['download'], array_sum(array_column($listed, 'd')));
        $this->assertSame([$second->id, $third->id], $this->delivered($customer));

        $manage = app(ManageController::class);
        $this->assertSame(200, $manage->resetTraffic(new Request(['id' => $first->id]))->getStatusCode());
        $this->assertSame(30, $first->refresh()->monthly_traffic_offset_u);
        $this->assertSame(70, $first->monthly_traffic_offset_d);
        $this->assertSame([$first->id, $second->id, $third->id], $this->delivered($customer));
        $this->assertSame(0, $this->nodes()[$first->id]['d']);
        $this->assertEquals($dashboard, app(StatController::class)->getStats()['data']['monthTraffic']);

        (new StatServerJob($first->toArray(), [[8, 9]], 'vless'))->handle();
        Cache::forget('server-monthly-traffic:' . date('Y-m'));
        $this->assertSame(8, $this->nodes()[$first->id]['u']);
        $this->assertSame(9, $this->nodes()[$first->id]['d']);
        $dashboard = app(StatController::class)->getStats()['data']['monthTraffic'];

        $this->assertSame(200, $manage->batchResetTraffic(new Request(['ids' => [$first->id, $second->id]]))->getStatusCode());
        foreach ([$first, $second] as $node) {
            $this->assertSame([0, 0], [$node->refresh()->u, $node->d]);
            $listed = $this->nodes()[$node->id];
            $this->assertSame([0, 0], [$listed['u'], $listed['d']]);
        }
        $this->assertSame([$first->id, $second->id, $third->id], $this->delivered($customer));
        $this->assertEquals($dashboard, app(StatController::class)->getStats()['data']['monthTraffic']);

        $this->assertSame(200, $manage->copy(new Request(['id' => $second->id]))->getStatusCode());
        $copy = Server::latest('id')->firstOrFail();
        $this->assertNull($copy->monthly_traffic_reset_month);
        $this->assertSame([0, 0], [$copy->monthly_traffic_offset_u, $copy->monthly_traffic_offset_d]);
    }

    public function test_previous_month_offset_expires_and_current_offsets_are_clamped(): void
    {
        $server = $this->node('Rollover', [
            'monthly_traffic_reset_month' => date('Y-m', strtotime('first day of last month')),
            'monthly_traffic_offset_u' => 500,
            'monthly_traffic_offset_d' => 600,
        ]);
        $this->assertSame(['u' => 0, 'd' => 0], ServerService::resolveEffectiveMonthlyTraffic($server, []));
        $this->assertSame(['u' => 8, 'd' => 9], ServerService::resolveEffectiveMonthlyTraffic($server, ['u' => 8, 'd' => 9]));
        $server->monthly_traffic_reset_month = date('Y-m');
        $this->assertSame(['u' => 0, 'd' => 9], ServerService::resolveEffectiveMonthlyTraffic($server, ['u' => 8, 'd' => 609]));
    }

    public function test_dual_write_admin_pagination_legacy_api_and_cleanup(): void
    {
        $user = $this->customer();
        $first = $this->node('First');
        $second = $this->node('Second');
        $day = strtotime(date('Y-m-d'));
        $legacy = ['user_id' => $user->id, 'server_rate' => 1.5, 'u' => 1, 'd' => 2, 'record_type' => 'd', 'record_at' => $day];
        StatUser::create($legacy);

        $request = new Request(['user_id' => $user->id, 'pageSize' => 1]);
        $stat = app(StatController::class);
        $legacyResponse = $stat->getStatUser($request);
        $legacyRecord = $legacyResponse['data'][0];
        $this->assertNull($legacyRecord['server_id']);
        $this->assertNull($legacyRecord['server_name']);
        $this->assertSame(
            [(string) $day => ['u' => 1, 'd' => 1, 'total' => 3, 'count' => 1]],
            $legacyResponse['daily_totals']
        );

        Redis::shouldReceive('sadd')->with('traffic:pending_check', $user->id)->times(3);
        foreach ([$first, $first, $second] as $node) {
            $report = new Request(['traffic' => [$user->id => [5, 9]]]);
            $report->attributes->set('node_info', $node);
            $this->assertSame(200, app(ServerController::class)->report($report)->getStatusCode());
        }
        $this->assertSame(1, StatUser::count());
        $this->assertSame(2, StatUserServer::count());
        $this->assertSame(14, (int) StatUserServer::where('server_id', $first->id)->value('u'));
        $this->assertSame(26, (int) StatUserServer::where('server_id', $first->id)->value('d'));

        $expectedDailyTotals = [(string) $day => ['u' => 14, 'd' => 26, 'total' => 60, 'count' => 2]];
        $records = $stat->getStatUser($request);
        $this->assertSame(2, $records['total']);
        $this->assertSame($second->id, $records['data'][0]['server_id']);
        $this->assertSame('Second', $records['data'][0]['server_name']);
        $this->assertSame($expectedDailyTotals, $records['daily_totals']);
        $originalRequest = app('request');
        app()->instance('request', Request::create('/', 'GET', ['page' => 2]));
        $page2 = $stat->getStatUser($request);
        $this->assertSame($first->id, $page2['data'][0]['server_id']);
        $this->assertSame($expectedDailyTotals, $page2['daily_totals']);
        app()->instance('request', Request::create('/', 'GET', ['page' => 3]));
        $this->assertSame(['data' => [], 'total' => 2, 'daily_totals' => []], $stat->getStatUser($request));
        app()->instance('request', $originalRequest);
        $second->delete();
        $this->assertSame("Node #{$second->id}", $stat->getStatUser($request)['data'][0]['server_name']);

        Sanctum::actingAs($user);
        $this->getJson('/api/v1/user/stat/getTrafficLog')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.record_at', $day)
            ->assertJsonPath('data.0.u', 22)
            ->assertJsonPath('data.0.d', 41)
            ->assertJsonMissingPath('data.0.server_id')
            ->assertJsonMissingPath('data.0.server_name');

        $old = strtotime('-2 month') - 86400;
        $recent = strtotime('-2 month') + 86400;
        foreach ([$old, $recent] as $recordAt) {
            DB::table('v2_stat_user_server')->insert(array_replace($legacy, [
                'server_id' => $first->id, 'record_at' => $recordAt, 'created_at' => $recordAt, 'updated_at' => $recordAt,
            ]));
        }
        $this->artisan('reset:log')->assertSuccessful();
        $this->assertFalse(StatUserServer::where('record_at', $old)->exists());
        $this->assertTrue(StatUserServer::where('record_at', $recent)->exists());
        $this->assertSame(DB::getDriverName() !== 'sqlite', Schema::hasIndex(
            'v2_stat_user_server', ['user_id', 'server_id', 'server_rate', 'record_at', 'record_type'], 'unique'
        ));
    }
}
