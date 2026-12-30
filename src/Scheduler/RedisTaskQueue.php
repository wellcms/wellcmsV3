<?php

declare(strict_types=1);
/*
 * Copyright (C) www.wellcms.com
*/

namespace Framework\Scheduler;

use Framework\Scheduler\Task;

/**
 * 基于 Redis 的任务队列实现，注入Redis
 * - 使用 ZSET 存储待执行任务 ID 与“分数=实际优先级  时间戳偏移”(保证同优先级时先进先出)
 * - 使用 Redis Hash 存储 Task 详细信息（序列化 JSON）
 * - 失败队列用 List 存储 JSON，定期人工或脚本扫描处理
 */
class RedisTaskQueue implements \Framework\Scheduler\Interfaces\TaskQueueInterface
{
    /** Redis Key 前缀 */
    private const ZSET_KEY = 'scheduler:queue:zset';
    private const HASH_KEY = 'scheduler:queue:hash';
    private const FAILED_LIST = 'scheduler:queue:failed_list';
    private const SUCCESS_LIST = 'scheduler:queue:success_list';

    /** HASH payload 与 ZSET 可见性必须在同一个 Redis 原子操作中提交。 */
    private const S_WRITE_TASK = <<<'LUA'
redis.call('HSET', KEYS[1], ARGV[1], ARGV[2])
redis.call('ZADD', KEYS[2], ARGV[3], ARGV[1])
return 1
LUA;
    /**
     * Summary of redis
     * @var \Framework\Cache\Drivers\RedisCache
     */
    private $redis;

    /** @var SuccessStatsRecorder */
    private $successStats;

    public function __construct(\Framework\Cache\Drivers\RedisCache $redis)
    {
        $this->redis = $redis;
        $this->successStats = new SuccessStatsRecorder($redis);
    }

    /**
     * 分数编码采用“时间优先  低位优先级”：
     * 高 42 位：scheduledAt（秒）
     * 低 22 位：priority（越小越优先）
     * 这样可用 ZRANGEBYSCORE 截止到 now，严格按“到期时间”取任务。
     */
    private function calcScore(Task $task): int
    {
        if (PHP_INT_SIZE < 8) {
            // 运行时警告：在 32 位环境位移可能溢出，建议使用 64 位 PHP
            throw new \RuntimeException('RedisTaskQueue::calcScore requires 64-bit PHP (PHP_INT_SIZE >= 8).');
        }

        $ts = $task->scheduledAt & ((1 << 42) - 1);
        $prio = max(0, min($task->priority, (1 << 22) - 1));
        return ($ts << 22) | $prio;
    }

    public function push(Task $task): void
    {
        $task->updatedAt = time();
        $this->pushTaskToQueue($task);
    }

    /* public function pop(): ?Task
    {
        $entry = $this->redis->zPopMin(self::ZSET_KEY, 1);
        if (!$entry) return null;
        $taskId = array_key_first($entry);

        $raw = $this->redis->hGet(self::HASH_KEY, $taskId);
        return $raw ? Task::fromArray(json_decode($raw, true)) : null;
    } */
    /**
     * 原子弹出“到期”的最低分任务：
     * - 仅取 scheduledAt <= now 的任务
     * - 读取 HASH 获取 task payload
     * - 若 hash 缺失，清理坏数据并继续
     */
    public function pop(): ?Task
    {
        $lua = <<<LUA
local zset = KEYS[1]
local hash = KEYS[2]
local nowScore = ARGV[1]
-- 循环查找，直到找到有效的 payload 或队列到期任务取完
while true do
    local ids = redis.call('ZRANGEBYSCORE', zset, '-inf', nowScore, 'LIMIT', 0, 1)
    if (#ids == 0) then return nil end
    local id = ids[1]
    local payload = redis.call('HGET', hash, id)
    if payload and payload ~= false then
        redis.call('ZREM', zset, id)
        return payload
    end
    -- payload 缺失，清理坏数据并继续
    redis.call('ZREM', zset, id)
    redis.call('HDEL', hash, id)
end
LUA;
        // 计算截止分数： (now << 22) | ((1<<22)-1)
        $now = time();
        $nowScore = (($now & ((1 << 42) - 1)) << 22) | ((1 << 22) - 1);
        // 重要：调用 Lua 脚本时，KEYS 传参部分需使用 withPrefix() 保持与 push/requeue/remove 等方法一致的 key 生成逻辑
        $zsetKey = $this->redis->withPrefix(self::ZSET_KEY);
        $hashKey = $this->redis->withPrefix(self::HASH_KEY);
        $raw = $this->redis->call($lua, [$zsetKey, $hashKey, $nowScore], 2);
        if (!$raw) return null;
        $data = json_decode($raw, true);
        if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
            // 如果 payload 不能被解析，作为防护清理对应 hash，避免再次取到
            // raw 可能是字符串非 json，这是异常情形，记录后返回 null
            // （这里没有 logger，抛异常以便上层发现）
            throw new \RuntimeException('Invalid task payload JSON popped from Redis: ' . json_last_error_msg());
        }

        return $data ? Task::fromArray($data) : null;
    }

    public function requeue(Task $task): void
    {
        // 更新 retryCount、updatedAt
        $task->retryCount++;
        $task->updatedAt = time();

        // 指数退避 + 抖动（基于 retryDelay 基数，封顶 3600s）
        $base = max(1, $task->retryDelay ?: 1);
        $cap  = 3600;
        $expMultiplier = 1 << min($task->retryCount, 12); // 2^n
        $exp  = (int) min($cap, $base * $expMultiplier);
        $jitter = random_int(0, (int)($exp * 0.25)); // 0~25% 抖动
        $task->scheduledAt = time() + $exp + $jitter;

        $this->pushTaskToQueue($task);

        // P1: 若任务原状态为 failed，从死信队列中移除，避免幽灵数据
        if ($task->status === \Framework\Scheduler\Task::STATUS_FAILED) {
            $this->removeFromFailedList($task->id);
        }
    }

    /**
     * 将任务重新调度回队列，不递增 retryCount（锁争用 / 延迟执行场景）
     * 保留调用方预设的 scheduledAt
     */
    public function reschedule(Task $task): void
    {
        $task->updatedAt = time();
        $this->pushTaskToQueue($task);
    }

    /**
     * 从权威存储恢复任务，不改写原始时间字段。
     */
    public function restore(Task $task): void
    {
        $this->pushTaskToQueue($task);
    }

    /**
     * O(1) 核验任务是否仍处于 Redis 待执行或运行索引。
     */
    public function hasActiveTask(string $taskId, string $dedupeKey): bool
    {
        $raw = $this->redis->hGet(self::HASH_KEY, $taskId);
        if (!is_string($raw) || $raw === '') {
            return false;
        }

        $data = json_decode($raw, true);
        if (!is_array($data)
            || ($data['id'] ?? '') !== $taskId
            || (string)($data['dedupeKey'] ?? '') !== $dedupeKey
            || !in_array(
                (int)($data['status'] ?? -1),
                [Task::STATUS_PENDING, Task::STATUS_RETRYING, Task::STATUS_RUNNING],
                true
            )
        ) {
            return false;
        }

        return $this->redis->zScore(self::ZSET_KEY, $taskId) !== false
            || $this->redis->zScore('scheduler:running:zset', $taskId) !== false;
    }

    /**
     * 内部：将 Task 写入 HASH + ZSET
     */
    private function pushTaskToQueue(Task $task): void
    {
        $json = json_encode($task->toArray(), JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new \RuntimeException('Task json encode error: ' . json_last_error_msg());
        }
        $score = $this->calcScore($task);
        $hashKey = $this->redis->withPrefix(self::HASH_KEY);
        $zsetKey = $this->redis->withPrefix(self::ZSET_KEY);
        $written = (int)$this->redis->call(
            self::S_WRITE_TASK,
            [$hashKey, $zsetKey, $task->id, $json, $score],
            2
        );
        if ($written !== 1) {
            throw new \RuntimeException('Unable to atomically write scheduler task');
        }
    }

    /**
     * 从死信队列中移除指定任务
     */
    private function removeFromFailedList(string $taskId): void
    {
        // 遍历 failed_list 前 1000 条找到并重建列表（避免留下空洞）
        $items = $this->redis->lRange(self::FAILED_LIST, 0, 999);
        $filtered = [];
        foreach ($items as $raw) {
            $data = json_decode($raw, true);
            if (($data['id'] ?? '') !== $taskId) {
                $filtered[] = $raw;
            }
        }
        if (count($filtered) < count($items)) {
            $this->redis->del(self::FAILED_LIST);
            foreach ($filtered as $raw) {
                $this->redis->lPush(self::FAILED_LIST, $raw);
            }
        }
    }

    public function remove(string $taskId): void
    {
        $this->redis->zRem(self::ZSET_KEY, $taskId);
        $this->redis->hDel(self::HASH_KEY, $taskId);
    }

    /**
     * 移入失败队列（v1 模式）
     *
     * 注意：当 v2（PersistenceQueue）启用时，此方法不会被调用！
     * v2 使用 PersistenceQueue::moveToFailedQueue() 写入 scheduler:dlq:*（ZSET）。
     * 切换边界：v2 关闭 → 此方法写入 scheduler:queue:failed_list（List）；
     *           v2 开启 → PersistenceQueue::moveToFailedQueue() 写入 scheduler:dlq:*（ZSET）。
     * TaskManage::failedList() 已兼容两种模式。
     */
    public function moveToFailedQueue(Task $task): void
    {
        $task->status = \Framework\Scheduler\Task::STATUS_FAILED;
        $task->updatedAt = time();

        $payload = json_encode($task->toArray(), JSON_UNESCAPED_UNICODE);
        if ($payload === false) {
            // 如果无法序列化，将简单记录部分字段
            $fallback = json_encode([
                'id' => $task->id,
                'status' => \Framework\Scheduler\Task::STATUS_FAILED,
                'error' => 'serialize_error',
                'updatedAt' => $task->updatedAt
            ], JSON_UNESCAPED_UNICODE);
            $this->redis->lPush(self::FAILED_LIST, $fallback);
        } else {
            $this->redis->lPush(self::FAILED_LIST, $payload);
        }

        // 限制长度，防止列表无限增长
        $this->redis->lTrim(self::FAILED_LIST, 0, 1999);

        // 从主队列中移除（保险）
        $this->remove($task->id);
    }

    public function moveToSuccessQueue(Task $task): void
    {
        $task->status = \Framework\Scheduler\Task::STATUS_SUCCESS;
        $task->updatedAt = time();

        $payload = json_encode($task->toArray(), JSON_UNESCAPED_UNICODE);
        if ($payload !== false) {
            $this->redis->lPush(self::SUCCESS_LIST, $payload);
            // 限制长度，只保留最近 2000 条成功记录
            $this->redis->lTrim(self::SUCCESS_LIST, 0, 1999);

            $this->successStats->record($task);
        }

        // 从主队列中移除
        $this->remove($task->id);
    }
}
