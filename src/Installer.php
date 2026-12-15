<?php

/**
 * @package ThemePlate
 * @since   0.1.0
 */

namespace CardanoPress\RolesManager;

use CardanoPress\Foundation\AbstractInstaller;

class Installer extends AbstractInstaller
{
    public const DATA_PREFIX = 'cp_roles-manager_';

    protected function initialize(): void
    {
    }

    public function setupHooks(): void
    {
        parent::setupHooks();

        add_action('admin_notices', [$this, 'noticeNeedingCorePlugin']);
        add_action('admin_notices', [$this, 'noticeNeedingUpdatedCore']);
        add_action(self::DATA_PREFIX . 'upgrading', [$this, 'doUpgrade'], 10, 2);
    }

    public function noticeNeedingUpdatedCore(): void
    {
        $version = '2.0.0';

        if (
            ! $this->application->isReady() || version_compare(cardanoPress()->getData('Version'), $version, '>=')
        ) {
            return;
        }

        $plugin  = sprintf(
            '<a href="%1$s" target="_blank">%2$s</a>',
            'https://wordpress.org/plugins/cardanopress',
            __('core plugin', 'cardanopress-roles-manager')
        );
        $message = sprintf(
            /* translators: 1: plugin name, 2: core plugin link, 3: core plugin version */
            __('%1$s is made for the %2$s version %3$s or higher. Update the core plugin to choose a Chain Provider before Blockfrost closes.', 'cardanopress-roles-manager'), // phpcs:ignore Generic.Files.LineLength.TooLong
            '<strong>' . $this->application->getData('Name') . '</strong>',
            $plugin,
            '<strong>' . $version . '</strong>'
        );

        ?>
        <div class="notice notice-warning">
            <p><?php echo wp_kses($message, [
                'a' => [
                    'href' => [],
                    'target' => [],
                ],
                'strong' => [],
            ]); ?></p>
        </div>
        <?php
    }

    public function doUpgrade(string $currentVersion, string $appVersion): void
    {
    }
}
