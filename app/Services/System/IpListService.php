<?php

declare(strict_types=1);
/*
 * Copyright (C) www.wellcms.com
*/

namespace App\Services\System;

use Framework\Utils\IpHelper;
use Framework\Utils\Validator;
use Framework\Exception\BusinessException;
use Framework\Exception\Infra\DatabaseException;

class IpListService
{
    use \Framework\Core\Traits\StatefulTrait;

    /** @var \Framework\Core\Container */
    protected $container;
    /** @var \App\Models\IpListModel */
    protected $dbModel;
    /** @var \Framework\Cache\Interfaces\CacheInterface */
    protected $cache;
    /** @var \App\Utils\I18nDateFormatter */
    protected $i18nDateFmt;
    /** @var array */
    protected $cacheConfig;
    /** @var int */
    protected $ttl;

    public function __construct(
        \Framework\Core\Container $container,
        \Framework\Cache\Interfaces\CacheInterface $cache,
        \App\Utils\I18nDateFormatter $i18nDateFmt,
        array $cacheConfig
    ) {
        // hook app_Services_IpListService_construct_start.php
        $this->container = $container;
        $this->cache = $cache;
        $this->cacheConfig = $cacheConfig;
        $this->i18nDateFmt = $i18nDateFmt;
        $this->ttl = $this->cacheConfig['ip_ttl'] ?? 3600;
        // hook app_Services_IpListService_construct_end.php
    }

    private function getModel()
    {
        if ($this->dbModel !== null) {
            return $this->dbModel;
        }
        $resolved = $this->container->get(\App\Models\IpListModel::class);
        // 首次获取可能让出协程；保留已经建立的模型引用。
        return $this->dbModel = $this->dbModel ?? $resolved;
    }

    /**
     * 捕获请求上下文
     *
     * @param \Framework\Http\Interfaces\ServerRequestInterface $request
     */
    public function captureContext(\Framework\Http\Interfaces\ServerRequestInterface $request): void
    {
        $this->setState('capturedIp', IpHelper::ip($request->getServerParams()));
        $user = $request->getAttribute('user');
        if ($user) {
            $this->setState('capturedUid', (int)($user['id'] ?? 0));
        }
    }

    public function insert(array $data): int
    {
        Validator::make(['data' => $data], ['data' => 'required|array']);

        if (empty($data['ip'])) return 0;

        [$ip, $data['ip']] = $this->normalizeListIp($data['ip']);

        // 针对 IP 级别加锁，防止并发下的“读-判-写”冲突 (Check-and-Insert)
        $lockKey = 'lock:ip_list:insert:' . $ip;
        $token = $this->cache->lock($lockKey, 5) ?? null;
        if (!$token) return 0;

        try {
            // 锁内二次检查，防止数据库 Duplicate Entry 报错
            $exists = $this->getModel()->read(['ip' => $data['ip']]);
            if (!empty($exists)) {
                return (int)$exists['id'];
            }

            $result = $this->getModel()->insert($data);
            if (!$result) throw new DatabaseException('IpListService -> insert(): data writing failed');

            $this->invalidateLookups([$ip], [(int)($data['user_id'] ?? 0)]);

            return $result;
        } finally {
            $this->cache->unlock($lockKey, $token);
        }
    }

    // IP 字段务必保持与数据库一致的格式（通常为二进制），以确保查询和缓存的正确性
    public function bulkInsert(array $data): int
    {
        Validator::make(['data' => $data], ['data' => 'required|array']);

        // hook app_Services_IpListService_bulkInsert_start.php

        $result = $this->getModel()->bulkInsert($data);
        if (!$result) throw new DatabaseException('IpListService -> bulkInsert(): data writing failed');

        // hook app_Services_IpListService_bulkInsert_end.php

        return $result;
    }

    /**
     * @param int $id
     */
    public function update($id, array $update = []): int
    {
        Validator::make(['id' => $id, 'update' => $update], ['id' => 'required', 'update' => 'required|array']);

        $lockKey = 'lock:ip_list:update:' . $id;
        $token = $this->cache->lock($lockKey, 5) ?? null;
        if (!$token) return 0;

        try {
            $oldData = $this->getModel()->read(['id' => $id], [], ['ip', 'user_id']);
            if (empty($oldData)) return 0;

            $ips = [IpHelper::bin2ip($oldData['ip'], true)];
            $userIds = [(int)$oldData['user_id']];
            if (isset($update['ip'])) {
                [$ips[], $update['ip']] = $this->normalizeListIp($update['ip']);
            }
            if (isset($update['user_id'])) $userIds[] = (int)$update['user_id'];

            $result = $this->getModel()->update(['id' => $id], $update);
            if ($result === 0) throw new BusinessException('IpListService -> update(): update failed');

            $this->invalidateLookups($ips, $userIds);

            return $result;
        } finally {
            $this->cache->unlock($lockKey, $token);
        }
    }

    // IPv6 的展开、压缩及大小写写法必须与数据库读回的文本使用同一缓存键。
    private function normalizeListIp(string $ip): array
    {
        [$text, $packed] = IpHelper::normalizeIp($ip);
        if (strlen($packed) === 16 && $text === $ip) $text = IpHelper::bin2ip($packed, true);
        return [$text, $packed];
    }

    private function invalidateLookups(array $ips, array $userIds): void
    {
        $byIp = $this->getState('static', []);
        $byUser = $this->getState('staticUserId', []);
        $shared = !empty($this->cacheConfig['stores']);
        foreach (array_unique($ips) as $ip) {
            unset($byIp[$ip]);
            if ($shared) $this->cache->delete('readByIp:' . $ip);
        }
        foreach (array_unique($userIds) as $userId) {
            unset($byUser[$userId]);
            if ($shared && $userId) $this->cache->delete('readByUserId:' . $userId);
        }
        $this->setState('static', $byIp);
        $this->setState('staticUserId', $byUser);
    }

    /**
     * @param int $id
     */
    public function read($id, array $orderby = [], array $fields = ['*']): array
    {
        $id = intval($id);
        if (empty($id)) return [];

        // hook app_Services_IpListService_read_start.php

        $data = $this->getModel()->read(['id' => $id], $orderby, $fields);
        if (empty($data)) return [];

        // hook app_Services_IpListService_read_middle.php

        $this->format($data);

        // hook app_Services_IpListService_read_end.php

        return $data;
    }

    public function readByIp(string $ip, array $orderby = [], array $fields = ['*']): array
    {
        return $this->lookup(['ip' => $ip], $orderby, $fields, false);
    }

    public function readByCacheIp(string $ip, array $orderby = [], array $fields = ['*']): array
    {
        if (empty($ip)) return [];
        return $this->lookup(['ip' => $ip], $orderby, $fields, !empty($this->cacheConfig['stores']));
    }

    public function readByUserId(int $userId, array $orderby = [], array $fields = ['*']): array
    {
        return $this->lookup(['user_id' => $userId], $orderby, $fields, false);
    }

    public function readByCacheUserId(int $userId, array $orderby = [], array $fields = ['*']): array
    {
        if (empty($userId)) return [];
        return $this->lookup(['user_id' => $userId], $orderby, $fields, !empty($this->cacheConfig['stores']));
    }

    // 两种查询共用同一格式化边界，只有数据库返回的原始行需要解码。
    private function lookup(array $condition, array $orderby, array $fields, bool $shared): array
    {
        $byIp = isset($condition['ip']);
        if ($byIp) {
            [$index, $condition['ip']] = $this->normalizeListIp($condition['ip']);
        } else {
            $index = $condition['user_id'];
        }
        $state = $byIp ? 'static' : 'staticUserId';
        $rows = $this->getState($state, []);
        if (isset($rows[$index])) return $rows[$index];

        $load = function () use ($condition, $orderby, $fields) {
            $row = $this->getModel()->read($condition, $orderby, $fields);
            if (!$row) return [];
            $this->format($row);
            return $row;
        };
        if ($shared) {
            $key = ($byIp ? 'readByIp:' : 'readByUserId:') . $index;
            $data = $this->cache->cacheWithLock($key, 'lock:' . $key, $load, 3, $this->ttl);
            // 旧版按用户缓存原始行（没有 created_at_fmt），Redis 编码失败时还可能留下空串。
            // 在原锁下重建，空数组是有效的未命中记录，null 保留锁超时语义。
            if (!$byIp && $data !== null && $data !== [] && !isset($data['created_at_fmt'])) {
                $this->cache->delete($key);
                $data = $this->cache->cacheWithLock($key, 'lock:' . $key, $load, 3, $this->ttl);
            }
        } else {
            $data = $load();
        }
        if (!$data) return [];

        $rows[$index] = $data;
        $this->setState($state, $rows);
        return $data;
    }

    public function find(array $condition = [], array $orderby = [], int $page = 1, int $pageSize = 20, string $indexKey = 'id', array $fields = ['*']): array
    {
        Validator::make(['condition' => $condition, 'orderby' => $orderby], ['condition' => 'array', 'orderby' => 'array']);

        if (isset($condition['ip'])) {
            list($ip, $ip2bin) = IpHelper::normalizeIp($condition['ip'] ?? '');
            $condition['ip'] = $ip2bin;
        }

        // hook app_Services_IpListService_find_start.php

        $datalist = $this->getModel()->find($condition, $orderby, $page, $pageSize, $indexKey, $fields);
        if (empty($datalist)) return [];

        foreach ($datalist as &$data) $this->format($data);
        unset($data);

        // hook app_Services_IpListService_find_end.php

        return $datalist;
    }

    public function findByIp(?string $ip, bool $desc = true, int $page = 1, int $pageSize = 10, string $indexKey = 'id', array $fields = ['*']): array
    {
        $orderby = true == $desc ? -1 : 1;
        return $this->find(['ip' => $ip], ['id' => $orderby], $page, $pageSize, $indexKey, $fields);
    }

    /**
     * @param int $id
     */
    public function delete($id): int
    {
        // hook app_Services_IpListService_delete_start.php
        $result = $this->getModel()->delete(['id' => $id]);
        // hook app_Services_IpListService_delete_end.php
        return $result;
    }

    public function count( array $condition= []): int
    {
        return $this->getModel()->count($condition);
    }

    public function maxid(): int
    {
        $maxId = $this->getState('maxId');
        if (null !== $maxId) return $maxId;
        // hook app_Services_IpListService_maxid_start.php
        $maxId = $this->getModel()->maxid();
        $this->setState('maxId', $maxId);
        // hook app_Services_IpListService_maxid_end.php
        return $maxId;
    }

    /**
     * @param array $data
     */
    public function format(&$data): void{
        if (empty($data)) return;
        // hook app_Services_IpListService_format_start.php
        $data['ip'] = isset($data['ip']) ? IpHelper::bin2ip($data['ip'], true) : '0.0.0.0';
        $data['created_at_fmt'] = empty($data['created_at']) ? '' : $this->i18nDateFmt->format((int)$data['created_at'], 'medium', 'none');
        // hook app_Services_IpListService_format_end.php
    }

    /**
     * @param array $data
     * @return void
     */
    public function formatData($data)
    {
        // hook app_Services_IpListService_formatData_start.php
        if ($data) {
            foreach ($data as &$item) {
                $this->format($item);
            }
            unset($item);
        }
        return $data;
        // hook app_Services_IpListService_formatData_end.php
    }
}
