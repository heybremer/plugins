<?php

declare(strict_types=1);

namespace Plugin\jtlbreton;

use JTL\Events\Dispatcher;
use JTL\Events\Event;
use JTL\Plugin\Bootstrapper;
use JTL\Shop;
use Plugin\jtlbreton\src\Db;
use Plugin\jtlbreton\src\ScanJob;
use Plugin\jtlbreton\src\Schema;
use Plugin\jtlbreton\src\Store;

require_once __DIR__ . '/autoload.php';

/**
 * boot() only registers listeners; all work happens in the cron job or the admin page.
 * Hooks (includes/hooks_inc.php): HOOK_BACKEND_ACCOUNT_EDIT (222), HOOK_LASTJOBS_HOLEJOBS (134), HOOK_EXPORT_START (351).
 */
class Bootstrap extends Bootstrapper
{
    public const CRON_TYPE = 'jtlbreton_scan';

    private ?Store $store = null;

    public function boot(Dispatcher $dispatcher)
    {
        parent::boot($dispatcher);
        $dispatcher->listen(Event::MAP_CRONJOB_TYPE, static function (array $args): void {
            if (($args['type'] ?? '') === self::CRON_TYPE) {
                $args['mapping'] = ScanJob::class;
            }
        });
        $dispatcher->listen(Event::GET_AVAILABLE_CRONJOBS, static function (array $args): void {
            if (!\in_array(self::CRON_TYPE, $args['jobs'], true)) {
                $args['jobs'][] = self::CRON_TYPE;
            }
        });
        $dispatcher->hookInto(\HOOK_BACKEND_ACCOUNT_EDIT, function (array $args): void {
            $this->safe(function (Store $s) use ($args): void {
                $type = (string)($args['type'] ?? '');
                if (!\in_array($type, ['SAVE', 'DELETE', 'LOCK', 'UNLOCK'], true)) {
                    return;
                }
                $target = (string)($args['oAccount']->cLogin ?? '');
                $actor  = $this->adminLogin();
                $s->observe('account_edit_hook', \time(), $actor, '', 'accounts', 'konto', 0, [
                    'target' => $target,
                    'type'   => $type,
                    'by'     => $actor,
                ]);
            });
        });
        $dispatcher->hookInto(\HOOK_LASTJOBS_HOLEJOBS, function (): void {
            $this->safe(static function (Store $s): void {
                $s->setSnapshot('wawi_heartbeat', \date('Y-m-d H:i:s'), \time());
            });
        });
        $dispatcher->hookInto(\HOOK_EXPORT_START, function (array $args): void {
            $this->safe(function (Store $s) use ($args): void {
                $cron  = !empty($args['isCron']);
                $actor = $cron || Shop::isFrontend() ? '' : $this->adminLogin();
                $s->observe('export', \time(), $actor, '', $cron ? 'cron_export' : 'exportformat', 'produkte', (int)($args['max'] ?? 0), [
                    'exportID' => (int)($args['exportID'] ?? 0),
                ]);
            });
        });
    }

    public function installed()
    {
        parent::installed();
        $this->safe(function (Store $s): void {
            $db = $s->db();
            if ((int)$db->val('SELECT COUNT(*) FROM tcron WHERE jobType = :t', ['t' => self::CRON_TYPE]) === 0) {
                $db->insert('tcron', [
                    'name'      => 'JTLBreton Sicherheitsprüfung',
                    'jobType'   => self::CRON_TYPE,
                    'frequency' => 1,
                    'startDate' => \date('Y-m-d H:i:s'),
                    'startTime' => \date('H:i:00'),
                    'nextStart' => \date('Y-m-d H:i:s'),
                ]);
            }
            $s->audit(\time(), 'system', 'installed', 'JTLBreton', 'Plugin installiert, Cronjob stündlich angelegt');
        });
    }

    public function uninstalled(bool $deleteData = true)
    {
        parent::uninstalled($deleteData);
        try {
            $db = new Db($this->getDB()->getPDO());
            $db->exec('DELETE FROM tjobqueue WHERE jobType = :t', ['t' => self::CRON_TYPE]);
            $db->exec('DELETE FROM tcron WHERE jobType = :t', ['t' => self::CRON_TYPE]);
            if ($deleteData) {
                foreach (Schema::dropStatements() as $sql) {
                    $db->exec($sql);
                }
            }
        } catch (\Throwable) {
        }
    }

    /**
     * Never let monitoring break checkout, backend or Wawi sync.
     *
     * @param callable(Store): void $fn
     */
    private function safe(callable $fn): void
    {
        try {
            $this->store ??= new Store(new Db($this->getDB()->getPDO()));
            $fn($this->store);
        } catch (\Throwable) {
        }
    }

    private function adminLogin(): string
    {
        try {
            $acc = Shop::Container()->getAdminAccount()->account();

            return $acc !== false ? (string)$acc->cLogin : '';
        } catch (\Throwable) {
            return '';
        }
    }
}
