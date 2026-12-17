<?php

namespace App\Http\Controllers\V1\Client;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\Setting;
use App\Protocols\General;
use App\Services\Plugin\HookManager;
use App\Services\ServerService;
use App\Services\UserService;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;


class ClientController extends Controller
{
    /**
     * Protocol prefix mapping for server names
     */
    private const PROTOCOL_PREFIXES = [
        'hysteria' => [
            1 => '[Hy]',
            2 => '[Hy2]'
        ],
        'vless' => '[vless]',
        'shadowsocks' => '[ss]',
        'vmess' => '[vmess]',
        'trojan' => '[trojan]',
        'tuic' => '[tuic]',
        'socks' => '[socks]',
        'anytls' => '[anytls]'
    ];


	public function subscribe(Request $request)
	{

		// ==============================
		// 📌 Hook（防止影响主流程）
		// ==============================
		HookManager::call('client.subscribe.before');


		// ==============================
		// 📌 参数校验
		// ==============================
		$request->validate([
			'types' => ['nullable', 'string'],
			'filter' => ['nullable', 'string'],
			'flag' => ['nullable', 'string'],
		]);
		
		// ==============================
		// 📌 获取用户与 IP
		// ==============================
		$user = $request->user();

		// 是否套了CloudFlare
		$ip = $request->header('CF-Connecting-IP');

		// 没套就继续深挖是否有反代/nginx等
		if (!$ip) {
			$forwarded = $request->header('X-Forwarded-For');
			
			if ($forwarded) {
					$ip = trim(explode(',', $forwarded)[0]);
			}
		}
			
		// 什么都没有兜底
		$ip = $ip ?: $request->ip();
		
		// ==============================
		// 📌 IP 仅在变化时更新
		// ==============================
		if ($user->last_login_ip !== $ip) {
			$user->last_login_ip = $ip;
			$user->save();
		}

		// ==============================
		// 📌 用户可用性检查
		// ==============================
		$userService = new UserService();

		// Legacy unlimited plans may store zero as the expiry timestamp.
		$unlimitedWithQuota = !$user->banned && $user->plan_id
			&& $user->expired_at !== null && (int) $user->expired_at === 0
			&& (int) $user->transfer_enable > (int) $user->u + (int) $user->d;
		if (!$userService->isAvailable($user) && !$unlimitedWithQuota) {
			$reason = $this->subscriptionNoticeReason($user);
			if ($reason !== null) {
				return $this->subscriptionNotice($request, $user, $reason);
			}
			HookManager::call('client.subscribe.unavailable');
			return response('', 403, ['Content-Type' => 'text/plain']);
		}

		// The legacy availability check does not check the remaining quota.
		if (($reason = $this->subscriptionNoticeReason($user)) !== null) {
			return $this->subscriptionNotice($request, $user, $reason);
		}

		// 当天订阅拉取次数：仅记录可用用户的有效订阅请求。
		// add 与 increment 可避免并发请求覆盖计数。
		$pullKey = 'subscribe_pull_count_' . now()->format('Ymd') . '_' . $user->id;
		Cache::add($pullKey, 0, now()->endOfDay());
		Cache::increment($pullKey);

		// ==============================
		// 📌 正常返回订阅
		// ==============================
		return $this->doSubscribe($request, $user);
	}

    private function subscriptionNoticeReason($user): ?string
    {
        if ($user->banned) {
            return null;
        }
        if (!$user->plan_id) {
            return '未购买套餐';
        }
        $expiry = (int) $user->expired_at;
        if ($expiry !== 0 && $expiry <= time()) {
            return '套餐已到期';
        }
        if ((int) $user->transfer_enable <= (int) $user->u + (int) $user->d) {
            return $expiry === 0 ? '不限时流量已用完' : '周期内流量已用完';
        }
        return null;
    }

    private function subscriptionNotice(Request $request, $user, string $reason)
    {
        $hasPlan = (bool) $user->plan_id;
        $total = $hasPlan ? max(0, (int) $user->transfer_enable) : 0;
        $remaining = $hasPlan ? max(0, $total - (int) $user->u - (int) $user->d) : 0;
        $expiry = $hasPlan ? (int) $user->expired_at : 0;
        $handling = match ($reason) {
            '套餐已到期' => '请在官网续费',
            '周期内流量已用完' => '请在官网购买重置',
            '不限时流量已用完' => '请在官网重新购买',
            default => '请在官网购买套餐',
        };
        $appUrl = Setting::where('name', 'app_url')->value('value');
        $lines = [
            '剩余流量：' . Helper::trafficConvert($remaining),
            '套餐到期：' . ($expiry ? date('Y-m-d', $expiry) : __('长期有效')),
            ...($appUrl ? ["官网 {$appUrl}"] : []),
            $user->email, $reason, $handling,
        ];
        $clientInfo = $this->getClientInfo($request);
        $isShadowsocks = $clientInfo['name'] === 'shadowsocks';
        $template = [
            'type' => $isShadowsocks ? Server::TYPE_SHADOWSOCKS : Server::TYPE_VMESS,
            'id' => 0, 'host' => '127.0.0.1', 'port' => 1,
            'password' => '00000000-0000-0000-0000-000000000000',
            'protocol_settings' => $isShadowsocks ? ['cipher' => 'aes-128-gcm']
                : ['network' => 'tcp', 'tls' => false, 'tls_settings' => []],
        ];
        $servers = array_map(fn ($line) => array_merge($template, ['name' => $line]), $lines);
        $protocol = app('protocols.manager')->matchProtocolClassName($clientInfo['flag']) ?? General::class;
        return app()->make($protocol, [
            'user' => $user, 'servers' => $servers,
            'clientName' => $clientInfo['name'] ?? null,
            'clientVersion' => $clientInfo['version'] ?? null,
        ])->handle();
    }

    public function doSubscribe(Request $request, $user, $servers = null)
    {
        if ($servers === null) {
            $servers = ServerService::getAvailableServers($user);
            $servers = HookManager::filter('client.subscribe.servers', $servers, $user, $request);
        }

        $clientInfo = $this->getClientInfo($request);

        $requestedTypes = $this->parseRequestedTypes($request->input('types'));
        $filterKeywords = $this->parseFilterKeywords($request->input('filter'));

        $protocolClassName = app('protocols.manager')->matchProtocolClassName($clientInfo['flag'])
            ?? General::class;

        $serversFiltered = $this->filterServers(
            servers: $servers,
            allowedTypes: $requestedTypes,
            filterKeywords: $filterKeywords
        );

        $this->setSubscribeInfoToServers($serversFiltered, $user, count($servers) - count($serversFiltered));
        $serversFiltered = $this->addPrefixToServerName($serversFiltered);

        // Instantiate the protocol class with filtered servers and client info
        $protocolInstance = app()->make($protocolClassName, [
            'user' => $user,
            'servers' => $serversFiltered,
            'clientName' => $clientInfo['name'] ?? null,
            'clientVersion' => $clientInfo['version'] ?? null
        ]);
		
        return $protocolInstance->handle();
    }

    /**
     * Parses the input string for requested server types.
     */
    private function parseRequestedTypes(?string $typeInputString): array
    {
        if (blank($typeInputString) || $typeInputString === 'all') {
            return Server::VALID_TYPES;
        }

        $requested = collect(preg_split('/[|,｜]+/', $typeInputString))
            ->map(fn($type) => trim($type))
            ->filter() // Remove empty strings that might result from multiple delimiters
            ->all();

        return array_values(array_intersect($requested, Server::VALID_TYPES));
    }

    /**
     * Parses the input string for filter keywords.
     */
    private function parseFilterKeywords(?string $filterInputString): ?array
    {
        if (blank($filterInputString) || mb_strlen($filterInputString) > 20) {
            return null;
        }

        return collect(preg_split('/[|,｜]+/', $filterInputString))
            ->map(fn($keyword) => trim($keyword))
            ->filter() // Remove empty strings
            ->all();
    }

    /**
     * Filters servers based on allowed types and keywords.
     */
    private function filterServers(array $servers, array $allowedTypes, ?array $filterKeywords): array
    {
        return collect($servers)->filter(function ($server) use ($allowedTypes, $filterKeywords) {
            // Condition 1: Server type must be in the list of allowed types
            if ($allowedTypes && !in_array($server['type'], $allowedTypes)) {
                return false; // Filter out (don't keep)
            }

            // Condition 2: If filterKeywords are provided, at least one keyword must match
            if (!empty($filterKeywords)) { // Check if $filterKeywords is not empty
                $keywordMatch = collect($filterKeywords)->contains(function ($keyword) use ($server) {
                    return stripos($server['name'], $keyword) !== false
                        || in_array($keyword, $server['tags'] ?? []);
                });
                if (!$keywordMatch) {
                    return false; // Filter out if no keywords match
                }
            }
            // Keep the server if its type is allowed AND (no filter keywords OR at least one keyword matched)
            return true;
        })->values()->all();
    }

    private function getClientInfo(Request $request): array
    {
        $flag = strtolower($request->input('flag') ?? $request->header('User-Agent', ''));

        $clientName = null;
        $clientVersion = null;

        if (preg_match('/([a-zA-Z0-9\-_]+)[\/\s]+(v?[0-9]+(?:\.[0-9]+){0,2})/', $flag, $matches)) {
            $potentialName = strtolower($matches[1]);
            $clientVersion = preg_replace('/^v/', '', $matches[2]);

            if (in_array($potentialName, app('protocols.flags'))) {
                $clientName = $potentialName;
            }
        }

        if (!$clientName) {
            $flags = collect(app('protocols.flags'))->sortByDesc(fn($f) => strlen($f))->values()->all();
            foreach ($flags as $name) {
                if (stripos($flag, $name) !== false) {
                    $clientName = $name;
                    if (!$clientVersion) {
                        $pattern = '/' . preg_quote($name, '/') . '[\/\s]+(v?[0-9]+(?:\.[0-9]+){0,2})/i';
                        if (preg_match($pattern, $flag, $vMatches)) {
                            $clientVersion = preg_replace('/^v/', '', $vMatches[1]);
                        }
                    }
                    break;
                }
            }
        }

        if (!$clientVersion) {
            if (preg_match('/\/v?(\d+(?:\.\d+){0,2})/', $flag, $matches)) {
                $clientVersion = $matches[1];
            }
        }

        return [
            'flag' => $flag,
            'name' => $clientName,
            'version' => $clientVersion
        ];
    }

    private function setSubscribeInfoToServers(&$servers, $user, $rejectServerCount = 0)
    {
        if (!isset($servers[0]))
            return;
        if ($rejectServerCount > 0) {
            array_unshift($servers, array_merge($servers[0], [
                'name' => "过滤掉{$rejectServerCount}条线路",
            ]));
        }
        if (!(int) admin_setting('show_info_to_server_enable', 0))
            return;
		
		// 直接在数据库层提取原始字段值，不走 Eloquent 模型属性转换
        $appUrl = Setting::where('name', 'app_url')->value('value');
		
		$email = $user['email'];
        $useTraffic = $user['u'] + $user['d'];
        $totalTraffic = $user['transfer_enable'];
        $remainingTraffic = Helper::trafficConvert($totalTraffic - $useTraffic);
        $expiredDate = $user['expired_at'] ? date('Y-m-d', $user['expired_at']) : __('长期有效');
        $userService = new UserService();
        $resetDay = $userService->getResetDay($user);
		 
        array_unshift($servers, array_merge($servers[0], [
            'name' => "使用方法看官网使用文档",
        ]));		
        array_unshift($servers, array_merge($servers[0], [
            'name' => "软件下载看官网使用文档",
        ]));
		array_unshift($servers, array_merge($servers[0], [
            'name' => "有问题重新导入或看官网",
        ]));
        array_unshift($servers, array_merge($servers[0], [
            'name' => "{$email}",
        ]));
		array_unshift($servers, array_merge($servers[0], [
            'name' => "官网 {$appUrl}",
        ]));
		
		
		
        array_unshift($servers, array_merge($servers[0], [
            'name' => "套餐到期：{$expiredDate}",
        ]));
        if ($resetDay) {
            array_unshift($servers, array_merge($servers[0], [
                'name' => "距离下次重置剩余：{$resetDay} 天",
            ]));
        }
        array_unshift($servers, array_merge($servers[0], [
            'name' => "剩余流量：{$remainingTraffic}",
        ]));
    }

    private function addPrefixToServerName(array $servers): array
    {
        if (!admin_setting('show_protocol_to_server_enable', false)) {
            return $servers;
        }
        return collect($servers)
            ->map(function (array $server): array {
                $server['name'] = $this->getPrefixedServerName($server);
                return $server;
            })
            ->all();
    }

    private function getPrefixedServerName(array $server): string
    {
        $type = $server['type'] ?? '';
        if (!isset(self::PROTOCOL_PREFIXES[$type])) {
            return $server['name'] ?? '';
        }
        $prefix = is_array(self::PROTOCOL_PREFIXES[$type])
            ? self::PROTOCOL_PREFIXES[$type][$server['protocol_settings']['version'] ?? 1] ?? ''
            : self::PROTOCOL_PREFIXES[$type];
        return $prefix . ($server['name'] ?? '');
    }
}
