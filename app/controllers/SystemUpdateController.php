<?php

namespace App\Controllers;

use App\Core\Controller;
use App\Models\Setting;
use ZipArchive;

class SystemUpdateController extends Controller
{
    protected $settingModel;
    private $lastFetchError = '';

    public function __construct()
    {
        parent::__construct();
        if (!isset($_SESSION['user_id'])) {
            $this->redirect('auth');
        }
        $this->checkModuleAccess('settings');
        $this->settingModel = new Setting();
    }

    private function getGithubRepoUrl()
    {
        $settings = $this->settingModel->getAllByGroup('organization');
        foreach ($settings as $s) {
            if ($s->key_name === 'github_repo_url') {
                return trim($s->key_value);
            }
        }
        return '';
    }

    /**
     * Find a valid CA certificate bundle when php.ini's curl.cainfo points to a missing path.
     */
    private function resolveCaBundlePath(): ?string
    {
        $iniCainfo = ini_get('curl.cainfo');
        if ($iniCainfo && is_file($iniCainfo) && is_readable($iniCainfo)) {
            return $iniCainfo;
        }

        $iniOpenssl = ini_get('openssl.cafile');
        if ($iniOpenssl && is_file($iniOpenssl) && is_readable($iniOpenssl)) {
            return $iniOpenssl;
        }

        $candidates = [
            dirname(__DIR__, 4) . '/etc/ssl/cacert.pem',
            dirname(__DIR__, 3) . '/etc/ssl/cacert.pem',
            dirname(PHP_BINARY, 4) . '/etc/ssl/cacert.pem',
            dirname(PHP_BINARY, 3) . '/etc/ssl/cacert.pem',
            'D:/laragon/etc/ssl/cacert.pem',
            'C:/laragon/etc/ssl/cacert.pem',
            'C:/xampp/apache/bin/curl-ca-bundle.crt',
            BASE_PATH . 'vendor/composer/ca-bundle/res/cacert.pem',
            '/etc/ssl/certs/ca-certificates.crt',
            '/etc/pki/tls/certs/ca-bundle.crt',
        ];

        foreach ($candidates as $path) {
            if ($path && is_file($path) && is_readable($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Perform an HTTP GET request via cURL with proper SSL CA resolution.
     */
    private function httpGet(string $url, int $timeout = 15, array $headers = []): array
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($ch, CURLOPT_USERAGENT, 'NGO-Management-System-Updater');
        if (!empty($headers)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }

        $caBundle = $this->resolveCaBundlePath();
        if ($caBundle !== null) {
            curl_setopt($ch, CURLOPT_CAINFO, $caBundle);
        }

        $body = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        return [
            'body' => $body,
            'http_code' => $httpCode,
            'error' => $error,
        ];
    }

    private function extractVersionFromConfig(string $configSource): ?string
    {
        if (preg_match("/define\s*\(\s*'APP_VERSION'\s*,\s*'([^']+)'\s*\)\s*;/", $configSource, $matches)) {
            return trim($matches[1]);
        }
        return null;
    }

    private function extractChangelogNotes(string $repoPath, string $version): string
    {
        $changelogUrl = "https://raw.githubusercontent.com/{$repoPath}/main/CHANGELOG.md?t=" . time();
        $res = $this->httpGet($changelogUrl, 10, ['Cache-Control: no-cache']);
        if ($res['http_code'] === 200 && !empty($res['body'])) {
            $pattern = '/##\s*\[' . preg_quote($version, '/') . '\][^\r\n]*\R(.*?)(?=\R##\s*\[|\z)/s';
            if (preg_match($pattern, $res['body'], $m)) {
                $notes = trim($m[1]);
                if ($notes !== '') {
                    return $notes;
                }
            }
        }
        return "Version **{$version}** is available on the `main` branch.";
    }

    private function getLatestRelease($repoUrl)
    {
        $this->lastFetchError = '';
        if (empty($repoUrl)) {
            return null;
        }

        $path = parse_url($repoUrl, PHP_URL_PATH);
        $path = trim((string) $path, '/');
        $path = preg_replace('/\.git$/', '', $path);
        if ($path === '') {
            $this->lastFetchError = 'Invalid GitHub repository URL.';
            return null;
        }

        // 1. Primary: Fetch raw config.php with cache-buster to bypass GitHub CDN cache
        $rawUrl = "https://raw.githubusercontent.com/{$path}/main/config/config.php?t=" . time();
        $res = $this->httpGet($rawUrl, 15, ['Cache-Control: no-cache']);

        $version = null;
        if ($res['http_code'] === 200 && !empty($res['body'])) {
            $version = $this->extractVersionFromConfig($res['body']);
        }

        // 2. Fallback: GitHub Contents API (returns fresh base64-encoded file immediately after push)
        if ($version === null) {
            $apiUrl = "https://api.github.com/repos/{$path}/contents/config/config.php?ref=main";
            $apiRes = $this->httpGet($apiUrl, 15, ['Accept: application/vnd.github+json']);
            if ($apiRes['http_code'] === 200 && !empty($apiRes['body'])) {
                $json = json_decode($apiRes['body'], true);
                if (!empty($json['content'])) {
                    $decoded = base64_decode($json['content']);
                    if ($decoded !== false) {
                        $version = $this->extractVersionFromConfig($decoded);
                    }
                }
            } elseif (!empty($apiRes['error'])) {
                $this->lastFetchError = $apiRes['error'];
            }
        }

        if ($version === null) {
            if ($this->lastFetchError === '') {
                $this->lastFetchError = !empty($res['error'])
                    ? $res['error']
                    : ('HTTP ' . $res['http_code'] . ' while checking GitHub repository.');
            }
            return null;
        }

        return [
            'tag_name' => 'v' . $version,
            'name' => 'Latest Code on Main Branch',
            'body' => $this->extractChangelogNotes($path, $version),
            'zipball_url' => "https://github.com/{$path}/archive/refs/heads/main.zip",
            'html_url' => "https://github.com/{$path}/commits/main"
        ];
    }

    public function index()
    {
        $repoUrl = $this->getGithubRepoUrl();
        $latestRelease = $this->getLatestRelease($repoUrl);

        return $this->view('admin/settings/update', [
            'title' => 'System Updates',
            'repoUrl' => $repoUrl,
            'currentVersion' => defined('APP_VERSION') ? APP_VERSION : '1.0.0',
            'latestRelease' => $latestRelease,
            'fetchError' => $this->lastFetchError,
        ]);
    }

    public function update()
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $_SESSION['error'] = 'Invalid request.';
            $this->redirect('admin/settings/update');
        }

        $repoUrl = $this->getGithubRepoUrl();
        $latestRelease = $this->getLatestRelease($repoUrl);

        if (!$latestRelease || empty($latestRelease['zipball_url'])) {
            $_SESSION['error'] = 'Could not fetch the latest release from GitHub.' . ($this->lastFetchError ? ' (' . $this->lastFetchError . ')' : '');
            $this->redirect('admin/settings/update');
        }

        $zipUrl = $latestRelease['zipball_url'];

        // Setup temp directory
        $tempDir = STORAGE_PATH . 'temp/';
        if (!is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }

        $zipFile = $tempDir . 'update.zip';
        $extractPath = $tempDir . 'update_extracted/';

        // Download Zip
        $download = $this->httpGet($zipUrl, 60);
        if ($download['http_code'] !== 200 || empty($download['body'])) {
            $_SESSION['error'] = 'Failed to download update file. ' . ($download['error'] ?: 'HTTP ' . $download['http_code']);
            $this->redirect('admin/settings/update');
        }

        file_put_contents($zipFile, $download['body']);

        // Extract Zip
        $zip = new ZipArchive;
        if ($zip->open($zipFile) === TRUE) {
            if (!is_dir($extractPath)) {
                mkdir($extractPath, 0755, true);
            }
            $zip->extractTo($extractPath);
            $zip->close();

            // GitHub wraps everything in a root folder inside the zip
            $extractedFolders = glob($extractPath . '*', GLOB_ONLYDIR);
            if (!empty($extractedFolders)) {
                $sourcePath = $extractedFolders[0] . '/';

                // Copy files
                $this->recursiveCopy($sourcePath, BASE_PATH);

                $_SESSION['success'] = 'System successfully updated to ' . $latestRelease['tag_name'];

                // Update APP_VERSION in config/config.php if possible
                $this->updateAppVersion(trim($latestRelease['tag_name'], 'v'));
            } else {
                $_SESSION['error'] = 'Extraction failed or folder structure unrecognized.';
            }
        } else {
            $_SESSION['error'] = 'Failed to open the downloaded zip file.';
        }

        // Cleanup
        if (file_exists($zipFile)) unlink($zipFile);
        if (is_dir($extractPath)) $this->deleteDirectory($extractPath);

        $this->redirect('admin/settings/update');
    }

    private function recursiveCopy($src, $dst)
    {
        $dir = opendir($src);
        @mkdir($dst);

        $ignorePaths = ['.env', 'storage', 'uploads', '.git', 'vendor', 'composer.lock'];

        while (($file = readdir($dir))) {
            if (($file != '.') && ($file != '..')) {
                if (in_array($file, $ignorePaths)) continue;

                $srcFile = $src . '/' . $file;
                $dstFile = $dst . '/' . $file;

                if (is_dir($srcFile)) {
                    $this->recursiveCopy($srcFile, $dstFile);
                } else {
                    copy($srcFile, $dstFile);
                }
            }
        }
        closedir($dir);
    }

    private function deleteDirectory($dir)
    {
        if (!file_exists($dir)) {
            return true;
        }
        if (!is_dir($dir)) {
            return unlink($dir);
        }
        foreach (scandir($dir) as $item) {
            if ($item == '.' || $item == '..') {
                continue;
            }
            if (!$this->deleteDirectory($dir . DIRECTORY_SEPARATOR . $item)) {
                return false;
            }
        }
        return rmdir($dir);
    }

    private function updateAppVersion($newVersion)
    {
        $configFile = BASE_PATH . 'config/config.php';
        if (file_exists($configFile)) {
            $content = file_get_contents($configFile);
            $content = preg_replace("/define\('APP_VERSION',\s*'.*?'\);/", "define('APP_VERSION', '$newVersion');", $content);
            file_put_contents($configFile, $content);
        }
    }
}
