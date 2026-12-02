<?php
/**
 * API Endpoint: Live Cart Stock & Availability Validation Before Checkout
 * Method: POST { outletCode, items }
 */

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
if (!headers_sent()) {
    header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    exit(0);
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/KopiKenanganApi.php';

try {
    $rawInput = file_get_contents('php://input');
    $data = json_decode((string)$rawInput, true);

    if (!is_array($data)) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'valid' => false,
            'message' => 'Format validasi stok tidak valid.',
        ]);
        exit;
    }

    $outletCode = trim((string)($data['outletCode'] ?? $data['outlet'] ?? config('store.default_outlet', 'LA.CODEFIN')));
    $items = is_array($data['items'] ?? null) ? $data['items'] : [];

    if (empty($items)) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'valid' => false,
            'message' => 'Keranjang pesanan masih kosong.',
        ]);
        exit;
    }

    $api = new KopiKenanganApi();
    $result = $api->validateCartStock($outletCode, $items);

    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'valid' => false,
        'message' => 'Gagal memeriksa ketersediaan stok terkini. Silakan coba lagi.',
        'error' => $e->getMessage(),
    ]);
}
