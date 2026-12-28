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
    private const OTHER_UNIT = self::POLICY . '4f74686572';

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

    public function test_a_quantity_above_the_php_integer_range_counts_as_held(): void
    {
        $userId = $this->walletUser();

        (new Actions())->setupHooks();
        $this->checkWallet($userId, [['unit' => self::UNIT, 'quantity' => '18446744073709551615']]);

        $this->assertContains('quantity_holder', $this->rolesOf($userId));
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

        return $userId;
    }

    /**
     * Checks the wallet as core does: the wallet hook, then the assets it holds.
     *
     * @param array<int, array{unit: string, quantity: string}> $assets
     */
    private function checkWallet(int $userId, array $assets): void
    {
        do_action('cardanopress_wallet_status_checks', new WP_User($userId));
        do_action('cardanopress_associated_assets', self::STAKE, $assets, 1);
        clean_user_cache($userId);
    }

    /** @return string[] */
    private function rolesOf(int $userId): array
    {
        return get_userdata($userId)->roles;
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
        $this->checkWallet($userId, []);

        $this->assertEqualsCanonicalizing(['subscriber', 'stake_holder'], $this->rolesOf($userId));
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
        $this->checkWallet($userId, [['unit' => self::UNIT, 'quantity' => $held]]);

        $this->assertEqualsCanonicalizing(array_merge(['subscriber'], $expected), $this->rolesOf($userId));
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
        $this->checkWallet($userId, [
            ['unit' => self::UNIT, 'quantity' => '10'],
            ['unit' => self::OTHER_UNIT, 'quantity' => '100'],
        ]);

        $expected = array_column($finished, 'role');
        $this->assertEqualsCanonicalizing(array_merge(['subscriber'], $expected), $this->rolesOf($userId));
    }

    public function test_a_wrong_role_already_given_is_kept_next_to_the_right_one(): void
    {
        // Given roles are not recorded, so a wrong one looks the same as a role an admin chose.
        $userId = $this->walletUser(['subscriber', 'editor', 'author']);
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
        $this->checkWallet($userId, [['unit' => self::UNIT, 'quantity' => '10']]);

        $this->assertEqualsCanonicalizing(
            ['subscriber', 'editor', 'author', 'stake_holder', 'quantity_holder'],
            $this->rolesOf($userId)
        );
    }
}
