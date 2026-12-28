<?php

declare(strict_types=1);

namespace Box\Mod\Pakpay\Services;

class GithubUpdateService
{
    public const USER_AGENT = 'PakPay-FOSSBilling-Updater/1.0.0';

    /**
     * Validate a GitHub "owner/repo" slug strictly to prevent SSRF or URL injection.
     */
    public static function normalizeRepo(?string $repo): ?string
    {
        if ($repo === null) {
            return null;
        }

        $repo = trim($repo);
        if ($repo === '') {
            return null;
        }

        // Allow pasting full GitHub URL and extract owner/repo
        if (preg_match('#^https?://github\.com/([A-Za-z0-9._-]+/[A-Za-z0-9._-]+?)(?:\.git|/.*)?$#i', $repo, $m)) {
            $repo = $m[1];
        }

        if (!preg_match('#^[A-Za-z0-9][A-Za-z0-9._-]*/[A-Za-z0-9][A-Za-z0-9._-]*$#', $repo)) {
            return null;
        }

        if (str_contains($repo, '..')) {
            return null;
        }

        return $repo;
    }

    /**
     * Return FOSSBilling root directory (or module directory when standalone).
     */
    public static function getRootPath(): string
    {
        if (defined('PATH_ROOT')) {
            return (string) PATH_ROOT;
        }

        return realpath(__DIR__ . '/../../../..') ?: dirname(__DIR__, 4);
    }

    public static function getModulePath(): string
    {
        return realpath(__DIR__ . '/..') ?: dirname(__DIR__);
    }

    public static function isGitRepository(string $path): bool
    {
        return is_dir(rtrim($path, '/\\') . '/.git');
    }

    /**
     * Check GitHub for newer release, tag, or commit.
     *
     * @return array<string, mixed>
     */
    public static function checkForUpdates(?string $rawRepo, string $currentVersion): array
    {
        $repo = self::normalizeRepo($rawRepo);
        $rootPath = self::getRootPath();
        $isGit = self::isGitRepository($rootPath);
        $gitStatus = self::getGitStatus($rootPath);

        $result = [
            'configured' => $repo !== null,
            'repo' => $repo,
            'has_update' => false,
            'has_commit_update' => false,
            'current_version' => $currentVersion,
            'latest_version' => $currentVersion,
            'release_name' => 'v' . $currentVersion,
            'release_notes' => $repo === null
                ? 'Configure a GitHub repository (owner/repo) in Payment Gateways -> PakPay to enable in-place updates.'
                : 'You are on the latest verified release.',
            'published_at' => null,
            'is_git_repo' => $isGit,
            'git_status' => $gitStatus,
            'error' => null,
        ];

        if ($repo === null) {
            return $result;
        }

        try {
            $releaseData = self::fetchGithubApi($repo, '/releases/latest');

            if (is_array($releaseData) && isset($releaseData['tag_name']) && is_string($releaseData['tag_name'])) {
                $remoteTag = ltrim($releaseData['tag_name'], 'vV');
                $result['latest_version'] = $remoteTag;
                $result['release_name'] = (string) ($releaseData['name'] ?? $releaseData['tag_name']);
                $result['release_notes'] = (string) ($releaseData['body'] ?? '');
                $result['published_at'] = $releaseData['published_at'] ?? null;

                if (version_compare($remoteTag, $currentVersion, '>')) {
                    $result['has_update'] = true;
                }
            } else {
                $tagsData = self::fetchGithubApi($repo, '/tags');
                if (is_array($tagsData) && isset($tagsData[0]['name']) && is_string($tagsData[0]['name'])) {
                    $latestTag = $tagsData[0]['name'];
                    $cleanTag = ltrim($latestTag, 'vV');
                    $result['latest_version'] = $cleanTag;
                    $result['release_name'] = $latestTag;

                    if (version_compare($cleanTag, $currentVersion, '>')) {
                        $result['has_update'] = true;
                        $result['release_notes'] = "New release {$latestTag} is available on GitHub.";
                    }
                }
            }

            if (!empty($gitStatus['local_commit'])) {
                $commitData = self::fetchGithubApi($repo, '/commits/main');
                if (is_array($commitData) && isset($commitData['sha']) && is_string($commitData['sha'])) {
                    $remoteSha = substr($commitData['sha'], 0, 7);
                    $result['remote_commit'] = $remoteSha;
                    if ($remoteSha !== $gitStatus['local_commit']) {
                        $result['has_commit_update'] = true;
                        $result['commit_message'] = (string) ($commitData['commit']['message'] ?? '');
                    }
                }
            }
        } catch (\Throwable $e) {
            $result['error'] = 'Unable to check GitHub: ' . $e->getMessage();
        }

        return $result;
    }

    /**
     * Apply an update in-place from the configured GitHub repository.
     * Validates archive paths strictly against Zip Slip, skips symlinks, and never touches PATH_DATA.
     *
     * @return array{success: bool, message: string, output: ?string}
     */
    public static function applyUpdateInPlace(?string $rawRepo): array
    {
        $repo = self::normalizeRepo($rawRepo);
        if ($repo === null) {
            return [
                'success' => false,
                'message' => 'GitHub repository is not configured. Set owner/repo in Payment Gateways -> PakPay.',
                'output' => null,
            ];
        }

        $rootPath = self::getRootPath();
        $modulePath = self::getModulePath();

        // Method A: git pull if the module itself is a git clone
        if (self::isGitRepository($modulePath) && self::isCommandAvailable('git')) {
            $cmd = 'cd ' . escapeshellarg($modulePath) . ' && git pull --ff-only 2>&1';
            $lines = [];
            $code = 0;
            exec($cmd, $lines, $code);
            $output = trim(implode("\n", $lines));

            if ($code === 0) {
                self::clearOpcache();

                return [
                    'success' => true,
                    'message' => 'Successfully pulled latest changes via Git in-place.',
                    'output' => $output,
                ];
            }
        }

        // Method B: Download GitHub main branch ZIP and copy only PakPay paths
        return self::applyZipUpdateInPlace($repo, $rootPath);
    }

    /**
     * @return array{success: bool, message: string, output: ?string}
     */
    protected static function applyZipUpdateInPlace(string $repo, string $rootPath): array
    {
        if (!class_exists(\ZipArchive::class)) {
            return [
                'success' => false,
                'message' => 'PHP ZipArchive extension is required for in-place ZIP updates.',
                'output' => null,
            ];
        }

        if (!function_exists('curl_init')) {
            return [
                'success' => false,
                'message' => 'PHP cURL extension is required for GitHub updates.',
                'output' => null,
            ];
        }

        $zipUrl = "https://github.com/{$repo}/archive/refs/heads/main.zip";
        $tempId = bin2hex(random_bytes(8));
        $tempZip = sys_get_temp_dir() . '/pakpay_update_' . $tempId . '.zip';
        $tempExtract = sys_get_temp_dir() . '/pakpay_ext_' . $tempId;

        try {
            $fp = fopen($tempZip, 'wb');
            if ($fp === false) {
                throw new \RuntimeException('Could not create temporary download file.');
            }

            $ch = curl_init($zipUrl);
            curl_setopt($ch, CURLOPT_FILE, $fp);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            curl_setopt($ch, CURLOPT_TIMEOUT, 60);
            curl_setopt($ch, CURLOPT_USERAGENT, self::USER_AGENT);
            $exec = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            curl_close($ch);
            fclose($fp);

            if (!$exec || $httpCode < 200 || $httpCode >= 400 || !is_file($tempZip) || filesize($tempZip) === 0) {
                throw new \RuntimeException("Failed to download archive from GitHub (HTTP {$httpCode}" . ($curlErr ? ": {$curlErr}" : '') . ').');
            }

            $zip = new \ZipArchive();
            if ($zip->open($tempZip) !== true) {
                throw new \RuntimeException('Failed to open downloaded ZIP archive.');
            }

            // Strict Zip Slip validation before extraction
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entryName = $zip->getNameIndex($i);
                if (!self::isSafeZipEntry($entryName)) {
                    $zip->close();
                    throw new \RuntimeException('Update archive contains unsafe file paths.');
                }
            }

            if (!mkdir($tempExtract, 0755, true) && !is_dir($tempExtract)) {
                $zip->close();
                throw new \RuntimeException('Unable to create extraction directory.');
            }

            $zip->extractTo($tempExtract);
            $zip->close();
            @unlink($tempZip);

            $sourceRoot = self::locateSourceRoot($tempExtract);
            if ($sourceRoot === null) {
                throw new \RuntimeException('No valid PakPay module/adapter files found inside archive.');
            }

            // Copy only PakPay directories; never touch core FOSSBilling or PATH_DATA
            $updated = [];
            $pairs = [
                'modules/Pakpay' => 'modules/Pakpay',
                'library/Payment/Adapter/PakPay' => 'library/Payment/Adapter/PakPay',
            ];

            foreach ($pairs as $srcRel => $dstRel) {
                $src = $sourceRoot . '/' . $srcRel;
                $dst = rtrim($rootPath, '/\\') . '/' . $dstRel;
                if (is_dir($src)) {
                    self::copyDirectorySafe($src, $dst);
                    $updated[] = $dstRel;
                }
            }

            if (empty($updated)) {
                throw new \RuntimeException('Archive did not contain modules/Pakpay or library/Payment/Adapter/PakPay.');
            }

            self::deleteDirectoryRecursive($tempExtract);
            self::clearOpcache();

            return [
                'success' => true,
                'message' => 'PakPay updated successfully in-place from GitHub!',
                'output' => 'Updated: ' . implode(', ', $updated),
            ];
        } catch (\Throwable $e) {
            if (is_file($tempZip)) {
                @unlink($tempZip);
            }
            if (is_dir($tempExtract)) {
                self::deleteDirectoryRecursive($tempExtract);
            }

            return [
                'success' => false,
                'message' => 'Update failed: ' . $e->getMessage(),
                'output' => null,
            ];
        }
    }

    /**
     * Validate a single ZIP entry name against Zip Slip traversal attacks.
     */
    public static function isSafeZipEntry(string|false $entryName): bool
    {
        if ($entryName === false || $entryName === '') {
            return false;
        }
        if (str_contains($entryName, "\0") || str_contains($entryName, '..')) {
            return false;
        }
        if (str_starts_with($entryName, '/') || str_starts_with($entryName, '\\')) {
            return false;
        }
        if (preg_match('/^[A-Za-z]:/', $entryName) === 1) {
            return false;
        }

        return true;
    }

    /**
     * @return array{is_git: bool, branch: string, local_commit: ?string, modified_count: int, remote_url: ?string}
     */
    public static function getGitStatus(string $path): array
    {
        $status = [
            'is_git' => self::isGitRepository($path),
            'branch' => 'unknown',
            'local_commit' => null,
            'modified_count' => 0,
            'remote_url' => null,
        ];

        if (!$status['is_git'] || !self::isCommandAvailable('git')) {
            return $status;
        }

        try {
            $branch = trim((string) (shell_exec('cd ' . escapeshellarg($path) . ' && git branch --show-current 2>/dev/null') ?? ''));
            $commit = trim((string) (shell_exec('cd ' . escapeshellarg($path) . ' && git rev-parse --short HEAD 2>/dev/null') ?? ''));
            $remote = trim((string) (shell_exec('cd ' . escapeshellarg($path) . ' && git remote get-url origin 2>/dev/null') ?? ''));
            $dirty = trim((string) (shell_exec('cd ' . escapeshellarg($path) . ' && git status --porcelain 2>/dev/null') ?? ''));

            if ($remote !== '') {
                $remote = (string) (preg_replace('#^(https?://)[^/@]+@#i', '$1', $remote) ?: $remote);
            }

            $status['branch'] = $branch !== '' ? $branch : 'main';
            $status['local_commit'] = $commit !== '' ? $commit : null;
            $status['remote_url'] = $remote !== '' ? $remote : null;
            $status['modified_count'] = $dirty !== '' ? count(explode("\n", $dirty)) : 0;
        } catch (\Throwable) {
            // Non-critical
        }

        return $status;
    }

    protected static function locateSourceRoot(string $extractPath): ?string
    {
        if (is_file($extractPath . '/modules/Pakpay/manifest.json')) {
            return $extractPath;
        }

        $subDirs = glob($extractPath . '/*', GLOB_ONLYDIR) ?: [];
        foreach ($subDirs as $dir) {
            if (basename($dir) === '__MACOSX') {
                continue;
            }
            if (is_file($dir . '/modules/Pakpay/manifest.json') || is_file($dir . '/library/Payment/Adapter/PakPay/PakPay.php')) {
                return $dir;
            }
        }

        return null;
    }

    protected static function copyDirectorySafe(string $source, string $destination): void
    {
        $realSourceRoot = realpath($source);
        if ($realSourceRoot === false) {
            return;
        }

        $handle = opendir($source);
        if ($handle === false) {
            return;
        }

        if (!is_dir($destination)) {
            @mkdir($destination, 0755, true);
        }

        try {
            while (($file = readdir($handle)) !== false) {
                if ($file === '.' || $file === '..') {
                    continue;
                }

                $srcFile = $source . '/' . $file;
                $dstFile = $destination . '/' . $file;

                if (is_link($srcFile)) {
                    continue;
                }

                $realSrc = realpath($srcFile);
                if ($realSrc === false || !str_starts_with($realSrc, $realSourceRoot)) {
                    continue;
                }

                if (is_dir($srcFile)) {
                    self::copyDirectorySafe($srcFile, $dstFile);
                } elseif (is_file($srcFile)) {
                    copy($srcFile, $dstFile);
                }
            }
        } finally {
            closedir($handle);
        }
    }

    protected static function deleteDirectoryRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                self::deleteDirectoryRecursive($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }

    protected static function clearOpcache(): void
    {
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    protected static function isCommandAvailable(string $cmd): bool
    {
        if (!function_exists('shell_exec') || !function_exists('exec')) {
            return false;
        }

        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        if (in_array('shell_exec', $disabled, true) || in_array('exec', $disabled, true)) {
            return false;
        }

        $which = trim((string) (shell_exec('command -v ' . escapeshellarg($cmd) . ' 2>/dev/null') ?? ''));

        return $which !== '';
    }

    /**
     * @return array<string, mixed>|null
     */
    protected static function fetchGithubApi(string $repo, string $endpoint): ?array
    {
        if (!function_exists('curl_init')) {
            return null;
        }

        $url = "https://api.github.com/repos/{$repo}{$endpoint}";

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_USERAGENT, self::USER_AGENT);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Accept: application/vnd.github.v3+json',
        ]);

        $response = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code >= 200 && $code < 300 && is_string($response) && $response !== '') {
            $decoded = json_decode($response, true);

            return is_array($decoded) ? $decoded : null;
        }

        return null;
    }
}
