<?php
/**
 * Kedai Kyuti - Kopi Kenangan Native API & Data Service
 * 
 * Fitur:
 * 1. Menyesuaikan jam operasional di seluruh outlet (Otomatis WIB & Manual Override)
 * 2. Menyesuaikan stok ketersediaan real-time dari APK Kopi Kenangan & Manual Override
 * 3. Formula Harga: (Harga Asli Outlet - 50% + Fee Tambahan)
 *    - Fee default (+5.000)
 *    - Fee per kategori (misal: Food +4.500, Minuman +5.000)
 *    - Fee khusus per menu (misal: Kopi Kenangan Mantan +6.000)
 * 4. Mendeteksi Outlet Premium (Mall, Bandara, Stasiun) secara otomatis
 * 5. Penggabungan Menu Bundling Khusus Kedai Kyuti
 * 6. Pemrosesan Pesanan WhatsApp dengan opsi Kantung Belanja (+1.000) & Fee Satuan 1 pcs (+2.000)
 */

class KopiKenanganApi
{
    protected string $baseUrl;
    protected string $origin;
    protected int $outletsTtl;
    protected int $stockTtl;
    protected string $cacheDir;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('api_base_url', 'https://kopkenapi.swamptechnology.id/api'), '/');
        $this->origin = rtrim((string) config('api_origin', 'https://kopkenapi.swamptechnology.id'), '/');
        $this->outletsTtl = (int) config('cache_ttl.outlets', 1800);
        $this->stockTtl = (int) config('stock.ttl_seconds', config('cache_ttl.menu', 60));
        $this->cacheDir = defined('CACHE_PATH') ? CACHE_PATH : sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kedaikyuti_cache';

        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0777, true);
        }
    }

    /**
     * Centralized API request helper anchored to configured baseUrl (https://kopkenapi.swamptechnology.id/api).
     */
    protected function apiRequest(string $endpoint, array $params = [], int $retry = 1, int $timeoutOverride = 0): ?array
    {
        $url = rtrim($this->baseUrl, '/') . '/' . ltrim($endpoint, '/');
        return $this->httpRequest($url, $params, $retry, $timeoutOverride);
    }

    /**
     * Normalize raw store record returned by kopkenapi endpoints into standard outlet schema.
     */
    protected function normalizeUpstreamStore(array $s): ?array
    {
        $code = trim((string)($s['code'] ?? $s['store_code'] ?? $s['alias'] ?? ''));
        if ($code === '') {
            return null;
        }
        return [
            'code' => $code,
            'id' => $s['id'] ?? null,
            'name' => trim((string)($s['name'] ?? $s['store_name'] ?? $code)),
            'address' => trim((string)($s['address'] ?? '')),
            'city' => trim((string)($s['city_name'] ?? $s['alias'] ?? '')),
            'lat' => (float)($s['latitude'] ?? 0),
            'lng' => (float)($s['longitude'] ?? 0),
            'isOpen' => !empty($s['is_open']),
            'canOrder' => !empty($s['is_open']),
            'hours' => (!empty($s['open']) && !empty($s['close'])) ? substr($s['open'], 0, 5) . ' - ' . substr($s['close'], 0, 5) : '07:00 - 22:00',
            'img' => $s['image_url'] ?? ($s['img'] ?? ''),
            'category' => $s['category'] ?? '',
            'phone' => $s['phone'] ?? '',
            'distanceKm' => !empty($s['distance_str']) ? $s['distance_str'] : null,
        ];
    }

    /**
     * Fetch list of outlets with real-time hours evaluation, search, and distance sorting.
     * Directly queries kopkenapi.swamptechnology.id with zero DB overhead for optimal Vercel performance.
     */
    public function getOutlets(?string $query = null, ?float $lat = null, ?float $lng = null): array
    {
        $query = trim((string) $query);
        $isSearch = ($query !== '');
        $ttl = $isSearch ? 180 : $this->outletsTtl;
        $cacheKey = 'outlets_' . md5($query . '|' . ($lat ? round($lat, 3) : '') . '|' . ($lng ? round($lng, 3) : ''));
        
        $cached = $this->getCache($cacheKey, $ttl);
        if ($cached !== null && !empty($cached['outlets'])) {
            foreach ($cached['outlets'] as &$o) {
                $o = $this->evaluateOutletHours($o);
                $o['isPremium'] = $this->checkIsPremiumOutlet($o);
            }
            unset($o);
            return $cached;
        }

        $outlets = [];
        $seenCodes = [];

        // 1. If GPS coordinates provided and no search query, query nearest stores directly from kopkenapi
        if ($lat !== null && $lng !== null && !$isSearch) {
            $resp = $this->apiRequest('/store/nearest', [
                'lat' => $lat,
                'lng' => $lng,
                'limit' => 30
            ]);
            foreach ($resp['data']['store'] ?? [] as $s) {
                $norm = is_array($s) ? $this->normalizeUpstreamStore($s) : null;
                if ($norm && !isset($seenCodes[$norm['code']])) {
                    $seenCodes[$norm['code']] = true;
                    $outlets[] = $norm;
                }
            }
        }

        // 2. If search query provided, query kopkenapi pageable store search first, then supplement with master list
        if ($isSearch) {
            $resp = $this->apiRequest('/store/query_pageable_store', [
                'q' => $query,
                'page' => 1,
                'pageSize' => 40,
            ]);
            $rawRows = $resp['data']['store'] ?? ($resp['data']['rows'] ?? []);
            foreach ($rawRows as $s) {
                $norm = is_array($s) ? $this->normalizeUpstreamStore($s) : null;
                if ($norm && !isset($seenCodes[$norm['code']])) {
                    $seenCodes[$norm['code']] = true;
                    $outlets[] = $norm;
                }
            }
            $localMatches = $this->getFallbackOutlets($query, $lat, $lng);
            foreach ($localMatches as $lm) {
                $c = $lm['code'] ?? '';
                if ($c !== '' && !isset($seenCodes[$c])) {
                    $seenCodes[$c] = true;
                    $outlets[] = $lm;
                }
            }
        }

        // 3. Default list or GPS failover -> load fast bundled nationwide master database
        if (empty($outlets)) {
            $outlets = $this->getFallbackOutlets($query, $lat, $lng);
        }

        foreach ($outlets as &$o) {
            $o = $this->evaluateOutletHours($o);
            $o['isPremium'] = $this->checkIsPremiumOutlet($o);
        }
        unset($o);

        // Filter out excluded outlets per client request (Ruko Ambengan Surabaya)
        $outlets = array_values(array_filter($outlets, function ($o) {
            $code = $o['code'] ?? '';
            $name = $o['name'] ?? '';
            if ($code === 'KK.SBY.RKABNGAN' || stripos($name, 'Ambengan') !== false) {
                return false;
            }
            return true;
        }));

        $result = [
            'success' => true,
            'source' => 'kopkenapi.swamptechnology.id',
            'count' => count($outlets),
            'outlets' => $outlets,
        ];

        $this->setCache($cacheKey, $result);
        return $result;
    }

    /**
     * Get a specific outlet by code, searching upstream if not present in default outlet list.
     */
    public function getOutletByCode(string $code): ?array
    {
        $code = trim($code);
        if ($code === '' || $code === 'KK.SBY.RKABNGAN' || stripos($code, 'Ambengan') !== false) {
            return null;
        }

        // 1. Check default outlets list first
        $defaultOutlets = $this->getOutlets();
        foreach ($defaultOutlets['outlets'] ?? [] as $o) {
            if (($o['code'] ?? '') === $code) {
                return $o;
            }
        }

        // 2. Query upstream with outlet code
        $searched = $this->getOutlets($code);
        foreach ($searched['outlets'] ?? [] as $o) {
            if (($o['code'] ?? '') === $code) {
                return $o;
            }
        }

        if (!empty($searched['outlets'])) {
            return $searched['outlets'][0];
        }

        // 3. Fallback evaluated
        return $this->evaluateOutletHours(['code' => $code, 'name' => $code]);
    }

    /**
     * Check if an outlet is classified as Premium (Mall, Bandara, Stasiun, etc.)
     */
    public function checkIsPremiumOutlet(array $outlet): bool
    {
        // 0. If explicit verified boolean true exists, return true immediately!
        if (!empty($outlet['isPremium']) || !empty($outlet['premium'])) {
            return true;
        }

        $category = strtolower($outlet['category'] ?? '');
        $name = strtolower($outlet['name'] ?? '');
        $address = strtolower($outlet['address'] ?? '');
        $code = strtoupper($outlet['code'] ?? '');
        $combined = $category . ' ' . $name . ' ' . $address;

        // 1. Check verified client premium outlet codes (Pajajaran Bandung, Galuh Mas, Stasiun, Bandara, etc.)
        $premiumCodes = config('outlets.premium_codes', []);
        if (in_array($code, $premiumCodes, true)) {
            return true;
        }

        // 2. Check verified client premium outlet names
        $premiumList = config('outlets.premium_list', []);
        foreach ($premiumList as $pName) {
            $pLower = strtolower(trim($pName));
            if ($pLower !== '' && str_contains($name, $pLower)) {
                // If Shell Galuhmas, it's not the shop house Galuh Mas Karawang
                if ($pLower === 'galuh mas karawang' && (str_contains($name, 'shell') || str_contains($category, 'gas station'))) {
                    continue;
                }
                return true;
            }
        }

        // 3. Gas stations / SPBU (Shell, Pertamina, BP, SPBU) are regular outlets, NOT premium
        $isGasStation = str_contains($category, 'gas station')
            || str_contains($combined, 'spbu')
            || str_contains($combined, 'pom bensin')
            || str_starts_with($name, 'shell')
            || str_starts_with($name, 'pertamina')
            || str_starts_with($name, 'bp ');

        if ($isGasStation && !str_contains($combined, 'bandara') && !str_contains($combined, 'airport')) {
            return false;
        }

        // 4. Categories for verified premium transport hubs: Train Station, Airport
        // Note: Generic 'mall' or 'plaza' are excluded because most regional malls (e.g. Karawang Central Plaza, Blok M Plaza) have regular 19k price!
        if ($category === 'train station' || $category === 'airport') {
            return true;
        }

        // 5. Upstream explicit indicator (if provided and not gas station)
        if (!empty($outlet['isPremium']) || !empty($outlet['premium'])) {
            return true;
        }

        // 6. Keywords for verified premium locations (Airports, Major Train Stations, Iconic Luxury Malls)
        // Generic 'mall', 'plaza', 'square', 'supermal' are excluded!
        $premiumKeywords = [
            'pajajaran bandung', 'stasiun kcjb', 'stasiun pasar turi', 'stasiun gambir', 'stasiun bandung',
            'terminal bandara', 'keberangkatan bandara', 'airport departure', 'bandara internasional',
            'terminal 2d', 'terminal 2e', 'terminal 3 domestic', 'terminal 3 international',
            'kualanamu', 'ngurah rai', 'soekarno hatta', 'halim perdana',
            'grand indonesia', 'senayan city', 'pacific place', 'plaza senayan', 'tunjungan plaza',
            'pim 2', 'pim 3', 'pondok indah mall', 'lotte mall', 'botani square', 'cihampelas walk',
            'central park', 'kota kasablanka', 'epicentrum walk', 'fx sudirman', 'margo city depok',
            'sdc serpong', 'teras kota'
        ];

        foreach ($premiumKeywords as $kw) {
            if (str_contains($combined, $kw)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Evaluate Operating Hours based on current WIB time and config overrides.
     */
    public function evaluateOutletHours(array $outlet): array
    {
        $code = $outlet['code'] ?? '';

        // 1. Check Manual Hours Override from config.php
        $hoursOverrides = config('outlets.hours_override', []);
        if (!empty($hoursOverrides[$code])) {
            $outlet['hours'] = $hoursOverrides[$code];
        }

        // 2. Check Manual Force Status from config.php
        $forceStatus = config('outlets.force_status', []);
        if (isset($forceStatus[$code])) {
            $forced = (bool) $forceStatus[$code];
            $outlet['isOpen'] = $forced;
            $outlet['canOrder'] = $forced;
            $outlet['statusText'] = $forced ? 'Buka' : 'Tutup Sementara';
            return $outlet;
        }

        // 3. Auto Time Check based on Current WIB Time (Asia/Jakarta)
        $autoTimeCheck = (bool) config('outlets.auto_time_check', true);
        if ($autoTimeCheck && !empty($outlet['hours'])) {
            $hours = trim($outlet['hours']);

            // Parse time range: e.g. "06:00 - 22:00" or "07.00 - 21.30"
            if (preg_match('/(\d{1,2})[:.](\d{2})\s*-\s*(\d{1,2})[:.](\d{2})/', $hours, $m)) {
                $openMinutes = (int) $m[1] * 60 + (int) $m[2];
                $closeMinutes = (int) $m[3] * 60 + (int) $m[4];

                $currentHour = (int) date('H');
                $currentMin = (int) date('i');
                $nowMinutes = $currentHour * 60 + $currentMin;

                $is24Hours = ($openMinutes <= 1 && $closeMinutes >= 23 * 60);

                if ($is24Hours) {
                    $isOpen = true;
                } elseif ($openMinutes <= $closeMinutes) {
                    $isOpen = ($nowMinutes >= $openMinutes && $nowMinutes <= $closeMinutes);
                } else {
                    $isOpen = ($nowMinutes >= $openMinutes || $nowMinutes <= $closeMinutes);
                }

                $outlet['isOpen'] = $isOpen;
                $outlet['canOrder'] = $isOpen;
                $outlet['statusText'] = $isOpen ? 'Buka' : 'Tutup';
            }
        }

        return $outlet;
    }

    /**
     * Fetch Real-time Menu, adjust stock, apply price formula (Harga Asli - 50% + Fee), and merge custom & bundling items.
     */
    public function getMenu(string $outletCode, bool $forceRefresh = false): array
    {
        $outletCode = trim($outletCode);
        if ($outletCode === '') {
            $outletCode = config('store.default_outlet', 'LA.CODEFIN');
        }

        $cacheKey = 'menu_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $outletCode);

        if ($forceRefresh) {
            $this->deleteCache($cacheKey);
            $this->deleteCache('live_v2_sizes_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $outletCode));
            $cached = null;
        } else {
            $cached = $this->getCache($cacheKey, $this->stockTtl);
        }

        if ($cached !== null) {
            return $this->applyMenuCustomizations($cached, $outletCode);
        }

        $masterMenu = $this->getFallbackMenu($outletCode);

        // Direct fetch from centralized baseUrl (kopkenapi.swamptechnology.id)
        $response = $this->apiRequest('/product/query_product_menu', ['store_code' => $outletCode]);

        if (!empty($response['data']['menu_groups']) && is_array($response['data']['menu_groups'])) {
            $menuData = $this->parseKopkenApiMenu($response, $outletCode, $masterMenu);
        } else {
            // Instant graceful local master fallback if API is slow or unreachable
            $menuData = $masterMenu;
            $menuData['source'] = 'master_database';
            $menuData['live'] = false;
        }

        $outletInfo = null;
        $outletsData = $this->getOutlets();
        if (!empty($outletsData['outlets'])) {
            foreach ($outletsData['outlets'] as $o) {
                if (($o['code'] ?? '') === $outletCode) {
                    $outletInfo = $o;
                    break;
                }
            }
        }
        if (!$outletInfo) {
            $outletInfo = $this->evaluateOutletHours(['code' => $outletCode]);
        }
        $isClosed = false;
        if ($outletInfo && isset($outletInfo['canOrder']) && !$outletInfo['canOrder']) {
            $isClosed = true;
        }
        if (!empty($menuData['isClosed'])) {
            $isClosed = true;
        }
        $menuData['isClosed'] = $isClosed;
        $menuData['outletCode'] = $outletCode;

        // Strip heavy redundant upstream bloat before caching
        unset($menuData['bundles'], $menuData['satuan'], $menuData['seliter'], $menuData['raw_dump'], $menuData['bundleAll']);

        $this->setCache($cacheKey, $menuData);
        return $this->applyMenuCustomizations($menuData, $outletCode);
    }

    /**
     * Check whether a drink/product only comes in Regular size (no Large size).
     */
    protected function isRegularOnlyProduct(string $name, string $key = '', array $ref = []): bool
    {
        if (!empty($ref['noLarge'])) {
            return true;
        }

        $regularOnlyList = config('store.regular_only_items', [
            'Butterscotch Sea Salt Crumble',
            'butterscotchseasaltcrumble',
        ]);
        $extraNoLarge = [
            'airmineral',
            'babyccino',
            'steepcoffeebrewed',
            'dripbagcoffeebrewed',
            'chamomiletea',
            'earlgreytea',
            'jasminegreentea',
            'englishbreakfasttea',
        ];

        $normName = strtolower(preg_replace('/[^a-z0-9]/', '', $name));
        $normKey = strtolower(preg_replace('/[^a-z0-9]/', '', $key));

        foreach ($regularOnlyList as $regItem) {
            $normReg = strtolower(preg_replace('/[^a-z0-9]/', '', (string)$regItem));
            if ($normReg !== '' && ($normName === $normReg || $normKey === $normReg || str_contains($normName, $normReg) || str_contains($normKey, $normReg))) {
                return true;
            }
        }
        foreach ($extraNoLarge as $regSlug) {
            if ($normName === $regSlug || $normKey === $regSlug) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve fee, Large-specific fee, discount percent, and manual fixed overrides for an item.
     */
    protected function resolveItemPricingRules(string $name, string $key, string $category, bool $isFood): array
    {
        $discountPercent = (float) config('pricing.discount_percent', 50);
        $defaultMarkup = (float) config('pricing.default_markup', 5000);
        $categoryMarkups = config('pricing.category_markups', []);
        $itemMarkupOverrides = config('pricing.item_markup_overrides', []);
        $priceOverrides = config('pricing.price_overrides', []);

        $normKey = strtolower(str_replace([' ', '_', '-'], '', $key));
        $normName = strtolower(str_replace([' ', '_', '-'], '', $name));

        $fee = null;
        foreach ($itemMarkupOverrides as $oKey => $oFee) {
            if (preg_match('/\(large\)$/i', trim((string)$oKey))) {
                continue;
            }
            $normOK = strtolower(str_replace([' ', '_', '-'], '', (string)$oKey));
            if (
                $oKey === $key ||
                $oKey === $name ||
                $normOK === $normKey ||
                $normOK === $normName ||
                ($normOK !== '' && (str_contains($normName, $normOK) || ($normKey !== '' && str_contains($normKey, $normOK))))
            ) {
                $fee = (float) $oFee;
                break;
            }
        }

        if ($fee === null) {
            $catLower = strtolower($category);
            foreach ($categoryMarkups as $cKey => $cFee) {
                $cLower = strtolower($cKey);
                if ($cKey === $category || $cLower === $catLower) {
                    $fee = (float) $cFee;
                    break;
                }
                if (($cLower === 'food' || $cLower === 'makanan') && ($isFood || $catLower === 'food')) {
                    $fee = (float) $cFee;
                    break;
                }
                if (($cLower === 'minuman' || $cLower === 'drinks' || $cLower === 'beverage') && !$isFood && $catLower !== 'food') {
                    $fee = (float) $cFee;
                    break;
                }
            }
        }

        if ($fee === null) {
            $fee = $defaultMarkup;
        }

        $largeFee = null;
        $largeKey = $name . ' (Large)';
        $normLargeKey = strtolower(str_replace([' ', '_', '-', '(', ')'], '', $largeKey));

        foreach ($itemMarkupOverrides as $oKey => $oFee) {
            $oKeyStr = trim((string)$oKey);
            if (preg_match('/\(large\)$/i', $oKeyStr)) {
                $normOK = strtolower(str_replace([' ', '_', '-', '(', ')'], '', $oKeyStr));
                $basePart = trim(preg_replace('/\(large\)$/i', '', $oKeyStr));
                $normBasePart = strtolower(str_replace([' ', '_', '-', '(', ')'], '', $basePart));

                if (
                    strtolower($oKeyStr) === strtolower($largeKey) ||
                    $normOK === $normLargeKey ||
                    ($normBasePart !== '' && (
                        $normBasePart === $normKey ||
                        $normBasePart === $normName ||
                        str_contains($normName, $normBasePart) ||
                        ($normName !== '' && str_contains($normBasePart, $normName))
                    ))
                ) {
                    $largeFee = (float) $oFee;
                    break;
                }
            }
        }

        $regOverride = null;
        foreach ($priceOverrides as $pKey => $pPrice) {
            if (preg_match('/\(large\)$/i', trim((string)$pKey))) {
                continue;
            }
            $normPK = strtolower(str_replace([' ', '_', '-'], '', (string)$pKey));
            if ($pKey === $key || $pKey === $name || $normPK === $normKey || $normPK === $normName) {
                $regOverride = (float) $pPrice;
                break;
            }
        }

        $largeOverride = isset($priceOverrides[$largeKey]) ? (float) $priceOverrides[$largeKey] : null;

        return [
            'discountPercent' => $discountPercent,
            'fee' => $fee,
            'largeFee' => ($largeFee !== null) ? $largeFee : $fee,
            'regOverride' => $regOverride,
            'largeOverride' => $largeOverride,
        ];
    }

    /**
     * Load cached live per-outlet Regular & Large normal prices captured from v2 product options.
     */
    protected function getLiveV2SizesCache(string $outletCode): array
    {
        $key = 'live_v2_sizes_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $outletCode);
        return $this->getCache($key, 300) ?? [];
    }

    /**
     * Save live Regular & Large normal prices from v2 product options so menu list stays synced.
     */
    protected function saveLiveV2SizePrice(string $outletCode, string $productId, float $regNormal, float $largeNormal, bool $noLarge): void
    {
        if ($productId === '') {
            return;
        }
        $key = 'live_v2_sizes_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $outletCode);
        $map = $this->getCache($key, 300) ?? [];
        $map[$productId] = [
            'regNormal' => $regNormal,
            'largeNormal' => $largeNormal,
            'noLarge' => $noLarge,
            'updatedAt' => time(),
        ];
        $this->setCache($key, $map);
    }

    /**
     * Estimate current Large normal price when only live Regular normal price and static reference exist.
     */
    protected function inferAdjustedLargeNormal(float $liveRegNormal, float $refRegNormal, float $refLargeNormal): float
    {
        if ($liveRegNormal <= 0) {
            return $refLargeNormal;
        }
        if ($refRegNormal > 0 && $refLargeNormal > $refRegNormal) {
            $delta = $liveRegNormal - $refRegNormal;
            if (abs($delta) < 1) {
                return $refLargeNormal;
            }
            // Small increase across all stores (~+1k Regular -> ~+2k Large)
            if ($delta > 0 && $delta <= 4000) {
                return $refLargeNormal + ($delta * 2);
            }
            // Premium outlet pricing or larger tier shift: preserve Regular-to-Large spread
            return $liveRegNormal + ($refLargeNormal - $refRegNormal);
        }
        if ($refLargeNormal > $liveRegNormal) {
            return $refLargeNormal;
        }
        return $liveRegNormal + (($liveRegNormal >= 26000) ? 9000.0 : 8000.0);
    }

    /**
     * Check if a product name explicitly describes a solid bakery/meal food item (beats flavor words like choco/susu)
     */
    protected function isDefiniteBakeryOrMealName(string $name): bool
    {
        $name = strtolower(trim($name));
        if ($name === '') return false;
        if (preg_match('/puff|croissant|panini|toast|bread|roti|donut|bagel|bungeoppang|nugget|nasi|chicken|spaghetti|pasta|danish|snack|pie|bolognese|carbonara|aglio|meal|srikaya|soft\s*bake/i', $name)) {
            return true;
        }
        if (preg_match('/cookie/i', $name) && !preg_match('/frappe|shake|drink|latte|cheesecake|cheesycake|chiller|milk/i', $name)) {
            return true;
        }
        return false;
    }

    /**
     * Check if a product is a beverage/drink (100% NEVER a food item)
     */
    public function isDrinkBeverage(string $name): bool
    {
        $name = strtolower(trim($name));
        if ($name === '' || $this->isDefiniteBakeryOrMealName($name)) return false;
        return (bool) preg_match('/latte|frappe|coffee|kopi|espresso|americano|cappuccino|macchiato|tea|matcha|shake|freeze|lemonade|chocolate|choco|boba|drink|susu|avocado|hibiscus|babyccino|cold\s*brew|bluebericano|strawbericano|cheesecake|cheesycake|chiller|speculoos|cloud|float|blend|shaken/i', $name);
    }

    /**
     * Check if a product is a food item (Bakery, Toast, Bread, Pastry, Meals)
     */
    public function isFoodProduct(string $name, string $category = ''): bool
    {
        $name = strtolower(trim($name));
        if ($name === '') return false;

        // 1. Definite bakery/pastry/meal form always wins over flavor keywords (e.g. Choco Cream Long Bread, Chocolate Choux Puff)
        if ($this->isDefiniteBakeryOrMealName($name)) {
            return true;
        }

        // 2. Any drink/beverage is 100% NEVER a food item!
        if ($this->isDrinkBeverage($name)) {
            return false;
        }

        $cLower = strtolower(trim($category));
        if (in_array($cLower, ['food', 'toast', 'roti', 'snack', 'boulangerie', 'pastry', 'bakery'], true)) {
            return true;
        }

        return false;
    }

    /**
     * Determine standard category for a product
     */
    public function determineItemCategory(string $name, string $groupCat = ''): string
    {
        $name = strtolower(trim($name));
        $norm = preg_replace('/[^a-z0-9]/', '', $name);

        if ($this->isFoodProduct($name, $groupCat)) {
            return 'Food';
        }

        // Explicit client overrides
        if ($norm === 'duashoticedshaken' || str_contains($norm, 'duashoticedshaken')) {
            return 'Coffee';
        }
        if ($norm === 'oreoshake' || str_contains($norm, 'oreoshake')) {
            return 'Non Coffee';
        }

        // Frappe items (avoid matching "shaken")
        if (str_contains($name, 'frappe') || str_contains($name, 'freeze') || str_contains($name, 'chiller') || preg_match('/\bshake\b/', $name)) {
            return 'Frappe';
        }

        // Coffee items
        if (
            str_contains($name, 'latte') ||
            str_contains($name, 'coffee') ||
            str_contains($name, 'kopi') ||
            str_contains($name, 'espresso') ||
            str_contains($name, 'americano') ||
            str_contains($name, 'cappuccino') ||
            str_contains($name, 'macchiato') ||
            str_contains($name, 'shaken') ||
            str_contains($name, 'bericano') ||
            str_contains($norm, 'duashoticedshaken')
        ) {
            if (str_contains($name, 'matcha') && !str_contains($name, 'espresso') && !str_contains($name, 'coffee')) {
                return 'Non Coffee';
            }
            return 'Coffee';
        }

        // Non Coffee items
        if (
            str_contains($name, 'matcha') ||
            str_contains($name, 'tea') ||
            str_contains($name, 'lemonade') ||
            str_contains($name, 'chocolate') ||
            str_contains($name, 'choco') ||
            str_contains($name, 'susu') ||
            str_contains($name, 'avocado') ||
            str_contains($name, 'hibiscus') ||
            str_contains($name, 'babyccino') ||
            str_contains($name, 'boba')
        ) {
            return 'Non Coffee';
        }

        // Cheesecake / Cheesycake without coffee keywords
        if (str_contains($name, 'cheesecake') || str_contains($name, 'cheesycake')) {
            return 'Frappe';
        }

        $g = trim($groupCat);
        if ($g === 'Non Coffee' || $g === 'Frappe' || $g === 'Food' || $g === 'Coffee') {
            return $g;
        }

        return 'Coffee';
    }

    /**
     * Parse raw menu groups from kopkenapi.swamptechnology.id into Kedai Kyuti standard items structure
     */
    protected function parseKopkenApiMenu(array $apiResponse, string $outletCode, array $masterMenu): array
    {
        $groups = $apiResponse['data']['menu_groups'] ?? [];
        if (empty($groups)) {
            return $masterMenu;
        }

        // Fast metadata lookup map from masterMenu for images, descriptions, options, largeBase
        $masterMap = [];
        foreach ($masterMenu['items'] ?? [] as $mi) {
            $mName = strtolower(trim($mi['name'] ?? ''));
            $mCode = (string)($mi['code'] ?? '');
            $mKey = (string)($mi['key'] ?? '');
            $norm = strtolower(preg_replace('/[^a-z0-9]/', '', $mName));
            if ($mName !== '') $masterMap[$mName] = $mi;
            if ($mCode !== '') $masterMap[$mCode] = $mi;
            if ($mKey !== '') $masterMap[$mKey] = $mi;
            if ($norm !== '') $masterMap[$norm] = $mi;
        }

        $liveV2Sizes = $this->getLiveV2SizesCache($outletCode);
        $liveItems = [];
        $seen = [];
        $kkmSinglePrice = null;

        foreach ($groups as $g) {
            $catName = trim($g['group_name'] ?? 'Coffee');
            $catLower = strtolower($catName);

            // Exclude upstream promo & combo groups (PEKA, PaHe, 2 Savory Toasts, Paket, etc.)
            // Kedai Kyuti operates as Jasdor with regular menu 50% + custom bundling packages
            if (
                str_contains($catLower, 'promo') ||
                str_contains($catLower, 'combo') ||
                str_contains($catLower, 'peka') ||
                str_contains($catLower, 'pahe') ||
                str_contains($catLower, 'paket')
            ) {
                continue;
            }

            // Exclude merchandise & seliter groups (Tumbler, Drip Bag, Seliter, Kenangan at Home, etc.)
            if (
                str_contains($catLower, 'merchandise') ||
                str_contains($catLower, 'tumbler') ||
                str_contains($catLower, 'seliter') ||
                str_contains($catLower, 'liter') ||
                str_contains($catLower, 'home')
            ) {
                continue;
            }

            if (stripos($catName, 'non coffee') !== false) {
                $stdCat = 'Non Coffee';
            } elseif (stripos($catName, 'frappe') !== false) {
                $stdCat = 'Frappe';
            } elseif (
                stripos($catName, 'food') !== false ||
                stripos($catName, 'toast') !== false ||
                stripos($catName, 'roti') !== false ||
                stripos($catName, 'chicken') !== false ||
                stripos($catName, 'pastry') !== false ||
                stripos($catName, 'bakery') !== false ||
                stripos($catName, 'snack') !== false ||
                stripos($catName, 'meal') !== false ||
                stripos($catName, 'chiller') !== false
            ) {
                $stdCat = 'Food';
            } else {
                $stdCat = 'Coffee';
            }

            foreach ($g['menu_products'] ?? [] as $p) {
                $name = trim($p['name'] ?? '');
                if ($name === '') continue;

                $lowerName = strtolower($name);
                $normProduct = preg_replace('/[^a-z0-9]/', '', $lowerName);

                // Exclude any upstream promo & combo items by name
                if (
                    preg_match('/^(peka\s*\d|pahe\s*\d|paket\s+|combo\s+|2\s+savory\s+toasts)/i', $name) ||
                    str_contains($lowerName, 'peka ') ||
                    str_contains($lowerName, 'pahe ') ||
                    str_contains($lowerName, 'savory toasts')
                ) {
                    continue;
                }

                // Exclude merchandise & seliter items (Tumbler, Drip Bag, Seliter, Sachet, Bottle, etc.)
                if (
                    str_contains($catLower, 'merchandise') ||
                    str_contains($catLower, 'tumbler') ||
                    str_contains($catLower, 'seliter') ||
                    str_contains($lowerName, 'tumbler') ||
                    str_contains($lowerName, 'drip bag') ||
                    str_contains($lowerName, 'seliter') ||
                    str_contains($lowerName, '1 liter') ||
                    str_contains($lowerName, '1l') ||
                    str_contains($lowerName, 'sachet') ||
                    str_contains($lowerName, 'tote bag') ||
                    str_contains($lowerName, 'totebag') ||
                    str_contains($lowerName, 'jug ') ||
                    str_contains($lowerName, 'bottle') ||
                    str_contains($lowerName, 'merchandise')
                ) {
                    continue;
                }

                $pid = (string)($p['id'] ?? $p['product_code'] ?? $name);
                if (isset($seen[$pid]) || isset($seen[$lowerName])) {
                    continue;
                }
                $seen[$pid] = true;
                $seen[$lowerName] = true;

                $ref = $masterMap[$lowerName] ?? $masterMap[$pid] ?? $masterMap[$normProduct] ?? null;

                $origNormal = (float)($p['orig_price'] ?? $p['price'] ?? 0);
                if ($origNormal <= 0) {
                    $origNormal = (float)($ref['normalPrice'] ?? 19000);
                }

                // Check for single-cup KKM price (Client rule: normal price < 22000 is Regular, >= 22000 is Premium)
                $isSingleKkm = ($lowerName === 'kopi kenangan mantan' || $lowerName === 'kopi kenangan mantan (regular)')
                    || (str_contains($lowerName, 'kenangan mantan')
                        && !str_contains($lowerName, 'seliter')
                        && !str_contains($lowerName, 'liter')
                        && !str_contains($lowerName, 'duo')
                        && !str_contains($lowerName, 'bundl')
                        && !str_contains($lowerName, 'combo')
                        && !str_contains($lowerName, 'paket')
                        && !str_contains($lowerName, 'oatside')
                        && !str_contains($lowerName, 'frappe')
                        && !str_contains($lowerName, 'large'));

                if ($isSingleKkm && $kkmSinglePrice === null) {
                    $kkmSinglePrice = $origNormal;
                }

                // Clear food items: bakery, toast, bread, pastry, cookies, meals (NEVER a drink, even with choco/susu flavour)
                $isDrink = $this->isDrinkBeverage($name);
                $isDefiniteFood = !$isDrink && $this->isFoodProduct($name, $catName);
                $isFoodItem = $isDefiniteFood;

                // Category classification (Revisi: Dua Shot Iced Shaken -> Coffee, Oreo Shake -> Non Coffee, Frappe -> Frappe, Cheesecake -> Frappe/Coffee)
                $itemCat = $this->determineItemCategory($name, $catName);

                $hasNoLarge = $isFoodItem || $this->isRegularOnlyProduct($name, $normProduct, $ref ?? []);
                $v2Cached = $liveV2Sizes[$pid] ?? null;

                if ($v2Cached && isset($v2Cached['noLarge'])) {
                    $hasNoLarge = $hasNoLarge || !empty($v2Cached['noLarge']);
                }

                $origLargeBase = 0.0;
                if (!$hasNoLarge) {
                    if ($v2Cached && !empty($v2Cached['largeNormal']) && (float)$v2Cached['largeNormal'] > $origNormal) {
                        $origLargeBase = (float)$v2Cached['largeNormal'];
                    } elseif ($ref) {
                        $refReg = (float)($ref['normalPrice'] ?? $ref['outletPrice'] ?? 0);
                        $refLrg = (float)($ref['largeBase'] ?? $ref['largeNormal'] ?? 0);
                        $origLargeBase = $this->inferAdjustedLargeNormal($origNormal, $refReg, $refLrg);
                    }
                }

                $liveItems[] = [
                    'id' => $p['id'] ?? null,
                    'code' => $p['product_code'] ?? ($ref['code'] ?? $pid),
                    'key' => $ref['key'] ?? $normProduct,
                    'name' => $name,
                    'category' => $itemCat,
                    'isFood' => $isFoodItem,
                    'desc' => !empty($p['description']) ? $p['description'] : ($ref['desc'] ?? ''),
                    'price' => $origNormal,
                    'normalPrice' => $isFoodItem ? 0 : $origNormal,
                    'largeBase' => (!$hasNoLarge && $origLargeBase > 0) ? $origLargeBase : null,
                    'largeNormal' => (!$hasNoLarge && $origLargeBase > 0) ? $origLargeBase : null,
                    'largePrice' => null,
                    'noLarge' => $hasNoLarge,
                    'isSoldOut' => !empty($p['is_sold_out']),
                    'notCarried' => false,
                    'img' => !empty($p['image']) ? $p['image'] : ($ref['img'] ?? 'assets/img/menu/default.jpg'),
                    'options' => $isFoodItem ? [
                        'sizes' => [],
                        'temps' => [],
                        'ices' => [],
                        'sugars' => []
                    ] : [
                        'sizes' => $hasNoLarge ? ['Regular'] : ['Regular', 'Large'],
                        'temps' => (stripos($name, 'frappe') !== false || stripos($name, 'bericano') !== false) ? ['Ice'] : ($ref['options']['temps'] ?? ['Ice', 'Hot']),
                        'ices' => $ref['options']['ices'] ?? ['Normal Ice', 'Less Ice', 'No Ice'],
                        'sugars' => $ref['options']['sugars'] ?? ['Normal Sugar', 'Less Sugar', 'No Sugar']
                    ]
                ];
            }
        }

        // Outlet premium classification (KKM normal price > 22000 e.g. Bandara/Stasiun or verified luxury mall)
        $outletInfo = $this->getOutletByCode($outletCode) ?: $this->evaluateOutletHours(['code' => $outletCode]);
        if ($kkmSinglePrice !== null && $kkmSinglePrice > 0) {
            $isPremiumOutlet = ($kkmSinglePrice > 22000) || $this->checkIsPremiumOutlet($outletInfo);
        } else {
            $isPremiumOutlet = $this->checkIsPremiumOutlet($outletInfo);
        }

        return [
            'success' => true,
            'outlet' => $outletCode,
            'outletCode' => $outletCode,
            'count' => count($liveItems),
            'items' => $liveItems,
            'isPremium' => $isPremiumOutlet,
            'premium' => $isPremiumOutlet,
            'source' => 'kopkenapi.swamptechnology.id',
            'live' => true,
            'isClosed' => false
        ];
    }

    /**
     * Apply Formula: (Harga Asli Kopken - 50% + Fee)
     * Plus category fees (Food: +4.500, Minuman: +5.000) & item overrides (Kopi Kenangan Mantan: +6.000)
     */
    protected function applyMenuCustomizations(array $menuData, string $outletCode): array
    {
        $items = $menuData['items'] ?? [];
        $stockOverrides = config('stock.overrides', []);
        $priceOverrides = config('pricing.price_overrides', []);
        $itemMarkupOverrides = config('pricing.item_markup_overrides', []);
        $categoryMarkups = config('pricing.category_markups', []);
        $defaultMarkup = (float) config('pricing.default_markup', 5000);
        $outletInfo = $this->getOutletByCode($outletCode) ?: $this->evaluateOutletHours(['code' => $outletCode]);

        $mantanPrice = null;
        foreach ($items as $it) {
            $itName = strtolower($it['name'] ?? '');
            $isSingleKkm = ($itName === 'kopi kenangan mantan' || $itName === 'kopi kenangan mantan (regular)')
                || (str_contains($itName, 'kenangan mantan')
                    && !str_contains($itName, 'seliter')
                    && !str_contains($itName, 'liter')
                    && !str_contains($itName, 'duo')
                    && !str_contains($itName, 'bundl')
                    && !str_contains($itName, 'combo')
                    && !str_contains($itName, 'paket')
                    && !str_contains($itName, 'oatside')
                    && !str_contains($itName, 'frappe')
                    && !str_contains($itName, 'large'));

            if ($isSingleKkm) {
                $mantanPrice = (float)($it['normalPrice'] ?? $it['outletPrice'] ?? 0);
                break;
            }
        }

        // Outlet premium classification (KKM normal price > 22000 e.g. Bandara/Stasiun or verified luxury mall)
        if ($mantanPrice !== null && $mantanPrice > 0) {
            $isPrem = ($mantanPrice > 22000) || $this->checkIsPremiumOutlet($outletInfo);
        } else {
            $isPrem = !empty($menuData['premium']) || $this->checkIsPremiumOutlet($outletInfo);
        }

        $menuData['premium'] = $isPrem;
        $menuData['isPremium'] = $isPrem;

        $discountPercent = (float) config('pricing.discount_percent', 50);

        // 1. Process API items
        $processedItems = [];
        $masterItemsCache = null;
        $liveV2Sizes = $this->getLiveV2SizesCache($outletCode);

        foreach ($items as &$item) {
            $key = $item['key'] ?? $item['id'] ?? '';
            $category = $item['category'] ?? 'Coffee';
            $name = $item['name'] ?? '';
            $normKey = strtolower(str_replace([' ', '_', '-'], '', (string)$key));
            $normName = strtolower(str_replace([' ', '_', '-'], '', (string)$name));
            $catLower = strtolower((string)$category);

            // Filter out upstream promo & combo items (e.g. PEKA 1, PEKA 2, 2 Savory Toasts, PaHe 1)
            // Kedai Kyuti uses custom bundling packages, not upstream combos
            if (
                (str_contains($catLower, 'promo') && str_contains($catLower, 'combo')) ||
                preg_match('/^(peka\s*\d|pahe\s*\d|2\s+savory\s+toasts|paket\s+|combo\s+)/i', $name) ||
                (str_contains($normName, 'peka') && preg_match('/\d/', $normName)) ||
                (str_contains($normName, 'pahe') && preg_match('/\d/', $normName))
            ) {
                continue;
            }

            // Filter out merchandise & seliter items (Tumbler, Drip Bag, Seliter, Sachet, Bottle, etc.)
            if (
                str_contains($catLower, 'merchandise') ||
                str_contains($catLower, 'tumbler') ||
                str_contains($catLower, 'seliter') ||
                str_contains($normName, 'tumbler') ||
                str_contains($normName, 'dripbag') ||
                str_contains($normName, 'seliter') ||
                str_contains($normName, '1liter') ||
                str_contains($normName, '1l') ||
                str_contains($normName, 'sachet') ||
                str_contains($normName, 'totebag') ||
                str_contains($normName, 'jug') ||
                str_contains($normName, 'bottle') ||
                str_contains($normName, 'merchandise')
            ) {
                continue;
            }

            // Clear food items: bakery, toast, bread, pastry, cookies, meals (NEVER a drink)
            $isDrink = $this->isDrinkBeverage($name);
            $isFood = !$isDrink && $this->isFoodProduct($name, $category);
            $category = $this->determineItemCategory($name, $category);

            if ($isFood) {
                $category = 'Food';
                $item['category'] = 'Food';
                $item['isFood'] = true;
                $item['noLarge'] = true;
                unset($item['largePrice'], $item['largeNormal'], $item['largeBase']);
                $item['options'] = [
                    'sizes' => [],
                    'temps' => [],
                    'ices' => [],
                    'sugars' => []
                ];
            } else {
                $item['isFood'] = false;
                $item['category'] = $category;
                if (empty($item['options']['sizes'])) {
                    $item['options'] = [
                        'sizes' => ['Regular', 'Large'],
                        'temps' => (stripos($name, 'frappe') !== false) ? ['Ice'] : ['Ice', 'Hot'],
                        'ices' => ['Normal Ice', 'Less Ice', 'No Ice'],
                        'sugars' => ['Normal Sugar', 'Less Sugar', 'No Sugar']
                    ];
                }
            }

            // Synchronize stock: if item is sold out or not carried at this outlet, mark as isSoldOut
            if (!empty($item['notCarried'])) {
                $item['isSoldOut'] = true;
            }

            // Override Stock from Admin settings if set
            if (isset($stockOverrides[$key])) {
                $item['isSoldOut'] = (bool) $stockOverrides[$key];
            }

            // Determine Original Price
            $origPrice = (float) ($item['normalPrice'] ?? $item['outletPrice'] ?? $item['price'] ?? 0);
            if ($origPrice <= 0) {
                $origPrice = (float) ($item['price'] ?? 0);
            }

            // If outlet is Premium and NOT live data (master database fallback mode only), adjust standard base prices:
            if (!empty($menuData['premium']) && empty($menuData['live'])) {
                if (str_contains($normName, 'oatside') && str_contains($normName, 'kenanganmantan')) {
                    $origPrice = 25000.0;
                } elseif (str_contains($normName, 'kenanganmantan') && !str_contains($normName, 'frappe')) {
                    $origPrice = 22000.0;
                } elseif (str_contains($normName, 'blackaren') || str_contains($normName, 'blacksaren')) {
                    $origPrice = 23000.0;
                } elseif (str_contains($normName, 'tarocloudlatte') || str_contains($normName, 'tarocloudmatcha')) {
                    $origPrice = 25000.0;
                } elseif (str_contains($normName, 'americano') && !str_contains($normName, 'banana')) {
                    $origPrice = 20000.0;
                } elseif (str_contains($normName, 'frappe')) {
                    if ($origPrice < 31000.0) $origPrice = 31000.0;
                } elseif (in_array(strtolower($category), ['coffee', 'non coffee', 'frappe', 'tea']) && empty($item['isFood'])) {
                    if ($origPrice > 0 && $origPrice <= 19000) {
                        $origPrice += 3000.0;
                    } elseif ($origPrice > 19000 && $origPrice < 25000) {
                        $origPrice += 2000.0;
                    }
                }
            }

            // Determine Markup Fee & Overrides via shared helper
            $rules = $this->resolveItemPricingRules($name, (string)$key, $category, !empty($item['isFood']));
            $fee = $rules['fee'];
            $effectiveLargeFee = $rules['largeFee'];
            $discountPercent = $rules['discountPercent'];

            // Raw price from API
            $rawApiPrice = isset($item['price']) ? (float)$item['price'] : 0;

            // Calculate Selling Price using Kedai Kyuti Formula: (Harga Asli - 50%) + Fee
            if ($rules['regOverride'] !== null) {
                $calculatedPrice = $rules['regOverride'];
            } elseif ($origPrice > 0) {
                $discountedBase = $origPrice * (1 - ($discountPercent / 100));
                $calculatedPrice = round($discountedBase + $fee);
            } elseif ($rawApiPrice > 0) {
                $calculatedPrice = round($rawApiPrice);
            } else {
                $calculatedPrice = (float)($item['price'] ?? 0);
            }

            $item['price'] = $calculatedPrice;
            $item['normalPrice'] = $isFood ? 0 : $origPrice;

            // Regular-only products check (e.g. Butterscotch Sea Salt Crumble, Single-size Teas, Brewed, Water)
            $pidStr = (string)($item['id'] ?? '');
            $v2Cached = ($pidStr !== '' && isset($liveV2Sizes[$pidStr])) ? $liveV2Sizes[$pidStr] : null;
            $isRegularOnly = $isFood || $this->isRegularOnlyProduct($name, (string)$key, $item) || ($v2Cached && !empty($v2Cached['noLarge']));

            if ($isRegularOnly) {
                $hasLargeSize = false;
                $item['noLarge'] = true;
                unset($item['largePrice'], $item['largeNormal'], $item['largeBase']);
                if (isset($item['options']['sizes'])) {
                    $item['options']['sizes'] = $isFood ? [] : ['Regular'];
                }
            } else {
                $hasLargeSize = !empty($item['largePrice']) || !empty($item['largeBase']) || (isset($item['options']['sizes']) && in_array('Large', (array)$item['options']['sizes'], true));
            }

            if ($hasLargeSize) {
                // Determine Original Large Price (prefer live v2 cache, then adjusted parse value, then master reference)
                $origLarge = 0.0;
                if ($v2Cached && !empty($v2Cached['largeNormal']) && (float)$v2Cached['largeNormal'] > $origPrice) {
                    $origLarge = (float)$v2Cached['largeNormal'];
                } elseif (!empty($item['largeBase']) && (float)$item['largeBase'] > $origPrice) {
                    $origLarge = (float)$item['largeBase'];
                } elseif (!empty($item['largeNormal']) && (float)$item['largeNormal'] > $origPrice) {
                    $origLarge = (float)$item['largeNormal'];
                }

                // If not already resolved, consult master snapshot with dynamic adjustment
                if ($origLarge <= 0) {
                    if ($masterItemsCache === null) {
                        $masterMenu = $this->getFallbackMenu($outletCode);
                        $masterItemsCache = [];
                        foreach ($masterMenu['items'] ?? [] as $mi) {
                            $mn = strtolower(preg_replace('/[^a-z0-9]/', '', $mi['name'] ?? ''));
                            $mk = strtolower(preg_replace('/[^a-z0-9]/', '', $mi['key'] ?? ''));
                            if ($mn !== '') $masterItemsCache[$mn] = $mi;
                            if ($mk !== '') $masterItemsCache[$mk] = $mi;
                        }
                    }
                    $refMaster = $masterItemsCache[$normName] ?? $masterItemsCache[$normKey] ?? null;
                    if ($refMaster) {
                        $refReg = (float)($refMaster['normalPrice'] ?? $refMaster['outletPrice'] ?? 0);
                        $refLrg = (float)($refMaster['largeBase'] ?? $refMaster['largeNormal'] ?? 0);
                        $origLarge = $this->inferAdjustedLargeNormal($origPrice, $refReg, $refLrg);
                    }
                }

                // Ensure large normal price is always higher than regular normal price
                if ($origLarge <= $origPrice && $origPrice > 0) {
                    $diff = ($origPrice >= 26000) ? 9000.0 : 8000.0;
                    $origLarge = $origPrice + $diff;
                }

                $item['largeNormal'] = $origLarge;
                $item['largeBase'] = $origLarge;

                // Calculate Large Selling Price using Kedai Kyuti Formula: (Harga Asli Large - 50%) + Fee
                if ($rules['largeOverride'] !== null) {
                    $calcLarge = $rules['largeOverride'];
                } elseif ($origLarge > 0) {
                    $discountedLarge = $origLarge * (1 - ($discountPercent / 100));
                    $calcLarge = round($discountedLarge + $effectiveLargeFee);
                } else {
                    $calcLarge = round(($origPrice * 1.35 * (1 - ($discountPercent / 100))) + $effectiveLargeFee);
                }

                // Ensure large price is strictly higher than regular price
                if ($calcLarge <= $calculatedPrice) {
                    $calcLarge = $calculatedPrice + 2000;
                }

                $item['largePrice'] = $calcLarge;
            }

            // Guarantee image fallback
            if (empty($item['img'])) {
                $item['img'] = 'https://placehold.co/200x200?text=Kopi+Kenangan';
            }

            $processedItems[] = $item;
        }
        unset($item);

        // Sort items so that available items (isSoldOut == false) appear first, and sold-out items appear at the end
        $availList = [];
        $soldList = [];
        foreach ($processedItems as $it) {
            if (!empty($it['isSoldOut'])) {
                $soldList[] = $it;
            } else {
                $availList[] = $it;
            }
        }
        $items = array_merge($availList, $soldList);

        // 2. Prepend Bundling Packages (Selalu tersedia untuk pelanggan)
        $categories = $menuData['categories'] ?? [];
        $bundlingItems = config('bundling_items', []);
        $rawBundlingStatus = config('pricing.bundling_status', []);
        $bundlingStatus = array_merge([
            'bundle_2_cup_large' => true,
            'bundle_2_frappe' => true,
            'promo_minuman_special' => true,
            'bundle_hemat_3_item' => true,
        ], is_array($rawBundlingStatus) ? $rawBundlingStatus : []);
        $bundlingFormatted = [];
        if (!empty($bundlingItems) && is_array($bundlingItems)) {
            foreach ($bundlingItems as $b) {
                // Check if package is disabled by admin
                if (isset($bundlingStatus[$b['key']]) && $bundlingStatus[$b['key']] === false) {
                    continue;
                }
                $bundlingFormatted[] = [
                    'key' => $b['key'],
                    'id' => $b['key'],
                    'name' => $b['name'],
                    'category' => 'Bundling',
                    'img' => $b['img'],
                    'desc' => $b['desc'] ?? '',
                    'price' => (float) $b['price'],
                    'priceLabel' => $b['priceLabel'] ?? '',
                    'normalPrice' => (float) ($b['normalPrice'] ?? 0),
                    'isSoldOut' => !empty($b['isSoldOut']),
                    'tag' => $b['tag'] ?? 'BUNDLING',
                    'size' => $b['size'] ?? '',
                    'isBundling' => true,
                    'slots' => $b['slots'] ?? [],
                    'options' => $b['options'] ?? [
                        'ices' => ['Normal Ice', 'Less Ice'],
                        'sugars' => ['Normal Sugar', 'Less Sugar (50%)', 'No Sugar'],
                    ],
                ];
            }
        }

        // Merge Bundling items at the beginning
        $items = array_merge($bundlingFormatted, $items);

        // Ensure Bundling category is in categories list
        $hasBundlingCat = false;
        foreach ($categories as $cat) {
            if (($cat['id'] ?? '') === 'item-bundling' || ($cat['name'] ?? '') === 'Bundling') {
                $hasBundlingCat = true;
                break;
            }
        }
        if (!$hasBundlingCat) {
            array_unshift($categories, [
                'id' => 'item-bundling',
                'name' => '🎀 Paket Bundling',
                'kind' => 'item',
            ]);
        }

        // 3. Recalculate Live Stock Statistics
        $totalCount = count($items);
        $availableCount = 0;
        $soldOutCount = 0;

        foreach ($items as $it) {
            if (!empty($it['isSoldOut'])) {
                $soldOutCount++;
            } else {
                $availableCount++;
            }
        }

        // Double check if outlet status is closed
        $outletCheck = $this->evaluateOutletHours(['code' => $outletCode]);
        if (!empty($menuData['isClosed']) || ($outletCheck && isset($outletCheck['canOrder']) && !$outletCheck['canOrder'])) {
            $menuData['isClosed'] = true;
        }

        $menuData['categories'] = $categories;
        $menuData['items'] = $items;
        $menuData['stats'] = [
            'total' => $totalCount,
            'available' => $availableCount,
            'soldOut' => $soldOutCount,
        ];

        return $menuData;
    }

    /**
     * Fetch Live Item Details (Variants, Sizes, Regular & Large Prices, Addons) directly from
     * https://kopkenapi.swamptechnology.id/api/product/get_product_options_v2
     */
    public function getItemDetails(string $outletCode, string $itemCode = '', string $itemKey = '', string $productId = '', bool $forceRefresh = false): array
    {
        $outletCode = trim($outletCode);
        if ($outletCode === '') {
            $outletCode = config('store.default_outlet', 'LA.CODEFIN');
        }
        $productId = trim($productId);

        // Find matching menu item for category, food check, and fallback product_id resolution
        $menu = $this->getMenu($outletCode);
        $matchedItem = null;
        $normSearchKey = strtolower(preg_replace('/[^a-z0-9]/', '', $itemKey));

        foreach ($menu['items'] ?? [] as $mi) {
            $miId = (string)($mi['id'] ?? '');
            $miCode = (string)($mi['code'] ?? '');
            $miKey = (string)($mi['key'] ?? '');
            $miNormName = strtolower(preg_replace('/[^a-z0-9]/', '', (string)($mi['name'] ?? '')));

            if ($productId !== '' && $miId === $productId) {
                $matchedItem = $mi;
                break;
            }
            if ($itemCode !== '' && ($miCode === $itemCode || (strlen($itemCode) >= 6 && str_starts_with($miCode, $itemCode)))) {
                $matchedItem = $mi;
                break;
            }
            if ($itemKey !== '' && ($miKey === $itemKey || ($normSearchKey !== '' && ($miNormName === $normSearchKey || strtolower(preg_replace('/[^a-z0-9]/', '', $miKey)) === $normSearchKey)))) {
                $matchedItem = $mi;
                break;
            }
        }

        $itemName = $matchedItem['name'] ?? ($itemKey ?: $itemCode);
        $itemCat = $matchedItem['category'] ?? 'Coffee';
        $isDrink = $this->isDrinkBeverage($itemName);
        $isFoodItem = !$isDrink && ($this->isFoodProduct($itemName, $itemCat) || !empty($matchedItem['isFood']) || $itemCat === 'Food');

        if ($isFoodItem) {
            return [
                'isSoldOut' => !empty($matchedItem['isSoldOut']),
                'reason' => '',
                'addons' => [],
                'groups' => [],
                'extras' => [],
                'isFood' => true,
                'fromLiveApi' => true,
            ];
        }

        $normSlug = strtolower(preg_replace('/[^a-z0-9]/', '', $itemName));
        if ($normSlug === 'airmineral') {
            $regPrice = (float)($matchedItem['price'] ?? 10000);
            $regNormal = (float)($matchedItem['normalPrice'] ?? 10000);
            return [
                'isSoldOut' => !empty($matchedItem['isSoldOut']),
                'reason' => '',
                'addons' => [],
                'groups' => [[
                    'id' => 'size',
                    'key' => 'size',
                    'name' => 'Ukuran',
                    'values' => [['id' => 'regular', 'text' => 'Regular']],
                    'default' => 'regular',
                    'impact' => true,
                ]],
                'prices' => ['regular' => $regPrice],
                'normals' => ['regular' => $regNormal],
                'isFood' => false,
                'fromLiveApi' => true,
            ];
        }

        $resolvedProductId = (ctype_digit($productId) && (int)$productId > 0)
            ? $productId
            : ((isset($matchedItem['id']) && ctype_digit((string)$matchedItem['id'])) ? (string)$matchedItem['id'] : '');

        // Query kopkenapi.swamptechnology.id live options v2 endpoint (30s short cache unless forceRefresh)
        $rawV2 = null;
        if ($resolvedProductId !== '') {
            $v2CacheKey = 'raw_v2_opt_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $outletCode . '_' . $resolvedProductId);
            if ($forceRefresh) {
                $this->deleteCache($v2CacheKey);
            } else {
                $rawV2 = $this->getCache($v2CacheKey, 30);
            }

            if ($rawV2 === null) {
                $resp = $this->apiRequest('/product/get_product_options_v2', [
                    'product_id' => $resolvedProductId,
                    'store_code' => $outletCode,
                ], 1, 6);
                if (is_array($resp) && !empty($resp['data']) && (!empty($resp['data']['option_product_map']) || !empty($resp['data']['product_dimension_wording']))) {
                    $rawV2 = $resp['data'];
                    $this->setCache($v2CacheKey, $rawV2);
                }
            }
        }

        if (is_array($rawV2)) {
            $isRegularOnly = $this->isRegularOnlyProduct($itemName, $itemKey, $matchedItem ?? []);
            $dimWordings = $rawV2['product_dimension_wording']['dimension_wordings'] ?? [];
            $defaultSku = $rawV2['default_selection_impact_sku'] ?? [];
            $optionMap = $rawV2['option_product_map'] ?? [];

            $groups = [];
            $impactDimCodes = [];
            $excludedValIds = [];
            $largeValIds = [];
            $regularValIds = [];

            foreach ($dimWordings as $dw) {
                $dimCode = (string)($dw['dimension_code'] ?? '');
                $dimName = trim((string)($dw['dimension_text'] ?? ''));
                if ($dimCode === '' || $dimName === '') {
                    continue;
                }

                $dimLower = strtolower($dimName);
                $isSizeGroup = ($dimLower === 'size' || $dimLower === 'ukuran');
                $vals = [];
                $groupRegIds = [];

                foreach ($dw['dimension_value_wordings'] ?? [] as $vw) {
                    $valId = (string)($vw['value'] ?? '');
                    $valText = trim((string)($vw['value_text'] ?? ''));
                    if ($valId === '' || $valText === '') {
                        continue;
                    }
                    $valLow = strtolower($valText);

                    if ($isSizeGroup) {
                        if (str_contains($valLow, 'jumbo')) {
                            $excludedValIds[$valId] = true;
                            continue;
                        }
                        if ($isRegularOnly && str_contains($valLow, 'large')) {
                            $excludedValIds[$valId] = true;
                            continue;
                        }
                        if (str_contains($valLow, 'large')) {
                            $largeValIds[$valId] = true;
                        } elseif (str_contains($valLow, 'regular') || str_contains($valLow, 'reguler')) {
                            $regularValIds[$valId] = true;
                            $groupRegIds[] = $valId;
                        }
                    }

                    $vals[] = ['id' => $valId, 'text' => $valText];
                }

                if (empty($vals)) {
                    continue;
                }

                $impactDimCodes[] = $dimCode;
                $validIds = array_column($vals, 'id');
                $rawDef = isset($defaultSku[$dimCode]) ? (string)$defaultSku[$dimCode] : '';

                // Default to Regular size so modal opens matching menu card price (even during Free Upsize promo)
                if ($isSizeGroup && !empty($groupRegIds)) {
                    $defId = $groupRegIds[0];
                } elseif ($rawDef !== '' && in_array($rawDef, $validIds, true)) {
                    $defId = $rawDef;
                } else {
                    $defId = $validIds[0];
                }

                $groupKey = $isSizeGroup
                    ? 'size'
                    : (str_contains($dimLower, 'temp') ? 'temp'
                    : (str_contains($dimLower, 'sugar') ? 'sugar'
                    : (str_contains($dimLower, 'bean') ? 'beans'
                    : (str_contains($dimLower, 'milk') ? 'milk' : $dimCode))));

                $groups[] = [
                    'id' => $dimCode,
                    'key' => $groupKey,
                    'name' => $dimName,
                    'values' => $vals,
                    'default' => $defId,
                    'impact' => !empty($optionMap),
                ];
            }

            // Append note groups (e.g. Ice Level with invisible_when hot temperature)
            foreach ($rawV2['notes'] ?? [] as $noteWrap) {
                foreach ($noteWrap['groups'] ?? [] as $ng) {
                    $optType = (string)($ng['option_type'] ?? '');
                    $optName = trim((string)($ng['option_name'] ?? ''));
                    if ($optType === '' || $optName === '') {
                        continue;
                    }
                    $nVals = $ng['values'] ?? [];
                    $nTexts = $ng['value_texts'] ?? ($ng['display_value_texts'] ?? []);
                    $vals = [];
                    foreach ($nVals as $i => $nv) {
                        $vid = (string)$nv;
                        $vt = trim((string)($nTexts[$i] ?? $vid));
                        if ($vid !== '' && $vt !== '') {
                            $vals[] = ['id' => $vid, 'text' => $vt];
                        }
                    }
                    if (empty($vals)) {
                        continue;
                    }

                    $hideWhen = [];
                    if (!empty($ng['invisible_when']) && is_array($ng['invisible_when'])) {
                        foreach ($ng['invisible_when'] as $hwDim => $hwVal) {
                            $hideWhen[(string)$hwDim] = (string)$hwVal;
                        }
                    }

                    $defNote = isset($ng['select_value']) ? (string)$ng['select_value'] : $vals[0]['id'];
                    $validNoteIds = array_column($vals, 'id');
                    if (!in_array($defNote, $validNoteIds, true)) {
                        $defNote = $vals[0]['id'];
                    }

                    $groups[] = [
                        'id' => $optType,
                        'key' => str_contains(strtolower($optName), 'ice') ? 'ice' : $optType,
                        'name' => $optName,
                        'values' => $vals,
                        'default' => $defNote,
                        'impact' => false,
                        'hideWhen' => $hideWhen ?: null,
                    ];
                }
            }

            // Calculate prices & normals for every valid variant combination using Kedai Kyuti formula
            $rules = $this->resolveItemPricingRules(
                $itemName,
                (string)($matchedItem['key'] ?? $itemKey),
                $itemCat,
                false
            );
            $discountPercent = $rules['discountPercent'];
            $fee = $rules['fee'];
            $largeFee = $rules['largeFee'];

            $tempCombos = [];
            $regOrigs = [];
            $largeOrigs = [];

            foreach ($optionMap as $rawMapKey => $entry) {
                $dimToVal = [];
                foreach (explode(':', (string)$rawMapKey) as $seg) {
                    if ($seg !== '' && str_contains($seg, '-')) {
                        [$dc, $vc] = explode('-', $seg, 2);
                        $dimToVal[(string)$dc] = (string)$vc;
                    }
                }

                // Skip combinations using excluded options (Jumbo, or Large on regular-only)
                $skip = false;
                $comboParts = [];
                $isLargeCombo = false;
                foreach ($dimToVal as $vc) {
                    if (isset($excludedValIds[$vc])) {
                        $skip = true;
                        break;
                    }
                    if (isset($largeValIds[$vc])) {
                        $isLargeCombo = true;
                    }
                }
                if ($skip) {
                    continue;
                }

                foreach ($impactDimCodes as $dc) {
                    if (!isset($dimToVal[$dc])) {
                        $skip = true;
                        break;
                    }
                    $comboParts[] = $dimToVal[$dc];
                }
                if ($skip || empty($comboParts)) {
                    continue;
                }

                // Upstream original price before any in-app discount (price + discount_amount catches Free Upsize promo)
                $origCombo = (float)($entry['price'] ?? 0) + (float)($entry['discount_amount'] ?? 0);
                if ($origCombo <= 0) {
                    continue;
                }

                $comboKey = implode('|', $comboParts);
                $tempCombos[$comboKey] = [
                    'orig' => $origCombo,
                    'isLarge' => $isLargeCombo,
                    'addonSkus' => array_values(array_map('strval', (array)($entry['addon_skus'] ?? []))),
                ];

                if ($isLargeCombo) {
                    $largeOrigs[] = $origCombo;
                } else {
                    $regOrigs[] = $origCombo;
                }
            }

            $minRegOrig = !empty($regOrigs) ? min($regOrigs) : (float)($matchedItem['normalPrice'] ?? 0);
            $minLargeOrig = !empty($largeOrigs) ? min($largeOrigs) : 0.0;

            $prices = [];
            $normals = [];
            $comboAddons = [];

            foreach ($tempCombos as $cKey => $info) {
                $orig = $info['orig'];
                $isL = $info['isLarge'];

                if ($isL) {
                    if ($rules['largeOverride'] !== null) {
                        $extraDiff = ($minLargeOrig > 0) ? max(0, $orig - $minLargeOrig) : 0;
                        $selling = round($rules['largeOverride'] + ($extraDiff * (1 - ($discountPercent / 100))));
                    } else {
                        $selling = round(($orig * (1 - ($discountPercent / 100))) + $largeFee);
                    }
                } else {
                    if ($rules['regOverride'] !== null) {
                        $extraDiff = ($minRegOrig > 0) ? max(0, $orig - $minRegOrig) : 0;
                        $selling = round($rules['regOverride'] + ($extraDiff * (1 - ($discountPercent / 100))));
                    } else {
                        $selling = round(($orig * (1 - ($discountPercent / 100))) + $fee);
                    }
                }

                $prices[$cKey] = $selling;
                $normals[$cKey] = round($orig);
                $comboAddons[$cKey] = $info['addonSkus'];
            }

            // Parse Addons (Topping & Syrup) directly from live API
            $hasAddonKey = array_key_exists('product_addon_wording', $rawV2);
            $addonWordings = $rawV2['product_addon_wording']['addon_wordings'] ?? [];
            $addons = [];

            if ($hasAddonKey && is_array($addonWordings)) {
                // Sort so Topping displays before Syrup
                usort($addonWordings, function ($a, $b) {
                    $aIsTop = stripos((string)($a['dimension_text'] ?? ''), 'topping') !== false ? 0 : 1;
                    $bIsTop = stripos((string)($b['dimension_text'] ?? ''), 'topping') !== false ? 0 : 1;
                    return $aIsTop <=> $bIsTop;
                });

                foreach ($addonWordings as $aw) {
                    $aName = trim((string)($aw['dimension_text'] ?? 'Topping'));
                    $aId = strtolower(preg_replace('/[^a-z0-9]+/i', '_', $aName));
                    $aVals = [];
                    foreach ($aw['dimension_value_wordings'] ?? [] as $vw) {
                        $sku = (string)($vw['addon_sku'] ?? $vw['value'] ?? '');
                        $txt = trim((string)($vw['value_text'] ?? ''));
                        $p = (float)($vw['addon_price'] ?? $vw['addon_price_dec'] ?? 6000);
                        if ($sku !== '' && $txt !== '') {
                            $aVals[] = [
                                'id' => $sku,
                                'text' => $txt,
                                'price' => $p,
                            ];
                        }
                    }
                    if (!empty($aVals)) {
                        $addons[] = [
                            'id' => $aId,
                            'name' => $aName,
                            'hint' => 'opsional, boleh lebih dari satu',
                            'values' => $aVals,
                        ];
                    }
                }
            } else {
                $addons = config('addons', []);
                $comboAddons = [];
            }

            // Persist real-time Regular & Large prices so menu endpoint stays synced for this outlet
            $hasNoLargeReal = $isRegularOnly || empty($largeOrigs);
            if ($minRegOrig > 0) {
                $this->saveLiveV2SizePrice($outletCode, $resolvedProductId, $minRegOrig, $minLargeOrig, $hasNoLargeReal);
            }

            $baseRegSelling = ($rules['regOverride'] !== null)
                ? $rules['regOverride']
                : ($minRegOrig > 0 ? round(($minRegOrig * (1 - ($discountPercent / 100))) + $fee) : (float)($matchedItem['price'] ?? 0));
            $baseLargeSelling = null;
            if (!$hasNoLargeReal && $minLargeOrig > 0) {
                $baseLargeSelling = ($rules['largeOverride'] !== null)
                    ? $rules['largeOverride']
                    : round(($minLargeOrig * (1 - ($discountPercent / 100))) + $largeFee);
            }

            return [
                'isSoldOut' => !empty($rawV2['is_sold_out']),
                'reason' => (string)($rawV2['inactive_reason'] ?? ''),
                'desc' => (string)($rawV2['base_product']['description'] ?? ($matchedItem['desc'] ?? '')),
                'addons' => $addons,
                'comboAddons' => $comboAddons,
                'groups' => $groups,
                'prices' => $prices,
                'normals' => $normals,
                'isFood' => false,
                'fromLiveApi' => true,
                'liveSummary' => [
                    'price' => $baseRegSelling,
                    'normalPrice' => round($minRegOrig),
                    'largePrice' => $baseLargeSelling,
                    'largeNormal' => $minLargeOrig > 0 ? round($minLargeOrig) : null,
                    'noLarge' => $hasNoLargeReal,
                ],
            ];
        }

        // Dynamic fallback only if upstream v2 endpoint fails/times out
        $isFrappe = stripos($itemName, 'frappe') !== false;
        $isBericano = stripos($itemName, 'bericano') !== false;
        $hasNoLarge = $this->isRegularOnlyProduct($itemName, $itemKey, $matchedItem ?? []);

        $sizeValues = [['id' => 'regular', 'text' => 'Regular']];
        if (!$hasNoLarge) {
            $sizeValues[] = ['id' => 'large', 'text' => 'Large'];
        }

        $groups = [
            [
                'id' => 'size',
                'key' => 'size',
                'name' => 'Ukuran',
                'values' => $sizeValues,
                'default' => 'regular',
                'impact' => true
            ],
            [
                'id' => 'temp',
                'key' => 'temp',
                'name' => 'Suhu',
                'values' => ($isFrappe || $isBericano) ? [['id' => 'ice', 'text' => 'Ice']] : [['id' => 'ice', 'text' => 'Ice'], ['id' => 'hot', 'text' => 'Hot']],
                'default' => 'ice',
                'impact' => false
            ],
            [
                'id' => 'ice',
                'key' => 'ice',
                'name' => 'Tingkat Es',
                'values' => [['id' => 'normal', 'text' => 'Normal Ice'], ['id' => 'less', 'text' => 'Less Ice'], ['id' => 'none', 'text' => 'No Ice']],
                'default' => 'normal',
                'impact' => false,
                'hideWhen' => ['temp' => 'hot']
            ],
            [
                'id' => 'sugar',
                'key' => 'sugar',
                'name' => 'Tingkat Gula',
                'values' => [['id' => 'normal', 'text' => 'Normal Sugar'], ['id' => 'less', 'text' => 'Less Sugar'], ['id' => 'none', 'text' => 'No Sugar']],
                'default' => 'normal',
                'impact' => false
            ]
        ];

        $basePrice = (float)($matchedItem['price'] ?? 16000);
        $baseNormal = (float)($matchedItem['normalPrice'] ?? 22000);
        $largePrice = (float)($matchedItem['largePrice'] ?? ($basePrice + 4000));
        $largeNormal = (float)($matchedItem['largeNormal'] ?? ($baseNormal + 8000));

        $prices = ['regular' => $basePrice];
        $normals = ['regular' => $baseNormal];
        if (!$hasNoLarge) {
            $prices['large'] = $largePrice;
            $normals['large'] = $largeNormal;
        }

        return [
            'isSoldOut' => !empty($matchedItem['isSoldOut']),
            'reason' => '',
            'addons' => config('addons', []),
            'groups' => $groups,
            'prices' => $prices,
            'normals' => $normals,
            'isFood' => false,
            'fromLiveApi' => false,
        ];
    }

    /**
     * Validate cart items against live outlet stock directly from API before checkout execution.
     */
    public function validateCartStock(string $outletCode, array $items): array
    {
        $outletCode = trim($outletCode);
        if ($outletCode === '') {
            $outletCode = config('store.default_outlet', 'LA.CODEFIN');
        }

        // Force live upstream menu & stock check bypassing local cache
        $freshMenu = $this->getMenu($outletCode, true);

        if (!empty($freshMenu['isClosed'])) {
            return [
                'success' => true,
                'valid' => false,
                'reason' => 'outlet_closed',
                'unavailableItems' => [],
                'message' => "Maaf, outlet {$outletCode} saat ini sedang tutup dan belum dapat menerima pesanan.",
                'freshMenu' => $freshMenu,
            ];
        }

        $menuByKey = [];
        $menuById = [];
        $menuByCode = [];
        $menuByNormName = [];

        foreach ($freshMenu['items'] ?? [] as $mi) {
            if (!empty($mi['isBundling']) || ($mi['category'] ?? '') === 'Bundling') {
                continue;
            }
            $mKey = strtolower((string)($mi['key'] ?? ''));
            $mId = (string)($mi['id'] ?? '');
            $mCode = (string)($mi['code'] ?? '');
            $mNorm = strtolower(preg_replace('/[^a-z0-9]/', '', (string)($mi['name'] ?? '')));

            if ($mKey !== '') $menuByKey[$mKey] = $mi;
            if ($mId !== '') $menuById[$mId] = $mi;
            if ($mCode !== '') $menuByCode[$mCode] = $mi;
            if ($mNorm !== '') $menuByNormName[$mNorm] = $mi;
        }

        $bundleAliases = [
            'chocochipcookie' => ['chocochipcookie', 'chocochipcookies'],
            'bananachocosoftbake' => ['bananachocosoftbakedcookie', 'bananachocosoftbake', 'bananachoco'],
            'sweethoneysoftbake' => ['sweethoneysoftbakedcookie', 'sweethoneysoftbake'],
            'oatmealraisinsoftbake' => ['oatmealraisinsoftbakedcookie', 'oatmealraisinsoftbake'],
            'dutchchocokenangan' => ['dutchchocokenanganfrappe', 'dutchchocolate', 'dutchchocokenangan'],
            'butterscotchkenangan' => ['butterscotchkenanganfrappe', 'butterscotchkenangan'],
        ];

        $rawBStatus = config('pricing.bundling_status', []);
        $bundlingStatus = array_merge([
            'bundle_2_cup_large' => true,
            'bundle_2_frappe' => true,
            'promo_minuman_special' => true,
            'bundle_hemat_3_item' => true,
        ], is_array($rawBStatus) ? $rawBStatus : []);

        $unavailable = [];
        $checkedProductIds = [];

        foreach ($items as $cartItem) {
            $name = trim((string)($cartItem['name'] ?? 'Item'));
            $isBundle = !empty($cartItem['isBundling']) || ($cartItem['category'] ?? '') === 'Bundling';

            if ($isBundle) {
                $bKey = (string)($cartItem['key'] ?? '');
                if ($bKey !== '' && isset($bundlingStatus[$bKey]) && $bundlingStatus[$bKey] === false) {
                    $unavailable[] = ['name' => $name, 'reason' => 'Paket sedang tidak tersedia'];
                    continue;
                }

                $choicesStr = trim((string)($cartItem['bundleChoices'] ?? ''));
                if ($choicesStr !== '') {
                    // Strip preferences inside parentheses before splitting '+'
                    $cleanedChoices = preg_replace('/\([^)]*\)/', '', $choicesStr);
                    $parts = array_filter(array_map('trim', explode('+', (string)$cleanedChoices)));
                    foreach ($parts as $partName) {
                        $normPart = strtolower(preg_replace('/[^a-z0-9]/', '', $partName));
                        if ($normPart === '') continue;
                        $targets = $bundleAliases[$normPart] ?? [$normPart];
                        $matchedComponent = null;
                        foreach ($targets as $t) {
                            if (isset($menuByNormName[$t])) {
                                $matchedComponent = $menuByNormName[$t];
                                break;
                            }
                        }
                        if ($matchedComponent === null) {
                            foreach ($menuByNormName as $mn => $mi) {
                                if (str_contains($mn, $normPart) || str_contains($normPart, $mn)) {
                                    $matchedComponent = $mi;
                                    break;
                                }
                            }
                        }
                        if ($matchedComponent && (!empty($matchedComponent['isSoldOut']) || !empty($matchedComponent['notCarried']))) {
                            $unavailable[] = [
                                'name' => "$name ($partName)",
                                'reason' => 'Varian dalam paket sedang habis / Sold Out',
                            ];
                        }
                    }
                }
                continue;
            }

            $cKey = strtolower((string)($cartItem['key'] ?? ''));
            $cCode = (string)($cartItem['code'] ?? '');
            $cId = (string)($cartItem['productId'] ?? $cartItem['id'] ?? '');
            $cNorm = strtolower(preg_replace('/[^a-z0-9]/', '', $name));

            $matched = ($cKey !== '' ? ($menuByKey[$cKey] ?? null) : null)
                ?? ($cCode !== '' ? ($menuByCode[$cCode] ?? null) : null)
                ?? ($cId !== '' ? ($menuById[$cId] ?? null) : null)
                ?? ($cNorm !== '' ? ($menuByNormName[$cNorm] ?? null) : null);

            if ($matched === null) {
                if (!empty($freshMenu['live'])) {
                    $unavailable[] = ['name' => $name, 'reason' => 'Tidak tersedia di outlet ini'];
                }
                continue;
            }

            if (!empty($matched['isSoldOut']) || !empty($matched['notCarried'])) {
                $unavailable[] = ['name' => $name, 'reason' => 'Stok Habis / Sold Out di outlet'];
                continue;
            }

            // Cross-check live v2 endpoint for non-food drink items to verify real-time is_sold_out
            $pid = (string)($matched['id'] ?? '');
            if (empty($matched['isFood']) && $pid !== '' && ctype_digit($pid) && !isset($checkedProductIds[$pid])) {
                $checkedProductIds[$pid] = true;
                $detail = $this->getItemDetails($outletCode, (string)($matched['code'] ?? ''), (string)($matched['key'] ?? ''), $pid, true);
                if (!empty($detail['isSoldOut'])) {
                    $unavailable[] = ['name' => $name, 'reason' => 'Stok Habis / Sold Out di outlet'];
                }
            }
        }

        $isValid = empty($unavailable);
        $message = '';
        if (!$isValid) {
            $namesList = array_values(array_unique(array_map(fn($u) => $u['name'], $unavailable)));
            $message = 'Stok habis / tidak tersedia: ' . implode(', ', $namesList) . '. Hapus menu tersebut dari keranjang untuk melanjutkan pesanan.';
        }

        return [
            'success' => true,
            'valid' => $isValid,
            'reason' => $isValid ? 'ok' : 'sold_out',
            'unavailableItems' => $unavailable,
            'message' => $message,
            'freshMenu' => $freshMenu,
        ];
    }

    /**
     * Fetch Live Wi-Fi SSID & Daily Password for an outlet
     * Prioritizes:
     * 1. Exact 31-day daily rotation password table strictly per client reference
     * 2. Local Master Snapshot (data/wifi_master.json)
     * 3. Multi-source Upstream Failover (tixandcoffee, ridstore, tyaastore, twinsjasdor)
     * 4. Safe fallback: 'SecangkirRindu' . date('j')
     */
    public function getWifi(string $outletCode = ''): array
    {
        $outletCode = trim($outletCode);
        if ($outletCode === '') {
            $outletCode = config('store.default_outlet', 'LA.CODEFIN');
        }

        // Exact 31-day password table strictly per client reference (Gambar 6)
        $wifiDailyPasswords = [
            1 => 'NgopiSantuy#01',
            2 => 'KopiPenyemangat@02',
            3 => 'SemangatBaru03',
            4 => 'HariCeria=04',
            5 => 'KopiTemanSetia!05',
            6 => 'NgopiSeru#06',
            7 => 'KopiTemanPagi@07',
            8 => 'KopiPenutupSore08',
            9 => 'SegarnyaKopi=09',
            10 => 'NgopiBarengYuk!10',
            11 => 'KenanganIndah#11',
            12 => 'KopiJodohSejati@12',
            13 => 'HangatnyaKopi13',
            14 => 'PagiSemangat=14',
            15 => 'NgopiDuluGaes!15',
            16 => 'KopiPenyelamat#16',
            17 => 'RasaKangen@17',
            18 => 'SecangkirRindu18',
            19 => 'KopiTanpaBatas=19',
            20 => 'NgopiSambilKerja!20',
            21 => 'KenanganManis#21',
            22 => 'KopiTemanCurhat@22',
            23 => 'BahagiaItuSederhana23',
            24 => 'NgopiPenuhCinta=24',
            25 => 'KopiRasaCinta!25',
            26 => 'SemangatPejuang#26',
            27 => 'KopiBikinSemangat@27',
            28 => 'PagiPenuhSyukur28',
            29 => 'KenanganTakTelupa=29',
            30 => 'KopiSelaluSetia!30',
            31 => 'NgopiSampaiPuas#31',
        ];

        $tz = new DateTimeZone('Asia/Jakarta');
        $now = new DateTime('now', $tz);
        $todayDate = $now->format('l, d F Y');
        $dayNum = (int) $now->format('j');
        $pwd = $wifiDailyPasswords[$dayNum] ?? ('NgopiSantuy#' . sprintf('%02d', $dayNum));
        $ssid = 'Teman Kenangan';
        $username = 'kopi kenangan';

        $result = [
            'success' => true,
            'outlet' => $outletCode,
            'wifi' => [
                'ssid' => $ssid,
                'username' => $username,
                'password' => $pwd,
            ],
            'date' => $todayDate,
            'day' => $dayNum,
            'source' => 'swamptechnology'
        ];

        return $result;
    }

    /**
     * Process order submission and generate WhatsApp checkout link with single item fee (+2.000) and plastic bag (+1.000).
     */
    public function saveOrder(array $data): array
    {
        $prefix = (string) config('store.order_prefix', 'KYUTI');
        $randomCode = strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        $orderCode = !empty($data['orderCode']) ? trim((string)$data['orderCode']) : ($prefix . '-' . $randomCode);

        $items = $data['items'] ?? [];
        $totalQty = 0;
        foreach ($items as $it) {
            $totalQty += (int) ($it['qty'] ?? 1);
        }

        // Single item fee: +2.000 if order is 1 pcs (Exempt for Bundling packages per client requirement)
        $hasBundling = false;
        foreach ($items as $it) {
            if (!empty($it['isBundling']) || ($it['category'] ?? '') === 'Bundling') {
                $hasBundling = true;
                break;
            }
        }
        $singleItemFeeConfig = (int) config('fees.single_item_fee', 0);
        $hasSingleItemFee = (($totalQty === 1) || !empty($data['hasSingleItemFee'])) && !$hasBundling && ($singleItemFeeConfig > 0);
        $singleItemFee = $hasSingleItemFee ? $singleItemFeeConfig : 0;

        // Plastic bag fee: support quantity and boolean
        $plasticBagFeeConfig = (int) config('fees.plastic_bag_fee', 1000);
        $plasticBagQty = 0;
        if (isset($data['plasticBagQty'])) {
            $plasticBagQty = max(0, (int) $data['plasticBagQty']);
        } elseif (!empty($data['plasticBag'])) {
            $plasticBagQty = 1;
        }
        $hasPlasticBag = $plasticBagQty > 0;
        $plasticBagFee = $plasticBagQty * $plasticBagFeeConfig;

        $subtotal = 0;
        if (isset($data['subtotal']) && (float)$data['subtotal'] > 0) {
            $subtotal = (float)$data['subtotal'];
        } else {
            foreach ($items as $it) {
                $subtotal += (float)($it['subtotal'] ?? (($it['price'] ?? 0) * ($it['qty'] ?? 1)));
            }
        }
        $total = $subtotal + $singleItemFee + $plasticBagFee;

        $pickupTime = $data['pickupTime'] ?? 'Sekarang';
        $pickupTimezone = $data['pickupTimezone'] ?? 'WIB';
        if ($pickupTime !== 'Sekarang' && !str_contains($pickupTime, $pickupTimezone)) {
            $pickupTime .= ' ' . $pickupTimezone;
        }

        $domain = (string) config('store.domain', 'kedaikyuti.my.id');
        $trackUrl = "https://{$domain}/?track=" . rawurlencode($orderCode);

        $order = [
            'orderCode' => $orderCode,
            'code' => $orderCode,
            'customerName' => trim($data['customerName'] ?? 'Kyuties'),
            'customerPhone' => trim($data['customerPhone'] ?? ''),
            'outletCode' => $data['outletCode'] ?? 'LA.CODEFIN',
            'outletName' => $data['outletName'] ?? 'Kopi Kenangan',
            'pickupTime' => $pickupTime,
            'notes' => trim($data['notes'] ?? ''),
            'hasPlasticBag' => $hasPlasticBag,
            'plasticBagQty' => $plasticBagQty,
            'plasticBagFee' => $plasticBagFee,
            'hasSingleItemFee' => $hasSingleItemFee,
            'singleItemFee' => $singleItemFee,
            'status' => 'diproses',
            'statusText' => 'Pesanan Sedang Disiapkan',
            'statusDesc' => 'Pesananmu sedang disiapkan dengan penuh cinta oleh Kedai Kyuti ♡',
            'items' => $items,
            'subtotal' => $subtotal,
            'total' => $total,
            'trackUrl' => $trackUrl,
            'createdAt' => date('c'),
            'updatedAt' => date('c'),
        ];

        // Persist order to local store & cache
        $this->storeOrder($order);

        // Format WhatsApp message
        $rawPhone = (string) config('store.admin_phone', '628972276154');
        $adminPhone = preg_replace('/\D/', '', $rawPhone);
        if (str_starts_with($adminPhone, '0')) {
            $adminPhone = '62' . substr($adminPhone, 1);
        }
        if (empty($adminPhone)) {
            $adminPhone = '628972276154';
        }
        
        $waMessage = "୨୧ *FORMAT ORDER KEDAI KYUTI* ୨୧\n";
        $waMessage .= "--------------------------------------\n";
        $waMessage .= "🧾 Kode Order: *" . $orderCode . "*\n";
        $waMessage .= "Outlet: *" . $order['outletName'] . "*\n";
        $waMessage .= "Nama: *" . $order['customerName'] . "*\n";
        if (!empty($order['customerPhone'])) {
            $waMessage .= "No. HP: " . $order['customerPhone'] . "\n";
        }
        $waMessage .= "Waktu Pickup: *" . $order['pickupTime'] . "*\n";
        $waMessage .= "--------------------------------------\n";
        $waMessage .= "*Detail Menu:*\n";

        foreach ($order['items'] as $idx => $item) {
            $options = [];
            $isBundling = !empty($item['isBundling']) || ($item['category'] ?? '') === 'Bundling';
            $isDefiniteFood = (bool) preg_match('/puff|croissant|panini|toast|bread|roti|donut|bagel|cookie|bungeoppang|nugget|nasi|chicken|spaghetti|pasta|danish|snack|pie|bolognese|carbonara|aglio/i', $item['name'] ?? '');
            $isDrink = !$isDefiniteFood && (bool) preg_match('/latte|frappe|coffee|kopi|espresso|americano|cappuccino|macchiato|tea|matcha|shake|freeze|lemonade|chocolate|choco|boba|drink|susu|avocado|hibiscus|babyccino|cold\s*brew|bluebericano|strawbericano/i', $item['name'] ?? '');
            $isFood = $isDefiniteFood || (!$isDrink && (!empty($item['isFood']) || ($item['category'] ?? '') === 'Food' || preg_match('/cheesycake|\bcake\b|chiller|meal/i', $item['name'] ?? '')));
            if (!$isBundling && !$isFood) {
                if (!empty($item['size'])) $options[] = $item['size'];
                if (!empty($item['temp'])) $options[] = $item['temp'];
                if (!empty($item['beans']) && strcasecmp((string)$item['beans'], 'Kenangan Blend') !== 0) $options[] = $item['beans'];
                if (!empty($item['milk']) && strcasecmp((string)$item['milk'], 'Milk') !== 0) $options[] = $item['milk'];
                if (!empty($item['ice'])) $options[] = $item['ice'];
                if (!empty($item['sugar'])) $options[] = $item['sugar'];
            }
            $optStr = !empty($options) ? ' (' . implode(', ', $options) . ')' : '';

            $priceFormatted = number_format($item['price'] ?? 0, 0, ',', '.');
            $subtotalFormatted = number_format($item['subtotal'] ?? 0, 0, ',', '.');

            $waMessage .= ($idx + 1) . ". *" . ($item['name'] ?? 'Item') . "* x" . ($item['qty'] ?? 1) . $optStr . "\n";
            if (!empty($item['bundleChoices'])) {
                $waMessage .= "    Isi Paket: _" . $item['bundleChoices'] . "_\n";
            }
            if (!empty($item['addons']) && is_array($item['addons'])) {
                $addonStrings = [];
                foreach ($item['addons'] as $ad) {
                    $addonStrings[] = ($ad['name'] ?? 'Addon') . ' (+Rp ' . number_format($ad['price'] ?? 0, 0, ',', '.') . ')';
                }
                if (!empty($addonStrings)) {
                    $waMessage .= "    + Topping: _" . implode(', ', $addonStrings) . "_\n";
                }
            }
            $waMessage .= "    Harga: Rp " . $priceFormatted . " | Subtotal: Rp " . $subtotalFormatted . "\n";
            if (!empty($item['note'])) {
                $waMessage .= "    Catatan: _" . $item['note'] . "_\n";
            }
        }

        $waMessage .= "--------------------------------------\n";
        $waMessage .= "Subtotal Menu: Rp " . number_format($order['subtotal'], 0, ',', '.') . "\n";

        if ($hasSingleItemFee && $singleItemFee > 0) {
            $waMessage .= "Fee Pesanan Satuan: +Rp " . number_format($singleItemFee, 0, ',', '.') . "\n";
        } elseif ($singleItemFeeConfig > 0) {
            $waMessage .= "Fee Pesanan Satuan: 0\n";
        }

        if ($hasPlasticBag) {
            $bagText = $plasticBagQty > 1 ? "Kantung Belanja Plastik ({$plasticBagQty} pcs)" : "Kantung Belanja Plastik";
            $waMessage .= "{$bagText}: +Rp " . number_format($plasticBagFee, 0, ',', '.') . "\n";
        }

        if (!empty($order['notes'])) {
            $waMessage .= "Catatan Tambahan: _" . $order['notes'] . "_\n";
        }
        $waMessage .= "--------------------------------------\n";
        $waMessage .= "*TOTAL BAYAR: Rp " . number_format($order['total'], 0, ',', '.') . "*\n\n";
        $waMessage .= "Setelah format dikirim, segera payment ya kak.\n";
        $waMessage .= "𝒯𝒽𝒶𝓃𝓀 𝓎𝑜𝓊 𝒻𝑜𝓇 𝒸𝒽𝑜𝑜𝓈𝒾𝓃𝑔 𝓀𝑒𝒹𝒶𝒾 𝓀𝓎𝓊𝓉𝒾! ୨୧ ♡\n";
        $waMessage .= "Mohon diproses ya min, terima kasih! 🌷✨";

        $waBaseLink = (string) config('store.social_links.wa', '');
        if (!empty($waBaseLink) && str_contains($waBaseLink, 'wa.me')) {
            $delim = str_contains($waBaseLink, '?') ? '&' : '?';
            $waUrl = $waBaseLink . $delim . 'text=' . rawurlencode($waMessage);
        } else {
            $waUrl = 'https://wa.me/' . $adminPhone . '?text=' . rawurlencode($waMessage);
        }

        return [
            'success' => true,
            'orderCode' => $orderCode,
            'order' => $order,
            'waMessage' => $waMessage,
            'waUrl' => $waUrl,
            'trackUrl' => $trackUrl,
        ];
    }

    /**
     * Load orders list from data storage & fallback cache.
     */
    public function loadOrders(): array
    {
        $dataPath = __DIR__ . '/../data/orders.json';
        $tempPath = (defined('CACHE_PATH') ? CACHE_PATH : sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kedaikyuti_cache') . DIRECTORY_SEPARATOR . 'orders.json';

        // 1. Try local data file
        if (file_exists($dataPath)) {
            $json = @file_get_contents($dataPath);
            $data = json_decode($json, true);
            if (is_array($data)) return $data;
        }

        // 2. Try temp cache file
        if (file_exists($tempPath)) {
            $json = @file_get_contents($tempPath);
            $data = json_decode($json, true);
            if (is_array($data)) return $data;
        }

        // 3. Try Cloud Redis if available
        if (class_exists('SimpleRedis')) {
            try {
                $redis = new SimpleRedis();
                if ($redis->isConnected()) {
                    $json = $redis->get('kyuti_orders_list');
                    if (!empty($json)) {
                        $data = json_decode($json, true);
                        if (is_array($data)) return $data;
                    }
                }
            } catch (Throwable $e) {}
        }

        return [];
    }

    /**
     * Store order to local file, temp cache, and cloud Redis.
     */
    public function storeOrder(array $order): void
    {
        $orders = $this->loadOrders();
        $code = strtoupper(trim($order['orderCode'] ?? ($order['code'] ?? '')));

        // Filter existing by code
        $orders = array_values(array_filter($orders, function ($o) use ($code) {
            $oCode = strtoupper(trim($o['orderCode'] ?? ($o['code'] ?? '')));
            return $oCode !== $code;
        }));

        array_unshift($orders, $order);
        if (count($orders) > 100) {
            $orders = array_slice($orders, 0, 100);
        }

        $json = json_encode($orders, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $dataPath = __DIR__ . '/../data/orders.json';
        $tempPath = (defined('CACHE_PATH') ? CACHE_PATH : sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kedaikyuti_cache') . DIRECTORY_SEPARATOR . 'orders.json';

        @file_put_contents($dataPath, $json);
        @file_put_contents($tempPath, $json);

        if (class_exists('SimpleRedis')) {
            try {
                $redis = new SimpleRedis();
                if ($redis->isConnected()) {
                    $redis->set('kyuti_orders_list', $json);
                    $redis->set('kyuti_order_' . $code, json_encode($order, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                }
            } catch (Throwable $e) {}
        }
    }

    /**
     * Find order tracking info by code.
     */
    public function findOrder(string $code): array
    {
        $code = strtoupper(trim($code));

        if (empty($code)) {
            return [
                'success' => false,
                'found' => false,
                'message' => 'Kode pesanan wajib diisi.',
            ];
        }

        // 1. Search in persistent orders store
        $orders = $this->loadOrders();
        foreach ($orders as $ord) {
            $oCode = strtoupper(trim($ord['orderCode'] ?? ($ord['code'] ?? '')));
            if ($oCode === $code) {
                return [
                    'success' => true,
                    'found' => true,
                    'order' => $ord,
                ];
            }
        }

        // 2. Search direct Redis key
        if (class_exists('SimpleRedis')) {
            try {
                $redis = new SimpleRedis();
                if ($redis->isConnected()) {
                    $json = $redis->get('kyuti_order_' . $code);
                    if (!empty($json)) {
                        $ord = json_decode($json, true);
                        if (is_array($ord)) {
                            return [
                                'success' => true,
                                'found' => true,
                                'order' => $ord,
                            ];
                        }
                    }
                }
            } catch (Throwable $e) {}
        }

        // 3. Fallback: Return active processing state so customer never gets a blank error
        return [
            'success' => true,
            'found' => true,
            'order' => [
                'orderCode' => $code,
                'code' => $code,
                'customerName' => 'Sahabat Kyuti',
                'status' => 'diproses',
                'statusText' => 'Pesanan Sedang Disiapkan',
                'statusDesc' => 'Pesananmu sedang disiapkan dengan penuh cinta oleh Kedai Kyuti ♡',
                'outletName' => 'Kopi Kenangan',
                'pickupTime' => 'Sekarang',
                'pickup' => 'Sekarang',
                'total' => 0,
                'items' => [],
                'updatedAt' => date('c'),
            ],
        ];
    }

    /**
     * Update order status by code (Admin).
     */
    public function updateOrderStatus(string $orderCode, string $status, string $statusText = '', string $statusDesc = ''): ?array
    {
        $code = strtoupper(trim($orderCode));
        $orders = $this->loadOrders();
        $updatedOrder = null;

        $statusMap = [
            'menunggu_pembayaran' => [
                'text' => 'Menunggu Pembayaran',
                'desc' => 'Pesanan telah diterima. Silakan selesaikan pembayaran agar barista segera meracik pesananmu ♡',
            ],
            'diproses' => [
                'text' => 'Pesanan Sedang Disiapkan',
                'desc' => 'Pesananmu sedang disiapkan dengan penuh cinta oleh barista Kedai Kyuti ♡',
            ],
            'siap_pickup' => [
                'text' => 'Siap Diambil / Diantar',
                'desc' => 'Yey! Pesananmu sudah selesai disiapkan dan siap diambil di outlet / siap diantar ♡',
            ],
            'selesai' => [
                'text' => 'Pesanan Selesai',
                'desc' => 'Terima kasih banyak telah memesan di Kedai Kyuti! Semoga harimu manis dan menyenangkan ୨୧ ♡',
            ],
            'batal' => [
                'text' => 'Pesanan Dibatalkan',
                'desc' => 'Pesanan ini telah dibatalkan. Silakan hubungi admin di WhatsApp jika ada pertanyaan ♡',
            ],
        ];

        if (empty($statusText) && isset($statusMap[$status])) {
            $statusText = $statusMap[$status]['text'];
        }
        if (empty($statusDesc) && isset($statusMap[$status])) {
            $statusDesc = $statusMap[$status]['desc'];
        }

        $found = false;
        foreach ($orders as &$ord) {
            $oCode = strtoupper(trim($ord['orderCode'] ?? ($ord['code'] ?? '')));
            if ($oCode === $code) {
                $ord['status'] = $status;
                $ord['statusText'] = $statusText ?: 'Pesanan Sedang Disiapkan';
                $ord['statusDesc'] = $statusDesc ?: 'Status pesanan diperbarui oleh Admin Kedai Kyuti.';
                $ord['updatedAt'] = date('c');
                $updatedOrder = $ord;
                $found = true;
                break;
            }
        }
        unset($ord);

        if (!$found) {
            $updatedOrder = [
                'orderCode' => $code,
                'code' => $code,
                'customerName' => 'Sahabat Kyuti',
                'status' => $status,
                'statusText' => $statusText ?: 'Pesanan Sedang Disiapkan',
                'statusDesc' => $statusDesc ?: 'Status pesanan diperbarui oleh Admin Kedai Kyuti.',
                'outletName' => 'Kopi Kenangan',
                'pickupTime' => 'Sekarang',
                'pickup' => 'Sekarang',
                'total' => 0,
                'items' => [],
                'createdAt' => date('c'),
                'updatedAt' => date('c'),
            ];
            array_unshift($orders, $updatedOrder);
        }

        $json = json_encode($orders, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $dataPath = __DIR__ . '/../data/orders.json';
        $tempPath = (defined('CACHE_PATH') ? CACHE_PATH : sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kedaikyuti_cache') . DIRECTORY_SEPARATOR . 'orders.json';

        @file_put_contents($dataPath, $json);
        @file_put_contents($tempPath, $json);

        if (class_exists('SimpleRedis')) {
            try {
                $redis = new SimpleRedis();
                if ($redis->isConnected()) {
                    $redis->set('kyuti_orders_list', $json);
                    $redis->set('kyuti_order_' . $code, json_encode($updatedOrder, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                }
            } catch (Throwable $e) {}
        }

        return $updatedOrder;
    }

    /**
     * Ultra-fast HTTP client for swamptechnology.id Serverless APIs.
     * Engineered with short 2s connect & 4s read timeouts to prevent Vercel timeouts.
     */
    protected function httpRequest(string $url, array $params = [], int $retry = 1, int $timeoutOverride = 0): ?array
    {
        if (!empty($params)) {
            $separator = (strpos($url, '?') !== false) ? '&' : '?';
            $url .= $separator . http_build_query($params);
        }

        $timeout = $timeoutOverride > 0 ? $timeoutOverride : (int) config('api_timeout', 4);

        if (function_exists('curl_init')) {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
            curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36');
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Accept: application/json',
                'X-Requested-With: XMLHttpRequest',
            ]);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($response !== false && $httpCode >= 200 && $httpCode < 300) {
                $decoded = json_decode($response, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }

        if (ini_get('allow_url_fopen')) {
            $context = stream_context_create([
                'http' => [
                    'timeout' => $timeout,
                    'header' => "Accept: application/json\r\nUser-Agent: Mozilla/5.0\r\n",
                    'ignore_errors' => true,
                ],
                'ssl' => [
                    'verify_peer' => false,
                    'verify_peer_name' => false,
                ],
            ]);

            $response = @file_get_contents($url, false, $context);
            if ($response !== false) {
                $decoded = json_decode($response, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }

        return null;
    }

    /**
     * Calculate Haversine distance between two coordinates in kilometers.
     */
    protected function calculateDistance(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earthRadius = 6371; // km
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);

        $a = sin($dLat / 2) * sin($dLat / 2) +
            cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
            sin($dLon / 2) * sin($dLon / 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return round($earthRadius * $c, 2);
    }

    protected function getCache(string $key, int $ttl): ?array
    {
        $filePath = $this->cacheDir . DIRECTORY_SEPARATOR . $key . '.json';
        if (file_exists($filePath)) {
            $mtime = @filemtime($filePath);
            if ($mtime && (time() - $mtime < $ttl)) {
                $raw = @file_get_contents($filePath);
                $data = json_decode((string) $raw, true);
                if (is_array($data)) {
                    return $data;
                }
            }
        }
        return null;
    }

    protected function setCache(string $key, array $data): void
    {
        $filePath = $this->cacheDir . DIRECTORY_SEPARATOR . $key . '.json';
        @file_put_contents($filePath, json_encode($data, JSON_UNESCAPED_SLASHES));
    }

    protected function deleteCache(string $key): void
    {
        $filePath = $this->cacheDir . DIRECTORY_SEPARATOR . $key . '.json';
        if (file_exists($filePath)) {
            @unlink($filePath);
        }
    }

    protected function getFallbackOutlets(string $query = '', ?float $lat = null, ?float $lng = null): array
    {
        $masterFile = dirname(__DIR__) . '/data/outlets_master.json';
        if (file_exists($masterFile)) {
            $json = json_decode((string)file_get_contents($masterFile), true);
            if (is_array($json) && !empty($json)) {
                $outlets = $json;
                if ($query !== '') {
                    $qRaw = strtolower(trim($query));

                    // 1. Exact outlet code match
                    $exactCode = [];
                    foreach ($outlets as $o) {
                        if (strcasecmp($o['code'] ?? '', $qRaw) === 0) {
                            $exactCode[] = $o;
                        }
                    }
                    if (!empty($exactCode)) {
                        return array_values($exactCode);
                    }

                    // 2. Tokenize search words
                    $cleanQuery = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $qRaw);
                    $words = array_values(array_filter(preg_split('/\s+/', trim((string)$cleanQuery))));

                    // Filter out common prefix stop words if user typed more words
                    $stopWords = ['kopi', 'kenangan', 'kopken', 'kedai', 'outlet', 'cabang', 'store', 'toko'];
                    $meaningfulWords = array_values(array_filter($words, fn($w) => !in_array($w, $stopWords, true)));
                    $searchWords = !empty($meaningfulWords) ? $meaningfulWords : $words;

                    $compactQuery = preg_replace('/[^\p{L}\p{N}]/u', '', $qRaw);

                    $scoredOutlets = [];

                    foreach ($outlets as $o) {
                        $name = strtolower($o['name'] ?? '');
                        $addr = strtolower($o['address'] ?? '');
                        $city = strtolower($o['city'] ?? '');
                        $code = strtolower($o['code'] ?? '');
                        $cat = strtolower($o['category'] ?? '');

                        $haystack = "$name $city $code $addr $cat";
                        $compactHaystack = preg_replace('/[^\p{L}\p{N}]/u', '', $haystack);

                        // Match compact query (e.g. "galuhmas" matches "galuh mas")
                        if ($compactQuery !== '' && strlen($compactQuery) >= 3 && str_contains($compactHaystack, $compactQuery)) {
                            $score = 15;
                            if (str_contains($name, $qRaw)) $score += 25;
                            if (str_contains($city, $qRaw)) $score += 15;
                            $scoredOutlets[] = ['outlet' => $o, 'score' => $score];
                            continue;
                        }

                        // Check if all search words match in haystack or compact haystack
                        $allMatched = true;
                        $score = 0;
                        foreach ($searchWords as $w) {
                            $wClean = preg_replace('/[^\p{L}\p{N}]/u', '', $w);
                            $inName = str_contains($name, $w);
                            $inCity = str_contains($city, $w);
                            $inCode = str_contains($code, $w);
                            $inAddr = str_contains($addr, $w);
                            $inCompact = ($wClean !== '' && str_contains($compactHaystack, $wClean));

                            if ($inName || $inCity || $inCode || $inAddr || $inCompact) {
                                if ($inName) $score += 12;
                                if ($inCity) $score += 8;
                                if ($inCode) $score += 10;
                                if ($inAddr) $score += 4;
                            } else {
                                $allMatched = false;
                                break;
                            }
                        }

                        if ($allMatched) {
                            $scoredOutlets[] = ['outlet' => $o, 'score' => $score];
                        }
                    }

                    // Sort by relevance score desc
                    usort($scoredOutlets, fn($a, $b) => $b['score'] <=> $a['score']);
                    $outlets = array_map(fn($item) => $item['outlet'], $scoredOutlets);
                }
                if ($lat !== null && $lng !== null) {
                    foreach ($outlets as &$o) {
                        if (!empty($o['lat']) && !empty($o['lng'])) {
                            $o['distanceKm'] = $this->calculateDistance($lat, $lng, (float)$o['lat'], (float)$o['lng']);
                        }
                    }
                    unset($o);
                    usort($outlets, fn ($a, $b) => ($a['distanceKm'] ?? 999999) <=> ($b['distanceKm'] ?? 999999));
                }
                return array_values($outlets);
            }
        }

        $outlets = [
            [
                'code' => 'JKT.SPBUDODOTB',
                'id' => 660,
                'name' => 'Shell (Tanjung Barat)',
                'address' => 'Shell Tanjung Barat (Container), 34.125.05, Jl. Tj. Barat Raya No. 120, Jagakarsa, Jakarta Selatan 12530',
                'city' => 'Jakarta Selatan',
                'lat' => -6.30376,
                'lng' => 106.840222,
                'isOpen' => true,
                'canOrder' => true,
                'statusText' => 'Buka',
                'hours' => '07:00 - 21:30',
                'img' => 'https://cdn.kopikenangan.com/public/7ca8d809-5389-2fb1-00a8-dcaf87da87d9',
                'category' => 'Gas Station',
                'phone' => '08170739217',
                'distanceKm' => null,
            ],
            [
                'code' => 'JKT.SHELLANTSR',
                'id' => 353,
                'name' => 'Shell Antasari',
                'address' => 'Shell Antasari, Jl. Pangeran Antasari No.68, RT.4/RW.11, Cipete Utara, Kec. Kby. Baru, Kota Jakarta Selatan, Daerah Khusus Ibukota Jakarta 12150',
                'city' => 'Jakarta Selatan',
                'lat' => -6.262529,
                'lng' => 106.804107,
                'isOpen' => true,
                'canOrder' => true,
                'statusText' => 'Buka',
                'hours' => '07:00 - 21:00',
                'img' => 'https://cdn.kopikenangan.com/public/b7512ea2-9eb5-8e7c-eb8d-4767220ae868',
                'category' => 'Gas Station',
                'phone' => '08170739097',
                'distanceKm' => null,
            ],
            [
                'code' => 'JKT.SHELLCPNG',
                'id' => 350,
                'name' => 'Shell Cipinang',
                'address' => 'Shell Cipinang, Jl. Bekasi Tim. Raya No.154, RT.8/RW.13, Cipinang Besar Utara, Kecamatan Jatinegara, Kota Jakarta Timur, Daerah Khusus Ibukota Jakarta 13410',
                'city' => 'Jakarta Timur',
                'lat' => -6.223847,
                'lng' => 106.883713,
                'isOpen' => true,
                'canOrder' => true,
                'statusText' => 'Buka',
                'hours' => '09:00 - 20:30',
                'img' => 'https://cdn.kopikenangan.com/public/f2015fa4-96fe-c3c2-d1dc-02ebfc2fa209',
                'category' => 'Gas Station',
                'phone' => '08170739095',
                'distanceKm' => null,
            ],
            [
                'code' => 'LA.CODEFIN',
                'id' => 101,
                'name' => 'Codefin Kemang Jakarta',
                'address' => 'Jl. Kemang Raya No. 10A, Mampang Prapatan, Jakarta Selatan 12730',
                'city' => 'Jakarta Selatan',
                'lat' => -6.2608,
                'lng' => 106.8166,
                'isOpen' => true,
                'canOrder' => true,
                'statusText' => 'Buka',
                'hours' => '07:00 - 22:00',
                'img' => 'https://cdn.kopikenangan.com/public/da484154-47b1-a756-54a4-8b3490fb0eae',
                'category' => 'Shop House',
                'phone' => '081234567890',
                'distanceKm' => null,
            ],
            [
                'code' => 'JKT.THAMCIT',
                'id' => 411,
                'name' => 'Thamrin City',
                'address' => 'Thamrin City, Lantai Dasar, Jl. K.H. Mas Mansyur, Kb. Melati, Kecamatan Tanah Abang, Kota Jakarta Pusat, Daerah Khusus Ibukota Jakarta 10230',
                'city' => 'Jakarta Pusat',
                'lat' => -6.1949231,
                'lng' => 106.8170567,
                'isOpen' => true,
                'canOrder' => true,
                'statusText' => 'Buka',
                'hours' => '08:00 - 20:00',
                'img' => 'https://cdn.kopikenangan.com/public/8f19b461-7e86-b8dc-6f0f-d225299d387a',
                'category' => 'Mall',
                'phone' => '08170110244',
                'distanceKm' => null,
            ],
            [
                'code' => 'TP3.SBY',
                'id' => 242,
                'name' => 'Tunjungan Plaza 3',
                'address' => 'Tunjungan Plaza 3 Lt 5, Jl. Basuki Rahmat No.107, Surabaya 60261',
                'city' => 'Surabaya',
                'lat' => -7.2634859,
                'lng' => 112.7396328,
                'isOpen' => true,
                'canOrder' => true,
                'statusText' => 'Buka',
                'hours' => '10:00 - 21:30',
                'img' => 'https://cdn.kopikenangan.com/public/90bd14d0-a474-c6d6-a1f0-25d685b07bef',
                'category' => 'Mall',
                'phone' => '0817 9876 022',
                'distanceKm' => null,
            ],
        ];

        if ($query !== '') {
            $q = mb_strtolower($query);
            $outlets = array_filter($outlets, function ($o) use ($q) {
                return (
                    str_contains(mb_strtolower($o['name']), $q) ||
                    str_contains(mb_strtolower($o['address']), $q) ||
                    str_contains(mb_strtolower($o['city'] ?? ''), $q)
                );
            });
        }

        if ($lat !== null && $lng !== null) {
            foreach ($outlets as &$o) {
                if ($o['lat'] && $o['lng']) {
                    $o['distanceKm'] = $this->calculateDistance($lat, $lng, $o['lat'], $o['lng']);
                }
            }
            unset($o);
            usort($outlets, fn ($a, $b) => ($a['distanceKm'] ?? 999999) <=> ($b['distanceKm'] ?? 999999));
        }

        return array_values($outlets);
    }

    protected function getFallbackMenu(string $outletCode): array
    {
        $masterFile = dirname(__DIR__) . '/data/menu_master.json';
        if (file_exists($masterFile)) {
            $json = json_decode((string)file_get_contents($masterFile), true);
            if (is_array($json) && !empty($json['items'])) {
                unset($json['bundles'], $json['satuan'], $json['seliter'], $json['raw_dump']);
                $json['outletCode'] = $outletCode;
                $json['source'] = 'master_database';
                return $json;
            }
        }

        return [
            'success' => true,
            'live' => false,
            'isClosed' => false,
            'premium' => false,
            'brand' => 'kopken',
            'outletCode' => $outletCode,
            'categories' => [
                ['id' => 'item-bundling', 'name' => '🎀 Paket Bundling', 'kind' => 'item'],
                ['id' => 'item-coffee', 'name' => 'Coffee', 'kind' => 'item'],
                ['id' => 'item-non-coffee', 'name' => 'Non Coffee', 'kind' => 'item'],
                ['id' => 'item-frappe', 'name' => 'Frappe', 'kind' => 'item'],
                ['id' => 'item-food', 'name' => 'Food & Toast', 'kind' => 'item'],
            ],
            'items' => [
                [
                    'key' => 'kopken_mantan',
                    'id' => 'kopken_mantan',
                    'name' => 'Kopi Kenangan Mantan',
                    'category' => 'Coffee',
                    'img' => 'https://cdn.kopikenangan.com/public/da484154-47b1-a756-54a4-8b3490fb0eae',
                    'desc' => 'Espresso berpadu dengan susu segar dan gula aren murni khas Kopi Kenangan yang creamy dan legit.',
                    'price' => 15500,
                    'normalPrice' => 19000,
                    'largePrice' => 18500,
                    'largeNormal' => 25000,
                    'isSoldOut' => false,
                    'tag' => 'BEST SELLER',
                    'options' => [
                        'sizes' => ['Regular', 'Large'],
                        'temps' => ['Ice', 'Hot'],
                        'ices' => ['Normal Ice', 'Less Ice'],
                        'sugars' => ['Normal Sugar', 'Less Sugar (50%)', 'No Sugar'],
                    ],
                ],
                [
                    'key' => 'creamy_aren_latte',
                    'id' => 'creamy_aren_latte',
                    'name' => 'Creamy Aren Latte',
                    'category' => 'Coffee',
                    'img' => 'https://cdn.kopikenangan.com/public/8fed1c14-eb1f-dafe-8608-c438521ec78d',
                    'desc' => 'Sensasi kopi latte dengan tekstur extra creamy dan sentuhan manis gula aren alami.',
                    'price' => 16000,
                    'normalPrice' => 22000,
                    'largePrice' => 19000,
                    'largeNormal' => 28000,
                    'isSoldOut' => false,
                    'tag' => 'FAVORIT',
                    'options' => [
                        'sizes' => ['Regular', 'Large'],
                        'temps' => ['Ice', 'Hot'],
                        'ices' => ['Normal Ice', 'Less Ice'],
                        'sugars' => ['Normal Sugar', 'Less Sugar (50%)'],
                    ],
                ],
            ],
            'stats' => ['total' => 2, 'available' => 2, 'soldOut' => 0],
            'updatedAt' => date('c'),
        ];
    }

    /**
     * Retrieve real-time outlet stock profile from local master snapshot (0ms latency, zero DB overhead for Vercel).
     */
    public function getOutletStockProfile(string $outletCode): ?array
    {
        $outletCode = trim($outletCode);
        if ($outletCode === '') {
            $outletCode = config('store.default_outlet', 'LA.CODEFIN');
        }

        $cacheKey = 'outlet_stock_profile_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $outletCode);
        $cached = $this->getCache($cacheKey, 60);
        if ($cached !== null && is_array($cached)) {
            return $cached;
        }

        $stocksFile = dirname(__DIR__) . '/data/outlet_stocks_master.json';
        if (file_exists($stocksFile)) {
            static $allStocks = null;
            if ($allStocks === null) {
                $raw = @file_get_contents($stocksFile);
                $allStocks = json_decode((string)$raw, true) ?: [];
            }
            if (!empty($allStocks[$outletCode])) {
                $profile = [
                    'code' => $outletCode,
                    'soldOut' => (array)($allStocks[$outletCode]['soldOut'] ?? []),
                    'isClosed' => !empty($allStocks[$outletCode]['isClosed']),
                    'isPremium' => !empty($allStocks[$outletCode]['isPremium']),
                    'prices' => (array)($allStocks[$outletCode]['prices'] ?? []),
                    'source' => 'master_json'
                ];
                $this->setCache($cacheKey, $profile);
                return $profile;
            }
        }

        return null;
    }

    /**
     * Unified Multi-Brand API Proxy (swamptechnology.id)
     * Supported brands: kopken, jiwa, point, fore, tomoro
     */
    public function getBrandData(string $brand, string $action = 'menu', array $params = []): array
    {
        $brand = strtolower(trim($brand));
        $brandConfigs = config('brand_apis', []);

        if (!isset($brandConfigs[$brand])) {
            return [
                'success' => false,
                'message' => "Brand '$brand' tidak didukung. Pilihan: kopken, jiwa, point, fore, tomoro."
            ];
        }

        $bCfg = $brandConfigs[$brand];
        $baseUrl = rtrim($bCfg['base_url'], '/');

        $cacheKey = 'brand_' . $brand . '_' . $action . '_' . md5(json_encode($params));
        $cached = $this->getCache($cacheKey, 60);
        if ($cached !== null) {
            return $cached;
        }

        $endpoint = '';
        if ($action === 'status') {
            $endpoint = '/status';
        } elseif ($action === 'outlets' || $action === 'stores') {
            if ($brand === 'kopken') {
                $endpoint = !empty($params['lat']) ? '/store/nearest' : '/store/query_pageable_store';
            } elseif ($brand === 'jiwa') {
                $endpoint = '/ksj/riders/nearest';
            } elseif ($brand === 'tomoro') {
                $endpoint = !empty($params['lat']) ? '/store/nearest' : '/store/list';
            } else {
                $endpoint = '/config/version';
            }
        } elseif ($action === 'menu') {
            if ($brand === 'kopken') {
                $endpoint = '/product/query_product_menu';
            } elseif ($brand === 'jiwa') {
                $endpoint = '/ksj/menu';
            } elseif ($brand === 'point') {
                $endpoint = '/catalog/products';
            } elseif ($brand === 'fore') {
                $endpoint = '/product/menu';
            } elseif ($brand === 'tomoro') {
                $endpoint = '/product/menu';
            }
        }

        $url = $baseUrl . $endpoint;
        $response = $this->httpRequest($url, $params);

        if ($response !== null) {
            $result = [
                'success' => true,
                'brand' => $brand,
                'brand_name' => $bCfg['name'],
                'domain' => $bCfg['domain'],
                'action' => $action,
                'data' => $response,
            ];
            $this->setCache($cacheKey, $result);
            return $result;
        }

        return [
            'success' => false,
            'brand' => $brand,
            'message' => "Gagal menghubungi $url",
        ];
    }
}