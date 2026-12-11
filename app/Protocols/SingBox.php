<?php
namespace App\Protocols;

use App\Utils\Helper;
use Illuminate\Support\Arr;
use App\Support\AbstractProtocol;
use App\Models\Server;
use Log;

class SingBox extends AbstractProtocol
{
    public $flags = ['sing-box', 'hiddify', 'sfm', 'sfa', 'sfi', 'sft', 'sfw', 'sfl'];
    public $allowedProtocols = [
        Server::TYPE_SHADOWSOCKS,
        Server::TYPE_TROJAN,
        Server::TYPE_VMESS,
        Server::TYPE_VLESS,
        Server::TYPE_HYSTERIA,
        Server::TYPE_TUIC,
        Server::TYPE_ANYTLS,
        Server::TYPE_SOCKS,
        Server::TYPE_HTTP,
        Server::TYPE_NAIVE,
    ];
    private $config;
    const CUSTOM_TEMPLATE_FILE = 'resources/rules/custom.sing-box.json';
    const DEFAULT_TEMPLATE_FILE = 'resources/rules/default.sing-box.json';

    /**
     * 多客户端协议支持配置
     */
    protected $protocolRequirements = [
        'sing-box' => [
            'vless' => [
                'base_version' => '1.5.0',
                'protocol_settings.flow' => [
                    'xtls-rprx-vision' => '1.5.0'
                ],
                'protocol_settings.tls' => [
                    '2' => '1.6.0' // Reality
                ],
                'protocol_settings.tls_settings.ech.enabled' => [
                    1 => '1.5.0'
                ],
                'protocol_settings.network' => [
                    'xhttp' => '9999.0.0'
                ]
            ],
            'vmess' => [
                'protocol_settings.tls_settings.ech.enabled' => [
                    1 => '1.5.0'
                ],
                'protocol_settings.network' => [
                    'xhttp' => '9999.0.0'
                ]
            ],
            'trojan' => [
                'protocol_settings.tls_settings.ech.enabled' => [
                    1 => '1.5.0'
                ],
                'protocol_settings.network' => [
                    'xhttp' => '9999.0.0'
                ]
            ],
            'hysteria' => [
                'base_version' => '1.5.0',
                'protocol_settings.version' => [
                    '2' => '1.5.0' // Hysteria 2
                ],
                'protocol_settings.tls.ech.enabled' => [
                    1 => '1.5.0'
                ],
                'protocol_settings.obfs.type' => [
                    'gecko' => '1.14.0'
                ]
            ],
            'tuic' => [
                'base_version' => '1.5.0',
                'protocol_settings.tls.ech.enabled' => [
                    1 => '1.5.0'
                ]
            ],
            'ssh' => [
                'base_version' => '1.8.0'
            ],
            'juicity' => [
                'base_version' => '1.7.0'
            ],
            'wireguard' => [
                'base_version' => '1.5.0'
            ],
            'anytls' => [
                'base_version' => '1.12.0',
                'protocol_settings.tls.ech.enabled' => [
                    1 => '1.12.0'
                ]
            ],
            'socks' => [
                'protocol_settings.tls_settings.ech.enabled' => [
                    1 => '1.5.0'
                ]
            ],
            'naive' => [
                'base_version' => '1.13.0',
                'protocol_settings.tls_settings.ech.enabled' => [
                    1 => '1.5.0'
                ]
            ],
            'http' => [
                'protocol_settings.tls_settings.ech.enabled' => [
                    1 => '1.5.0'
                ]
            ],
        ]
    ];

    public function handle()
    {
        $appName = admin_setting('app_name', 'XBoard');
        $this->config = $this->loadConfig();
        $this->buildOutbounds();
        $this->buildRule();
        $this->adaptConfigForVersion();
        $user = $this->user;

        return response()
            ->json($this->config)
            ->header('profile-title', 'base64:' . base64_encode($appName))
            ->header('subscription-userinfo', "upload={$user['u']}; download={$user['d']}; total={$user['transfer_enable']}; expire={$user['expired_at']}")
            ->header('profile-update-interval', '24');
    }

    protected function filterServersByVersion()
    {
        $this->filterByAllowedProtocols();
        $coreVersion = $this->getSingBoxCoreVersion();

        if (blank($coreVersion)) {
            return $this->servers;
        }

        return collect($this->servers)
            ->filter(fn($server) => $this->isCompatible($server))
            ->values()
            ->all();
    }

    protected function isCompatible($server)
    {
        $serverType = $server['type'] ?? null;
        $coreVersion = $this->getSingBoxCoreVersion();

        if (blank($coreVersion)) {
            return true;
        }

        if (isset($this->protocolRequirements['*'][$serverType])) {
            if (!$this->checkVersionRequirements($this->protocolRequirements['*'][$serverType], $server, $coreVersion)) {
                return false;
            }
        }

        if (!isset($this->protocolRequirements['sing-box'][$serverType])) {
            return true;
        }

        return $this->checkVersionRequirements($this->protocolRequirements['sing-box'][$serverType], $server, $coreVersion);
    }

    private function checkVersionRequirements(array $requirements, array $server, string $version): bool
    {
        if (isset($requirements['base_version']) && version_compare($version, $requirements['base_version'], '<')) {
            return false;
        }

        foreach ($requirements as $field => $filterRule) {
            if (in_array($field, ['base_version', 'incompatible'], true)) {
                continue;
            }

            $actualValue = data_get($server, $field);
            if (is_bool($actualValue)) {
                $actualValue = (int) $actualValue;
            }

            if (is_array($filterRule) && isset($filterRule['whitelist'])) {
                $allowedValues = $filterRule['whitelist'];
                $strict = $filterRule['strict'] ?? false;
                if (!empty($allowedValues) && is_int(array_key_first($allowedValues))) {
                    $allowedValues = array_fill_keys($allowedValues, '0.0.0');
                }
                if ($strict) {
                    if ($actualValue === null || (!is_string($actualValue) && !is_int($actualValue))) {
                        return false;
                    }
                    if (!isset($allowedValues[$actualValue])) {
                        return false;
                    }
                    $requiredVersion = $allowedValues[$actualValue];
                    if ($requiredVersion !== '0.0.0' && version_compare($version, $requiredVersion, '<')) {
                        return false;
                    }
                    continue;
                }
            } else {
                $allowedValues = $filterRule;
            }

            if ($actualValue === null || (!is_string($actualValue) && !is_int($actualValue))) {
                continue;
            }
            if (!isset($allowedValues[$actualValue])) {
                continue;
            }
            $requiredVersion = $allowedValues[$actualValue];
            if ($requiredVersion !== '0.0.0' && version_compare($version, $requiredVersion, '<')) {
                return false;
            }
        }

        return true;
    }

    protected function loadConfig()
    {
        $jsonData = subscribe_template('singbox');

        return is_array($jsonData) ? $jsonData : json_decode($jsonData, true);
    }

    protected function buildOutbounds()
    {
        $outbounds = $this->config['outbounds'];
        $proxies = [];
        foreach ($this->servers as $item) {
            $protocol_settings = $item['protocol_settings'];
            if ($item['type'] === Server::TYPE_SHADOWSOCKS) {
                $ssConfig = $this->buildShadowsocks($item['password'], $item);
                $proxies[] = $ssConfig;
            }
            if ($item['type'] === Server::TYPE_TROJAN) {
                $trojanConfig = $this->buildTrojan($this->user['uuid'], $item);
                $proxies[] = $trojanConfig;
            }
            if ($item['type'] === Server::TYPE_VMESS) {
                $vmessConfig = $this->buildVmess($this->user['uuid'], $item);
                $proxies[] = $vmessConfig;
            }
            if (
                $item['type'] === Server::TYPE_VLESS
                && in_array(data_get($protocol_settings, 'network'), ['tcp', 'ws', 'grpc', 'http', 'quic', 'httpupgrade'])
            ) {
                $vlessConfig = $this->buildVless($this->user['uuid'], $item);
                $proxies[] = $vlessConfig;
            }
            if ($item['type'] === Server::TYPE_HYSTERIA) {
                $hysteriaConfig = $this->buildHysteria($this->user['uuid'], $item);
                $proxies[] = $hysteriaConfig;
            }
            if ($item['type'] === Server::TYPE_TUIC) {
                $tuicConfig = $this->buildTuic($this->user['uuid'], $item);
                $proxies[] = $tuicConfig;
            }
            if ($item['type'] === Server::TYPE_ANYTLS) {
                $anytlsConfig = $this->buildAnyTLS($this->user['uuid'], $item);
                $proxies[] = $anytlsConfig;
            }
            if ($item['type'] === Server::TYPE_SOCKS) {
                $socksConfig = $this->buildSocks($this->user['uuid'], $item);
                $proxies[] = $socksConfig;
            }
            if ($item['type'] === Server::TYPE_HTTP) {
                $httpConfig = $this->buildHttp($this->user['uuid'], $item);
                $proxies[] = $httpConfig;
            }
            if ($item['type'] === Server::TYPE_NAIVE) {
                $naiveConfig = $this->buildNaive($this->user['uuid'], $item);
                $proxies[] = $naiveConfig;
            }
        }
        foreach ($outbounds as &$outbound) {
            if (!in_array($outbound['type'], ['urltest', 'selector'])) {
                continue;
            }

            $include = $outbound['include'] ?? null;
            $exclude = $outbound['exclude'] ?? null;
            $fallback = $outbound['fallback'] ?? null;
            unset($outbound['include'], $outbound['exclude'], $outbound['fallback']);

            $allTags = array_column($proxies, 'tag');
            $tags = $allTags;

            if ($include !== null && $include !== '') {
                $tags = array_values(array_filter(
                    $tags,
                    fn($tag) => $this->matchesPattern($include, $tag)
                ));
            }

            if ($exclude !== null && $exclude !== '') {
                $tags = array_values(array_filter(
                    $tags,
                    fn($tag) => !$this->matchesPattern($exclude, $tag)
                ));
            }

            if (empty($tags) && $fallback !== null) {
                $tags = $this->resolveFallback($fallback, $allTags, $outbounds, $outbound['tag'] ?? '');
            }

            $existingOutbounds = $outbound['outbounds'] ?? [];

            if (in_array('{all}', $existingOutbounds, true)) {
                $merged = [];
                foreach ($existingOutbounds as $entry) {
                    if ($entry === '{all}') {
                        foreach ($tags as $tag) {
                            $merged[] = $tag;
                        }
                    } else {
                        $merged[] = $entry;
                    }
                }
                $outbound['outbounds'] = array_values(array_unique($merged));
            } elseif (!empty($tags)) {
                $outbound['outbounds'] = array_values(array_unique(array_merge(
                    $existingOutbounds,
                    $tags
                )));
            }
        }
        unset($outbound);

        $outbounds = array_merge($outbounds, $proxies);
        $this->config['outbounds'] = $outbounds;
        return $outbounds;
    }

    /**
     * Safely match a user-supplied pattern against a node tag.
     *
     * Accepts either:
     *   - a bare pattern (e.g. "HK|香港") — wrapped with `~...~ui` delimiters
     *   - a fully-delimited pattern (e.g. "/foo/i", "#bar#u") — used as-is
     *
     * Uses `~` as the default delimiter (rare in node names) and escapes any
     * literal `~` in bare patterns. Invalid patterns never throw; they log a
     * warning and return false so the outbound simply stays empty rather than
     * breaking subscription generation.
     */
    protected function matchesPattern(string $pattern, string $subject): bool
    {
        static $cache = [];

        if (!isset($cache[$pattern])) {
            $trimmed = trim($pattern);
            $first = $trimmed !== '' ? $trimmed[0] : '';
            $looksDelimited = in_array($first, ['/', '#', '~', '@', '%'], true)
                && preg_match('/^(.)(.*)\1[a-zA-Z]*$/us', $trimmed) === 1;

            $cache[$pattern] = $looksDelimited
                ? $trimmed
                : '~' . str_replace('~', '\~', $pattern) . '~ui';
        }

        $compiled = $cache[$pattern];

        $result = @preg_match($compiled, $subject);

        if ($result === false) {
            $err = preg_last_error_msg();
            Log::warning("[SingBox] invalid outbound pattern {$pattern}: {$err}");
            $cache[$pattern] = '~(*FAIL)~';
            return false;
        }

        return $result === 1;
    }

    /**
     * Resolve a fallback value into a list of usable outbound tags.
     *
     * Accepted shapes (string or array, mixed freely):
     *   - "direct"                 → built-in outbound tag (direct/block/...)
     *   - "Singapore-03"           → exact node tag
     *   - "节点选择"                → another group's tag defined in template
     *   - "JP|日本"                → pattern matched against available node tags
     *   - ["HK-01", "JP-02"]       → list, each resolved in order, first hit wins
     *   - ["JP|日本", "direct"]    → pattern first, then hard fallback
     *
     * Returns the first non-empty resolution. Logs if nothing resolves.
     */
    protected function resolveFallback($fallback, array $allTags, array $outbounds, string $groupTag): array
    {
        $candidates = is_array($fallback) ? $fallback : [$fallback];
        $templateTags = array_column($outbounds, 'tag');

        foreach ($candidates as $candidate) {
            if (!is_string($candidate) || $candidate === '') {
                continue;
            }

            if (in_array($candidate, $allTags, true) || in_array($candidate, $templateTags, true)) {
                return [$candidate];
            }

            $matched = array_values(array_filter(
                $allTags,
                fn($tag) => $this->matchesPattern($candidate, $tag)
            ));

            if (!empty($matched)) {
                return $matched;
            }
        }

        Log::warning("[SingBox] outbound group '{$groupTag}' fallback unresolved; group left empty");
        return [];
    }

    /**
     * Build rule
     */
    protected function buildRule()
    {
        if (isset($this->config['route'])) {
            $rules = $this->config['route']['rules'] ?? [];
            $this->config['route']['rules'] = $rules;
        }
    }

    /**
     * 根据客户端版本自适应配置格式
     * 模板基准格式: 1.14.0+ (兼容 1.10～1.14 双向自适应)
     */
    protected function adaptConfigForVersion(): void
    {
        $coreVersion = $this->getSingBoxCoreVersion();
        if (empty($coreVersion)) {
            return;
        }

        // >= 1.13.0: 移除已删除的 block/dns 出站与入站旧字段，确保 sniff action
        if (version_compare($coreVersion, '1.13.0', '>=')) {
            $this->upgradeSpecialOutboundsToActions();
            $this->removeDeprecatedInboundFields();
            $this->ensureSniffRule();
        }

        // >= 1.14.0: 升级 DNS/http_clients/rule_set 至 1.14 规范
        if (version_compare($coreVersion, '1.14.0', '>=')) {
            $this->upgradeConfigTo114();
        }

        // < 1.14.0: 降级 1.14 新增的 http_clients / $schema / store_dns
        if (version_compare($coreVersion, '1.14.0', '<')) {
            $this->downgradeFrom114();
        }

        // < 1.12.0: DNS 新格式降级为旧 address、block server 与 outbound: ["any"]
        if (version_compare($coreVersion, '1.12.0', '<')) {
            $this->convertDnsServersToLegacy();
            $this->downgradeDnsRulesToLegacy();
        }

        // < 1.11.0: rule action 降级为旧出站; 恢复废弃字段
        if (version_compare($coreVersion, '1.11.0', '<')) {
            $this->downgradeActionsToSpecialOutbounds();
            $this->restoreDeprecatedInboundFields();
        }

        // < 1.10.0: tun address 数组 → inet4_address/inet6_address
        if (version_compare($coreVersion, '1.10.0', '<')) {
            $this->convertTunAddressToLegacy();
        }
    }

    /**
     * 获取核心版本 (SFA/SFI/SFM/SFW/SFL/Hiddify 等映射到内核版本)
     */
    private function getSingBoxCoreVersion(): ?string
    {
        if (!empty($this->userAgent)) {
            if (preg_match('/sing-box[\/\s]+v?(\d+(?:\.\d+){0,2})/i', $this->userAgent, $matches)) {
                return $matches[1];
            }
            if (preg_match('/\b(?:sfa|sfi|sfm|sft|sfw|sfl)[\/\s]+v?(\d+(?:\.\d+){0,2})/i', $this->userAgent, $matches)) {
                return $matches[1];
            }
        }

        if (!empty($this->clientVersion)) {
            $clientName = strtolower((string) $this->clientName);
            if (in_array($clientName, ['sing-box', 'sfa', 'sfi', 'sfm', 'sft', 'sfw', 'sfl'], true)) {
                return ltrim((string) $this->clientVersion, 'vV');
            }
        }

        return '1.14.0';
    }

    /**
     * sing-box >= 1.13.0: 移除所有入站已废弃字段
     */
    private function removeDeprecatedInboundFields(): void
    {
        if (!isset($this->config['inbounds']) || !is_array($this->config['inbounds'])) {
            return;
        }

        foreach ($this->config['inbounds'] as &$inbound) {
            unset(
                $inbound['sniff'],
                $inbound['sniff_override_destination'],
                $inbound['domain_strategy'],
                $inbound['endpoint_independent_nat']
            );
        }
        unset($inbound);
    }

    /**
     * sing-box >= 1.13.0: 确保 route.rules 包含 {"action": "sniff"}
     */
    private function ensureSniffRule(): void
    {
        if (!isset($this->config['route']) || !is_array($this->config['route'])) {
            return;
        }

        $rules = $this->config['route']['rules'] ?? [];
        foreach ($rules as $rule) {
            if (($rule['action'] ?? null) === 'sniff') {
                return;
            }
        }

        array_unshift($rules, ['action' => 'sniff']);
        $this->config['route']['rules'] = $rules;
    }

    /**
     * sing-box >= 1.14.0: 自动升级旧模板中的 DNS、detour 与 rule_set 格式
     */
    private function upgradeConfigTo114(): void
    {
        $emptyDirectTags = $this->getEmptyDirectOutboundTags();
        $this->upgradeDnsTo114($emptyDirectTags);
        $this->stripEmptyDirectDetourOnHttpClients($emptyDirectTags);
        $this->migrateDownloadDetourToHttpClients($emptyDirectTags);
    }

    private function getEmptyDirectOutboundTags(): array
    {
        $emptyDirectTags = [];
        $nonEmptyTags = [];

        foreach ($this->config['outbounds'] ?? [] as $outbound) {
            $tag = $outbound['tag'] ?? null;
            if (!is_string($tag) || $tag === '') {
                continue;
            }
            if (($outbound['type'] ?? '') === 'direct' && count(array_diff(array_keys($outbound), ['tag', 'type'])) === 0) {
                $emptyDirectTags[] = $tag;
            } else {
                $nonEmptyTags[] = $tag;
            }
        }

        if (!in_array('direct', $nonEmptyTags, true) && !in_array('direct', $emptyDirectTags, true)) {
            $emptyDirectTags[] = 'direct';
        }

        return $emptyDirectTags;
    }

    private function upgradeDnsTo114(array $emptyDirectTags): void
    {
        if (!isset($this->config['dns']) || !is_array($this->config['dns'])) {
            return;
        }

        unset($this->config['dns']['independent_cache']);

        $blockDnsTags = [];
        if (isset($this->config['dns']['servers']) && is_array($this->config['dns']['servers'])) {
            $upgradedServers = [];
            foreach ($this->config['dns']['servers'] as $server) {
                if (isset($server['detour']) && in_array($server['detour'], $emptyDirectTags, true)) {
                    unset($server['detour']);
                }

                if (isset($server['address_resolver'])) {
                    if (empty($server['domain_resolver'])) {
                        $server['domain_resolver'] = $server['address_resolver'];
                    }
                    unset($server['address_resolver'], $server['address_strategy']);
                }

                if (isset($server['address'])) {
                    $parsed = $this->parseLegacyDnsAddress((string) $server['address']);
                    unset($server['address']);

                    if ($parsed === null) {
                        if (!empty($server['tag'])) {
                            $blockDnsTags[] = $server['tag'];
                        }
                        continue;
                    }

                    $server = array_merge($server, $parsed);
                } elseif (in_array($server['type'] ?? '', ['block', 'rcode'], true)) {
                    if (!empty($server['tag'])) {
                        $blockDnsTags[] = $server['tag'];
                    }
                    continue;
                }

                $upgradedServers[] = $server;
            }
            $this->config['dns']['servers'] = $upgradedServers;
        }

        if (isset($this->config['dns']['rules']) && is_array($this->config['dns']['rules'])) {
            $nonConditionKeys = ['server', 'action', 'disable_cache', 'rewrite_ttl', 'client_subnet', 'strategy', 'rcode', 'method', 'invert'];
            $upgradedRules = [];
            foreach ($this->config['dns']['rules'] as $rule) {
                if (isset($rule['outbound'])) {
                    $outbounds = is_array($rule['outbound']) ? $rule['outbound'] : [$rule['outbound']];
                    if (in_array('any', $outbounds, true) && empty($this->config['route']['default_domain_resolver']) && !empty($rule['server'])) {
                        $this->config['route']['default_domain_resolver'] = $rule['server'];
                    }
                    unset($rule['outbound']);
                    if (empty(array_diff(array_keys($rule), $nonConditionKeys))) {
                        continue;
                    }
                }

                if (isset($rule['server']) && in_array($rule['server'], $blockDnsTags, true)) {
                    unset($rule['server']);
                    $rule['action'] = 'reject';
                }

                $upgradedRules[] = $rule;
            }
            $this->config['dns']['rules'] = $upgradedRules;
        }
    }

    private function parseLegacyDnsAddress(string $address): ?array
    {
        $trimmed = trim($address);
        $lower = strtolower($trimmed);

        if ($lower === '' || str_starts_with($lower, 'rcode://')) {
            return null;
        }

        if ($lower === 'local') {
            return ['type' => 'local'];
        }

        if ($lower === 'fakeip') {
            return ['type' => 'fakeip'];
        }

        if (str_starts_with($lower, 'dhcp://')) {
            $interface = substr($trimmed, 7);
            $result = ['type' => 'dhcp'];
            if ($interface !== '' && strtolower($interface) !== 'auto') {
                $result['interface'] = $interface;
            }
            return $result;
        }

        if (preg_match('/^(https?|h3|tls|tcp|quic|udp):\/\//i', $trimmed)) {
            $parts = parse_url($trimmed);
            if ($parts !== false && !empty($parts['host'])) {
                $scheme = strtolower($parts['scheme']);
                $type = $scheme === 'http' ? 'https' : $scheme;
                $result = [
                    'type' => $type,
                    'server' => trim($parts['host'], '[]'),
                ];
                if (!empty($parts['port'])) {
                    $result['server_port'] = (int) $parts['port'];
                }
                if (in_array($type, ['https', 'h3'], true) && !empty($parts['path']) && $parts['path'] !== '/dns-query') {
                    $result['path'] = $parts['path'];
                }
                return $result;
            }
        }

        // Bare IPv6 with port: [addr]:port
        if (preg_match('/^\[([^\]]+)\]:(\d+)$/', $trimmed, $m)) {
            return [
                'type' => 'udp',
                'server' => $m[1],
                'server_port' => (int) $m[2],
            ];
        }

        // Bare IPv4/hostname with port: host:port (excluding bare IPv6 containing multiple colons)
        if (substr_count($trimmed, ':') === 1 && preg_match('/^([^:]+):(\d+)$/', $trimmed, $m)) {
            return [
                'type' => 'udp',
                'server' => $m[1],
                'server_port' => (int) $m[2],
            ];
        }

        return [
            'type' => 'udp',
            'server' => trim($trimmed, '[]'),
        ];
    }

    private function stripEmptyDirectDetourOnHttpClients(array $emptyDirectTags): void
    {
        if (!isset($this->config['http_clients']) || !is_array($this->config['http_clients'])) {
            return;
        }

        foreach ($this->config['http_clients'] as &$client) {
            if (isset($client['detour']) && in_array($client['detour'], $emptyDirectTags, true)) {
                unset($client['detour']);
            }
        }
        unset($client);
    }

    private function migrateDownloadDetourToHttpClients(array $emptyDirectTags): void
    {
        if (empty($this->config['route']['rule_set']) || !is_array($this->config['route']['rule_set'])) {
            return;
        }

        $httpClients = $this->config['http_clients'] ?? [];
        $existingTags = array_column($httpClients, 'tag');
        $detourToClientTag = [];

        foreach ($httpClients as $client) {
            $tag = $client['tag'] ?? null;
            if (!is_string($tag) || $tag === '') {
                continue;
            }
            $detour = $client['detour'] ?? null;
            if ($detour === null) {
                $detourToClientTag['__direct__'] = $detourToClientTag['__direct__'] ?? $tag;
            } else {
                $detourToClientTag[$detour] = $detourToClientTag[$detour] ?? $tag;
            }
        }

        $clientUsageCounts = [];
        $migratedIndices = [];

        foreach ($this->config['route']['rule_set'] as $idx => &$ruleSet) {
            if (!isset($ruleSet['download_detour'])) {
                continue;
            }

            $detour = (string) $ruleSet['download_detour'];
            unset($ruleSet['download_detour']);

            $isDirect = in_array($detour, $emptyDirectTags, true);
            $lookupKey = $isDirect ? '__direct__' : $detour;

            if (!isset($detourToClientTag[$lookupKey])) {
                $baseTag = $isDirect ? 'direct-http' : 'http-' . $detour;
                $candidateTag = $baseTag;
                $suffix = 2;
                while (in_array($candidateTag, $existingTags, true)) {
                    $candidateTag = "{$baseTag}-{$suffix}";
                    $suffix++;
                }

                $newClient = ['tag' => $candidateTag];
                if (!$isDirect) {
                    $newClient['detour'] = $detour;
                }
                $httpClients[] = $newClient;
                $existingTags[] = $candidateTag;
                $detourToClientTag[$lookupKey] = $candidateTag;
            }

            $clientTag = $detourToClientTag[$lookupKey];
            $clientUsageCounts[$clientTag] = ($clientUsageCounts[$clientTag] ?? 0) + 1;
            $migratedIndices[$idx] = $clientTag;
        }
        unset($ruleSet);

        if (empty($migratedIndices)) {
            return;
        }

        $this->config['http_clients'] = $httpClients;

        if (empty($this->config['route']['default_http_client'])) {
            arsort($clientUsageCounts);
            $this->config['route']['default_http_client'] = (string) array_key_first($clientUsageCounts);
        }

        $defaultHttpClient = $this->config['route']['default_http_client'];
        foreach ($migratedIndices as $idx => $clientTag) {
            if ($clientTag !== $defaultHttpClient && empty($this->config['route']['rule_set'][$idx]['http_client'])) {
                $this->config['route']['rule_set'][$idx]['http_client'] = $clientTag;
            }
        }
    }

    /**
     * sing-box < 1.14.0: 降级 1.14 新增字段 (http_clients / $schema / store_dns / bbr_profile)
     */
    private function downgradeFrom114(): void
    {
        $httpClientDetours = [];
        foreach ($this->config['http_clients'] ?? [] as $client) {
            $tag = $client['tag'] ?? null;
            if (is_string($tag) && $tag !== '') {
                $httpClientDetours[$tag] = $client['detour'] ?? 'direct';
            }
        }

        $defaultHttpClient = $this->config['route']['default_http_client'] ?? null;

        if (isset($this->config['route']['rule_set']) && is_array($this->config['route']['rule_set'])) {
            foreach ($this->config['route']['rule_set'] as &$ruleSet) {
                $clientTag = $ruleSet['http_client'] ?? $defaultHttpClient;
                if (($ruleSet['type'] ?? 'remote') === 'remote' && $clientTag !== null && !isset($ruleSet['download_detour'])) {
                    $ruleSet['download_detour'] = $httpClientDetours[$clientTag] ?? 'direct';
                }
                unset($ruleSet['http_client']);
            }
            unset($ruleSet);
        }

        unset($this->config['http_clients']);
        unset($this->config['route']['default_http_client']);
        unset($this->config['$schema']);

        if (isset($this->config['experimental']['cache_file']) && is_array($this->config['experimental']['cache_file'])) {
            unset($this->config['experimental']['cache_file']['store_dns']);
        }

        if (isset($this->config['outbounds']) && is_array($this->config['outbounds'])) {
            foreach ($this->config['outbounds'] as &$outbound) {
                if (($outbound['type'] ?? '') === 'hysteria2') {
                    unset($outbound['bbr_profile']);
                }
            }
            unset($outbound);
        }
    }

    /**
     * sing-box < 1.12.0: 降级 DNS action: reject 與 route.default_domain_resolver
     */
    private function downgradeDnsRulesToLegacy(): void
    {
        if (!isset($this->config['dns']) || !is_array($this->config['dns'])) {
            return;
        }

        $rules = $this->config['dns']['rules'] ?? [];
        $needsBlockServer = false;
        $blockTag = 'block';

        foreach ($this->config['dns']['servers'] ?? [] as $server) {
            $addr = (string) ($server['address'] ?? '');
            if (str_starts_with($addr, 'rcode://') && !empty($server['tag'])) {
                $blockTag = $server['tag'];
                break;
            }
        }

        foreach ($rules as &$rule) {
            if (($rule['action'] ?? null) === 'reject') {
                unset($rule['action']);
                $rule['server'] = $blockTag;
                $needsBlockServer = true;
            } elseif (($rule['action'] ?? null) === 'route') {
                unset($rule['action']);
            }
        }
        unset($rule);

        if ($needsBlockServer) {
            $existingServerTags = array_column($this->config['dns']['servers'] ?? [], 'tag');
            if (!in_array($blockTag, $existingServerTags, true)) {
                $this->config['dns']['servers'][] = [
                    'tag' => $blockTag,
                    'address' => 'rcode://refused',
                ];
            }
        }

        if (isset($this->config['route']['default_domain_resolver'])) {
            $resolver = $this->config['route']['default_domain_resolver'];
            unset($this->config['route']['default_domain_resolver']);

            if (is_array($resolver)) {
                $resolver = $resolver['server'] ?? null;
            }

            if (is_string($resolver) && $resolver !== '') {
                $hasAnyOutboundRule = false;
                foreach ($rules as $rule) {
                    $outbounds = isset($rule['outbound']) ? (array) $rule['outbound'] : [];
                    if (in_array('any', $outbounds, true)) {
                        $hasAnyOutboundRule = true;
                        break;
                    }
                }
                if (!$hasAnyOutboundRule) {
                    array_unshift($rules, [
                        'outbound' => ['any'],
                        'server' => $resolver,
                    ]);
                }
            }
        }

        $this->config['dns']['rules'] = $rules;
    }

    /**
     * sing-box >= 1.13.0: block/dns 出站升级为 action
     */
    private function upgradeSpecialOutboundsToActions(): void
    {
        $removedTags = [];
        $this->config['outbounds'] = array_values(array_filter(
            $this->config['outbounds'] ?? [],
            function ($outbound) use (&$removedTags) {
                if (in_array($outbound['type'] ?? '', ['block', 'dns'])) {
                    $removedTags[$outbound['tag']] = $outbound['type'];
                    return false;
                }
                return true;
            }
        ));

        if (empty($removedTags)) {
            return;
        }

        if (isset($this->config['route']['rules'])) {
            foreach ($this->config['route']['rules'] as &$rule) {
                if (!isset($rule['outbound']) || !isset($removedTags[$rule['outbound']])) {
                    continue;
                }
                $type = $removedTags[$rule['outbound']];
                unset($rule['outbound']);
                $rule['action'] = $type === 'dns' ? 'hijack-dns' : 'reject';
            }
            unset($rule);
        }
    }

    /**
     * sing-box < 1.11.0: rule action 降级为旧 block/dns 出站並移除 sniff action
     */
    private function downgradeActionsToSpecialOutbounds(): void
    {
        $needsDnsOutbound = false;
        $needsBlockOutbound = false;

        if (isset($this->config['route']['rules'])) {
            $filteredRules = [];
            foreach ($this->config['route']['rules'] as $rule) {
                if (isset($rule['action'])) {
                    switch ($rule['action']) {
                        case 'sniff':
                            continue 2;
                        case 'hijack-dns':
                            unset($rule['action']);
                            $rule['outbound'] = 'dns-out';
                            $needsDnsOutbound = true;
                            break;
                        case 'reject':
                            unset($rule['action']);
                            $rule['outbound'] = 'block';
                            $needsBlockOutbound = true;
                            break;
                    }
                }
                $filteredRules[] = $rule;
            }
            $this->config['route']['rules'] = $filteredRules;
        }

        $existingTags = array_column($this->config['outbounds'] ?? [], 'tag');
        if ($needsBlockOutbound && !in_array('block', $existingTags, true)) {
            $this->config['outbounds'][] = ['type' => 'block', 'tag' => 'block'];
        }
        if ($needsDnsOutbound && !in_array('dns-out', $existingTags, true)) {
            $this->config['outbounds'][] = ['type' => 'dns', 'tag' => 'dns-out'];
        }
    }

    /**
     * sing-box < 1.11.0: 恢复废弃的入站字段
     */
    private function restoreDeprecatedInboundFields(): void
    {
        if (!isset($this->config['inbounds'])) {
            return;
        }
        foreach ($this->config['inbounds'] as &$inbound) {
            if (($inbound['type'] ?? '') === 'tun') {
                $inbound['endpoint_independent_nat'] = true;
            }
            if (in_array($inbound['type'] ?? '', ['tun', 'socks', 'mixed'], true) || !empty($inbound['sniff'])) {
                $inbound['sniff'] = true;
                $inbound['sniff_override_destination'] = true;
            }
        }
        unset($inbound);
    }

    private function getDefaultDirectOutboundTag(): string
    {
        foreach ($this->config['outbounds'] ?? [] as $outbound) {
            if (($outbound['type'] ?? '') === 'direct' && !empty($outbound['tag']) && is_string($outbound['tag'])) {
                return $outbound['tag'];
            }
        }
        return 'direct';
    }

    /**
     * sing-box < 1.12.0: 将新 DNS server type+server 格式转换为旧 address 格式
     */
    private function convertDnsServersToLegacy(): void
    {
        if (!isset($this->config['dns']['servers'])) {
            return;
        }
        $directTag = $this->getDefaultDirectOutboundTag();
        $dialingTypes = ['https', 'h3', 'tls', 'tcp', 'quic', 'udp', 'dhcp'];
        foreach ($this->config['dns']['servers'] as &$server) {
            if (isset($server['domain_resolver'])) {
                $server['address_resolver'] = $server['domain_resolver'];
                unset($server['domain_resolver']);
            }
            if (!isset($server['type'])) {
                continue;
            }
            $type = $server['type'];
            if (in_array($type, $dialingTypes, true) && empty($server['detour'])) {
                $server['detour'] = $directTag;
            }
            $host = $server['server'] ?? null;
            $port = $server['server_port'] ?? null;
            $path = $server['path'] ?? '/dns-query';
            switch ($type) {
                case 'https':
                case 'h3':
                    $portSuffix = $port ? ":{$port}" : '';
                    $server['address'] = "{$type}://{$host}{$portSuffix}{$path}";
                    break;
                case 'tls':
                case 'tcp':
                case 'quic':
                    $portSuffix = $port ? ":{$port}" : '';
                    $server['address'] = "{$type}://{$host}{$portSuffix}";
                    break;
                case 'udp':
                    $server['address'] = $port ? "{$host}:{$port}" : $host;
                    break;
                case 'local':
                    $server['address'] = 'local';
                    break;
                case 'dhcp':
                    $server['address'] = 'dhcp://' . ($server['interface'] ?? 'auto');
                    break;
                case 'block':
                    $server['address'] = 'rcode://refused';
                    break;
                case 'rcode':
                    $server['address'] = 'rcode://' . ($server['rcode'] ?? 'success');
                    unset($server['rcode']);
                    break;
                default:
                    $server['address'] = $host;
                    break;
            }
            unset($server['type'], $server['server'], $server['server_port'], $server['path'], $server['interface']);
        }
        unset($server);
    }

    /**
     * sing-box < 1.10.0: 将 tun address 数组转换为 inet4_address/inet6_address
     */
    private function convertTunAddressToLegacy(): void
    {
        if (!isset($this->config['inbounds'])) {
            return;
        }
        foreach ($this->config['inbounds'] as &$inbound) {
            if ($inbound['type'] !== 'tun' || !isset($inbound['address'])) {
                continue;
            }
            foreach ($inbound['address'] as $addr) {
                if (str_contains($addr, ':')) {
                    $inbound['inet6_address'] = $addr;
                } else {
                    $inbound['inet4_address'] = $addr;
                }
            }
            unset($inbound['address']);
        }
        unset($inbound);
    }

    protected function buildShadowsocks($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings');
        $array = [];
        $array['tag'] = $server['name'];
        $array['type'] = 'shadowsocks';
        $array['server'] = $server['host'];
        $array['server_port'] = $server['port'];
        $array['method'] = data_get($protocol_settings, 'cipher');
        $array['password'] = data_get($server, 'password', $password);
        if (data_get($protocol_settings, 'plugin') && data_get($protocol_settings, 'plugin_opts')) {
            $array['plugin'] = data_get($protocol_settings, 'plugin');
            $array['plugin_opts'] = data_get($protocol_settings, 'plugin_opts', '');
        }

        return $array;
    }


    protected function buildVmess($uuid, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $array = [
            'tag' => $server['name'],
            'type' => 'vmess',
            'server' => $server['host'],
            'server_port' => $server['port'],
            'uuid' => $uuid,
            'security' => 'auto',
            'alter_id' => 0,
        ];

        if ($protocol_settings['tls']) {
            $array['tls'] = [
                'enabled' => true,
                'insecure' => (bool) data_get($protocol_settings, 'tls_settings.allow_insecure'),
            ];

            $this->appendUtls($array['tls'], $protocol_settings);
            $this->appendEch($array['tls'], data_get($protocol_settings, 'tls_settings.ech'));

            if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                $array['tls']['server_name'] = $serverName;
            }
        }

        $this->appendMultiplex($array, $protocol_settings);

        if ($transport = $this->buildTransport($protocol_settings, $server)) {
            $array['transport'] = $transport;
        }
        return $array;
    }

    protected function buildVless($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            "type" => "vless",
            "tag" => $server['name'],
            "server" => $server['host'],
            "server_port" => $server['port'],
            "uuid" => $password,
            "packet_encoding" => "xudp",
        ];
        if ($flow = data_get($protocol_settings, 'flow')) {
            $array['flow'] = $flow;
        }

        if (data_get($protocol_settings, 'tls')) {
            $tlsMode = (int) data_get($protocol_settings, 'tls', 0);
            $tlsConfig = [
                'enabled' => true,
                'insecure' => $tlsMode === 2
                    ? (bool) data_get($protocol_settings, 'reality_settings.allow_insecure', false)
                    : (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false),
            ];

            $this->appendUtls($tlsConfig, $protocol_settings);

            switch ($tlsMode) {
                case 1:
                    $this->appendEch($tlsConfig, data_get($protocol_settings, 'tls_settings.ech'));
                    if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                        $tlsConfig['server_name'] = $serverName;
                    }
                    break;
                case 2:
                    $tlsConfig['server_name'] = data_get($protocol_settings, 'reality_settings.server_name');
                    $tlsConfig['reality'] = [
                        'enabled' => true,
                        'public_key' => data_get($protocol_settings, 'reality_settings.public_key'),
                        'short_id' => data_get($protocol_settings, 'reality_settings.short_id')
                    ];
                    break;
            }

            $array['tls'] = $tlsConfig;
        }

        $this->appendMultiplex($array, $protocol_settings);

        if ($transport = $this->buildTransport($protocol_settings, $server)) {
            $array['transport'] = $transport;
        }

        return $array;
    }

    protected function buildTrojan($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $array = [
            'tag' => $server['name'],
            'type' => 'trojan',
            'server' => $server['host'],
            'server_port' => $server['port'],
            'password' => $password,
        ];

        $tlsMode = (int) data_get($protocol_settings, 'tls', 1);
        $tlsConfig = ['enabled' => true];

        switch ($tlsMode) {
            case 2: // Reality
                $tlsConfig['insecure'] = (bool) data_get($protocol_settings, 'reality_settings.allow_insecure', false);
                $tlsConfig['server_name'] = data_get($protocol_settings, 'reality_settings.server_name');
                $tlsConfig['reality'] = [
                    'enabled' => true,
                    'public_key' => data_get($protocol_settings, 'reality_settings.public_key'),
                    'short_id' => data_get($protocol_settings, 'reality_settings.short_id'),
                ];
                break;
            default: // Standard TLS
                $tlsConfig['insecure'] = (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false);
                $this->appendEch($tlsConfig, data_get($protocol_settings, 'tls_settings.ech'));
                if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                    $tlsConfig['server_name'] = $serverName;
                }
                break;
        }

        $this->appendUtls($tlsConfig, $protocol_settings);
        $array['tls'] = $tlsConfig;

        $this->appendMultiplex($array, $protocol_settings);

        if ($transport = $this->buildTransport($protocol_settings, $server)) {
            $array['transport'] = $transport;
        }
        return $array;
    }

    protected function buildHysteria($password, $server): array
    {
        $protocol_settings = $server['protocol_settings'];
        $baseConfig = [
            'server' => $server['host'],
            'server_port' => $server['port'],
            'tag' => $server['name'],
            'tls' => [
                'enabled' => true,
                'insecure' => (bool) data_get($protocol_settings, 'tls.allow_insecure', false),
            ]
        ];
        // 支持 1.11.0 版本及以上 `server_ports` 和 `hop_interval` 配置
        $coreVersion = $this->getSingBoxCoreVersion();
        if ($coreVersion !== null && version_compare($coreVersion, '1.11.0', '>=')) {
            if (!empty($server['ports'])) {
                $baseConfig['server_ports'] = [str_replace('-', ':', $server['ports'])];
            }
            if (!empty($protocol_settings['hop_interval'])) {
                $baseConfig['hop_interval'] = "{$protocol_settings['hop_interval']}s";
            }
        }

        if ($serverName = data_get($protocol_settings, 'tls.server_name')) {
            $baseConfig['tls']['server_name'] = $serverName;
        }
        $this->appendEch($baseConfig['tls'], data_get($protocol_settings, 'tls.ech'));
        $speedConfig = [
            'up_mbps' => data_get($protocol_settings, 'bandwidth.up'),
            'down_mbps' => data_get($protocol_settings, 'bandwidth.down'),
        ];
        $bbrProfile = ($coreVersion !== null && version_compare($coreVersion, '1.14.0', '>='))
            ? data_get($protocol_settings, 'bbr_profile')
            : null;
        $versionConfig = match (data_get($protocol_settings, 'version', 1)) {
            2 => [
                'type' => 'hysteria2',
                'password' => $password,
                'obfs' => data_get($protocol_settings, 'obfs.open') ? [
                    'type' => data_get($protocol_settings, 'obfs.type'),
                    'password' => data_get($protocol_settings, 'obfs.password')
                ] : null,
                'bbr_profile' => (is_string($bbrProfile) && $bbrProfile !== '') ? $bbrProfile : null,
            ],
            default => [
                'type' => 'hysteria',
                'auth_str' => $password,
                'obfs' => data_get($protocol_settings, 'obfs.password'),
                'disable_mtu_discovery' => true,
            ]
        };

        return array_filter(
            array_merge($baseConfig, $speedConfig, $versionConfig),
            fn($v) => !is_null($v)
        );
    }

    protected function buildTuic($password, $server): array
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'type' => 'tuic',
            'tag' => $server['name'],
            'server' => $server['host'],
            'server_port' => $server['port'],
            'congestion_control' => data_get($protocol_settings, 'congestion_control', 'cubic'),
            'udp_relay_mode' => data_get($protocol_settings, 'udp_relay_mode', 'native'),
            'zero_rtt_handshake' => true,
            'heartbeat' => '10s',
            'tls' => [
                'enabled' => true,
                'insecure' => (bool) data_get($protocol_settings, 'tls.allow_insecure', false),
                'alpn' => data_get($protocol_settings, 'alpn', ['h3']),
            ]
        ];

        if ($serverName = data_get($protocol_settings, 'tls.server_name')) {
            $array['tls']['server_name'] = $serverName;
        }
        $this->appendEch($array['tls'], data_get($protocol_settings, 'tls.ech'));

        if (data_get($protocol_settings, 'version') === 4) {
            $array['token'] = $password;
        } else {
            $array['uuid'] = $password;
            $array['password'] = $password;
        }

        return $array;
    }

    protected function buildAnyTLS($password, $server): array
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'type' => 'anytls',
            'tag' => $server['name'],
            'server' => $server['host'],
            'password' => $password,
            'server_port' => $server['port'],
            'tls' => [
                'enabled' => true,
                'insecure' => (bool) data_get($protocol_settings, 'tls.allow_insecure', false),
                'alpn' => data_get($protocol_settings, 'alpn', ['h3']),
            ]
        ];

        if ($serverName = data_get($protocol_settings, 'tls.server_name')) {
            $array['tls']['server_name'] = $serverName;
        }
        $this->appendEch($array['tls'], data_get($protocol_settings, 'tls.ech'));

        return $array;
    }

    protected function buildSocks($password, $server): array
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'type' => 'socks',
            'tag' => $server['name'],
            'server' => $server['host'],
            'server_port' => $server['port'],
            'version' => '5', // 默认使用 socks5
            'username' => $password,
            'password' => $password,
        ];

        if (data_get($protocol_settings, 'udp_over_tcp')) {
            $array['udp_over_tcp'] = true;
        }

        return $array;
    }

    protected function buildHttp($password, $server): array
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'type' => 'http',
            'tag' => $server['name'],
            'server' => $server['host'],
            'server_port' => $server['port'],
            'username' => $password,
            'password' => $password,
        ];

        if ($path = data_get($protocol_settings, 'path')) {
            $array['path'] = $path;
        }

        if ($headers = data_get($protocol_settings, 'headers')) {
            $array['headers'] = $headers;
        }

        if (data_get($protocol_settings, 'tls')) {
            $array['tls'] = [
                'enabled' => true,
                'insecure' => (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false),
            ];

            if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                $array['tls']['server_name'] = $serverName;
            }
            $this->appendEch($array['tls'], data_get($protocol_settings, 'tls_settings.ech'));
        }

        return $array;
    }

    protected function buildNaive($password, $server): array
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'type' => 'naive',
            'tag' => $server['name'],
            'server' => $server['host'],
            'server_port' => $server['port'],
            'username' => $password,
            'password' => $password,
            'tls' => [
                'enabled' => true,
            ],
        ];

        $serverName = data_get($protocol_settings, 'tls_settings.server_name')
            ?? data_get($protocol_settings, 'tls.server_name');
        if ($serverName) {
            $array['tls']['server_name'] = $serverName;
        }

        $ech = data_get($protocol_settings, 'tls_settings.ech')
            ?? data_get($protocol_settings, 'tls.ech');
        $this->appendEch($array['tls'], $ech);

        return $array;
    }

    protected function buildTransport(array $protocol_settings, array $server): ?array
    {
        $transport = match (data_get($protocol_settings, 'network')) {
            'tcp' => data_get($protocol_settings, 'network_settings.header.type') === 'http' ? [
                'type' => 'http',
                'path' => Arr::random(data_get($protocol_settings, 'network_settings.header.request.path', ['/'])),
                'host' => data_get($protocol_settings, 'network_settings.header.request.headers.Host', [])
            ] : null,
            'ws' => [
                'type' => 'ws',
                'path' => data_get($protocol_settings, 'network_settings.path'),
                'headers' => ($host = data_get($protocol_settings, 'network_settings.headers.Host')) ? ['Host' => $host] : null,
                'max_early_data' => 0,
                // 'early_data_header_name' => 'Sec-WebSocket-Protocol'
            ],
            'grpc' => [
                'type' => 'grpc',
                'service_name' => data_get($protocol_settings, 'network_settings.serviceName')
            ],
            'h2' => [
                'type' => 'http',
                'host' => data_get($protocol_settings, 'network_settings.host'),
                'path' => data_get($protocol_settings, 'network_settings.path')
            ],
            'httpupgrade' => [
                'type' => 'httpupgrade',
                'path' => data_get($protocol_settings, 'network_settings.path'),
                'host' => data_get($protocol_settings, 'network_settings.host', $server['host']),
                'headers' => data_get($protocol_settings, 'network_settings.headers')
            ],
            'quic' => ['type' => 'quic'],
            default => null
        };

        if (!$transport) {
            return null;
        }

        return array_filter($transport, fn($v) => !is_null($v));
    }

    protected function appendMultiplex(&$array, $protocol_settings)
    {
        if ($multiplex = data_get($protocol_settings, 'multiplex')) {
            if (data_get($multiplex, 'enabled')) {
                $array['multiplex'] = [
                    'enabled' => true,
                    'protocol' => data_get($multiplex, 'protocol', 'yamux'),
                    'max_connections' => data_get($multiplex, 'max_connections'),
                    'min_streams' => data_get($multiplex, 'min_streams'),
                    'max_streams' => data_get($multiplex, 'max_streams'),
                    'padding' => (bool) data_get($multiplex, 'padding', false),
                ];
                if (data_get($multiplex, 'brutal.enabled')) {
                    $array['multiplex']['brutal'] = [
                        'enabled' => true,
                        'up_mbps' => data_get($multiplex, 'brutal.up_mbps'),
                        'down_mbps' => data_get($multiplex, 'brutal.down_mbps'),
                    ];
                }
                $array['multiplex'] = array_filter($array['multiplex'], fn($v) => !is_null($v));
            }
        }
    }

    protected function appendUtls(&$tlsConfig, $protocol_settings)
    {
        if ($utls = data_get($protocol_settings, 'utls')) {
            if (data_get($utls, 'enabled')) {
                $tlsConfig['utls'] = [
                    'enabled' => true,
                    'fingerprint' => Helper::getTlsFingerprint($utls)
                ];
            }
        }
    }

    protected function appendEch(&$tlsConfig, $ech): void
    {
        if ($normalized = Helper::normalizeEchSettings($ech)) {
            // Client outbound only needs the public ECH config, not the server's private key
            $tlsConfig['ech'] = array_filter([
                'enabled' => true,
                'config' => data_get($normalized, 'config') ? [data_get($normalized, 'config')] : null,
                'query_server_name' => data_get($normalized, 'query_server_name'),
            ], fn($value) => $value !== null);
        }
    }
}
