<?php

require_once __DIR__ . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'autoload.php';

use nova\Tinyphp;

// 创建Phar对象
$pharFile = 'nova.phar';

if (file_exists($pharFile)) {
    unlink($pharFile);
}

// 版本号单一事实源：package.json；构建时同步进 src/config.php，避免两处漂移
$packageJson = json_decode((string) file_get_contents(__DIR__ . DIRECTORY_SEPARATOR . 'package.json'), true);
$configFile = __DIR__ . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'config.php';
if (is_array($packageJson) && isset($packageJson['version']) && is_file($configFile)) {
    $current = require $configFile;
    if ((!is_array($current) || ($current['version'] ?? null) !== $packageJson['version'])) {
        $content = (string) file_get_contents($configFile);
        $synced = preg_replace('/("version"\s*=>\s*")[^"]*(")/', '${1}' . $packageJson['version'] . '${2}', $content, 1);
        if ($synced !== null && file_put_contents($configFile, $synced) !== false) {
            echo "Synced src/config.php version → {$packageJson['version']}\n";
        }
    }
}

$srcDir = realpath(dirname(__FILE__) . '/src');
if ($srcDir === false) {
    fwrite(STDERR, "src/ not found\n");
    exit(1);
}

// tinyphp 是独立构件库：本地有目录直接用，否则用/下载 .cache 缓存
$tinyphpZip = Tinyphp::resolveZip();
if ($tinyphpZip === null) {
    fwrite(STDERR, "tinyphp.zip unavailable (no local src/win/tinyphp, no cache, download failed)\n");
    exit(1);
}
echo 'Embedded win/tinyphp.zip (' . round(filesize($tinyphpZip) / 1024 / 1024, 2) . " MB)\n";

$phar = new Phar($pharFile, 0, $pharFile);

$excludeDir = 'win' . DIRECTORY_SEPARATOR . 'tinyphp';
$excludeZip = 'win' . DIRECTORY_SEPARATOR . 'tinyphp.zip';

$directory = new RecursiveDirectoryIterator($srcDir, FilesystemIterator::SKIP_DOTS);
$filter = new RecursiveCallbackFilterIterator(
    $directory,
    static function ($current) use ($srcDir, $excludeDir, $excludeZip) {
        $rel = substr($current->getPathname(), strlen($srcDir) + 1);
        if ($rel === $excludeDir || str_starts_with($rel, $excludeDir . DIRECTORY_SEPARATOR)) {
            return false;
        }
        if ($rel === $excludeZip) {
            return false;
        }
        return true;
    }
);

$phar->buildFromIterator(new RecursiveIteratorIterator($filter), $srcDir);
$phar->compressFiles(Phar::GZ);

// zip 本身已压缩：在 compressFiles 之后加入，避免二次 gzip
$phar->addFile($tinyphpZip, 'win/tinyphp.zip');
if (str_starts_with($tinyphpZip, sys_get_temp_dir())) {
    @unlink($tinyphpZip);
}

$phar->setDefaultStub('start.php', 'start.php');

$size = filesize($pharFile);
echo "Phar包 {$pharFile} 已成功创建（" . round($size / 1024 / 1024, 2) . " MB）。\n";

// ─── 可选：直接打包当前平台二进制（--binary / --bin）─────────────────────
$buildBinary = in_array('--binary', $argv, true) || in_array('--bin', $argv, true);
if ($buildBinary) {
    buildNativeBinary($pharFile);
}

/**
 * 用 static-php-cli 的 spc 把 phar 合并为当前平台原生二进制。
 * spc 缺失时自动从 dl.static-php.dev 下载到 .cache/spc。
 *
 * @see https://static-php.dev/zh/guide/
 */
function buildNativeBinary(string $pharFile): void
{
    [$assetFile, $spcUrl, $isArchive] = currentPlatformSpc();

    $cacheDir = __DIR__ . DIRECTORY_SEPARATOR . '.cache';
    if (!is_dir($cacheDir)) {
        mkdir($cacheDir, 0777, true);
    }
    $localSpc = $cacheDir . DIRECTORY_SEPARATOR . ($assetFile === 'spc-windows-x64.exe' ? 'spc.exe' : 'spc');

    if (!is_file($localSpc)) {
        echo "Downloading spc ($assetFile) ...\n";
        $content = @file_get_contents($spcUrl, false, stream_context_create([
            'http' => ['timeout' => 300, 'follow_location' => 1],
        ]));
        if ($content === false || $content === '') {
            fwrite(STDERR, "Failed to download spc from: $spcUrl\n");
            exit(1);
        }

        if ($isArchive) {
            // tar.gz 内含可执行文件 spc，解压到 .cache
            $tmpArchive = $cacheDir . DIRECTORY_SEPARATOR . 'spc-download.tar.gz';
            file_put_contents($tmpArchive, $content);
            runInCacheDir($cacheDir, 'tar xzf ' . escapeshellarg($tmpArchive));
            @unlink($tmpArchive);
            if (!is_file($localSpc)) {
                fwrite(STDERR, "spc missing after extract: $localSpc\n");
                exit(1);
            }
        } else {
            file_put_contents($localSpc, $content);
        }
        chmod($localSpc, 0755);
    }

    // doctor 诊断并修复编译环境（pkg-config、re2c 等），失败不阻断
    runInCacheDir($cacheDir, escapeshellarg($localSpc) . ' doctor');

    // micro.sfx 由 phpmicro 提供，首次需要 download + build（结果缓存在 .cache）
    $microSfx = $cacheDir . DIRECTORY_SEPARATOR . 'buildroot' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'micro.sfx';
    if (!is_file($microSfx)) {
        $exts = 'curl,zip,openssl,mbstring,phar';
        echo "Building micro.sfx (first run compiles PHP, may take minutes) ...\n";
        $spcBin = escapeshellarg($localSpc);
        // -n 跳过交互提问；个别源偶发失败，重试最多 3 次
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            runInCacheDir($cacheDir, $spcBin . " download -e {$exts} --with-php=8.3 -n");
            runInCacheDir($cacheDir, $spcBin . " build {$exts} --build-micro -n");
            if (is_file($microSfx)) {
                break;
            }
            echo "Attempt $attempt did not produce micro.sfx, retrying...\n";
            sleep(2);
        }
        if (!is_file($microSfx)) {
            fwrite(STDERR, "micro.sfx still missing after build\n");
            exit(1);
        }
    }

    $distDir = __DIR__ . DIRECTORY_SEPARATOR . 'dist';
    if (!is_dir($distDir)) {
        mkdir($distDir, 0777, true);
    }

    // micro:combine 按当前平台打包，无 --target 选项
    $output = $distDir . DIRECTORY_SEPARATOR . 'nova-' . currentPlatformTarget();

    // 命令在 .cache 内执行，phar 必须用绝对路径
    $pharAbs = realpath($pharFile) ?: __DIR__ . DIRECTORY_SEPARATOR . $pharFile;
    $command = $localSpc . ' micro:combine ' .
        escapeshellarg($pharAbs) .
        ' --output=' . escapeshellarg($output);

    echo "Running: spc micro:combine → " . basename($output) . "\n";
    runInCacheDir($cacheDir, $command, $exitCode);

    if ($exitCode !== 0) {
        fwrite(STDERR, "spc failed with exit code $exitCode\n");
        exit($exitCode);
    }

    echo "Binary created: " . basename($output) . "\n";
}

/**
 * 在 .cache 目录内执行 spc 命令（spc 以 cwd 定位 buildroot）。
 */
function runInCacheDir(string $cacheDir, string $command, ?int &$exitCode = null): void
{
    passthru('cd ' . escapeshellarg($cacheDir) . ' && ' . $command, $exitCode);
}

/**
 * 当前平台的 spc 构件：[文件名, 下载地址, 是否 tar.gz]。
 *
 * 用 3.0.0 稳定 release：2.x nightly 在 Windows 上解包 php-src 时
 * 会触发 SourcePatcher TypeError（static-php-cli#1257），v3 已修复。
 *
 * @return array{0: string, 1: string, 2: bool}
 */
function currentPlatformSpc(): array
{
    $base = 'https://github.com/crazywhalecc/static-php-cli/releases/download/3.0.0/';
    $os = PHP_OS_FAMILY;
    $arch = php_uname('m');

    if ($os === 'Windows') {
        return ['spc-windows-x64.exe', $base . 'spc-windows-x64.exe', false];
    }
    if ($os === 'Darwin') {
        $name = $arch === 'arm64' ? 'spc-macos-aarch64' : 'spc-macos-x86_64';
    } elseif ($os === 'Linux') {
        $name = in_array($arch, ['arm64', 'aarch64'], true) ? 'spc-linux-aarch64' : 'spc-linux-x86_64';
    } else {
        fwrite(STDERR, "Unsupported platform for spc: $os/$arch\n");
        exit(1);
    }

    return [$name . '.tar.gz', $base . $name . '.tar.gz', true];
}

/**
 * spc --target 取值（与 CI matrix 一致）。
 */
function currentPlatformTarget(): string
{
    $os = PHP_OS_FAMILY;
    $arch = php_uname('m');

    if ($os === 'Windows') {
        return 'windows-x64';
    }
    if ($os === 'Darwin') {
        return $arch === 'arm64' ? 'macos-arm64' : 'macos-x64';
    }
    return in_array($arch, ['arm64', 'aarch64'], true) ? 'linux-arm64' : 'linux-x64';
}
