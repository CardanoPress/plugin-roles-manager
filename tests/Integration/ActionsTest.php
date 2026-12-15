<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use CardanoPress\Clients\BlockfrostClient;
use CardanoPress\Dependencies\Psr\Log\NullLogger;
use CardanoPress\RolesManager\Actions;
use CardanoPress\RolesManager\Application;
use PBWebDev\CardanoPress\Blockfrost;
use WP_UnitTestCase;
use WP_User;

class ActionsTest extends WP_UnitTestCase
{
    private const STAKE = 'stake1uholder';
    private const POLICY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const UNIT = self::POLICY . '546f6b656e';

    /** @var string[] the chain endpoints the stub answered */
    public static array $requested = [];

    public static function set_up_before_class(): void
    {
        parent::set_up_before_class();

        $root = dirname(__DIR__, 2);

        require_once $root . '/dependencies/vendor/autoload_packages.php';
        require_once $root . '/.cache/cardanopress/dependencies/vendor/autoload_packages.php';

        new Application($root . '/cardanopress-roles-manager.php');
    }

    public function set_up(): void
    {
        parent::set_up();

        foreach (['quantity_holder', 'attribute_holder', 'stake_holder'] as $role) {
            add_role($role, $role, ['read' => true]);
        }

        update_option('cp-roles-manager', [
            'token_quantity_access' => [['role' => 'quantity_holder', 'id' => self::UNIT, 'count' => 5]],
            'token_attribute_access' => [
                [
                    'role' => 'attribute_holder',
                    'id' => self::POLICY,
                    'location' => 'onchain_metadata',
                    'key' => 'tier',
                    'value' => 'gold',
                ],
            ],
            'stake_address_access' => [['role' => 'stake_holder', 'id' => self::STAKE]],
        ]);

        self::$requested = [];
        Blockfrost::useProjectIds('mainnetstub', '');
        add_action('cardanopress_blockfrost_init', [$this, 'stubChain']);
    }

    public function tear_down(): void
    {
        remove_action('cardanopress_blockfrost_init', [$this, 'stubChain']);

        foreach (['quantity_holder', 'attribute_holder', 'stake_holder'] as $role) {
            remove_role($role);
        }

        parent::tear_down();
    }

    public function stubChain(Blockfrost $blockfrost): void
    {
        $blockfrost->useLogger(new NullLogger());
        $blockfrost->setClient(new class ('mainnetstub') extends BlockfrostClient {
            public function request(string $method, string $endpoint, array $options = []): array
            {
                ActionsTest::$requested[] = $endpoint;

                $data = [
                    'policy_id' => substr(rawurldecode(substr($endpoint, strlen('assets/'))), 0, 56),
                    'onchain_metadata' => ['tier' => 'gold'],
                ];

                return ['status_code' => 200, 'data' => $data];
            }
        });
    }

    /** @return array<string, array{string}> */
    public function for_current_user(): array
    {
        return [
            'no current user, as in the hourly re-check' => ['none'],
            'the current user is not the checked user' => ['other'],
            'the checked user is current through another object, as at wallet sign-in' => ['checked'],
        ];
    }

    /**
     * Core hands the user to `cardanopress_wallet_status_checks`, then reports that user's assets.
     *
     * @dataProvider for_current_user
     */
    public function test_token_roles_go_to_the_checked_user_only(string $current): void
    {
        $checkedId = self::factory()->user->create(['role' => 'subscriber']);
        $otherId = self::factory()->user->create(['role' => 'subscriber']);
        update_user_meta($checkedId, 'cardanopress_connected_stake', self::STAKE);

        $currentIds = ['none' => 0, 'other' => $otherId, 'checked' => $checkedId];
        wp_set_current_user($currentIds[$current]);

        (new Actions())->setupHooks();
        do_action('cardanopress_wallet_status_checks', new WP_User($checkedId));
        do_action('cardanopress_associated_assets', self::STAKE, [['unit' => self::UNIT, 'quantity' => '10']], 1);

        clean_user_cache($checkedId);
        clean_user_cache($otherId);

        $this->assertEqualsCanonicalizing(
            ['subscriber', 'stake_holder', 'quantity_holder', 'attribute_holder'],
            get_userdata($checkedId)->roles
        );
        $this->assertSame(['subscriber'], get_userdata($otherId)->roles);
    }

    public function test_assets_of_another_wallet_change_no_roles(): void
    {
        $checkedId = self::factory()->user->create(['role' => 'subscriber']);
        $otherId = self::factory()->user->create(['role' => 'subscriber']);
        update_user_meta($checkedId, 'cardanopress_connected_stake', self::STAKE);
        wp_set_current_user($otherId);

        (new Actions())->setupHooks();
        do_action('cardanopress_wallet_status_checks', new WP_User($checkedId));
        do_action('cardanopress_associated_assets', 'stake1uother', [['unit' => self::UNIT, 'quantity' => '10']], 1);

        clean_user_cache($checkedId);
        clean_user_cache($otherId);

        $this->assertEqualsCanonicalizing(['subscriber', 'stake_holder'], get_userdata($checkedId)->roles);
        $this->assertSame(['subscriber'], get_userdata($otherId)->roles);
    }

    public function test_asset_details_are_read_only_for_policies_an_attribute_rule_names(): void
    {
        $checkedId = self::factory()->user->create(['role' => 'subscriber']);
        update_user_meta($checkedId, 'cardanopress_connected_stake', self::STAKE);
        $others = [str_repeat('b', 56) . '4f74686572', str_repeat('c', 56) . '5174'];

        (new Actions())->setupHooks();
        do_action('cardanopress_wallet_status_checks', new WP_User($checkedId));
        do_action('cardanopress_associated_assets', self::STAKE, [
            ['unit' => $others[0], 'quantity' => '1'],
            ['unit' => self::UNIT, 'quantity' => '10'],
            ['unit' => $others[1], 'quantity' => '1'],
        ], 1);

        clean_user_cache($checkedId);

        $this->assertSame(['assets/' . self::UNIT], self::$requested);
        $this->assertEqualsCanonicalizing(
            ['subscriber', 'stake_holder', 'quantity_holder', 'attribute_holder'],
            get_userdata($checkedId)->roles
        );
    }

    public function test_a_quantity_above_the_php_integer_range_counts_as_held(): void
    {
        $checkedId = self::factory()->user->create(['role' => 'subscriber']);
        update_user_meta($checkedId, 'cardanopress_connected_stake', self::STAKE);

        (new Actions())->setupHooks();
        do_action('cardanopress_wallet_status_checks', new WP_User($checkedId));
        do_action('cardanopress_associated_assets', self::STAKE, [
            ['unit' => self::UNIT, 'quantity' => '18446744073709551615'],
        ], 1);

        clean_user_cache($checkedId);

        $this->assertContains('quantity_holder', get_userdata($checkedId)->roles);
    }
}
