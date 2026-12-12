<?php

namespace nova;

use Phar;
use FilesystemIterator;
use ZipArchive;

/**
 * tinyphp Windows 运行时资源解析。
 *
 * tinyphp 是独立构件库（NovaPHPOrg/tinyphp），本仓库不再随源码保存。
 * 需要 Windows 构件时按优先级解析：
 *
 * 1. 本地 src/win/tinyphp 目录（开发机已有，直接用）；
 * 2. .cache/tinyphp.zip 缓存；
 * 3. 从构件库 GitHub Release 下载并写入缓存。
 */
class Tinyphp
{
    private const REPO = 'NovaPHPOrg/tinyphp';

    private const DOWNLOAD_URL = 'https://github.com/' . self::REPO . '/releases/latest/download/tinyphp.zip';

    /**
     * 返回 tinyphp.zip 路径（顶层前缀 tinyphp/）。全部来源都不可用时返回 null。
     */
    public static function resolveZip(): ?string
    {
        $dir = self::toolRoot() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'win' . DIRECTORY_SEPARATOR . 'tinyphp';
        if (is_dir($dir)) {
            $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nova-tinyphp-' . uniqid('', true) . '.zip';
            self::zipDir($dir, $zip);
            return $zip;
        }

        $cache = self::cacheFile();
        if (is_file($cache) && filesize($cache) > 0) {
            return $cache;
        }

        return self::download($cache);
    }

    /**
     * 工具根目录：phar 模式取 phar 所在目录，源码模式取仓库根。
     */
    public static function toolRoot(): string
    {
        $runningPhar = Phar::running(false);
        return $runningPhar !== '' ? dirname($runningPhar) : dirname(__DIR__);
    }

    private static function cacheFile(): string
    {
        return self::toolRoot() . DIRECTORY_SEPARATOR . '.cache' . DIRECTORY_SEPARATOR . 'tinyphp.zip';
    }

    private static function download(string $cache): ?string
    {
        echo "Downloading tinyphp from " . self::REPO . " ...\n";
        $dir = dirname($cache);
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            fwrite(STDERR, "Failed to create cache dir: $dir\n");
            return null;
        }

        $content = @file_get_contents(self::DOWNLOAD_URL, false, self::httpContext());
        if ($content === false || $content === '') {
            fwrite(STDERR, "Failed to download tinyphp.zip from: " . self::DOWNLOAD_URL . "\n");
            return null;
        }

        if (file_put_contents($cache, $content) === false) {
            fwrite(STDERR, "Failed to write cache: $cache\n");
            return null;
        }

        echo "Cached tinyphp.zip (" . round(strlen($content) / 1024 / 1024, 2) . " MB)\n";
        return $cache;
    }

    private static function httpContext()
    {
        return stream_context_create([
            'http' => ['timeout' => 300, 'follow_location' => 1],
        ]);
    }

    /**
     * 打包 tinyphp 目录为 zip（顶层前缀 tinyphp/），去掉本地运行时垃圾。
     */
    private static function zipDir(string $dir, string $zipPath): void
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            fwrite(STDERR, "Failed to create $zipPath\n");
            return;
        }

        $skipFiles = ['port.txt' => true, 'listen.conf' => true, 'public.conf' => true, '.DS_Store' => true];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $path => $fileInfo) {
            $rel = substr($path, strlen($dir) + 1);
            $relUnix = str_replace('\\', '/', $rel);

            if ($relUnix === 'logs' || str_starts_with($relUnix, 'logs/')) {
                continue;
            }
            if ($relUnix === 'www' || str_starts_with($relUnix, 'www/')) {
                continue;
            }
            if (isset($skipFiles[$fileInfo->getFilename()])) {
                continue;
            }

            $entry = 'tinyphp/' . $relUnix;
            if ($fileInfo->isDir()) {
                $zip->addEmptyDir($entry);
            } else {
                $zip->addFile($path, $entry);
            }
        }

        $zip->addEmptyDir('tinyphp/logs');
        $zip->addEmptyDir('tinyphp/www');
        $zip->close();
    }
}
