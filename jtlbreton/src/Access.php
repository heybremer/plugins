<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\src;

/**
 * Server-side permission decisions for the admin panel.
 * Viewing: JTL already enforces PLUGIN_DETAIL_VIEW_<id> in PluginController::checkPluginPermission
 * (includes/src/Router/Controller/Backend/AbstractBackendController.php); we re-check login here.
 * Confirming / approving references: admin group (ADMINGROUP) or explicitly listed logins.
 */
final class Access
{
    /**
     * @param array{logged: bool, login: string, group: int, permissions: string[]} $account
     */
    public function __construct(private array $account, private int $adminGroup, private Settings $settings, private int $pluginId = 0)
    {
    }

    public static function fromShop(Settings $settings, int $pluginId): self
    {
        $acc = ['logged' => false, 'login' => '', 'group' => 0, 'permissions' => []];
        try {
            $admin = \JTL\Shop::Container()->getAdminAccount();
            $a     = $admin->account();
            if ($admin->logged() && $a !== false) {
                $acc = [
                    'logged'      => true,
                    'login'       => (string)$a->cLogin,
                    'group'       => (int)$a->oGroup->kAdminlogingruppe,
                    'permissions' => array_map('strval', (array)($a->oGroup->oPermission_arr ?? [])),
                ];
            }
        } catch (\Throwable) {
        }

        return new self($acc, \defined('ADMINGROUP') ? (int)\ADMINGROUP : 1, $settings, $pluginId);
    }

    public function login(): string
    {
        return $this->account['login'];
    }

    public function canView(): bool
    {
        if (!$this->account['logged']) {
            return false;
        }
        if ($this->account['group'] === $this->adminGroup) {
            return true;
        }
        $p = $this->account['permissions'];

        return in_array('PLUGIN_DETAIL_VIEW_ALL', $p, true)
            || ($this->pluginId > 0 && in_array('PLUGIN_DETAIL_VIEW_' . $this->pluginId, $p, true));
    }

    public function canEdit(): bool
    {
        return $this->canView();
    }

    public function canConfirm(): bool
    {
        if (!$this->canView()) {
            return false;
        }
        if ($this->account['group'] === $this->adminGroup) {
            return true;
        }
        $list = array_filter(array_map('trim', explode(',', $this->settings->str('confirmers'))));

        return in_array($this->account['login'], $list, true);
    }
}
