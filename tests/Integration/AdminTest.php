<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use CardanoPress\RolesManager\Admin;
use CardanoPress\RolesManager\Application;
use DOMDocument;
use DOMElement;
use DOMXPath;
use WP_UnitTestCase;

class AdminTest extends WP_UnitTestCase
{
    private const RULES = [
        'stake_address_access' => ['name' => 'Founder', 'id' => 'stake1uholder'],
        'token_quantity_access' => ['name' => 'Pass', 'id' => 'aa41', 'count' => '5'],
        'token_attribute_access' => [
            'name' => 'Tier',
            'id' => 'aa',
            'location' => 'metadata',
            'key' => 'tier',
            'value' => 'gold',
        ],
    ];

    private const SITE_ROLES = ['administrator', 'editor', 'author', 'contributor', 'subscriber'];

    public static function set_up_before_class(): void
    {
        parent::set_up_before_class();

        require_once dirname(__DIR__, 2) . '/dependencies/vendor/autoload_packages.php';
    }

    /**
     * Renders the settings form of a new request, for the saved rules. The boxes are built on init, which
     * the suite has already run, so it runs again with this plugin's callbacks only.
     *
     * @param array<string, array<int, array<string, mixed>>> $saved
     */
    private function form(array $saved): DOMXPath
    {
        update_option(Admin::OPTION_KEY, $saved);
        remove_all_actions('init');
        remove_all_actions('themeplate_settings_' . Admin::OPTION_KEY . '_normal');

        (new Application(dirname(__DIR__, 2) . '/cardanopress-roles-manager.php'))->setupHooks();
        do_action('init');

        ob_start();
        do_action('themeplate_settings_' . Admin::OPTION_KEY . '_normal', Admin::OPTION_KEY);

        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="utf-8"?>' . ob_get_clean(), LIBXML_NOERROR);

        return new DOMXPath($document);
    }

    /**
     * @param int|string $row the rule's position, or `i-x` for the hidden row new rules are copied from
     * @return array<string, string> label by value
     */
    private function shownRoles(DOMXPath $form, string $type, $row, string $predicate = ''): array
    {
        $name = sprintf('%s[%s][%s][role]', Admin::OPTION_KEY, $type, $row);
        $roles = [];

        $this->assertCount(1, $form->query("//select[@name='$name']"));

        foreach ($form->query("//select[@name='$name']/option$predicate") as $option) {
            $this->assertInstanceOf(DOMElement::class, $option);
            $this->assertArrayNotHasKey($option->getAttribute('value'), $roles);

            $roles[$option->getAttribute('value')] = $option->textContent;
        }

        return $roles;
    }

    /** @param int|string $row */
    private function shownCount(DOMXPath $form, $row): string
    {
        $name = sprintf('%s[token_quantity_access][%s][count]', Admin::OPTION_KEY, $row);
        $field = $form->query("//input[@name='$name']")->item(0);

        $this->assertInstanceOf(DOMElement::class, $field);

        return $field->getAttribute('value');
    }

    /** @return array<string, array{string}> */
    public function for_rule_type(): array
    {
        return [
            'stake address' => ['stake_address_access'],
            'token quantity' => ['token_quantity_access'],
            'token attribute' => ['token_attribute_access'],
        ];
    }

    /** @dataProvider for_rule_type */
    public function test_a_removed_role_stays_the_choice_of_the_rule_that_names_it(string $type): void
    {
        $form = $this->form([$type => [['role' => 'vip'] + self::RULES[$type]]]);

        $this->assertSame(['vip' => 'vip (no longer registered)'], $this->shownRoles($form, $type, 0, '[@selected]'));
        $this->assertSame(array_merge(self::SITE_ROLES, ['vip']), array_keys($this->shownRoles($form, $type, 0)));

        foreach (array_diff(array_keys(self::RULES), [$type]) as $other) {
            $this->assertSame(array_merge([''], self::SITE_ROLES), array_keys($this->shownRoles($form, $other, 0)));
            $this->assertSame(array_merge([''], self::SITE_ROLES), array_keys($this->shownRoles($form, $other, 'i-x')));
        }
    }

    /** @dataProvider for_rule_type */
    public function test_a_removed_role_is_not_listed_once_no_rule_names_it(string $type): void
    {
        $form = $this->form([$type => [['role' => 'vip'] + self::RULES[$type]]]);

        $this->assertArrayHasKey('vip', $this->shownRoles($form, $type, 'i-x'));

        $form = $this->form([$type => [['role' => 'editor'] + self::RULES[$type]]]);

        $this->assertSame(['editor' => 'Editor'], $this->shownRoles($form, $type, 0, '[@selected]'));
        $this->assertSame(self::SITE_ROLES, array_keys($this->shownRoles($form, $type, 0)));
        $this->assertSame(array_merge([''], self::SITE_ROLES), array_keys($this->shownRoles($form, $type, 'i-x')));
    }

    /** @dataProvider for_rule_type */
    public function test_a_rule_without_a_role_and_a_new_rule_start_on_the_empty_choice(string $type): void
    {
        $form = $this->form([$type => [self::RULES[$type], ['role' => 'vip'] + self::RULES[$type]]]);

        foreach ([0, 'i-x'] as $row) {
            $selected = $this->shownRoles($form, $type, $row, '[@selected]');

            $this->assertSame([''], array_keys($selected));
            $this->assertStringContainsString('Select', $selected['']);
        }
    }

    /** @dataProvider for_rule_type */
    public function test_a_saved_administrator_rule_stays_administrator(string $type): void
    {
        $form = $this->form([$type => [['role' => 'administrator'] + self::RULES[$type]]]);

        $this->assertSame(['administrator' => 'Administrator'], $this->shownRoles($form, $type, 0, '[@selected]'));
        $this->assertArrayHasKey('administrator', $this->shownRoles($form, $type, 'i-x'));
    }

    public function test_a_damaged_role_does_not_stop_the_site(): void
    {
        // The role lists are built on init, so an error there would take every page down.
        $form = $this->form(['stake_address_access' => [
            ['role' => ['vip'], 'id' => 'stake1uholder'],
            ['role' => 'vip', 'id' => 'stake1uholder'],
        ]]);

        $this->assertSame(
            ['vip' => 'vip (no longer registered)'],
            $this->shownRoles($form, 'stake_address_access', 1, '[@selected]')
        );
    }

    public function test_a_rule_saved_without_a_count_shows_an_empty_count(): void
    {
        $form = $this->form(['token_quantity_access' => [
            ['name' => 'Pass', 'role' => 'editor', 'id' => 'aa41'],
            ['name' => 'Pass', 'role' => 'author', 'id' => 'aa42', 'count' => '5'],
        ]]);

        $this->assertSame('', $this->shownCount($form, 0));
        $this->assertSame('5', $this->shownCount($form, 1));
    }

    public function test_a_new_quantity_rule_starts_at_a_count_of_one(): void
    {
        $form = $this->form([]);

        $this->assertSame('1', $this->shownCount($form, 0));
        $this->assertSame('1', $this->shownCount($form, 'i-x'));
    }
}
