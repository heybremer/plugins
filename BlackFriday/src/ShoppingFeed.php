<?php

declare(strict_types=1);

namespace Plugin\BlackFriday;

use JTL\DB\DbInterface;
use JTL\Shop;

/**
 * Google Shopping (jtl_google_shopping): Aktionszeitraum als sale_price_effective_date.
 * Das Exportformat schreibt das Feld nur bei echtem Sonderpreis (Preise->SonderpreisBis_en)
 * und setzt den Start dabei fest auf "gestern"; daher wird salePriceEffectiveDate vor loadSale() belegt.
 */
final class ShoppingFeed
{
    public const PRODUCT_CLASS = 'Plugin\\jtl_google_shopping\\Exportformat\\Product';
    public const META_KEY      = 'gs_dates';

    private const TZ        = 'Europe/Berlin';
    private const CACHE_TTL = 3600;

    private bool $loaded = false;

    private ?string $period = null;

    private string $cacheKey = '';

    /** @var array<int, array<int, true>> */
    private array $applied = [];

    public function __construct(private readonly DbInterface $db)
    {
    }

    public function apply(object $product): void
    {
        $product->salePriceEffectiveDate = null;
        $prices = $product->Preise ?? null;
        if ($prices === null || (int)$prices->Sonderpreis_aktiv === 1 || (float)($prices->rabatt ?? 0) <= 0) {
            return;
        }
        $this->load();
        if ($this->period === null) {
            return;
        }
        $ids = $this->appliedFor((int)($prices->kKundengruppe ?? 0));
        if (isset($ids[(int)$product->kArtikel]) || isset($ids[(int)$product->kVaterArtikel])) {
            $product->salePriceEffectiveDate = $this->period;
        }
    }

    private function load(): void
    {
        if ($this->loaded) {
            return;
        }
        $this->loaded = true;
        $svc          = new DiscountService($this->db);
        if ($svc->getMeta(self::META_KEY) === '0') {
            return;
        }
        $s = $svc->getSettings();
        if (!DiscountService::isRunning($s) || (string)$s['end'] === '') {
            return;
        }
        try {
            $tz    = new \DateTimeZone(self::TZ);
            $start = (string)$s['start'] !== ''
                ? new \DateTimeImmutable((string)$s['start'], $tz)
                : new \DateTimeImmutable('today', $tz);
            $end   = new \DateTimeImmutable((string)$s['end'], $tz);
        } catch (\Throwable $e) {
            \error_log('[BlackFriday] shopping feed period: ' . $e->getMessage());
            return;
        }
        $this->period   = $start->format('Y-m-d\TH:iO') . '/' . $end->format('Y-m-d\TH:iO');
        $this->cacheKey = 'bf_gs_' . \md5($svc->getMeta('last_apply') . '|' . $this->period);
    }

    /**
     * @return array<int, true>
     */
    private function appliedFor(int $customerGroupID): array
    {
        if (isset($this->applied[$customerGroupID])) {
            return $this->applied[$customerGroupID];
        }
        $cache = Shop::Container()->getCache();
        $key   = $this->cacheKey . '_' . $customerGroupID;
        $ids   = $cache->get($key);
        if (!\is_array($ids)) {
            $ids = $this->db->getInts(
                'SELECT kArtikel FROM ' . DiscountService::T_APPLIED . ' WHERE kKundengruppe = :g',
                'kArtikel',
                ['g' => $customerGroupID]
            );
            $cache->set($key, $ids, [\CACHING_GROUP_ARTICLE], self::CACHE_TTL);
        }

        return $this->applied[$customerGroupID] = \array_fill_keys($ids, true);
    }
}
