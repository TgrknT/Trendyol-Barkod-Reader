# Trendyol Barkod Okuma ve Sipariş Doğrulama Sistemi

Depo çalışanlarının mobil veya masaüstü cihazlar üzerinden Trendyol kargo etiketlerindeki barkodları (Kargo Takip No, Sipariş No veya Paket ID) kamerayla taratarak sipariş kalemlerini (ürün adları, adetleri) ve durumlarını veritabanı gereksinimi duymadan anlık olarak doğrulamalarını sağlayan, yüksek performanslı ve minimalist bir **Tek Sayfa Web Uygulaması (SPA)**.

---

## 🚀 Bu Program Neleri Başarır?

*   **Anlık ve Donanım İvmeli Barkod Okuma:** Mobil tarayıcılarda donanım seviyesinde çalışan native tarama motorunu (`BarcodeDetector` API) destekler. 30 FPS analiz sıklığı ve genişletilmiş odak alanı (`qrbox`) sayesinde kameranın barkodu gördüğü milisaniyede taramayı tamamlar.
*   **Veritabanı Gerektirmeyen Mimari (Database-less):** Sunucu üzerinde hiçbir veritabanı kurulumu veya konfigürasyonu gerektirmez. Gücünü doğrudan Trendyol Seller API'den alır.
*   **Esnek Barkod Eşleştirme:** 
    *   **Kargo Takip Numarası** (14-16 haneli)
    *   **Paket ID** (10 haneli)
    *   **Sipariş Numarası** (11 haneli)
    Okutulduğunda veri tiplerindeki uyuşmazlıkları (Integer/String) otomatik olarak giderip eşleşen siparişi bulur.
*   **Akıllı Fallback (Yedek) Sorgu Mantığı:** Taranan sipariş son 14 günlük sipariş akışında (Stream) bulunamazsa, doğrudan Trendyol API'sine tekil sipariş sorgusu göndererek siparişin durumdan bağımsız olarak anında getirilmesini sağlar.
*   **Geniş Sipariş Durumu (Status) Desteği:** Trendyol API üzerindeki tüm sipariş statülerini algılar ve arayüzde renk kodlu badge'lerle gösterir:
    *   🟢 **Teslim Edildi (`Delivered`) / Kargoya Verildi (`Shipped`)**
    *   🟡 **Toplanıyor (`Picking`) / Faturalandırıldı (`Invoiced`)**
    *   🔵 **Hazırlanmayı Bekliyor (`Created`) / Onay Bekliyor (`Awaiting`)**
    *   🔴 **İptal Edildi (`Cancelled`) / Tedarik Edilemedi (`UnSupplied`) / İade Edildi (`Returned`) / Teslim Edilemedi (`UnDelivered`)**
    *   🔵 **Teslim Noktasında (`AtCollectionPoint`)**
*   **Sesli Bildirim Tonları (Web Audio API):** Başarılı barkod okumalarında depo gürültüsünde duyulabilecek net bir başarı bip sesi çalar. Herhangi bir harici ses dosyasına bağımlılığı yoktur, sesi tarayıcıda dinamik olarak sentezler.
*   **Katı CSP ve Çevrimdışı PWA Desteği:** Sunucu Content Security Policy (CSP) kurallarıyla tam uyumludur. Dış kaynaklardan (CDN) hiçbir CSS/JS çekmez, tüm bağımlılıklar yerel olarak barındırılır. Mobil cihazlara uygulama (PWA) olarak kurulabilir ve offline çalışabilir.
*   **Yerleşik API Hata Detayı (Debug Panel):** Trendyol API bağlantısında sorun yaşanması veya siparişin bulunamaması durumlarında, atılan cURL isteklerini ve Trendyol'dan dönen ham JSON yanıtlarını arayüzde gösteren kapatılabilir bir debug paneli sunar.

---

## 📁 Proje Yapısı

```text
brkdread/
├── api.php              # Trendyol API entegrasyonu, cURL istekleri ve mock veri katmanı
├── config.php           # CSP ayarları, HTTPS yönlendirmesi ve CSRF güvenlik denetimleri
├── index.php            # SPA ana arayüz şablonu (HTML5 & Bootstrap 5)
├── manifest.json        # PWA manifest dosyası
├── sw.js                # Çevrimdışı ve önbellek yönetimi (Service Worker)
├── .env                 # API anahtarları ve ortam ayarları
├── .env.example         # Çevre değişkenleri şablon dosyası
└── assets/
    ├── css/             # Çevrimdışı kullanılabilen Bootstrap ve ikon CSS dosyaları
    └── js/              # Çevrimdışı kullanılabilen Bootstrap ve html5-qrcode JS kütüphaneleri
```

---

## 🛠️ Kurulum ve Yapılandırma

1.  **Dosyaları Sunucuya Yükleyin:** Proje klasörünü PHP 8.0+ destekli herhangi bir Apache/Nginx web sunucusuna (veya paylaşımlı hostinge) yükleyin.
2.  **Güvenlik (HTTPS):** Mobil cihazlarda kameranın açılabilmesi için tarayıcılar **HTTPS** zorunlu tutmaktadır. Sunucunuzda SSL sertifikasının (örn. Let's Encrypt) aktif olduğundan emin olun. Sistem, yerel ağ (localhost) haricindeki tüm HTTP isteklerini otomatik olarak HTTPS'e yönlendirir.
3.  **Çevre Değişkenleri (`.env`):** Ana dizindeki `.env.example` dosyasının adını `.env` olarak değiştirin ve Trendyol Seller API kimlik bilgilerinizi tanımlayın:

```ini
# Trendyol Satıcı Bilgileri
TRENDYOL_SUPPLIER_ID=259373
TRENDYOL_API_KEY=Kendi_Trendyol_API_Anahtariniz
TRENDYOL_API_SECRET=Kendi_Trendyol_API_Sifreniz

# Çalışma Modu: 'mock' (Simülasyon), 'prod' (Canlı Trendyol API)
TRENDYOL_ENVIRONMENT=prod

# Önbellek Süresi (Saniye)
CACHE_DURATION=45
```

---

## 🧪 Test Etme (Simülasyon Modu)

Gerçek API anahtarlarınız olmadan sistemi denemek isterseniz `.env` dosyasındaki `TRENDYOL_ENVIRONMENT` değerini `mock` olarak ayarlayabilirsiniz. Bu modda sistem aşağıdaki hazır barkod/sipariş numaralarıyla çalışır:

*   **Toplanıyor (`Picking`) Durumu:** `7328190348234` veya `12345678`
*   **Oluşturuldu (`Created`) Durumu:** `9823019842130` veya `98765432`
*   **Kargoya Verildi (`Shipped`) Durumu:** `5566778899001` veya `55667788`
*   **Teslim Edildi (`Delivered`) Durumu:** `9988776655443` veya `99887766`
*   **İptal Edildi (`Cancelled`) Durumu:** `1122556677889` veya `11225566`

---

## 📄 Lisans

Bu proje [MIT Lisansı](LICENSE) altında lisanslanmıştır. Detaylar için `LICENSE` dosyasını inceleyebilirsiniz.
