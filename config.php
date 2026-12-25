<?php

declare(strict_types=1);

/**
 * Subticket Manager Plugin Configuration
 *
 * Defines configurable options for the subticket plugin
 */
class SubticketPluginConfig extends PluginConfig
{
    /**
     * Get configuration form options
     *
     * @disregard P1013 (Parent class PluginConfig not available in IDE context)
     * @return array<string, FormField> Configuration fields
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
                    'desc' => 'Delete the tables, column and indexes of the plugin when the plugin or its instance is deleted. Links between tickets stay. (WARNING: This cannot be undone!)'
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
     * @param array<string, mixed> $config Submitted values
     * @param array<string, string> $errors Error messages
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

    /**
     * Delete the options, and clean up once the instance is deleted
     *
     * osTicket calls this when the plugin or its instance is deleted. It never
     * calls SubticketPlugin::uninstall(), only the method of its own class.
     * The option can only be read here, but until the instance is gone, any
     * other request would start the plugin and set everything up again.
     *
     * @return bool
     */
    function purge()
    {
        $instance = $this->getInstance();
        $plugin = $instance ? $instance->getPlugin() : null;

        if ($plugin instanceof SubticketPlugin) {
            $removeData = (bool)$this->get('remove_data_on_uninstall');

            Signal::connect('model.deleted', function ($deleted) use ($instance, $plugin, $removeData): void {
                if ($deleted === $instance) {
                    $plugin->cleanUp($removeData);
                }
            }, 'PluginInstance');
        }

        return parent::purge();
    }
}
