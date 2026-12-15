<?php // phpcs:ignore PSR1.Files.SideEffects.FoundWithSymbols

/**
 * Loads the plugin once cardanopress-roles-manager.php has checked the PHP version.
 *
 * @package ThemePlate
 * @since   1.0.0
 */

// Accessed directly
if (! defined('ABSPATH')) {
    exit;
}

use CardanoPress\RolesManager\Application;
use CardanoPress\RolesManager\Installer;

// Load the main plugin class
require_once plugin_dir_path(CP_ROLES_MANAGER_FILE) . 'dependencies/vendor/autoload_packages.php';

// Instantiate the updater
// This release needs PHP 8.2, so it follows the PHP 8.2 feed; sites on older PHP stay on the 0.3 line's feed.
EUM_Handler::run(
    CP_ROLES_MANAGER_FILE,
    'https://raw.githubusercontent.com/CardanoPress/plugin-roles-manager/main/update-data-php82.json'
);

function cpRolesManager(): Application
{
    static $application;

    if (null === $application) {
        $application = new Application(CP_ROLES_MANAGER_FILE);
    }

    return $application;
}

// Instantiate
cpRolesManager()->setupHooks();
(new Installer(cpRolesManager()))->setupHooks();
