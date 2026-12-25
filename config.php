<?php

declare(strict_types=1);

// Only include osTicket classes if they exist (not in test environment)
if (defined('INCLUDE_DIR') && file_exists(INCLUDE_DIR . 'class.plugin.php')) {
    require_once INCLUDE_DIR . 'class.plugin.php';
}

/**
 * Subticket Manager Plugin Configuration
 *
 * Defines configurable options for the subticket plugin
 */
class SubticketPluginConfig extends PluginConfig
{
    /**
     * Translate strings (for i18n support)
     *
     * @param string $plugin Plugin identifier
     * @return array Translation functions
     */
    static function translate($plugin = 'subticket-manager') {
        if (!method_exists('Plugin', 'translate')) {
            return [
                function($x) { return $x; },
                function($x, $y, $n) { return $n != 1 ? $y : $x; },
            ];
        }
        /** @disregard P1013 (Plugin class may not exist in test environment) */
        return Plugin::translate($plugin);
    }

    /**
     * Get configuration form options
     *
     * @disregard P1013 (Parent class PluginConfig not available in IDE context)
     * @return array Configuration fields
     */
    function getOptions(): array
    {
        return [
            'max_depth' => new TextboxField([
                'id' => 'max_depth',
                'label' => 'Maximum Hierarchy Depth',
                'configuration' => [
                    'size' => 10,
                    'length' => 5,
                    'desc' => 'Maximum number of levels below the topmost ticket (1-10, default: 3)'
                ],
                'default' => '3'
            ]),

            'max_children' => new TextboxField([
                'id' => 'max_children',
                'label' => 'Maximum Children per Parent',
                'configuration' => [
                    'size' => 10,
                    'length' => 5,
                    'desc' => 'Maximum number of subtickets allowed per parent (1-1000, default: 50)'
                ],
                'default' => '50'
            ]),

            'require_parent_open' => new BooleanField([
                'id' => 'require_parent_open',
                'label' => 'Require Parent Ticket to be Open',
                'configuration' => [
                    'desc' => 'Prevent adding subtickets to a parent ticket that is not open'
                ],
                'default' => true
            ]),

            'allow_nested_subtickets' => new BooleanField([
                'id' => 'allow_nested_subtickets',
                'label' => 'Allow Nested Subtickets',
                'configuration' => [
                    'desc' => 'Allow subtickets to have their own subtickets (child tickets can become parents)'
                ],
                'default' => true
            ]),

            'remove_data_on_uninstall' => new BooleanField([
                'id' => 'remove_data_on_uninstall',
                'label' => 'Remove Data on Uninstall',
                'configuration' => [
                    'desc' => 'Delete all subticket metadata when plugin is uninstalled (WARNING: This cannot be undone!)'
                ],
                'default' => false
            ])

            // NOTE: Debug mode is currently controlled by SUBTICKET_DEBUG constant
            // in class.SubticketPlugin.php (line 12). UI config coming in future version.
        ];
    }

    /**
     * Store a value and use it for the rest of the request
     *
     * osTicket's PluginConfig keeps returning the value it has loaded.
     *
     * @param string $key
     * @param string $value
     * @return string|null
     */
    function set($key, $value)
    {
        unset($this->_config[$key]);

        return parent::set($key, $value);
    }

    /**
     * Range and default of the numeric options
     *
     * @return array<string, array<int, int>> Option => [min, max, default]
     */
    public static function getLimits(): array
    {
        return [
            'max_depth' => [1, 10, 3],
            'max_children' => [1, 1000, 50],
        ];
    }

    /**
     * Default values of the limits in the form osTicket stores them
     *
     * @return array<string, string>
     */
    public static function getLimitDefaults(): array
    {
        $defaults = ['require_parent_open' => '1', 'allow_nested_subtickets' => '1'];

        foreach (self::getLimits() as $key => [, , $default]) {
            $defaults[$key] = (string)$default;
        }

        return $defaults;
    }

    /**
     * Validate the numeric options before osTicket saves them
     *
     * An empty value means the default. Refusing it would keep the instance
     * that osTicket stores during enable() disabled.
     *
     * @param array $config Submitted values
     * @param array $errors Error messages
     * @return bool True if the values may be saved
     */
    function pre_save(&$config, &$errors)
    {
        $labels = ['max_depth' => 'Maximum Hierarchy Depth', 'max_children' => 'Maximum Children per Parent'];
        $messages = [];

        foreach (self::getLimits() as $key => [$min, $max, $default]) {
            $value = trim((string)($config[$key] ?? ''));

            if ($value === '') {
                $value = (string)$default;
            }

            if (!ctype_digit($value) || (int)$value < $min || (int)$value > $max) {
                $messages[] = "$labels[$key]: enter a whole number from $min to $max.";
                continue;
            }

            $config[$key] = (string)(int)$value;
        }

        // The only key osTicket displays on the instance page
        if ($messages) {
            $errors['err'] = implode(' ', $messages);
        }

        return empty($errors);
    }
}
