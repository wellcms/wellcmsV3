<?php

declare(strict_types=1);

namespace Framework\Scheduler;

class SuccessStatsRecorder
{
    public const RAW_LIMIT = 2000;
    private const RAW_TTL = 259200;
    private const AGGREGATE_TTL = 345600;

    private const LUA_RECORD = <<<'LUA'
local taskId = ARGV[1]
local completedAt = ARGV[2]
local elapsedTime = ARGV[3]
local shouldRecord = ARGV[4]
local rawLimit = tonumber(ARGV[5])
local rawTtl = tonumber(ARGV[6])
local aggregateTtl = tonumber(ARGV[7])

local function rollup(timestamp, elapsed)
    local bucket = tonumber(timestamp) - (tonumber(timestamp) % 60)
    redis.call('HINCRBY', KEYS[3], bucket, 1)
    redis.call('EXPIRE', KEYS[3], aggregateTtl)
    if elapsed ~= false then
        redis.call('HINCRBYFLOAT', KEYS[4], bucket, tonumber(elapsed))
        redis.call('EXPIRE', KEYS[4], aggregateTtl)
        redis.call('HINCRBY', KEYS[5], bucket, 1)
        redis.call('EXPIRE', KEYS[5], aggregateTtl)
    end
end

local function dropPayload(id)
    local raw = redis.call('HGET', KEYS[6], id)
    if raw == false then return end
    local ok, task = pcall(cjson.decode, raw)
    if not ok or type(task) ~= 'table' then return end
    local status = tonumber(task.status or -1)
    if status < 3 or status > 5 then return end
    local args = type(task.args) == 'table' and task.args or {}
    if args.retainFailed == true or args.storageLifecycle ~= nil then return end
    if redis.call('ZSCORE', KEYS[7], id) ~= false then return end
    if redis.call('ZSCORE', KEYS[8], id) ~= false then return end
    if redis.call('ZSCORE', KEYS[9], id) ~= false then return end
    if redis.call('ZSCORE', KEYS[10], id) ~= false then return end
    redis.call('HDEL', KEYS[6], id)
end

if shouldRecord == '1' then
    local previous = redis.call('ZSCORE', KEYS[1], taskId)
    if previous then
        rollup(previous, redis.call('HGET', KEYS[2], taskId))
    end
    redis.call('ZADD', KEYS[1], completedAt, taskId)
    redis.call('HSET', KEYS[2], taskId, elapsedTime)
    redis.call('EXPIRE', KEYS[1], rawTtl)
    redis.call('EXPIRE', KEYS[2], rawTtl)
end

local excess = redis.call('ZCARD', KEYS[1]) - rawLimit
if excess > 500 then excess = 500 end
if excess > 0 then
    local ids = redis.call('ZRANGE', KEYS[1], 0, excess - 1)
    for _, id in ipairs(ids) do
        local timestamp = redis.call('ZSCORE', KEYS[1], id)
        local elapsed = redis.call('HGET', KEYS[2], id)
        redis.call('ZREM', KEYS[1], id)
        dropPayload(id)
        redis.call('HDEL', KEYS[2], id)
        rollup(timestamp, elapsed)
    end
end
return excess
LUA;

    /** @var \Framework\Cache\Drivers\RedisCache */
    private $redis;

    public function __construct(\Framework\Cache\Drivers\RedisCache $redis)
    {
        $this->redis = $redis;
    }

    public function record(Task $task): void
    {
        $completedAt = $task->completedAt ?: time();
        $elapsed = max(0, $completedAt - ($task->startedAt ?: $completedAt));
        $this->dispatch($task->id, $completedAt, $elapsed, 1);
    }

    public function trim(): void
    {
        $this->dispatch('', 0, 0, 0);
    }

    private function dispatch(string $id, int $completedAt, float $elapsed, int $record): void
    {
        $this->redis->call(self::LUA_RECORD, [
            $this->redis->withPrefix('scheduler:stats:success'),
            $this->redis->withPrefix('scheduler:execution_times'),
            $this->redis->withPrefix('scheduler:stats:success:count'),
            $this->redis->withPrefix('scheduler:stats:success:duration'),
            $this->redis->withPrefix('scheduler:stats:success:duration_count'),
            $this->redis->withPrefix('scheduler:queue:hash'),
            $this->redis->withPrefix('scheduler:queue:zset'),
            $this->redis->withPrefix('scheduler:running:zset'),
            $this->redis->withPrefix('scheduler:dlq:max_retry'),
            $this->redis->withPrefix('scheduler:dlq:other'),
            $id,
            $completedAt,
            $elapsed,
            $record,
            self::RAW_LIMIT,
            self::RAW_TTL,
            self::AGGREGATE_TTL,
        ], 10);
    }
}
