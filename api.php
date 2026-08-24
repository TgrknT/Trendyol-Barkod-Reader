<?php
/**
 * Trendyol Barkod Okuma Sistemi - API Endpoint
 * Barkod aramalarını işler ve Trendyol API ile haberleşir (ya da mock veri döndürür).
 */

require_once __DIR__ . '/config.php';

if (!defined('BYPASS_API_EXECUTION')) {
    // JSON yanıtı başlığı
    header('Content-Type: application/json; charset=utf-8');

    // CSRF token kontrolü (CSRF koruması)
    $requestToken = '';
    if (isset($_SERVER['HTTP_X_CSRF_TOKEN'])) {
        $requestToken = $_SERVER['HTTP_X_CSRF_TOKEN'];
    } elseif (isset($_REQUEST['csrf_token'])) {
        $requestToken = $_REQUEST['csrf_token'];
    }

    if (!validateCsrfToken($requestToken)) {
        http_response_code(403);
        echo json_encode([
            'status' => 'error',
            'code' => 'CSRF_ERROR',
            'message' => 'Geçersiz veya süresi dolmuş CSRF token! Lütfen tekrar deneyin.',
            'csrf_token' => generateCsrfToken()
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $action = sanitizeInput($_GET['action'] ?? '');
    if ($action === 'status') {
        // API bağlantı durumu kontrolü
        $env = env('TRENDYOL_ENVIRONMENT', 'mock');
        echo json_encode([
            'status' => 'success',
            'environment' => $env,
            'message' => $env === 'mock' ? 'Simülasyon Modu Aktif' : 'Trendyol Canlı API Modu Aktif',
            'csrf_token' => generateCsrfToken()
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'search') {
        $barcode = sanitizeInput($_GET['barcode'] ?? '');
        if (empty($barcode)) {
            http_response_code(400);
            echo json_encode([
                'status' => 'error',
                'message' => 'Lütfen geçerli bir barkod girin veya okutun.',
                'csrf_token' => generateCsrfToken()
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        try {
            $order = lookupOrder($barcode);
            if ($order) {
                echo json_encode([
                    'status' => 'success',
                    'data' => $order,
                    'csrf_token' => generateCsrfToken()
                ], JSON_UNESCAPED_UNICODE);
            } else {
                echo json_encode([
                    'status' => 'not_found',
                    'message' => 'Bu barkoda ait sipariş bulunamadı.',
                    'debug' => $GLOBALS['api_debug_log'] ?? [],
                    'csrf_token' => generateCsrfToken()
                ], JSON_UNESCAPED_UNICODE);
            }
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode([
                'status' => 'error',
                'message' => 'Trendyol API Hatası: ' . $e->getMessage(),
                'debug' => $GLOBALS['api_debug_log'] ?? [],
                'csrf_token' => generateCsrfToken()
            ], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    // Tanımlanmamış işlem
    http_response_code(400);
    echo json_encode([
        'status' => 'error',
        'message' => 'Geçersiz işlem.',
        'csrf_token' => generateCsrfToken()
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Siparişi sorgulayan ana fonksiyon
 */
function lookupOrder($barcode) {
    $env = env('TRENDYOL_ENVIRONMENT', 'mock');
    if ($env === 'mock') {
        return lookupMockOrder($barcode);
    }

    // Gerçek API sorgulama
    $supplierId = env('TRENDYOL_SUPPLIER_ID');
    $apiKey = env('TRENDYOL_API_KEY');
    $apiSecret = env('TRENDYOL_API_SECRET');
    $cacheDuration = (int)env('CACHE_DURATION', 45);

    if (empty($supplierId) || empty($apiKey) || empty($apiSecret)) {
        throw new Exception("Trendyol API kimlik bilgileri eksik (.env dosyasını kontrol edin).");
    }

    $barcode = trim($barcode);

    // 1. Önce tekil paket önbelleğine bak
    $cachedPackage = getCachedPackage($barcode, $cacheDuration);
    if ($cachedPackage !== null) {
        return $cachedPackage;
    }

    // 2. Doğrudan API sorgulamaları (Doğrudan nokta atışı sorgular)
    // a) Paket ID ile sorgula (shipmentPackageIds)
    if (ctype_digit($barcode) && strlen($barcode) >= 6 && strlen($barcode) <= 12) {
        try {
            $package = fetchPackageFromApiById($supplierId, $apiKey, $apiSecret, $barcode, $env);
            if ($package) {
                savePackageToCache($barcode, $package);
                return $package;
            }
        } catch (Exception $e) {
            // İlerle, diğer yöntemleri dene
        }
    }

    // b) Kargo Takip Numarası ile sorgula (cargoTrackingNumber)
    try {
        $package = fetchPackageFromApiByCargoTrackingNumber($supplierId, $apiKey, $apiSecret, $barcode, $env);
        if ($package) {
            savePackageToCache($barcode, $package);
            return $package;
        }
    } catch (Exception $e) {
        // İlerle, diğer yöntemleri dene
    }

    // c) Sipariş Numarası ile sorgula (orderNumber)
    if (ctype_digit($barcode)) {
        try {
            $package = fetchPackageFromApiByOrderNumber($supplierId, $apiKey, $apiSecret, $barcode, $env);
            if ($package) {
                savePackageToCache($barcode, $package);
                return $package;
            }
        } catch (Exception $e) {
            // İlerle
        }

        // Eğer yukarıdaki 6-12 karakter uzunluk kontrolünü geçmediyse Paket ID olarak tekrar dene
        try {
            $package = fetchPackageFromApiById($supplierId, $apiKey, $apiSecret, $barcode, $env);
            if ($package) {
                savePackageToCache($barcode, $package);
                return $package;
            }
        } catch (Exception $e) {
            // İlerle
        }
    }

    // 3. Bulunamadıysa aktif siparişler listesinde ara (Stream API - Son 14 Gün)
    $activePackages = getActivePackagesCache($supplierId, $apiKey, $apiSecret, $cacheDuration, $env);
    
    // Aktif paketler içinde eşleşen kargo takip no, paket ID, sipariş no veya ürün barkodu ara
    foreach ($activePackages as $pkg) {
        if (
            (isset($pkg['cargoTrackingNumber']) && (string)$pkg['cargoTrackingNumber'] === (string)$barcode) ||
            (isset($pkg['id']) && (string)$pkg['id'] === (string)$barcode) ||
            (isset($pkg['orderNumber']) && (string)$pkg['orderNumber'] === (string)$barcode)
        ) {
            $formatted = formatPackageResponse($pkg);
            savePackageToCache($barcode, $formatted);
            return $formatted;
        }

        // Ürün kalemlerinin barkodlarını veya SKU'larını da kontrol et
        if (isset($pkg['lines']) && is_array($pkg['lines'])) {
            foreach ($pkg['lines'] as $line) {
                if (
                    (isset($line['barcode']) && (string)$line['barcode'] === (string)$barcode) ||
                    (isset($line['merchantSku']) && (string)$line['merchantSku'] === (string)$barcode)
                ) {
                    $formatted = formatPackageResponse($pkg);
                    savePackageToCache($barcode, $formatted);
                    return $formatted;
                }
            }
        }
    }

    return null;
}

/**
 * Tekil paket önbellek okuma (Tek merkezleştirilmiş JSON dosyası)
 */
function getCachedPackage($packageId, $ttl) {
    $cacheFile = __DIR__ . '/cache/packages_cache.json';
    if (!file_exists($cacheFile)) {
        return null;
    }
    
    $content = @file_get_contents($cacheFile);
    if (!$content) return null;
    
    $cache = json_decode($content, true);
    if (!is_array($cache) || !isset($cache[$packageId])) {
        return null;
    }
    
    $item = $cache[$packageId];
    if (!isset($item['timestamp']) || (time() - $item['timestamp']) > $ttl) {
        return null;
    }
    
    $pkg = $item['data'] ?? null;
    if (is_array($pkg)) {
        // Önbellekteki paketin aranan barkod ile tam eşleştiğini doğrula
        if (
            (isset($pkg['packageId']) && (string)$pkg['packageId'] === (string)$packageId) ||
            (isset($pkg['cargoTrackingNumber']) && (string)$pkg['cargoTrackingNumber'] === (string)$packageId) ||
            (isset($pkg['orderNumber']) && (string)$pkg['orderNumber'] === (string)$packageId)
        ) {
            return $pkg;
        }

        if (isset($pkg['lines']) && is_array($pkg['lines'])) {
            foreach ($pkg['lines'] as $line) {
                if (
                    (isset($line['barcode']) && (string)$line['barcode'] === (string)$packageId) ||
                    (isset($line['sku']) && (string)$line['sku'] === (string)$packageId)
                ) {
                    return $pkg;
                }
            }
        }
    }
    
    return null;
}

/**
 * Tekil paket önbellek yazma (Tek merkezleştirilmiş dosyada saklar, maks 30 kayıt)
 */
function savePackageToCache($packageId, $data) {
    $cacheDir = __DIR__ . '/cache';
    if (!is_dir($cacheDir)) {
        mkdir($cacheDir, 0777, true);
    }
    
    // Eski tekil package_*.json dosyalarını temizle (Disk alanını koru)
    $legacyFiles = glob($cacheDir . '/package_*.json');
    if (!empty($legacyFiles)) {
        foreach ($legacyFiles as $f) {
            @unlink($f);
        }
    }
    
    $cacheFile = $cacheDir . '/packages_cache.json';
    $cache = [];
    if (file_exists($cacheFile)) {
        $content = @file_get_contents($cacheFile);
        $cache = json_decode($content, true);
        if (!is_array($cache)) $cache = [];
    }
    
    $now = time();
    $ttl = (int)env('CACHE_DURATION', 45);
    
    // Süresi dolmuş önbellek kayıtlarını otomatik temizle (Garbage Collection)
    foreach ($cache as $key => $item) {
        if (!isset($item['timestamp']) || ($now - $item['timestamp']) > $ttl) {
            unset($cache[$key]);
        }
    }
    
    // Yeni veriyi ekle
    $cache[$packageId] = [
        'timestamp' => $now,
        'data' => $data
    ];
    
    // Maksimum 30 kayıt sakla (Eskileri siler, disk kullanımını minimumda tutar)
    if (count($cache) > 30) {
        $cache = array_slice($cache, -30, 30, true);
    }
    
    file_put_contents($cacheFile, json_encode($cache, JSON_UNESCAPED_UNICODE));
}

/**
 * Aktif siparişler listesini önbellekten oku ya da API'den güncelle
 */
function getActivePackagesCache($supplierId, $apiKey, $apiSecret, $ttl, $env) {
    $cacheFile = __DIR__ . '/cache/active_packages.json';
    
    if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < $ttl) {
        $content = file_get_contents($cacheFile);
        $data = json_decode($content, true);
        if (is_array($data)) {
            return $data;
        }
    }

    // API'den yeni aktif paketleri çek (Stream API kullanarak)
    try {
        $packages = fetchActivePackagesFromApi($supplierId, $apiKey, $apiSecret, $env);
        
        // Sonuçları önbelleğe kaydet
        if (!is_dir(__DIR__ . '/cache')) {
            mkdir(__DIR__ . '/cache', 0777, true);
        }
        file_put_contents($cacheFile, json_encode($packages, JSON_UNESCAPED_UNICODE));
        
        return $packages;
    } catch (Exception $e) {
        // Stream API hata verirse önbellekte kayıtlı veri varsa onu kullan
        if (file_exists($cacheFile)) {
            $content = file_get_contents($cacheFile);
            $data = json_decode($content, true);
            if (is_array($data)) {
                return $data;
            }
        }
        return [];
    }
}

/**
 * Trendyol Stream API'den aktif siparişleri çek (Son 14 gün)
 */
function fetchActivePackagesFromApi($supplierId, $apiKey, $apiSecret, $env) {
    $baseUrl = $env === 'prod' 
        ? 'https://apigw.trendyol.com/integration' 
        : 'https://stageapigw.trendyol.com/integration';
    
    $endpoint = "{$baseUrl}/order/sellers/{$supplierId}/orders/stream";
    
    $allPackages = [];
    $nextCursor = null;
    $maxPages = 5; // Maksimum 1000 sipariş çekilir (aşırı yüklenmeyi engellemek için)
    $pageCount = 0;

    // Son 14 günü milisaniye (Unix timestamp ms) olarak hesapla
    $fourteenDaysAgoMs = (time() - (14 * 86400)) * 1000;

    do {
        $params = [
            'packageItemStatuses' => 'Created,Picking,Invoiced,Awaiting,Shipped,Cancelled,Delivered,UnDelivered,Returned,AtCollectionPoint,UnSupplied',
            'lastModifiedStartDate' => $fourteenDaysAgoMs,
            'size' => 200
        ];
        
        if ($nextCursor) {
            $params['nextCursor'] = $nextCursor;
        }

        $url = $endpoint . '?' . http_build_query($params);
        $response = makeCurlRequest($url, $apiKey, $apiSecret, $supplierId);
        
        if (!$response) {
            break;
        }

        $data = json_decode($response, true);
        if (!isset($data['content'])) {
            break;
        }

        $allPackages = array_merge($allPackages, $data['content']);
        
        $hasMore = $data['hasMore'] ?? false;
        $nextCursor = $data['nextCursor'] ?? null;
        $pageCount++;

    } while ($hasMore && $nextCursor && $pageCount < $maxPages);

    return $allPackages;
}

/**
 * Belirli bir Paket ID ile canlı API sorgulaması yapar (getShipmentPackages)
 */
function fetchPackageFromApiById($supplierId, $apiKey, $apiSecret, $packageId, $env) {
    $baseUrl = $env === 'prod' 
        ? 'https://apigw.trendyol.com/integration' 
        : 'https://stageapigw.trendyol.com/integration';
    
    $url = "{$baseUrl}/order/sellers/{$supplierId}/orders?shipmentPackageIds={$packageId}";
    $response = makeCurlRequest($url, $apiKey, $apiSecret, $supplierId);
    
    if (!$response) {
        return null;
    }

    $data = json_decode($response, true);
    if (isset($data['content']) && is_array($data['content'])) {
        foreach ($data['content'] as $pkg) {
            if (isset($pkg['id']) && (string)$pkg['id'] === (string)$packageId) {
                return formatPackageResponse($pkg);
            }
        }
    }
    return null;
}

/**
 * Belirli bir Sipariş Numarası ile canlı API sorgulaması yapar (orderNumber)
 */
function fetchPackageFromApiByOrderNumber($supplierId, $apiKey, $apiSecret, $orderNumber, $env) {
    $baseUrl = $env === 'prod' 
        ? 'https://apigw.trendyol.com/integration' 
        : 'https://stageapigw.trendyol.com/integration';
    
    $url = "{$baseUrl}/order/sellers/{$supplierId}/orders?orderNumber={$orderNumber}";
    $response = makeCurlRequest($url, $apiKey, $apiSecret, $supplierId);
    
    if (!$response) {
        return null;
    }

    $data = json_decode($response, true);
    if (isset($data['content']) && is_array($data['content'])) {
        foreach ($data['content'] as $pkg) {
            if (isset($pkg['orderNumber']) && (string)$pkg['orderNumber'] === (string)$orderNumber) {
                return formatPackageResponse($pkg);
            }
        }
    }
    return null;
}

/**
 * Belirli bir Kargo Takip Numarası ile canlı API sorgulaması yapar (cargoTrackingNumber)
 */
function fetchPackageFromApiByCargoTrackingNumber($supplierId, $apiKey, $apiSecret, $trackingNumber, $env) {
    $baseUrl = $env === 'prod' 
        ? 'https://apigw.trendyol.com/integration' 
        : 'https://stageapigw.trendyol.com/integration';
    
    $url = "{$baseUrl}/order/sellers/{$supplierId}/orders?cargoTrackingNumber={$trackingNumber}";
    $response = makeCurlRequest($url, $apiKey, $apiSecret, $supplierId);
    
    if (!$response) {
        return null;
    }

    $data = json_decode($response, true);
    if (isset($data['content']) && is_array($data['content'])) {
        foreach ($data['content'] as $pkg) {
            if (isset($pkg['cargoTrackingNumber']) && (string)$pkg['cargoTrackingNumber'] === (string)$trackingNumber) {
                return formatPackageResponse($pkg);
            }
        }
    }
    return null;
}

function makeCurlRequest($url, $apiKey, $apiSecret, $supplierId) {
    if (!isset($GLOBALS['api_debug_log'])) {
        $GLOBALS['api_debug_log'] = [];
    }

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'User-Agent: ' . $supplierId . ' - OrderBarcodeReaderApp/1.0'
    ]);
    curl_setopt($ch, CURLOPT_USERPWD, "{$apiKey}:{$apiSecret}");
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_errno($ch) ? curl_error($ch) : null;
    
    curl_close($ch);

    $logEntry = [
        'timestamp' => date('Y-m-d H:i:s'),
        'url' => $url,
        'http_code' => $httpCode,
        'curl_error' => $curlError,
        'response' => json_decode($response, true) ?? $response
    ];
    $GLOBALS['api_debug_log'][] = $logEntry;

    // Log to file as well
    $logMsg = "[" . $logEntry['timestamp'] . "] REQUEST URL: " . $url . "\n";
    $logMsg .= "[" . $logEntry['timestamp'] . "] HTTP CODE: " . $httpCode . "\n";
    if ($curlError) {
        $logMsg .= "[" . $logEntry['timestamp'] . "] CURL ERROR: " . $curlError . "\n";
    } else {
        $fileResponse = strlen($response) > 5000 ? substr($response, 0, 5000) . " ... [TRUNCATED]" : $response;
        $logMsg .= "[" . $logEntry['timestamp'] . "] RESPONSE: " . $fileResponse . "\n";
    }
    $logMsg .= "--------------------------------------------------\n";
    
    $logFile = __DIR__ . "/cache/api_debug.log";
    if (file_exists($logFile) && filesize($logFile) > 307200) { // 300 KB üzeri ise eski logları kırp
        $existing = file_get_contents($logFile);
        $truncated = substr($existing, -51200); // Son 50 KB sakla
        file_put_contents($logFile, "[... ESKİ LOGLAR OTOMATİK TEMİZLENDİ ...]\n" . $truncated);
    }
    file_put_contents($logFile, $logMsg, FILE_APPEND);

    if ($curlError) {
        throw new Exception("cURL Hatası: " . $curlError);
    }
    
    if ($httpCode !== 200) {
        $errorMsg = json_decode($response, true);
        $message = $errorMsg['message'] ?? $errorMsg['errorMessage'] ?? $errorMsg['exception'] ?? "HTTP Hata Kodu: {$httpCode}";
        throw new Exception($message);
    }
    
    return $response;
}

/**
 * Trendyol'dan dönen veriyi temiz ve standart bir formata sokar
 */
function formatPackageResponse($pkg) {
    // Statüyü Türkçe anlaşılır kılmak için
    $statuses = [
        'Created' => 'Hazırlanmayı Bekliyor (Oluşturuldu)',
        'Awaiting' => 'Onay Bekliyor (Yeni)',
        'Picking' => 'Toplanıyor / Hazırlanıyor',
        'Invoiced' => 'Faturalandırıldı',
        'Shipped' => 'Kargoya Verildi',
        'Delivered' => 'Teslim Edildi',
        'Cancelled' => 'İptal Edildi',
        'UnDelivered' => 'Teslim Edilemedi (Geri Dönüyor)',
        'Returned' => 'İade Edildi',
        'AtCollectionPoint' => 'Teslim Noktasında',
        'UnSupplied' => 'Tedarik Edilemedi'
    ];
    
    $statusText = $statuses[$pkg['status']] ?? $pkg['status'];

    $lines = [];
    if (isset($pkg['lines']) && is_array($pkg['lines'])) {
        foreach ($pkg['lines'] as $line) {
            $lines[] = [
                'name' => $line['productName'] ?? $line['name'] ?? 'Bilinmeyen Ürün',
                'quantity' => $line['quantity'] ?? 1,
                'barcode' => $line['barcode'] ?? 'Barkod Yok',
                'sku' => $line['merchantSku'] ?? ''
            ];
        }
    }

    return [
        'packageId' => $pkg['id'],
        'orderNumber' => $pkg['orderNumber'],
        'status' => $pkg['status'],
        'statusText' => $statusText,
        'customerName' => ($pkg['customerFirstName'] ?? '') . ' ' . ($pkg['customerLastName'] ?? ''),
        'cargoTrackingNumber' => $pkg['cargoTrackingNumber'] ?? 'Kargo Takip No Yok',
        'cargoTrackingLink' => $pkg['cargoTrackingLink'] ?? '#',
        'cargoProvider' => $pkg['cargoProviderName'] ?? 'Belirtilmedi',
        'city' => ($pkg['shipmentAddress']['city'] ?? '') . ' / ' . ($pkg['shipmentAddress']['district'] ?? ''),
        'createdDate' => isset($pkg['createdDate']) ? date('d.m.Y H:i', $pkg['createdDate'] / 1000) : '-',
        'lines' => $lines
    ];
}

/**
 * Mock (Simüle Edilmiş) Sipariş Sorgulama
 */
function lookupMockOrder($barcode) {
    // 5 adet zengin mock sipariş verisi
    $mockPackages = [
        [
            'id' => 12345678,
            'orderNumber' => '409823174',
            'status' => 'Picking',
            'customerFirstName' => 'Ahmet',
            'customerLastName' => 'Yılmaz',
            'cargoTrackingNumber' => '7328190348234',
            'cargoTrackingLink' => 'https://kargotakip.trendyol.com/?trackingNumber=7328190348234',
            'cargoProviderName' => 'Trendyol Express',
            'createdDate' => (time() - 3600) * 1000,
            'shipmentAddress' => [
                'city' => 'İstanbul',
                'district' => 'Kadıköy'
            ],
            'lines' => [
                [
                    'productName' => 'Xiaomi Redmi Note 12 Pro 256 GB Siyah (İthalatçı Garantili)',
                    'quantity' => 2,
                    'barcode' => '8690000123456',
                    'merchantSku' => 'XIA-R12P-BLK'
                ],
                [
                    'productName' => 'Spigen Xiaomi Redmi Note 12 Pro Kılıf Ultra Hybrid',
                    'quantity' => 1,
                    'barcode' => '8690000654321',
                    'merchantSku' => 'SPG-R12P-UH'
                ]
            ]
        ],
        [
            'id' => 98765432,
            'orderNumber' => '409825182',
            'status' => 'Created',
            'customerFirstName' => 'Mehmet',
            'customerLastName' => 'Demir',
            'cargoTrackingNumber' => '9823019842130',
            'cargoTrackingLink' => 'https://kargotakip.trendyol.com/?trackingNumber=9823019842130',
            'cargoProviderName' => 'Yurtiçi Kargo',
            'createdDate' => (time() - 7200) * 1000,
            'shipmentAddress' => [
                'city' => 'Ankara',
                'district' => 'Çankaya'
            ],
            'lines' => [
                [
                    'productName' => 'Samsung Galaxy Watch 6 44mm Akıllı Saat Gümüş',
                    'quantity' => 1,
                    'barcode' => '8680000987654',
                    'merchantSku' => 'SAM-W6-44-SLV'
                ]
            ]
        ],
        [
            'id' => 11223344,
            'orderNumber' => '409826330',
            'status' => 'Invoiced',
            'customerFirstName' => 'Ayşe',
            'customerLastName' => 'Kaya',
            'cargoTrackingNumber' => '1122334455667',
            'cargoTrackingLink' => 'https://kargotakip.trendyol.com/?trackingNumber=1122334455667',
            'cargoProviderName' => 'Sürat Kargo',
            'createdDate' => (time() - 14400) * 1000,
            'shipmentAddress' => [
                'city' => 'İzmir',
                'district' => 'Bornova'
            ],
            'lines' => [
                [
                    'productName' => 'Philips HD9252/90 Airfryer Fritöz XXL',
                    'quantity' => 1,
                    'barcode' => '8690000778899',
                    'merchantSku' => 'PHL-AF-XXL'
                ],
                [
                    'productName' => 'Philips Airfryer Hazır Yağlı Pişirme Kağıdı (50 Adet)',
                    'quantity' => 3,
                    'barcode' => '8690000778800',
                    'merchantSku' => 'PHL-AF-PAPER'
                ]
            ]
        ],
        [
            'id' => 55667788,
            'orderNumber' => '409827001',
            'status' => 'Shipped',
            'customerFirstName' => 'Canan',
            'customerLastName' => 'Çelik',
            'cargoTrackingNumber' => '5566778899001',
            'cargoTrackingLink' => 'https://kargotakip.trendyol.com/?trackingNumber=5566778899001',
            'cargoProviderName' => 'MNG Kargo',
            'createdDate' => (time() - 86400) * 1000,
            'shipmentAddress' => [
                'city' => 'Bursa',
                'district' => 'Nilüfer'
            ],
            'lines' => [
                [
                    'productName' => 'Apple iPhone 15 Pro 128 GB Naturel Titanyum',
                    'quantity' => 1,
                    'barcode' => '8690000556677',
                    'merchantSku' => 'APL-IP15P-128-NAT'
                ]
            ]
        ],
        [
            'id' => 99887766,
            'orderNumber' => '409829999',
            'status' => 'Delivered',
            'customerFirstName' => 'Mustafa',
            'customerLastName' => 'Yıldız',
            'cargoTrackingNumber' => '9988776655443',
            'cargoTrackingLink' => 'https://kargotakip.trendyol.com/?trackingNumber=9988776655443',
            'cargoProviderName' => 'PTT Kargo',
            'createdDate' => (time() - 172800) * 1000,
            'shipmentAddress' => [
                'city' => 'Antalya',
                'district' => 'Konyaaltı'
            ],
            'lines' => [
                [
                    'productName' => 'Adidas Superstar Beyaz Erkek Spor Ayakkabı (EG4958)',
                    'quantity' => 2,
                    'barcode' => '8690000998877',
                    'merchantSku' => 'ADI-SUP-WHT-42'
                ]
            ]
        ],
        [
            'id' => 11225566,
            'orderNumber' => '409830000',
            'status' => 'Cancelled',
            'customerFirstName' => 'Zeynep',
            'customerLastName' => 'Kılıç',
            'cargoTrackingNumber' => '1122556677889',
            'cargoTrackingLink' => 'https://kargotakip.trendyol.com/?trackingNumber=1122556677889',
            'cargoProviderName' => 'Aras Kargo',
            'createdDate' => (time() - 43200) * 1000,
            'shipmentAddress' => [
                'city' => 'Ankara',
                'district' => 'Etimesgut'
            ],
            'lines' => [
                [
                    'productName' => 'Xiaomi Mi Band 8 Akıllı Bileklik Siyah',
                    'quantity' => 1,
                    'barcode' => '8690000112233',
                    'merchantSku' => 'XIA-MIB8-BLK'
                ]
            ]
        ]
    ];

    // Mock verileri içinde ara
    foreach ($mockPackages as $pkg) {
        if (
            (isset($pkg['cargoTrackingNumber']) && (string)$pkg['cargoTrackingNumber'] === (string)$barcode) ||
            (isset($pkg['id']) && (string)$pkg['id'] === (string)$barcode) ||
            (isset($pkg['orderNumber']) && (string)$pkg['orderNumber'] === (string)$barcode)
        ) {
            return formatPackageResponse($pkg);
        }

        if (isset($pkg['lines']) && is_array($pkg['lines'])) {
            foreach ($pkg['lines'] as $line) {
                if (
                    (isset($line['barcode']) && (string)$line['barcode'] === (string)$barcode) ||
                    (isset($line['merchantSku']) && (string)$line['merchantSku'] === (string)$barcode)
                ) {
                    return formatPackageResponse($pkg);
                }
            }
        }
    }

    return null;
}
