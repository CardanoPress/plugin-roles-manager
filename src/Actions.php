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
    protected Application $application;

    /** The user whose wallet core is checking. Core reports that wallet's assets right after. */
    protected ?WP_User $checkedUser = null;

    public function __construct()
    {
        $this->application = Application::getInstance();
    }

    public function setupHooks(): void
    {
        add_action('cardanopress_wallet_status_checks', [$this, 'checkWallet']);
        add_action('cardanopress_associated_assets', [$this, 'checkAssets'], 10, 2);
    }

    public function checkWallet(WP_User $user): void
    {
        $this->checkedUser = $user;
        $userProfile = new Profile($user);
        $conditions = array_filter($this->application->option('stake_address_access'), function ($access) {
            return (
                ! empty($access['role']) &&
                ! empty($access['id'])
            );
        });
        $connectedStake = $userProfile->connectedStake();

        foreach ($conditions as $condition) {
            if ($condition['id'] !== $connectedStake || $userProfile->hasRole($condition['role'])) {
                continue;
            }

            $userProfile->addRole($condition['role']);
        }
    }

    protected function checkTokenQuantityAccess(Profile $userProfile, string $id, int $quantity): void
    {
        $conditions = array_filter($this->application->option('token_quantity_access'), function ($access) {
            return (
                ! empty($access['role']) &&
                ! empty($access['id']) &&
                ! empty($access['count'])
            );
        });

        foreach ($conditions as $condition) {
            if (
                $condition['id'] !== $id ||
                $quantity < $condition['count'] ||
                $userProfile->hasRole($condition['role'])
            ) {
                continue;
            }

            $userProfile->addRole($condition['role']);
        }
    }

    protected function checkTokenAttributeAccess(Profile $userProfile, array $data): void
    {
        $conditions = array_filter($this->application->option('token_attribute_access'), function ($access) {
            return (
                ! empty($access['role']) &&
                ! empty($access['id']) &&
                ! empty($access['location']) &&
                ! empty($access['key']) &&
                ! empty($access['value'])
            );
        });

        foreach ($conditions as $condition) {
            if ($userProfile->hasRole($condition['role']) || ! $this->tokenConditionMet($data, $condition)) {
                continue;
            }

            $userProfile->addRole($condition['role']);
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

        $queryNetwork = WalletHelper::getNetworkFromStake($stakeAddress);
        $blockfrost = new Blockfrost($queryNetwork);

        foreach ($response as $asset) {
            // Quantities arrive as strings and can exceed PHP_INT_MAX; the cast caps them there.
            $this->checkTokenQuantityAccess($userProfile, $asset['unit'], (int) $asset['quantity']);

            $data = $blockfrost->specificAsset($asset['unit']);

            if (! empty($data)) {
                $this->checkTokenAttributeAccess($userProfile, $data);
            }
        }
    }
}
