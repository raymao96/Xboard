<?php

namespace App\Protocols;

use App\Support\AbstractProtocol;
use App\Models\Server;
use App\Utils\Helper;

class Loon extends AbstractProtocol
{
    public $flags = ['loon'];

    public $allowedProtocols = [
        Server::TYPE_SHADOWSOCKS,
        Server::TYPE_VMESS,
        Server::TYPE_TROJAN,
        Server::TYPE_HYSTERIA,
        Server::TYPE_VLESS,
        Server::TYPE_ANYTLS,
    ];

    protected $protocolRequirements = [
        'loon.hysteria.protocol_settings.version' => [2 => '3.1.0'],
        'loon.trojan.protocol_settings.tls' => [0 => '3.2.1', 1 => '3.2.1', 2 => '999.9.9'],
    ];

    protected function isCompatible($server)
    {
        if (
            $this->clientName === 'loon'
            && !blank($this->clientVersion)
            && ($server['type'] ?? null) === Server::TYPE_HYSTERIA
            && (int) data_get($server, 'protocol_settings.version') === 2
        ) {
            $clientVersion = ltrim((string) $this->clientVersion, 'vV');
            $minVersion = str_contains($clientVersion, '.') ? '3.1.0' : '637';

            return version_compare($clientVersion, $minVersion, '>=');
        }

        return parent::isCompatible($server);
    }

    public function handle()
    {
        $servers = $this->servers;
        $user = $this->user;

        $proxies = '';
        $proxyNames = [];

        foreach ($servers as $item) {
            $node = match ($item['type']) {
                Server::TYPE_SHADOWSOCKS => self::buildShadowsocks($item['password'], $item),
                Server::TYPE_VMESS => self::buildVmess($item['password'], $item),
                Server::TYPE_TROJAN => self::buildTrojan($item['password'], $item),
                Server::TYPE_HYSTERIA => self::buildHysteria($item['password'], $item, $user),
                Server::TYPE_VLESS => self::buildVless($item['password'], $item),
                Server::TYPE_ANYTLS => self::buildAnyTLS($item['password'], $item),
                default => '',
            };
            if ($node !== '' && $node !== null) {
                $proxies .= $node;
                $proxyNames[] = $item['name'];
            }
        }

        $userInfo = "upload={$user['u']}; download={$user['d']}; total={$user['transfer_enable']}; expire={$user['expired_at']}";
        $isNodelist = request()->boolean('nodelist');
        $template = $isNodelist ? null : subscribe_template('loon');

        if ($isNodelist || blank($template)) {
            return response($proxies)
                ->header('content-type', 'text/plain')
                ->header('Subscription-Userinfo', $userInfo);
        }

        $appName = admin_setting('app_name', 'XBoard');
        $subsURL = Helper::getSubscribeUrl($user['token']);
        $subsDomain = parse_url($subsURL, PHP_URL_HOST) ?: '';
        $nodelistURL = self::buildNodelistUrl($subsURL);
        $proxyGroup = implode(', ', $proxyNames);

        $upload = round($user['u'] / (1024 * 1024 * 1024), 2);
        $download = round($user['d'] / (1024 * 1024 * 1024), 2);
        $useTraffic = round($upload + $download, 2);
        $totalTraffic = round($user['transfer_enable'] / (1024 * 1024 * 1024), 2);
        $unusedTraffic = round($totalTraffic - $useTraffic, 2);
        $expireDate = ($user['expired_at'] ?? null) === null ? '长期有效' : date('Y-m-d H:i:s', $user['expired_at']);
        $subscribeInfo = "title={$appName}订阅信息, content=上传流量：{$upload}GB\\n下载流量：{$download}GB\\n剩余流量：{$unusedTraffic}GB\\n套餐流量：{$totalTraffic}GB\\n到期时间：{$expireDate}";

        $hasProxiesPlaceholder = str_contains($template, '$proxies');
        $usesRemoteProxy = str_contains($template, '$nodelist_link')
            || (bool) preg_match('/^\[Remote Proxy\][ \t\r]*$/m', $template);
        $content = strtr($template, [
            '$subs_link' => $subsURL,
            '$nodelist_link' => $nodelistURL,
            '$subs_domain' => $subsDomain,
            '$proxies' => $proxies,
            '$proxy_group' => $proxyGroup,
            '$app_name' => $appName,
            '$subscribe_info' => $subscribeInfo,
        ]);

        if (!$hasProxiesPlaceholder && !$usesRemoteProxy && $proxies !== '') {
            $content = preg_replace_callback(
                '/^(\[Proxy\][ \t]*)(\r?\n|$)/m',
                static fn(array $matches): string => $matches[1] . ($matches[2] !== '' ? $matches[2] : "\r\n") . $proxies,
                $content,
                1
            ) ?? $content;
        }

        $timestamp = now()->format('Ymd_Hi');
        $filename = rawurlencode("{$appName}_{$timestamp}.conf");

        return response($content)
            ->header('content-type', 'text/plain; charset=utf-8')
            ->header('Subscription-Userinfo', $userInfo)
            ->header('profile-update-interval', '24')
            ->header('content-disposition', "attachment;filename*=UTF-8''{$filename}");
    }

    /**
     * Build a subscription URL with nodelist=1 without duplicating query parameters.
     */
    private static function buildNodelistUrl(string $subsUrl): string
    {
        if (preg_match('/[?&]nodelist=/', $subsUrl)) {
            return preg_replace('/([?&])nodelist=[^&]*/', '$1nodelist=1', $subsUrl, 1) ?? $subsUrl;
        }

        if (str_contains($subsUrl, '?')) {
            return str_ends_with($subsUrl, '?') || str_ends_with($subsUrl, '&')
                ? $subsUrl . 'nodelist=1'
                : $subsUrl . '&nodelist=1';
        }

        return $subsUrl . '?nodelist=1';
    }


    public static function buildShadowsocks($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $cipher = data_get($protocol_settings, 'cipher');

        $config = [
            "{$server['name']}=Shadowsocks",
            "{$server['host']}",
            "{$server['port']}",
            "{$cipher}",
            "{$password}",
            'fast-open=false',
            'udp=true'
        ];

        if (data_get($protocol_settings, 'plugin') && data_get($protocol_settings, 'plugin_opts')) {
            $plugin = data_get($protocol_settings, 'plugin');
            $pluginOpts = data_get($protocol_settings, 'plugin_opts', '');
            // 解析插件选项
            $parsedOpts = collect(explode(';', $pluginOpts))
                ->filter()
                ->mapWithKeys(function ($pair) {
                    if (!str_contains($pair, '=')) {
                        return [];
                    }
                    [$key, $value] = explode('=', $pair, 2);
                    return [trim($key) => trim($value)];
                })
                ->all();
            switch ($plugin) {
                case 'obfs':
                    $config[] = "obfs-name={$parsedOpts['obfs']}";
                    if (isset($parsedOpts['obfs-host'])) {
                        $config[] = "obfs-host={$parsedOpts['obfs-host']}";
                    }
                    if (isset($parsedOpts['path'])) {
                        $config[] = "obfs-uri={$parsedOpts['path']}";
                    }
                    break;
            }
        }

        $config = array_filter($config);
        $uri = implode(',', $config) . "\r\n";
        return $uri;
    }

    public static function buildVmess($uuid, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $config = [
            "{$server['name']}=vmess",
            "{$server['host']}",
            "{$server['port']}",
            'auto',
            "{$uuid}",
            'fast-open=false',
            'udp=true',
            "alterId=0"
        ];

        if (data_get($protocol_settings, 'tls')) {
            $config[] = 'over-tls=true';
            if (data_get($protocol_settings, 'tls_settings')) {
                $tls_settings = data_get($protocol_settings, 'tls_settings');
                $config[] = 'skip-cert-verify=' . (data_get($tls_settings, 'allow_insecure') ? 'true' : 'false');
                if (data_get($tls_settings, 'server_name'))
                    $config[] = "tls-name={$tls_settings['server_name']}";
            }
        }

        switch (data_get($server['protocol_settings'], 'network')) {
            case 'tcp':
                $config[] = 'transport=tcp';
                $tcpSettings = data_get($protocol_settings, 'network_settings');
                if (data_get($tcpSettings, 'header.type'))
                    $config = str_replace('transport=tcp', "transport={$tcpSettings['header']['type']}", $config);
                if (data_get($tcpSettings, key: 'header.request.path')) {
                    $paths = data_get($tcpSettings, key: 'header.request.path');
                    $path = $paths[array_rand($paths)];
                    $config[] = "path={$path}";
                }
                if (data_get($tcpSettings, key: 'header.request.headers.Host')) {
                    $hosts = data_get($tcpSettings, key: 'header.request.headers.Host');
                    $host = $hosts[array_rand($hosts)];
                    $config[] = "host={$host}";
                }
                break;
            case 'ws':
                $config[] = 'transport=ws';
                $wsSettings = data_get($protocol_settings, 'network_settings');
                if (data_get($wsSettings, key: 'path'))
                    $config[] = "path={$wsSettings['path']}";
                if (data_get($wsSettings, key: 'headers.Host'))
                    $config[] = "host={$wsSettings['headers']['Host']}";
                break;
            case 'grpc':
                $config[] = 'transport=grpc';
                if ($serviceName = data_get($protocol_settings, 'network_settings.serviceName'))
                    $config[] = "grpc-service-name={$serviceName}";
                break;
            case 'h2':
                $config[] = 'transport=h2';
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $config[] = "path={$path}";
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $config[] = "host=" . (is_array($host) ? $host[0] : $host);
                break;
            case 'httpupgrade':
                $config[] = 'transport=httpupgrade';
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $config[] = "path={$path}";
                if ($host = data_get($protocol_settings, 'network_settings.headers.Host'))
                    $config[] = "host={$host}";
                break;
        }

        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    public static function buildTrojan($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $config = [
            "{$server['name']}=trojan",
            "{$server['host']}",
            "{$server['port']}",
            "{$password}",
        ];

        $tlsMode = (int) data_get($protocol_settings, 'tls', 1);
        switch ($tlsMode) {
            case 2: // Reality
                if ($serverName = data_get($protocol_settings, 'reality_settings.server_name')) {
                    $config[] = "tls-name={$serverName}";
                }
                if ($pubkey = data_get($protocol_settings, 'reality_settings.public_key')) {
                    $config[] = "public-key={$pubkey}";
                }
                if ($shortid = data_get($protocol_settings, 'reality_settings.short_id')) {
                    $config[] = "short-id={$shortid}";
                }
                $config[] = 'skip-cert-verify=' . (data_get($protocol_settings, 'reality_settings.allow_insecure', false) ? 'true' : 'false');
                break;
            default: // Standard TLS
                if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                    $config[] = "tls-name={$serverName}";
                }
                $config[] = 'skip-cert-verify=' . (data_get($protocol_settings, 'tls_settings.allow_insecure', false) ? 'true' : 'false');
                break;
        }

        switch (data_get($protocol_settings, 'network', 'tcp')) {
            case 'ws':
                $config[] = 'transport=ws';
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $config[] = "path={$path}";
                if ($host = data_get($protocol_settings, 'network_settings.headers.Host'))
                    $config[] = "host={$host}";
                break;
            case 'grpc':
                $config[] = 'transport=grpc';
                if ($serviceName = data_get($protocol_settings, 'network_settings.serviceName'))
                    $config[] = "grpc-service-name={$serviceName}";
                break;
            case 'h2':
                $config[] = 'transport=h2';
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $config[] = "path={$path}";
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $config[] = "host=" . (is_array($host) ? $host[0] : $host);
                break;
            case 'httpupgrade':
                $config[] = 'transport=httpupgrade';
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $config[] = "path={$path}";
                if ($host = data_get($protocol_settings, 'network_settings.host', $server['host']))
                    $config[] = "host={$host}";
                break;
        }

        $config = array_filter($config);
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    public static function buildVless($password, $server)
	{
		$protocol_settings = data_get($server, 'protocol_settings', []);

		$config = [
			"{$server['name']}=VLESS",
			"{$server['host']}",
			"{$server['port']}",
			"{$password}",
			"alterId=0",
			"udp=true"
		];

		// flow
		if ($flow = data_get($protocol_settings, 'flow')) {
			$config[] = "flow={$flow}";
		}

		// TLS/Reality
		switch (data_get($protocol_settings, 'tls')) {
			case 1:
				$config[] = "over-tls=true";
				$config[] = "skip-cert-verify=" . (data_get($protocol_settings, 'tls_settings.allow_insecure', false) ? "true" : "false");
				if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
					$config[] = "sni={$serverName}";
				}
				break;
			case 2:
				$config[] = "over-tls=true";
				$config[] = "skip-cert-verify=" . (data_get($protocol_settings, 'reality_settings.allow_insecure', false) ? "true" : "false");
				if ($serverName = data_get($protocol_settings, 'reality_settings.server_name')) {
					$config[] = "sni={$serverName}";
				}
				if ($pubkey = data_get($protocol_settings, 'reality_settings.public_key')) {
					$config[] = "public-key={$pubkey}";
				}
				if ($shortid = data_get($protocol_settings, 'reality_settings.short_id')) {
					$config[] = "short-id={$shortid}";
				}
				break;
			default:
				$config[] = "over-tls=false";
				break;
		}

		// network
		switch (data_get($protocol_settings, 'network')) {
			case 'ws':
				$config[] = "transport=ws";
				if ($path = data_get($protocol_settings, 'network_settings.path')) {
					$config[] = "path={$path}";
				}
				if ($host = data_get($protocol_settings, 'network_settings.headers.Host')) {
					$config[] = "host={$host}";
				}
				break;
			case 'grpc':
				$config[] = "transport=grpc";
				if ($serviceName = data_get($protocol_settings, 'network_settings.serviceName')) {
					$config[] = "grpc-service-name={$serviceName}";
				}
				break;
			case 'h2':
				$config[] = "transport=h2";
				if ($path = data_get($protocol_settings, 'network_settings.path')) {
					$config[] = "path={$path}";
				}
				if ($host = data_get($protocol_settings, 'network_settings.host')) {
					$config[] = "host=" . (is_array($host) ? $host[0] : $host);
				}
				break;
			case 'httpupgrade':
				$config[] = "transport=httpupgrade";
				if ($path = data_get($protocol_settings, 'network_settings.path')) {
					$config[] = "path={$path}";
				}
				if ($host = data_get($protocol_settings, 'network_settings.host', $server['host'])) {
					$config[] = "host={$host}";
				}
				break;
			default:
				$config[] = "transport=tcp";
				break;
		}

		$config = array_filter($config);
		$uri = implode(',', $config) . "\r\n";
		return $uri;
	}

    public static function buildHysteria($password, $server, $user = null)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        if ((int) data_get($protocol_settings, 'version') !== 2) {
            return '';
        }

        $config = [
            "{$server['name']}=Hysteria2",
            $server['host'],
            $server['port'],
            "\"{$password}\"",
        ];

        if ($serverName = data_get($protocol_settings, 'tls.server_name')) {
            $config[] = "sni={$serverName}";
        }

        $config[] = 'skip-cert-verify=' . (data_get($protocol_settings, 'tls.allow_insecure', false) ? 'true' : 'false');

        if (data_get($protocol_settings, 'obfs.open')) {
            $obfsPassword = data_get($protocol_settings, 'obfs.password');
            if ($obfsPassword !== null && $obfsPassword !== '') {
                if (data_get($protocol_settings, 'obfs.type') === 'gecko') {
                    $config[] = "gecko-password=\"{$obfsPassword}\"";
                } else {
                    $config[] = "salamander-password={$obfsPassword}";
                }
            }
        }

        if ($ports = data_get($server, 'ports')) {
            $ports = str_replace('-', ':', (string) $ports);
            $config[] = "server-ports=\"{$ports}\"";
        }

        if ($hopInterval = data_get($protocol_settings, 'hop_interval')) {
            $config[] = 'hop-interval=' . (int) $hopInterval;
        }

        if ($down = data_get($protocol_settings, 'bandwidth.down')) {
            $config[] = "download-bandwidth={$down}";
        }

        $config[] = 'udp=true';
        $config = array_filter($config);
        return implode(',', $config) . "\r\n";
    }
    
    public static function buildAnyTLS($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
    
        $config = [
            "{$server['name']}=anytls",
            "{$server['host']}",
            "{$server['port']}",
            "{$password}",
            "udp=true"
        ];
    
        if ($serverName = data_get($protocol_settings, 'tls.server_name')) {
            $config[] = "sni={$serverName}";
        }
         // ✅ 跳过证书校验
         if (data_get($protocol_settings, 'tls.allow_insecure')) {
            $config[] = 'skip-cert-verify=true';
        }
 
        $config = array_filter($config);
    
        return implode(',', $config) . "\r\n";
    }
}
