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
            'message' => 'Geçersiz veya eksik CSRF token!'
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
            'message' => $env === 'mock' ? 'Simülasyon Modu Aktif' : 'Trendyol Canlı API Modu Aktif'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'search') {
        $barcode = sanitizeInput($_GET['barcode'] ?? '');
        if (empty($barcode)) {
            http_response_code(400);
            echo json_encode([
                'status' => 'error',
                'message' => 'Lütfen geçerli bir barkod girin veya okutun.'
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        try {
            $order = lookupOrder($barcode);
            if ($order) {
                echo json_encode([
                    'status' => 'success',
                    'data' => $order
                ], JSON_UNESCAPED_UNICODE);
            } else {
                echo json_encode([
                    'status' => 'not_found',
                    'message' => 'Bu barkoda ait sipariş bulunamadı.',
                    'debug' => $GLOBALS['api_debug_log'] ?? []
                ], JSON_UNESCAPED_UNICODE);
            }
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode([
                'status' => 'error',
                'message' => 'Trendyol API Hatası: ' . $e->getMessage(),
                'debug' => $GLOBALS['api_debug_log'] ?? []
            ], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    // Tanımlanmamış işlem
    http_response_code(400);
    echo json_encode([
        'status' => 'error',
        'message' => 'Geçersiz işlem.'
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

    // 1. Barkod sayısal ise (Package ID olma olasılığı yüksek), doğrudan o package ID'yi sorgula
    $isPackageId = ctype_digit($barcode) && strlen($barcode) >= 6 && strlen($barcode) <= 12;
    if ($isPackageId) {
        $cachedPackage = getCachedPackage($barcode, $cacheDuration);
        if ($cachedPackage !== null) {
            return $cachedPackage;
        }

        $package = fetchPackageFromApiById($supplierId, $apiKey, $apiSecret, $barcode, $env);
        if ($package) {
            savePackageToCache($barcode, $package);
            return $package;
        }
    }

    // 2. Takip numarası ya da diğer bilgiler için aktif siparişler listesinde ara (Stream)
    $activePackages = getActivePackagesCache($supplierId, $apiKey, $apiSecret, $cacheDuration, $env);
    
    // Aktif paketler içinde eşleşen barkod veya package ID ara
    foreach ($activePackages as $pkg) {
        if (
            (isset($pkg['cargoTrackingNumber']) && (string)$pkg['cargoTrackingNumber'] === (string)$barcode) ||
            (isset($pkg['id']) && (string)$pkg['id'] === (string)$barcode) ||
            (isset($pkg['orderNumber']) && (string)$pkg['orderNumber'] === (string)$barcode)
        ) {
            return formatPackageResponse($pkg);
        }
    }

    // 3. Bulunamadıysa ve barkod sayısal ise (Sipariş Numarası veya Paket ID olma olasılığı yüksek),
    // doğrudan API'den sorgulamayı dene (Stream cache'e henüz girmemiş veya çok geride kalmış olabilir).
    if (ctype_digit($barcode)) {
        // İlk olarak orderNumber olarak sorgula
        $package = fetchPackageFromApiByOrderNumber($supplierId, $apiKey, $apiSecret, $barcode, $env);
        if ($package) {
            savePackageToCache($barcode, $package);
            return $package;
        }
        
        // Eğer yukarıdaki isPackageId uzunluk kontrolünü geçmediyse şimdi Package ID olarak sorgula
        if (!$isPackageId) {
            $package = fetchPackageFromApiById($supplierId, $apiKey, $apiSecret, $barcode, $env);
            if ($package) {
                savePackageToCache($barcode, $package);
                return $package;
            }
        }
    }

    return null;
}

/**
 * Tekil paket önbellek okuma
 */
function getCachedPackage($packageId, $ttl) {
    $cacheFile = __DIR__ . "/cache/package_{$packageId}.json";
    if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < $ttl) {
        $content = file_get_contents($cacheFile);
        return json_decode($content, true);
    }
    return null;
}

/**
 * Tekil paket önbellek yazma
 */
function savePackageToCache($packageId, $data) {
    $cacheFile = __DIR__ . "/cache/package_{$packageId}.json";
    file_put_contents($cacheFile, json_encode($data, JSON_UNESCAPED_UNICODE));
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
    $packages = fetchActivePackagesFromApi($supplierId, $apiKey, $apiSecret, $env);
    
    // Sonuçları önbelleğe kaydet
    file_put_contents($cacheFile, json_encode($packages, JSON_UNESCAPED_UNICODE));
    
    return $packages;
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

    do {
        $params = [
            'packageItemStatuses' => 'Created,Picking,Invoiced,Awaiting,Shipped,Cancelled,Delivered,UnDelivered,Returned,AtCollectionPoint,UnSupplied',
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
    if (isset($data['content']) && !empty($data['content'])) {
        return formatPackageResponse($data['content'][0]);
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
    if (isset($data['content']) && !empty($data['content'])) {
        return formatPackageResponse($data['content'][0]);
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
    
    if (!is_dir(__DIR__ . '/cache')) {
        mkdir(__DIR__ . '/cache', 0777, true);
    }
    file_put_contents(__DIR__ . "/cache/api_debug.log", $logMsg, FILE_APPEND);

    if ($curlError) {
        throw new Exception("cURL Hatası: " . $curlError);
    }
    
    if ($httpCode !== 200) {
        $errorMsg = json_decode($response, true);
        $message = $errorMsg['message'] ?? $errorMsg['errorMessage'] ?? "HTTP Hata Kodu: {$httpCode}";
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
            $pkg['cargoTrackingNumber'] === $barcode ||
            (string)$pkg['id'] === $barcode ||
            $pkg['orderNumber'] === $barcode
        ) {
            return formatPackageResponse($pkg);
        }
    }

    return null;
}
