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
use stdClass;
use WP_UnitTestCase;
use WP_User;

class ActionsTest extends WP_UnitTestCase
{
    private const STAKE = 'stake1uholder';
    private const POLICY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const UNIT = self::POLICY . '546f6b656e';
    private const OTHER_UNIT = self::POLICY . '4f74686572';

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

    /**
     * Replaces the settings with these rules. A list not given holds what the settings form saves for it when
     * the form was never filled in.
     *
     * @param array<string, array<int, array<string, string>>> $rules
     */
    private function saveRules(array $rules): void
    {
        update_option('cp-roles-manager', array_merge([
            'token_quantity_access' => [['count' => '1']],
            'token_attribute_access' => [
                ['name' => '', 'role' => '', 'id' => '', 'location' => '', 'key' => '', 'value' => ''],
            ],
            'stake_address_access' => [['name' => '', 'role' => '', 'id' => '']],
        ], $rules));

        $this->newRequest();
    }

    /** @return array<string, array{array<int, array<string, string>>}> */
    public function for_stake_address_rules_after_an_unfinished_one(): array
    {
        $unfinished = ['name' => 'later'];
        $otherWallet = ['role' => 'editor', 'id' => 'stake1uother'];
        $thisWallet = ['role' => 'stake_holder', 'id' => self::STAKE];

        return [
            "another wallet's rule comes first" => [[$unfinished, $otherWallet, $thisWallet]],
            'it is the only finished rule' => [[$unfinished, $thisWallet]],
        ];
    }

    /**
     * @dataProvider for_stake_address_rules_after_an_unfinished_one
     * @param array<int, array<string, string>> $rules
     */
    public function test_a_stake_address_rule_after_an_unfinished_one_gives_its_own_role(array $rules): void
    {
        $userId = $this->walletUser();
        $this->saveRules(['stake_address_access' => $rules]);

        (new Actions())->setupHooks();
        $this->checkWallet($userId, [[]]);

        $this->assertEqualsCanonicalizing(['subscriber', 'stake_holder'], $this->rolesOf($userId));
        $this->assertSame(['stake_holder'], $this->recordedFor($userId));
    }

    /** @return array<string, array{array<int, array<string, string>>, string, string[]}> */
    public function for_token_quantity_rules_after_an_unfinished_one(): array
    {
        $unfinished = ['count' => '1'];
        $rule = static function (string $role, string $unit, string $count): array {
            return ['role' => $role, 'id' => $unit, 'count' => $count];
        };

        return [
            "another token's rule comes first" => [
                [$unfinished, $rule('editor', self::OTHER_UNIT, '1'), $rule('quantity_holder', self::UNIT, '5')],
                '10',
                ['quantity_holder'],
            ],
            'it is the only finished rule' => [
                [$unfinished, $rule('quantity_holder', self::UNIT, '5')],
                '10',
                ['quantity_holder'],
            ],
            "the wallet meets only the other token's count" => [
                [
                    $unfinished,
                    $rule('quantity_holder', self::OTHER_UNIT, '1'),
                    $rule('quantity_holder', self::UNIT, '100'),
                ],
                '5',
                [],
            ],
            "the wallet meets its count, not the other token's" => [
                [
                    $unfinished,
                    $rule('quantity_holder', self::OTHER_UNIT, '100'),
                    $rule('quantity_holder', self::UNIT, '1'),
                ],
                '5',
                ['quantity_holder'],
            ],
        ];
    }

    /**
     * @dataProvider for_token_quantity_rules_after_an_unfinished_one
     * @param array<int, array<string, string>> $rules
     * @param string[] $expected
     */
    public function test_a_token_quantity_rule_after_an_unfinished_one_gives_its_own_role_by_its_own_count(
        array $rules,
        string $held,
        array $expected
    ): void {
        $userId = $this->walletUser();
        $this->saveRules(['token_quantity_access' => $rules]);

        (new Actions())->setupHooks();
        $this->checkWallet($userId, [[['unit' => self::UNIT, 'quantity' => $held]]]);

        $this->assertEqualsCanonicalizing(array_merge(['subscriber'], $expected), $this->rolesOf($userId));
        $this->assertSame($expected, $this->recordedFor($userId));
    }

    /**
     * The shapes the settings form saves: a field left empty is missing, or an empty string in a form saved untouched.
     *
     * @return array<string, array{string, array<string, string>}>
     */
    public function for_unfinished_rule(): array
    {
        $stake = 'stake_address_access';
        $quantity = 'token_quantity_access';

        return [
            'stake address, only a label' => [$stake, ['name' => 'later']],
            'stake address, no address' => [$stake, ['name' => 'later', 'role' => 'author']],
            'stake address, no role' => [$stake, ['name' => 'later', 'id' => self::STAKE]],
            'stake address, empty strings' => [$stake, ['name' => '', 'role' => '', 'id' => '']],
            'token quantity, only the default count' => [$quantity, ['count' => '1']],
            'token quantity, no unit' => [$quantity, ['role' => 'author', 'count' => '1']],
            'token quantity, no role' => [$quantity, ['id' => self::UNIT, 'count' => '1']],
            'token quantity, no count' => [$quantity, ['role' => 'author', 'id' => self::UNIT]],
        ];
    }

    /**
     * @dataProvider for_unfinished_rule
     * @param array<string, string> $unfinished
     */
    public function test_an_unfinished_rule_gives_no_role_wherever_it_sits_among_finished_ones(
        string $list,
        array $unfinished
    ): void {
        $userId = $this->walletUser();
        $finished = [
            'stake_address_access' => [
                ['role' => 'stake_holder', 'id' => self::STAKE],
                ['role' => 'editor', 'id' => self::STAKE],
            ],
            'token_quantity_access' => [
                ['role' => 'quantity_holder', 'id' => self::UNIT, 'count' => '5'],
                ['role' => 'editor', 'id' => self::OTHER_UNIT, 'count' => '100'],
            ],
        ][$list];
        $this->saveRules([$list => [$unfinished, $finished[0], $unfinished, $finished[1], $unfinished]]);

        (new Actions())->setupHooks();
        $this->checkWallet($userId, [[
            ['unit' => self::UNIT, 'quantity' => '10'],
            ['unit' => self::OTHER_UNIT, 'quantity' => '100'],
        ]]);

        $expected = array_column($finished, 'role');
        $this->assertEqualsCanonicalizing(array_merge(['subscriber'], $expected), $this->rolesOf($userId));
        $this->assertEqualsCanonicalizing($expected, $this->recordedFor($userId));
    }

    public function test_a_wrong_role_recorded_because_of_an_unfinished_rule_is_replaced_by_the_right_one(): void
    {
        $userId = $this->walletUser(['subscriber', 'editor', 'author']);
        update_user_option($userId, Actions::GIVEN_ROLES, ['editor', 'author']);
        $this->saveRules([
            'stake_address_access' => [
                ['name' => 'later'],
                ['role' => 'editor', 'id' => 'stake1uother'],
                ['role' => 'stake_holder', 'id' => self::STAKE],
            ],
            'token_quantity_access' => [
                ['count' => '1'],
                ['role' => 'author', 'id' => self::OTHER_UNIT, 'count' => '1'],
                ['role' => 'quantity_holder', 'id' => self::UNIT, 'count' => '5'],
            ],
        ]);

        (new Actions())->setupHooks();
        $this->checkWallet($userId, [[['unit' => self::UNIT, 'quantity' => '10']]]);

        $this->assertEqualsCanonicalizing(
            ['subscriber', 'stake_holder', 'quantity_holder'],
            $this->rolesOf($userId)
        );
        $this->assertEqualsCanonicalizing(['stake_holder', 'quantity_holder'], $this->recordedFor($userId));
    }

    /**
     * Core asks which roles to leave with a user it is about to take one from.
     *
     * @param mixed $roles
     * @return mixed
     */
    private function keptRoles(int $userId, $roles = [])
    {
        return apply_filters('cardanopress_kept_roles', $roles, new WP_User($userId));
    }

    /** @return array<string, array{string, array<string, string>, bool, bool}> */
    public function for_judged_rule(): array
    {
        $attribute = [
            'role' => 'attribute_holder',
            'id' => self::POLICY,
            'location' => 'onchain_metadata',
            'key' => 'tier',
            'value' => 'gold',
        ];
        $rules = [
            'stake address, met' => ['stake_address_access', ['role' => 'stake_holder', 'id' => self::STAKE], true],
            'stake address, not met' => [
                'stake_address_access',
                ['role' => 'stake_holder', 'id' => 'stake1uother'],
                false,
            ],
            'token quantity, met' => [
                'token_quantity_access',
                ['role' => 'quantity_holder', 'id' => self::UNIT, 'count' => '10'],
                true,
            ],
            'token quantity, not met' => [
                'token_quantity_access',
                ['role' => 'quantity_holder', 'id' => self::UNIT, 'count' => '11'],
                false,
            ],
            'token attribute, met' => ['token_attribute_access', $attribute, true],
            'token attribute, not met' => [
                'token_attribute_access',
                array_merge($attribute, ['value' => 'silver']),
                false,
            ],
        ];
        $cases = [];

        foreach ($rules as $name => $rule) {
            $cases[$name . ', role not held'] = array_merge($rule, [false]);
            $cases[$name . ', role held'] = array_merge($rule, [true]);
        }

        return $cases;
    }

    /**
     * @dataProvider for_judged_rule
     * @param array<string, string> $rule
     */
    public function test_after_a_complete_check_only_the_role_of_a_met_rule_is_kept(
        string $list,
        array $rule,
        bool $met,
        bool $held
    ): void {
        $userId = $this->walletUser($held ? ['subscriber', $rule['role']] : ['subscriber']);
        $this->saveRules([$list => [$rule]]);

        (new Actions())->setupHooks();
        $this->checkWallet($userId, [[['unit' => self::UNIT, 'quantity' => '10']]]);

        $this->assertSame($met ? [$rule['role']] : [], $this->keptRoles($userId));
    }

    /** @return array<string, array{array<string, int>, array<int, array<int, array<string, string>>>}> */
    public function for_unread_check(): array
    {
        $named = ['unit' => self::UNIT, 'quantity' => '1'];

        return [
            'an asset page request failed' => [['accounts' => 500], [[]]],
            'an asset details request failed' => [['assets' => 500], [[$named]]],
            'an asset details request failed before the last page' => [
                ['assets' => 500],
                [array_merge([$named], array_slice($this->fullPage(), 1)), []],
            ],
            'core stopped at its page cap' => [[], [$this->fullPage()]],
        ];
    }

    /**
     * @dataProvider for_unread_check
     * @param array<string, int> $statuses
     * @param array<int, array<int, array{unit: string, quantity: string}>> $pages
     */
    public function test_after_an_incomplete_check_the_roles_of_finished_token_rules_are_kept_too(
        array $statuses,
        array $pages
    ): void {
        $userId = $this->walletUser();
        $attribute = ['id' => str_repeat('c', 56), 'location' => 'metadata', 'key' => 'tier', 'value' => 'gold'];
        $this->saveRules([
            'stake_address_access' => [
                ['role' => 'stake_holder', 'id' => 'stake1uother'],
                ['role' => 'contributor', 'id' => self::STAKE],
                ['role' => 'author'],
            ],
            'token_quantity_access' => [
                ['count' => '1'],
                ['role' => 'quantity_holder', 'id' => self::OTHER_UNIT, 'count' => '5'],
                ['role' => 'author', 'id' => self::OTHER_UNIT],
            ],
            'token_attribute_access' => [
                array_merge($attribute, ['role' => 'attribute_holder']),
                array_merge($attribute, ['role' => 'author', 'value' => '']),
                array_merge($attribute, ['role' => 'editor', 'id' => self::POLICY]),
            ],
        ]);

        (new Actions())->setupHooks();
        self::$statuses = $statuses;
        $this->checkWallet($userId, $pages);

        $this->assertEqualsCanonicalizing(
            ['contributor', 'quantity_holder', 'attribute_holder', 'editor'],
            $this->keptRoles($userId)
        );
    }

    /** @return array<string, array{mixed}> */
    public function for_earlier_answer(): array
    {
        return [
            'an empty list' => [[]],
            "another callback's role" => [['author']],
            'null' => [null],
            'a string' => ['author'],
            'a list with gaps and entries that are no role names' => [[3 => 'author', 7 => '', 9 => null]],
        ];
    }

    /**
     * @dataProvider for_earlier_answer
     * @param mixed $answer
     */
    public function test_the_answer_for_a_user_not_being_checked_is_left_as_it_is($answer): void
    {
        $checkedId = $this->walletUser();
        $otherId = $this->walletUser();

        (new Actions())->setupHooks();

        $this->assertSame($answer, $this->keptRoles($checkedId, $answer), 'before any check');

        $this->checkWallet($checkedId, [[['unit' => self::UNIT, 'quantity' => '10']]]);

        $this->assertSame($answer, $this->keptRoles($otherId, $answer), 'after a complete check');

        self::$statuses['accounts'] = 500;
        $this->checkWallet($checkedId, [[]]);

        $this->assertSame($answer, $this->keptRoles($otherId, $answer), 'after an incomplete check');
    }

    public function test_each_user_of_the_hourly_batch_keeps_only_their_own_roles(): void
    {
        $firstId = $this->walletUser();
        $secondId = $this->walletUser();

        (new Actions())->setupHooks();
        self::$statuses['assets'] = 500;
        $this->checkWallet($firstId, [[['unit' => self::UNIT, 'quantity' => '10']]]);

        $this->assertEqualsCanonicalizing(
            ['stake_holder', 'quantity_holder', 'attribute_holder'],
            array_unique($this->keptRoles($firstId))
        );

        self::$statuses = [];
        $this->checkWallet($secondId, [[]]);

        $this->assertSame(['stake_holder'], $this->keptRoles($secondId));
        $this->assertSame([], $this->keptRoles($firstId));

        self::$statuses['accounts'] = 500;
        $this->checkWallet($firstId, [[]]);

        $this->assertEqualsCanonicalizing(
            ['stake_holder', 'quantity_holder', 'attribute_holder'],
            $this->keptRoles($firstId)
        );
    }

    /** @dataProvider for_testnet_roles_allowed */
    public function test_roles_are_kept_on_a_test_network_only_where_the_site_allows_them(bool $allowed): void
    {
        $userId = $this->walletUser();

        (new Actions())->setupHooks();
        $this->checkWallet($userId, [[['unit' => self::UNIT, 'quantity' => '10']]]);

        update_user_meta($userId, 'cardanopress_connected_network', 'testnet');
        add_filter('cardanopress_allow_testnet_roles', $allowed ? '__return_true' : '__return_false');
        $this->checkWallet($userId, [[['unit' => self::UNIT, 'quantity' => '10']]]);

        $this->assertEqualsCanonicalizing(
            $allowed ? ['author', 'stake_holder', 'quantity_holder', 'attribute_holder'] : ['author'],
            $this->keptRoles($userId, ['author'])
        );

        if (! $allowed) {
            $this->assertNull($this->keptRoles($userId, null));
        }
    }

    /** @return array<string, array{mixed, string[]}> */
    public function for_answer_of_an_earlier_callback(): array
    {
        $mixed = [
            3 => 'author',
            7 => '',
            'other' => 'editor',
            9 => null,
            10 => 5,
            11 => true,
            12 => ['contributor'],
            13 => new stdClass(),
        ];

        return [
            'a role' => [['author'], ['author', 'stake_holder']],
            'null' => [null, ['stake_holder']],
            'a string' => ['author', ['stake_holder']],
            'an array with gaps and entries that are no role names' => [$mixed, ['author', 'editor', 'stake_holder']],
        ];
    }

    /**
     * @dataProvider for_answer_of_an_earlier_callback
     * @param mixed $answer
     * @param string[] $expected
     */
    public function test_the_role_names_an_earlier_callback_lists_stay_in_the_answer($answer, array $expected): void
    {
        $userId = $this->walletUser();
        add_filter('cardanopress_kept_roles', static function () use ($answer) {
            return $answer;
        }, 9);

        (new Actions())->setupHooks();
        $this->checkWallet($userId, [[]]);

        $this->assertSame($expected, $this->keptRoles($userId));
    }
}
