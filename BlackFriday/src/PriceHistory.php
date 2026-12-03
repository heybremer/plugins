<?php

declare(strict_types=1);

namespace Plugin\BlackFriday;

use JTL\Catalog\Product\Preise;
use JTL\DB\DbInterface;
use JTL\Helpers\Tax;

/**
 * Preisverlauf unter dem Produktpreis: Preisänderungen aus tpreisverlauf (Wawi-Grundpreis),
 * ab Beginn des eigenen Protokolls die tagesgenau verlangten Preise (inkl. Aktionsrabatt).
 */
final class PriceHistory
{
    public const META_KEY = 'price_history';

    private const DAYS = 180;

    public function __construct(private readonly DbInterface $db)
    {
    }

    /**
     * @param string $reducedSince Beginn der laufenden Aktion, falls der Artikel rabattiert ist
     * @return array<string, float> Datum (Y-m-d) => Preis wie angezeigt
     */
    public function series(int $productID, int $customerGroupID, float $current, float $taxRate, bool $net, string $reducedSince): array
    {
        $today  = \date('Y-m-d');
        $from   = \date('Y-m-d', \strtotime('-' . self::DAYS . ' days'));
        $params = ['a' => $productID, 'g' => $customerGroupID, 'd' => $from];
        $points = [];
        $before = $this->db->getSingleObject(
            'SELECT fVKNetto AS f FROM tpreisverlauf
              WHERE kArtikel = :a AND kKundengruppe = :g AND dDate < :d
              ORDER BY dDate DESC, kPreisverlauf DESC LIMIT 1',
            $params
        );
        if ($before !== null) {
            $points[$from] = (float)$before->f;
        }
        foreach ($this->db->getObjects(
            'SELECT dDate AS d, fVKNetto AS f FROM tpreisverlauf
              WHERE kArtikel = :a AND kKundengruppe = :g AND dDate >= :d
              ORDER BY dDate, kPreisverlauf',
            $params
        ) as $row) {
            $points[(string)$row->d] = (float)$row->f;
        }
        $log = $this->db->getObjects(
            'SELECT dDay AS d, fNet AS f FROM ' . DiscountService::T_PRICES . '
              WHERE kArtikel = :a AND kKundengruppe = :g AND dDay >= :d ORDER BY dDay',
            $params
        );
        if ($log !== []) {
            $cut   = (string)$log[0]->d;
            $since = $reducedSince !== '' ? \substr($reducedSince, 0, 10) : '';
            if ($since !== '' && $since < $cut && $since >= $from) {
                $cut = $since;
            }
            foreach (\array_keys($points) as $day) {
                if ($day >= $cut) {
                    unset($points[$day]);
                }
            }
            if ($cut < (string)$log[0]->d) {
                $points[$cut] = (float)$log[0]->f;
            }
            foreach ($log as $row) {
                $points[(string)$row->d] = (float)$row->f;
            }
        }
        if ($points === []) {
            return [];
        }
        \ksort($points);
        $out  = [];
        $last = null;
        foreach ($points as $day => $value) {
            $price = \round($net ? $value : Tax::getGross($value, $taxRate), 2);
            if ($day >= $today) {
                break;
            }
            if ($last === null || \abs($price - $last) >= 0.01) {
                $out[$day] = $price;
                $last      = $price;
            }
        }
        if ($last === null || \abs($current - $last) >= 0.01) {
            $out[$today] = $current;
        }

        return $out;
    }

    /**
     * @param array<string, float> $series
     */
    public function html(array $series, float $current): string
    {
        if (\count($series) < 2) {
            return '';
        }
        $e     = static fn(string $s): string => \htmlspecialchars($s, \ENT_QUOTES, 'UTF-8');
        $money = static fn(float $v): string => \html_entity_decode(Preise::getLocalizedPriceString($v), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $date  = static fn(string $d): string => \date('d.m.Y', (int)\strtotime($d));
        $days  = \array_keys($series);
        $today = \date('Y-m-d');
        $lim30 = \date('Y-m-d', \strtotime('-30 days'));
        $low30 = $current;
        foreach ($series as $day => $price) {
            $next = $days[\array_search($day, $days, true) + 1] ?? $today;
            if ($next > $lim30 || $day >= $lim30) {
                $low30 = \min($low30, $price);
            }
        }

        $list = '';
        foreach (\array_reverse($series, true) as $day => $price) {
            $list .= '<li><time datetime="' . $e($day) . '">' . $e($date($day)) . '</time><span>' . $e($money($price)) . '</span></li>';
        }
        $note = 'Preisänderungen seit ' . $date($days[0]);

        return '<details class="bf-ph"><summary class="bf-ph__toggle">'
            . '<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path d="M3 17l6-6 4 4 8-8" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>'
            . '<span>Preisverlauf anzeigen</span></summary><div class="bf-ph__body">'
            . '<div class="bf-ph__stats"><div><small>Aktueller Preis</small><b>' . $e($money($current)) . '</b></div>'
            . '<div><small>Niedrigster Preis der letzten 30 Tage</small><b>' . $e($money($low30)) . '</b></div></div>'
            . $this->chart($series, $current)
            . '<ul class="bf-ph__list">' . $list . '</ul>'
            . '<p class="bf-ph__note">' . $e($note) . ', Preise inkl. MwSt.</p>'
            . '</div></details>'
            . '<style>' . self::CSS . '</style>';
    }

    /**
     * @param array<string, float> $series
     */
    private function chart(array $series, float $current): string
    {
        $w = 600;
        $h = 170;
        $l = 62;
        $r = 12;
        $t = 12;
        $b = 26;
        $days   = \array_keys($series);
        $t0     = (int)\strtotime($days[0]);
        $t1     = \max($t0 + 86400, (int)\strtotime(\date('Y-m-d')));
        $values = \array_values($series);
        $min    = \min($values);
        $max    = \max($values);
        if ($max - $min < 0.01) {
            $min *= 0.9;
            $max *= 1.1;
        }
        $pad = ($max - $min) * 0.12;
        $min = \max(0, $min - $pad);
        $max += $pad;
        $x   = static fn(string $d): float => $l + ((int)\strtotime($d) - $t0) / ($t1 - $t0) * ($w - $l - $r);
        $y   = static fn(float $v): float => $t + ($max - $v) / ($max - $min) * ($h - $t - $b);
        $f   = static fn(float $n): string => \number_format($n, 1, '.', '');
        $money = static fn(float $v): string => \htmlspecialchars(\html_entity_decode(Preise::getLocalizedPriceString($v), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'), \ENT_QUOTES, 'UTF-8');

        $path = '';
        $dots = '';
        $prev = null;
        foreach ($series as $day => $price) {
            $px = $x($day);
            $py = $y($price);
            $path .= $prev === null ? 'M' . $f($px) . ' ' . $f($py) : ' H' . $f($px) . ' V' . $f($py);
            $dots .= '<circle cx="' . $f($px) . '" cy="' . $f($py) . '" r="4"><title>'
                . \date('d.m.Y', (int)\strtotime($day)) . ': ' . $money($price) . '</title></circle>';
            $prev  = $py;
        }
        $end   = $w - $r;
        $path .= ' H' . $f($end);
        $area  = $path . ' V' . $f($h - $b) . ' H' . $f($l) . ' Z';
        $hi    = $max - $pad;
        $lo    = \min($values);

        return '<svg class="bf-ph__chart" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="Preisverlauf">'
            . '<line x1="' . $l . '" x2="' . $end . '" y1="' . $f($y($hi)) . '" y2="' . $f($y($hi)) . '" class="bf-ph__grid"/>'
            . '<line x1="' . $l . '" x2="' . $end . '" y1="' . $f($y($lo)) . '" y2="' . $f($y($lo)) . '" class="bf-ph__grid"/>'
            . '<text x="' . ($l - 8) . '" y="' . $f($y($hi) + 4) . '" text-anchor="end">' . $money($hi) . '</text>'
            . ($hi - $lo >= 0.01 ? '<text x="' . ($l - 8) . '" y="' . $f($y($lo) + 4) . '" text-anchor="end">' . $money($lo) . '</text>' : '')
            . '<path d="' . $area . '" class="bf-ph__area"/>'
            . '<path d="' . $path . '" class="bf-ph__line"/>'
            . '<g class="bf-ph__dots">' . $dots . '</g>'
            . '<text x="' . $l . '" y="' . ($h - 6) . '">' . \date('d.m.Y', $t0) . '</text>'
            . '<text x="' . $end . '" y="' . ($h - 6) . '" text-anchor="end">Heute</text>'
            . '</svg>';
    }

    private const CSS = '.bf-ph{margin:10px 0 4px;font-size:14px}'
        . '.bf-ph__toggle{display:inline-flex;align-items:center;gap:6px;cursor:pointer;list-style:none;color:#14754d;font-weight:600;text-decoration:underline;text-underline-offset:3px}'
        . '.bf-ph__toggle::-webkit-details-marker{display:none}'
        . '.bf-ph__toggle::after{content:"";width:7px;height:7px;border-right:2px solid currentColor;border-bottom:2px solid currentColor;transform:rotate(45deg) translateY(-2px);margin-left:2px;transition:transform .15s}'
        . '.bf-ph[open] .bf-ph__toggle::after{transform:rotate(-135deg) translateY(-1px)}'
        . '.bf-ph__body{margin-top:10px;padding:14px;border:1px solid #e5e7eb;border-radius:12px;background:#fff;max-width:620px}'
        . '.bf-ph__stats{display:flex;flex-wrap:wrap;gap:10px 28px;margin-bottom:8px}'
        . '.bf-ph__stats small{display:block;color:#6b7280;font-size:12px}'
        . '.bf-ph__stats b{font-size:17px;color:#111827}'
        . '.bf-ph__chart{display:block;width:100%;height:auto}'
        . '.bf-ph__chart text{font-size:11px;fill:#6b7280}'
        . '.bf-ph__grid{stroke:#e5e7eb;stroke-dasharray:3 3}'
        . '.bf-ph__area{fill:rgba(20,117,77,.08)}'
        . '.bf-ph__line{fill:none;stroke:#14754d;stroke-width:2.5;stroke-linejoin:round}'
        . '.bf-ph__dots circle{fill:#fff;stroke:#14754d;stroke-width:2}.bf-ph__dots circle:hover{fill:#14754d;cursor:pointer}'
        . '.bf-ph__list{list-style:none;margin:8px 0 0;padding:0;max-height:150px;overflow-y:auto;border-top:1px solid #f0f1f4}'
        . '.bf-ph__list li{display:flex;justify-content:space-between;padding:6px 2px;border-bottom:1px solid #f0f1f4}'
        . '.bf-ph__list time{color:#6b7280}'
        . '.bf-ph__list span{font-weight:600}'
        . '.bf-ph__note{margin:8px 0 0;color:#9ca3af;font-size:12px}';
}
