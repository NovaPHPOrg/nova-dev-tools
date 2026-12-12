<?php

namespace nova\commands\selfupdate;

use nova\commands\BaseCommand;
use nova\console\Output;
use Phar;
use const nova\VERSION;

/**
 * 自更新：从 GitHub Releases 下载最新构件并覆盖当前正在运行的文件。
 *
 * - phar 模式：下载 nova.phar 覆盖自身
 * - 二进制模式（phpmicro）：下载当前平台的 nova-<target> 覆盖自身
 * - 源码模式：提示改用 git pull
 */
class SelfupdateCommand extends BaseCommand
{
    private const REPO = 'NovaPHPOrg/nova-dev-tools';
    private const API_LATEST = 'https://api.github.com/repos/' . self::REPO . '/releases/latest';

    public function init(): void
    {
        $isBinary = PHP_SAPI === 'micro';
        $runningPhar = Phar::running(false);

        if (!$isBinary && $runningPhar === '') {
            Output::warn("Running from source tree; use `git pull` to update.");
            return;
        }

        Output::info("Current version: v" . VERSION);

        $release = $this->fetchLatestRelease();
        if ($release === null) {
            return;
        }

        $tag = (string) ($release['tag_name'] ?? '');
        if ($tag === '') {
            Output::error("Latest release has no tag name.");
            return;
        }

        if (version_compare(ltrim($tag, 'vV'), VERSION, '<=')) {
            Output::success("Already up to date (latest release: $tag).");
            return;
        }

        $assetNames = $isBinary
            // Windows 构件带 .exe 后缀
            ? ['nova-' . $this->platformTarget(), 'nova-' . $this->platformTarget() . '.exe']
            : ['nova.phar'];

        $url = null;
        $assetName = $assetNames[0];
        foreach ($assetNames as $candidate) {
            $url = $this->findAssetUrl($release, $candidate);
            if ($url !== null) {
                $assetName = $candidate;
                break;
            }
        }
        if ($url === null) {
            Output::error("Release $tag has no asset: $assetName");
            return;
        }

        Output::info("Downloading $tag ($assetName) ...");
        $content = $this->download($url);
        if ($content === null) {
            return;
        }

        $target = $isBinary ? $this->runningBinaryPath() : $runningPhar;
        if ($target === null) {
            Output::error("Cannot locate the running binary file.");
            return;
        }

        $temp = $target . '.new';
        if (file_put_contents($temp, $content) === false) {
            Output::error("Failed to write $temp");
            return;
        }

        if (!rename($temp, $target)) {
            @unlink($temp);
            Output::error("Failed to replace $target (file in use?).");
            Output::muted("Copy manually: mv $temp $target");
            return;
        }

        Output::success("Updated to $tag. Run `nova version` to confirm.");
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchLatestRelease(): ?array
    {
        $headers = [
            'User-Agent: nova-dev-tools',
            'Accept: application/vnd.github+json',
        ];

        $token = getenv('NOVA_GITHUB_TOKEN') ?: getenv('GITHUB_TOKEN');
        if (is_string($token) && $token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        $ch = curl_init(self::API_LATEST);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $headers,
        ]);

        $response = curl_exec($ch);
        $error = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            Output::error("GitHub API request failed: $error");
            return null;
        }

        $data = json_decode($response, true);
        if (!is_array($data)) {
            Output::error("Invalid response from GitHub API.");
            return null;
        }

        if (($data['message'] ?? null) === 'Not Found') {
            Output::warn("No release published yet for " . self::REPO . ".");
            return null;
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $release
     */
    private function findAssetUrl(array $release, string $assetName): ?string
    {
        foreach ($release['assets'] ?? [] as $asset) {
            if (
                is_array($asset)
                && ($asset['name'] ?? null) === $assetName
                && isset($asset['browser_download_url'])
            ) {
                return (string) $asset['browser_download_url'];
            }
        }

        return null;
    }

    private function download(string $url): ?string
    {
        $content = @file_get_contents($url, false, stream_context_create([
            'http' => ['timeout' => 300, 'follow_location' => 1],
        ]));

        if ($content === false || $content === '') {
            Output::error("Failed to download: $url");
            return null;
        }

        return $content;
    }

    /**
     * 二进制模式下定位正在运行的可执行文件。
     */
    private function runningBinaryPath(): ?string
    {
        $candidate = $_SERVER['argv'][0] ?? null;
        if (is_string($candidate) && $candidate !== '' && is_file($candidate)) {
            return $candidate;
        }

        return null;
    }

    /**
     * 当前平台的构件名后缀（与 build.php 的 spc target 一致）。
     */
    private function platformTarget(): string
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
}
