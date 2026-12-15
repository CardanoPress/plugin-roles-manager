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

    /** @var array<string, int> the status the stub answers, by the endpoint's first segment */
    public static array $statuses = [];

    /** @var array<int, array<int, array{unit: string, quantity: string}>> the asset pages the stub answers */
    public static array $pages = [];

    public static function set_up_before_class(): void
    {
        parent::set_up_before_class();

        $root = dirname(__DIR__, 2);

        require_once $root . '/dependencies/vendor/autoload_packages.php';
        require_once $root . '/.cache/cardanopress/dependencies/vendor/autoload_packages.php';
    }

    /** The settings are read once per request, so a test that changes them starts a new one. */
    private function newRequest(): void
    {
        new Application(dirname(__DIR__, 2) . '/cardanopress-roles-manager.php');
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

        $this->newRequest();

        self::$requested = [];
        self::$statuses = [];
        self::$pages = [];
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
                $status = ActionsTest::$statuses[strtok($endpoint, '/')] ?? 200;

                if (200 !== $status) {
                    return ['status_code' => $status, 'data' => ['error' => 'stubbed failure']];
                }

                if (0 === strpos($endpoint, 'accounts/')) {
                    $page = $options['query']['page'] ?? 1;

                    return ['status_code' => 200, 'data' => ActionsTest::$pages[$page - 1] ?? []];
                }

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
        $checkedId = $this->walletUser();
        $otherId = self::factory()->user->create(['role' => 'subscriber']);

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
        $checkedId = $this->walletUser();
        $otherId = self::factory()->user->create(['role' => 'subscriber']);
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
        $checkedId = $this->walletUser();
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
        $checkedId = $this->walletUser();

        (new Actions())->setupHooks();
        do_action('cardanopress_wallet_status_checks', new WP_User($checkedId));
        do_action('cardanopress_associated_assets', self::STAKE, [
            ['unit' => self::UNIT, 'quantity' => '18446744073709551615'],
        ], 1);

        clean_user_cache($checkedId);

        $this->assertContains('quantity_holder', get_userdata($checkedId)->roles);
    }

    /** @param string[] $roles */
    private function walletUser(array $roles = ['subscriber']): int
    {
        $userId = self::factory()->user->create(['role' => array_shift($roles)]);
        $user = new WP_User($userId);

        foreach ($roles as $role) {
            $user->add_role($role);
        }

        update_user_meta($userId, 'cardanopress_connected_stake', self::STAKE);
        update_user_meta($userId, 'cardanopress_connected_network', 'mainnet');

        return $userId;
    }

    /** @return array<int, array{unit: string, quantity: string}> */
    private function fullPage(): array
    {
        return array_map(function (int $index): array {
            return ['unit' => str_repeat('d', 56) . sprintf('%04x', $index), 'quantity' => '1'];
        }, range(1, 100));
    }

    /**
     * Checks the wallet as core does: the wallet hook with core's chain client, then each asset page as
     * that client read it.
     *
     * @param array<int, array<int, array{unit: string, quantity: string}>> $pages
     */
    private function checkWallet(int $userId, array $pages): void
    {
        self::$pages = $pages;
        $chain = new Blockfrost('mainnet');

        do_action('cardanopress_wallet_status_checks', new WP_User($userId), $chain);

        foreach (array_keys($pages) as $index) {
            $page = $index + 1;
            $response = $chain->associatedAssets(self::STAKE, $page);

            do_action('cardanopress_associated_assets', self::STAKE, $response, $page);
        }

        clean_user_cache($userId);
    }

    /** @return string[] */
    private function rolesOf(int $userId): array
    {
        return get_userdata($userId)->roles;
    }

    /** @return string[] */
    private function recordedFor(int $userId): array
    {
        $recorded = get_user_option(Actions::GIVEN_ROLES, $userId);

        return is_array($recorded) ? $recorded : [];
    }

    /** @return array<string, array{bool}> */
    public function for_role_still_held(): array
    {
        return [
            'the user still holds the role' => [true],
            "core's Managed Roles took the role first, as at sign-in" => [false],
        ];
    }

    /** @dataProvider for_role_still_held */
    public function test_a_role_it_gave_is_taken_back_once_no_rule_grants_it(bool $stillHeld): void
    {
        $userId = $this->walletUser();

        (new Actions())->setupHooks();
        $this->checkWallet($userId, [[['unit' => self::UNIT, 'quantity' => '10']]]);

        $given = ['stake_holder', 'quantity_holder', 'attribute_holder'];
        $this->assertEqualsCanonicalizing(array_merge(['subscriber'], $given), $this->rolesOf($userId));
        $this->assertEqualsCanonicalizing($given, $this->recordedFor($userId));

        if (! $stillHeld) {
            (new WP_User($userId))->remove_role('quantity_holder');
        }

        $this->checkWallet($userId, [[]]);

        $this->assertEqualsCanonicalizing(['subscriber', 'stake_holder'], $this->rolesOf($userId));
        $this->assertSame(['stake_holder'], $this->recordedFor($userId));
    }

    public function test_a_role_it_did_not_give_is_kept(): void
    {
        // Held before the rules matched: given by an admin, another plugin, or a release that recorded nothing.
        $userId = $this->walletUser(['subscriber', 'quantity_holder', 'attribute_holder']);

        (new Actions())->setupHooks();
        $this->checkWallet($userId, [[['unit' => self::UNIT, 'quantity' => '10']]]);

        $this->assertSame(['stake_holder'], $this->recordedFor($userId));

        $this->checkWallet($userId, [[]]);

        $this->assertEqualsCanonicalizing(
            ['subscriber', 'stake_holder', 'quantity_holder', 'attribute_holder'],
            $this->rolesOf($userId)
        );
    }

    public function test_a_deleted_rule_takes_back_the_role_it_gave(): void
    {
        $userId = $this->walletUser();

        (new Actions())->setupHooks();
        $this->checkWallet($userId, [[['unit' => self::UNIT, 'quantity' => '10']]]);

        $options = get_option('cp-roles-manager');
        $options['token_quantity_access'] = [['role' => 'quantity_holder', 'id' => str_repeat('e', 56), 'count' => 1]];
        update_option('cp-roles-manager', $options);
        remove_all_actions('cardanopress_wallet_status_checks');
        remove_all_actions('cardanopress_associated_assets');
        $this->newRequest();
        (new Actions())->setupHooks();

        $this->checkWallet($userId, [[['unit' => self::UNIT, 'quantity' => '10']]]);

        $this->assertEqualsCanonicalizing(['subscriber', 'stake_holder', 'attribute_holder'], $this->rolesOf($userId));
        $this->assertEqualsCanonicalizing(['stake_holder', 'attribute_holder'], $this->recordedFor($userId));
    }

    public function test_a_role_from_a_later_asset_page_is_kept_and_taken_back_after_the_last_page(): void
    {
        $userId = $this->walletUser();

        (new Actions())->setupHooks();
        $this->checkWallet($userId, [[['unit' => self::UNIT, 'quantity' => '10']]]);
        $this->checkWallet($userId, [$this->fullPage(), [['unit' => self::UNIT, 'quantity' => '10']]]);

        $this->assertContains('quantity_holder', $this->rolesOf($userId));

        $this->checkWallet($userId, [$this->fullPage(), []]);

        $this->assertNotContains('quantity_holder', $this->rolesOf($userId));
    }

    public function test_an_incomplete_check_leaves_the_next_user_of_the_hourly_batch_complete(): void
    {
        $firstId = $this->walletUser();
        $secondId = $this->walletUser();

        (new Actions())->setupHooks();
        $this->checkWallet($firstId, [[['unit' => self::UNIT, 'quantity' => '10']]]);
        $this->checkWallet($secondId, [[['unit' => self::UNIT, 'quantity' => '10']]]);

        self::$statuses['accounts'] = 500;
        $this->checkWallet($firstId, [[]]);
        self::$statuses = [];
        $this->checkWallet($secondId, [[]]);

        $this->assertContains('quantity_holder', $this->rolesOf($firstId));
        $this->assertNotContains('quantity_holder', $this->rolesOf($secondId));
    }

    /** @return array<string, array{bool}> */
    public function for_testnet_roles_allowed(): array
    {
        return [
            'the site allows testnet roles' => [true],
            'the site does not allow testnet roles' => [false],
        ];
    }

    /** @dataProvider for_testnet_roles_allowed */
    public function test_a_testnet_wallet_gets_roles_only_where_the_site_allows_them(bool $allowed): void
    {
        $userId = $this->walletUser();
        update_user_meta($userId, 'cardanopress_connected_network', 'testnet');
        add_filter('cardanopress_allow_testnet_roles', $allowed ? '__return_true' : '__return_false');

        (new Actions())->setupHooks();
        $this->checkWallet($userId, [[['unit' => self::UNIT, 'quantity' => '10']]]);

        $given = $allowed ? ['stake_holder', 'quantity_holder', 'attribute_holder'] : [];
        $this->assertEqualsCanonicalizing(array_merge(['subscriber'], $given), $this->rolesOf($userId));
        $this->assertEqualsCanonicalizing($given, $this->recordedFor($userId));
        $this->assertSame($allowed, in_array('assets/' . self::UNIT, self::$requested, true));
    }

    /** @dataProvider for_testnet_roles_allowed */
    public function test_a_testnet_wallet_loses_the_roles_it_was_given_unless_the_site_allows_them(bool $allowed): void
    {
        // An earlier release gave this one, unrecorded.
        $userId = $this->walletUser(['subscriber', 'attribute_holder']);

        (new Actions())->setupHooks();
        $this->checkWallet($userId, [[['unit' => self::UNIT, 'quantity' => '10']]]);

        $this->assertEqualsCanonicalizing(['stake_holder', 'quantity_holder'], $this->recordedFor($userId));

        update_user_meta($userId, 'cardanopress_connected_network', 'testnet');
        add_filter('cardanopress_allow_testnet_roles', $allowed ? '__return_true' : '__return_false');
        $this->checkWallet($userId, [[['unit' => self::UNIT, 'quantity' => '10']]]);

        $recorded = $allowed ? ['stake_holder', 'quantity_holder'] : [];
        $this->assertEqualsCanonicalizing(
            array_merge(['subscriber', 'attribute_holder'], $recorded),
            $this->rolesOf($userId)
        );
        $this->assertEqualsCanonicalizing($recorded, $this->recordedFor($userId));
    }

    /** @return array<string, array{string}> */
    public function for_incomplete_check(): array
    {
        return [
            'an asset page request failed' => ['page'],
            'an asset details request failed' => ['details'],
            'core stopped at its page cap' => ['cap'],
            "core's chain client is unknown" => ['client'],
        ];
    }

    /** @dataProvider for_incomplete_check */
    public function test_nothing_is_taken_back_after_an_incomplete_check(string $failure): void
    {
        $userId = $this->walletUser();

        (new Actions())->setupHooks();
        $this->checkWallet($userId, [[['unit' => self::UNIT, 'quantity' => '10']]]);

        if ('page' === $failure) {
            self::$statuses['accounts'] = 500;
            $this->checkWallet($userId, [[]]);
        } elseif ('details' === $failure) {
            self::$statuses['assets'] = 500;
            $this->checkWallet($userId, [[['unit' => self::UNIT, 'quantity' => '1']]]);
        } elseif ('cap' === $failure) {
            $this->checkWallet($userId, [$this->fullPage()]);
        } else {
            do_action('cardanopress_wallet_status_checks', new WP_User($userId));
            do_action('cardanopress_associated_assets', self::STAKE, [], 1);
            clean_user_cache($userId);
        }

        $this->assertEqualsCanonicalizing(
            ['subscriber', 'stake_holder', 'quantity_holder', 'attribute_holder'],
            $this->rolesOf($userId)
        );
        $this->assertEqualsCanonicalizing(
            ['stake_holder', 'quantity_holder', 'attribute_holder'],
            $this->recordedFor($userId)
        );
    }
}
