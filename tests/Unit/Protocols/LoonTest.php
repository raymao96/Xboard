<?php

namespace Tests\Unit\Protocols;

use App\Http\Controllers\V1\Client\ClientController;
use App\Http\Controllers\V2\Admin\ConfigController;
use App\Http\Requests\Admin\ConfigSave;
use App\Models\Server;
use App\Models\SubscribeTemplate;
use App\Models\User;
use App\Protocols\Loon;
use App\Services\Plugin\HookManager;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class LoonTest extends TestCase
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
            'email' => 'loon-test@example.com',
            'password' => 'test',
            'token' => bin2hex(random_bytes(16)),
            'uuid' => (string) Str::uuid(),
            'u' => 1073741824, // 1 GB
            'd' => 2147483648, // 2 GB
            'transfer_enable' => 10737418240, // 10 GB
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

    public function test_build_hysteria_outputs_salamander_and_port_hopping_without_null_sni(): void
    {
        $server = $this->makeHy2Server([
            'ports' => '20000-30000',
            'protocol_settings' => [
                'tls' => [
                    'server_name' => '',
                    'allow_insecure' => false,
                ],
            ],
        ]);

        $line = Loon::buildHysteria('user-pass', $server);

        $this->assertSame(
            "Hy2-Node=Hysteria2,example.com,443,\"user-pass\",skip-cert-verify=false,salamander-password=obfs-secret,server-ports=\"20000:30000\",hop-interval=30,download-bandwidth=100,udp=true\r\n",
            $line
        );
        $this->assertStringNotContainsString('(null)', $line);
        $this->assertStringNotContainsString('sni=', $line);
    }

    public function test_build_hysteria_supports_gecko_sni_allow_insecure_and_skips_non_v2(): void
    {
        $geckoServer = $this->makeHy2Server([
            'protocol_settings' => [
                'obfs' => [
                    'open' => true,
                    'type' => 'gecko',
                    'password' => 'gecko-pass',
                ],
                'tls' => [
                    'server_name' => 'sni.example.com',
                    'allow_insecure' => true,
                ],
                'hop_interval' => null,
                'bandwidth' => ['down' => null],
            ],
        ]);

        $line = Loon::buildHysteria('user-pass', $geckoServer);

        $this->assertSame(
            "Hy2-Node=Hysteria2,example.com,443,\"user-pass\",sni=sni.example.com,skip-cert-verify=true,gecko-password=\"gecko-pass\",udp=true\r\n",
            $line
        );

        $noObfsServer = $this->makeHy2Server([
            'protocol_settings' => [
                'obfs' => ['open' => false, 'password' => 'ignored'],
            ],
        ]);
        $noObfsLine = Loon::buildHysteria('user-pass', $noObfsServer);
        $this->assertStringNotContainsString('salamander-password', $noObfsLine);
        $this->assertStringNotContainsString('gecko-password', $noObfsLine);

        $v1Server = $this->makeHy2Server([
            'protocol_settings' => ['version' => 1],
        ]);
        $this->assertSame('', Loon::buildHysteria('user-pass', $v1Server));
    }

    public function test_hy2_version_compatibility_supports_semver_and_build_numbers(): void
    {
        $user = $this->makeUser();
        $servers = [$this->makeHy2Server()];

        // New Loon semantic version UA via ClientController
        $request = Request::create('/s/' . $user['token'], 'GET', [], [], [], [
            'HTTP_USER_AGENT' => 'Loon/3.5.3 (999)',
        ]);
        $response = app(ClientController::class)->doSubscribe($request, $user, $servers);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Hy2-Node=Hysteria2,example.com,443,"user-pass"', $response->getContent());

        // Minimum semver 3.1.0 allowed, 3.0.9 filtered out
        $semverOk = (new Loon($user, $servers, 'loon', '3.1.0', 'loon/3.1.0'))->handle();
        $this->assertStringContainsString('Hy2-Node=Hysteria2', $semverOk->getContent());

        $semverTooOld = (new Loon($user, $servers, 'loon', '3.0.9', 'loon/3.0.9'))->handle();
        $this->assertSame('', $semverTooOld->getContent());

        // Legacy build number 637 allowed, 636 filtered out
        $buildOk = (new Loon($user, $servers, 'loon', '637', 'loon/637'))->handle();
        $this->assertStringContainsString('Hy2-Node=Hysteria2', $buildOk->getContent());

        $buildTooOld = (new Loon($user, $servers, 'loon', '636', 'loon/636'))->handle();
        $this->assertSame('', $buildTooOld->getContent());

        // Flag without version allowed
        $flagOnly = (new Loon($user, $servers, 'loon', null, 'loon'))->handle();
        $this->assertStringContainsString('Hy2-Node=Hysteria2', $flagOnly->getContent());
    }

    public function test_handle_returns_plain_node_list_when_loon_template_is_empty(): void
    {
        $user = $this->makeUser();
        $servers = [$this->makeHy2Server()];

        $response = (new Loon($user, $servers, 'loon', '3.5.3', 'loon/3.5.3 (999)'))->handle();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('text/plain', $response->headers->get('content-type'));
        $this->assertSame(
            "upload={$user['u']}; download={$user['d']}; total={$user['transfer_enable']}; expire={$user['expired_at']}",
            $response->headers->get('Subscription-Userinfo')
        );
        $this->assertNull($response->headers->get('profile-update-interval'));
        $this->assertNull($response->headers->get('content-disposition'));
        $this->assertStringContainsString('Hy2-Node=Hysteria2,example.com,443,"user-pass"', $response->getContent());
    }

    public function test_handle_renders_custom_template_with_placeholders_and_headers(): void
    {
        $user = $this->makeUser();
        $servers = [
            $this->makeHy2Server(['name' => 'Hy2-Node']),
            [
                'id' => 2,
                'name' => 'SS-Node',
                'type' => Server::TYPE_SHADOWSOCKS,
                'host' => 'ss.example.com',
                'port' => 8388,
                'password' => 'ss-pass',
                'protocol_settings' => ['cipher' => 'aes-256-gcm'],
            ],
        ];

        $template = <<<CONF
#!name=\$app_name
#!subs=\$subs_link
#!domain=\$subs_domain
#!info=\$subscribe_info

[Proxy]
\$proxies

[Proxy Group]
Proxy = select, \$proxy_group
CONF;
        SubscribeTemplate::setContent('loon', $template);

        Carbon::setTestNow(Carbon::create(2026, 12, 9, 20, 35, 0, config('app.timezone')));

        try {
            $this->app->instance('request', Request::create('https://sub.example.com/s/' . $user['token'], 'GET', [], [], [], [
                'HTTP_HOST' => 'sub.example.com',
            ]));

            $response = (new Loon($user, $servers, 'loon', '3.5.3', 'loon/3.5.3 (999)'))->handle();
            $content = $response->getContent();

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('text/plain; charset=utf-8', $response->headers->get('content-type'));
            $this->assertSame('24', $response->headers->get('profile-update-interval'));
            $this->assertSame("attachment;filename*=UTF-8''Rapps_20261209_2035.conf", $response->headers->get('content-disposition'));
            $this->assertSame(
                "upload={$user['u']}; download={$user['d']}; total={$user['transfer_enable']}; expire={$user['expired_at']}",
                $response->headers->get('Subscription-Userinfo')
            );

            $this->assertStringContainsString('#!name=Rapps', $content);
            $this->assertStringContainsString('#!subs=https://sub.example.com/s/' . $user['token'], $content);
            $this->assertStringContainsString('#!domain=sub.example.com', $content);
            $this->assertStringContainsString('#!info=title=Rapps订阅信息, content=上传流量：1GB\\n下载流量：2GB\\n剩余流量：7GB\\n套餐流量：10GB\\n到期时间：' . date('Y-m-d H:i:s', $user['expired_at']), $content);
            $this->assertStringContainsString('Hy2-Node=Hysteria2,example.com,443,"user-pass"', $content);
            $this->assertStringContainsString('SS-Node=Shadowsocks,ss.example.com,8388,aes-256-gcm,ss-pass', $content);
            $this->assertStringContainsString('Proxy = select, Hy2-Node, SS-Node', $content);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_handle_rounds_subscribe_info_traffic_without_float_precision_artifacts(): void
    {
        SubscribeTemplate::setContent('loon', "#!info=\$subscribe_info\n\n[Proxy]\n\$proxies\n");
        $servers = [$this->makeHy2Server()];

        // 0.1 + 0.2 = 0.30000000000000004, 10.1 - 0.30000000000000004 = 9.799999999999999 in raw IEEE 754
        $userA = $this->makeUser([
            'email' => 'loon-float-a@example.com',
            'u' => 107374182,
            'd' => 214748365,
            'transfer_enable' => 10844792422,
        ]);
        $contentA = (new Loon($userA, $servers, 'loon', '3.5.3', 'loon/3.5.3 (999)'))->handle()->getContent();
        $this->assertStringContainsString(
            '#!info=title=Rapps订阅信息, content=上传流量：0.1GB\n下载流量：0.2GB\n剩余流量：9.8GB\n套餐流量：10.1GB\n到期时间：' . date('Y-m-d H:i:s', $userA['expired_at']),
            $contentA
        );
        $this->assertDoesNotMatchRegularExpression('/\d+\.\d{3,}GB/', $contentA);

        // 1.1 + 2.2 = 3.3000000000000003, 10 - 3.3000000000000003 = 6.699999999999999 in raw IEEE 754
        $userB = $this->makeUser([
            'email' => 'loon-float-b@example.com',
            'u' => 1181116006,
            'd' => 2362232013,
            'transfer_enable' => 10737418240,
        ]);
        $contentB = (new Loon($userB, $servers, 'loon', '3.5.3', 'loon/3.5.3 (999)'))->handle()->getContent();
        $this->assertStringContainsString(
            '#!info=title=Rapps订阅信息, content=上传流量：1.1GB\n下载流量：2.2GB\n剩余流量：6.7GB\n套餐流量：10GB\n到期时间：' . date('Y-m-d H:i:s', $userB['expired_at']),
            $contentB
        );
        $this->assertDoesNotMatchRegularExpression('/\d+\.\d{3,}GB/', $contentB);
    }

    public function test_handle_auto_injects_proxies_under_proxy_section_when_placeholder_missing(): void
    {
        $user = $this->makeUser();
        $servers = [
            $this->makeHy2Server([
                'name' => 'Node$1',
                'password' => 'pass$0word',
            ]),
        ];

        $template = "[General]\nipv6 = true\n\n[Proxy]\n\n[Proxy Group]\nProxy = select, \$proxy_group\n";
        SubscribeTemplate::setContent('loon', $template);

        $response = (new Loon($user, $servers, 'loon', '3.5.3', 'loon/3.5.3 (999)'))->handle();
        $content = $response->getContent();

        $expectedNode = "Node\$1=Hysteria2,example.com,443,\"pass\$0word\",sni=hy2.example.com,skip-cert-verify=false,salamander-password=obfs-secret,hop-interval=30,download-bandwidth=100,udp=true\r\n";
        $this->assertStringContainsString("[Proxy]\n{$expectedNode}\n[Proxy Group]", $content);
        $this->assertStringContainsString('Proxy = select, Node$1', $content);
    }

    public function test_admin_config_controller_fetches_and_saves_loon_template_and_clears_cache(): void
    {
        $controller = app(ConfigController::class);

        $initialFetch = $controller->fetch(Request::create('/', 'GET', ['key' => 'subscribe_template']));
        $initialData = json_decode($initialFetch->getContent(), true);
        $this->assertSame(200, $initialFetch->getStatusCode());
        $this->assertSame('', $initialData['data']['subscribe_template']['subscribe_template_loon']);

        // Prime Redis cache with a non-null value so we verify save() invalidates it
        SubscribeTemplate::setContent('loon', 'old-template');
        $this->assertSame('old-template', subscribe_template('loon'));
        $this->assertTrue(Cache::store('redis')->has('subscribe_template:loon'));

        $customTemplate = "[Proxy]\n\$proxies\n[Proxy Group]\nProxy = select, \$proxy_group\n";
        $saveRequest = ConfigSave::create('/api/v2/admin/config/save', 'POST', [
            'subscribe_template_loon' => $customTemplate,
        ]);
        $saveRequest->setContainer(app())->setRedirector(app('redirect'));
        $saveRequest->validateResolved();

        $saveResponse = $controller->save($saveRequest);
        $this->assertSame(200, $saveResponse->getStatusCode());
        $this->assertFalse(Cache::store('redis')->has('subscribe_template:loon'));
        $this->assertSame($customTemplate, subscribe_template('loon'));

        $updatedFetch = $controller->fetch(Request::create('/', 'GET', ['key' => 'subscribe_template']));
        $updatedData = json_decode($updatedFetch->getContent(), true);
        $this->assertSame($customTemplate, $updatedData['data']['subscribe_template']['subscribe_template_loon']);

        // Clearing template to null restores empty value
        $clearRequest = ConfigSave::create('/api/v2/admin/config/save', 'POST', [
            'subscribe_template_loon' => null,
        ]);
        $clearRequest->setContainer(app())->setRedirector(app('redirect'));
        $clearRequest->validateResolved();

        $controller->save($clearRequest);
        $this->assertFalse(Cache::store('redis')->has('subscribe_template:loon'));
        $this->assertNull(subscribe_template('loon'));

        $clearedFetch = $controller->fetch(Request::create('/', 'GET', ['key' => 'subscribe_template']));
        $clearedData = json_decode($clearedFetch->getContent(), true);
        $this->assertSame('', $clearedData['data']['subscribe_template']['subscribe_template_loon']);
    }

    public function test_handle_returns_plain_node_list_when_nodelist_query_is_truthy_even_with_template(): void
    {
        $user = $this->makeUser();
        $servers = [
            $this->makeHy2Server(['name' => 'Hy2-Node']),
            [
                'id' => 2,
                'name' => 'SS-Node',
                'type' => Server::TYPE_SHADOWSOCKS,
                'host' => 'ss.example.com',
                'port' => 8388,
                'password' => 'ss-pass',
                'protocol_settings' => ['cipher' => 'aes-256-gcm'],
            ],
        ];

        $template = <<<CONF
#!name=\$app_name

[Proxy]

[Remote Proxy]
\$app_name = \$nodelist_link, enabled=true

[Proxy Group]
Proxy = select, \$app_name
CONF;
        SubscribeTemplate::setContent('loon', $template);

        foreach (['?nodelist=1', '?flag=loon&nodelist=true'] as $query) {
            $this->app->instance('request', Request::create('https://sub.example.com/s/' . $user['token'] . $query, 'GET', [], [], [], [
                'HTTP_HOST' => 'sub.example.com',
            ]));

            $response = (new Loon($user, $servers, 'loon', '3.5.3', 'loon/3.5.3 (999)'))->handle();
            $content = $response->getContent();

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('text/plain', $response->headers->get('content-type'));
            $this->assertSame(
                "upload={$user['u']}; download={$user['d']}; total={$user['transfer_enable']}; expire={$user['expired_at']}",
                $response->headers->get('Subscription-Userinfo')
            );
            $this->assertNull($response->headers->get('profile-update-interval'));
            $this->assertNull($response->headers->get('content-disposition'));
            $this->assertStringContainsString('Hy2-Node=Hysteria2,example.com,443,"user-pass"', $content);
            $this->assertStringContainsString('SS-Node=Shadowsocks,ss.example.com,8388,aes-256-gcm,ss-pass', $content);
            $this->assertStringNotContainsString('#!name=', $content);
            $this->assertStringNotContainsString('[Remote Proxy]', $content);
            $this->assertStringNotContainsString('[Proxy Group]', $content);
        }
    }

    public function test_handle_renders_nodelist_link_for_path_and_query_subscribe_urls_without_duplicating(): void
    {
        $user = $this->makeUser();
        $servers = [$this->makeHy2Server(['name' => 'Hy2-Node'])];

        $template = <<<CONF
#!subs=\$subs_link
#!nodelist=\$nodelist_link

[Remote Proxy]
\$app_name = \$nodelist_link, enabled=true
CONF;
        SubscribeTemplate::setContent('loon', $template);

        $this->app->instance('request', Request::create('https://sub.example.com/s/' . $user['token'], 'GET', [], [], [], [
            'HTTP_HOST' => 'sub.example.com',
        ]));

        // 1. Clean path URL (/s/<token> -> ?nodelist=1)
        $pathContent = (new Loon($user, $servers, 'loon', '3.5.3', 'loon/3.5.3 (999)'))->handle()->getContent();
        $expectedPathUrl = 'https://sub.example.com/s/' . $user['token'];
        $this->assertStringContainsString('#!subs=' . $expectedPathUrl, $pathContent);
        $this->assertStringContainsString('#!nodelist=' . $expectedPathUrl . '?nodelist=1', $pathContent);
        $this->assertStringContainsString('Rapps = ' . $expectedPathUrl . '?nodelist=1, enabled=true', $pathContent);

        // 2. Query-string URL (?token=xxx -> &nodelist=1)
        try {
            HookManager::reset();
            HookManager::registerFilter('subscribe.url', static fn() => 'https://sub.example.com/api/v1/client/subscribe?token=' . $user['token']);

            $queryContent = (new Loon($user, $servers, 'loon', '3.5.3', 'loon/3.5.3 (999)'))->handle()->getContent();
            $expectedQueryUrl = 'https://sub.example.com/api/v1/client/subscribe?token=' . $user['token'];
            $this->assertStringContainsString('#!subs=' . $expectedQueryUrl, $queryContent);
            $this->assertStringContainsString('#!nodelist=' . $expectedQueryUrl . '&nodelist=1', $queryContent);
            $this->assertStringContainsString('Rapps = ' . $expectedQueryUrl . '&nodelist=1, enabled=true', $queryContent);

            // 3. URL already containing nodelist= parameter does not duplicate it
            HookManager::reset();
            HookManager::registerFilter('subscribe.url', static fn() => 'https://sub.example.com/api/v1/client/subscribe?token=' . $user['token'] . '&nodelist=1');

            $existingContent = (new Loon($user, $servers, 'loon', '3.5.3', 'loon/3.5.3 (999)'))->handle()->getContent();
            $expectedExistingUrl = 'https://sub.example.com/api/v1/client/subscribe?token=' . $user['token'] . '&nodelist=1';
            $this->assertStringContainsString('#!nodelist=' . $expectedExistingUrl, $existingContent);
            $this->assertSame(1, substr_count($existingContent, '#!nodelist=' . $expectedExistingUrl));
            $this->assertStringNotContainsString('nodelist=1&nodelist=1', $existingContent);
        } finally {
            HookManager::reset();
        }
    }

    public function test_handle_skips_proxy_auto_injection_when_using_remote_proxy_or_nodelist_link(): void
    {
        $user = $this->makeUser();
        $servers = [$this->makeHy2Server(['name' => 'Hy2-Node'])];

        $this->app->instance('request', Request::create('https://sub.example.com/s/' . $user['token'], 'GET', [], [], [], [
            'HTTP_HOST' => 'sub.example.com',
        ]));

        // Case 1: Template uses [Remote Proxy] + $nodelist_link and leaves [Proxy] empty (CRLF safe)
        $remoteWithPlaceholder = "[General]\r\nipv6 = true\r\n\r\n[Proxy]\r\n\r\n[Remote Proxy]\r\n\$app_name = \$nodelist_link, enabled=true\r\n\r\n[Proxy Group]\r\nProxy = select, \$app_name\r\n";
        SubscribeTemplate::setContent('loon', $remoteWithPlaceholder);

        $content1 = (new Loon($user, $servers, 'loon', '3.5.3', 'loon/3.5.3 (999)'))->handle()->getContent();
        $this->assertStringContainsString("[Proxy]\r\n\r\n[Remote Proxy]", $content1);
        $this->assertStringContainsString('Rapps = https://sub.example.com/s/' . $user['token'] . '?nodelist=1, enabled=true', $content1);
        $this->assertStringNotContainsString('Hy2-Node=Hysteria2', $content1);

        // Case 2: Template has [Remote Proxy] section even without $nodelist_link placeholder
        $remoteSectionOnly = "[Proxy]\n\n[Remote Proxy]\nCustom = https://example.com/nodes.txt, enabled=true\n";
        SubscribeTemplate::setContent('loon', $remoteSectionOnly);

        $content2 = (new Loon($user, $servers, 'loon', '3.5.3', 'loon/3.5.3 (999)'))->handle()->getContent();
        $this->assertStringContainsString("[Proxy]\n\n[Remote Proxy]", $content2);
        $this->assertStringNotContainsString('Hy2-Node=Hysteria2', $content2);

        // Case 3: Template references $nodelist_link without [Remote Proxy] header
        $nodelistPlaceholderOnly = "#!nodelist=\$nodelist_link\n\n[Proxy]\n\n[Proxy Group]\n";
        SubscribeTemplate::setContent('loon', $nodelistPlaceholderOnly);

        $content3 = (new Loon($user, $servers, 'loon', '3.5.3', 'loon/3.5.3 (999)'))->handle()->getContent();
        $this->assertStringContainsString("[Proxy]\n\n[Proxy Group]", $content3);
        $this->assertStringContainsString('#!nodelist=https://sub.example.com/s/' . $user['token'] . '?nodelist=1', $content3);
        $this->assertStringNotContainsString('Hy2-Node=Hysteria2', $content3);
    }

    public function test_handle_prefers_admin_subscribe_url_over_request_host_for_links_and_domain(): void
    {
        $user = $this->makeUser();
        $servers = [$this->makeHy2Server(['name' => 'Hy2-Node'])];

        $template = <<<CONF
#!subs=\$subs_link
#!nodelist=\$nodelist_link
#!domain=\$subs_domain

[Remote Proxy]
\$app_name = \$nodelist_link, enabled=true
CONF;
        SubscribeTemplate::setContent('loon', $template);
        admin_setting(['subscribe_url' => 'https://sub.public.test']);

        $this->app->instance('request', Request::create('https://origin.backend.test/s/' . $user['token'], 'GET', [], [], [], [
            'HTTP_HOST' => 'origin.backend.test',
        ]));

        $response = (new Loon($user, $servers, 'loon', '3.5.3', 'loon/3.5.3 (999)'))->handle();
        $content = $response->getContent();
        $expectedUrl = 'https://sub.public.test/s/' . $user['token'];

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('#!subs=' . $expectedUrl, $content);
        $this->assertStringContainsString('#!nodelist=' . $expectedUrl . '?nodelist=1', $content);
        $this->assertStringContainsString('#!domain=sub.public.test', $content);
        $this->assertStringContainsString('Rapps = ' . $expectedUrl . '?nodelist=1, enabled=true', $content);
        $this->assertStringNotContainsString('origin.backend.test', $content);
    }

    public function test_handle_falls_back_to_request_host_when_admin_subscribe_url_is_empty(): void
    {
        $user = $this->makeUser();
        $servers = [$this->makeHy2Server(['name' => 'Hy2-Node'])];

        $template = <<<CONF
#!subs=\$subs_link
#!nodelist=\$nodelist_link
#!domain=\$subs_domain

[Remote Proxy]
\$app_name = \$nodelist_link, enabled=true
CONF;
        SubscribeTemplate::setContent('loon', $template);
        admin_setting(['subscribe_url' => '']);

        $this->app->instance('request', Request::create('https://origin.backend.test/s/' . $user['token'], 'GET', [], [], [], [
            'HTTP_HOST' => 'origin.backend.test',
        ]));

        $response = (new Loon($user, $servers, 'loon', '3.5.3', 'loon/3.5.3 (999)'))->handle();
        $content = $response->getContent();
        $expectedUrl = 'https://origin.backend.test/s/' . $user['token'];

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('#!subs=' . $expectedUrl, $content);
        $this->assertStringContainsString('#!nodelist=' . $expectedUrl . '?nodelist=1', $content);
        $this->assertStringContainsString('#!domain=origin.backend.test', $content);
        $this->assertStringContainsString('Rapps = ' . $expectedUrl . '?nodelist=1, enabled=true', $content);
    }

    public function test_handle_encodes_multibyte_and_spaced_app_name_with_timestamp_in_content_disposition(): void
    {
        $user = $this->makeUser();
        $servers = [$this->makeHy2Server(['name' => 'Hy2-Node'])];

        SubscribeTemplate::setContent('loon', "#!name=\$app_name\n\n[Proxy]\n\$proxies\n");
        admin_setting(['app_name' => '測試 站點']);

        Carbon::setTestNow(Carbon::create(2026, 12, 9, 20, 35, 0, config('app.timezone')));

        try {
            $response = (new Loon($user, $servers, 'loon', '3.5.3', 'loon/3.5.3 (999)'))->handle();

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame(
                "attachment;filename*=UTF-8''%E6%B8%AC%E8%A9%A6%20%E7%AB%99%E9%BB%9E_20261209_2035.conf",
                $response->headers->get('content-disposition')
            );
        } finally {
            Carbon::setTestNow();
        }
    }
}
