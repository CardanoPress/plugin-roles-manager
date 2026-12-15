<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use Closure;
use CardanoPress\RolesManager\Application;
use CardanoPress\RolesManager\Installer;
use Tests\ReportsCoreVersion;
use WP_UnitTestCase;

class InstallerTest extends WP_UnitTestCase
{
    use ReportsCoreVersion;

    public static function set_up_before_class(): void
    {
        parent::set_up_before_class();

        $root = dirname(__DIR__, 2);

        require_once $root . '/.cache/cardanopress/cardanopress.php';
        require_once $root . '/cardanopress-roles-manager.php';
    }

    public function tear_down(): void
    {
        $this->restoreCoreVersion();

        // A second Application takes over the instance the plugin's classes read.
        $application = cpRolesManager();
        Closure::bind(static function () use ($application): void {
            Application::$instance = $application;
        }, null, Application::class)();

        parent::tear_down();
    }

    protected function coreNotice(Installer $installer): string
    {
        ob_start();
        $installer->noticeNeedingUpdatedCore();

        return (string) ob_get_clean();
    }

    /** @return array<string, string[]> */
    public function for_older_core(): array
    {
        return [
            'the oldest supported core' => ['1.36.5'],
            'the last core before 2.0' => ['1.36.9'],
        ];
    }

    /** @dataProvider for_older_core */
    public function test_core_notice_asks_for_core_2_0_on_every_admin_page(string $version): void
    {
        $this->useCoreVersion($version);

        $installer = new Installer(cpRolesManager());
        $installer->setupHooks();

        $this->assertTrue(cpRolesManager()->isReady());
        $this->assertSame(10, has_action('admin_notices', [$installer, 'noticeNeedingUpdatedCore']));

        $notice = $this->coreNotice($installer);

        $this->assertStringContainsString('notice-warning', $notice);
        $this->assertStringContainsString('version <strong>2.0.0</strong> or higher', $notice);
        $this->assertStringContainsString('choose a Chain Provider', $notice);
        $this->assertStringNotContainsString('is-dismissible', $notice);
    }

    /** @return array<string, string[]> */
    public function for_current_core(): array
    {
        return [
            'core 2.0.0' => ['2.0.0'],
            'a later core' => ['2.1.0'],
        ];
    }

    /** @dataProvider for_current_core */
    public function test_core_notice_is_hidden_from_core_2_0(string $version): void
    {
        $this->useCoreVersion($version);

        $this->assertSame('', $this->coreNotice(new Installer(cpRolesManager())));
    }

    public function test_core_notice_is_hidden_while_core_is_not_running(): void
    {
        $application = new class (CP_ROLES_MANAGER_FILE) extends Application {
            public function isReady(): bool
            {
                return false;
            }
        };

        $this->useCoreVersion('1.36.9');

        $this->assertSame('', $this->coreNotice(new Installer($application)));
    }
}
