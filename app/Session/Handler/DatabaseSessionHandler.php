<?php

declare(strict_types=1);
/*
 * Copyright (C) www.wellcms.com
*/

namespace App\Session\Handler;

use App\Session\Service\SessionManager;
use Framework\Database\Interfaces\DatabaseInterface;
use Framework\Database\Driver\PdoDriver;

class DatabaseSessionHandler implements \Framework\Session\SessionHandlerInterface
{
    use \Framework\Core\Traits\StatefulTrait;

    /** @var \App\Services\Auth\SessionService */
    private $sessionService;
    /** @var \App\Services\Auth\SessionDataService */
    private $sessionDataService = null;
    /** @var \Framework\Core\Container */
    private $container;
    /** @var \Framework\Cache\Interfaces\CacheInterface */
    private $cache = null;
    /** @var array */
    private $cacheConfig;
    /** @var bool */
    private $writeCacheOn;
    /** @var int */
    private $delayUpdate;
    /** @var int */
    private $timeWindow;
    /** @var int */
    private $maxLifetime;

    public function __construct(\App\Services\Auth\SessionService $sessionService, \Framework\Core\Container $container, \Framework\Cache\Interfaces\CacheInterface $cache, array $cacheConfig, array $sessionConfig)
    {
        $this->sessionService = $sessionService;
        $this->container = $container;
        if (defined('SWOOLE_MODE') && \SWOOLE_MODE) $this->getSessionDataService();
        $this->cache = $cache;
        $this->cacheConfig = $cacheConfig;
        $this->writeCacheOn = (bool)($sessionConfig['session_write_cache_on'] ?? false);
        $this->delayUpdate = (int)($sessionConfig['delay_update'] ?? 30);
        $this->timeWindow = (int)($sessionConfig['time_window'] ?? 60);
        $this->maxLifetime = (int)($sessionConfig['online_hold_time'] ?? 1800);
    }

    private function getSessionDataService(): \App\Services\Auth\SessionDataService
    {
        if ($this->sessionDataService !== null) {
            return $this->sessionDataService;
        }
        $resolved = $this->container->get(\App\Services\Auth\SessionDataService::class);
        return $this->sessionDataService = $this->sessionDataService ?? $resolved;
    }

    /**
     * @param string $save_path
     * @param string $session_name
     * @return bool
     */
    public function open($save_path, $session_name): bool{
        return true;
    }

    /**
     * 快照捕获：在 Session 启动时主动存入当前 Request 信息
     * 避免 Shutdown 阶段 RequestStack 弹出后无法获取数据
     */
    public function captureContext(\Framework\Http\Interfaces\ServerRequestInterface $request): void
    {
        $serverParams = $request->getServerParams();
        $ip = \Framework\Utils\IpHelper::ip($serverParams);
        $this->setState('capturedIp', $ip);
        $this->setState('capturedUa', $serverParams['HTTP_USER_AGENT'] ?? '');

        // 优先使用 REQUEST_URI，回退到 PSR-7 getUri()
        $url = $serverParams['REQUEST_URI'] ?? '';
        if (empty($url)) {
            $uri = $request->getUri();
            $url = $uri->getPath() . ($uri->getQuery() ? '?' . $uri->getQuery() : '');
        }

        if ($url) {
            $url = \Framework\Utils\SecurityHelper::urldecode($url);
            // 过滤噪音 URL (Filter out noise URLs: images, scripts, devtools probes)
            $noiseExtensions = ['json', 'map', 'ico', 'png', 'jpg', 'jpeg', 'css', 'js', 'gif', 'svg'];
            $path = parse_url($url, PHP_URL_PATH) ?? '';
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

            if (in_array($ext, $noiseExtensions, true) || strpos($path, '/.well-known/') === 0) {
                // 如果是噪音，不更新上下文 URL，保持上一次有效记录
                return;
            }
        }

        // 保证哪怕是一级目录也能捕获
        $this->setState('capturedUrl', $url ?: '/');
    }

    public function close(): bool{
        return true;
    }

    public function read($session_id): string
    {
        if (empty($session_id)) $session_id = session_id();

        $data = null;
        if (!empty($this->cacheConfig['stores']) && $this->cache) {
            $data = $this->cache->cacheWithLock(
                'SessionHandler:' . $session_id,
                'lock:Session:' . $session_id,
                function () use ($session_id) {
                    $result = $this->sessionService->read($session_id);
                    if (!empty($result) && 1 === (int)$result['bigdata']) {
                        $sessionData = $this->getSessionDataService()->read($session_id);
                        return array_merge($result, $sessionData);
                    }
                    return $result;
                },
                5,
                $this->maxLifetime
            );
        }

        if (empty($data)) {
            $data = $this->sessionService->read($session_id);
            if (!empty($data) && 1 === (int)$data['bigdata']) {
                $data = $this->getSessionDataService()->read($session_id);
            }
        }

        // 上传链路保护：保留本请求实际读到的快照（包括缓存命中），仅用于同一 SID 的回执差量。
        $raw = (string)($data['data'] ?? '');
        $this->setState('readSid', $session_id);
        $this->setState('readData', $raw);
        return $raw;
    }

    public function write($session_id, $session_data): bool
    {
        $lastWrittenSid = $this->getState('lastWrittenSid');
        if ($this->getState('alreadyWritten') && $lastWrittenSid === $session_id) return true;

        $initial = $this->getState('readSid') === $session_id ? $this->getState('readData') : null;
        // 首次回执也必须走同一把锁和事务，避免只写入溢出表就返回成功。
        $first = $initial === null || $initial === '';
        $atomicCreate = $first && (strlen($session_data) > 255 || strpos($session_data, '"tmp_files') !== false)
            && $this->container->has(DatabaseInterface::class);
        if (($first && !$atomicCreate) || ($initial === $session_data && strlen($initial) <= 255 && !$this->writeCacheOn)) {
            $ok = $this->persist($session_id, $session_data, null, $initial === $session_data);
        } else {
            $ok = $this->saveSnapshot($session_id, $initial, $session_data);
        }
        if ($ok) {
            $this->setState('alreadyWritten', true);
            $this->setState('lastWrittenSid', $session_id);
        }
        return $ok;
    }

    /** 与读缓存回填共用短锁，只覆盖重读、合并和写回，不跨越上传或业务事务。 */
    private function saveSnapshot(string $sid, ?string $initial, string $local): bool
    {
        $key = 'lock:Session:' . $sid;
        $deadline = microtime(true) + 1;
        while (!($token = $this->cache->lock($key, 5))) {
            if (microtime(true) >= $deadline) throw new \RuntimeException('Session save lock timeout');
            usleep(10000);
        }

        try {
            $db = $this->container->has(DatabaseInterface::class) ? $this->container->get(DatabaseInterface::class) : null;
            $save = function () use ($sid, $initial, $local, $db): bool {
                // SessionService::read 有请求内快照，锁内必须从持久层取得当前主表和溢出表。
                $row = $this->container->get(\App\Models\SessionModel::class)->read(['id' => hex2bin($sid)]);
                if (!$row) {
                    if ($initial !== null && $initial !== '') return false;
                    return $this->persist($sid, $local, [], false, $db);
                }
                $this->sessionService->format($row);
                $latest = (int)$row['bigdata'] === 1 ? $this->getSessionDataService()->read($sid)['data'] ?? null : $row['data'];
                if ($latest === null) return false;
                // 未调用 read 的内部写入以锁内记录为基线。已读空记录不能覆盖并发创建的 SID。
                if ($initial === '' && $latest !== '') return $latest === $local;
                $initial = $initial ?? $latest;
                $merged = $latest === $initial ? $local : $this->mergeReceipts($initial, $local, $latest);
                if ($merged === null) return false;
                $ok = $this->persist($sid, $merged, $row, false, $db);
                if (!$ok && $db instanceof PdoDriver) {
                    throw new \Framework\Exception\Infra\DatabaseException('Session receipt write failed');
                }
                return $ok;
            };
            // 上传保护：有池和无池 PDO 都固定事务主连接，主表与溢出表必须一同提交。
            if (!$db instanceof PdoDriver) return $save();
            $shard = $db->resolveShard('session', ['id' => hex2bin($sid)]);
            return $db->inTransaction($shard) ? $save() : $db->transaction($save, 1, $shard);
        } finally {
            $this->cache->unlock($key, (string)$token);
        }
    }

    /** 仅合并上传回执。未改动的条目以数据库为准，旧消费不能删除同哈希的新回执。 */
    private function mergeReceipts(string $initial, string $local, string $latest): ?string
    {
        if (strpos($initial, '"tmp_files') === false && strpos($local, '"tmp_files') === false && strpos($latest, '"tmp_files') === false) {
            return $local;
        }
        $before = SessionManager::unserialize($initial);
        $current = SessionManager::unserialize($local);
        $saved = SessionManager::unserialize($latest);
        if (($before['user_id'] ?? null) !== ($saved['user_id'] ?? null)) return null;
        if (($before['user_id'] ?? null) !== ($current['user_id'] ?? null)) return $local;

        foreach ($before + $current + $saved as $key => $_) {
            if ($key !== 'tmp_files' && !preg_match('/^tmp_files:[a-f0-9]{32}$/D', (string)$key)) continue;
            $old = $before[$key] ?? [];
            $new = $current[$key] ?? [];
            $files = $saved[$key] ?? [];
            if (!is_array($old) || !is_array($new) || !is_array($files)) return null;
            if ($new === $old && isset($current[$key]) === isset($before[$key])) {
                if (isset($saved[$key])) $current[$key] = $files;
                else unset($current[$key]);
                continue;
            }
            foreach ($old as $hash => $file) {
                if (!isset($new[$hash]) && ($files[$hash] ?? null) === $file) unset($files[$hash]);
            }
            foreach ($new as $hash => $file) {
                if (($old[$hash] ?? null) !== $file) $files[$hash] = $file;
            }
            if ($files || ($key === 'tmp_files' && isset($current[$key]))) {
                $current[$key] = $files;
            } else {
                unset($current[$key]);
            }
        }
        return SessionManager::serialize($current);
    }

    private function persist(string $session_id, string $session_data, ?array $storedSession, bool $unchangedSmall = false, ?DatabaseInterface $db = null): bool
    {
        $capturedIp = $this->getState('capturedIp');
        $capturedUa = $this->getState('capturedUa');
        $capturedUrl = $this->getState('capturedUrl');

        $userId = $this->getState('userId', 0);
        // 如果状态中没有 userId，尝试从序列化数据中提取（适用于登录后的第一次写入）
        if (!$userId) {
            // 兼容 JSON 新格式与 PHP serialize 旧格式
            $decoded = json_decode($session_data, true);
            if (is_array($decoded) && isset($decoded['user_id'])) {
                $userId = (int)$decoded['user_id'];
            } else {
                // 降级兼容旧数据（PHP serialize 格式）
                if (preg_match('/"user_id";i:(\d+);/', $session_data, $m)) {
                    $userId = (int)$m[1];
                } elseif (preg_match('/"user_id";s:\d+:"(\d+)";/', $session_data, $m)) {
                    $userId = (int)$m[1];
                }
            }
        }

        $now = time();
        $len = strlen($session_data);

        $refreshDataCache = false;
        $locked = $storedSession !== null;
        if ($locked) {
            $result = $storedSession;
        } elseif ($this->writeCacheOn && !empty($this->cacheConfig['stores']) && $this->cache) {
            $result = $this->cache->cacheWithLock(
                'SessionHandler:' . $session_id,
                'lock:Session:' . $session_id,
                function () use ($session_id, &$storedSession) {
                    $storedSession = $this->sessionService->read($session_id);
                    if (!empty($storedSession) && 1 === (int)$storedSession['bigdata']) {
                        $storedSessionData = $this->getSessionDataService()->read($session_id);
                        return array_merge($storedSession, $storedSessionData);
                    }
                    return $storedSession;
                },
                5,
                $this->maxLifetime
            );
            // 缓存命中时，未捕获的 URL/UA 仍使用数据库当前元数据。
            $storedSession = $storedSession ?? $this->sessionService->read($session_id);
        } else {
            $storedSession = $this->sessionService->read($session_id);
            $result = $storedSession;
            $expiry = $now - $this->maxLifetime;
            if (!empty($result) && $result['updated_at'] <= $expiry && 1 === (int)$result['bigdata']) {
                $storedSessionData = $this->getSessionDataService()->read($session_id);
                $result = array_merge($result, $storedSessionData);
            }
        }

        $sessionData = [
            'id' => (string)$session_id,
            'user_id' => (int)$userId,
            'request_count' => 1,
            'url' => (string)($capturedUrl ?? ($storedSession['url'] ?? '')), // SSOT: 仅在有新捕获时更新，否则保留现有的
            'ip' => $capturedIp ?? \Framework\Utils\IpHelper::ip() ?? '0.0.0.0',
            'ip_count' => 0,
            'useragent' => (string)($capturedUa ?? ($storedSession['useragent'] ?? '')),
            'data' => (string)$session_data,
            'bigdata' => 0,
            'created_at' => $now,
            'start_date' => $now,
            'updated_at' => $now,
        ];

        if (mb_strlen($sessionData['url'], 'UTF-8') > 64) {
            $sessionData['url'] = mb_substr($sessionData['url'], 0, 64, 'UTF-8');
        }

        if (empty($result)) {
            if ($len > 255) {
                if (!$this->getSessionDataService()->insert(['id' => $session_id, 'updated_at' => $now, 'data' => $session_data])) {
                    throw new \Framework\Exception\Infra\DatabaseException('Session overflow insert failed');
                }
                $sessionData['bigdata'] = 1;
                $sessionData['data'] = '';
            }
            if (!$this->sessionService->insert($sessionData, $locked)) {
                throw new \Framework\Exception\Infra\DatabaseException('Session insert failed');
            }
            return true;
        }

        unset($sessionData['created_at']);

        // 请求间隔时间，在规定时间内小于限制请求次数，中间件自动加入和黑名单并缓存
        $timeElapsed = $now - $result['start_date'];
        if ($timeElapsed > $this->timeWindow) {
            $sessionData['request_count'] = 1;
            $sessionData['ip_count'] = 0;
            $sessionData['start_date'] = $now;
        } else {
            unset($sessionData['start_date']);
            $sessionData['request_count'] = $result['request_count'] + 1;
            $sessionData['ip_count'] = $result['ip_count'];
        }

        list($ip) = \Framework\Utils\IpHelper::normalizeIp($sessionData['ip']);
        $sessionData['ip'] = $ip;
        if ($ip !== $result['ip']) {
            ++$sessionData['ip_count'];
        }

        // 延迟更新逻辑，小于30秒非重要数据不进行更新()
        $delayOn = $this->delayUpdate > 0 && ($now - ($storedSession['updated_at'] ?? 0) < $this->delayUpdate);

        // 启用延迟更新后，同个URL请求，过滤不重要的数据。
        if ($delayOn && $sessionData['url'] === ($storedSession['url'] ?? '')) unset($sessionData['url'], $sessionData['updated_at'], $sessionData['start_date'], $sessionData['useragent'], $sessionData['request_count']);

        if ($len <= 255) {
            // 未改动的小会话仅更新元数据，防止较早启动的普通请求清掉首个并发上传。
            if ($unchangedSmall) unset($sessionData['data'], $sessionData['bigdata']);
            $diff = array_diff_assoc($sessionData, $storedSession);

            if (!empty($diff)) {
                try {
                    $affected = $this->sessionService->update($session_id, $diff);
                } catch (\Throwable $e) {
                    if ($locked) throw $e;
                    $affected = 0;
                }

                // 若update未命中，自动insert
                if ($affected === 0 && ($locked || $unchangedSmall)) return false;
                if ($affected === 0) {
                    try {
                        $this->sessionService->insert($sessionData);
                    } catch (\Throwable $e) {
                        // ignore二次插入异常
                    }
                }
            }

            if (!$unchangedSmall && $result && 1 === (int)$result['bigdata']) $this->getSessionDataService()->delete($session_id);
        } else {
            $sessionData['bigdata'] = 1;
            $sessionData['data'] = '';
            $diff = array_diff_assoc($sessionData, $storedSession);

            // $session_data
            // 先写数据表，再写主表，防止 bigdata=1 时数据未就绪
            if (0 === (int)$result['bigdata']) {
                try {
                    if (!$this->getSessionDataService()->insert(['id' => $session_id, 'updated_at' => $now, 'data' => $session_data])) return false;
                } catch (\Throwable $e) {
                    // 可能是并发冲突或残留记录，尝试更新
                    if (!$this->getSessionDataService()->update($session_id, ['updated_at' => $now, 'data' => $session_data])) return false;
                }
            } else {
                try {
                    $largeDataWritten = $this->getSessionDataService()->update($session_id, ['updated_at' => $now, 'data' => $session_data]);
                } catch (\Throwable $e) {
                    // 极端情况下主键丢失，尝试找回
                    $largeDataWritten = $this->getSessionDataService()->insert(['id' => $session_id, 'updated_at' => $now, 'data' => $session_data]);
                }
                // 上传链路保护：仅大表成功写入且主表无差异时补齐完整会话缓存，保留新增、删除和消费结果。
                if (!$largeDataWritten) return false;
                $refreshDataCache = empty($diff);
            }

            // 后写主表
            if (!empty($diff)) {
                try {
                    $updated = $this->sessionService->update($session_id, $diff);
                    if ($locked && !$updated) return false;
                } catch (\Throwable $e) {
                    if ($locked) throw $e;
                    // 失败则说明记录可能被清理，尝试重新插入
                    try {
                        $this->sessionService->insert($sessionData);
                    } catch (\Throwable $e2) {
                    }
                }
            }

            $sessionData['data'] = $session_data;
        }

        if (($this->writeCacheOn || $refreshDataCache) && !empty($this->cacheConfig['stores']) && $this->cache) {
            $sessionData['updated_at'] = $now;
            // 上传链路保护：事务回滚时不得发布尚未提交的新增或消费结果。
            $publish = function () use ($session_id, $result, $sessionData): void {
                $this->cache->set('SessionHandler:' . $session_id, array_merge($result, $sessionData), $this->maxLifetime);
            };
            if ($db instanceof PdoDriver) $db->afterCommit($publish);
            else $publish();
        }

        return true;
    }

    public function destroy($session_id): bool{
        $this->sessionService->delete($session_id);
        $this->getSessionDataService()->delete($session_id);
        return true;
    }

    public function gc($maxlifetime): int
    {
        $expiry = time() - $maxlifetime;
        $batch = 5000;
        $count = 0;
        $cursor = '';

        do {
            $condition = ['updated_at' => ['<' => $expiry]];
            if ($cursor !== '') $condition['id'] = ['>' => $cursor];
            $rows = $this->sessionService->find($condition, ['id' => 1], 1, $batch, 'id', ['id']);
            if (empty($rows)) break;

            $toDel = [];
            foreach ($rows as $row) {
                $toDel[] = $row['id'];
            }
            $this->sessionService->delete($toDel);
            $this->getSessionDataService()->delete($toDel);
            $count += count($toDel);
            // 主从读取也按已处理 ID 前进，不依赖删除立即反映到从库。
            $cursor = end($toDel);
        } while (count($rows) === $batch);

        return $count;
    }

    public function sessionCache(string $sessionId)
    {
        // 从 DB 读取
        $session = $this->sessionService->readByCache($sessionId);
        if ($session) {
            if (1 === (int)$session['bigdata']) {
                $sessionData = $this->getSessionDataService()->read($sessionId);
                $this->setState('sessionData', array_merge($session, $sessionData));
                return $sessionData['data'] ?? '';
            }

            $this->setState('sessionData', $session);
            return $session['data'] ?? '';
        }
    }
}
