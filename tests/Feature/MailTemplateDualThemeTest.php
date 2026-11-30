<?php

namespace Tests\Feature;

use App\Http\Controllers\V2\Admin\MailTemplateController;
use App\Models\MailLog;
use App\Models\MailTemplate;
use App\Models\User;
use App\Services\MailService;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class MailTemplateDualThemeTest extends TestCase
{
    use RefreshDatabase;

    public function createApplication()
    {
        $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        $app->afterBootstrapping(LoadConfiguration::class, function ($app) {
            $app['config']->set([
                'database.default' => 'sqlite',
                'database.connections.sqlite.database' => ':memory:',
                'cache.default' => 'array',
                'session.driver' => 'array',
                'queue.default' => 'sync',
                'mail.driver' => 'array',
                'mail.default' => 'array',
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
        config(['v2board.app_name' => 'Rapps', 'v2board.app_url' => 'https://example.test']);
    }

    private function makeUser(string $email, ?string $remarks = null): User
    {
        $id = DB::table('v2_user')->insertGetId([
            'email' => $email,
            'password' => 'test',
            'token' => bin2hex(random_bytes(16)),
            'uuid' => (string) Str::uuid(),
            'remarks' => $remarks,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        return User::findOrFail($id);
    }

    private function callController(string $method, string $httpMethod, array $data = [], ?User $user = null): array
    {
        $request = Request::create('/', $httpMethod, $data);
        if ($user) {
            $request->setUserResolver(fn () => $user);
        }
        $response = app(MailTemplateController::class)->{$method}($request);
        return [
            'status' => $response->getStatusCode(),
            'body' => json_decode($response->getContent(), true),
        ];
    }

    public function test_default_subjects_and_templates_list_for_both_themes(): void
    {
        $expectedDefaults = [
            'default' => [
                'verify' => '邮箱验证码',
                'mailLogin' => '登入到 {{name}}',
                'remindExpire' => '您的服务即将到期',
                'remindTraffic' => '您的流量已使用 80%',
                'remindTrafficExhausted' => '您的流量已用尽',
                'notify' => '站点通知',
            ],
            'default_tw' => [
                'verify' => '認證碼',
                'mailLogin' => 'Email 認證登入',
                'remindExpire' => '到期通知',
                'remindTraffic' => '流量預警',
                'remindTrafficExhausted' => '流量已用盡',
                'notify' => '網站通知',
            ],
        ];

        foreach ($expectedDefaults as $theme => $subjects) {
            $list = $this->callController('list', 'GET', ['theme' => $theme]);
            $this->assertSame(200, $list['status']);
            $this->assertCount(6, $list['body']['data']);
            $names = array_column($list['body']['data'], 'name');
            $this->assertContains('remindTrafficExhausted', $names);

            foreach ($subjects as $name => $expectedSubject) {
                $detail = $this->callController('get', 'GET', ['name' => $name, 'theme' => $theme]);
                $this->assertSame(200, $detail['status']);
                $this->assertSame($theme, $detail['body']['data']['theme']);
                $this->assertFalse($detail['body']['data']['customized']);
                $this->assertSame($expectedSubject, $detail['body']['data']['subject']);
                $this->assertNotEmpty($detail['body']['data']['content']);
            }
        }

        $invalid = $this->callController('list', 'GET', ['theme' => 'invalid_theme']);
        $this->assertSame(422, $invalid['status']);
    }

    public function test_save_and_reset_are_isolated_between_default_and_default_tw(): void
    {
        $saveTw = $this->callController('save', 'POST', [
            'name' => 'verify',
            'theme' => 'default_tw',
            'subject' => 'TW 自訂認證碼 - {{name}}',
            'content' => '<p>TW Code: {{code}}</p>',
        ]);
        $this->assertSame(200, $saveTw['status']);

        $saveCn = $this->callController('save', 'POST', [
            'name' => 'verify',
            'theme' => 'default',
            'subject' => 'CN 自定义验证码 - {{name}}',
            'content' => '<p>CN Code: {{code}}</p>',
        ]);
        $this->assertSame(200, $saveCn['status']);

        $this->assertSame(2, MailTemplate::where('name', 'verify')->count());

        $twDetail = $this->callController('get', 'GET', ['name' => 'verify', 'theme' => 'default_tw']);
        $this->assertTrue($twDetail['body']['data']['customized']);
        $this->assertSame('TW 自訂認證碼 - {{name}}', $twDetail['body']['data']['subject']);

        $cnDetail = $this->callController('get', 'GET', ['name' => 'verify', 'theme' => 'default']);
        $this->assertTrue($cnDetail['body']['data']['customized']);
        $this->assertSame('CN 自定义验证码 - {{name}}', $cnDetail['body']['data']['subject']);

        $resetTw = $this->callController('reset', 'POST', ['name' => 'verify', 'theme' => 'default_tw']);
        $this->assertSame(200, $resetTw['status']);

        $twAfterReset = $this->callController('get', 'GET', ['name' => 'verify', 'theme' => 'default_tw']);
        $this->assertFalse($twAfterReset['body']['data']['customized']);
        $this->assertSame('認證碼', $twAfterReset['body']['data']['subject']);

        $cnAfterReset = $this->callController('get', 'GET', ['name' => 'verify', 'theme' => 'default']);
        $this->assertTrue($cnAfterReset['body']['data']['customized']);
        $this->assertSame('CN 自定义验证码 - {{name}}', $cnAfterReset['body']['data']['subject']);
    }

    public function test_send_email_uses_blade_fallback_and_default_subjects_when_uncustomized(): void
    {
        $cnUser = $this->makeUser('cn@example.test', 'CN');
        $twUser = $this->makeUser('tw@example.test', 'TW-R');

        $cnVerify = MailService::sendEmail([
            'email' => $cnUser->email,
            'subject' => 'ignored caller subject',
            'template_name' => 'verify',
            'template_value' => ['name' => 'Rapps', 'code' => '111222', 'url' => 'https://example.test'],
        ]);
        $this->assertNull($cnVerify['error']);
        $this->assertSame('mail.default.verify', $cnVerify['template_name']);
        $this->assertSame('邮箱验证码', $cnVerify['subject']);

        $cnLogin = MailService::sendEmail([
            'email' => $cnUser->email,
            'subject' => 'ignored',
            'template_name' => 'mailLogin',
            'template_value' => ['name' => 'Rapps', 'link' => 'https://example.test/login', 'url' => 'https://example.test'],
        ]);
        $this->assertNull($cnLogin['error']);
        $this->assertSame('mail.default.mailLogin', $cnLogin['template_name']);
        $this->assertSame('登入到 Rapps', $cnLogin['subject']);

        $twLogin = MailService::sendEmail([
            'email' => $twUser->email,
            'subject' => 'ignored',
            'template_name' => 'mailLogin',
            'template_value' => ['name' => 'Rapps', 'link' => 'https://example.test/login', 'url' => 'https://example.test'],
        ]);
        $this->assertNull($twLogin['error']);
        $this->assertSame('mail.default_tw.mailLogin', $twLogin['template_name']);
        $this->assertSame('Email 認證登入', $twLogin['subject']);

        $twExhausted = MailService::sendEmail([
            'email' => $twUser->email,
            'subject' => 'ignored',
            'template_name' => 'remindTrafficExhausted',
            'template_value' => ['name' => 'Rapps', 'url' => 'https://example.test'],
        ]);
        $this->assertNull($twExhausted['error']);
        $this->assertSame('mail.default_tw.remindTrafficExhausted', $twExhausted['template_name']);
        $this->assertSame('流量已用盡', $twExhausted['subject']);

        $guestTw = MailService::sendEmail([
            'email' => 'guest@example.test',
            'subject' => 'ignored',
            'template_name' => 'verify',
            'template_value' => ['name' => 'Rapps', 'code' => '333444', 'url' => 'https://example.test'],
            'from_tw_site' => true,
        ]);
        $this->assertNull($guestTw['error']);
        $this->assertSame('mail.default_tw.verify', $guestTw['template_name']);
        $this->assertSame('認證碼', $guestTw['subject']);
    }

    public function test_send_email_uses_db_override_and_cache_invalidation(): void
    {
        $cnUser = $this->makeUser('cn-db@example.test', 'CN');
        $twUser = $this->makeUser('tw-db@example.test', 'TW-R');

        // Prime 'none' cache sentinel for default_tw:verify
        $initial = MailService::sendEmail([
            'email' => $twUser->email,
            'subject' => '',
            'template_name' => 'verify',
            'template_value' => ['name' => 'Rapps & Co', 'code' => '999888', 'url' => 'https://example.test'],
        ]);
        $this->assertSame('mail.default_tw.verify', $initial['template_name']);
        $this->assertSame('none', Cache::get(MailTemplate::cacheKey('verify', 'default_tw')));

        // Save custom override for default_tw only via controller (must invalidate cache)
        $this->callController('save', 'POST', [
            'name' => 'verify',
            'theme' => 'default_tw',
            'subject' => '{{name}} 專屬認證碼',
            'content' => '<div>Hello {{name}} - {{code}}</div>',
        ]);

        $sentTw = MailService::sendEmail([
            'email' => $twUser->email,
            'subject' => '',
            'template_name' => 'verify',
            'template_value' => ['name' => 'Rapps & Co', 'code' => '654321', 'url' => 'https://example.test'],
        ]);
        $this->assertNull($sentTw['error']);
        $this->assertSame('db:default_tw:verify', $sentTw['template_name']);
        $this->assertSame('Rapps & Co 專屬認證碼', $sentTw['subject']);

        $messages = Mail::getSymfonyTransport()->messages();
        $lastMessage = $messages->last()->getOriginalMessage();
        $this->assertStringContainsString('Hello Rapps &amp; Co - 654321', $lastMessage->getHtmlBody());

        // CN user remains unaffected and uses Blade default
        $sentCn = MailService::sendEmail([
            'email' => $cnUser->email,
            'subject' => '',
            'template_name' => 'verify',
            'template_value' => ['name' => 'Rapps', 'code' => '654321', 'url' => 'https://example.test'],
        ]);
        $this->assertSame('mail.default.verify', $sentCn['template_name']);
        $this->assertSame('邮箱验证码', $sentCn['subject']);

        // Reset restores Blade fallback
        $this->callController('reset', 'POST', ['name' => 'verify', 'theme' => 'default_tw']);
        $afterReset = MailService::sendEmail([
            'email' => $twUser->email,
            'subject' => '',
            'template_name' => 'verify',
            'template_value' => ['name' => 'Rapps', 'code' => '654321', 'url' => 'https://example.test'],
        ]);
        $this->assertSame('mail.default_tw.verify', $afterReset['template_name']);
        $this->assertSame('認證碼', $afterReset['subject']);
    }

    public function test_notify_preserves_caller_business_subject_unless_empty_or_forced(): void
    {
        $twUser = $this->makeUser('ticket-tw@example.test', 'TW');

        $this->callController('save', 'POST', [
            'name' => 'notify',
            'theme' => 'default_tw',
            'subject' => '自訂站點通知 - {{name}}',
            'content' => '<section>{{content}}</section>',
        ]);

        // Caller provides explicit business subject (e.g. TicketService) -> preserved
        $ticketMail = MailService::sendEmail([
            'email' => $twUser->email,
            'subject' => '您的問題有新回覆',
            'template_name' => 'notify',
            'template_value' => [
                'name' => 'Rapps',
                'url' => 'https://example.test',
                'content' => "主題：測試\n回覆內容：已處理",
            ],
        ]);
        $this->assertNull($ticketMail['error']);
        $this->assertSame('db:default_tw:notify', $ticketMail['template_name']);
        $this->assertSame('您的問題有新回覆', $ticketMail['subject']);
        $lastHtml = Mail::getSymfonyTransport()->messages()->last()->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString('<br />', $lastHtml);

        // Caller omits subject -> uses template subject
        $emptySubjectMail = MailService::sendEmail([
            'email' => $twUser->email,
            'subject' => '',
            'template_name' => 'notify',
            'template_value' => ['name' => 'Rapps', 'content' => '測試內容', 'url' => 'https://example.test'],
        ]);
        $this->assertSame('自訂站點通知 - Rapps', $emptySubjectMail['subject']);

        // Caller forces template subject -> uses template subject even when subject is passed
        $forcedSubjectMail = MailService::sendEmail([
            'email' => $twUser->email,
            'subject' => 'should be overridden',
            'template_name' => 'notify',
            'template_value' => ['name' => 'Rapps', 'content' => '測試內容', 'url' => 'https://example.test'],
            'use_template_subject' => true,
        ]);
        $this->assertSame('自訂站點通知 - Rapps', $forcedSubjectMail['subject']);
    }

    public function test_controller_test_endpoint_honors_force_theme_regardless_of_recipient_remarks(): void
    {
        $twAdmin = $this->makeUser('admin-tw@example.test', 'TW-R');

        // Test default (CN) theme sent to a TW-remarked recipient -> MUST force default theme
        $resCn = $this->callController('test', 'POST', [
            'name' => 'verify',
            'theme' => 'default',
            'email' => $twAdmin->email,
        ], $twAdmin);
        $this->assertSame(200, $resCn['status']);

        $lastCnLog = MailLog::latest('id')->first();
        $this->assertSame('mail.default.verify', $lastCnLog->template_name);
        $this->assertSame('邮箱验证码', $lastCnLog->subject);

        // Test default_tw notify with custom DB subject -> MUST use custom template subject & TW test vars
        $this->callController('save', 'POST', [
            'name' => 'notify',
            'theme' => 'default_tw',
            'subject' => '繁體測試主旨',
            'content' => '<article>{{content}}</article>',
        ]);

        $resTw = $this->callController('test', 'POST', [
            'name' => 'notify',
            'theme' => 'default_tw',
            'email' => $twAdmin->email,
        ], $twAdmin);
        $this->assertSame(200, $resTw['status']);

        $lastTwLog = MailLog::latest('id')->first();
        $this->assertSame('db:default_tw:notify', $lastTwLog->template_name);
        $this->assertSame('繁體測試主旨', $lastTwLog->subject);

        $lastHtml = Mail::getSymfonyTransport()->messages()->last()->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString('這是一封測試通知郵件。', $lastHtml);
    }
}
