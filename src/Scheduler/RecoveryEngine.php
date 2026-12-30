<?php

declare(strict_types=1);
/*
 * Copyright (C) www.wellcms.com
*/

namespace Framework\Scheduler;

use Framework\Scheduler\Interfaces\TaskStorageInterface;
use Framework\Scheduler\Interfaces\ZombieDetectorInterface;

/**
 * 恢复引擎
 * 从 MySQL 读取 pending 任务并重建 Redis 队列。
 * S-3 修复: 将 recoverAll() 的原始行消费逻辑集中在此。
 * #1 修复: 恢复任务直接写 Redis，不走 PersistenceQueue 避免 MySQL duplicate INSERT。
 * v3.2 重构: DatabaseQueue → TaskStorageInterface；新增 ZombieDetectorInterface。
 * PHP 7.2 兼容。
 */
class RecoveryEngine
{
    private const TERMINAL_TTL = 259200;
    private const TERMINAL_PAYLOAD_LIMIT = 2000;
    private const TERMINAL_INDEXES = [
        'scheduler:stats:success',
        'scheduler:dlq:max_retry',
        'scheduler:dlq:other',
    ];
    private const PAYLOAD_CURSOR_KEY = 'scheduler:maintenance:payload_scan_cursor';
    private const EXECUTION_CURSOR_KEY = 'scheduler:maintenance:execution_scan_cursor';
    private const ROLLUP_CURSOR_KEYS = [
        'scheduler:stats:success:count' => 'scheduler:maintenance:success_count_scan_cursor',
        'scheduler:stats:success:duration' => 'scheduler:maintenance:success_duration_scan_cursor',
        'scheduler:stats:success:duration_count' => 'scheduler:maintenance:success_duration_count_scan_cursor',
    ];

    private const LUA_DELETE_FIELD = <<<'LUA'
if redis.call('HGET', KEYS[1], ARGV[1]) ~= ARGV[2] then return 0 end
return redis.call('HDEL', KEYS[1], ARGV[1])
LUA;

    private const LUA_SCAN = <<<'LUA'
return redis.call('HSCAN', KEYS[1], ARGV[1], 'COUNT', ARGV[2])
LUA;

    private const LUA_EXPIRED_INDEX = <<<'LUA'
return redis.call('ZRANGEBYSCORE', KEYS[1], '-inf', ARGV[1], 'WITHSCORES', 'LIMIT', 0, ARGV[2])
LUA;

    private const LUA_PRUNE_INDEX = <<<'LUA'
local current = redis.call('ZSCORE', KEYS[1], ARGV[1])
if current == false or tonumber(current) ~= tonumber(ARGV[2]) then return 0 end
return redis.call('ZREM', KEYS[1], ARGV[1])
LUA;

    private const LUA_DELETE_EXECUTION = <<<'LUA'
if redis.call('ZSCORE', KEYS[2], ARGV[1]) ~= false then return 0 end
if redis.call('HGET', KEYS[1], ARGV[1]) ~= ARGV[2] then return 0 end
return redis.call('HDEL', KEYS[1], ARGV[1])
LUA;

    private const LUA_DELETE_PAYLOAD = <<<'LUA'
if redis.call('HGET', KEYS[1], ARGV[1]) ~= ARGV[2] then return 0 end
if redis.call('ZSCORE', KEYS[2], ARGV[1]) ~= false then return 0 end
if redis.call('ZSCORE', KEYS[3], ARGV[1]) ~= false then return 0 end
local indexed = false
local limit = tonumber(ARGV[5])
for i = 4, 6 do
    local rank = redis.call('ZREVRANK', KEYS[i], ARGV[1])
    if rank then
        indexed = true
        if rank < limit then return 0 end
    end
end
if not indexed and tonumber(ARGV[3]) >= tonumber(ARGV[4]) then return 0 end
local removed = redis.call('HDEL', KEYS[1], ARGV[1])
if removed == 1 and redis.call('ZSCORE', KEYS[4], ARGV[1]) == false then
    redis.call('HDEL', KEYS[7], ARGV[1])
end
return removed
LUA;

    /** @var TaskStorageInterface v3.2: DatabaseQueue → TaskStorageInterface */
    private $storage;

    /** @var \Framework\Cache\Drivers\RedisCache #1: 直接操作 Redis，绕过装饰器链 */
    private $redis;

    /** @var ZombieDetectorInterface|null v3.2 新增 */
    private $zombieDetector;

    /** @var \Framework\Scheduler\Logger v3.2 新增 */
    private $logger;

    /** @var EventBus|null */
    private $eventBus;

    /** @var RedisTaskQueue */
    private $queue;

    /** @var int */
    private $maintenanceWindowStartedAt = 0;

    /** @var int */
    private $lastMaintenanceLogAt = 0;

    /** @var int */
    private $lastMaintenanceErrorAt = 0;

    /** @var string */
    private $lastMaintenanceErrorMessage = '';

    /** @var array */
    private $maintenanceTotals = [];

    /** @var SuccessStatsRecorder */
    private $successStats;

    /**
     * @param TaskStorageInterface                $storage        v3.2 修改
     * @param \Framework\Cache\Drivers\RedisCache $redis
     * @param ZombieDetectorInterface|null        $zombieDetector v3.2 新增
     * @param \Framework\Scheduler\Logger|null    $logger         v3.2 新增
     * @param EventBus|null                       $eventBus
     * @param RedisTaskQueue|null                 $queue
     */
    public function __construct(
        TaskStorageInterface $storage,
        \Framework\Cache\Drivers\RedisCache $redis,
        ?ZombieDetectorInterface $zombieDetector = null,
        ?\Framework\Scheduler\Logger $logger = null,
        ?EventBus $eventBus = null,
        ?RedisTaskQueue $queue = null
    ) {
        $this->storage       = $storage;
        $this->redis         = $redis;
        $this->zombieDetector = $zombieDetector;
        $this->logger        = $logger ?? new \Framework\Scheduler\Logger();
        $this->eventBus      = $eventBus;
        $this->queue         = $queue ?? new RedisTaskQueue($redis);
        $this->successStats  = new SuccessStatsRecorder($redis);
    }

    /**
     * 全量恢复: MySQL → Redis
     * 在 Redis 启动后检测到数据为空时调用。
     * #1 修复: 直接写 Redis HSET + ZADD，不走 queue->push()，
     *          避免 PersistenceQueue 再次 INSERT MySQL 导致 duplicate key。
     * v3.2: recoverAll() 返回 Task[] 对象数组，无需 rowToTask()。
     *
     * @param int $limit
     * @return int 恢复的任务数
     */
    public function recoverAll(int $limit = 10000): int
    {
        $tasks = $this->storage->recoverAll($limit);  // ← 返回 Task[] 对象数组
        $count = 0;

        foreach ($tasks as $task) {
            $taskId = $task->id;
            $lock = null;
            try {
                if ($task->retainsFailure()) {
                    // 与执行/人工恢复共用原 task ID 锁，锁内重读当前代，不能重发先前扫描到的旧消息。
                    $lock = $this->redis->lock('scheduler:lock:task:' . $task->id, 60);
                    if (!$lock) continue;
                    if (!method_exists($this->storage, 'readStoredTask')) throw new \LogicException('Retained task storage is unavailable');
                    $task = $this->storage->readStoredTask($task->id);
                    if ($task === null || !$task->retainsFailure() || !in_array($task->status, [Task::STATUS_PENDING, Task::STATUS_RETRYING], true)) continue;
                }
                if (!$this->claimTask($task)) {
                    continue;
                }
                $this->queue->restore($task);
                $count++;
            } catch (\Throwable $e) {
                $this->logger->log('recoverAll: failed to restore task '
                    . $taskId . ': ' . $e->getMessage(), 'ERROR');
                continue;
            } finally {
                if ($lock) $this->redis->unlock('scheduler:lock:task:' . $taskId, $lock);
            }
        }

        if ($count > 0 && $this->eventBus !== null) {
            $this->eventBus->emit('worker.started', [
                'worker_id'       => gethostname() . ':' . getmypid(),
                'host'            => gethostname(),
                'pid'             => getmypid(),
                'recovered_count' => $count,
            ]);
        }

        return $count;
    }

    private function claimTask(Task $task): bool
    {
        if ($task->dedupeKey === '') {
            return true;
        }

        $key = 'scheduler:dedupe:' . $task->dedupeKey;
        $claim = TaskDedupeClaim::encode($task->id, $task->createdAt);
        $stored = $this->redis->get($key, null);
        if ($stored === null) {
            return $this->redis->setNx($key, $claim, 2592000);
        }

        if (TaskDedupeClaim::isLegacy($stored)) {
            return $this->redis->compareSet($key, $stored, $claim, 2592000);
        }

        $decoded = TaskDedupeClaim::decode($stored);
        if ($decoded === null) {
            return false;
        }
        if ($decoded['taskId'] === $task->id) {
            return true;
        }

        if ($this->queue->hasActiveTask($decoded['taskId'], $task->dedupeKey)
            || $this->hasActiveStoredTask($decoded['taskId'], $task->dedupeKey)
        ) {
            return false;
        }

        $expected = is_string($stored)
            ? $stored
            : TaskDedupeClaim::encode($decoded['taskId'], (int)$decoded['claimedAt']);
        return $this->redis->compareSet($key, $expected, $claim, 2592000);
    }

    private function hasActiveStoredTask(string $taskId, string $dedupeKey): bool
    {
        $state = $this->storage->readTaskState($taskId);
        if ($state === null) {
            return false;
        }

        return ($state['taskId'] ?? '') === $taskId
            && (string)($state['dedupeKey'] ?? '') === $dedupeKey
            && in_array(
                (int)($state['status'] ?? -1),
                [Task::STATUS_PENDING, Task::STATUS_RETRYING, Task::STATUS_RUNNING],
                true
            );
    }

    public function pruneTerminalMetadata(int $batchSize = 500): array
    {
        $batchSize = max(1, min(500, $batchSize));
        $result = [
            'scanned' => 0,
            'deleted' => 0,
            'payloadDeleted' => 0,
            'executionDeleted' => 0,
            'expired' => 0,
            'skipped' => 0,
            'invalid' => 0,
            'cursor' => '0',
            'complete' => false,
        ];

        try {
            $deadline = microtime(true) + 0.2;
            $cutoff = time() - self::TERMINAL_TTL;
            $result['expired'] = $this->pruneExpiredIndexes($cutoff, $batchSize);
            $result['expired'] += $this->pruneSuccessRollup($cutoff, $batchSize);

            $payload = [
                'scanned' => 0, 'deleted' => 0, 'skipped' => 0, 'invalid' => 0,
                'cursor' => (string)$this->redis->get(self::PAYLOAD_CURSOR_KEY, '0'),
                'complete' => false,
            ];
            $execution = ['scanned' => 0, 'deleted' => 0, 'skipped' => 0, 'complete' => false];
            if (microtime(true) < $deadline) {
                $payload = $this->scanTerminalPayloads($cutoff, $batchSize);
            }
            $this->successStats->trim();
            if (microtime(true) < $deadline) {
                $execution = $this->scanExecutionTimes($batchSize);
            }
            foreach (['scanned', 'skipped'] as $key) {
                $result[$key] = $payload[$key] + $execution[$key];
            }
            $result['payloadDeleted'] = $payload['deleted'];
            $result['executionDeleted'] = $execution['deleted'];
            $result['deleted'] = $payload['deleted'] + $execution['deleted'];
            $result['invalid'] = $payload['invalid'];
            $result['cursor'] = $payload['cursor'];
            $result['complete'] = $payload['complete'] && $execution['complete'];

            $this->recordMaintenanceSummary($result);
        } catch (\Throwable $e) {
            $result['error'] = $e->getMessage();
            $this->logMaintenanceError($e->getMessage());
        }

        return $result;
    }

    private function recordMaintenanceSummary(array $report): void
    {
        $now = time();
        if ($this->maintenanceWindowStartedAt === 0) {
            $this->maintenanceWindowStartedAt = $now;
        }
        $this->maintenanceTotals['calls'] = ($this->maintenanceTotals['calls'] ?? 0) + 1;
        foreach (['scanned', 'deleted', 'payloadDeleted', 'executionDeleted', 'expired', 'skipped', 'invalid'] as $key) {
            $this->maintenanceTotals[$key] = ($this->maintenanceTotals[$key] ?? 0) + $report[$key];
        }

        $changed = $report['deleted'] + $report['expired'] + $report['invalid'] > 0;
        $due = $now - $this->lastMaintenanceLogAt >= 600;
        if (!$due && (!$report['complete'] || !$changed)) return;

        $hashFields = 'unknown';
        $usedMemory = 'unknown';
        try {
            $hashFields = $this->redis->hLen('scheduler:queue:hash');
            $info = $this->redis->info();
            $usedMemory = $info['used_memory_human'] ?? ($info['used_memory'] ?? 'unknown');
        } catch (\Throwable $e) {
        }

        $this->logger->log(sprintf(
            'Maintenance cleanup: complete=%s calls=%d scanned=%d expired=%d payload_deleted=%d execution_deleted=%d skipped=%d invalid=%d hash_fields=%s used_memory=%s elapsed_seconds=%d cursor=%s',
            $report['complete'] ? 'yes' : 'no',
            $this->maintenanceTotals['calls'],
            $this->maintenanceTotals['scanned'],
            $this->maintenanceTotals['expired'],
            $this->maintenanceTotals['payloadDeleted'],
            $this->maintenanceTotals['executionDeleted'],
            $this->maintenanceTotals['skipped'],
            $this->maintenanceTotals['invalid'],
            $hashFields,
            $usedMemory,
            $now - $this->maintenanceWindowStartedAt,
            $report['cursor']
        ), 'NOTICE');

        $this->maintenanceTotals = [];
        $this->maintenanceWindowStartedAt = 0;
        $this->lastMaintenanceLogAt = $now;
    }

    private function logMaintenanceError(string $message): void
    {
        $now = time();
        if ($message === $this->lastMaintenanceErrorMessage && $now - $this->lastMaintenanceErrorAt < 600) {
            return;
        }
        $this->lastMaintenanceErrorMessage = $message;
        $this->lastMaintenanceErrorAt = $now;
        $this->logger->log('Maintenance cleanup failed: ' . $message, 'WARNING');
    }

    private function pruneExpiredIndexes(int $cutoff, int $batchSize): int
    {
        $pruned = 0;
        foreach (self::TERMINAL_INDEXES as $indexKey) {
            if ($pruned >= $batchSize) break;
            $reply = $this->redis->call(self::LUA_EXPIRED_INDEX, [
                $this->redis->withPrefix($indexKey),
                $cutoff,
                $batchSize - $pruned,
            ], 1);
            if (!is_array($reply) || count($reply) % 2 !== 0) {
                throw new \RuntimeException('Invalid terminal index scan response');
            }

            for ($i = 0, $count = count($reply); $i < $count; $i += 2) {
                $id = (string)$reply[$i];
                $score = (string)$reply[$i + 1];
                $removed = (int)$this->redis->call(self::LUA_PRUNE_INDEX, [
                    $this->redis->withPrefix($indexKey),
                    $id,
                    $score,
                ], 1);
                if ($removed !== 1) continue;
                $pruned++;
                if ($indexKey === 'scheduler:stats:success') {
                    $this->deleteExecutionTime($id);
                }
            }
        }
        return $pruned;
    }

    private function pruneSuccessRollup(int $cutoff, int $batchSize): int
    {
        $pruned = 0;
        $cutoffBucket = $cutoff - ($cutoff % 60);
        foreach (self::ROLLUP_CURSOR_KEYS as $hashKey => $cursorKey) {
            if ($pruned >= $batchSize) break;
            list($next, $batch) = $this->readHashBatch($hashKey, $cursorKey, $batchSize - $pruned);
            for ($i = 0, $count = count($batch); $i < $count; $i += 2) {
                $field = (string)$batch[$i];
                if ($field >= $cutoffBucket) continue;
                $removed = (int)$this->redis->call(self::LUA_DELETE_FIELD, [
                    $this->redis->withPrefix($hashKey),
                    $field,
                    (string)$batch[$i + 1],
                ], 1);
                if ($removed === 1) $pruned++;
                if ($pruned >= $batchSize) break;
            }
            $this->redis->set($cursorKey, (string)$next);
        }
        return $pruned;
    }

    private function scanTerminalPayloads(int $cutoff, int $batchSize): array
    {
        $result = ['scanned' => 0, 'deleted' => 0, 'skipped' => 0, 'invalid' => 0];
        list($next, $batch) = $this->readHashBatch(
            'scheduler:queue:hash',
            self::PAYLOAD_CURSOR_KEY,
            $batchSize
        );

        for ($i = 0, $count = count($batch); $i < $count; $i += 2) {
            $id = (string)$batch[$i];
            $raw = (string)$batch[$i + 1];
            $result['scanned']++;
            $task = json_decode($raw, true);
            if (!is_array($task) || ($task['id'] ?? '') !== $id) {
                $result['invalid']++;
                continue;
            }
            if (!in_array((int)($task['status'] ?? -1), [Task::STATUS_SUCCESS, Task::STATUS_FAILED, Task::STATUS_CANCELLED], true)) {
                continue;
            }

            $args = $task['args'] ?? [];
            $result['skipped']++;
            if (($args['retainFailed'] ?? false) === true || !empty($args['storageLifecycle'])) {
                continue;
            }

            $updatedAt = (int)($task['updatedAt'] ?? $task['createdAt'] ?? 0);
            $deleted = (int)$this->redis->call(self::LUA_DELETE_PAYLOAD, [
                $this->redis->withPrefix('scheduler:queue:hash'),
                $this->redis->withPrefix('scheduler:queue:zset'),
                $this->redis->withPrefix('scheduler:running:zset'),
                $this->redis->withPrefix('scheduler:stats:success'),
                $this->redis->withPrefix('scheduler:dlq:max_retry'),
                $this->redis->withPrefix('scheduler:dlq:other'),
                $this->redis->withPrefix('scheduler:execution_times'),
                $id,
                $raw,
                $updatedAt,
                $cutoff,
                self::TERMINAL_PAYLOAD_LIMIT,
            ], 7);
            if ($deleted === 1) {
                $result['skipped']--;
                $result['deleted']++;
            }
        }

        $this->redis->set(self::PAYLOAD_CURSOR_KEY, (string)$next);
        $result['cursor'] = (string)$next;
        $result['complete'] = (string)$next === '0';
        return $result;
    }

    private function scanExecutionTimes(int $batchSize): array
    {
        $result = ['scanned' => 0, 'deleted' => 0, 'skipped' => 0];
        list($next, $batch) = $this->readHashBatch(
            'scheduler:execution_times',
            self::EXECUTION_CURSOR_KEY,
            $batchSize
        );

        for ($i = 0, $count = count($batch); $i < $count; $i += 2) {
            $id = (string)$batch[$i];
            $result['scanned']++;
            if ($this->deleteExecutionTime($id) === 1) {
                $result['deleted']++;
            } else {
                $result['skipped']++;
            }
        }

        $this->redis->set(self::EXECUTION_CURSOR_KEY, (string)$next);
        $result['complete'] = (string)$next === '0';
        return $result;
    }

    private function readHashBatch(string $key, string $cursorKey, int $batchSize): array
    {
        $cursor = (string)$this->redis->get($cursorKey, '0');
        $reply = $this->redis->call(self::LUA_SCAN, [
            $this->redis->withPrefix($key),
            $cursor,
            $batchSize,
        ], 1);
        if (!is_array($reply) || count($reply) !== 2 || !is_array($reply[1]) || count($reply[1]) % 2 !== 0) {
            throw new \RuntimeException('Invalid terminal hash scan response');
        }
        return [(string)$reply[0], $reply[1]];
    }

    private function deleteExecutionTime(string $id): int
    {
        $expected = $this->redis->hGet('scheduler:execution_times', $id);
        if ($expected === null) return 0;
        return (int)$this->redis->call(self::LUA_DELETE_EXECUTION, [
            $this->redis->withPrefix('scheduler:execution_times'),
            $this->redis->withPrefix('scheduler:stats:success'),
            $id,
            (string)$expected,
        ], 2);
    }

    /**
     * 检测并处理僵尸任务
     * 由定时器调用（FPM: 主循环每 60 轮，Swoole: Timer::tick 60000）
     * v3.2: 不再接收 WorkerCoordinator 参数，通过 $this->zombieDetector 调用
     *
     * @return int 处理的僵尸任务数
     */
    public function handleZombies(): int
    {
        if ($this->zombieDetector === null) {
            return 0;
        }

        $zombies = $this->zombieDetector->detectZombies();
        $count   = 0;

        foreach ($zombies as $zombie) {
            $this->zombieDetector->markZombieTask($zombie['id']);
            $count++;
        }

        return $count;
    }
}
