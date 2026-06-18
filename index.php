<?php
require_once __DIR__ . '/config.php';
?>
<!DOCTYPE html>
<html lang="tr" data-bs-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Trendyol Barkod Okuma Sistemi</title>
    
    <!-- PWA Meta -->
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#ff7300">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="Barkod Okuyucu">
    
    <!-- CSRF Token -->
    <meta name="csrf-token" content="<?= generateCsrfToken(); ?>">
    
    <!-- Bootstrap 5 CSS -->
    <link href="assets/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link href="assets/css/bootstrap-icons.min.css" rel="stylesheet">
    
    <!-- Custom CSS -->
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

    <!-- Minimal Header -->
    <header class="py-2 mb-3 border-bottom border-light-subtle">
        <div class="container d-flex justify-content-between align-items-center">
            <div class="d-flex align-items-center">
                <i class="bi bi-qr-code-scan text-primary fs-4 me-2" style="color: var(--brand-primary) !important;"></i>
                <h1 class="h6 mb-0 fw-bold brand-title">Trendyol Barkod Okuma</h1>
            </div>
            
            <div class="d-flex align-items-center gap-2.5">
                <!-- Canlı / Simülasyon Durum Badge -->
                <span id="api-status-badge" class="badge bg-secondary-subtle text-secondary border d-flex align-items-center gap-1 py-1.5 px-2" style="font-size: 0.75rem;">
                    <span class="status-indicator bg-secondary" id="api-status-indicator"></span>
                    <span id="api-status-text">Bağlanıyor...</span>
                </span>
                
                <!-- Ses Toggles -->
                <button class="btn btn-link p-1 text-body sound-toggle-btn fs-5" id="soundToggle" title="Sesli Bildirim">
                    <i class="bi bi-volume-up-fill" id="soundIcon"></i>
                </button>

                <!-- Tema Toggle -->
                <button class="btn btn-link p-1 text-body theme-toggle-btn fs-5" id="themeToggle" title="Tema Değiştir">
                    <i class="bi bi-sun-fill" id="themeIcon"></i>
                </button>
            </div>
        </div>
    </header>

    <main class="container px-3">
        <div class="row justify-content-center">
            <div class="col-md-8 col-lg-6">
                
                <!-- ANA UYGULAMA KARTI -->
                <div class="glass-card p-4 fade-in" id="appCard">
                    
                    <!-- OKUMA (TARAMA) EKRANI -->
                    <div id="scanScreen">
                        <div class="text-center mb-3">
                            <h5 class="fw-bold mb-1">Barkod Sorgulama</h5>
                            <p class="text-secondary small">Okutmak için kamerayı açın veya barkodu elle girin.</p>
                        </div>
                        
                        <!-- Manuel Barkod Giriş Grubu -->
                        <form id="manualSearchForm" class="mb-3">
                            <div class="input-group input-group-lg">
                                <input type="text" class="form-control border-2 fs-6" id="manualBarcode" placeholder="Barkod veya Paket ID yazın..." required autocomplete="off">
                                <button class="btn btn-primary" type="submit" id="manualSearchBtn">Sorgula</button>
                            </div>
                        </form>
                        
                        <!-- Kamera Aç / Kapat Tetikleyicisi -->
                        <div class="d-grid mb-3">
                            <button class="btn btn-secondary py-2.5 fw-bold d-flex align-items-center justify-content-center gap-2" id="cameraToggleBtn">
                                <i class="bi bi-camera-fill fs-5"></i>
                                <span id="cameraToggleBtnText">Barkod Tara (Kamerayı Aç)</span>
                            </button>
                        </div>

                        <!-- Kamera Seçimi (Çoklu kamera için, varsayılan kapalı/küçük) -->
                        <div class="mb-3 d-none" id="cameraSelectContainer">
                            <select class="form-select form-select-sm" id="cameraSelect">
                                <option value="">Kamera yükleniyor...</option>
                            </select>
                        </div>
                        
                        <!-- Scanner Viewport (Kamera açılınca görünür) -->
                        <div class="scanner-container mb-2 d-none" id="scannerContainer">
                            <div id="reader"></div>
                            <div class="scanner-laser" id="scannerLaser" style="display: none;"></div>
                        </div>
                    </div>
                    
                    <!-- SİPARİŞ DETAY EKRANI (Varsayılan gizli, AJAX ile dolacak) -->
                    <div id="detailScreen" class="d-none position-relative">
                        <!-- Çarpı Kapat / Reset Butonu (Sağ Üstte) -->
                        <button type="button" class="btn btn-outline-secondary btn-sm position-absolute top-0 end-0 d-flex align-items-center justify-content-center border-0 fs-4 py-0 px-2" id="closeDetailBtn" title="Kapat ve Yeni Sipariş Hazırla">
                            <i class="bi bi-x-lg"></i>
                        </button>
                        
                        <!-- Sipariş İçeriği Render Alanı -->
                        <div id="orderDetailContent">
                            <!-- JS ile doldurulacak -->
                        </div>
                    </div>
                    
                    <!-- YÜKLENİYOR APARATI -->
                    <div id="loadingOverlay" class="d-none flex-column align-items-center justify-content-center py-5">
                        <div class="spinner-border text-primary mb-3" role="status" style="width: 3.5rem; height: 3.5rem; color: var(--brand-primary) !important;"></div>
                        <h6 class="fw-bold">Sipariş Bilgisi Çekiliyor...</h6>
                        <span class="text-secondary small">Lütfen bekleyin</span>
                    </div>

                    <!-- HATA DETAY ACCORDION (Varsayılan gizli) -->
                    <div id="debugContainer" class="mt-3 d-none">
                        <div class="card border-warning bg-warning-subtle text-warning-emphasis">
                            <div class="card-header d-flex justify-content-between align-items-center py-2">
                                <span class="fw-bold small"><i class="bi bi-bug-fill me-1"></i> API Hata Detayı (Debug)</span>
                                <button type="button" class="btn-close" id="closeDebugBtn" style="font-size: 0.75rem;"></button>
                            </div>
                            <div class="card-body p-2">
                                <pre id="debugContent" class="mb-0 text-start small overflow-auto" style="max-height: 200px; font-family: monospace; font-size: 0.75rem; white-space: pre-wrap; word-break: break-all;"></pre>
                            </div>
                        </div>
                    </div>

                </div>
                
            </div>
        </div>
    </main>

    <!-- Bildirim Toast Yapısı -->
    <div class="toast-container position-fixed bottom-0 end-0 p-3">
        <div id="errorToast" class="toast align-items-center text-white bg-danger border-0" role="alert" aria-live="assertive" aria-atomic="true">
            <div class="d-flex">
                <div class="toast-body d-flex align-items-center gap-2">
                    <i class="bi bi-exclamation-triangle-fill"></i>
                    <span id="errorToastMessage">Bir hata oluştu!</span>
                </div>
                <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>
            </div>
        </div>
        
        <div id="successToast" class="toast align-items-center text-white bg-success border-0" role="alert" aria-live="assertive" aria-atomic="true">
            <div class="d-flex">
                <div class="toast-body d-flex align-items-center gap-2">
                    <i class="bi bi-check-circle-fill"></i>
                    <span id="successToastMessage">Sipariş başarıyla okutuldu!</span>
                </div>
                <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>
            </div>
        </div>
    </div>

    <!-- Bootstrap 5 Bundle -->
    <script src="assets/js/bootstrap.bundle.min.js"></script>
    
    <!-- Html5-Qrcode Kamera Okuma Kütüphanesi -->
    <script src="assets/js/html5-qrcode.min.js" type="text/javascript"></script>
    
    <!-- Custom JavaScript -->
    <script src="assets/js/app.js"></script>
</body>
</html>
