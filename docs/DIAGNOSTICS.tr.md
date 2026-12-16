# Bu bilgisayarı tanıla

Cihaz sayfasında "Bu bilgisayar neden çalışmıyor?" bölümü ve **Bu bilgisayarı tanıla** düğmesi bulunur. DMS, sunucunun bilgisayar hakkında bildiklerine bakar ve bilgisayardan kendini denetlemesini ister; sonra neyin yanlış olduğunu sade sözlerle, en ciddi olan önce ve her biri için atılacak adımla listeler. Sorun yoksa bunu da söyler.

## Ne yapar

- Salt okunur `collect_diagnostics` aracı görevini sıraya koyar (aracı 1.14.0 veya yeni). Bilgisayar Windows ve aracı bilgilerini, diskleri, önemli hizmetleri, sunucuya bağlantıyı, son 24 saatin gruplanmış hata olaylarını ve aracının uyarı/hata satırlarını bildirir. Gizli bilgiler hem bilgisayarda hem sunucuda temizlenir. Bilgisayarda hiçbir şey değişmez.
- 1.14.0'dan eski aracısı olan veya çevrimdışı bir bilgisayar için de sunucunun kendi verilerinden hemen bir tanı üretilir; bilgisayar bölümünün neden eksik olduğu yazılır.
- Sayfa bekler ve kendiliğinden yenilenir. 3 dakika yanıt gelmezse sunucu bulguları gösterilir ve tanı zaman aşımına uğramış sayılır; geç gelen yanıt yine de tanıyı tamamlar.
- Bir bilgisayarın son 10 tanısı saklanır.

## Bulgular

Sunucu tarafı: bilgisayar çevrimdışı (15 dakika / 1 gün), aracı etkin sürümden eski, son 7 günde başarısız görevler (en sık nedenler), düşük disk alanı, bekleyen yeniden başlatma (Windows güncellemeleri, uygulama denetimi, koruma), koruma hataları, DMS programlarını engelleyen uygulama denetimi, yazıcı eşitleme hataları.

Bilgisayar tarafı: imza denetimi kapalı, iletilemeyen sonuçlar, sistem sürücüsünde yüzde 10 veya 5 GB'tan az boş alan, bekleyen yeniden başlatma, sunucuya DNS veya TCP hatası, duran hizmetler (yazdırma kullanılıyorsa Yazdırma Biriktiricisi, devre dışı Windows Update, DMS hizmetleri, saat, DNS, iş istasyonu, WMI) ve bilinen anlamlı olay grupları: SideBySide (Visual C++ çalışma zamanı eksik, uygun yıl belirtilir), Disk/Ntfs (disk sorunu), Hizmet Denetim Yöneticisi 7031/7034 (hizmet çökmesi), Uygulama Hatası 1000 (program çökmesi, program adı belirtilir), Kernel-Power 41. DMS veya .NET programlarından gelen Windows Uygulama günlüğü satırları ipucu olarak gösterilir.

Bulguların altında ham bölümler (hizmetler, diskler, olaylar, aracı günlüğü) katlı durur.

## Yetkiler

Görmek için `devices.read`, tanı istemek için `devices.diagnose` gerekir (süper yönetici rolüne verilir). Her istek denetim günlüğüne yazılır (`device.diagnose.requested`).

## Sınırlar

Rapor sunucuda doğrulanır: bilinmeyen anahtarlar atılır, listeler kısaltılır (40 olay, 60 hizmet, 50 günlük satırı), metinler 300 karaktere kesilir, sayılar sınırlanır. `dms.diagnostics.v1` olmayan rapor tanıyı başarısız yapar.
