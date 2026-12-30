<?php
declare(strict_types=1);

namespace App\Services\System;

use Framework\Cache\Interfaces\CacheInterface;
use Framework\Core\Container;
use Framework\Database\Partition\{PartitionConfig, PartitionManager, PartitionRegistry};

/** 仅供管理员和 CLI 一次性补登记。不会调用维护器或执行插件脚本。 */
final class PartitionPolicyRecovery
{
    private $container;

    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    public function preview(): array
    {
        $container = $this->container;
        $registry = $container->get(PartitionRegistry::class);
        // 仅在显式恢复时读取本地已安装插件的现有策略，不执行安装或升级脚本。
        $root = rtrim($container->get('pluginConfig')['plugins_path'], '/\\');
        $files = glob($root . '/*/config.json');
        if ($files === false) throw new \RuntimeException('找不到本地插件清单');
        $stored = $registry->getAll();
        $candidates = [];
        foreach ($files as $path) {
            $manifest = json_decode((string)file_get_contents($path), true);
            if (!is_array($manifest)) throw new \RuntimeException('无法解析插件清单 ' . basename(dirname($path)));
            if (empty($manifest['installed']) || !isset($manifest['partitions'])) continue;
            if (!is_array($manifest['partitions'])) throw new \RuntimeException('分区清单无效 ' . basename(dirname($path)));
            foreach ($manifest['partitions'] as $table => $args) {
                if (isset($stored[$table])) continue;
                if (!is_string($table) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $table)
                    || !is_array($args) || array_keys($args) !== [0, 1, 2, 3, 4, 5]
                    || isset($candidates[$table])) {
                    throw new \RuntimeException('重复或无效的分区声明 ' . $table . ' in ' . basename(dirname($path)));
                }
                $candidates[$table] = new PartitionConfig($table, ...$args);
            }
        }

        $prefix = $container->get('dbConfig')['prefix'] ?? 'well_';
        list($configs, $pending, , $physical) = $registry->inspectExisting($prefix, null, $candidates);
        $changes = array_diff_key(array_intersect_key($configs, $physical), $stored);
        ksort($changes);
        return [
            'changes' => $changes,
            'pending' => $pending,
            'registered' => count($stored),
            'physical' => count($physical),
            'digest' => hash('sha256', serialize($changes)),
        ];
    }

    public function apply(string $digest): int
    {
        $cache = $this->container->get(CacheInterface::class);
        $token = $cache->lock(PartitionManager::LOCK_KEY, 300);
        if (!$token) throw new \RuntimeException('无法取得分区维护锁');
        try {
            $plan = $this->preview();
            if (!hash_equals($plan['digest'], $digest)) throw new \RuntimeException('登记发生变化，请重新预览');
            if (!$plan['changes']) return 0;
            $changes = array_map('get_object_vars', $plan['changes']);
            $kv = $this->container->get(KeyValueService::class);
            if (!$kv->settingMerge(PartitionRegistry::CACHE_KEY, $changes, true)) {
                throw new \RuntimeException('KV 合并失败或登记发生变化，请重新预览');
            }
            $saved = $this->container->get(PartitionRegistry::class)->getAll();
            foreach ($changes as $table => $expected) {
                if (!isset($saved[$table]) || get_object_vars($saved[$table]) !== $expected) {
                    throw new \RuntimeException('登记回读不一致 ' . $table);
                }
            }
            return count($changes);
        } finally {
            $cache->unlock(PartitionManager::LOCK_KEY, (string)$token);
        }
    }
}
