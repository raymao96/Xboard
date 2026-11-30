<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MailTemplate extends Model
{
    protected $table = 'v2_mail_templates';

    protected $fillable = ['name', 'theme', 'subject', 'content'];

    public const DEFAULT_THEME = 'default';

    public const THEMES = [
        'default' => '简体中文 (default)',
        'default_tw' => '繁體中文 (default_tw)',
    ];

    /**
     * Template definitions: required/optional vars and default content.
     */
    public const TEMPLATES = [
        'verify' => [
            'label' => '邮箱验证码',
            'required_vars' => ['code'],
            'optional_vars' => ['name', 'url'],
        ],
        'notify' => [
            'label' => '站点通知',
            'required_vars' => ['content'],
            'optional_vars' => ['name', 'url'],
        ],
        'remindExpire' => [
            'label' => '到期提醒',
            'required_vars' => [],
            'optional_vars' => ['name', 'url'],
        ],
        'remindTraffic' => [
            'label' => '流量提醒',
            'required_vars' => [],
            'optional_vars' => ['name', 'url'],
        ],
        'remindTrafficExhausted' => [
            'label' => '流量用尽通知',
            'required_vars' => [],
            'optional_vars' => ['name', 'url'],
        ],
        'mailLogin' => [
            'label' => '邮件登录',
            'required_vars' => ['link'],
            'optional_vars' => ['name', 'url'],
        ],
    ];

    public static function isValidTheme(?string $theme): bool
    {
        return is_string($theme) && array_key_exists($theme, self::THEMES);
    }

    public static function normalizeTheme(?string $theme): string
    {
        return self::isValidTheme($theme) ? $theme : self::DEFAULT_THEME;
    }

    public static function cacheKey(string $name, string $theme = self::DEFAULT_THEME): string
    {
        $normalizedTheme = self::normalizeTheme($theme);
        return "mail_template:{$normalizedTheme}:{$name}";
    }

    public static function getDefaultSubject(string $name, string $theme = self::DEFAULT_THEME): string
    {
        $normalizedTheme = self::normalizeTheme($theme);

        if ($normalizedTheme === 'default_tw') {
            return match ($name) {
                'verify' => '認證碼',
                'mailLogin' => 'Email 認證登入',
                'remindExpire' => '到期通知',
                'remindTraffic' => '流量預警',
                'remindTrafficExhausted' => '流量已用盡',
                'notify' => '網站通知',
                default => '{{name}}',
            };
        }

        return match ($name) {
            'verify' => '邮箱验证码',
            'mailLogin' => '登入到 {{name}}',
            'remindExpire' => '您的服务即将到期',
            'remindTraffic' => '您的流量已使用 80%',
            'remindTrafficExhausted' => '您的流量已用尽',
            'notify' => '站点通知',
            default => '{{name}}',
        };
    }
    
    /**
     * Get template metadata (vars, label) for a given template name.
     */
    public static function getMeta(string $name): ?array
    {
        return self::TEMPLATES[$name] ?? null;
    }

    /**
     * Get all template names.
     */
    public static function getNames(): array
    {
        return array_keys(self::TEMPLATES);
    }

    /**
     * Validate that required placeholders are present in the content.
     */
    public static function validateContent(string $name, string $content): array
    {
        $meta = self::getMeta($name);
        if (!$meta) {
            return ["Unknown template: {$name}"];
        }

        $errors = [];
        foreach ($meta['required_vars'] as $var) {
            if (strpos($content, '{{' . $var . '}}') === false) {
                $errors[] = "缺少必要占位符: {{{$var}}}";
            }
        }
        return $errors;
    }
}
