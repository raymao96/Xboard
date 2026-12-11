<?php

namespace Tests\Unit\Protocols;

use App\Http\Controllers\V1\Client\ClientController;
use App\Models\Server;
use App\Models\SubscribeTemplate;
use App\Models\User;
use App\Protocols\SingBox;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SingBoxTest extends TestCase
{
    use RefreshDatabase;

    public function createApplication()
    {
        $app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $app->afterBootstrapping(LoadConfiguration::class, function ($app) {
            $app['config']->set([
                'database.default' => 'sqlite',
                'database.connections.sqlite.database' => ':memory:',
                'cache.default' => 'array',
                'cache.stores.redis' => ['driver' => 'array'],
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
        Cache::flush();
        Cache::store('redis')->flush();
        config(['v2board.app_name' => 'Rapps']);
        admin_setting(['app_name' => 'Rapps', 'subscribe_path' => 's']);

        $defaultTemplate = file_get_contents(base_path('resources/rules/default.sing-box.json'));
        SubscribeTemplate::setContent('singbox', $defaultTemplate);
    }

    private function makeUser(array $overrides = []): array
    {
        $id = DB::table('v2_user')->insertGetId(array_merge([
            'email' => 'singbox-' . bin2hex(random_bytes(4)) . '@example.com',
            'password' => 'test',
            'token' => bin2hex(random_bytes(16)),
            'uuid' => (string) Str::uuid(),
            'u' => 1073741824,
            'd' => 2147483648,
            'transfer_enable' => 10737418240,
            'expired_at' => 1893456000,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));

        return User::findOrFail($id)->toArray();
    }

    private function makeSampleServers(): array
    {
        return [
            [
                'id' => 1,
                'name' => 'TW-Hy2-01',
                'type' => Server::TYPE_HYSTERIA,
                'host' => 'tw.example.com',
                'port' => 443,
                'ports' => '20000-30000',
                'password' => 'user-pass',
                'protocol_settings' => [
                    'version' => 2,
                    'bandwidth' => ['up' => 50, 'down' => 200],
                    'obfs' => [
                        'open' => true,
                        'type' => 'salamander',
                        'password' => 'obfs-secret',
                    ],
                    'tls' => [
                        'server_name' => 'tw.example.com',
                        'allow_insecure' => false,
                    ],
                    'hop_interval' => 30,
                    'bbr_profile' => 'standard',
                ],
            ],
            [
                'id' => 2,
                'name' => 'JP-Gecko-Hy2',
                'type' => Server::TYPE_HYSTERIA,
                'host' => 'jp.example.com',
                'port' => 443,
                'ports' => '30000-40000',
                'password' => 'user-pass',
                'protocol_settings' => [
                    'version' => 2,
                    'obfs' => [
                        'open' => true,
                        'type' => 'gecko',
                        'password' => 'gecko-secret',
                    ],
                    'tls' => [
                        'server_name' => 'jp.example.com',
                        'allow_insecure' => false,
                    ],
                    'hop_interval' => 45,
                ],
            ],
            [
                'id' => 3,
                'name' => 'SG-Naive-01',
                'type' => Server::TYPE_NAIVE,
                'host' => 'sg.example.com',
                'port' => 443,
                'password' => 'naive-pass',
                'protocol_settings' => [
                    'tls' => 1,
                    'tls_settings' => [
                        'server_name' => 'sg.example.com',
                        'allow_insecure' => true,
                        'ech' => [
                            'enabled' => true,
                            'config' => 'AEn+DQBFKwAgACABWIHUGj4u+PIggYXcR5JF0gYk3dCRioBW8uJq9H4mKAAIAAEAAQABAANAEnB1YmxpYy5leGFtcGxlLmNvbQAA',
                            'query_server_name' => 'dns.example.com',
                        ],
                    ],
                    'utls' => [
                        'enabled' => true,
                        'fingerprint' => 'chrome',
                    ],
                ],
            ],
            [
                'id' => 4,
                'name' => 'US-AnyTLS-01',
                'type' => Server::TYPE_ANYTLS,
                'host' => 'us.example.com',
                'port' => 443,
                'password' => 'anytls-pass',
                'protocol_settings' => [
                    'tls' => [
                        'server_name' => 'us.example.com',
                        'allow_insecure' => false,
                    ],
                ],
            ],
            [
                'id' => 5,
                'name' => 'DE-SS-01',
                'type' => Server::TYPE_SHADOWSOCKS,
                'host' => 'de.example.com',
                'port' => 8388,
                'password' => 'ss-pass',
                'protocol_settings' => [
                    'cipher' => 'aes-256-gcm',
                ],
            ],
        ];
    }

    private function decodeResponse($response): array
    {
        return json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_default_template_is_slim_upstream_sing_box_114_config(): void
    {
        $raw = file_get_contents(base_path('resources/rules/default.sing-box.json'));
        $this->assertNotFalse($raw);

        $config = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        // 1.14 http_clients & route defaults aligned with slim upstream structure
        $this->assertSame([['tag' => 'direct-http']], $config['http_clients']);
        $this->assertSame('direct-http', $config['route']['default_http_client']);
        $this->assertSame('local', $config['route']['default_domain_resolver']);
        $this->assertSame('节点选择', $config['route']['final']);

        // DNS 1.14 format without legacy fields or block DNS server
        $this->assertArrayNotHasKey('independent_cache', $config['dns']);
        $this->assertSame('remote', $config['dns']['final']);
        $this->assertSame('prefer_ipv4', $config['dns']['strategy']);
        $this->assertCount(2, $config['dns']['servers']);
        $this->assertSame([
            'tag' => 'remote',
            'type' => 'https',
            'server' => '1.1.1.1',
            'detour' => '节点选择',
        ], $config['dns']['servers'][0]);
        $this->assertSame([
            'tag' => 'local',
            'type' => 'https',
            'server' => '223.5.5.5',
        ], $config['dns']['servers'][1]);
        foreach ($config['dns']['rules'] as $dnsRule) {
            $this->assertArrayNotHasKey('outbound', $dnsRule);
        }

        // Inbounds clean (no 1.13 removed fields)
        foreach ($config['inbounds'] as $inbound) {
            $this->assertArrayNotHasKey('sniff', $inbound);
            $this->assertArrayNotHasKey('sniff_override_destination', $inbound);
            $this->assertArrayNotHasKey('domain_strategy', $inbound);
            $this->assertArrayNotHasKey('endpoint_independent_nat', $inbound);
        }

        // Slim upstream outbounds only (no block/dns outbounds or custom split groups)
        $this->assertSame(
            ['节点选择', '自动选择', 'direct'],
            array_column($config['outbounds'], 'tag')
        );
        $outboundTypes = array_column($config['outbounds'], 'type');
        $this->assertNotContains('block', $outboundTypes);
        $this->assertNotContains('dns', $outboundTypes);

        // Route rules start with sniff + hijack-dns and end with geosite-cn/geoip-cn -> direct
        $rules = $config['route']['rules'];
        $this->assertSame(['action' => 'sniff'], $rules[0]);
        $this->assertSame(['protocol' => 'dns', 'action' => 'hijack-dns'], $rules[1]);
        $this->assertSame(
            ['rule_set' => ['geosite-cn', 'geoip-cn'], 'outbound' => 'direct'],
            end($rules)
        );

        // Slim upstream rule sets without download_detour
        $ruleSetTags = array_column($config['route']['rule_set'], 'tag');
        $this->assertSame(['geosite-cn', 'geoip-cn'], $ruleSetTags);
        foreach ($config['route']['rule_set'] as $rs) {
            $this->assertArrayNotHasKey('download_detour', $rs);
        }
        foreach (array_merge($config['dns']['rules'], $rules) as $rule) {
            foreach ($rule['rule_set'] ?? [] as $tag) {
                $this->assertContains($tag, $ruleSetTags);
            }
        }
    }

    public function test_adapt_outputs_for_sing_box_114_113_112_111_110_and_109(): void
    {
        $user = $this->makeUser();
        $servers = $this->makeSampleServers();

        // 1.14.8: full 1.14 features + Naive + AnyTLS + Hy2 gecko & bbr_profile
        $cfg114 = $this->decodeResponse((new SingBox($user, $servers, 'sing-box', '1.14.8', 'sing-box/1.14.8'))->handle());
        $this->assertArrayHasKey('http_clients', $cfg114);
        $this->assertSame('direct-http', $cfg114['route']['default_http_client']);
        $this->assertSame('local', $cfg114['route']['default_domain_resolver']);
        $tags114 = array_column($cfg114['outbounds'], 'tag');
        $this->assertContains('SG-Naive-01', $tags114);
        $this->assertContains('JP-Gecko-Hy2', $tags114);
        $this->assertContains('US-AnyTLS-01', $tags114);
        $tw114 = collect($cfg114['outbounds'])->firstWhere('tag', 'TW-Hy2-01');
        $this->assertSame('standard', $tw114['bbr_profile']);
        $this->assertSame(['20000:30000'], $tw114['server_ports']);
        $this->assertSame('30s', $tw114['hop_interval']);

        $outbounds114ByTag = collect($cfg114['outbounds'])->keyBy('tag');
        $this->assertContains('TW-Hy2-01', $outbounds114ByTag['节点选择']['outbounds']);
        $this->assertContains('自动选择', $outbounds114ByTag['节点选择']['outbounds']);
        $this->assertContains('TW-Hy2-01', $outbounds114ByTag['自动选择']['outbounds']);

        // 1.13.20: no http_clients/bbr_profile/gecko; keeps Naive, type+server DNS, sniff action
        $cfg113 = $this->decodeResponse((new SingBox($user, $servers, 'sing-box', '1.13.20', 'sing-box/1.13.20'))->handle());
        $this->assertArrayNotHasKey('http_clients', $cfg113);
        $this->assertArrayNotHasKey('$schema', $cfg113);
        $this->assertArrayNotHasKey('default_http_client', $cfg113['route']);
        $this->assertSame('direct', $cfg113['route']['rule_set'][0]['download_detour']);
        $this->assertSame('https', $cfg113['dns']['servers'][0]['type']);
        $this->assertSame('local', $cfg113['route']['default_domain_resolver']);
        $tags113 = array_column($cfg113['outbounds'], 'tag');
        $this->assertContains('SG-Naive-01', $tags113);
        $this->assertNotContains('JP-Gecko-Hy2', $tags113);
        $tw113 = collect($cfg113['outbounds'])->firstWhere('tag', 'TW-Hy2-01');
        $this->assertArrayNotHasKey('bbr_profile', $tw113);

        // 1.12.10: filters out Naive (< 1.13.0), keeps AnyTLS (>= 1.12.0), keeps type+server DNS
        $cfg112 = $this->decodeResponse((new SingBox($user, $servers, 'sing-box', '1.12.10', 'sing-box/1.12.10'))->handle());
        $this->assertArrayNotHasKey('http_clients', $cfg112);
        $this->assertSame('https', $cfg112['dns']['servers'][0]['type']);
        $tags112 = array_column($cfg112['outbounds'], 'tag');
        $this->assertNotContains('SG-Naive-01', $tags112);
        $this->assertNotContains('JP-Gecko-Hy2', $tags112);
        $this->assertContains('US-AnyTLS-01', $tags112);

        // 1.11.5: DNS downgraded to address + outbound:["any"], AnyTLS filtered (< 1.12.0), rule actions kept
        $cfg111 = $this->decodeResponse((new SingBox($user, $servers, 'sing-box', '1.11.5', 'sing-box/1.11.5'))->handle());
        $this->assertArrayNotHasKey('default_domain_resolver', $cfg111['route']);
        $this->assertSame('https://1.1.1.1/dns-query', $cfg111['dns']['servers'][0]['address']);
        $this->assertSame('节点选择', $cfg111['dns']['servers'][0]['detour']);
        $this->assertSame('https://223.5.5.5/dns-query', $cfg111['dns']['servers'][1]['address']);
        $this->assertSame('direct', $cfg111['dns']['servers'][1]['detour']);
        $this->assertArrayNotHasKey('type', $cfg111['dns']['servers'][0]);
        $this->assertSame(['outbound' => ['any'], 'server' => 'local'], $cfg111['dns']['rules'][0]);
        $this->assertSame('sniff', $cfg111['route']['rules'][0]['action']);
        $tags111 = array_column($cfg111['outbounds'], 'tag');
        $this->assertNotContains('US-AnyTLS-01', $tags111);
        $this->assertNotContains('SG-Naive-01', $tags111);
        $tw111 = collect($cfg111['outbounds'])->firstWhere('tag', 'TW-Hy2-01');
        $this->assertSame(['20000:30000'], $tw111['server_ports']);

        // 1.10.0: no action in route.rules, dns-out outbound restored, inbound sniff fields restored, no server_ports
        $cfg110 = $this->decodeResponse((new SingBox($user, $servers, 'sing-box', '1.10.0', 'sing-box/1.10.0'))->handle());
        $this->assertSame('节点选择', $cfg110['dns']['servers'][0]['detour']);
        $this->assertSame('direct', $cfg110['dns']['servers'][1]['detour']);
        foreach ($cfg110['route']['rules'] as $rule) {
            $this->assertArrayNotHasKey('action', $rule);
        }
        $outboundTypes110 = array_column($cfg110['outbounds'], 'type');
        $this->assertContains('dns', $outboundTypes110);
        $tun110 = collect($cfg110['inbounds'])->firstWhere('type', 'tun');
        $this->assertTrue($tun110['sniff']);
        $this->assertTrue($tun110['sniff_override_destination']);
        $this->assertTrue($tun110['endpoint_independent_nat']);
        $this->assertIsArray($tun110['address']);
        $tw110 = collect($cfg110['outbounds'])->firstWhere('tag', 'TW-Hy2-01');
        $this->assertArrayNotHasKey('server_ports', $tw110);
        $this->assertArrayNotHasKey('hop_interval', $tw110);

        // 1.9.5 (< 1.10.0): tun.address converted to inet4_address / inet6_address
        $cfg109 = $this->decodeResponse((new SingBox($user, $servers, 'sing-box', '1.9.5', 'sing-box/1.9.5'))->handle());
        $tun109 = collect($cfg109['inbounds'])->firstWhere('type', 'tun');
        $this->assertArrayNotHasKey('address', $tun109);
        $this->assertSame('172.19.0.1/30', $tun109['inet4_address']);
        $this->assertSame('2001:0470:f9da:fdfa::1/64', $tun109['inet6_address']);
    }

    public function test_client_controller_routes_sfa_sfm_sfi_sfw_sfl_and_hiddify_to_sing_box_with_correct_features(): void
    {
        $user = $this->makeUser();
        $servers = $this->makeSampleServers();
        $controller = app(ClientController::class);

        $userAgents = [
            'SFA/1.14.8 (550; sing-box 1.14.8; language zh-TW)',
            'SFM/1.14.8 (550)',
            'SFI/1.14.8',
            'SFW/1.14.8',
            'SFL/1.14.8',
            'SFT/1.14.8',
            'HiddifyNext/2.5.7 (ios)',
        ];

        foreach ($userAgents as $ua) {
            $request = Request::create('/s/' . $user['token'], 'GET', [], [], [], [
                'HTTP_USER_AGENT' => $ua,
            ]);
            $response = $controller->doSubscribe($request, $user, $servers);
            $this->assertSame(200, $response->getStatusCode(), "Failed for UA: {$ua}");

            $config = $this->decodeResponse($response);
            $this->assertArrayHasKey('http_clients', $config, "Missing http_clients for UA: {$ua}");

            $tags = array_column($config['outbounds'], 'tag');
            $this->assertContains('SG-Naive-01', $tags, "Missing Naive for UA: {$ua}");
            $this->assertContains('JP-Gecko-Hy2', $tags, "Missing Gecko for UA: {$ua}");

            $tw = collect($config['outbounds'])->firstWhere('tag', 'TW-Hy2-01');
            $this->assertSame(['20000:30000'], $tw['server_ports'], "Missing server_ports for UA: {$ua}");
            $this->assertSame('30s', $tw['hop_interval'], "Missing hop_interval for UA: {$ua}");
        }

        // Hiddify explicitly carrying an older sing-box core version in UA respects that version
        $oldHiddifyReq = Request::create('/s/' . $user['token'], 'GET', [], [], [], [
            'HTTP_USER_AGENT' => 'HiddifyNext/2.5.7 (sing-box 1.11.5)',
        ]);
        $oldHiddifyCfg = $this->decodeResponse($controller->doSubscribe($oldHiddifyReq, $user, $servers));
        $oldTags = array_column($oldHiddifyCfg['outbounds'], 'tag');
        $this->assertNotContains('SG-Naive-01', $oldTags);
        $this->assertNotContains('JP-Gecko-Hy2', $oldTags);
        $this->assertSame('https://1.1.1.1/dns-query', $oldHiddifyCfg['dns']['servers'][0]['address']);
    }

    public function test_legacy_custom_template_is_automatically_upgraded_for_sing_box_114(): void
    {
        $legacyTemplate = json_encode([
            'dns' => [
                'independent_cache' => true,
                'rules' => [
                    ['outbound' => ['any'], 'server' => 'local'],
                    ['outbound' => ['direct'], 'server' => 'local'],
                    ['rule_set' => ['ads'], 'server' => 'block'],
                    ['outbound' => ['direct'], 'rule_set' => ['geosite-cn'], 'server' => 'local'],
                ],
                'servers' => [
                    ['tag' => 'remote', 'address' => 'https://1.1.1.1/dns-query', 'detour' => '节点选择'],
                    ['tag' => 'local', 'address' => 'https://223.5.5.5/dns-query', 'detour' => 'direct'],
                    ['tag' => 'block', 'address' => 'rcode://success'],
                ],
                'strategy' => 'prefer_ipv4',
            ],
            'inbounds' => [
                [
                    'type' => 'tun',
                    'address' => ['172.19.0.1/30'],
                    'domain_strategy' => 'prefer_ipv4',
                    'endpoint_independent_nat' => true,
                    'sniff' => true,
                    'sniff_override_destination' => true,
                ],
                [
                    'type' => 'mixed',
                    'tag' => 'mixed-in',
                    'listen' => '127.0.0.1',
                    'listen_port' => 2334,
                    'sniff' => true,
                    'sniff_override_destination' => true,
                ],
            ],
            'outbounds' => [
                ['tag' => '节点选择', 'type' => 'selector', 'outbounds' => ['自动选择']],
                ['tag' => '自动选择', 'type' => 'urltest', 'outbounds' => []],
                ['tag' => 'direct', 'type' => 'direct'],
                ['tag' => 'block', 'type' => 'block'],
                ['tag' => 'dns-out', 'type' => 'dns'],
            ],
            'route' => [
                'rules' => [
                    ['protocol' => 'dns', 'outbound' => 'dns-out'],
                    ['rule_set' => ['ads'], 'outbound' => 'block'],
                    ['rule_set' => ['geosite-cn'], 'outbound' => 'direct'],
                ],
                'rule_set' => [
                    [
                        'tag' => 'geosite-cn',
                        'type' => 'remote',
                        'format' => 'binary',
                        'url' => 'https://example.com/geosite-cn.srs',
                        'download_detour' => '自动选择',
                    ],
                    [
                        'tag' => 'ads',
                        'type' => 'remote',
                        'format' => 'binary',
                        'url' => 'https://example.com/ads.srs',
                        'download_detour' => 'direct',
                    ],
                ],
            ],
        ]);
        SubscribeTemplate::setContent('singbox', $legacyTemplate);

        $user = $this->makeUser();
        $servers = $this->makeSampleServers();
        $config = $this->decodeResponse((new SingBox($user, $servers, 'sing-box', '1.14.8', 'sing-box/1.14.8'))->handle());

        // DNS upgraded
        $this->assertArrayNotHasKey('independent_cache', $config['dns']);
        $this->assertSame('local', $config['route']['default_domain_resolver']);
        $this->assertCount(2, $config['dns']['servers']);
        $this->assertSame('https', $config['dns']['servers'][0]['type']);
        $this->assertSame('1.1.1.1', $config['dns']['servers'][0]['server']);
        $this->assertSame('节点选择', $config['dns']['servers'][0]['detour']);
        $this->assertArrayNotHasKey('address', $config['dns']['servers'][0]);
        $this->assertArrayNotHasKey('detour', $config['dns']['servers'][1]);

        foreach ($config['dns']['rules'] as $dnsRule) {
            $this->assertArrayNotHasKey('outbound', $dnsRule);
        }
        $this->assertCount(2, $config['dns']['rules']);
        $adsDnsRule = collect($config['dns']['rules'])->first(fn($r) => in_array('ads', $r['rule_set'] ?? [], true));
        $this->assertSame('reject', $adsDnsRule['action']);
        $this->assertArrayNotHasKey('server', $adsDnsRule);

        // Inbounds cleaned
        foreach ($config['inbounds'] as $inbound) {
            $this->assertArrayNotHasKey('sniff', $inbound);
            $this->assertArrayNotHasKey('sniff_override_destination', $inbound);
            $this->assertArrayNotHasKey('domain_strategy', $inbound);
            $this->assertArrayNotHasKey('endpoint_independent_nat', $inbound);
        }

        // Outbounds & route rules upgraded
        $outboundTypes = array_column($config['outbounds'], 'type');
        $this->assertNotContains('block', $outboundTypes);
        $this->assertNotContains('dns', $outboundTypes);
        $this->assertSame('sniff', $config['route']['rules'][0]['action']);
        $this->assertSame('hijack-dns', $config['route']['rules'][1]['action']);
        $this->assertSame('reject', $config['route']['rules'][2]['action']);

        // download_detour migrated to http_clients without detour:direct
        $this->assertNotEmpty($config['http_clients']);
        $this->assertSame('http-自动选择', $config['route']['default_http_client']);
        foreach ($config['http_clients'] as $client) {
            $this->assertNotSame('direct', $client['detour'] ?? null);
        }
        foreach ($config['route']['rule_set'] as $rs) {
            $this->assertArrayNotHasKey('download_detour', $rs);
        }
        $adsRuleSet = collect($config['route']['rule_set'])->firstWhere('tag', 'ads');
        $this->assertSame('direct-http', $adsRuleSet['http_client']);
    }

    public function test_custom_multi_group_114_template_supports_filtering_and_version_downgrade(): void
    {
        $customTemplate = json_encode([
            '$schema' => 'https://sing-box.sagernet.org/schema.json',
            'http_clients' => [
                ['tag' => 'direct-http'],
            ],
            'dns' => [
                'servers' => [
                    ['tag' => 'remote', 'type' => 'https', 'server' => '1.1.1.1', 'detour' => '🔰 境外流量'],
                    ['tag' => 'local', 'type' => 'https', 'server' => '223.5.5.5'],
                    ['tag' => 'tailscale', 'type' => 'udp', 'server' => '100.100.100.100'],
                ],
                'rules' => [
                    ['domain_suffix' => ['ts.net'], 'server' => 'tailscale'],
                    ['rule_set' => ['category-ads-all'], 'action' => 'reject'],
                    ['rule_set' => ['geosite-cn'], 'server' => 'local'],
                ],
                'final' => 'remote',
                'strategy' => 'prefer_ipv4',
            ],
            'experimental' => [
                'cache_file' => [
                    'enabled' => true,
                    'path' => 'cache.db',
                    'cache_id' => 'cache_db',
                    'store_fakeip' => true,
                    'store_dns' => true,
                ],
            ],
            'inbounds' => [
                [
                    'type' => 'tun',
                    'tag' => 'tun-in',
                    'address' => ['172.19.0.1/30'],
                    'route_exclude_address' => ['100.64.0.0/10', '100.100.100.100/32', 'fd7a:115c:a1e0::/48'],
                    'mtu' => 9000,
                    'stack' => 'system',
                    'auto_route' => true,
                    'strict_route' => true,
                ],
            ],
            'outbounds' => [
                ['tag' => '🔰 境外流量', 'type' => 'selector', 'default' => '♻️ Auto', 'outbounds' => ['♻️ Auto', '🇨🇳 境內流量']],
                ['tag' => '🇨🇳 境內流量', 'type' => 'selector', 'default' => 'direct', 'outbounds' => ['direct', '🔰 境外流量'], 'exclude' => '.*'],
                ['tag' => '♻️ Auto', 'type' => 'urltest', 'outbounds' => [], 'include' => 'TW|HK|JP|SG|US', 'fallback' => '.*'],
                ['tag' => '🤖 AI', 'type' => 'selector', 'default' => '🔰 境外流量', 'outbounds' => ['🔰 境外流量', '♻️ Auto'], 'include' => 'TW|JP|SG|US', 'fallback' => '🔰 境外流量'],
                ['tag' => '✈️ Telegram', 'type' => 'selector', 'default' => '🔰 境外流量', 'outbounds' => ['🔰 境外流量', '♻️ Auto'], 'exclude' => '.*'],
                ['tag' => '🎬 BiliBili', 'type' => 'selector', 'default' => '🇨🇳 境內流量', 'outbounds' => ['🇨🇳 境內流量', '🔰 境外流量'], 'include' => 'TW|HK|MO', 'fallback' => '🇨🇳 境內流量'],
                ['tag' => '🍎 Apple', 'type' => 'selector', 'default' => '🇨🇳 境內流量', 'outbounds' => ['🇨🇳 境內流量', '🔰 境外流量', '♻️ Auto'], 'exclude' => '.*'],
                ['tag' => 'Ⓜ️ Microsoft', 'type' => 'selector', 'default' => '🇨🇳 境內流量', 'outbounds' => ['🇨🇳 境內流量', '🔰 境外流量', '♻️ Auto'], 'exclude' => '.*'],
                ['tag' => 'direct', 'type' => 'direct'],
            ],
            'route' => [
                'auto_detect_interface' => true,
                'default_http_client' => 'direct-http',
                'default_domain_resolver' => 'local',
                'rules' => [
                    ['action' => 'sniff'],
                    ['protocol' => 'dns', 'action' => 'hijack-dns'],
                    ['network' => 'udp', 'port' => 443, 'action' => 'reject'],
                    ['rule_set' => ['category-ads-all'], 'action' => 'reject'],
                    ['rule_set' => ['geosite-cn'], 'outbound' => '🇨🇳 境內流量'],
                ],
                'rule_set' => [
                    ['tag' => 'category-ads-all', 'type' => 'remote', 'format' => 'binary', 'url' => 'https://example.com/ads.srs'],
                    ['tag' => 'geosite-cn', 'type' => 'remote', 'format' => 'binary', 'url' => 'https://example.com/geosite-cn.srs'],
                ],
                'final' => '🔰 境外流量',
            ],
        ]);
        SubscribeTemplate::setContent('singbox', $customTemplate);

        $user = $this->makeUser();
        $servers = $this->makeSampleServers();

        // 1.14.8: Naive outbound + multi-group include/exclude/fallback
        $config = $this->decodeResponse((new SingBox($user, $servers, 'sing-box', '1.14.8', 'sing-box/1.14.8'))->handle());

        // Naive outbound check: Cronet rejects tls.utls and tls.insecure, only enabled/server_name/ech kept
        $naive = collect($config['outbounds'])->firstWhere('tag', 'SG-Naive-01');
        $this->assertNotNull($naive);
        $this->assertSame('naive', $naive['type']);
        $this->assertSame('sg.example.com', $naive['server']);
        $this->assertSame(443, $naive['server_port']);
        $this->assertSame($user['uuid'], $naive['username']);
        $this->assertSame($user['uuid'], $naive['password']);
        $this->assertTrue($naive['tls']['enabled']);
        $this->assertArrayNotHasKey('insecure', $naive['tls']);
        $this->assertArrayNotHasKey('utls', $naive['tls']);
        $this->assertSame('sg.example.com', $naive['tls']['server_name']);
        $this->assertTrue($naive['tls']['ech']['enabled']);
        $this->assertSame(['enabled', 'server_name', 'ech'], array_keys($naive['tls']));

        // Group filtering & exclude: ".*"
        $outboundsByTag = collect($config['outbounds'])->keyBy('tag');
        $this->assertSame(['direct', '🔰 境外流量'], $outboundsByTag['🇨🇳 境內流量']['outbounds']);
        $this->assertSame(['🔰 境外流量', '♻️ Auto'], $outboundsByTag['✈️ Telegram']['outbounds']);
        $this->assertSame(['🇨🇳 境內流量', '🔰 境外流量', '♻️ Auto'], $outboundsByTag['🍎 Apple']['outbounds']);
        $this->assertSame(['🇨🇳 境內流量', '🔰 境外流量', '♻️ Auto'], $outboundsByTag['Ⓜ️ Microsoft']['outbounds']);

        // 🔰 境外流量 contains all proxy tags
        $this->assertContains('DE-SS-01', $outboundsByTag['🔰 境外流量']['outbounds']);
        $this->assertContains('TW-Hy2-01', $outboundsByTag['🔰 境外流量']['outbounds']);

        // 🎬 BiliBili only matches TW/HK/MO (TW-Hy2-01), excludes JP/SG/US/DE
        $this->assertContains('TW-Hy2-01', $outboundsByTag['🎬 BiliBili']['outbounds']);
        $this->assertNotContains('DE-SS-01', $outboundsByTag['🎬 BiliBili']['outbounds']);

        // Fallback when no nodes match include should not duplicate existing group tag
        $onlyFrServers = [
            [
                'id' => 99,
                'name' => 'FR-Paris-01',
                'type' => Server::TYPE_SHADOWSOCKS,
                'host' => 'fr.example.com',
                'port' => 8388,
                'password' => 'ss-pass',
                'protocol_settings' => ['cipher' => 'aes-256-gcm'],
            ],
        ];
        $frConfig = $this->decodeResponse((new SingBox($user, $onlyFrServers, 'sing-box', '1.14.8', 'sing-box/1.14.8'))->handle());
        $frByTag = collect($frConfig['outbounds'])->keyBy('tag');
        $this->assertSame(['FR-Paris-01'], $frByTag['♻️ Auto']['outbounds']);
        $this->assertSame(['🔰 境外流量', '♻️ Auto'], $frByTag['🤖 AI']['outbounds']);
        $this->assertSame(['🇨🇳 境內流量', '🔰 境外流量'], $frByTag['🎬 BiliBili']['outbounds']);

        // 1.13.20 downgrade on custom 1.14 multi-group template strips $schema/http_clients/store_dns
        $cfg113 = $this->decodeResponse((new SingBox($user, $servers, 'sing-box', '1.13.20', 'sing-box/1.13.20'))->handle());
        $this->assertArrayNotHasKey('$schema', $cfg113);
        $this->assertArrayNotHasKey('http_clients', $cfg113);
        $this->assertArrayNotHasKey('store_dns', $cfg113['experimental']['cache_file']);
        $this->assertSame('direct', $cfg113['route']['rule_set'][0]['download_detour']);

        // 1.11.5 downgrade restores block DNS server and direct detour for local/tailscale DNS servers
        $cfg111 = $this->decodeResponse((new SingBox($user, $servers, 'sing-box', '1.11.5', 'sing-box/1.11.5'))->handle());
        $dns111ByTag = collect($cfg111['dns']['servers'])->keyBy('tag');
        $this->assertSame('🔰 境外流量', $dns111ByTag['remote']['detour']);
        $this->assertSame('direct', $dns111ByTag['local']['detour']);
        $this->assertSame('direct', $dns111ByTag['tailscale']['detour']);
        $blockDns = $dns111ByTag['block'];
        $this->assertSame('rcode://refused', $blockDns['address']);
        $adsDnsRule = collect($cfg111['dns']['rules'])->first(fn($r) => in_array('category-ads-all', $r['rule_set'] ?? [], true));
        $this->assertSame('block', $adsDnsRule['server']);
        $this->assertArrayNotHasKey('action', $adsDnsRule);

        // 1.10.0 downgrade restores block + dns-out outbounds and direct detour for local/tailscale DNS servers
        $cfg110 = $this->decodeResponse((new SingBox($user, $servers, 'sing-box', '1.10.0', 'sing-box/1.10.0'))->handle());
        $dns110ByTag = collect($cfg110['dns']['servers'])->keyBy('tag');
        $this->assertSame('🔰 境外流量', $dns110ByTag['remote']['detour']);
        $this->assertSame('direct', $dns110ByTag['local']['detour']);
        $this->assertSame('direct', $dns110ByTag['tailscale']['detour']);
        $outboundTypes110 = array_column($cfg110['outbounds'], 'type');
        $this->assertContains('block', $outboundTypes110);
        $this->assertContains('dns', $outboundTypes110);
    }

    public function test_build_outbounds_supports_all_placeholder_expansion_empty_cleanup_and_dedup(): void
    {
        $template = json_encode([
            'outbounds' => [
                ['tag' => '🔰 境外流量', 'type' => 'selector', 'outbounds' => ['{all}', '♻️ Auto', '🇨🇳 境內流量']],
                ['tag' => '♻️ Auto', 'type' => 'urltest', 'outbounds' => ['{all}'], 'include' => 'TW|JP'],
                ['tag' => '🇨🇳 境內流量', 'type' => 'selector', 'outbounds' => ['direct', '🔰 境外流量'], 'exclude' => '.*'],
                ['tag' => '空篩選含群組', 'type' => 'selector', 'outbounds' => ['{all}', '♻️ Auto'], 'include' => 'NONEXISTENT'],
                ['tag' => '純佔位符空群組', 'type' => 'urltest', 'outbounds' => ['{all}'], 'exclude' => '.*'],
                ['tag' => '既有機制群組', 'type' => 'selector', 'outbounds' => ['♻️ Auto', '🇨🇳 境內流量'], 'include' => 'TW|JP'],
                ['tag' => 'Fallback不重複', 'type' => 'selector', 'outbounds' => ['🔰 境外流量', '♻️ Auto'], 'include' => 'NONEXISTENT', 'fallback' => '🔰 境外流量'],
                ['tag' => '佔位符Fallback去重', 'type' => 'selector', 'outbounds' => ['{all}', '♻️ Auto'], 'include' => 'NONEXISTENT', 'fallback' => '♻️ Auto'],
                ['tag' => '省略出站鍵', 'type' => 'urltest', 'include' => 'DE'],
                ['tag' => 'direct', 'type' => 'direct'],
            ],
            'route' => [
                'final' => '🔰 境外流量',
            ],
        ]);
        SubscribeTemplate::setContent('singbox', $template);

        $user = $this->makeUser();
        $servers = $this->makeSampleServers();

        $config = $this->decodeResponse((new SingBox($user, $servers, 'sing-box', '1.14.8', 'sing-box/1.14.8'))->handle());
        $byTag = collect($config['outbounds'])->keyBy('tag');

        // 1. "{all}" expands filtered nodes in-place before trailing group tags and leaves no "{all}"
        $this->assertSame(
            ['TW-Hy2-01', 'JP-Gecko-Hy2', 'SG-Naive-01', 'US-AnyTLS-01', 'DE-SS-01', '♻️ Auto', '🇨🇳 境內流量'],
            $byTag['🔰 境外流量']['outbounds']
        );
        $this->assertNotContains('{all}', $byTag['🔰 境外流量']['outbounds']);
        $this->assertSame(['TW-Hy2-01', 'JP-Gecko-Hy2'], $byTag['♻️ Auto']['outbounds']);
        $this->assertNotContains('{all}', $byTag['♻️ Auto']['outbounds']);

        // 2. Empty match without fallback cleanly removes "{all}"
        $this->assertSame(['♻️ Auto'], $byTag['空篩選含群組']['outbounds']);
        $this->assertNotContains('{all}', $byTag['空篩選含群組']['outbounds']);
        $this->assertSame([], $byTag['純佔位符空群組']['outbounds']);
        $this->assertNotContains('{all}', $byTag['純佔位符空群組']['outbounds']);

        // 3. Groups without "{all}" keep legacy append order and fallback deduplicates existing tags
        $this->assertSame(['♻️ Auto', '🇨🇳 境內流量', 'TW-Hy2-01', 'JP-Gecko-Hy2'], $byTag['既有機制群組']['outbounds']);
        $this->assertSame(['🔰 境外流量', '♻️ Auto'], $byTag['Fallback不重複']['outbounds']);
        $this->assertSame(['♻️ Auto'], $byTag['佔位符Fallback去重']['outbounds']);
        $this->assertSame(['DE-SS-01'], $byTag['省略出站鍵']['outbounds']);
    }
}
