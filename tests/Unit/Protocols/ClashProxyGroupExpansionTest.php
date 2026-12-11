<?php

namespace Tests\Unit\Protocols;

use App\Models\Server;
use App\Models\SubscribeTemplate;
use App\Models\User;
use App\Protocols\Clash;
use App\Protocols\ClashMeta;
use App\Protocols\Stash;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class ClashProxyGroupExpansionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var array<class-string, string>
     */
    private array $protocolTemplates = [
        Clash::class => 'clash',
        ClashMeta::class => 'clashmeta',
        Stash::class => 'stash',
    ];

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
        config(['v2board.app_name' => 'XBoard']);
        admin_setting(['app_name' => 'XBoard', 'app_url' => 'https://example.test']);
    }

    private function makeUser(): array
    {
        $id = DB::table('v2_user')->insertGetId([
            'email' => 'clash-group-test@example.com',
            'password' => 'test',
            'token' => bin2hex(random_bytes(16)),
            'uuid' => (string) Str::uuid(),
            'u' => 0,
            'd' => 0,
            'transfer_enable' => 10737418240,
            'expired_at' => 1893456000,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        return User::findOrFail($id)->toArray();
    }

    private function makeServers(array $names): array
    {
        $servers = [];
        foreach ($names as $index => $name) {
            $servers[] = [
                'id' => $index + 1,
                'name' => $name,
                'type' => Server::TYPE_SHADOWSOCKS,
                'host' => "node{$index}.example.com",
                'port' => 8388 + $index,
                'password' => 'ss-password',
                'protocol_settings' => [
                    'cipher' => 'aes-256-gcm',
                ],
            ];
        }

        return $servers;
    }

    private function renderGroups(string $protocolClass, string $templateKey, array $user, array $servers, array $proxyGroups): array
    {
        $template = Yaml::dump([
            'proxies' => null,
            'proxy-groups' => $proxyGroups,
            'rules' => ['MATCH,DIRECT'],
        ], 4, 2);

        SubscribeTemplate::setContent($templateKey, $template);

        $response = (new $protocolClass($user, $servers))->handle();
        $this->assertSame(200, $response->getStatusCode());

        $parsed = Yaml::parse($response->getContent());
        $groups = [];
        foreach ($parsed['proxy-groups'] ?? [] as $group) {
            $groups[$group['name']] = $group['proxies'] ?? [];
        }

        return $groups;
    }

    public function test_regex_wildcard_and_all_placeholder_expand_in_place_before_fixed_groups(): void
    {
        $user = $this->makeUser();
        $servers = $this->makeServers(['🇭🇰 HK-01', '🇹🇼 TW-01', '🇺🇸 US-01']);
        $proxyGroups = [
            [
                'name' => '🚀 Regex-First',
                'type' => 'select',
                'proxies' => ['/.*/', '♻️ Auto', '🇨🇳 境内流量'],
            ],
            [
                'name' => '🎯 All-First',
                'type' => 'select',
                'proxies' => ['{all}', '♻️ Auto', '🇨🇳 境内流量'],
            ],
        ];

        $expected = ['🇭🇰 HK-01', '🇹🇼 TW-01', '🇺🇸 US-01', '♻️ Auto', '🇨🇳 境内流量'];

        foreach ($this->protocolTemplates as $protocolClass => $templateKey) {
            $groups = $this->renderGroups($protocolClass, $templateKey, $user, $servers, $proxyGroups);

            $this->assertSame($expected, $groups['🚀 Regex-First'], "{$protocolClass} failed regex-first expansion");
            $this->assertSame($expected, $groups['🎯 All-First'], "{$protocolClass} failed {all}-first expansion");
            $this->assertSame('🇭🇰 HK-01', $groups['🚀 Regex-First'][0]);
            $this->assertSame('🇭🇰 HK-01', $groups['🎯 All-First'][0]);
            $this->assertNotContains('/.*/', $groups['🚀 Regex-First']);
            $this->assertNotContains('{all}', $groups['🎯 All-First']);
        }
    }

    public function test_all_placeholder_is_checked_before_is_regex_when_node_named_all_exists(): void
    {
        $user = $this->makeUser();
        $servers = $this->makeServers(['all', '🇭🇰 HK-01', '🇺🇸 US-01']);
        $proxyGroups = [
            [
                'name' => '🎯 All-Nodes',
                'type' => 'select',
                'proxies' => ['{all}', 'DIRECT'],
            ],
        ];

        $expected = ['all', '🇭🇰 HK-01', '🇺🇸 US-01', 'DIRECT'];

        foreach ($this->protocolTemplates as $protocolClass => $templateKey) {
            $groups = $this->renderGroups($protocolClass, $templateKey, $user, $servers, $proxyGroups);

            $this->assertSame($expected, $groups['🎯 All-Nodes'], "{$protocolClass} misparsed {all} as PCRE delimiter");
        }
    }

    public function test_mixed_position_regex_expands_in_place_preserving_order(): void
    {
        $user = $this->makeUser();
        $servers = $this->makeServers(['🇭🇰 HK-01', '🇺🇸 US-01', '🇹🇼 TW-01', '🇯🇵 JP-01']);
        $proxyGroups = [
            [
                'name' => '🌏 港台節點',
                'type' => 'select',
                'proxies' => ['🇨🇳 境内流量', '/^(.*)(TW|HK)+(.*)$/', '♻️ Auto'],
            ],
        ];

        $expected = ['🇨🇳 境内流量', '🇭🇰 HK-01', '🇹🇼 TW-01', '♻️ Auto'];

        foreach ($this->protocolTemplates as $protocolClass => $templateKey) {
            $groups = $this->renderGroups($protocolClass, $templateKey, $user, $servers, $proxyGroups);

            $this->assertSame($expected, $groups['🌏 港台節點'], "{$protocolClass} failed mixed-position expansion");
        }
    }

    public function test_zero_match_regex_removes_pattern_without_appending_all_nodes(): void
    {
        $user = $this->makeUser();
        $servers = $this->makeServers(['🇭🇰 HK-01', '🇹🇼 TW-01']);
        $proxyGroups = [
            [
                'name' => '🔒 Direct-Only',
                'type' => 'select',
                'proxies' => ['DIRECT', '/^(?=.*aaa)(?=.*bbb).*$/'],
            ],
            [
                'name' => '🧹 Empty-Group',
                'type' => 'select',
                'proxies' => ['/^(?=.*aaa)(?=.*bbb).*$/'],
            ],
        ];

        foreach ($this->protocolTemplates as $protocolClass => $templateKey) {
            $groups = $this->renderGroups($protocolClass, $templateKey, $user, $servers, $proxyGroups);

            $this->assertSame(['DIRECT'], $groups['🔒 Direct-Only'], "{$protocolClass} appended nodes on zero-match regex");
            $this->assertArrayNotHasKey('🧹 Empty-Group', $groups, "{$protocolClass} should filter out empty proxy groups");
        }
    }

    public function test_traditional_group_without_regex_or_all_appends_nodes_at_tail(): void
    {
        $user = $this->makeUser();
        $servers = $this->makeServers(['🇭🇰 HK-01', '🇹🇼 TW-01']);
        $proxyGroups = [
            [
                'name' => '📦 Legacy-Select',
                'type' => 'select',
                'proxies' => ['♻️ Auto', '🇨🇳 境内流量'],
            ],
            [
                'name' => '♻️ Auto',
                'type' => 'url-test',
                'proxies' => [],
                'url' => 'http://www.gstatic.com/generate_204',
                'interval' => 300,
            ],
        ];

        foreach ($this->protocolTemplates as $protocolClass => $templateKey) {
            $groups = $this->renderGroups($protocolClass, $templateKey, $user, $servers, $proxyGroups);

            $this->assertSame(
                ['♻️ Auto', '🇨🇳 境内流量', '🇭🇰 HK-01', '🇹🇼 TW-01'],
                $groups['📦 Legacy-Select'],
                "{$protocolClass} broke backward compatibility for legacy proxy-groups"
            );
            $this->assertSame(
                ['🇭🇰 HK-01', '🇹🇼 TW-01'],
                $groups['♻️ Auto'],
                "{$protocolClass} failed empty proxies array fallback"
            );
        }
    }

    public function test_overlapping_regex_and_duplicates_are_deduplicated_preserving_first_occurrence(): void
    {
        $user = $this->makeUser();
        $servers = $this->makeServers(['🇭🇰 HK-01', '🇹🇼 TW-01', '🇺🇸 US-01']);
        $proxyGroups = [
            [
                'name' => '🧪 Dedup',
                'type' => 'select',
                'proxies' => ['🇭🇰 HK-01', '/HK|TW/', '/TW|US/', '♻️ Auto', '♻️ Auto'],
            ],
        ];

        $expected = ['🇭🇰 HK-01', '🇹🇼 TW-01', '🇺🇸 US-01', '♻️ Auto'];

        foreach ($this->protocolTemplates as $protocolClass => $templateKey) {
            $groups = $this->renderGroups($protocolClass, $templateKey, $user, $servers, $proxyGroups);

            $this->assertSame($expected, $groups['🧪 Dedup'], "{$protocolClass} failed deduplication");
        }
    }
}
