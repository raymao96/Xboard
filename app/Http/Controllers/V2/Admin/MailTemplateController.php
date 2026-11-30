<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\MailTemplate;
use App\Services\MailService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class MailTemplateController extends Controller
{
    public function list(Request $request)
    {
        $theme = $this->resolveTheme($request);
        if ($theme === null) {
            return $this->fail([422, '无效的模板主题']);
        }

        $dbTemplates = MailTemplate::where('theme', $theme)->get()->keyBy('name');

        $result = [];
        foreach (MailTemplate::TEMPLATES as $name => $meta) {
            $db = $dbTemplates->get($name);
            $result[] = [
                'name' => $name,
                'theme' => $theme,
                'label' => $meta['label'],
                'customized' => $db !== null,
                'subject' => $db?->subject,
                'updated_at' => $db?->updated_at?->timestamp,
            ];
        }

        return $this->success($result);
    }

    public function get(Request $request)
    {
        $theme = $this->resolveTheme($request);
        if ($theme === null) {
            return $this->fail([422, '无效的模板主题']);
        }

        $name = $request->input('name');
        $meta = is_string($name) ? MailTemplate::getMeta($name) : null;
        if (!$meta) {
            return $this->fail([404, '模板不存在']);
        }

        $db = MailTemplate::where('name', $name)
            ->where('theme', $theme)
            ->first();

        return $this->success([
            'name' => $name,
            'theme' => $theme,
            'label' => $meta['label'],
            'required_vars' => $meta['required_vars'],
            'optional_vars' => $meta['optional_vars'],
            'customized' => $db !== null,
            'subject' => $db?->subject ?? MailTemplate::getDefaultSubject($name, $theme),
            'content' => $db?->content ?? $this->getDefaultContent($name, $theme),
        ]);
    }

    public function save(Request $request)
    {
        $params = $request->validate([
            'name' => 'required|string',
            'theme' => 'nullable|string|in:' . implode(',', array_keys(MailTemplate::THEMES)),
            'subject' => 'required|string|max:255',
            'content' => 'required|string',
        ]);

        $theme = !empty($params['theme']) ? $params['theme'] : MailTemplate::DEFAULT_THEME;
        $meta = MailTemplate::getMeta($params['name']);
        if (!$meta) {
            return $this->fail([404, '模板不存在']);
        }

        $errors = MailTemplate::validateContent($params['name'], $params['content']);
        if (!empty($errors)) {
            return $this->fail([422, implode('; ', $errors)]);
        }

        MailTemplate::updateOrCreate(
            ['name' => $params['name'], 'theme' => $theme],
            ['subject' => $params['subject'], 'content' => $params['content']]
        );
        Cache::forget(MailTemplate::cacheKey($params['name'], $theme));

        return $this->success(true);
    }

    public function reset(Request $request)
    {
        $theme = $this->resolveTheme($request);
        if ($theme === null) {
            return $this->fail([422, '无效的模板主题']);
        }

        $name = $request->input('name');
        $meta = is_string($name) ? MailTemplate::getMeta($name) : null;
        if (!$meta) {
            return $this->fail([404, '模板不存在']);
        }

        MailTemplate::where('name', $name)
            ->where('theme', $theme)
            ->delete();
        Cache::forget(MailTemplate::cacheKey($name, $theme));
        return $this->success(true);
    }

    public function test(Request $request)
    {
        $theme = $this->resolveTheme($request);
        if ($theme === null) {
            return $this->fail([422, '无效的模板主题']);
        }

        $name = $request->input('name');
        $meta = is_string($name) ? MailTemplate::getMeta($name) : null;
        if (!$meta) {
            return $this->fail([404, '模板不存在']);
        }

        $email = $request->input('email') ?: $request->user()?->email;
        if (!is_string($email) || trim($email) === '') {
            return $this->fail([422, '收件人邮箱不能为空']);
        }
        $testVars = $this->getTestVars($name, $theme);

        try {
            $log = MailService::sendEmail([
                'email' => $email,
                'subject' => '',
                'template_name' => $name,
                'template_value' => $testVars,
                'force_theme' => $theme,
                'use_template_subject' => true,
            ]);

            if ($log['error']) {
                return $this->fail([500, '发送失败: ' . $log['error']]);
            }
            return $this->success(true);
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '发送失败: ' . $e->getMessage()]);
        }
    }

    private function resolveTheme(Request $request): ?string
    {
        $theme = $request->input('theme');
        if ($theme === null || $theme === '') {
            return MailTemplate::DEFAULT_THEME;
        }
        if (!is_string($theme) || !MailTemplate::isValidTheme($theme)) {
            return null;
        }
        return $theme;
    }

    private function getTestVars(string $name, string $theme = MailTemplate::DEFAULT_THEME): array
    {
        $appName = admin_setting('app_name', 'XBoard');
        $appUrl = admin_setting('app_url', 'https://example.com');
        $notifyContent = $theme === 'default_tw'
            ? '這是一封測試通知郵件。'
            : '这是一封测试通知邮件。';

        return match ($name) {
            'verify' => [
                'name' => $appName,
                'code' => '123456',
                'url' => $appUrl,
            ],
            'notify' => [
                'name' => $appName,
                'content' => $notifyContent,
                'url' => $appUrl,
            ],
            'remindExpire' => [
                'name' => $appName,
                'url' => $appUrl,
            ],
            'remindTraffic', 'remindTrafficExhausted' => [
                'name' => $appName,
                'url' => $appUrl,
            ],
            'mailLogin' => [
                'name' => $appName,
                'link' => $appUrl . '/login?token=test-token',
                'url' => $appUrl,
            ],
            default => ['name' => $appName, 'url' => $appUrl],
        };
    }

    private function getDefaultContent(string $name, string $theme = MailTemplate::DEFAULT_THEME): string
    {
        $normalizedTheme = MailTemplate::normalizeTheme($theme);

        try {
            $viewPath = resource_path("views/mail/{$normalizedTheme}/{$name}.blade.php");
            if (file_exists($viewPath)) {
                $blade = file_get_contents($viewPath);
                return self::bladeToPlaceholder($blade);
            }
        } catch (\Throwable $e) {
            // ignore
        }

        return self::hardcodedDefault($name);
    }

    /**
     * Convert Blade syntax to {{placeholder}} syntax for editing.
     */
    private static function bladeToPlaceholder(string $blade): string
    {
        // {{$var}} → {{var}}
        $result = preg_replace('/\{\{\s*\$([a-zA-Z_]+)\s*\}\}/', '{{$1}}', $blade);
        // {!! nl2br($var) !!} → {{var}}
        $result = preg_replace('/\{!!\s*nl2br\(\$([a-zA-Z_]+)\)\s*!!\}/', '{{$1}}', $result);
        // {!! $var !!} → {{var}}
        $result = preg_replace('/\{!!\s*\$([a-zA-Z_]+)\s*!!\}/', '{{$1}}', $result);
        return $result;
    }

    private static function hardcodedDefault(string $name): string
    {
        $layout = fn($title, $body) => <<<HTML
<div style="background: #eee">
    <table width="600" border="0" align="center" cellpadding="0" cellspacing="0">
        <tbody>
        <tr>
            <td>
                <div style="background:#fff">
                    <table width="100%" border="0" cellspacing="0" cellpadding="0">
                        <thead>
                        <tr>
                            <td valign="middle" style="padding-left:30px;background-color:#415A94;color:#fff;padding:20px 40px;font-size: 21px;">{{name}}</td>
                        </tr>
                        </thead>
                        <tbody>
                        <tr style="padding:40px 40px 0 40px;display:table-cell">
                            <td style="font-size:24px;line-height:1.5;color:#000;margin-top:40px">{$title}</td>
                        </tr>
                        <tr>
                            <td style="font-size:14px;color:#333;padding:24px 40px 0 40px">
                                尊敬的用户您好！<br /><br />{$body}
                            </td>
                        </tr>
                        </tbody>
                    </table>
                </div>
                <div>
                    <table width="100%" border="0" cellspacing="0" cellpadding="0">
                        <tbody>
                        <tr>
                            <td style="padding:20px 40px;font-size:12px;color:#999;line-height:20px;background:#f7f7f7"><a href="{{url}}" style="font-size:14px;color:#929292">返回{{name}}</a></td>
                        </tr>
                        </tbody>
                    </table>
                </div>
            </td>
        </tr>
        </tbody>
    </table>
</div>
HTML;

        return match ($name) {
            'verify' => $layout('邮箱验证码', '您的验证码是：{{code}}，请在 5 分钟内进行验证。如果该验证码不为您本人申请，请无视。'),
            'notify' => $layout('网站通知', '{{content}}'),
            'remindExpire' => $layout('服务到期提醒', '您的服务即将在24小时内到期，如需继续使用请及时续费。'),
            'remindTraffic' => $layout('流量使用提醒', '您的流量使用已达到80%，请注意流量使用情况。'),
            'remindTrafficExhausted' => $layout('您的流量已用尽', '您的套餐流量已用尽，如需继续使用请及时购买流量或升级套餐。'),
            'mailLogin' => $layout('登入到{{name}}', '您正在登入到{{name}}, 请在 5 分钟内点击下方链接进行登入。如果您未授权该登入请求，请无视。<a href="{{link}}">{{link}}</a>'),
            default => $layout('通知', '{{content}}'),
        };
    }
}
