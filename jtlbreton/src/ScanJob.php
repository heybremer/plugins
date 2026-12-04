<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\src;

use JTL\Cron\Job;
use JTL\Cron\JobInterface;
use JTL\Cron\QueueEntry;

/**
 * JTL cron job (type jtlbreton_scan). Registered via Event::MAP_CRONJOB_TYPE / GET_AVAILABLE_CRONJOBS
 * (includes/src/Mapper/JobTypeToJob.php, Router/Controller/Backend/CronController.php).
 * Each start() does one time-boxed step; unfinished work stays queued and resumes on the next tick.
 */
final class ScanJob extends Job
{
    public function start(QueueEntry $queueEntry): JobInterface
    {
        parent::start($queueEntry);
        try {
            $scanner = new Scanner(new Db($this->db->getPDO()), Env::fromShop(), \dirname(__DIR__) . '/data/');
            $res     = $scanner->step(time());
            $this->setFinished(!$res['pending']);
        } catch (\Throwable $e) {
            $this->logger->warning('JTLBreton: ' . $e->getMessage());
            $this->setFinished(true);
        }

        return $this;
    }
}
