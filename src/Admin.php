<?php

/**
 * @package ThemePlate
 * @since   0.1.0
 */

namespace CardanoPress\RolesManager;

use CardanoPress\Foundation\AbstractAdmin;

class Admin extends AbstractAdmin
{
    public const OPTION_KEY = 'cp-roles-manager';

    protected function initialize(): void
    {
    }

    public function setupHooks(): void
    {
        add_action('init', function () {
            $this->settingsPage('CardanoPress - Roles Manager', [
                'parent' => Application::getInstance()->isReady() ? 'cardanopress' : '',
                'menu_title' => 'Roles Manager',
            ]);
            $this->perAttributeFields();
            $this->perQuantityFields();
            $this->stakeAddressFields();
        });
    }

    /**
     * The site's roles, plus each removed role a saved rule of the given type still names. The browser would
     * show a role missing from the list as the first one in it, and the next save would store that one.
     *
     * @return array<string, string>
     */
    protected function roleOptions(string $type): array
    {
        $roles = wp_roles()->role_names;
        // Admin::getOption() keeps what it first reads for the whole request, and this runs on init.
        $saved = (array) get_option(self::OPTION_KEY, []);

        foreach (array_column((array) ($saved[$type] ?? []), 'role') as $role) {
            if (is_string($role) && '' !== $role && ! isset($roles[$role])) {
                /* translators: %s: the name of a role that was removed from the site */
                $roles[$role] = sprintf(__('%s (no longer registered)', 'cardanopress-roles-manager'), $role);
            }
        }

        return $roles;
    }

    protected function perAttributeFields(): void
    {
        $this->optionFields(__('Per Attribute', 'cardanopress-roles-manager'), [
            'data_prefix' => 'token_attribute_',
            'description' => __('Assigning a user role based on token attribute.', 'cardanopress-roles-manager'),
            'fields' => [
                'access' => [
                    'type' => 'group',
                    'default' => [
                        [
                            'name' => '',
                            'role' => '',
                            'id' => '',
                            'location' => '',
                            'key' => '',
                            'value' => '',
                        ],
                    ],
                    'repeatable' => true,
                    'fields' => [
                        'name' => [
                            'type' => 'text',
                            'description' => __('Name of the token.', 'cardanopress-roles-manager'),
                            'title' => __('Asset Name', 'cardanopress-roles-manager'),
                        ],
                        'role' => [
                            'type' => 'select',
                            'description' => __('Role to assign to user.', 'cardanopress-roles-manager'),
                            'title' => __('Additional Role', 'cardanopress-roles-manager'),
                            'options' => $this->roleOptions('token_attribute_access'),
                        ],
                        'id' => [
                            'type' => 'text',
                            'description' => __('Policy ID of the token.', 'cardanopress-roles-manager'),
                            'title' => __('Policy ID', 'cardanopress-roles-manager'),
                        ],
                        'location' => [
                            'type' => 'radio',
                            'title' => __('Location', 'cardanopress-roles-manager'),
                            'options' => [
                                'onchain_metadata' => 'onchain_metadata',
                                'metadata' => 'metadata',
                            ],
                        ],
                        'key' => [
                            'type' => 'text',
                            'title' => __('Key', 'cardanopress-roles-manager'),
                        ],
                        'value' => [
                            'type' => 'text',
                            'title' => __('Value', 'cardanopress-roles-manager'),
                        ],
                    ],
                ],
            ],
        ]);
    }

    protected function perQuantityFields(): void
    {
        $this->optionFields(__('Per Quantity', 'cardanopress-roles-manager'), [
            'data_prefix' => 'token_quantity_',
            'description' => __('Assigning a user role based on token quantity.', 'cardanopress-roles-manager'),
            'fields' => [
                'access' => [
                    'type' => 'group',
                    // A single row, not a list, so the row new rules are copied from starts at 1 too. A default on
                    // the count field itself would also fill in for a saved rule without a count.
                    'default' => [
                        'name' => '',
                        'role' => '',
                        'id' => '',
                        'count' => 1,
                    ],
                    'repeatable' => true,
                    'fields' => [
                        'name' => [
                            'type' => 'text',
                            'description' => __('Name of the token.', 'cardanopress-roles-manager'),
                            'title' => __('Asset Name', 'cardanopress-roles-manager'),
                        ],
                        'role' => [
                            'type' => 'select',
                            'description' => __('Role to assign to user.', 'cardanopress-roles-manager'),
                            'title' => __('Additional Role', 'cardanopress-roles-manager'),
                            'options' => $this->roleOptions('token_quantity_access'),
                        ],
                        'id' => [
                            'type' => 'text',
                            'description' => __('Hex-encoded asset full name.', 'cardanopress-roles-manager'),
                            'title' => __('Asset Unit', 'cardanopress-roles-manager'),
                        ],
                        'count' => [
                            'type' => 'number',
                            'title' => __('Count', 'cardanopress-roles-manager'),
                        ],
                    ],
                ],
            ],
        ]);
    }

    protected function stakeAddressFields(): void
    {
        $this->optionFields(__('Stake Address', 'cardanopress-roles-manager'), [
            'data_prefix' => 'stake_address_',
            'description' => __('Assigning a user role on specific stake address.', 'cardanopress-roles-manager'),
            'fields' => [
                'access' => [
                    'type' => 'group',
                    'default' => [
                        [
                            'name' => '',
                            'role' => '',
                            'id' => '',
                        ],
                    ],
                    'repeatable' => true,
                    'fields' => [
                        'name' => [
                            'type' => 'text',
                            'title' => __('Wallet Label', 'cardanopress-roles-manager'),
                        ],
                        'role' => [
                            'type' => 'select',
                            'description' => __('Role to assign to user.', 'cardanopress-roles-manager'),
                            'title' => __('Additional Role', 'cardanopress-roles-manager'),
                            'options' => $this->roleOptions('stake_address_access'),
                        ],
                        'id' => [
                            'type' => 'text',
                            'title' => __('Bech32 stake address', 'cardanopress-roles-manager'),
                        ],
                    ],
                ],
            ],
        ]);
    }
}
