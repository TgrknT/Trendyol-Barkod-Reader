/**
 * Trendyol Barkod Okuma Sistemi - SPA Frontend Kontrolcü (Vanilla JS)
 */

document.addEventListener('DOMContentLoaded', () => {
    // DOM Elementlerini Seç
    const elements = {
        themeToggle: document.getElementById('themeToggle'),
        themeIcon: document.getElementById('themeIcon'),
        soundToggle: document.getElementById('soundToggle'),
        soundIcon: document.getElementById('soundIcon'),
        
        // Ekranlar ve konteynerler
        scanScreen: document.getElementById('scanScreen'),
        detailScreen: document.getElementById('detailScreen'),
        loadingOverlay: document.getElementById('loadingOverlay'),
        orderDetailContent: document.getElementById('orderDetailContent'),
        scannerContainer: document.getElementById('scannerContainer'),
        cameraSelectContainer: document.getElementById('cameraSelectContainer'),
        
        // Kontroller
        manualSearchForm: document.getElementById('manualSearchForm'),
        manualBarcode: document.getElementById('manualBarcode'),
        cameraSelect: document.getElementById('cameraSelect'),
        cameraToggleBtn: document.getElementById('cameraToggleBtn'),
        cameraToggleBtnText: document.getElementById('cameraToggleBtnText'),
        closeDetailBtn: document.getElementById('closeDetailBtn'),
        scannerLaser: document.getElementById('scannerLaser'),
        
        // API Bilgi & PWA
        apiStatusText: document.getElementById('apiStatusText'),
        apiStatusIndicator: document.getElementById('apiStatusIndicator'),
        apiStatusBadge: document.getElementById('apiStatusBadge'),

        // Debug
        debugContainer: document.getElementById('debugContainer'),
        debugContent: document.getElementById('debugContent'),
        closeDebugBtn: document.getElementById('closeDebugBtn')
    };

    // 1. Durum Değişkenleri (State)
    let scanner = null;
    let isScanning = false;
    let soundEnabled = localStorage.getItem('sound_enabled') !== 'false'; // varsayılan açık
    let currentTheme = localStorage.getItem('theme') || 'dark'; // varsayılan koyu tema

    // 2. Tema & Ses İlklendirme
    applyTheme(currentTheme);
    updateSoundUI();
    checkApiStatus();

    // Kamera otomatik başlatma durumunu kontrol et
    if (localStorage.getItem('scanner_enabled') === 'true') {
        setTimeout(() => {
            if (!isScanning) {
                startScanning();
            }
        }, 500);
    }

    // 3. Olay Dinleyicileri (Event Listeners)
    
    // Tema değiştirme
    if (elements.themeToggle) {
        elements.themeToggle.addEventListener('click', () => {
            currentTheme = currentTheme === 'dark' ? 'light' : 'dark';
            applyTheme(currentTheme);
        });
    }

    // Ses aç/kapat
    if (elements.soundToggle) {
        elements.soundToggle.addEventListener('click', () => {
            soundEnabled = !soundEnabled;
            localStorage.setItem('sound_enabled', soundEnabled);
            updateSoundUI();
        });
    }

    // Manuel barkod sorgulama
    if (elements.manualSearchForm) {
        elements.manualSearchForm.addEventListener('submit', (e) => {
            e.preventDefault();
            const barcode = elements.manualBarcode.value.trim();
            if (barcode) {
                searchBarcode(barcode);
            }
        });
    }

    // Detay ekranını kapatma (Yeni Siparişe Geçiş)
    if (elements.closeDetailBtn) {
        elements.closeDetailBtn.addEventListener('click', () => {
            resetToScan();
        });
    }

    // Debug panelini kapatma
    if (elements.closeDebugBtn) {
        elements.closeDebugBtn.addEventListener('click', () => {
            if (elements.debugContainer) elements.debugContainer.classList.add('d-none');
        });
    }

    // Kamera aç/kapat tetikleyici
    if (elements.cameraToggleBtn) {
        elements.cameraToggleBtn.addEventListener('click', toggleCamera);
    }

    // Test Rehberi modalındaki barkodlara tıklama tetikleyicisi
    document.querySelectorAll('.copy-trigger-row').forEach(row => {
        row.addEventListener('click', function() {
            const code = this.getAttribute('data-code');
            if (elements.manualBarcode) {
                elements.manualBarcode.value = code;
            }
            // Modalı kapat
            const modalEl = document.getElementById('testGuideModal');
            const modal = bootstrap.Modal.getInstance(modalEl);
            if (modal) modal.hide();
            
            // Doğrudan aramayı başlat
            searchBarcode(code);
        });
    });

    // 4. Sesli Uyarı Üretici (Web Audio API & Özel Ses Dosyası)
    const successAudio = new Audio('tone.mp3');

    window.playBeep = function(isSuccess) {
        if (!soundEnabled) return;

        if (isSuccess) {
            // Başarılı tarama sesi: Özel tone.mp3 dosyasını çalmayı dene
            successAudio.currentTime = 0;
            successAudio.play().catch(err => {
                console.warn('tone.mp3 oynatılamadı, varsayılan bip sesi çalınıyor:', err);
                playSynthesizedBeep(true);
            });
        } else {
            // Başarısız/Hata sesi
            playSynthesizedBeep(false);
        }
    };

    function playSynthesizedBeep(isSuccess) {
        try {
            const AudioContext = window.AudioContext || window.webkitAudioContext;
            if (!AudioContext) return;
            
            const ctx = new AudioContext();
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            
            osc.connect(gain);
            gain.connect(ctx.destination);
            
            if (isSuccess) {
                // Başarılı (Tiz ve kısa bip)
                osc.type = 'sine';
                osc.frequency.setValueAtTime(950, ctx.currentTime); // 950 Hz
                gain.gain.setValueAtTime(0.3, ctx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.01, ctx.currentTime + 0.15);
                osc.start(ctx.currentTime);
                osc.stop(ctx.currentTime + 0.15);
            } else {
                // Başarısız/Hata (Kalın ve titreşimli dızz sesi)
                osc.type = 'sawtooth';
                osc.frequency.setValueAtTime(140, ctx.currentTime); // 140 Hz
                gain.gain.setValueAtTime(0.4, ctx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.01, ctx.currentTime + 0.35);
                osc.start(ctx.currentTime);
                osc.stop(ctx.currentTime + 0.35);
            }
        } catch (e) {
            console.error('Ses sentezi yapılamadı:', e);
        }
    }

    // 5. Ekran Yönetim Fonksiyonları (SPA)
    function showScreen(screenName) {
        // Tüm ana ekranları gizle
        elements.scanScreen.classList.add('d-none');
        elements.detailScreen.classList.add('d-none');
        elements.loadingOverlay.classList.add('d-none');
        
        if (screenName === 'scan') {
            elements.scanScreen.classList.remove('d-none');
        } else if (screenName === 'detail') {
            elements.detailScreen.classList.remove('d-none');
        } else if (screenName === 'loading') {
            elements.loadingOverlay.classList.remove('d-none');
        }
    }

    function resetToScan() {
        if (elements.manualBarcode) elements.manualBarcode.value = '';
        elements.orderDetailContent.innerHTML = '';
        if (elements.debugContainer) elements.debugContainer.classList.add('d-none');
        showScreen('scan');
        
        // Eğer kamera ayarı açıksa otomatik olarak yeniden başlat
        if (localStorage.getItem('scanner_enabled') === 'true') {
            const stopPromise = (scanner) ? stopScanning() : Promise.resolve();
            stopPromise.then(() => {
                setTimeout(() => {
                    if (!isScanning) {
                        startScanning();
                    }
                }, 300);
            });
        }
    }

    // 6. Tema ve Ses Arayüz Güncellemeleri
    function applyTheme(theme) {
        document.documentElement.setAttribute('data-bs-theme', theme);
        localStorage.setItem('theme', theme);
        
        if (elements.themeIcon) {
            if (theme === 'dark') {
                elements.themeIcon.className = 'bi bi-sun-fill';
                elements.themeToggle.title = 'Aydınlık Temaya Geç';
            } else {
                elements.themeIcon.className = 'bi bi-moon-fill';
                elements.themeToggle.title = 'Karanlık Temaya Geç';
            }
        }
    }

    function updateSoundUI() {
        if (elements.soundIcon) {
            if (soundEnabled) {
                elements.soundIcon.className = 'bi bi-volume-up-fill text-primary';
                elements.soundToggle.title = 'Sesi Kapat';
            } else {
                elements.soundIcon.className = 'bi bi-volume-mute-fill text-secondary';
                elements.soundToggle.title = 'Sesi Aç';
            }
        }
    }

    function updateCsrfToken(newToken) {
        if (!newToken) return;
        const meta = document.querySelector('meta[name="csrf-token"]');
        if (meta) {
            meta.setAttribute('content', newToken);
        }
    }

    // 7. API Bağlantı & Mod Durumu
    function checkApiStatus() {
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
        
        fetch('api.php?action=status', {
            headers: { 'X-CSRF-Token': csrfToken }
        })
        .then(res => res.json())
        .then(res => {
            if (res.csrf_token) updateCsrfToken(res.csrf_token);
            if (res.status === 'success') {
                if (elements.apiStatusText) elements.apiStatusText.innerText = res.message;
                if (elements.apiStatusIndicator) elements.apiStatusIndicator.className = 'status-indicator bg-success';
                if (elements.apiStatusBadge) {
                    elements.apiStatusBadge.className = 'badge bg-success-subtle text-success border border-success-subtle d-flex align-items-center gap-1 py-1.5 px-2';
                }
            } else {
                if (elements.apiStatusText) elements.apiStatusText.innerText = 'Hata: ' + res.message;
                if (elements.apiStatusIndicator) elements.apiStatusIndicator.className = 'status-indicator bg-danger';
            }
        })
        .catch(err => {
            if (elements.apiStatusText) elements.apiStatusText.innerText = 'Bağlantı Hatası: ' + err.message;
            if (elements.apiStatusIndicator) elements.apiStatusIndicator.className = 'status-indicator bg-danger';
        });
    }

    // 8. Barkod Tarayıcı Başlatma / Durdurma (html5-qrcode)
    function toggleCamera() {
        if (isScanning) {
            stopScanning(true);
        } else {
            localStorage.setItem('scanner_enabled', 'true');
            startScanning();
        }
    }

    function startScanning() {
        if (isScanning || scanner) {
            console.log("Scanner is already running or initializing.");
            return;
        }
        const isSecure = window.isSecureContext || window.location.protocol === 'https:' || window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1';
        
        if (!isSecure) {
            showToast('danger', 'iOS Safari ve mobil tarayıcılar kameraya erişmek için güvenli bağlantı (HTTPS) gerektirir. Lütfen adresi HTTPS olarak açın.');
            return;
        }

        scanner = new Html5Qrcode("reader", {
            formatsToSupport: [
                Html5QrcodeSupportedFormats.CODE_128,
                Html5QrcodeSupportedFormats.EAN_13,
                Html5QrcodeSupportedFormats.EAN_8,
                Html5QrcodeSupportedFormats.CODE_39,
                Html5QrcodeSupportedFormats.UPC_A,
                Html5QrcodeSupportedFormats.UPC_E,
                Html5QrcodeSupportedFormats.ITF
            ]
        });
        
        const config = {
            fps: 30, // Tarama sıklığını 30 FPS'e çıkararak gecikmeyi sıfırlıyoruz
            qrbox: function(width, height) {
                // Daha cömert bir tarama alanı sunarak hizalamayı kolaylaştırıyoruz
                return {
                    width: Math.min(width * 0.9, 450),
                    height: Math.min(height * 0.65, 220)
                };
            },
            experimentalFeatures: {
                useBarCodeDetectorIfSupported: true // Donanım hızlandırmalı yerleşik tarayıcıyı kullan (destekleyen cihazlarda anında okur)
            }
        };

        elements.scannerContainer.classList.remove('d-none');
        if (elements.scannerLaser) elements.scannerLaser.style.display = 'block';
        if (elements.cameraToggleBtnText) elements.cameraToggleBtnText.innerText = "Kamerayı Kapat";
        if (elements.cameraToggleBtn) elements.cameraToggleBtn.className = "btn btn-danger py-2.5 fw-bold d-flex align-items-center justify-content-center gap-2";

        // facingMode ideal: environment, iOS Safari uyumluluğu için en güvenilir yöntemdir
        scanner.start(
            { facingMode: "environment" },
            config,
            (decodedText) => {
                // Barkod yakalandı
                stopScanning();
                searchBarcode(decodedText);
            },
            () => { /* Hata bastır */ }
        ).then(() => {
            isScanning = true;
        }).catch(err => {
            console.error("Kamera açılamadı:", err);
            showToast('danger', "Kamera başlatılamadı: " + err.message + " (" + err.name + ")");
            stopScanning();
        });
    }

    function stopScanning(explicit = false) {
        if (explicit) {
            localStorage.setItem('scanner_enabled', 'false');
        }
        if (scanner) {
            const stopPromise = scanner.isScanning ? scanner.stop() : Promise.resolve();
            return stopPromise.then(() => {
                scanner = null;
                isScanning = false;
                elements.scannerContainer.classList.add('d-none');
                if (elements.scannerLaser) elements.scannerLaser.style.display = 'none';
                if (elements.cameraToggleBtnText) elements.cameraToggleBtnText.innerText = "Barkod Tara (Kamerayı Aç)";
                if (elements.cameraToggleBtn) elements.cameraToggleBtn.className = "btn btn-secondary py-2.5 fw-bold d-flex align-items-center justify-content-center gap-2";
            }).catch(err => {
                console.error("Kamera durdurulamadı:", err);
                scanner = null;
                isScanning = false;
            });
        }
        return Promise.resolve();
    }

    // 9. API'den Barkod Sorgulama (AJAX)
    function searchBarcode(barcode, isRetry = false) {
        showScreen('loading');
        
        // Önceki debug bilgisini gizle
        if (elements.debugContainer) elements.debugContainer.classList.add('d-none');
        
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

        fetch(`api.php?action=search&barcode=${encodeURIComponent(barcode)}`, {
            headers: { 'X-CSRF-Token': csrfToken }
        })
        .then(res => res.json())
        .then(res => {
            console.log('Trendyol API Sorgu Sonucu:', res);
            if (res.csrf_token) {
                updateCsrfToken(res.csrf_token);
            }

            // CSRF hatası geldiyse ve henüz otomatik tekrar denenmediyse 1 kez yenilenen token ile tekrar dene
            if (res.code === 'CSRF_ERROR' && !isRetry) {
                console.warn('CSRF token yenilendi, sorgu otomatik olarak tekrar ediliyor...');
                searchBarcode(barcode, true);
                return;
            }

            if (res.status === 'success') {
                renderOrderDetails(res.data);
                showScreen('detail');
            } else {
                playBeep(false);
                showToast('danger', res.message || 'Sipariş bulunamadı.');
                
                // Hata detayları varsa debug paneline yazdır ve göster
                if (res.debug && res.debug.length > 0) {
                    if (elements.debugContent) elements.debugContent.innerText = JSON.stringify(res.debug, null, 2);
                    if (elements.debugContainer) elements.debugContainer.classList.remove('d-none');
                }
                
                resetToScan();
            }
        })
        .catch(err => {
            playBeep(false);
            showToast('danger', 'API ile iletişim kurulamadı: ' + err.message);
            console.error('API Bağlantı Hatası:', err);
            
            // Hata detaylarını debug paneline yazdır
            if (elements.debugContent) elements.debugContent.innerText = 'Bağlantı/JS Hatası:\n' + err.message;
            if (elements.debugContainer) elements.debugContainer.classList.remove('d-none');
            
            resetToScan();
        });
    }

    // 10. Sipariş Detayını Ekrana Render Etme
    function renderOrderDetails(order) {
        // Başarı tonu çal
        playBeep(true);

        // Statü Badge sınıfı
        let badgeClass = 'bg-secondary';
        if (order.status === 'Created' || order.status === 'Awaiting') badgeClass = 'bg-primary';
        else if (order.status === 'Picking') badgeClass = 'bg-warning text-dark';
        else if (order.status === 'Invoiced') badgeClass = 'bg-info text-dark';
        else if (order.status === 'Shipped' || order.status === 'Delivered') badgeClass = 'bg-success';
        else if (order.status === 'Cancelled' || order.status === 'UnSupplied' || order.status === 'Returned' || order.status === 'UnDelivered') badgeClass = 'bg-danger';
        else if (order.status === 'AtCollectionPoint') badgeClass = 'bg-info text-dark';

        // Ürün satırlarını oluştur
        let linesHtml = '';
        order.lines.forEach(line => {
            linesHtml += `
                <div class="product-item p-2.5 mb-2 border border-light-subtle border-start-0 d-flex justify-content-between align-items-center rounded-3">
                    <div class="text-start">
                        <h6 class="fw-bold mb-0 text-wrap-pretty" style="font-size: 0.95rem;">${line.name}</h6>
                        <div class="d-flex flex-wrap gap-2 mt-1" style="font-size: 0.75rem;">
                            <span class="text-muted">Barkod: <strong>${line.barcode}</strong></span>
                            ${line.sku ? `<span class="text-muted">| SKU: <strong>${line.sku}</strong></span>` : ''}
                        </div>
                    </div>
                    <div class="text-end ms-2">
                        <span class="badge bg-primary rounded-circle fs-6 d-flex align-items-center justify-content-center" style="width: 32px; height: 32px; background: var(--brand-gradient) !important;">
                            ${line.quantity}
                        </span>
                        <small class="text-muted" style="font-size: 0.7rem;">Adet</small>
                    </div>
                </div>
            `;
        });

        // Tüm detay HTML'ini toparla
        elements.orderDetailContent.innerHTML = `

            <!-- Sipariş Bilgi Paneli -->
            <div class="text-start mb-3 border-bottom border-light-subtle pb-2 pr-5">
                <span class="text-muted small" style="font-size: 0.75rem;">Sipariş Numarası</span>
                <div class="d-flex align-items-center gap-2">
                    <h4 class="fw-bold mb-0 text-primary" style="color: var(--brand-primary) !important;">${order.orderNumber}</h4>
                    <span class="badge ${badgeClass} badge-custom" style="font-size: 0.7rem; padding: 0.35em 0.7em;">
                        ${order.statusText}
                    </span>
                </div>
                <small class="text-secondary" style="font-size: 0.75rem;">Paket ID: <strong>${order.packageId}</strong></small>
            </div>

            <!-- Adres ve Kargo Grid -->
            <div class="row g-2 mb-3 text-start small">
                <div class="col-6">
                    <div class="p-2 bg-secondary-subtle bg-opacity-10 border rounded-3 h-100">
                        <span class="detail-label mb-0" style="font-size: 0.7rem;">Müşteri</span>
                        <div class="fw-bold text-truncate">${maskName(order.customerName)}</div>
                        <span class="detail-label mt-1.5 mb-0" style="font-size: 0.7rem;">İl / İlçe</span>
                        <div class="fw-bold text-truncate text-capitalize">${order.city}</div>
                    </div>
                </div>
                <div class="col-6">
                    <div class="p-2 bg-secondary-subtle bg-opacity-10 border rounded-3 h-100">
                        <span class="detail-label mb-0" style="font-size: 0.7rem;">Kargo</span>
                        <div class="fw-bold text-truncate">${order.cargoProvider}</div>
                        <span class="detail-label mt-1.5 mb-0" style="font-size: 0.7rem;">Takip No</span>
                        <div class="fw-bold d-flex align-items-center gap-1.5">
                            <code class="text-truncate">${order.cargoTrackingNumber}</code>
                            ${order.cargoTrackingNumber !== 'Kargo Takip No Yok' ? `
                                <button class="btn btn-sm btn-link p-0 text-secondary" id="copyTrackingBtn" data-tracking="${order.cargoTrackingNumber}">
                                    <i class="bi bi-copy"></i>
                                </button>
                            ` : ''}
                        </div>
                    </div>
                </div>
            </div>

            <!-- Ürün Kalemleri -->
            <div class="text-start">
                <h6 class="fw-bold mb-2 d-flex align-items-center gap-1.5" style="font-size: 0.9rem;">
                    <i class="bi bi-box-seam text-primary" style="color: var(--brand-primary) !important;"></i>
                    Sipariş Kalemleri
                </h6>
                <div class="product-list-container" style="max-height: 280px; overflow-y: auto;">
                    ${linesHtml}
                </div>
            </div>
        `;

        // Kopyalama butonu tetikleyici
        const copyBtn = document.getElementById('copyTrackingBtn');
        if (copyBtn) {
            copyBtn.addEventListener('click', function(e) {
                e.preventDefault();
                const tracking = this.getAttribute('data-tracking');
                navigator.clipboard.writeText(tracking).then(() => {
                    showToast('success', 'Kargo takip numarası kopyalandı.');
                });
            });
        }
    }

    // İsim Maskeleme (KVKK)
    function maskName(name) {
        if (!name) return '-';
        return name.split(' ').map(word => {
            if (word.length <= 1) return word;
            return word.charAt(0) + '*'.repeat(word.length - 1);
        }).join(' ');
    }

    // 11. Toast Uyarıları
    function showToast(type, message) {
        const toastId = type === 'success' ? 'successToast' : 'errorToast';
        const msgId = type === 'success' ? 'successToastMessage' : 'errorToastMessage';
        
        const toastEl = document.getElementById(toastId);
        const msgEl = document.getElementById(msgId);
        
        if (toastEl && msgEl) {
            msgEl.innerText = message;
            const toast = new bootstrap.Toast(toastEl, { delay: 3500 });
            toast.show();
        }
    }

    // 12. Ekran Kilitleme / Uygulama Arka Plana Geçiş Takibi (Visibility Change)
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') {
            // Arka plana geçildiğinde kamera akışını durdur (kilit ekranında akışın kopmasını önler)
            if (isScanning) {
                stopScanning();
            }
        } else if (document.visibilityState === 'visible') {
            // Ön plana gelindiğinde, tarama ekranındaysak ve kamera ayarı açıksa yeniden başlat
            if (localStorage.getItem('scanner_enabled') === 'true' && !elements.scanScreen.classList.contains('d-none')) {
                const stopPromise = (scanner) ? stopScanning() : Promise.resolve();
                stopPromise.then(() => {
                    setTimeout(() => {
                        if (!isScanning) {
                            startScanning();
                        }
                    }, 300);
                });
            }
        }
    });

    // Service Worker Kaydı
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register('sw.js')
            .catch(err => console.error('SW Kayıt Hatası:', err));
    }
});
