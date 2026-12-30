<?php

declare(strict_types=1);
/*
 * Copyright (C) www.wellcms.com
 */

namespace Framework\Database\Partition;

use Framework\Database\Interfaces\DatabaseInterface;
use Framework\Cache\Interfaces\CacheInterface;

/**
 * 分区注册表管理。
 *
 * 职责：
 * 1. 存储已注册表的配置清单（宿主 KV 持久化，缓存仅用于加速）
 * 2. 首次运行时扫描 information_schema 发现存量分区表，补充注册
 * 3. 提供清单给 PartitionManager::maintain() 遍历
 *
 * 设计原理：
 * - 不新增数据库表来存储注册信息（避免"DDL 管理 DDL"的递归）
 * - 注册信息本质上是编译时声明，非运行时数据
 * - 缓存丢失时通过 discoverExisting() 发现物理表，优先使用宿主提供的准确声明
 * - 缺少登记时仅按本表的真实时间边界和布局恢复，兜底策略永久保留
 *
 * PHP 7.2 兼容：不使用 typed properties / union types / named arguments。
 *
 * 线程安全说明（Swoole）：
 * - register() 只在 install.php 中调用（非请求生命周期），协程安全
 * - getAll() 在请求中读取缓存，协程间仅共享缓存连接，无写冲突
 */
class PartitionRegistry
{
    const CACHE_KEY = 'partition_registry_configs';

    /** 物理分区缓存与 DDL 失效代际；旧代数据由 TTL 回收。 */
    private const PHYSICAL_KEY = 'partition:physical:';

    public function readPhysicalPartitions(string $fullTable, callable $reader): array
    {
        $generation = (string)$this->cache->get(self::PHYSICAL_KEY . $fullTable . ':generation', '');
        $key = self::PHYSICAL_KEY . $fullTable . ':rows:' . $generation;
        $partitions = $this->cache->get($key);
        if (is_array($partitions)) return $partitions;

        $partitions = $reader();
        $this->cache->set($key, $partitions, 86400);
        return $partitions;
    }

    public function invalidatePhysicalPartitions(string $fullTable): void
    {
        // 读取与 DDL 可能并发；旧查询完成后只能写入旧代，不能覆盖新代。
        $this->cache->set(self::PHYSICAL_KEY . $fullTable . ':generation', bin2hex(random_bytes(8)));
    }

    public function invalidateAllPhysicalPartitions(): void
    {
        foreach ($this->getAll() as $config) {
            $this->invalidatePhysicalPartitions($this->db->prefix . $config->table);
        }
    }

    /** @var CacheInterface */
    private $cache;

    /** @var DatabaseInterface */
    private $db;

    /** @var PartitionDialectInterface */
    private $dialect;

    /** @var callable|null 冷发现时返回 array<string, PartitionConfig>；不在构造/普通读取执行 */
    private $declaredConfigProvider;

    /** @var callable|null 宿主持久配置读取，未保存时返回 null */
    private $configReader;

    /** @var callable|null 宿主持久配置写入，失败必须抛异常 */
    private $configWriter;

    /** @var string[] 整表独立主库的表名，不含按键分片节点 */
    private $shardTables;

    /**
     * @param CacheInterface                 $cache
     * @param DatabaseInterface              $db
     * @param PartitionDialectInterface|null $dialect 分区方言（null 时自动检测）
     * @param callable|null                 $declaredConfigProvider 宿主的被动声明来源
     * @param callable|null                 $configReader 读取持久化数组，缺失返回 null
     * @param callable|null                 $configWriter 写入持久化数组，失败抛异常
     * @param string[]                      $shardTables 整表独立主库的表名
     */
    public function __construct(
        CacheInterface $cache,
        DatabaseInterface $db,
        ?PartitionDialectInterface $dialect = null,
        ?callable $declaredConfigProvider = null,
        ?callable $configReader = null,
        ?callable $configWriter = null,
        array $shardTables = array()
    ) {
        if (($configReader === null) !== ($configWriter === null)) {
            throw new \InvalidArgumentException('Partition persistence requires both reader and writer');
        }
        $this->shardTables = $shardTables;
        $this->configReader = $configReader;
        $this->configWriter = $configWriter;
        $this->cache = $cache;
        $this->db = $db;
        $this->dialect = $dialect ?? PartitionDialectFactory::createFromConnection($db);
        $this->declaredConfigProvider = $declaredConfigProvider;
    }

    /**
     * 注册一张表的分区配置。
     * 由插件 install.php 或主程序启动时调用。
     * 幂等：同一 table 重复调用以后者为准。
     *
     * @param PartitionConfig $config
     * @return void
     */
    public function register(PartitionConfig $config)
    {
        $this->validateConfig($config, $config->table);
        $all = $this->loadAll(array($config->table => $config));
        $all[$config->table] = $config;
        $this->saveAll($all, $config->table);
        $this->invalidatePhysicalPartitions($this->db->prefix . $config->table);
    }

    /**
     * 获取所有已注册的分区配置。
     *
     * @return array<string, PartitionConfig> 以 table 名为键
     */
    public function getAll(): array
    {
        return $this->loadAll();
    }

    /**
     * 根据表名获取分区配置。
     *
     * @param string $table 纯表名
     * @return PartitionConfig|null
     */
    public function get(string $table)
    {
        $all = $this->loadAll();
        return isset($all[$table]) ? $all[$table] : null;
    }

    /**
     * 注销一张表的分区管理。
     * 由插件 uninstall.php 调用。
     *
     * @param string $table
     * @return void
     */
    public function unregister(string $table)
    {
        $this->invalidatePhysicalPartitions($this->db->prefix . $table);
        $all = $this->loadAll();
        if (isset($all[$table])) {
            unset($all[$table]);
            $this->saveAll($all, $table);
        } elseif ($this->configWriter !== null) {
            // 未迁移的旧缓存也必须响应显式注销。
            $cached = $this->cache->get(self::CACHE_KEY);
            if (is_array($cached) && isset($cached[$table])) {
                unset($cached[$table]);
                $this->cache->set(self::CACHE_KEY, $cached, 0);
            }
        }
    }

    /**
     * 从实际主库核验分区结构，按完整声明、持久登记或经验证的旧缓存恢复策略。
     * 逐表识别时间周期和子分区，只有完整核验后才允许保存。
     * $table 非 null 时只核验指定表，供单表维护使用。
     */
    public function discoverExisting(string $prefix, ?string $table = null): int
    {
        list($all, $unresolved, $count) = $this->inspectExisting($prefix, $table);
        if ($unresolved) {
            throw new \RuntimeException('Partition policy unresolved for ' . implode(', ', array_keys($unresolved)));
        }
        if ($count > 0) $this->saveAll($all, $table);
        return $count;
    }

    /**
     * 全量维护只消费本次核验过的 RANGE 表，避免重新读取未核验或已变更的登记。
     * @return array<string, PartitionConfig>
     */
    public function recoverForMaintenance(string $prefix, MaintenanceResult $result): array
    {
        list($all, $unresolved, $count, $discovered) = $this->inspectExisting($prefix);
        $result->skippedTables = array_keys($unresolved);
        if ($count > 0) $this->saveAll($all);
        return array_intersect_key($all, $discovered);
    }

    /**
     * 只读核验，供后台状态页和接管流程共用。缺策略的表不进入配置清单。
     * @param array<string, PartitionConfig>|null $candidates 非 null 时仅恢复已有策略，不生成默认策略。
     * @return array{0: array<string, PartitionConfig>, 1: array<string, array>, 2: int, 3: array<string, bool>}
     */
    public function inspectExisting(string $prefix, ?string $table = null, ?array $candidates = null): array
    {
        $unresolved = array();
        $provider = $this->declaredConfigProvider;
        $declared = $provider === null ? array() : $provider();
        $repairs = $table === null ? $declared : array_intersect_key($declared, array($table => true));
        $cacheRecovery = array();
        $all = $this->loadAll($repairs, true, $cacheRecovery);
        $known = $all + $declared;
        if ($candidates) $declared += array_diff_key($candidates, $known);
        $discovered = array();
        $scopes = array();
        if ($table !== null) {
            $scopes[$this->db->resolveShard($table)] = array($table);
        } else {
            $scopes[''] = array();
            foreach (array_keys($all + $declared + array_flip($this->shardTables)) as $name) {
                $shard = $this->db->resolveShard($name);
                if ($shard !== '') $scopes[$shard][] = $name;
            }
        }

        $count = 0;
        foreach ($scopes as $shard => $tables) {
            $excluded = array();
            if ($shard === '' && $table === null) {
                foreach ($scopes as $owner => $ownedTables) {
                    if ($owner !== '') $excluded = array_merge($excluded, $ownedTables);
                }
            }
            $pdo = $this->db->createFreshConnection('master', $shard);
            foreach ($this->readPartitionMetadata($pdo, $prefix, $tables, $excluded, $known, $candidates) as $row) {
                $fullName = $row['table_name'] ?? null;
                if (!is_string($fullName) || $fullName === '' || strncmp($fullName, $prefix, strlen($prefix)) !== 0) {
                    throw new \RuntimeException('Partition metadata has no valid prefixed table name');
                }
                $name = substr($fullName, strlen($prefix));
                if (!in_array($row['partition_method'] ?? '', array('RANGE', 'RANGE COLUMNS'), true)) {
                    if ($table === null && !isset($all[$name]) && !isset($declared[$name])) continue;
                    throw new \RuntimeException('Unsupported time-partition method for ' . $name . ': ' . (string)($row['partition_method'] ?? 'missing'));
                }
                if ($this->db->resolveShard($name) !== $shard) {
                    throw new \RuntimeException('Partition table is on an unexpected master: ' . $name);
                }
                $discovered[$name] = true;
                $config = $declared[$name] ?? $all[$name] ?? null;
                if (isset($declared[$name])) $this->validateConfig($config, $name);
                // 一次性恢复逐表隔离候选冲突。已有登记和常规维护仍严格核验。
                $candidate = isset($candidates[$name]) && !isset($known[$name]);
                $layout = $this->checkStructure($row, $config, $candidate);
                if ($candidate) {
                    $bounds = $row['bounds'] ?? [];
                    $onlyMax = $bounds === ['pmax' => 'MAXVALUE'] || array_values($bounds) === ['DEFAULT'];
                    if ($layout) {
                        $unresolved[$name] = $layout;
                        continue;
                    }
                    if (count($bounds) !== (int)$row['total_par']) {
                        $unresolved[$name] = ['reason' => 'incomplete', 'detail' => count($bounds) . '/' . $row['total_par']];
                        continue;
                    }
                    if (!$onlyMax) {
                        $period = $this->detectPeriod($bounds);
                        if ($period !== $config->period) {
                            if ($period === null) {
                                // 提供主库实际读到的边界样本，便于核查旧表命名和时区。
                                $samples = [];
                                foreach (array_slice($bounds, 0, 3, true) as $part => $raw) {
                                    $samples[] = $part . '=' . $raw;
                                }
                                $unresolved[$name] = ['reason' => 'bounds',
                                    'detail' => date_default_timezone_get() . ' / ' . $config->period . ' / ' . implode(', ', $samples)];
                            } else {
                                $unresolved[$name] = ['reason' => 'period', 'detail' => $period . ' ≠ ' . $config->period];
                            }
                            continue;
                        }
                    }
                }
                if ($config === null) {
                    if ($candidates !== null || $layout['period'] === null) {
                        $unresolved[$name] = $layout;
                        continue;
                    }
                    $config = new PartitionConfig($name, $layout['partition_column'], $layout['period'],
                        $layout['advance_count'], $layout['retention'], $layout['sub_partition'], $layout['sub_partitions']);
                }
                if (array_key_exists($name, $cacheRecovery) || !isset($all[$name]) || get_object_vars($all[$name]) !== get_object_vars($config)) {
                    $all[$name] = $config;
                    $count++;
                }
            }
        }
        // 只迁移实际发现的缓存候选，未核验的残缺 KV 不能被其他表的恢复覆盖。
        foreach ($cacheRecovery as $name => $config) {
            if (isset($discovered[$name])) continue;
            if ($config === null) throw new \RuntimeException('Cannot verify incomplete partition policy for ' . $name);
            unset($all[$name]);
        }
        return array($all, $unresolved, $count, $discovered);
    }

    /** 两种数据库返回同一结构合同；只读取当前 schema 的 RANGE 根表。 */
    private function readPartitionMetadata(\PDO $pdo, string $prefix, array $tables, array $excluded, array $known, ?array $candidates): array
    {
        $pattern = str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $prefix) . '%';
        $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $tableColumn = $driver === 'pgsql' ? 'c.relname' : 'p.TABLE_NAME';
        $filter = $tableColumn . ' LIKE ' . $pdo->quote($pattern);
        if ($tables) {
            $names = array();
            foreach ($tables as $name) $names[] = $pdo->quote($prefix . $name);
            $filter .= ' AND ' . $tableColumn . ' IN (' . implode(', ', $names) . ')';
        }
        if ($excluded) {
            // 整表绑定后的默认库同名旧副本不属于当前路由，实际归属节点仍须逐表核验。
            $names = array();
            foreach ($excluded as $name) $names[] = $pdo->quote($prefix . $name);
            $filter .= ' AND ' . $tableColumn . ' NOT IN (' . implode(', ', $names) . ')';
        }
        if ($driver === 'pgsql') {
            $rangeFilter = $tables ? '' : " AND pt.partstrat = 'r'";
            $sql = "SELECT c.relname AS table_name,
                        CASE pt.partstrat WHEN 'r' THEN 'RANGE' WHEN 'h' THEN 'HASH' WHEN 'l' THEN 'LIST' ELSE 'UNSUPPORTED' END AS partition_method,
                        a.attname AS partition_expression, t.typname AS partition_type,
                        CASE WHEN child.sub_parents = 0 THEN NULL
                             WHEN child.hash_parents = child.total_par THEN 'HASH'
                             ELSE 'UNSUPPORTED' END AS subpartition_method,
                        child.sub_expression AS subpartition_expression,
                        child.max_sub_expression AS max_subpartition_expression,
                        child.total_par, child.min_sub, child.max_sub
                    FROM pg_class c
                    JOIN pg_namespace ns ON ns.oid = c.relnamespace
                    JOIN pg_partitioned_table pt ON pt.partrelid = c.oid
                    LEFT JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum = pt.partattrs[0]
                        AND pt.partnatts = 1 AND pt.partexprs IS NULL
                    LEFT JOIN pg_type t ON t.oid = a.atttypid
                    LEFT JOIN LATERAL (
                        SELECT COUNT(*) AS total_par, COUNT(h.partrelid) AS sub_parents,
                            COUNT(*) FILTER (WHERE h.partstrat = 'h' AND h.partnatts = 1 AND h.partexprs IS NULL) AS hash_parents,
                            MIN(ha.attname) AS sub_expression, MAX(ha.attname) AS max_sub_expression,
                            MIN((SELECT COUNT(*) FROM pg_inherits sub WHERE sub.inhparent = i.inhrelid)) AS min_sub,
                            MAX((SELECT COUNT(*) FROM pg_inherits sub WHERE sub.inhparent = i.inhrelid)) AS max_sub
                        FROM pg_inherits i
                        LEFT JOIN pg_partitioned_table h ON h.partrelid = i.inhrelid
                        LEFT JOIN pg_attribute ha ON ha.attrelid = h.partrelid AND ha.attnum = h.partattrs[0]
                        WHERE i.inhparent = c.oid
                    ) child ON true
                    WHERE ns.nspname = current_schema() AND c.relispartition = false
                        {$rangeFilter} AND {$filter}";
        } elseif ($driver === 'mysql') {
            $rangeFilter = $tables ? '' : " AND p.PARTITION_METHOD IN ('RANGE', 'RANGE COLUMNS')";
            $sql = "SELECT p.TABLE_NAME, p.PARTITION_METHOD, p.PARTITION_EXPRESSION,
                        col.DATA_TYPE AS partition_type, p.SUBPARTITION_METHOD, p.SUBPARTITION_EXPRESSION,
                        p.SUBPARTITION_EXPRESSION AS max_subpartition_expression,
                        COUNT(DISTINCT p.PARTITION_NAME) AS total_par,
                        SUM(CASE WHEN p.SUBPARTITION_NAME IS NOT NULL THEN 1 ELSE 0 END) AS total_sub
                    FROM information_schema.PARTITIONS p
                    LEFT JOIN information_schema.COLUMNS col ON col.TABLE_SCHEMA = p.TABLE_SCHEMA
                        AND col.TABLE_NAME = p.TABLE_NAME
                        AND col.COLUMN_NAME = REPLACE(p.PARTITION_EXPRESSION, '`', '')
                    WHERE p.TABLE_SCHEMA = DATABASE() AND {$filter}
                        AND p.PARTITION_METHOD IS NOT NULL
                        {$rangeFilter}
                    GROUP BY p.TABLE_NAME, p.PARTITION_METHOD, p.PARTITION_EXPRESSION,
                        col.DATA_TYPE, p.SUBPARTITION_METHOD, p.SUBPARTITION_EXPRESSION";
        } else {
            throw new \RuntimeException('Unsupported partition database driver: ' . $driver);
        }
        $rows = $pdo->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
        // 仅对缺少策略且有时间边界的表批量读取父分区，避免逐表查询和 HASH 重复行。
        $missing = array();
        foreach ($rows as $i => $row) {
            $full = $row['table_name'] ?? null;
            if (is_string($full) && ((int)($row['total_par'] ?? 0) > 1 || isset($candidates[substr($full, strlen($prefix))]))
                && !isset($known[substr($full, strlen($prefix))])
                && in_array($row['partition_type'] ?? '', array('int', 'bigint', 'int4', 'int8'), true)) {
                $missing[$full] = $i;
            }
        }
        if (!$missing) return $rows;
        $names = implode(', ', array_map(array($pdo, 'quote'), array_keys($missing)));
        if ($driver === 'mysql') {
            $sql = "SELECT DISTINCT p.TABLE_NAME, p.PARTITION_NAME, p.PARTITION_DESCRIPTION
                    FROM information_schema.PARTITIONS p
                    WHERE p.TABLE_SCHEMA = DATABASE() AND p.TABLE_NAME IN ({$names})";
        } else {
            $sql = "SELECT c.relname AS table_name, part.relname AS partition_name,
                        pg_get_expr(part.relpartbound, part.oid) AS partition_description
                    FROM pg_class c JOIN pg_namespace ns ON ns.oid = c.relnamespace
                    JOIN pg_inherits i ON i.inhparent = c.oid
                    JOIN pg_class part ON part.oid = i.inhrelid
                    WHERE ns.nspname = current_schema() AND c.relname IN ({$names})";
        }
        foreach ($pdo->query($sql)->fetchAll(\PDO::FETCH_ASSOC) as $part) {
            $full = $part['table_name'] ?? null;
            if (!isset($missing[$full])) continue;
            $rows[$missing[$full]]['bounds'][$part['partition_name']] = $part['partition_description'];
        }
        return $rows;
    }

    /** 当前维护器只支持整数 Unix 秒单列 RANGE 与可选的单列 HASH 子分区。 */
    private function checkStructure(array $row, ?PartitionConfig $config, bool $candidate = false): array
    {
        $column = trim((string)($row['partition_expression'] ?? ''), '`');
        $subColumn = trim((string)($row['subpartition_expression'] ?? ''), '`');
        $hasSub = !empty($row['subpartition_method']);
        $parents = (int)($row['total_par'] ?? 0);
        $minimum = isset($row['min_sub']) ? (int)$row['min_sub'] : null;
        $maximum = isset($row['max_sub']) ? (int)$row['max_sub'] : null;
        if (isset($row['total_sub']) && $parents > 0) {
            $total = (int)$row['total_sub'];
            $minimum = $total % $parents === 0 ? intdiv($total, $parents) : -1;
            $maximum = $minimum;
        }
        $supported = in_array($row['partition_type'] ?? '', array('int', 'bigint', 'int4', 'int8'), true)
            && preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $column)
            && (!$hasSub || ($row['subpartition_method'] === 'HASH'
                && preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $subColumn)
                && ($row['max_subpartition_expression'] ?? '') === $row['subpartition_expression']
                && $minimum > 0 && $minimum === $maximum));
        if ($config === null) {
            $period = null;
            $bounds = $row['bounds'] ?? array();
            if ($supported && $parents > 1 && count($bounds) === $parents) {
                $period = $this->detectPeriod($bounds);
            }
            return array(
                'partition_column' => $column,
                'sub_partition' => $hasSub ? $subColumn : null,
                'sub_method' => $row['subpartition_method'] ?? null,
                'sub_partitions' => !$hasSub ? 0 : ($minimum === $maximum && $minimum > 0 ? $minimum : null),
                'period' => $period,
                'advance_count' => $supported ? PartitionConfig::DEFAULT_ADVANCE_COUNT : null,
                'retention' => $supported ? PartitionConfig::DEFAULT_RETENTION : null,
            );
        }
        if (!$supported || $column !== $config->partitionColumn
            || ($hasSub ? $subColumn : null) !== $config->subPartitionColumn
            || ($hasSub ? $minimum : 0) !== $config->subPartitions) {
            if ($candidate) return ['reason' => 'layout'];
            throw new \RuntimeException('Physical partition layout disagrees with policy for ' . $config->table
                . ': column=' . $column . ', subcolumn=' . $subColumn . ', subcount=' . (string)$minimum);
        }
        return array();
    }

    /** 逐个核对本表的分区名与上界。没有证据或存在冲突时不指定周期。 */
    private function detectPeriod(array $bounds): ?string
    {
        $period = null;
        $hasMax = false;
        $legacyYear = null;
        $legacyQuarters = 0;
        $firstStandard = PHP_INT_MAX;
        foreach ($bounds as $name => $raw) {
            // MySQL 重组 pmax。PG 仅 DEFAULT 可让出新范围，显式 TO (MAXVALUE) 会与新分区重叠。
            if (($raw === 'MAXVALUE' && $name === 'pmax') || $raw === 'DEFAULT') {
                $hasMax = true;
                continue;
            }
            if (!is_string($name) || $raw === null) return null;
            $raw = PartitionPeriod::normalizePartitionDescription((string)$raw);
            if (!ctype_digit($raw) || $raw <= 0 || $raw > 253402300799
                || !preg_match('/(?:^|_)(p[0-9]{4}(Q[1-4]|[0-9]{2}))$/D', $name, $match)) {
                return null;
            }
            $boundary = (int)$raw;
            $candidate = $match[2][0] === 'Q' ? PartitionPeriod::Quarter : PartitionPeriod::Month;
            if ($period !== null && $period !== $candidate) return null;
            $period = $candidate;
            if (PartitionPeriod::nextBoundary($boundary - 1, $candidate) === $boundary
                && PartitionPeriod::formatName($boundary, $candidate) === $match[1]) {
                $firstStandard = min($firstStandard, $boundary);
                continue;
            }

            // 旧版 MySQL 安装脚本按数据所属季度命名，整年四个上界相对下一季首日
            // 分别偏移 +1、0、-1、0 天。只接收完整的历史前缀，后续边界仍按现行规则核验。
            if (($bounds['pmax'] ?? null) !== 'MAXVALUE' || $name !== $match[1]
                || $candidate !== PartitionPeriod::Quarter) return null;
            $year = (int)substr($name, 1, 4);
            if ($legacyYear !== null && $legacyYear !== $year) return null;
            $legacyYear = $year;
            $quarter = (int)$match[2][1];
            $day = [1 => 2, 2 => 1, 3 => 0, 4 => 1][$quarter];
            if ($boundary !== mktime(0, 0, 0, $quarter * 3 + 1, $day, $year)) return null;
            ++$legacyQuarters;
        }
        if ($legacyYear !== null && ($legacyQuarters !== 4
            || $firstStandard <= mktime(0, 0, 0, 1, 1, $legacyYear + 1))) return null;
        return $hasMax ? $period : null;
    }

    /** 外部声明、缓存和 KV 在进入内部维护前统一校验，不补齐缺失政策。 */
    private function validateConfig(PartitionConfig $config, string $table): void
    {
        if ($table === '' || $config->table !== $table || $config->partitionColumn === ''
            || !in_array($config->period, array('quarter', 'month'), true)
            || $config->advanceCount < 1 || $config->retention < 0 || $config->subPartitions < 0
            || $config->subPartitionColumn === ''
            || (($config->subPartitionColumn === null) !== ($config->subPartitions === 0))) {
            throw new \RuntimeException('Invalid partition policy for ' . $table);
        }
    }

    /**
     * 宿主 KV 按表优先；仅冷发现接收 KV 尚未包含的完整缓存策略。
     *
     * @return array<string, PartitionConfig>
     */
    private function loadAll(array $declarations = array(), bool $recoverCache = false, &$cacheRecovery = null): array
    {
        $cached = $this->configReader === null || $recoverCache ? $this->cache->get(self::CACHE_KEY) : null;
        $cached = is_array($cached) ? $cached : array();
        $data = $cached;
        $cacheRecovery = array();
        if ($this->configReader !== null) {
            $stored = ($this->configReader)();
            if ($stored !== null && !is_array($stored)) {
                throw new \RuntimeException('Invalid persisted partition registry');
            }
            // KV 尚未初始化和空登记遵循同一规则，旧缓存必须先核验物理表。
            $data = $stored ?? array();
            if ($recoverCache) {
                $cacheRecovery = array_diff_key($cached, $data);
                $data += $cacheRecovery;
            }
        }
        // 完整登记只做类型恢复；缺字段不再用默认值冒充原政策。
        foreach ($data as $table => $config) {
            $cacheCandidate = array_key_exists($table, $cacheRecovery);
            try {
                if (is_array($config)) {
                    foreach (array('table', 'partitionColumn', 'period', 'advanceCount', 'retention', 'subPartitionColumn', 'subPartitions') as $field) {
                        if (!array_key_exists($field, $config)) {
                            if (isset($declarations[$table])) {
                                // 只允许完整的明确声明修复残缺旧记录，随后仍须核验物理结构。
                                $config = $declarations[$table];
                                if ($recoverCache && !$cacheCandidate) $cacheRecovery[$table] = null;
                                break;
                            }
                            throw new \RuntimeException('Incomplete stored partition policy for ' . $table . ': ' . $field);
                        }
                    }
                    if (is_array($config)) {
                        $config = new PartitionConfig($config['table'], $config['partitionColumn'], $config['period'],
                            $config['advanceCount'], $config['retention'], $config['subPartitionColumn'], $config['subPartitions']);
                    }
                }
                if (!$config instanceof PartitionConfig) {
                    throw new \RuntimeException('Invalid stored partition policy for ' . $table);
                }
                $this->validateConfig($config, $table);
                $data[$table] = $config;
            } catch (\Throwable $e) {
                if (!$cacheCandidate) throw $e;
                unset($data[$table], $cacheRecovery[$table]);
            }
        }
        return $data;
    }

    /**
     * 先持久化到宿主 KV，再发布缓存。
     *
     * @param array<string, PartitionConfig> $configs
     * @return void
     */
    private function saveAll(array $configs, ?string $tableChanged = null)
    {
        if ($this->configWriter !== null) {
            $data = array();
            foreach ($configs as $table => $config) {
                $data[$table] = is_array($config) ? $config : get_object_vars($config);
            }
            // 写入失败不得发布仅存在于缓存的结构策略。
            ($this->configWriter)($data);
            // 单表操作不能抹去其他表尚待核验的旧缓存，也不能将其写入 KV。
            if ($tableChanged !== null) {
                $cached = $this->cache->get(self::CACHE_KEY);
                if (is_array($cached)) {
                    unset($cached[$tableChanged]);
                    $configs += $cached;
                }
            }
        }
        // 缓存允许丢失；宿主从 KV 恢复完整策略。
        $this->cache->set(self::CACHE_KEY, $configs, 0);
    }
}
