<?php

namespace Tests\Unit\Protocols;

use App\Http\Controllers\V1\Client\ClientController;
use App\Models\Server;
use App\Models\SubscribeTemplate;
use App\Models\User;
use App\Protocols\ClashMeta;
use App\Protocols\General;
use App\Protocols\Shadowrocket;
use App\Protocols\Surge;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class Hysteria2GeckoTest extends TestCase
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
    }

    private function makeUser(array $overrides = []): array
    {
        $id = DB::table('v2_user')->insertGetId(array_merge([
            'email' => 'hy2-gecko-' . bin2hex(random_bytes(4)) . '@example.com',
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

    private function makeHy2Server(array $overrides = []): array
    {
        $defaultSettings = [
            'version' => 2,
            'bandwidth' => ['up' => 50, 'down' => 100],
            'obfs' => [
                'open' => true,
                'type' => 'salamander',
                'password' => 'obfs-secret',
            ],
            'tls' => [
                'server_name' => 'hy2.example.com',
                'allow_insecure' => false,
            ],
            'hop_interval' => 30,
        ];

        $server = array_merge([
            'id' => 1,
            'name' => 'Hy2-Node',
            'type' => Server::TYPE_HYSTERIA,
            'host' => 'example.com',
            'port' => 443,
            'password' => 'user-pass',
            'protocol_settings' => $defaultSettings,
        ], $overrides);

        if (isset($overrides['protocol_settings'])) {
            $server['protocol_settings'] = array_replace_recursive($defaultSettings, $overrides['protocol_settings']);
        }

        return $server;
    }

    private function makeHy2Variants(): array
    {
        return [
            $this->makeHy2Server([
                'id' => 1,
                'name' => 'Hy2-Gecko',
                'protocol_settings' => [
                    'obfs' => [
                        'open' => true,
                        'type' => 'gecko',
                        'password' => 'gecko-pass',
                    ],
                ],
            ]),
            $this->makeHy2Server([
                'id' => 2,
                'name' => 'Hy2-Salamander',
                'protocol_settings' => [
                    'obfs' => [
                        'open' => true,
                        'type' => 'salamander',
                        'password' => 'salamander-pass',
                    ],
                ],
            ]),
            $this->makeHy2Server([
                'id' => 3,
                'name' => 'Hy2-NoObfs',
                'protocol_settings' => [
                    'obfs' => [
                        'open' => false,
                        'type' => null,
                        'password' => '',
                    ],
                ],
            ]),
        ];
    }

    private function setClashMetaTemplate(): void
    {
        $template = Yaml::dump([
            'proxies' => null,
            'proxy-groups' => [
                [
                    'name' => 'Proxy',
                    'type' => 'select',
                    'proxies' => ['{all}'],
                ],
            ],
            'rules' => ['MATCH,DIRECT'],
        ], 4, 2);

        SubscribeTemplate::setContent('clashmeta', $template);
    }

    public function test_general_build_hysteria_outputs_gecko_and_falls_back_to_salamander(): void
    {
        $geckoServer = $this->makeHy2Server([
            'protocol_settings' => [
                'obfs' => [
                    'open' => true,
                    'type' => 'gecko',
                    'password' => 'gecko-pass',
                ],
            ],
        ]);
        $geckoUri = trim(General::buildHysteria('user-pass', $geckoServer));
        $this->assertStringStartsWith('hysteria2://user-pass@example.com:443?', $geckoUri);
        parse_str((string) parse_url($geckoUri, PHP_URL_QUERY), $geckoQuery);
        $this->assertSame('gecko', $geckoQuery['obfs'] ?? null);
        $this->assertSame('gecko-pass', $geckoQuery['obfs-password'] ?? null);

        $salamanderServer = $this->makeHy2Server([
            'protocol_settings' => [
                'obfs' => [
                    'open' => true,
                    'type' => 'salamander',
                    'password' => 'salamander-pass',
                ],
            ],
        ]);
        $salamanderUri = trim(General::buildHysteria('user-pass', $salamanderServer));
        parse_str((string) parse_url($salamanderUri, PHP_URL_QUERY), $salamanderQuery);
        $this->assertSame('salamander', $salamanderQuery['obfs'] ?? null);
        $this->assertSame('salamander-pass', $salamanderQuery['obfs-password'] ?? null);

        $unspecifiedServer = $this->makeHy2Server([
            'protocol_settings' => [
                'obfs' => [
                    'open' => true,
                    'type' => '',
                    'password' => 'fallback-pass',
                ],
            ],
        ]);
        $unspecifiedUri = trim(General::buildHysteria('user-pass', $unspecifiedServer));
        parse_str((string) parse_url($unspecifiedUri, PHP_URL_QUERY), $unspecifiedQuery);
        $this->assertSame('salamander', $unspecifiedQuery['obfs'] ?? null);
        $this->assertSame('fallback-pass', $unspecifiedQuery['obfs-password'] ?? null);

        $noObfsServer = $this->makeHy2Server([
            'protocol_settings' => [
                'obfs' => [
                    'open' => false,
                    'type' => 'gecko',
                    'password' => 'ignored',
                ],
            ],
        ]);
        $noObfsUri = trim(General::buildHysteria('user-pass', $noObfsServer));
        parse_str((string) parse_url($noObfsUri, PHP_URL_QUERY), $noObfsQuery);
        $this->assertArrayNotHasKey('obfs', $noObfsQuery);
        $this->assertArrayNotHasKey('obfs-password', $noObfsQuery);
    }

    public function test_surge_build_hysteria_outputs_gecko_password_only_when_enabled_with_password(): void
    {
        $geckoServer = $this->makeHy2Server([
            'protocol_settings' => [
                'obfs' => [
                    'open' => true,
                    'type' => 'gecko',
                    'password' => 'gecko-pass',
                ],
            ],
        ]);
        $geckoLine = Surge::buildHysteria('user-pass', $geckoServer);
        $this->assertStringContainsString('gecko-password=gecko-pass', $geckoLine);

        $zeroPasswordServer = $this->makeHy2Server([
            'protocol_settings' => [
                'obfs' => [
                    'open' => true,
                    'type' => 'gecko',
                    'password' => '0',
                ],
            ],
        ]);
        $zeroPasswordLine = Surge::buildHysteria('user-pass', $zeroPasswordServer);
        $this->assertStringContainsString('gecko-password=0', $zeroPasswordLine);

        $salamanderServer = $this->makeHy2Server([
            'protocol_settings' => [
                'obfs' => [
                    'open' => true,
                    'type' => 'salamander',
                    'password' => 'salamander-pass',
                ],
            ],
        ]);
        $salamanderLine = Surge::buildHysteria('user-pass', $salamanderServer);
        $this->assertStringNotContainsString('gecko-password=', $salamanderLine);
        $this->assertStringNotContainsString('salamander-password=', $salamanderLine);

        $noObfsServer = $this->makeHy2Server([
            'protocol_settings' => [
                'obfs' => [
                    'open' => false,
                    'type' => 'gecko',
                    'password' => 'ignored-pass',
                ],
            ],
        ]);
        $this->assertStringNotContainsString('gecko-password=', Surge::buildHysteria('user-pass', $noObfsServer));

        $emptyPasswordServer = $this->makeHy2Server([
            'protocol_settings' => [
                'obfs' => [
                    'open' => true,
                    'type' => 'gecko',
                    'password' => '',
                ],
            ],
        ]);
        $this->assertStringNotContainsString('gecko-password=', Surge::buildHysteria('user-pass', $emptyPasswordServer));
    }

    public function test_shadowrocket_filters_hy2_gecko_but_keeps_salamander_and_no_obfs(): void
    {
        $user = $this->makeUser();
        $servers = array_merge($this->makeHy2Variants(), [
            $this->makeHy2Server([
                'id' => 4,
                'name' => 'Hy2-DisabledGecko',
                'protocol_settings' => [
                    'obfs' => [
                        'open' => false,
                        'type' => 'gecko',
                        'password' => 'ignored-pass',
                    ],
                ],
            ]),
        ]);

        // Shadowrocket with version >= 1993
        $response = (new Shadowrocket($user, $servers, 'shadowrocket', '2600', 'Shadowrocket/2600'))->handle();
        $decoded = base64_decode($response->getContent(), true);
        $this->assertIsString($decoded);
        $this->assertStringNotContainsString('Hy2-Gecko', $decoded);
        $this->assertStringContainsString('Hy2-Salamander', $decoded);
        $this->assertStringContainsString('Hy2-NoObfs', $decoded);
        $this->assertStringContainsString('Hy2-DisabledGecko', $decoded);

        // Shadowrocket via flag without version still filters Gecko without breaking Salamander/NoObfs
        $request = Request::create('/s/' . $user['token'] . '?flag=shadowrocket', 'GET');
        $flagResponse = app(ClientController::class)->doSubscribe($request, $user, $servers);
        $flagDecoded = base64_decode($flagResponse->getContent(), true);
        $this->assertIsString($flagDecoded);
        $this->assertStringNotContainsString('Hy2-Gecko', $flagDecoded);
        $this->assertStringContainsString('Hy2-Salamander', $flagDecoded);
        $this->assertStringContainsString('Hy2-NoObfs', $flagDecoded);
        $this->assertStringContainsString('Hy2-DisabledGecko', $flagDecoded);

        // Legacy Shadowrocket < 1993 still filters all Hy2 nodes
        $legacyResponse = (new Shadowrocket($user, $servers, 'shadowrocket', '1992', 'Shadowrocket/1992'))->handle();
        $legacyDecoded = base64_decode($legacyResponse->getContent(), true);
        $this->assertIsString($legacyDecoded);
        $this->assertStringNotContainsString('Hy2-Gecko', $legacyDecoded);
        $this->assertStringNotContainsString('Hy2-Salamander', $legacyDecoded);
        $this->assertStringNotContainsString('Hy2-NoObfs', $legacyDecoded);
    }

    public function test_clash_meta_filters_gecko_only_for_meta_below_1_19_34(): void
    {
        $this->setClashMetaTemplate();
        $user = $this->makeUser();
        $servers = $this->makeHy2Variants();

        // meta < 1.19.34 filters Gecko, keeps Salamander and NoObfs
        $oldMetaResponse = (new ClashMeta($user, $servers, 'meta', '1.19.33', 'clash.meta/1.19.33'))->handle();
        $oldMetaParsed = Yaml::parse($oldMetaResponse->getContent());
        $oldMetaNames = array_column($oldMetaParsed['proxies'] ?? [], 'name');
        $this->assertNotContains('Hy2-Gecko', $oldMetaNames);
        $this->assertContains('Hy2-Salamander', $oldMetaNames);
        $this->assertContains('Hy2-NoObfs', $oldMetaNames);

        // meta >= 1.19.34 keeps Gecko with obfs=gecko
        $newMetaResponse = (new ClashMeta($user, $servers, 'meta', '1.19.34', 'clash.meta/1.19.34'))->handle();
        $newMetaParsed = Yaml::parse($newMetaResponse->getContent());
        $newMetaProxies = collect($newMetaParsed['proxies'] ?? [])->keyBy('name');
        $this->assertTrue($newMetaProxies->has('Hy2-Gecko'));
        $this->assertSame('gecko', $newMetaProxies->get('Hy2-Gecko')['obfs'] ?? null);
        $this->assertSame('gecko-pass', $newMetaProxies->get('Hy2-Gecko')['obfs-password'] ?? null);
        $this->assertTrue($newMetaProxies->has('Hy2-Salamander'));
        $this->assertTrue($newMetaProxies->has('Hy2-NoObfs'));

        // GUI clients with independent app versions (flclash / verge) must NOT be filtered by 1.19.34
        foreach ([
            ['flclash', '0.8.80', 'FlClash/v0.8.80'],
            ['verge', '2.0.0', 'clash-verge/v2.0.0'],
            ['nekobox', '1.3.0', 'NekoBox/1.3.0'],
            ['clashmetaforandroid', '2.11.0', 'ClashMetaForAndroid/2.11.0'],
        ] as [$clientName, $clientVersion, $ua]) {
            $request = Request::create('/s/' . $user['token'], 'GET', [], [], [], [
                'HTTP_USER_AGENT' => $ua,
            ]);
            $response = app(ClientController::class)->doSubscribe($request, $user, $servers);
            $parsed = Yaml::parse($response->getContent());
            $names = array_column($parsed['proxies'] ?? [], 'name');

            $this->assertContains('Hy2-Gecko', $names, "Client {$clientName} ({$clientVersion}) should keep Hy2-Gecko");
            $this->assertContains('Hy2-Salamander', $names);
            $this->assertContains('Hy2-NoObfs', $names);
        }
    }
}
