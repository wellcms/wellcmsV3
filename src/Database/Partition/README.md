# Framework\Database\Partition — 数据库分区管理器

**命名空间**: `Framework\Database\Partition`  
**物理路径**: `src/Database/Partition/`  
**PHP 兼容**: 7.2+（不使用 typed properties / union types / named arguments）  
**运行模式**: FPM + Swoole 双模式

---

## 概述

PartitionManager 是一个轻量级的 MySQL RANGE 分区生命周期管理工具。它解决的核心问题：

- 分区定义在 `install.php` 中写死（如 `p2026Q1`–`p2026Q4`），但分区维护是运行时需求
- 没有自动机制创建未来的分区（如 `p2027Q1`、`p2027Q2`）
- 没有自动机制清理过期分区（数据归档）
- 每个插件各自实现分区维护逻辑，产生重复代码

PartitionManager 维护已登记并通过物理核验的 RANGE 分区表。插件通过 `register()` 提交策略。

---

## 架构

```
┌─────────────────────────────────────────────────────────┐
│  install.php / uninstall.php                            │
│    $pm->register() / $pm->unregister()                  │
└──────────────────────┬──────────────────────────────────┘
                       │
┌──────────────────────▼──────────────────────────────────┐
│  PartitionRegistry                                      │
│  注册表管理（KV 持久化 + 主库物理发现）    │
└──────────────────────┬──────────────────────────────────┘
                       │
┌──────────────────────▼──────────────────────────────────┐
│  PartitionManager                                       │
│  maintain() — 全量维护                                  │
│  maintainOne() — 单表维护                               │
│  maintainIfNeeded() — 请求驱动惰性检查（双模式）         │
└──────┬─────────────────────────────────────────┬────────┘
       │                                         │
       ▼                                         ▼
  CREATE/ADD/DROP                            Scheduler Job
  (专用连接 + Redis 锁)                     (异步投递 + 自循环)
```

---

## 快速开始

### 1. 在 install.php 中注册分区表

```php
<?php

declare(strict_types=1);

use Framework\Database\Partition\PartitionManager;
use Framework\Database\Partition\PartitionConfig;

// 建表逻辑保持不变（含 PARTITION BY RANGE ...）
// ...

// 建表后追加注册（PHP 7.2 位置参数）
$pm = $this->container->get(PartitionManager::class);

$pm->register(new PartitionConfig(
    'forum_thread',    // 纯表名，不含前缀
    'created_at',      // 分区列
    'quarter',         // 周期：quarter 或 month
    4,                 // advanceCount：预创建 4 个季度
    8                  // retention：保留 8 个季度
));
```

### 2. 在 uninstall.php 中注销

```php
$pm = $this->container->get(PartitionManager::class);
$pm->unregister('forum_thread');
```

### 3. 查看状态和恢复策略

插件在安装或升级时调用 `register(new PartitionConfig(...))`，需要退出管理时调用 `unregister()`。日常状态查询和维护不读取插件清单，也不执行插件脚本来恢复策略。插件可以直接构造配置，无需增加 JSON 字段。已有安装脚本可继续使用自己的配置。

WellCMS 优先使用每张表的完整 KV 登记，缺失时核验同表旧缓存。两者都没有时，按所属主库批量读取缺少策略的表，逐表核验整数分区列、可选 HASH 子分区列和数量。每个有效分区的名称和时间上界必须同时符合相同周期，例如 `p202602` 对应 2026 年 2 月 1 日，`p2026Q2` 对应 2026 年 4 月 1 日。旧版 MySQL 安装脚本按数据所属季度命名。对于同年 Q1 至 Q4 齐全、上界与历史脚本一致（相对下一季度首日依次偏移 +1、0、-1、0 天）的表，允许后续分区改用上界命名。以北京时间为例，旧 `p2026Q4` 上界为 2027-01-01，新 `p2027Q2` 上界为 2027-04-01，后者覆盖 2027 年第一季度。无需补建 `p2027Q1`。识别按 PHP 维护时区核验，不移动现有边界，不改名。Web 与 CLI 时区应一致。

MySQL 需有可重组的 `pmax`，PostgreSQL 需有 `DEFAULT`。显式延伸至 MAXVALUE 的 PostgreSQL 子表不能直接拆分。

只有通过上述检查的表才按识别出的月或季度采用预建 4 期、永久保留（0）的兜底策略。已登记的预建数和保留期保持原值。只有 `pmax` 时无法确定周期，页面显示待处理及预建和保留的候选值，实际维护会跳过该表。可通过原有安装或升级入口为该表明确登记策略。

| 入口 | 行为 |
|---|---|
| 后台 `GET /admin/PartitionStatus` | 只读展示各表的布局与策略，待处理的表单独提示 |
| 全量维护、每日任务、CLI 全量预览 | 持久化已核验的策略，无法确认的表在 `skippedTables` 中报告 |
| 指定表维护、显式接管 | 核验范围内仍有无法确定的策略时返回失败，不执行 DDL |

全量扫描覆盖默认主库和数据库配置中的整表独立主库，排除按键分片的节点名。单表维护通过 `resolveShard()` 定位。固定 HASH 根表不参与时间维护。已登记策略与真实整数分区列或 HASH 布局冲突、主库查询失败、恢复时 KV 写入失败均阻止当次维护。预览可以持久化核验通过的旧缓存，不执行 DDL。

DDL 方言、会话超时、未来边界、正保留期清理及物理缓存代际失效保持原流程；`retention=0` 不清理过期分区。单表维护获取全局锁失败时不建连接、不执行 DDL，返回原 `MaintenanceResult` 的 `errors=1`，使 CLI 非零退出、安装不误报初始化完成；成功路径不变。全量维护的原锁忙跳过语义不改。原300秒锁租约没有续期，本扩展不证明长批次并发或卸载排空已经安全；FPM/Swoole、MySQL/PG 的实际运行仍需对应环境验收。

#### 线上站点一次性补登记

在站点根目录部署同版本代码并更新编译缓存。保留旧分区缓存，先备份数据库和配置。若有常驻进程，加载新代码后再操作。

1. 后台打开 `admin/PartitionStatus`，点击“预览缺失策略”。仅此恢复流程会读取已安装插件（含已停用插件）已有的 `config.json` 中的 `partitions`。无需给插件增加字段。已有完整 KV 优先，其次是经核验的旧缓存。没有原始策略的表不会在这一步写入默认值。
2. 逐表核对分区列、周期、HASH 列和数量、预创建数与保留期。仅有 MySQL `pmax` 或 PostgreSQL `DEFAULT` 时可使用原策略。插件候选策略与分区列、子分区或时间边界不符时，仅跳过该表。预览逐表显示原因。周期冲突按实际周期、声明周期的顺序展示，无法核对时显示当前时区、声明周期与最多三个边界样本。主库查询失败、已有登记结构异常仍会中止操作。正保留期可能在下一次定时或手动维护时删除过期分区。
3. 点击“确认补登记”。系统取得维护锁，重新核验预览结果，在设置写锁内仅合并缺失登记并回读。操作不执行分区 DDL。若提交失败，先重新预览并查看日志。已有登记不会被覆盖，包括之前已保存的兜底策略。
4. 返回状态页核对。若只有兜底分区且缺少原始策略，需从站点备份或插件原有登记逻辑确认该表的策略。重复执行维护无法推断月或季度。

也可用 CLI。第一条仅预览，第二条以运行时重新生成的计划为准。

```bash
php bin/restore-partition-policies
php bin/restore-partition-policies --apply
```

全量维护的 `PartitionMaintain completed` 日志中，`trigger` 标识执行入口。后台手动维护和预览为 `admin`，任务执行为 `scheduler`，直接惰性维护为 `lazy`，命令行默认为 `cli`。`dry_run` 为 true 表示创建和删除数量是预览值。`tables_scanned` 统计进入逐表维护的表，`skipped_tables` 列出因策略未确认而跳过的表，无此类表时为空数组。

### 4. 迁移存量系统

```bash
# 审计模式（审查 SQL，不改库）
php bin/migrate-partitions-prod --audit

# 执行模式（低峰期运行）
php bin/migrate-partitions-prod --execute

# 验证模式
php bin/migrate-partitions-prod --verify
```

---

## API 参考

### PartitionConfig

分区配置值对象。所有属性构造后只读。

```php
$config = new PartitionConfig(
    string $table,               // 纯表名，不含前缀（如 'forum_thread'）
    string $partitionColumn,     // 分区列（如 'created_at'）
    string $period = 'quarter',  // 周期：PartitionPeriod::Quarter / Month
    int $advanceCount = 4,       // 预创建分区数
    int $retention = 0,          // 保留周期数（0 永不清除）
    string $subPartitionColumn = null,  // 子分区列（如 'thread_id'）
    int $subPartitions = 0       // 子分区数
);
```

### PartitionPeriod

周期计算工具（final class + const，PHP 7.2 兼容枚举）。

| 方法 | 说明 |
|------|------|
| `PartitionPeriod::nextBoundary(int $ts, string $period): int` | 计算下一个边界时间戳 |
| `PartitionPeriod::ago(int $ts, string $period, int $count): int` | 计算 N 个周期前的时间戳 |
| `PartitionPeriod::formatName(int $ts, string $period): string` | 格式化分区名（如 `p2026Q1`） |

### PartitionRegistry

分区注册表管理。

| 方法 | 说明 |
|------|------|
| `register(PartitionConfig $config)` | 注册一张表的分区配置 |
| `unregister(string $table)` | 注销一张表 |
| `getAll(): array` | 获取所有注册配置 |
| `get(string $table): ?PartitionConfig` | 获取单表配置 |
| `inspectExisting(string $prefix, ?string $table = null): array` | 只读返回配置、未登记的物理结构、待更新数量和已发现表集合 |
| `discoverExisting(string $prefix, ?string $table = null): int` | 核验通过后接管存量表 |

### PartitionManager

核心分区管理服务。

| 方法 | 说明 | 安全机制 |
|------|------|---------|
| `maintain(bool $dryRun = false, ?string $trigger = null): MaintenanceResult` | 全量维护：创建未来分区 + 删除过期分区 | Redis 锁 + 专用连接 |
| `maintainOne(string $table, bool $dryRun = false): MaintenanceResult` | 单表维护 | 同上 |
| `maintainIfNeeded(): bool` | 请求驱动惰性检查（FPM 直接 DDL / Swoole 投递任务） | 三级短路 + Redis 锁 |
| `register(PartitionConfig $config)` | 委托给 Registry | — |
| `unregister(string $table)` | 委托给 Registry | — |
| `adoptExistingTables(): int` | 扫描 information_schema 接管存量表 | 幂等 |
| `getStatus(bool $inspect = false): array` | 默认读取登记，传 true 时同时展示未登记表，未知字段为 null | 无登记写入 |

### MaintenanceResult

维护操作结果值对象。

| 属性 | 类型 | 说明 |
|------|------|------|
| `$skippedTables` | string[] | 全量维护跳过的未登记表 |
| `$tablesScanned` | `int` | 检查的表数 |
| `$partitionsCreated` | `int` | 新增分区数 |
| `$partitionsDropped` | `int` | 删除分区数 |
| `$errors` | `int` | 错误数 |
| `$errorDetails` | `array` | 错误详情（含 SQL 和异常消息） |
| `$executionMs` | `float` | 执行耗时（毫秒） |
| `$trigger` | `string` | 触发方式（scheduler/admin/cli/lazy） |

---

## 分区维护调度

普通 Web 请求没有调用 maintainIfNeeded()。站点访问量不能保证分区按时维护。后台提示依据有效期 24 小时的缓存记录，清缓存后也可能出现。请同时核对任务日志及执行结果。

无 Scheduler 时，先在项目根目录运行 php bin/partition --dry-run，核对待删除分区及保留策略。确认后可配置每日计划任务，将下例中的目录和 PHP 路径替换为实际部署路径，并监控退出状态。

~~~cron
0 3 * * * cd /srv/wellcms && /usr/bin/php bin/partition
~~~

| 层级 | 触发方式 | 依赖 | 适用场景 |
|------|---------|------|---------|
| L1 | `maintainIfNeeded()` 请求驱动惰性检查 | 需显式接入 | 默认未启用 |
| L2 | 后台管理 `POST /admin/PostPartitionMaintain` | 无 | 所有部署模式 |
| L3a | `PartitionMaintainJob` Scheduler 定时（推荐） | Scheduler daemon | Supervisor 托管的正式部署 |
| L3b | `php bin/partition` 系统 crontab | 系统 crontab | 无 Scheduler 的 VPS |

后台正式维护成功后尝试启动次日任务，预览不会启动。后台与调度进程应使用相同的 PHP 时区。两者按次日 03:00 的目标日期生成 `job:partition:maintain:daily:YYYYMMDD`。升级前已入队的旧键不会改写，队列已有次日任务时可等待其执行，无需再次手动启动。

定时任务先投递次日任务，再执行本次维护。维护失败或续排未确认都会触发本次重试，最多两次。同一目标日已入队的任务会复用。`PartitionMaintainJob completed` 的 `success` 同时反映维护和续排结果，`next_scheduled_at` 是计划时间，须结合 `next_dispatch_outcome` 和 `next_task_id` 判断是否投递成功。若投递持续失败且重试耗尽，待调度服务恢复后在后台执行一次正式维护重启调度。

建议选择一种定时维护方式，避免重复调度。

---

## PHP 7.2 兼容说明

- 不使用 typed properties（`public int $x`）→ 使用 `/** @var int */` PHPDoc
- 不使用 union types（`?string` 可用，PHP 7.1+）→ `string $x = null`
- 不使用 named arguments → 全部使用位置参数
- 不使用 `?->` nullsafe 运算符 → 使用 `isset()` 或三元
- 不使用 match expression → 使用 `if/else` 或 `switch`
- PartitionPeriod 用 `final class + const` 模拟枚举

---

## Swoole 兼容说明

| 维度 | FPM | Swoole |
|------|-----|--------|
| 连接管理 | 短连接 PDO | 连接池，DDL 需 `createFreshConnection()` 钉住专用连接 |
| L1 惰性检查 | 请求中直接执行 `maintain()` | 仅投递 `PartitionMaintainJob` 到 Scheduler |
| 锁机制 | Redis 锁 | Redis 锁（与 FPM 共享） |
| StatefulTrait | 不需要 | 不需要（PartitionManager 是全局单例） |

---

## 用例

### 用例 1：插件注册分区表

```php
// RANGE 分区（季度，按 created_at）
$pm->register(new PartitionConfig('my_table', 'created_at', 'quarter', 4, 8));

// RANGE + HASH 子分区
$pm->register(new PartitionConfig(
    'my_table', 'created_at', 'quarter', 4, 8, 'user_id', 8
));

// 月度分区
$pm->register(new PartitionConfig('stats_log', 'created_at', 'month', 12, 24));
```

### 用例 2：存量系统迁移

```bash
# 1. 审查迁移计划
php bin/migrate-partitions-prod --audit

# 2. DBA 确认后执行
php bin/migrate-partitions-prod --execute

# 3. 验证结果
php bin/migrate-partitions-prod --verify
```

### 用例 3：手动维护

```bash
# 全量维护
php bin/partition

# 预览
php bin/partition --dry-run

# 单表
php bin/partition --table=forum_thread
```

### 用例 4：管理员后台

访问 `/admin/PartitionStatus` 查看分区状态，点击"执行维护"按钮。

---

## DDL 安全策略

1. **Redis 分布式锁**：所有 DDL 前通过 `CacheInterface::lock()` 获取锁，防并发
2. **专用连接**：通过 `createFreshConnection()` 获取钉住的 PDO 连接，避免连接池导致 `GET_LOCK` 失效
3. **DDL 超时**：`SET SESSION lock_wait_timeout = 10`
4. **熔断**：单张表 DDL 连续失败 3 次跳过，不阻塞全量维护
5. **MDL 风险**：REORGANIZE pmax 持有元数据锁，建议低峰期执行

---

## 参考实现

- `plugins/well_forum/install.php` — 17 张分区表的注册示例
- `bin/migrate-partitions-prod` — 存量系统迁移脚本
- `app/Jobs/PartitionMaintainJob.php` — 单任务自循环 Job 模式

### 分区策略修复后的部署

持久登记位于 `setting.partition_registry_configs`。KV 缺失和空数组均按空登记处理。单表操作保留其他表尚未核验的缓存，但不会将其写入 KV。注销会清除对应的缓存候选。没有变更时，维护不会重写 KV。

存量站点上线前应核对现有登记的正保留期，特别是历史版本曾经推断的策略。核心不再用插件清单覆盖 KV。需要更正时通过明确的业务注册或插件升级入口更新。论坛升级脚本会重新登记 17 张表的永久保留策略。Identity 与 Nano Relay 的安装和升级复用生命周期已载入的策略。部署时按原发布流程重建编译清单并重载常驻 Worker。

### 准确恢复回归测试

`tests/Database/Partition/PartitionRecoveryContractTest.php` 覆盖状态只读、缺策略、结构冲突、缓存恢复、KV 失败和每日任务续排。`PluginPartitionDeclarationContractTest.php` 核对安装策略与实际结构，并在模拟站点清单损坏时验证核心运行期独立性。

`PartitionRecoveryDatabaseIntegrationTest.php` 只允许连接数据目录位于指定 `/tmp/wellcms-partition-db-*` 根内的独立测试实例，默认验证MySQL和PostgreSQL；`WELLCMS_PARTITION_TEST_DRIVERS=mysql` 可单独运行旧MySQL兼容测试。测试创建随机库/schema并只清理自身夹具，不读取站点数据库配置。

MySQL分支最低兼容5.5.6，使用PARTITIONS/COLUMNS和常规JOIN、GROUP BY、CASE聚合，不使用CTE、窗口函数、JSON或8.0数据字典。PostgreSQL分支使用自身目录查询，二者不混用语法。
