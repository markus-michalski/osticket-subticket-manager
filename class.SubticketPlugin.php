<?php

declare(strict_types=1);

/**
 * Debug mode control
 * Set to true to enable detailed logging to /tmp/subticket-debug.log
 * Set to false to disable all logging (production mode)
 */
if (!defined('SUBTICKET_DEBUG')) {
    define('SUBTICKET_DEBUG', false);
}

/**
 * Debug helper - writes to /tmp/subticket-debug.log
 *
 * @param string $msg Log message or title
 * @param string $details Optional details
 */
function subticket_log(string $msg, string $details = ''): void
{
    if (!SUBTICKET_DEBUG) {
        return;
    }

    $logFile = '/tmp/subticket-debug.log';
    $timestamp = date('Y-m-d H:i:s');
    $fullMessage = $details ? "$msg: $details" : $msg;

    @file_put_contents($logFile, "$timestamp - $fullMessage\n", FILE_APPEND);
}

subticket_log('Plugin class file loaded: ' . __FILE__);

/**
 * Subticket Manager Plugin Main Class
 *
 * Coordinates all plugin components and handles osTicket lifecycle events.
 * Uses dependency injection for better testability.
 *
 * Architecture:
 * - Asset\AssetDeployer: File deployment to scp/
 * - Config\ConfigCache: Singleton for config caching
 * - Database\DatabaseService: Schema management
 * - Hierarchy\HierarchyService: Parent-child relationships
 * - Security\TicketAccessGuard: Access of the current agent
 * - Signal\TicketEventHandler: Signal handlers
 * - UI\PanelRenderer: HTML rendering
 */

require_once(INCLUDE_DIR . 'class.plugin.php');
require_once(INCLUDE_DIR . 'class.queue.php');
require_once('config.php');

// Load queue decoration early
require_once(__DIR__ . '/queue-decoration.php');

// Load service classes via Composer autoload
if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

use SubticketManager\Asset\AssetDeployer;
use SubticketManager\Config\ConfigCache;
use SubticketManager\Database\DatabaseService;
use SubticketManager\Database\Table;
use SubticketManager\Hierarchy\HierarchyService;
use SubticketManager\Signal\TicketEventHandler;
use SubticketManager\UI\PanelRenderer;

class SubticketPlugin extends Plugin
{
    /**
     * Configuration class name
     * Note: Cannot add type - parent class defines without type
     * @var string
     */
    var $config_class = 'SubticketPluginConfig';

    // Set by initializeServices()
    private AssetDeployer $assetDeployer;
    private DatabaseService $databaseService;
    private HierarchyService $hierarchyService;
    private TicketEventHandler $eventHandler;
    private PanelRenderer $panelRenderer;
    private bool $queueIndicatorAdded = false;
    private static bool $running = false;
    private bool $cleanedUp = false;

    /**
     * Only one instance of this plugin makes sense
     */
    public function isSingleton(): bool
    {
        return true;
    }

    /**
     * Form values for the instance created by enable()
     *
     * osTicket saves the instance through the configuration form and does
     * not fill in defaults there: a missing checkbox is stored as off.
     *
     * @return array<string, mixed>
     */
    public static function getDefaultInstanceVars(string $name): array
    {
        return [
            'name' => $name,
            'isactive' => 1,
            'notes' => 'Auto-created singleton instance',
        ] + SubticketPluginConfig::getLimitDefaults();
    }

    /**
     * Enable plugin and auto-create instance if singleton
     *
     * @param array<string> $errors
     * @return bool|array<string>
     */
    public function enable($errors = [])
    {
        subticket_log('enable() called');
        subticket_log('getNumInstances BEFORE: ' . $this->getNumInstances());

        // Auto-create instance for singleton plugin
        if ($this->isSingleton() && $this->getNumInstances() === 0) {
            subticket_log('Creating singleton instance...');
            $vars = self::getDefaultInstanceVars($this->getName());

            if (!$this->addInstance($vars, $errors)) {
                subticket_log('addInstance FAILED. Errors: ' . json_encode($errors));
                return $errors;
            }

            subticket_log('Auto-created singleton instance');
        }

        // Initialize services for enable operations
        $this->initializeServices();

        // Deploy files
        subticket_log('Deploying files (always runs on enable)...');
        $this->assetDeployer->deployAll($errors);

        subticket_log('getNumInstances AFTER: ' . $this->getNumInstances());
        return empty($errors) ? true : $errors;
    }

    /**
     * Clean up when the plugin is deleted without an instance
     *
     * SubticketPluginConfig::purge() cleans up after an instance. Up to 2.1.1
     * deleting the instance left the files behind, so they may still be there.
     * The option to remove the data is gone together with the instance.
     *
     * osTicket calls this in every request, even if the plugin is disabled.
     */
    public function init(): void
    {
        Signal::connect('model.deleted', function ($deleted): void {
            // osTicket deletes an object of its own class, not this one
            if ($deleted->getId() === $this->getId()) {
                $this->cleanUp(false);
            }
        }, 'Plugin');
    }

    /**
     * Plugin bootstrap - called on every page load
     */
    public function bootstrap(): void
    {
        subticket_log('Bootstrap started');
        self::$running = true;

        $this->initializeServices();
        $this->populateConfigCache();

        // Auto-deploy files if version changed or files are missing
        $this->checkAndAutoDeployFiles();

        // Initialize database tables
        $this->databaseService->initialize();

        // Register admin interface
        $this->registerAdminPages();

        // Register frontend hooks
        $this->registerFrontendHooks();

        // Register event handlers
        $this->registerEventHandlers();

        // Load queue indicator script if on queue page
        $this->loadQueueIndicatorScript();

        subticket_log('Bootstrap completed');
    }

    /**
     * Check if osTicket has started the plugin in this request
     *
     * It does so only if both the plugin and its instance are enabled. The
     * files in scp/ can be requested in any case and have to check it.
     */
    public static function isRunning(): bool
    {
        return self::$running;
    }

    /**
     * Initialize all service instances
     */
    private function initializeServices(): void
    {
        $scpDir = INCLUDE_DIR . '../scp';
        $scpUrl = (defined('ROOT_PATH') ? ROOT_PATH : '/') . 'scp/';

        $this->assetDeployer = new AssetDeployer(__DIR__, $scpDir);
        $this->databaseService = new DatabaseService();
        $this->hierarchyService = new HierarchyService();
        $this->panelRenderer = new PanelRenderer($scpUrl, $scpDir);
        $this->eventHandler = new TicketEventHandler(
            $this->hierarchyService,
            $this->panelRenderer
        );
    }

    /**
     * Populate config cache for signal callbacks
     */
    private function populateConfigCache(): void
    {
        $config = $this->getConfig();
        $this->replaceUnsetLimits($config);

        $values = [
            'require_parent_open' => (bool)($config->get('require_parent_open') ?? true),
            'allow_nested_subtickets' => (bool)($config->get('allow_nested_subtickets') ?? true),
        ];

        // Earlier versions saved numbers without checking the range
        foreach (SubticketPluginConfig::getLimits() as $key => [$min, $max, $default]) {
            $value = (int)$config->get($key);
            $values[$key] = $value >= $min && $value <= $max ? $value : $default;
        }

        ConfigCache::getInstance()->populate($values);
    }

    /**
     * Store the defaults if nobody has set the limits yet
     *
     * Up to 2.1.1 enable() created the instance without values. osTicket then
     * stored empty numbers and every checkbox as off, which had no effect at
     * that time but would forbid nested subtickets now. An empty depth marks
     * such an instance, it cannot be saved any more.
     *
     * @param SubticketPluginConfig $config
     */
    private function replaceUnsetLimits($config): void
    {
        if ($config->get('max_depth') !== '') {
            return;
        }

        foreach (SubticketPluginConfig::getLimitDefaults() as $key => $value) {
            $config->set($key, $value);
        }
    }

    /**
     * Register admin pages (Application-based navigation)
     */
    private function registerAdminPages(): void
    {
        require_once(INCLUDE_DIR . 'class.app.php');
        $app = new Application();
        $app->registerStaffApp(
            __('Subtickets'),
            'subtickets.php',
            [
                'title' => __('Subticket Hierarchies'),
                'iconclass' => 'sitemap',
            ]
        );
        subticket_log('Staff application registered');
    }

    /**
     * Register frontend hooks for ticket view integration
     *
     * osTicket sends the signal in the client portal as well. Whether the page
     * belongs to the staff panel is not known during bootstrap, so the handler
     * checks it.
     */
    private function registerFrontendHooks(): void
    {
        Signal::connect('object.view', [$this, 'onTicketView']);
        subticket_log('Signal registered', 'object.view');
    }

    /**
     * Register event handlers
     */
    private function registerEventHandlers(): void
    {
        Signal::connect('model.updated', [$this, 'onTicketStatusChanged']);
        Signal::connect('model.created', [$this, 'onTicketCreated']);
        subticket_log('Signals registered', 'model.updated, model.created');
    }

    /**
     * Load queue indicator script on queue pages
     *
     * bootstrap() runs before osTicket sends any output, so the loader must
     * not be echoed here: anything printed in front of <!DOCTYPE html> puts
     * the browser into quirks mode and breaks the positioning of osTicket's
     * dialogs. The script is buffered into <head> instead. The same buffer
     * adds the parent to the new ticket form.
     */
    private function loadQueueIndicatorScript(): void
    {
        if (!$this->eventHandler->shouldLoadQueueIndicator()) {
            return;
        }

        ob_start([$this, 'filterStaffPage']);
        subticket_log('Queue indicator script buffered for <head>');
    }

    /**
     * Output buffer callback: place the queue indicator loader inside <head>
     * and the parent of a new subticket inside the form
     *
     * PJAX navigation (X-PJAX request header) returns a body fragment without
     * <head>; osTicket's own header.inc.php prints extra <script> headers at
     * the top of such fragments, and the loader is prepended the same way so
     * the indicator keeps working when staff reach a queue via PJAX.
     *
     * @param string $buffer Response body collected by ob_start()
     * @param int    $phase  PHP_OUTPUT_HANDLER_* flags, PHP calls this for every flush and clean
     */
    public function filterStaffPage(string $buffer, int $phase = PHP_OUTPUT_HANDLER_FINAL): string
    {
        if (!$this->eventHandler->acceptsQueueIndicator($this->getResponseHeaders())) {
            return $buffer;
        }

        $buffer = $this->eventHandler->addParentField($buffer);
        $snippet = $this->panelRenderer->getQueueIndicatorJavaScript();

        if (isset($_SERVER['HTTP_X_PJAX'])) {
            if ($this->queueIndicatorAdded || ($phase & PHP_OUTPUT_HANDLER_CLEAN)) {
                return $buffer;
            }

            $this->queueIndicatorAdded = true;

            return $snippet . "\n" . $buffer;
        }

        return PanelRenderer::insertBeforeHeadEnd($buffer, $snippet);
    }

    /**
     * @return array<int, string>
     */
    protected function getResponseHeaders(): array
    {
        return headers_list();
    }

    /**
     * Check version and auto-deploy files if needed
     */
    private function checkAndAutoDeployFiles(): void
    {
        $pluginInfo = $this->getPluginInfo();
        $currentVersion = $pluginInfo['version'] ?? 'unknown';

        if (!$this->assetDeployer->isDeploymentNeeded($currentVersion)) {
            return;
        }

        subticket_log('Auto-deploying files', "Version $currentVersion");

        $errors = [];
        if ($this->assetDeployer->deployAll($errors)) {
            $this->assetDeployer->updateVersionMarker($currentVersion);
            subticket_log('Auto-deployment successful');
        } else {
            subticket_log('Auto-deployment failed', implode('; ', $errors));
        }
    }

    // =========================================================================
    // Signal Handlers (delegate to TicketEventHandler)
    // =========================================================================

    /**
     * Handle object.view signal: print the panel into the ticket page
     *
     * @param mixed $object
     */
    public function onTicketView($object): void
    {
        $this->ensureServicesInitialized();
        echo $this->eventHandler->onTicketView($object, $this->getCsrfToken());
    }

    /**
     * Handle model.created signal
     *
     * @param mixed $object
     */
    public function onTicketCreated($object): void
    {
        $this->ensureServicesInitialized();
        $this->eventHandler->onTicketCreated($object);
    }

    /**
     * Handle model.updated signal
     *
     * @param mixed $model
     * @param array<string, mixed> $changes
     */
    public function onTicketStatusChanged($model, ?array $changes = null): void
    {
        $this->ensureServicesInitialized();
        $this->eventHandler->onTicketStatusChanged($model, $changes ?? []);
    }

    // =========================================================================
    // Public API (delegate to HierarchyService)
    // =========================================================================

    /**
     * Get all children for a parent ticket
     *
     * @param int $parentId
     * @return array<int, array{id: int, number: string, subject: string, status: string, created: string}>
     */
    public function getChildren($parentId): array
    {
        $this->ensureServicesInitialized();
        return $this->hierarchyService->getChildren((int)$parentId);
    }

    /**
     * Get parent ticket for a child
     *
     * @param int $childId
     * @return array{ticket_id: int, number: string, subject: string, status: string}|null
     */
    public function getParent($childId): ?array
    {
        $this->ensureServicesInitialized();
        return $this->hierarchyService->getParent((int)$childId);
    }

    /**
     * Get the internal ID for a ticket number
     *
     * @param string|int $number
     */
    public function getTicketIdByNumber($number): ?int
    {
        $this->ensureServicesInitialized();
        return $this->hierarchyService->getTicketIdByNumber($number);
    }

    /**
     * Link a ticket as child to a parent (by number)
     *
     * @param int $childId
     * @param string|int $parentNumber
     * @return bool
     */
    public function linkTicketByNumber($childId, $parentNumber): bool
    {
        $this->ensureServicesInitialized();
        return $this->hierarchyService->linkTicketByNumber((int)$childId, $parentNumber);
    }

    /**
     * Link a ticket as child to a parent
     *
     * @param int $childId
     * @param int $parentId
     * @return bool
     */
    public function linkTicket($childId, $parentId): bool
    {
        $this->ensureServicesInitialized();
        return $this->hierarchyService->linkTicket((int)$childId, (int)$parentId);
    }

    /**
     * Check if an agent may create a link
     *
     * Applies the configured limits, which linkTicket() leaves out, because
     * other plugins may exceed them. Both refuse merged tickets.
     *
     * @param int $childId
     * @param int $parentId
     * @return string|null Reason for the agent, null if the link is allowed
     */
    public function getLinkRefusal($childId, $parentId): ?string
    {
        $this->ensureServicesInitialized();
        return $this->hierarchyService->getLinkRefusal((int)$childId, (int)$parentId);
    }

    /**
     * Check if osTicket has merged a ticket into another one
     *
     * @param int $ticketId
     * @return bool
     */
    public function isMergedChild($ticketId): bool
    {
        $this->ensureServicesInitialized();
        return $this->hierarchyService->isMergedChild((int)$ticketId);
    }

    /**
     * Unlink a ticket from its parent
     *
     * @param int $childId
     * @return bool
     */
    public function unlinkTicket($childId): bool
    {
        $this->ensureServicesInitialized();
        return $this->hierarchyService->unlinkTicket((int)$childId);
    }

    // =========================================================================
    // Helper Methods
    // =========================================================================

    /**
     * Ensure services are initialized (for public API and signal handlers)
     */
    private function ensureServicesInitialized(): void
    {
        if (!isset($this->hierarchyService)) {
            $this->initializeServices();
        }
    }

    /**
     * Get CSRF token for AJAX requests
     */
    private function getCsrfToken(): string
    {
        global $ost;

        return $ost ? $ost->getCSRFToken() : '';
    }

    /**
     * Get plugin info from plugin.php
     *
     * @return array<string, mixed>
     */
    private function getPluginInfo(): array
    {
        $pluginFile = __DIR__ . '/plugin.php';

        if (!file_exists($pluginFile)) {
            return [];
        }

        return include($pluginFile);
    }

    // =========================================================================
    // Plugin Lifecycle
    // =========================================================================

    /**
     * Remove what the plugin has set up, after it or its instance was deleted
     *
     * Another instance still needs the files and the data.
     *
     * @param bool $removeData Value of the option "Remove Data on Uninstall"
     */
    public function cleanUp(bool $removeData): void
    {
        global $ost;

        if ($this->cleanedUp || PluginInstance::objects()->filter(['plugin_id' => $this->getId()])->count() > 0) {
            return;
        }

        $this->cleanedUp = true;
        $this->ensureServicesInitialized();

        $filesLeft = $this->assetDeployer->removeAll();
        if ($filesLeft && $ost) {
            $ost->logWarning(
                'Subticket Manager',
                'These files in scp/ could not be deleted, delete them by hand: ' . implode(', ', $filesLeft),
                false
            );
        }

        if ($removeData) {
            $this->databaseService->removeAll();
            // osTicket caches the columns of its ticket table
            ModelMeta::flushModelCache();
        }
    }

    /**
     * Check plugin requirements
     */
    public function isCompatible(): bool
    {
        if (version_compare(PHP_VERSION, '7.4.0', '<')) {
            return false;
        }

        $result = db_query("SHOW COLUMNS FROM `" . Table::name('ticket') . "` LIKE 'ticket_pid'");
        if (db_num_rows($result) == 0) {
            subticket_log('Required column ticket_pid not found');
            return false;
        }

        return true;
    }
}
