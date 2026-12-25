<?php

declare(strict_types=1);

namespace SubticketManager\Asset;

/**
 * AssetDeployer - Deploys plugin files to osTicket directories
 *
 * Handles deployment of:
 * - Admin pages to /scp/ directory
 * - AJAX handlers to /scp/ directory
 * - Scripts to /scp/ directory, browsers have no access to include/
 * - Version tracking for auto-deployment
 *
 * @package SubticketManager
 */
final class AssetDeployer
{
    /** Source in the plugin directory => file name in scp/ */
    private const FILES = [
        'scp-files/subtickets.php' => 'subtickets.php',
        'scp-files/ajax-subticket.php' => 'ajax-subticket.php',
        'js/subticket-panel.js' => 'subticket-panel.js',
        'js/queue-indicator.js' => 'subticket-queue-indicator.js',
    ];

    private string $pluginDir;
    private string $scpDir;
    private string $versionFile;

    public function __construct(string $pluginDir, string $scpDir)
    {
        $this->pluginDir = rtrim($pluginDir, '/');
        $this->scpDir = rtrim($scpDir, '/');
        $this->versionFile = $this->scpDir . '/.subticket-deployed-version';
    }

    /**
     * Deploy all plugin files
     *
     * @param array<string> $errors Error messages (by reference)
     * @return bool True if all deployments successful
     */
    public function deployAll(array &$errors): bool
    {
        $success = true;
        foreach (self::FILES as $source => $target) {
            $success = $this->deployFile($source, $target, $errors) && $success;
        }

        return $success;
    }

    /**
     * Deploy a single file from plugin to scp/ directory
     *
     * @param string $sourceRelative Source path relative to plugin dir
     * @param string $targetFilename Target filename in scp/
     * @param array<string> $errors Error messages (by reference)
     * @return bool True on success
     */
    public function deployFile(string $sourceRelative, string $targetFilename, array &$errors): bool
    {
        $source = $this->pluginDir . '/' . $sourceRelative;
        $target = $this->scpDir . '/' . $targetFilename;

        $this->log('Deploying file', "Source: $source | Target: $target");

        // Validate source exists
        if (!file_exists($source)) {
            $error = "Source file not found: $source";
            $this->log('ERROR: Source not found', $error);
            $errors[] = $error;
            return false;
        }

        // Validate target directory
        if (!is_dir($this->scpDir)) {
            $error = "Target directory not found: {$this->scpDir}";
            $this->log('ERROR: Directory not found', $error);
            $errors[] = $error;
            return false;
        }

        if (!is_writable($this->scpDir)) {
            $error = "Target directory not writable: {$this->scpDir}";
            $this->log('ERROR: Directory not writable', $error);
            $errors[] = $error;
            return false;
        }

        // Copy file (overwrite if exists)
        if (!@copy($source, $target)) {
            $error = "Failed to deploy file to scp/$targetFilename";
            $this->log('ERROR: Copy failed', $error);
            $errors[] = $error;
            return false;
        }

        // Verify copy
        if (!file_exists($target)) {
            $this->log('ERROR: Verification failed', 'Target file does not exist after copy');
            return false;
        }

        $this->log('File deployed', sprintf(
            'Source: %d bytes | Target: %d bytes',
            filesize($source),
            filesize($target)
        ));

        return true;
    }

    /**
     * Check if the version changed or a deployed file is missing or outdated
     *
     * @param string $currentVersion Current plugin version
     * @return bool True if deployment is needed
     */
    public function isDeploymentNeeded(string $currentVersion): bool
    {
        if (!file_exists($this->versionFile)) {
            return true;
        }

        foreach (self::FILES as $source => $target) {
            if ($this->isOutdated($this->pluginDir . '/' . $source, $this->scpDir . '/' . $target)) {
                return true;
            }
        }

        $deployedVersion = trim((string)file_get_contents($this->versionFile));
        return $deployedVersion !== $currentVersion;
    }

    /**
     * Check if a copy is missing or older than a source with other content
     *
     * Git installations change files without a new version.
     */
    private function isOutdated(string $source, string $target): bool
    {
        if (!file_exists($target)) {
            return true;
        }

        return @filemtime($source) > filemtime($target) && sha1_file($source) !== sha1_file($target);
    }

    /**
     * Update deployed version marker
     *
     * @param string $version Version to store
     * @return bool True on success
     */
    public function updateVersionMarker(string $version): bool
    {
        return file_put_contents($this->versionFile, $version) !== false;
    }

    /**
     * Remove all deployed files
     *
     * Called during plugin uninstall
     *
     * @return bool True if all files removed
     */
    public function removeAll(): bool
    {
        $files = [
            $this->scpDir . '/apps.php', // deployed by earlier versions
            $this->versionFile,
        ];
        foreach (self::FILES as $target) {
            $files[] = $this->scpDir . '/' . $target;
        }

        $success = true;
        foreach ($files as $file) {
            if (file_exists($file)) {
                if (@unlink($file)) {
                    $this->log('File removed', $file);
                } else {
                    $this->log('Failed to remove file', $file);
                    $success = false;
                }
            }
        }

        return $success;
    }

    /**
     * Log message (uses global subticket_log if available)
     */
    private function log(string $title, string $message = ''): void
    {
        if (function_exists('subticket_log')) {
            subticket_log($title, $message);
        }
    }
}
