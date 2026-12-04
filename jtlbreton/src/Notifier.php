<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\src;

/**
 * Optional e-mail on new critical suspicions: short summary + admin link only, rate limited.
 */
final class Notifier
{
    /** @var (callable(string, string, string): bool)|null */
    public static $sender = null;

    public function __construct(private Store $store, private Settings $settings)
    {
    }

    /**
     * @param int[] $created
     */
    public function notify(array $created, int $now): bool
    {
        if (!$this->settings->bool('mail_enabled') || $this->settings->str('mail_to') === '') {
            return false;
        }
        $db   = $this->store->db();
        $rows = $db->all('SELECT id, title, first_seen FROM ' . Schema::EVENT
            . " WHERE severity = 'kritisch' AND notified = 0 AND status IN ('verdacht', 'in_pruefung') ORDER BY id LIMIT 20");
        if ($rows === []) {
            return false;
        }
        $last = T::ts($this->store->snapshot('last_mail'));
        if ($last !== null && $last > $now - $this->settings->int('mail_rate_min') * 60) {
            return false;
        }
        $link  = $this->store->snapshot('admin_link') ?? '';
        $lines = array_map(static fn(array $r): string => '- #' . $r['id'] . ' ' . $r['title'] . ' (' . T::de((string)$r['first_seen']) . ')', $rows);
        $body  = "JTLBreton hat neue kritische Verdachtsfälle erkannt:\n\n" . implode("\n", $lines)
            . "\n\nDetails nur im Shop-Backend" . ($link !== '' ? ': ' . $link : '.') . "\n";
        $subj  = 'JTLBreton: ' . count($rows) . ' neue(r) kritische(r) Verdachtsfall/-fälle';
        $ok    = self::$sender !== null
            ? (self::$sender)($this->settings->str('mail_to'), $subj, $body)
            : $this->sendJtl($this->settings->str('mail_to'), $subj, $body);
        if ($ok) {
            foreach ($rows as $r) {
                $db->update(Schema::EVENT, ['notified' => 1], ['id' => (int)$r['id']]);
            }
            $this->store->setSnapshot('last_mail', T::fmt($now), $now);
            $this->store->audit($now, 'system', 'mail_sent', $this->settings->str('mail_to'), count($rows) . ' Verdachtsfälle');
        }

        return $ok;
    }

    private function sendJtl(string $to, string $subject, string $body): bool
    {
        try {
            if (!class_exists(\JTL\Mail\Mailer::class)) {
                return false;
            }
            $mail = (new \JTL\Mail\Mail\Mail())
                ->setToMail($to)
                ->setToName($to)
                ->setSubject($subject)
                ->setBodyText($body)
                ->setBodyHTML(nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8')));

            return \JTL\Shop::Container()->get(\JTL\Mail\Mailer::class)->send($mail);
        } catch (\Throwable) {
            return false;
        }
    }
}
