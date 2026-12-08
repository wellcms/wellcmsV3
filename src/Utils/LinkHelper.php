<?php

declare(strict_types=1);
/*
 * Copyright (C) www.wellcms.com
 */

namespace Framework\Utils;

/**
 * 高性能链接压缩与签名
 */
class LinkHelper {
    private /** @var string */
    static $chars = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';

    // 转为 62 进制
    public static function encode62(int $num): string {
        $res = '';
        while ($num > 0) {
            $res = self::$chars[$num % 62] . $res;
            $num = intdiv($num, 62);
        }
        return $res ?: '0';
    }

    // 62 进制转回非负整数；非法字符或超出 PHP 整数范围时返回 -1。
    public static function decode62(string $str): int {
        $res = 0;
        $len = strlen($str);
        for ($i = 0; $i < $len; $i++) {
            $digit = strpos(self::$chars, $str[$i]);
            if ($digit === false || $res > intdiv(PHP_INT_MAX - $digit, 62)) return -1;
            $res = $res * 62 + $digit;
        }
        return $res;
    }

    // 生成带签名的短 Slug
    public static function makeSlug(int $id, int $ts, string $salt): string {
        $id62 = self::encode62($id);
        $ts62 = self::encode62($ts);
        // 签名不需要太长，6位 md5 截断足以防御 99.999% 的篡改尝试
        $sign = substr(hash_hmac('md5', $id . $ts, $salt), 0, 6);
        return "{$id62}-{$ts62}-{$sign}";
    }

    /**
     * 解析 Slug 并验证签名
     * @return array [id, created_at] 验证失败返回空数组
     */
    public static function parseSlug(string $slug, string $salt): array {
        // 只校验调用方交入的签名定位，不参与 XML/TXT 等 SEO 文件的路由判断。
        if (preg_match('/\A[0-9A-Za-z]{1,11}-[0-9A-Za-z]{1,11}-[0-9a-f]{6}\z/', $slug) !== 1) return [];
        $parts = explode('-', $slug);

        $id = self::decode62($parts[0]);
        $ts = self::decode62($parts[1]);
        if ($id < 0 || $ts < 0) return [];
        $sign = $parts[2];

        // 重新计算签名验证
        $expectedSign = substr(hash_hmac('md5', $id . $ts, $salt), 0, 6);

        if ($sign !== $expectedSign) {
            return [];
        }

        return ['id' => $id, 'created_at' => $ts];
    }
}
