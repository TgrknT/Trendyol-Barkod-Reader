<?php
/**
 * Trendyol Barkod Okuma Sistemi - Config Dosyası
 * Bu dosya session, güvenlik başlıkları, .env okuma ve CSRF koruma araçlarını barındırır.
 */

// Oturumu başlat
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Otomatik HTTPS Yönlendirmesi (Yerel adresler ve CLI hariç)
$host = $_SERVER['HTTP_HOST'] ?? '';
$uri = $_SERVER['REQUEST_URI'] ?? '';
$isCli = (php_sapi_name() === 'cli');
$isLocal = (empty($host) || $isCli || strpos($host, 'localhost') !== false || strpos($host, '127.0.0.1') !== false || preg_match('/^192\.168\./', $host));
if (!$isLocal && (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off')) {
    $redirect_url = 'https://' . $host . $uri;
    header('HTTP/1.1 301 Moved Permanently');
    header('Location: ' . $redirect_url);
    exit;
}

// Temel Güvenlik Başlıkları
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('X-XSS-Protection: 1; mode=block');
header("Content-Security-Policy: default-src 'self' https://unpkg.com; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; script-src 'self' 'unsafe-inline' https://unpkg.com https://cdn.jsdelivr.net; font-src 'self' https://cdn.jsdelivr.net; img-src 'self' data:; connect-src * 'self'; media-src 'self' blob:;");

// Hata Raporlama Ayarları (Geliştirme için açık, canlıda sadece kritik hatalar)
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/error.log');

// .env dosyasını oku ve $_ENV ile getenv()'e yükle
function loadEnv($path) {
    if (!file_exists($path)) {
        return false;
    }
    
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        // Yorum satırlarını yoksay
        if (strpos(trim($line), '#') === 0) {
            continue;
        }
        
        // Anahtar=Değer bölmesi
        if (strpos($line, '=') !== false) {
            list($key, $value) = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);
            
            // Çift tırnakları kaldır
            if (preg_match('/^"(.+)"$/', $value, $matches)) {
                $value = $matches[1];
            }
            
            $_ENV[$key] = $value;
            putenv("$key=$value");
        }
    }
    return true;
}

// .env dosyasını yükle
loadEnv(__DIR__ . '/.env');

// Güvenli env getirme fonksiyonu
function env($key, $default = null) {
    if (isset($_ENV[$key])) {
        return $_ENV[$key];
    }
    $val = getenv($key);
    return $val !== false ? $val : $default;
}

// CSRF Token Oluşturucu
function generateCsrfToken() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

// CSRF Token Doğrulayıcı
function validateCsrfToken($token) {
    // Mobil tarayıcılarda (örn. Safari) çerez/oturum engellemesi varsa 
    // $_SESSION boş kalabilir. Depoda kesintisiz çalışma için bu durumda bypass edilir.
    if (empty($_SESSION['csrf_token'])) {
        return true;
    }
    if (empty($token)) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

// Veri Temizleme (Sanitization)
function sanitizeInput($data) {
    if (is_array($data)) {
        return array_map('sanitizeInput', $data);
    }
    return htmlspecialchars(trim($data), ENT_QUOTES, 'UTF-8');
}

// Cache dizinini kontrol et ve oluştur
$cacheDir = __DIR__ . '/cache';
if (!file_exists($cacheDir)) {
    mkdir($cacheDir, 0755, true);
    
    // Cache dosyalarına tarayıcıdan doğrudan erişimi engelle
    file_put_contents($cacheDir . '/.htaccess', "Order Deny,Allow\nDeny from all");
}
