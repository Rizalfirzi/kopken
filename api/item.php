<?php
/**
 * API Endpoint: Live Item Detail & Addons (Topping & Syrup) per Outlet
 * Example: /api/item.php?outlet=BDG.ELCENTER&code=7245645&key=tarocloudlatte
 * Or: /api/kopken/item?outlet=BDG.ELCENTER&code=7245645&key=tarocloudlatte
 */

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
// Short edge CDN cache so live outlet price changes propagate within 30s
if (!headers_sent()) {
    $forceRefresh = isset($_GET['refresh']) && in_array(strtolower((string)$_GET['refresh']), ['1', 'true', 'yes'], true);
    if ($forceRefresh) {
        header('Cache-Control: private, no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');
    } else {
        header('Cache-Control: public, max-age=15, s-maxage=30, stale-while-revalidate=60');
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    exit(0);
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/KopiKenanganApi.php';

try {
    $outlet = trim($_GET['outlet'] ?? $_GET['outletCode'] ?? config('store.default_outlet', 'LA.CODEFIN'));
    $code = trim($_GET['code'] ?? '');
    $key = trim($_GET['key'] ?? '');
    $productId = trim((string)($_GET['id'] ?? $_GET['product_id'] ?? ''));
    $forceRefresh = isset($_GET['refresh']) && in_array(strtolower((string)$_GET['refresh']), ['1', 'true', 'yes'], true);

    $api = new KopiKenanganApi();
    $result = $api->getItemDetails($outlet, $code, $key, $productId, $forceRefresh);

    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Gagal memuat detail item dan addon.',
        'error' => $e->getMessage(),
    ]);
}
