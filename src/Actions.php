<?php

/**
 * @package ThemePlate
 * @since   0.1.0
 */

namespace CardanoPress\RolesManager;

use CardanoPress\Helpers\WalletHelper;
use CardanoPress\Interfaces\HookInterface;
use PBWebDev\CardanoPress\Blockfrost;
use PBWebDev\CardanoPress\Profile;
use WP_User;

class Actions implements HookInterface
{
    /** User option listing the roles Roles Manager gave, the only roles it ever takes back. */
    public const GIVEN_ROLES = 'cp_roles_manager_given_roles';

    /** Core reads a wallet's assets in pages of this size, and stops at the first shorter page. */
    protected const ASSETS_PAGE_SIZE = 100;

    protected Application $application;

    /** The user whose wallet core is checking. Core reports that wallet's assets right after. */
    protected ?WP_User $checkedUser = null;

    /** Core's chain client for the check, which holds the status of each asset page it reports. */
    protected ?Blockfrost $chain = null;

    /** @var string[] the roles the rules grant in the check so far */
    protected array $granted = [];

    /** Whether every chain request of the check so far succeeded. */
    protected bool $complete = true;

    /** Whether the check has read everything the token rules need, so that a role not granted is not earned. */
    protected bool $judged = false;

    public function __construct()
    {
        $this->application = Application::getInstance();
    }

    public function setupHooks(): void
    {
        add_action('cardanopress_wallet_status_checks', [$this, 'checkWallet'], 10, 2);
        add_action('cardanopress_associated_assets', [$this, 'checkAssets'], 10, 2);
        add_filter('cardanopress_kept_roles', [$this, 'keepRoles'], 10, 2);
    }

    public function checkWallet(WP_User $user, ?Blockfrost $chain = null): void
    {
        // The hourly re-check runs every user through the same instance.
        $this->checkedUser = $user;
        $this->chain = $chain;
        $this->granted = [];
        $this->complete = true;
        $this->judged = false;

        $userProfile = new Profile($user);

        // Nothing is granted, so the recorded roles go too, or a holder could keep them through a test wallet.
        if (! $this->canHandleRoles($userProfile->connectedNetwork())) {
            $this->checkedUser = null;

            $this->takeBackUngrantedRoles($userProfile);

            return;
        }

        $conditions = array_filter($this->application->option('stake_address_access'), function ($access) {
            return (
                ! empty($access['role']) &&
                ! empty($access['id'])
            );
        });
        $connectedStake = $userProfile->connectedStake();

        foreach ($conditions as $condition) {
            if ($condition['id'] !== $connectedStake) {
                continue;
            }

            $this->grantRole($userProfile, $condition['role']);
        }
    }

    /** Roles go to mainnet wallets only, unless the site allows test networks, as with core's own role rules. */
    protected function canHandleRoles(string $network): bool
    {
        return 'mainnet' === $network || (bool) apply_filters('cardanopress_allow_testnet_roles', false);
    }

    protected function grantRole(Profile $userProfile, string $role): void
    {
        $this->granted[] = $role;

        // A role the user already holds came from elsewhere, or before roles were recorded, so it is not recorded.
        if ($userProfile->hasRole($role)) {
            return;
        }

        $userProfile->addRole($role);

        $userId = $userProfile->getData('ID');
        $given = $this->givenRoles($userId);

        if (! in_array($role, $given, true)) {
            $given[] = $role;

            update_user_option($userId, self::GIVEN_ROLES, $given);
        }
    }

    /**
     * Name the roles core must leave with the user it is checking: those a rule grants, and those the token
     * rules may grant when not everything they need was read.
     *
     * @param mixed $roles An earlier callback can return anything.
     * @return mixed The list, or whatever came in when the user is not the one being checked.
     */
    public function keepRoles($roles, WP_User $user)
    {
        if (null === $this->checkedUser || $this->checkedUser->ID !== $user->ID) {
            return $roles;
        }

        $unjudged = $this->judged ? [] : array_column(
            array_merge($this->tokenQuantityConditions(), $this->tokenAttributeConditions()),
            'role'
        );

        $listed = array_filter(is_array($roles) ? $roles : [], function ($role) {
            return is_string($role) && '' !== $role;
        });

        return array_merge(array_values($listed), $this->granted, $unjudged);
    }

    /** @return string[] */
    protected function givenRoles(int $userId): array
    {
        $given = get_user_option(self::GIVEN_ROLES, $userId);

        return is_array($given) ? $given : [];
    }

    /** Take back each recorded role the rules no longer grant, whether or not the user still holds it. */
    protected function takeBackUngrantedRoles(Profile $userProfile): void
    {
        $userId = $userProfile->getData('ID');
        $given = $this->givenRoles($userId);
        $kept = array_values(array_intersect($given, $this->granted));

        if ($kept === $given) {
            return;
        }

        foreach (array_diff($given, $kept) as $role) {
            $userProfile->removeRole($role);
        }

        if (empty($kept)) {
            delete_user_option($userId, self::GIVEN_ROLES);
        } else {
            update_user_option($userId, self::GIVEN_ROLES, $kept);
        }
    }

    /** Core before 1.36.4 cannot tell a failed request from an empty answer, so a check there is never complete. */
    protected function succeeded(?Blockfrost $chain): bool
    {
        return null !== $chain &&
            // @phpstan-ignore function.alreadyNarrowedType (the analysed core is newer)
            method_exists($chain, 'lastStatus') &&
            200 === $chain->lastStatus();
    }

    protected function tokenQuantityConditions(): array
    {
        return array_filter($this->application->option('token_quantity_access'), function ($access) {
            return (
                ! empty($access['role']) &&
                ! empty($access['id']) &&
                ! empty($access['count'])
            );
        });
    }

    protected function checkTokenQuantityAccess(Profile $userProfile, string $id, int $quantity): void
    {
        foreach ($this->tokenQuantityConditions() as $condition) {
            if ($condition['id'] !== $id || $quantity < $condition['count']) {
                continue;
            }

            $this->grantRole($userProfile, $condition['role']);
        }
    }

    protected function tokenAttributeConditions(): array
    {
        return array_filter($this->application->option('token_attribute_access'), function ($access) {
            return (
                ! empty($access['role']) &&
                ! empty($access['id']) &&
                ! empty($access['location']) &&
                ! empty($access['key']) &&
                ! empty($access['value'])
            );
        });
    }

    protected function checkTokenAttributeAccess(Profile $userProfile, array $data): void
    {
        foreach ($this->tokenAttributeConditions() as $condition) {
            if (! $this->tokenConditionMet($data, $condition)) {
                continue;
            }

            $this->grantRole($userProfile, $condition['role']);
        }
    }

    protected function tokenConditionMet(array $asset, array $condition): bool
    {
        if ($asset['policy_id'] !== $condition['id']) {
            return false;
        }

        $data = $asset[$condition['location']];

        if (empty($data[$condition['key']])) {
            return false;
        }

        return $data[$condition['key']] === $condition['value'];
    }

    public function checkAssets(string $stakeAddress, array $response): void
    {
        // The hourly re-check runs with no current user, so the roles go to the checked user, through
        // the same object core saves its own role changes with.
        if (null === $this->checkedUser) {
            return;
        }

        $userProfile = new Profile($this->checkedUser);

        if ($userProfile->connectedStake() !== $stakeAddress) {
            return;
        }

        $this->complete = $this->complete && $this->succeeded($this->chain);
        $queryNetwork = WalletHelper::getNetworkFromStake($stakeAddress);
        $blockfrost = new Blockfrost($queryNetwork);
        // An asset's details matter only to an attribute rule, and a unit starts with its 56-character policy ID.
        $attributePolicies = array_column($this->tokenAttributeConditions(), 'id');

        foreach ($response as $asset) {
            // Quantities arrive as strings and can exceed PHP_INT_MAX; the cast caps them there.
            $this->checkTokenQuantityAccess($userProfile, $asset['unit'], (int) $asset['quantity']);

            if (! in_array(substr($asset['unit'], 0, 56), $attributePolicies, true)) {
                continue;
            }

            $data = $blockfrost->specificAsset($asset['unit']);
            $this->complete = $this->complete && $this->succeeded($blockfrost);

            if (! empty($data)) {
                $this->checkTokenAttributeAccess($userProfile, $data);
            }
        }

        // Only the last page knows every grant. A full page is not the last, or core stopped at its page cap
        // with assets left unread, so nothing is taken back then.
        if (count($response) < self::ASSETS_PAGE_SIZE && $this->complete) {
            $this->judged = true;

            $this->takeBackUngrantedRoles($userProfile);
        }
    }
}
