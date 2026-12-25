<?php
/**
 * osTicket's classes and functions as far as the plugin uses them. The unit
 * tests control them with the $__test_* variables, see tests/bootstrap.php.
 *
 * Everything not named MockXyz exists in osTicket with the same signature,
 * tests/Smoke/MockSignatureTest.php compares both.
 */

class Plugin {
    /** Column of the plugin table, in osTicket a property of the ORM model */
    public $id = 1;

    protected $config_class;

    public function getNumInstances() {
        return 0;
    }

    public function getName() {
        return 'Test Plugin';
    }

    public function getId() {
        return $this->id;
    }

    public function addInstance($vars, &$errors) {
        return true;
    }

    public function enable() {
        return true;
    }

    public function init() {
    }

    /**
     * osTicket deletes an object of this class, not of the plugin's own class
     */
    public function delete() {
        foreach (PluginInstance::objects()->filter(['plugin_id' => $this->getId()])->all() as $instance) {
            $instance->delete();
        }
        Signal::send('model.deleted', $this);
    }

    public function getConfig(?PluginInstance $instance = null, $defaults = array()) {
        // Return mock config object
        return new class {
            public function get($key, $default = null) {
                return false;
            }
        };
    }

    public function isCompatible() {
        return true;
    }
}

// Mock Signal class for osTicket events with tracking
class Signal {
    private static $subscribers = array();

    public static function connect($signal, $callable, $object = null, $check = null) {
        // Track signal registration for tests
        $GLOBALS['__test_signals'][$signal] = $callable;
        self::$subscribers[$signal][] = array($object, $callable);

        return true;
    }

    public static function send($signal, $object, &$data = null) {
        foreach (self::$subscribers[$signal] ?? array() as list($class, $callable)) {
            if (!$class || is_a($object, $class)) {
                $callable($object, $data);
            }
        }
    }
}

/**
 * Mock PluginInstance class. $__test_instances holds the instances of all
 * plugins that are in the database.
 */
class PluginInstance {
    private $pluginId;
    private $config;

    public function __construct($pluginId, $config) {
        $this->pluginId = $pluginId;
        $this->config = $config;
        $config->setInstance($this);
    }

    public function getPluginId() {
        return $this->pluginId;
    }

    public function getPlugin() {
        return $GLOBALS['__test_plugin'];
    }

    public static function objects() {
        return new MockInstanceQuery($GLOBALS['__test_instances']);
    }

    public function delete() {
        $this->config->purge();
        $GLOBALS['__test_instances'] = array_filter($GLOBALS['__test_instances'], function ($instance) {
            return $instance !== $this;
        });
        Signal::send('model.deleted', $this);
    }
}

class MockInstanceQuery {
    private $instances;

    public function __construct($instances) {
        $this->instances = $instances;
    }

    public function filter($criteria) {
        return new self(array_filter($this->instances, function ($instance) use ($criteria) {
            return $instance->getPluginId() === $criteria['plugin_id'];
        }));
    }

    public function count() {
        return count($this->instances);
    }

    public function all() {
        return $this->instances;
    }
}

// Mock of the cache for the columns of osTicket's tables
class ModelMeta {
    public static function flushModelCache() {
        $GLOBALS['__test_db_queries'][] = array('query' => 'FLUSH MODEL CACHE');
    }
}

// Mock PluginConfig base class
class PluginConfig {
    /** @var array<string, mixed> Saved options */
    public $values = array();

    private $instance;

    public function get($key, $default = null) {
        return $this->values[$key] ?? $default;
    }

    public function getInstance() {
        return $this->instance;
    }

    public function setInstance(?PluginInstance $i = null) {
        $this->instance = $i;
    }

    public function purge() {
        $this->values = array();

        return true;
    }

    public function getOptions() {
        return array();
    }
}

// Mock Ticket class for osTicket
class Ticket {
    /** Column of the ticket table, in osTicket a property of the ORM model */
    public $flags;

    private $data = array();

    public function __construct($data = array()) {
        $this->data = $data;
        $this->flags = $data['flags'] ?? 0;
    }

    const PERM_LINK = 'ticket.link';
    const PERM_CREATE = 'ticket.create';

    const FLAG_COMBINE_THREADS = 0x0001;
    const FLAG_SEPARATE_THREADS = 0x0002;
    const FLAG_LINKED = 0x0008;
    const FLAG_PARENT = 0x0010;

    public static function getMergeTypeByFlag($flag) {
        if (($flag & self::FLAG_COMBINE_THREADS) != 0) {
            return 'combine';
        }

        return ($flag & self::FLAG_SEPARATE_THREADS) != 0 ? 'separate' : 'visual';
    }

    public static function isParentStatic($flag = false) {
        return is_numeric($flag) && ($flag & self::FLAG_PARENT) != 0;
    }

    /**
     * Tickets registered in $__test_tickets win. For every other id
     * $__test_ticket_access decides whether an accessible ticket exists.
     */
    public static function lookup($id) {
        global $__test_tickets, $__test_ticket_access;

        if (isset($__test_tickets[$id])) {
            return $__test_tickets[$id];
        }

        return $__test_ticket_access === true
            ? new self(array('ticket_id' => $id, 'dept_id' => 1))
            : null;
    }

    public static function objects() {
        return new MockTicketQuery();
    }

    public function getDeptId() {
        return $this->data['dept_id'] ?? 1;
    }

    public function getDept() {
        return new Dept($this->data['dept_id'] ?? 1);
    }

    /**
     * Same rule as osTicket: department access first, then the role
     */
    public function checkStaffPerm($staff, $perm = null) {
        if (!$staff instanceof Staff || !$staff->canAccessDept($this->getDept())) {
            return false;
        }

        return $perm === null || $staff->getRole($this->getDept())->hasPerm($perm);
    }

    public function getId() {
        return $this->data['ticket_id'] ?? null;
    }

    public function getNumber() {
        return $this->data['number'] ?? null;
    }

    public function getSubject() {
        return $this->data['subject'] ?? null;
    }

    public function getStatus() {
        return $this->data['status'] ?? null;
    }

    public function getPid() {
        return $this->data['ticket_pid'] ?? null;
    }
}

// Mock the ORM expressions used by queue-decoration.php
class SqlField {
    public $field;
    public $level;

    public function __construct($field, $level = 0) {
        $this->field = $field;
        $this->level = $level;
    }
}

class SqlAggregate {
    public $args;

    public static function COUNT($field, $distinct = false) {
        $count = new self();
        $count->args = array($field, $distinct);
        return $count;
    }
}

// Mock Dept, Role and Staff with osTicket's method signatures
class Dept {
    private $id;

    public function __construct($id) {
        $this->id = (int)$id;
    }

    public static function lookup($id) {
        return (int)$id > 0 && (int)$id < 900 ? new self($id) : null;
    }

    public function getId() {
        return $this->id;
    }
}

class Role {
    private $perms;

    public function __construct(array $perms) {
        $this->perms = $perms;
    }

    public function hasPerm($perm) {
        return in_array($perm, $this->perms, true);
    }
}

class Staff {
    private $depts;
    private $perms;

    public function __construct(
        array $depts = array(1, 5),
        array $perms = array('ticket.link', 'ticket.create')
    ) {
        $this->depts = $depts;
        $this->perms = $perms;
    }

    public function getId() {
        return 1;
    }

    public function isStaff() {
        global $__test_staff_permission;
        return $__test_staff_permission;
    }

    /**
     * Stands for the Q object of osTicket, see MockTicketQuery
     */
    public function getTicketsVisibility($exclude_archived = false) {
        return new MockTicketsVisibility($this->depts);
    }

    /**
     * osTicket accepts a Dept object only; an id is always refused
     */
    public function canAccessDept($dept) {
        return $dept instanceof Dept && in_array($dept->getId(), $this->depts, true);
    }

    /**
     * $perms applies to every department, or is a map of
     * department id => permissions. Like osTicket, departments without
     * an own role allow creating tickets only.
     */
    public function getRole($dept = null, $assigned = false) {
        $byDept = is_array(reset($this->perms));
        if (!$byDept) {
            return new Role($this->perms);
        }

        $id = $dept instanceof Dept ? $dept->getId() : 0;
        return new Role($this->perms[$id] ?? array('ticket.create'));
    }
}

// Mock TicketStatus class for osTicket
class TicketStatus {
    private $name;

    public function __construct($name = 'Unknown') {
        $this->name = $name;
    }

    public static function lookup($var, $list = null) {
        // Return mock status with default name
        return new self('Open');
    }

    public function getName($localize = true) {
        return $this->name;
    }
}

/**
 * Mock db_query for unit tests with sequential result support
 *
 * This function checks for test-specific mocked results first,
 * then falls back to empty result.
 */
function db_query($query, $logError = true, $buffered = true) {
    global $__test_db_queries, $__test_mock_results, $__test_mock_index;

    // Track query for assertions
    $__test_db_queries[] = array('query' => $query);

    // Return mocked result if available
    if (isset($__test_mock_results) && isset($__test_mock_results[$__test_mock_index])) {
        $result = $__test_mock_results[$__test_mock_index];
        $__test_mock_index++;

        // Boolean result (for UPDATE/INSERT)
        if (is_bool($result)) {
            return $result;
        }

        // Array result (for SELECT)
        if (is_array($result)) {
            $mockResult = new MockDbResult();
            return $mockResult->setData($result);
        }
    }

    // Default: return empty result
    $mockResult = new MockDbResult();
    return $mockResult->setData(array());
}

function db_num_rows($result) {
    if ($result === false || $result === null) {
        return 0;
    }
    if (is_bool($result)) {
        return $result ? 1 : 0;
    }
    return $result->num_rows;
}

// 1 is MYSQLI_ASSOC, the tests run without the mysqli extension
function db_fetch_array($result, $mode = 1) {
    if ($result === false || $result === null || is_bool($result)) {
        return null;
    }
    return $result->fetch();
}

function db_error() {
    return 'Mock DB error';
}

/**
 * Mock db_input for escaping SQL values (osTicket function)
 *
 * Same rule as osTicket: plain numbers are returned as they are,
 * everything else is escaped and, unless $quote is false, quoted.
 *
 * @param mixed $value Value to escape
 * @param bool $quote Add quotes
 * @return string Escaped value
 */
function db_input($value, $quote = true) {
    $value = (string)$value;
    if (preg_match('/^(?:\d+\.\d+|[1-9]\d*)$/', $value)) {
        return $value;
    }

    return $quote ? "'" . addslashes($value) . "'" : addslashes($value);
}

/**
 * Mock for the visibility rule of an agent
 */
class MockTicketsVisibility {
    public $depts;

    public function __construct(array $depts) {
        $this->depts = $depts;
    }
}

/**
 * Mock for Ticket::objects(), searches the tickets in $__test_tickets
 */
class MockTicketQuery implements IteratorAggregate {
    public $filters = array();
    public $aggregates = array();
    private $fields = array('ticket_id');

    public function filter($filter) {
        $this->filters[] = $filter;
        return $this;
    }

    public function distinct($field) {
        return $this;
    }

    public function values_flat(...$fields) {
        $this->fields = $fields;
        return $this;
    }

    public function aggregate($aggregate) {
        $this->aggregates = $aggregate;
        return $this;
    }

    public function getIterator(): Traversable {
        global $__test_tickets;

        $rows = array();
        foreach ($__test_tickets as $id => $ticket) {
            foreach ($this->filters as $filter) {
                $match = $filter instanceof MockTicketsVisibility
                    ? in_array($ticket->getDeptId(), $filter->depts, true)
                    : in_array($id, $filter['ticket_id__in'], true);
                if (!$match) {
                    continue 2;
                }
            }
            $values = array('ticket_id' => $id, 'flags' => $ticket->flags);
            $rows[] = array_map(function ($field) use ($values) {
                return $values[$field];
            }, $this->fields);
        }

        return new ArrayIterator($rows);
    }
}

/**
 * Mock database result class for unit tests
 */
class MockDbResult {
    public $num_rows = 0;
    private $data = array();
    private $position = 0;

    public function setData($data) {
        $this->data = $data;
        $this->num_rows = count($data);
        return $this;
    }

    public function fetch() {
        if ($this->position < count($this->data)) {
            return $this->data[$this->position++];
        }
        return null;
    }
}

class osTicket {
    public function logWarning($title, $message, $alert = true) {
        $GLOBALS['__test_warnings'][] = $message;
    }

    public function getCSRFToken() {
        return $GLOBALS['__test_csrf_token'] ?? '';
    }

    public function validateCSRFToken($token) {
        return $token && $token === ($GLOBALS['__test_csrf_token'] ?? null);
    }
}

class Http {
    public static function response($code, $content = false, $contentType = 'text/html', $charset = 'UTF-8') {
        http_response_code($code);
        header("Content-Type: $contentType; charset=$charset");
        print $content;
        exit;
    }
}

class Messages {
    public static function warning($message) {
        $GLOBALS['__test_messages'][] = $message;
    }
}

class Application {
    public function registerStaffApp($desc, $href, $info = array()) {
        $GLOBALS['__test_staff_apps'][$href] = $desc;
    }
}

function __($msgid) {
    return $msgid;
}
