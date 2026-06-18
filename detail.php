<?php
require_once __DIR__ . '/config.php';

// api.php'deki lookupOrder fonksiyonunu kullanmak için api.php'yi dahil edeceğiz.
// api.php'nin doğrudan çalıştırılıp yanıt vermesini engellemek için geçici bir kontrol yapacağız.
define('BYPASS_API_EXECUTION', true);
require_once __DIR__ . '/api.php';

$barcode = sanitizeInput($_GET['barcode'] ?? '');
$order = null;
$error = null;
$doubleScanWarning = false;

if (empty($barcode)) {
    $error = "Geçersiz barkod veya paket ID.";
} else {
    try {
        $order = lookupOrder($barcode);
        
        if ($order) {
            // Çift okuma kontrolü (Double scan warning)
            if (!isset($_SESSION['scanned_history'])) {
                $_SESSION['scanned_history'] = [];
            }
            
            // Eğer bu barkod daha önce okutulduysa uyarı ver
            if (in_array($order['packageId'], $_SESSION['scanned_history'])) {
                $doubleScanWarning = true;
            } else {
                $_SESSION['scanned_history'][] = $order['packageId'];
            }
        }
    } catch (Exception $e) {
        $error = "Sipariş bilgileri alınırken hata oluştu: " . $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="tr" data-bs-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sipariş Detayı - <?= $order ? $order['orderNumber'] : 'Hata' ?></title>
    
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    
    <!-- Custom CSS -->
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

    <header class="py-3 mb-4 border-bottom border-light-subtle">
        <div class="container d-flex justify-content-between align-items-center">
            <a href="index.php" class="btn btn-link text-body p-0 d-flex align-items-center gap-2 text-decoration-none">
                <i class="bi bi-arrow-left fs-4"></i>
                <span class="fw-bold">Tarayıcıya Dön</span>
            </a>
            
            <div class="d-flex align-items-center gap-3">
                <!-- Ses Aç/Kapat -->
                <button class="btn btn-link p-0 text-body sound-toggle-btn" id="soundToggle" title="Sesli Bildirim">
                    <i class="bi bi-volume-up-fill" id="soundIcon"></i>
                </button>

                <!-- Tema Değiştirici -->
                <button class="btn btn-link p-0 text-body theme-toggle-btn" id="themeToggle" title="Tema Değiştir">
                    <i class="bi bi-sun-fill" id="themeIcon"></i>
                </button>
            </div>
        </div>
    </header>

    <main class="container px-3 pb-5">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                
                <?php if ($error): ?>
                    <!-- Hata Mesajı -->
                    <div class="glass-card p-5 text-center fade-in border-danger">
                        <i class="bi bi-exclamation-octagon-fill text-danger fs-1 mb-3"></i>
                        <h4 class="fw-bold text-danger">İşlem Başarısız</h4>
                        <p class="text-secondary"><?= $error ?></p>
                        <a href="index.php" class="btn btn-primary mt-3 px-4 py-2" style="border-radius: 30px;">
                            <i class="bi bi-qr-code-scan me-2"></i>Tekrar Tara
                        </a>
                    </div>
                <?php elseif (!$order): ?>
                    <!-- Sipariş Bulunamadı -->
                    <div class="glass-card p-5 text-center fade-in border-warning">
                        <i class="bi bi-search text-warning fs-1 mb-3"></i>
                        <h4 class="fw-bold text-warning">Sipariş Bulunamadı</h4>
                        <p class="text-secondary">Sistemde okutulan barkoda ait aktif ("Hazırlanıyor", "Oluşturuldu" veya "Faturalandı") bir sipariş bulunamadı.</p>
                        <div class="alert alert-secondary d-inline-block small text-start py-2 px-3 mt-2">
                            <strong>Okutulan Barkod:</strong> <code><?= htmlspecialchars($barcode) ?></code>
                        </div>
                        <br>
                        <a href="index.php" class="btn btn-primary mt-4 px-4 py-2" style="border-radius: 30px;">
                            <i class="bi bi-qr-code-scan me-2"></i>Tekrar Tara
                        </a>
                    </div>
                <?php else: ?>
                    <!-- Sipariş Detay Kartı -->
                    
                    <?php if ($doubleScanWarning): ?>
                        <!-- Çift Okuma Uyarısı -->
                        <div class="alert alert-warning border-2 border-warning d-flex align-items-center gap-3 mb-4 fade-in py-3 shadow" role="alert" style="border-radius: 15px;">
                            <i class="bi bi-exclamation-triangle-fill fs-3 text-warning"></i>
                            <div>
                                <h6 class="alert-heading fw-bold mb-1">MÜKERRER OKUMA UYARISI!</h6>
                                <span class="small">Bu paket (ID: <strong><?= $order['packageId'] ?></strong>) bu oturumda <strong>daha önce okutulmuştur</strong>. Lütfen mükerrer paketlemeyi önlemek için kontrol edin!</span>
                            </div>
                        </div>
                    <?php endif; ?>

                    <div class="glass-card p-4 fade-in mb-4">
                        <!-- Kart Üst Başlık -->
                        <div class="d-flex justify-content-between align-items-start border-bottom border-light-subtle pb-3 mb-4 flex-wrap gap-2">
                            <div>
                                <span class="text-muted small">Trendyol Sipariş Numarası</span>
                                <h3 class="fw-bold mb-0 text-primary" style="color: var(--brand-primary) !important;"><?= $order['orderNumber'] ?></h3>
                                <small class="text-secondary">Paket ID: <strong><?= $order['packageId'] ?></strong></small>
                            </div>
                            
                            <div>
                                <?php
                                $badgeClass = 'bg-secondary';
                                if ($order['status'] === 'Created') $badgeClass = 'bg-primary';
                                elseif ($order['status'] === 'Picking') $badgeClass = 'bg-warning text-dark';
                                elseif ($order['status'] === 'Invoiced') $badgeClass = 'bg-info text-dark';
                                elseif ($order['status'] === 'Shipped') $badgeClass = 'bg-success';
                                ?>
                                <span class="badge <?= $badgeClass ?> fs-6 py-2 px-3 badge-custom">
                                    <?= htmlspecialchars($order['statusText']) ?>
                                </span>
                            </div>
                        </div>
                        
                        <!-- Sipariş Özeti (2 Sütun) -->
                        <div class="row g-3 mb-4 text-start">
                            <div class="col-sm-6">
                                <div class="p-3 bg-secondary-subtle bg-opacity-10 rounded-4 border border-light-subtle h-100">
                                    <div class="detail-label mb-1">Alıcı (Müşteri)</div>
                                    <div class="detail-value"><?= htmlspecialchars($order['customerName']) ?></div>
                                    
                                    <div class="detail-label mt-3 mb-1">Teslimat Adresi (İl/İlçe)</div>
                                    <div class="detail-value text-capitalize"><?= htmlspecialchars($order['city']) ?></div>
                                </div>
                            </div>
                            
                            <div class="col-sm-6">
                                <div class="p-3 bg-secondary-subtle bg-opacity-10 rounded-4 border border-light-subtle h-100">
                                    <div class="detail-label mb-1">Kargo Firması</div>
                                    <div class="detail-value"><?= htmlspecialchars($order['cargoProvider']) ?></div>
                                    
                                    <div class="detail-label mt-3 mb-1">Kargo Takip No</div>
                                    <div class="detail-value d-flex align-items-center gap-2">
                                        <code><?= htmlspecialchars($order['cargoTrackingNumber']) ?></code>
                                        <?php if ($order['cargoTrackingNumber'] !== 'Kargo Takip No Yok'): ?>
                                            <button class="btn btn-sm btn-link p-0 text-secondary" id="copyTrackingBtn" data-tracking="<?= htmlspecialchars($order['cargoTrackingNumber']) ?>" title="Kopyala">
                                                <i class="bi bi-copy"></i>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Ürün Listesi -->
                        <div class="text-start">
                            <h5 class="fw-bold mb-3 d-flex align-items-center gap-2">
                                <i class="bi bi-box-seam text-primary" style="color: var(--brand-primary) !important;"></i>
                                Sipariş Kalemleri (Ürün Listesi)
                            </h5>
                            
                            <div class="d-flex flex-column gap-3">
                                <?php foreach ($order['lines'] as $line): ?>
                                    <div class="product-item p-3 border border-light-subtle border-start-0 d-flex justify-content-between align-items-center">
                                        <div>
                                            <h6 class="fw-bold mb-1 text-wrap-pretty"><?= htmlspecialchars($line['name']) ?></h6>
                                            <div class="d-flex flex-wrap gap-2 mt-2">
                                                <span class="badge bg-secondary-subtle text-secondary small py-1 px-2 border border-light-subtle">
                                                    Barkod: <?= htmlspecialchars($line['barcode']) ?>
                                                </span>
                                                <?php if (!empty($line['sku'])): ?>
                                                    <span class="badge bg-secondary-subtle text-secondary small py-1 px-2 border border-light-subtle">
                                                        Stok Kodu (SKU): <?= htmlspecialchars($line['sku']) ?>
                                                    </span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                        <div class="text-end ms-3">
                                            <span class="badge bg-primary rounded-circle fs-5 d-flex align-items-center justify-content-center" style="width: 40px; height: 40px; background: var(--brand-gradient) !important;">
                                                <?= $line['quantity'] ?>
                                            </span>
                                            <small class="text-muted">Adet</small>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <!-- Eylem Butonları -->
                        <div class="d-flex justify-content-center gap-3 mt-5">
                            <a href="index.php" class="btn btn-primary px-5 py-2.5" style="border-radius: 30px;">
                                <i class="bi bi-qr-code-scan me-2"></i>Sonraki Barkod
                            </a>
                        </div>
                    </div>
                    
                <?php endif; ?>

            </div>
        </div>
    </main>

    <!-- Hata Bildirimi Toast (Kopyalama Bildirimi için) -->
    <div class="toast-container position-fixed bottom-0 end-0 p-3">
        <div id="copyToast" class="toast align-items-center text-white bg-success border-0" role="alert" aria-live="assertive" aria-atomic="true">
            <div class="d-flex">
                <div class="toast-body d-flex align-items-center gap-2">
                    <i class="bi bi-check-circle-fill"></i>
                    <span>Kargo takip numarası kopyalandı!</span>
                </div>
                <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>
            </div>
        </div>
    </div>

    <!-- Bootstrap 5 Bundle -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    
    <!-- Custom JavaScript -->
    <script src="assets/js/app.js"></script>
    
    <script>
        // Sesli bildirim (success/fail beep) tetikleme
        document.addEventListener('DOMContentLoaded', function() {
            // Eğer sipariş varsa başarı sesi, hata varsa hata sesi çal
            const hasOrder = <?= ($order && !$error) ? 'true' : 'false' ?>;
            const hasError = <?= ($error || !$order) ? 'true' : 'false' ?>;
            const doubleScan = <?= $doubleScanWarning ? 'true' : 'false' ?>;
            
            // app.js'in yüklenmesini bekle
            setTimeout(() => {
                if (typeof playBeep === 'function') {
                    if (doubleScan) {
                        // Çift okuma durumunda 2 kez fail sesi çal
                        playBeep(false);
                        setTimeout(() => playBeep(false), 250);
                    } else if (hasOrder) {
                        playBeep(true);
                    } else if (hasError) {
                        playBeep(false);
                    }
                }
            }, 100);

            // Kopyalama butonu işlevi
            const copyBtn = document.getElementById('copyTrackingBtn');
            if (copyBtn) {
                copyBtn.addEventListener('click', function() {
                    const tracking = this.getAttribute('data-tracking');
                    navigator.clipboard.writeText(tracking).then(() => {
                        const toastEl = document.getElementById('copyToast');
                        const toast = new bootstrap.Toast(toastEl);
                        toast.show();
                    });
                });
            }
        });
    </script>
</body>
</html>
