# Yazılım kullanımı: hangi lisanslı programlar gerçekten kullanılıyor

[English](SOFTWARE_USAGE.md)

Üniversiteler SPSS, MATLAB, ArcGIS veya Adobe gibi programlar için lisans başına ödeme yapar. **Yazılım kullanımı** (menü: Yazılım ve güncellemeler) bunlardan hangilerinin kaç PC'de ve ne kadar süreyle kullanıldığını gösterir; böylece ihtiyacınız olmayan lisansları azaltabilirsiniz. DMS hiçbir şeyi kaldırmaz: yalnızca sayıları gösterir.

## Neler toplanır

Ajan (sürüm 1.14.0 veya daha yeni) dakikada bir, oturum açılmış oturumlarda çalışan programlara bakar. Her program dosyası için PC ve gün başına dakika ve başlatma sayar. Toplamları yaklaşık saatte bir `POST /api/v1/device/usage-report` adresine gönderir (diğer cihaz uç noktaları gibi cihaz kimlik doğrulamalı, imzalı istekler, hız sınırlı).

- Kullanıcı adı, komut satırı, pencere başlığı yok. Yalnızca: PC, gün, program yolu, dosyanın sürüm bilgisinden ürün ve yayıncı, dakika, başlatma.
- Windows klasöründeki programlar, DMS ajanının kendisi ve yolu okunamayan işlemler dahil edilmez.
- Değerler PC'nin yerel gününün birikimli toplamlarıdır. Sunucu aynı PC, gün ve yol için satırı değiştirir (yol büyük/küçük harf gözetmeden karşılaştırılır).
- Sunucu şunları reddeder (422): 7 günden fazla, günde 300 programdan fazla, 30 günden eski veya 1 günden fazla ilerideki bir gün, 0 ile 1440 dışında dakika, 0 ile 100000 dışında başlatma.
- Kullanım 400 gün saklanır. `dms:software-usage:prune` her gün daha eski satırları siler.

Eski ajanlı PC'ler hiçbir şey bildirmez. Sayfa bunu belirtir ve böyle bir PC'yi hiçbir zaman "yüklü ama kullanılmıyor" olarak listelemez.

## Lisanslı programlar

**Yazılım kullanımını görüntüle** izni (`software_usage.view`) sayfaları ve CSV dışa aktarmayı açar. **Yazılım kullanımını yönet** izni (`software_usage.manage`) lisanslı programları ekler, değiştirir, siler ve para birimi etiketini ayarlar. Süper yöneticiler ikisine de sahiptir.

Bir lisanslı program şunlara sahiptir:

- **Ad** (benzersiz).
- **Program dosya adları**: bir veya daha fazla, örneğin `stats.exe`. Büyük/küçük harf önemli değildir. Yapıştırılan yoldan yalnızca dosya adı alınır.
- **Yol metni** (isteğe bağlı): dosyayı yalnızca klasör yolu bu metni içeriyorsa say.
- **Yüklü yazılım adı** (isteğe bağlı): Windows'un programı listelediği adın bir parçası (yazılım envanterinden). Kurulumları saymak için gereklidir.
- **Sahip olunan lisans** ve **lisans başına maliyet** (ikisi de isteğe bağlı) ile notlar. Para birimi, Lisanslı programlar sayfasında bir kez belirlediğiniz serbest bir metin etiketidir; DMS hiçbirini varsaymaz.

**Tüm programlar** sekmesi en çok kullanılan programları listeler (dosya, ürün, yayıncı, PC, saat, başlatma). **Lisanslı program olarak izle**, dosya adı ve ürün doldurulmuş formu açar.

## Sayılar

Seçilen dönem için (bugün biten son 30, 90 veya 365 gün):

| Sütun | Anlamı |
|---|---|
| Kullanıldığı yer | Programın dönem içinde en az bir dakika çalıştığı (veya başlatıldığı) PC'ler |
| Toplam saat | Tüm PC'lerin tüm dakikalarının 60'a bölümü |
| Bir günde en çok PC | Programı tek bir günde kullanan en çok PC sayısı |
| Yüklü olduğu yer | Yazılım envanteri, yüklü yazılım adını içeren bir ad listeleyen PC'ler. Ad girilmemişse veya hiçbir PC'nin envanteri yoksa **Bilinmeyen** |
| Yüklü ama kullanılmayan | Yüklü, kullanım bildiriyor, ama dönem içinde kullanmadı. Kurulumlar bilinmiyorsa **Bilinmeyen** |
| Önerilen lisans sayısı | Bir günde en çok PC; yalnızca bazı PC'ler bildirim yapıyorsa kayıtlı PC / bildirim yapan PC oranıyla yukarı ölçeklenir ve yukarı yuvarlanır; hiçbir PC bildirmiyorsa "Yeterli veri yok" |
| Olası tasarruf | (sahip olunan lisans eksi önerilen lisans) çarpı lisans başına maliyet; lisans ve maliyet girilmişse ve lisans öneriden fazlaysa |

Önerilen lisans sayısı bir ipucudur, söz değildir. Dönemin yalnızca bir gününde kullanılan program o gün için sayılır; bir lisansı azaltmadan önce dönem başı yoğunluklarını kontrol edin. Program sayfası ayrıca basit çubuklarla günlük PC ve saati, onu kullanan PC'leri ve yüklü olup kullanmayan PC'leri gösterir (her biri PC sayfasına bağlanır).

**CSV dışa aktar**, seçilen dönem için lisanslı programlar tablosunu indirir.

PC sayfasında en çok saati olan on programı gösteren **Burada kullanılan programlar (son 30 gün)** paneli vardır (`software_usage.view` gerekir).
