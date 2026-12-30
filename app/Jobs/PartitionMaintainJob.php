<?php

declare(strict_types=1);
/*
 * Copyright (C) www.wellcms.com
 */

namespace App\Jobs;

use Framework\Database\Partition\PartitionManager;
use Framework\Logger\LoggerInterface;
use Framework\Scheduler\TaskManage;
use Framework\Scheduler\TaskDispatchResult;

/**
 * 分区维护定时任务。
 *
 * 后台正式维护成功后启动。任务执行前先安排次日 03:00，维护失败仍按原任务重试。
 * 以目标执行日去重等待中的任务，维护器另行加锁防止并发 DDL。
 *
 * PHP 7.2 兼容。
 */
class PartitionMaintainJob implements \Framework\Scheduler\Interfaces\JobInterface
{
    /** @var PartitionManager */
    private $partitionManager;

    /** @var LoggerInterface */
    private $logger;

    /** @var TaskManage */
    private $taskManage;

    /**
     * @param PartitionManager $partitionManager
     * @param LoggerInterface  $logger
     * @param TaskManage       $taskManage
     */
    public function __construct(PartitionManager $partitionManager, LoggerInterface $logger, TaskManage $taskManage)
    {
        $this->partitionManager = $partitionManager;
        $this->logger = $logger;
        $this->taskManage = $taskManage;
    }

    /** 后台首次投递和定时续排共用同一执行时间及去重键。 */
    public static function nextTask(): array
    {
        $scheduledAt = strtotime('tomorrow 03:00');
        return [
            'className'   => self::class,
            'methodName'  => 'handle',
            'args'        => [],
            'priority'    => 5,
            'scheduledAt' => $scheduledAt,
            'dedupeKey'   => 'job:partition:maintain:daily:' . date('Ymd', $scheduledAt),
            'timeout'     => 300,
            'maxRetries'  => 2,
            'retryDelay'  => 60,
        ];
    }

    /** 本次维护和次日投递均成功才结束当前任务，否则交给调度器重试。 */
    public function handle(?string $_task_id = null): bool
    {
        // hook app_Jobs_PartitionMaintainJob_handle_start.php
        if (defined('DEBUG') && \DEBUG > 0) {
            $this->logger->info('PartitionMaintainJob started', ['task_id' => $_task_id]);
        }

        // 在可能超时的 DDL 前投递。重试时已存在的次日任务由调度器核验并复用。
        $task = self::nextTask();
        try {
            $dispatch = $this->taskManage->createTask($task);
        } catch (\Throwable $e) {
            // 投递状态未知时仍执行本次维护。
            $dispatch = ['exception' => get_class($e)];
        }
        $scheduled = TaskDispatchResult::isAccepted($dispatch);
        $context = [
            'task_id'               => $_task_id,
            'next_scheduled_at'     => date('Y-m-d H:i:s', $task['scheduledAt']),
            'next_dispatch_outcome' => TaskDispatchResult::outcome($dispatch),
            'next_task_id'          => TaskDispatchResult::taskId($dispatch),
        ];
        if ($scheduled) {
            $this->logger->info('PartitionMaintainJob scheduled next', [
                'scheduled_at' => $context['next_scheduled_at'],
                'dedupe_key'   => $task['dedupeKey'],
                'task_id'      => $context['next_task_id'],
                'status'       => $dispatch['status'],
            ]);
        } else {
            $this->logger->warning('PartitionMaintainJob scheduleNext failed', [
                'outcome'   => $context['next_dispatch_outcome'],
                'code'      => TaskDispatchResult::code($dispatch) ?? 'TASK_DISPATCH_UNKNOWN',
                'task_id'   => $context['next_task_id'],
                'exception' => $dispatch['exception'] ?? null,
            ]);
        }

        try {
            $result = $this->partitionManager->maintain(false, 'scheduler');
        } catch (\Throwable $e) {
            $this->logger->error('PartitionMaintainJob failed', $context + ['error' => $e->getMessage()]);
            return false;
        }

        $success = $result->errors === 0 && $scheduled;
        $this->logger->info('PartitionMaintainJob completed', $context + [
            'success'            => $success,
            'tables_scanned'     => $result->tablesScanned,
            'skipped_tables'     => $result->skippedTables ?? [],
            'partitions_created' => $result->partitionsCreated,
            'partitions_dropped' => $result->partitionsDropped,
            'errors'             => $result->errors,
            'trigger'            => $result->trigger,
            'execution_ms'       => round($result->executionMs, 2),
        ]);

        // hook app_Jobs_PartitionMaintainJob_handle_end.php
        return $success;
    }
}
