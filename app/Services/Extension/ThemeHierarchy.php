<?php

declare(strict_types=1);

namespace App\Services\Extension;

final class ThemeHierarchy
{
    private const DIRECTORY_PATTERN = '/^[A-Za-z0-9_][A-Za-z0-9_-]{0,63}$/D';

    public static function active(array $setting): string
    {
        // 显式空值表示恢复默认模板，不能重新激活旧主题。
        $dir = $setting['config']['theme'] ?? $setting['themes']['theme'] ?? '';
        return is_string($dir) && preg_match(self::DIRECTORY_PATTERN, $dir) ? $dir : '';
    }

    /** 模板按优先级查找，语言包按相反顺序覆盖。 */
    public static function directories(array $setting, string $path): array
    {
        $active = self::active($setting);
        if ($active === '') return [];

        $dirs = [];
        if (($setting['themes']['theme'] ?? $active) === $active) {
            $children = $setting['theme_children'] ?? $setting['themes']['children'] ?? [];
            foreach ((array)$children as $child) {
                $dir = $child['theme'] ?? $child['dir'] ?? '';
                if (is_string($dir) && preg_match(self::DIRECTORY_PATTERN, $dir)) {
                    $dirs[$dir] = (int)($child['date'] ?? 0);
                }
            }
            arsort($dirs, SORT_NUMERIC);
        }
        $dirs[$active] = 0;

        // 已安装子主题可直接作为当前主题。按声明顺序回退，避免循环依赖。
        $queue = array_keys($dirs);
        for ($i = 0; $i < count($queue); ++$i) {
            $file = $path . $queue[$i] . '/config.json';
            if (!is_file($file)) continue;
            $config = json_decode((string)file_get_contents($file), true);
            foreach ((array)($config['dependencies_theme'] ?? []) as $key => $value) {
                $parent = is_int($key) ? $value : $key;
                if (!is_string($parent) || !preg_match(self::DIRECTORY_PATTERN, $parent) || isset($dirs[$parent])) continue;
                $dirs[$parent] = 0;
                $queue[] = $parent;
            }
        }
        return $queue;
    }
}
