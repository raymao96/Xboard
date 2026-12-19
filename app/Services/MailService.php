<?php

namespace App\Services;

use App\Jobs\SendEmailJob;
use App\Models\MailLog;
use App\Models\MailTemplate;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

class MailService
{
    // Render {{key}} / {{key|default}} placeholders.
    private static function renderPlaceholders(string $template, array $vars): string
    {
        if ($template === '' || empty($vars)) {
            return $template;
        }

        return (string) preg_replace_callback('/\{\{\s*([a-zA-Z0-9_.-]+)(?:\|([^}]*))?\s*\}\}/', function ($m) use ($vars) {
            $key = $m[1] ?? '';
            $default = array_key_exists(2, $m) ? trim((string) $m[2]) : null;

            if (!array_key_exists($key, $vars) || $vars[$key] === null || $vars[$key] === '') {
                return $default !== null ? $default : $m[0];
            }

            $value = $vars[$key];
            if (is_bool($value)) {
                return $value ? '1' : '0';
            }
            if (is_scalar($value)) {
                return (string) $value;
            }

            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
        }, $template);
    }

    /**
     * 获取需要发送提醒的用户总数
     */
    public function getTotalUsersNeedRemind(): int
    {
        return User::where(function ($query) {
            $query->where('remind_expire', true)
                ->orWhere('remind_traffic', true);
        })
            ->where('banned', false)
            ->whereNotNull('email')
            ->count();
    }

    /**
     * 分块处理用户提醒邮件
     */
    public function processUsersInChunks(int $chunkSize, ?callable $progressCallback = null): array
    {
        $statistics = [
            'processed_users' => 0,
            'expire_emails' => 0,
            'traffic_emails' => 0,
            'errors' => 0,
            'skipped' => 0,
        ];

        User::select('id', 'email', 'expired_at', 'transfer_enable', 'u', 'd', 'remind_expire', 'remind_traffic')
            ->where(function ($query) {
                $query->where('remind_expire', true)
                    ->orWhere('remind_traffic', true);
            })
            ->where('banned', false)
            ->whereNotNull('email')
            ->chunk($chunkSize, function ($users) use (&$statistics, $progressCallback) {
                $this->processUserChunk($users, $statistics);

                if ($progressCallback) {
                    $progressCallback();
                }

                // 定期清理内存
                if ($statistics['processed_users'] % 2500 === 0) {
                    gc_collect_cycles();
                }
            });

        return $statistics;
    }

    /**
     * 处理用户块
     */
    private function processUserChunk($users, array &$statistics): void
    {
        foreach ($users as $user) {
            try {
                $statistics['processed_users']++;
                $emailsSent = 0;

                // 检查并发送过期提醒
                if ($user->remind_expire && $this->shouldSendExpireRemind($user)) {
                    $this->remindExpire($user);
                    $statistics['expire_emails']++;
                    $emailsSent++;
                }

                // 检查并发送流量提醒
                if ($user->remind_traffic && $this->shouldSendTrafficRemind($user) && $this->remindTraffic($user)) {
                    $statistics['traffic_emails']++;
                    $emailsSent++;
                }

                if ($emailsSent === 0) {
                    $statistics['skipped']++;
                }

            } catch (\Exception $e) {
                $statistics['errors']++;

                Log::error('发送提醒邮件失败', [
                    'user_id' => $user->id,
                    'email' => $user->email,
                    'error' => $e->getMessage()
                ]);
            }
        }
    }

    /**
     * 检查是否应该发送过期提醒
     */
    private function shouldSendExpireRemind(User $user): bool
    {
        if ($user->expired_at === NULL) {
            return false;
        }
        $expiredAt = $user->expired_at;
        $now = time();
        if (($expiredAt - 86400) < $now && $expiredAt > $now) {
            return true;
        }
        return false;
    }

    /**
     * 检查是否应该发送流量提醒
     */
    private function shouldSendTrafficRemind(User $user): bool
    {
        if (($user->expired_at !== null && $user->expired_at <= time()) || $user->transfer_enable <= 0) {
            return false;
        }

        $usedBytes = $user->u + $user->d;
        $usageRatio = $usedBytes / $user->transfer_enable;

        // 流量使用超过80%时发送提醒
        return $usageRatio >= 0.8;
    }

    public function remindTraffic(User $user): bool
    {
        return DB::transaction(function () use ($user) {
            $current = User::whereKey($user->id)->lockForUpdate()->first();
            if (!$current || !$current->remind_traffic || $current->banned || !$current->email || !$this->shouldSendTrafficRemind($current)) {
                return false;
            }

            $exhausted = $current->u + $current->d >= $current->transfer_enable;
            $column = $exhausted ? 'traffic_remind_100_reset_count' : 'traffic_remind_80_reset_count';
            $resetCount = (int) $current->reset_count;
            if ($current->$column !== null && (int) $current->$column === $resetCount) {
                return false;
            }

            DB::table('v2_user')->where('id', $current->id)->update([$column => $resetCount]);
            SendEmailJob::dispatch([
                'email' => $current->email,
                'subject' => $exhausted ? __('Traffic allowance exhausted') : __('The traffic usage in :app_name has reached 80%', [
                    'app_name' => admin_setting('app_name', 'XBoard')
                ]),
                'template_name' => $exhausted ? 'remindTrafficExhausted' : 'remindTraffic',
                'template_value' => [
                    'name' => admin_setting('app_name', 'XBoard'),
                    'url' => admin_setting('app_url')
                ]
            ]);

            return true;
        });
    }

    public function remindExpire(User $user)
    {
        if (!$this->shouldSendExpireRemind($user)) {
            return;
        }

        SendEmailJob::dispatch([
            'email' => $user->email,
            'subject' => __('The service in :app_name is about to expire', [
                'app_name' => admin_setting('app_name', 'XBoard')
            ]),
            'template_name' => 'remindExpire',
            'template_value' => [
                'name' => admin_setting('app_name', 'XBoard'),
                'url' => admin_setting('app_url')
            ]
        ]);
    }

    /**
     * 发送邮件
     *
     * @param array $params 包含邮件参数的数组，必须包含以下字段：
     *   - email: 收件人邮箱地址
     *   - subject: 邮件主题
     *   - template_name: 邮件模板名称，例如 "welcome" 或 "password_reset"
     *   - template_value: 邮件模板变量，一个关联数组，包含模板中需要替换的变量和对应的值
     * @return array 包含邮件发送结果的数组，包含以下字段：
     *   - email: 收件人邮箱地址
     *   - subject: 邮件主题
     *   - template_name: 邮件模板名称
     *   - error: 如果邮件发送失败，包含错误信息；否则为 null
     * @throws \InvalidArgumentException 如果 $params 参数缺少必要的字段，抛出此异常
     */
    public static function sendEmail(array $params)
    {
        if (admin_setting('email_host')) {
            Config::set('mail.host', admin_setting('email_host', config('mail.host')));
            Config::set('mail.port', admin_setting('email_port', config('mail.port')));
            Config::set('mail.encryption', admin_setting('email_encryption', config('mail.encryption')));
            Config::set('mail.username', admin_setting('email_username', config('mail.username')));
            Config::set('mail.password', admin_setting('email_password', config('mail.password')));
            Config::set('mail.from.address', admin_setting('email_from_address', config('mail.from.address')));
            Config::set('mail.from.name', admin_setting('app_name', 'XBoard'));
        }
        $email = $params['email'];
        $callerSubject = isset($params['subject']) ? trim((string) $params['subject']) : '';
        $templateName = $params['template_name'];
        $templateValue = isset($params['template_value']) && is_array($params['template_value'])
            ? $params['template_value']
            : [];

        $vars = is_array($templateValue['vars'] ?? null) ? $templateValue['vars'] : [];
        $contentMode = $templateValue['content_mode'] ?? null;

        if (!empty($vars)) {
            $callerSubject = self::renderPlaceholders($callerSubject, $vars);

            if (isset($templateValue['content']) && is_string($templateValue['content'])) {
                $templateValue['content'] = self::renderPlaceholders($templateValue['content'], $vars);
            }
        }

        if ($contentMode === 'text' && isset($templateValue['content']) && is_string($templateValue['content'])) {
            $templateValue['content'] = e($templateValue['content']);
        }

        // --- 1. 判定模板套組 (force_theme 優先，否則依站點與用戶語系分流) ---
        if (!empty($params['force_theme']) && MailTemplate::isValidTheme($params['force_theme'])) {
            $theme = $params['force_theme'];
        } else {
            $isTraditional = !empty($params['from_tw_site']);
            if (!$isTraditional) {
                $user = User::where('email', $email)->first();
                $isTraditional = PlanService::isTWUser($user);
            }
            $theme = $isTraditional ? 'default_tw' : MailTemplate::DEFAULT_THEME;
        }

        // --- 2. 查詢 DB 覆寫模板 (帶快取，查無紀錄快取 'none' 避免重複查庫) ---
        $cacheKey = MailTemplate::cacheKey($templateName, $theme);
        $cached = Cache::get($cacheKey);
        if ($cached === null) {
            $dbTemplate = MailTemplate::where('name', $templateName)
                ->where('theme', $theme)
                ->first();
            Cache::put($cacheKey, $dbTemplate ?: 'none', 3600);
        } else {
            $dbTemplate = ($cached === 'none') ? null : $cached;
        }

        // --- 3. 決定最終主旨 (Subject) ---
        $subjectVars = self::buildSubjectVars($templateValue);
        $useTemplateSubject = !empty($params['use_template_subject']);
        $subject = self::resolveSubject(
            $templateName,
            $theme,
            $dbTemplate,
            $callerSubject,
            $subjectVars,
            $useTemplateSubject
        );

        // --- 4. 執行發信 (優先 DB 覆寫，否則退回源碼 Blade 模板) ---
        $error = null;
        $loggedTemplate = $dbTemplate
            ? "db:{$theme}:{$templateName}"
            : "mail.{$theme}.{$templateName}";

        $inlineImages = isset($params['inline_images']) && is_array($params['inline_images'])
            ? $params['inline_images']
            : [];

        try {
            if ($dbTemplate) {
                $renderVars = self::buildSafeVars($templateValue);
                $renderedContent = self::renderPlaceholders($dbTemplate->content, $renderVars);
                Mail::html($renderedContent, function ($message) use ($email, $subject, $inlineImages) {
                    $message->to($email)->subject($subject);
                    self::attachInlineImages($message, $inlineImages);
                });
            } else {
                Mail::send(
                    $loggedTemplate,
                    $templateValue,
                    function ($message) use ($email, $subject, $inlineImages) {
                        $message->to($email)->subject($subject);
                        self::attachInlineImages($message, $inlineImages);
                    }
                );
            }
        } catch (\Exception $e) {
            Log::error($e);
            $error = $e->getMessage() ?: '邮件发送失败';
        }

        // --- 5. 記錄日誌 ---
        $log = [
            'email' => $email,
            'subject' => $subject,
            'template_name' => $loggedTemplate,
            'error' => $error,
            'config' => []
        ];
        MailLog::create($log);
        return $log;
    }

    /**
     * Build unescaped scalar vars for plain-text email subject rendering.
     */
    private static function buildSubjectVars(array $templateValue): array
    {
        $vars = [
            'name' => (string) admin_setting('app_name', 'XBoard'),
        ];

        foreach ($templateValue as $key => $value) {
            if (is_scalar($value)) {
                $vars[$key] = (string) $value;
            }
        }

        return $vars;
    }

    /**
     * Resolve final email subject for DB override / default theme / dynamic notify callers.
     */
    private static function resolveSubject(
        string $templateName,
        string $theme,
        ?MailTemplate $dbTemplate,
        string $callerSubject,
        array $subjectVars,
        bool $useTemplateSubject
    ): string {
        $dbSubject = ($dbTemplate && trim((string) $dbTemplate->subject) !== '')
            ? (string) $dbTemplate->subject
            : null;

        if ($templateName === 'notify') {
            if (!$useTemplateSubject && $callerSubject !== '') {
                return $callerSubject;
            }
            $rawSubject = $dbSubject ?? MailTemplate::getDefaultSubject($templateName, $theme);
            return self::renderPlaceholders($rawSubject, $subjectVars);
        }

        if (MailTemplate::getMeta($templateName) !== null) {
            $rawSubject = $dbSubject ?? MailTemplate::getDefaultSubject($templateName, $theme);
            return self::renderPlaceholders($rawSubject, $subjectVars);
        }

        if ($dbSubject !== null) {
            return self::renderPlaceholders($dbSubject, $subjectVars);
        }

        return $callerSubject;
    }

    /**
     * Build HTML-escaped vars for DB template rendering.
     */
    private static function buildSafeVars(array $templateValue): array
    {
        $safe = [];
        foreach ($templateValue as $key => $value) {
            if (is_scalar($value)) {
                $safe[$key] = e((string) $value);
            }
        }
        // 'content' may be pre-escaped text or admin-authored HTML.
        // Apply nl2br unless content_mode is explicitly 'html' so line breaks
        // match Blade templates ({!! nl2br($content) !!}).
        if (isset($templateValue['content'])) {
            $content = (string) $templateValue['content'];
            $contentMode = $templateValue['content_mode'] ?? null;
            $safe['content'] = ($contentMode === 'html') ? $content : nl2br($content);
        }
        return $safe;
    }

    /**
     * Embed inline MIME images (cid:) from local storage so email clients render
     * images directly without exposing any backend or proxy domain URL.
     */
    private static function attachInlineImages($message, array $inlineImages): void
    {
        if (empty($inlineImages)) {
            return;
        }

        $symfonyMessage = $message->getSymfonyMessage();
        foreach ($inlineImages as $item) {
            if (!is_array($item)) {
                continue;
            }
            $diskName = (string) ($item['disk'] ?? TicketAttachmentService::DISK);
            $path = (string) ($item['path'] ?? '');
            $cid = (string) ($item['cid'] ?? '');
            $mimeType = (string) ($item['mime_type'] ?? '');

            if (
                $path === ''
                || $cid === ''
                || !str_starts_with($path, TicketAttachmentService::STORAGE_PREFIX . '/')
                || str_contains($path, '..')
            ) {
                continue;
            }

            $disk = Storage::disk($diskName);
            if (!$disk->exists($path)) {
                continue;
            }

            $fullPath = $disk->path($path);
            if (!is_file($fullPath)) {
                continue;
            }

            $symfonyMessage->embedFromPath($fullPath, $cid, $mimeType !== '' ? $mimeType : null);
        }
    }
}
