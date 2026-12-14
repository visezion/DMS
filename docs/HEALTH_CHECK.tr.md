# Sağlık denetimi

Ayarlar altında DMS'nin öz sınaması (`/admin/health-check`, yetki `settings.manage`). İstenince ("Şimdi çalıştır"), günde bir kez (04:10) ve bir yükseltme fark edildikten iki dakika sonra kendiliğinden çalışır; böylece bozuk bir yükseltme kullanıcılar fark etmeden bulunur.

## Denetimler

Sunucu (salt okunur): veritabanı yanıt veriyor; bekleyen geçiş yok; zamanlayıcı ve kuyruk çalışanı kalp atışları taze; depolama klasörüne yazılabiliyor; gerçek imzalayıcıyla bir deneme komutu imzalanıp imza doğrulanıyor (anahtar bilgisi gösterilmez); etkin bir aracı sürümü var ve dosyası mevcut; etkin bir koruma motoru sürümü var (yoksa uyarı); yakın tarihli sağlam bir yedek var (yedek kapalı veya eskiyse uyarı); sunucu diskinde en az yüzde 10 boş alan var (`DMS_HEALTH_MIN_FREE_PERCENT`, uyarı).

Test bilgisayarı (yalnızca seçildiyse): bilgisayar son 10 dakikada sunucuyla iletişim kurdu; 5 dakika içinde bir `collect_diagnostics` görevine yanıt veriyor (çalıştırma "çalışıyor" kalır; bildirim alınca biter veya zaman aşımından sonra zamanlayıcı başarısız yapar); tanısında kritik bulgu yok (uyarılar için uyarı).

Günlük çalıştırma, test bilgisayarı kapalıyken başarısız olmaz: bir güç zamanlaması onu genellikle geceleri kapatır; bu yüzden o çalıştırma uyarı kaydeder ("Test bilgisayarı kapalıydı; bilgisayar bölümü atlandı") ve bilgisayar etkin bir güç zamanlamasının kapalı aralığındaysa (kapanışı ile sonraki uyandırma arasında) bunu söyler. Elle veya yükseltme sonrası çalıştırma, test bilgisayarı kapalıysa yine başarısız olur. Çok kuruluşlu kurulumda bir kuruluşun Şimdi çalıştır düğmesi yalnızca test bilgisayarı bölümünü çalıştırır ve durumu o kuruluşun görebildiği sonuçlardan hesaplanır.

Herhangi bir denetim başarısızsa çalıştırma `failed`, uyarı varsa `warning`, aksi halde `passed` olur. Son 100 çalıştırma saklanır; sayfa son 20'yi gösterir.

## Yükseltmeden sonra

Zamanlayıcı tikinin (`dms:health:tick`, her dakika) kurulu olanın parmak izini alır: erişilebiliyorsa VERSION dosyasındaki sürüm, veritabanı geçişlerinin sayısı ve en yeni adı, kopya varsa git işlemesi. Yeni parmak izi hatırlanır ve 2 dakika sonra her kuruluş için `upgrade` tetikleyicili bir çalıştırma başlar; değişiklik başına tam bir kez.

## Komut

`php artisan dms:health-check --trigger=manual|upgrade|daily` tüm kuruluşlar için çalıştırır; bir çalıştırma başarısızsa 1 ile çıkar.

## Genel Bakış ve kurulum

Genel Bakış, son biten çalıştırma başarısız olduysa veya uyardıysa dikkat öğesi, aksi halde sessiz bir "Sağlık denetimi geçti ..." satırı gösterir. Başlarken'de, test bilgisayarı seçilip son çalıştırma geçtiğinde tamamlanan isteğe bağlı bir adım vardır. Çalıştırmalar ve ayar değişiklikleri denetim günlüğüne yazılır (`health_check.run`, `health_check.settings.changed`). Çok kuruluşlu kurulumda sunucu denetimleri sunucu işletmecisine aittir; kuruluş yalnızca test bilgisayarı denetimlerini görür.
