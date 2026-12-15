# Güç zamanlamaları

PC'leri insanlar işe başlamadan önce uyandırın, seçtiğiniz hafta günlerinde gün bittiğinde kapatın; oturum açmış birini asla
yarıda kesmeyin. DMS ayrıca tasarruf edilen elektrik için dürüst bir tahmin gösterir.

Sayfa: **Cihazlar > Güç zamanlamaları** (`/admin/power-schedules`). İzinler: `power.view` (görüntüleme) ve `power.manage` (oluşturma, değiştirme,
açma, silme, şimdi çalıştırma).

## Zamanlama nedir

| Alan | Anlamı |
|---|---|
| Ad | Serbest metin, kuruluşta benzersiz. |
| Odalar (gruplar) ve tek tek PC'ler | Kapsadığı PC'ler. İki seçili grupta olan veya hem grupta hem tek başına seçilen PC bir kez sayılır. |
| Hafta günleri | ISO hafta günleri, Pazartesi-Pazar. **Hafta içi** ve **Her gün** düğmeleri olağan kümeleri işaretler. |
| Uyandırma saati | PC'leri uyandırmak için yerel saat (SS:DD). İsteğe bağlı. |
| Kapatma saati | Kapatmak için yerel saat (SS:DD). İsteğe bağlı. İkisinden en az biri zorunludur. |
| Saat dilimi | Varsayılan kuruluş saat dilimidir. Saatler bu dilimdeki duvar saati saatleridir ve yaz saati değişikliklerini izler. |
| Biri oturum açmışken PC'yi kapatma | Varsayılan olarak işaretlidir. İşareti kaldırmak ikinci bir açık onay ister: kişiler uyarıyı alır ve kapatmayla oturumları kapatılır. |
| Uyarı dakikası | 0 ile 30 arası (varsayılan 10). PC kapanmadan önce başındaki kişilere gösterilir. |
| Tatil günleri | Hiçbir şeyin (ne uyandırma ne kapatma) yapılmadığı tarihler (yıl-ay-gün). |

Zamanlama oluşturma veya değiştirme, açma ile **Kapatmayı şimdi çalıştır** ve **Şimdi uyandır** düğmeleri kendi parolanızı ister ve denetim
kaydına yazılır (`power.schedule.*`, `power.run.*`). Zamanlamayı kapatmak ve silmek parola istemez.

## Zamanlanan saatte ne olur

Zamanlayıcı her dakika `dms:power:tick` komutunu çalıştırır. Açık her zamanlama için bir işlem, yerel saati (seçili, tatil olmayan bir hafta
gününde) son 10 dakika içindeyse **zamanı gelmiştir**. Her işlem **bir kez** çalışır: çalışma benzersiz bir anahtarla (zamanlama, işlem, vade anı)
saklanır; böylece ikinci bir tick, yeniden başlatma veya iki sunucu işlemi tekrarlamaz. 10 dakikadan fazla geciken işlem (örneğin sunucu kapalıydı)
atlanır, saatlerce geç çalıştırılmaz. Zamanlamayı kaydetmek, açmak veya düzenlemek onu o andan itibaren yeniden kurar; geçmiş bir saat asla yakalanmaz.

### Kapatma

Zamanlamanın her PC'si için:

- **Çevrimdışı** (çevrimdışı eşiğinden uzun süredir görülmedi): yapılacak bir şey yok, "zaten kapalı" olarak kaydedilir.
- **Meşgul**: nedeni belirtilerek dokunulmaz: odasında bir oda oturumu sürüyor (Derslikler), üzerinde bir bakım penceresi veya bakım çalıştırması etkin,
  bir güncelleme çalıştırması ya da imaj dağıtımı çalışıyor veya bir koruma yasak dönemi kapsıyor.
- Aksi halde DMS normal `power` komutunu gönderir (eylem `shutdown`, köken `system`; diğer tüm komutlarla aynı denetim ve teslim yolu) ve
  `only_if_no_users` = oturum koruması seçiminiz, `force` = false, `delay_seconds` = oturum açmış kişiler korunuyorsa 60
  (PC komutu aldığında denetler; uzun bir uyarı yalnızca birinin oturum açabileceği aralığı uzatır), aksi halde uyarı dakikası x 60 ve "Bu PC 10 dakika içinde kapanacak
  (zamanlandı). Çalışmanızı kaydedin." gibi sade bir mesaj ekler.
- PC, komutu aldığında oturum açmış kullanıcı olup olmadığını kendisi denetler. Biri oturum açmışsa reddeder ve sonuç "Açık bırakıldı: biri
  oturum açmış" olarak kaydedilir. Denetim, uyarı süresinin sonunda değil komut geldiğinde yapılır.

### Uyandırma

Çevrimdışı her PC'ye bir `wake_on_lan` komutu gider. Zaten açık olan PC "zaten açık" olarak kaydedilir. Sihirli paketi aynı ağdaki başka bir
çevrimiçi PC gönderir. Böyle bir aktarıcısı olmayan PC için "O ağda uyandırma sinyalini iletecek PC yok." bildirilir. Ağ envanterini henüz
bildirmemiş PC için bu belirtilir.

Uyandırmada "Tamam", uyandırma sinyalinin gönderildiği anlamına gelir. DMS, PC kendini bildirene kadar PC'nin açıldığını göremez; BIOS'ta ve ağ
bağdaştırıcısında Wake-on-LAN açık olmalıdır.

### PC başına sonuç

Her çalışma PC başına bir satır tutar: tamam, PC bekleniyor, açık bırakıldı (oturum açık), dokunulmadı (meşgul), zaten kapalı, zaten açık veya
nedeni belirtilerek başarısız. Sonuçlar PC bildirdikçe gelir; tick çalışmayı 2 gün boyunca her dakika günceller. Çalışma başına sayılar: gönderilen,
atlanan (oturum açık), atlanan (meşgul), çevrimdışı, zaten açık, başarısız.

## Birden fazla zamanlamadaki PC

Her zamanlama kapsadığı PC'lere kendi saatinde işlem yapar. DMS bunları birleştirmez. Liste ve ayrıntı sayfası birden fazla kez kapsanan PC'leri
gösterir; böylece saatlerin çakışmadığını (örneğin biri PC'yi 07:30'da uyandırırken diğerinin 07:45'te kapatması) kontrol edebilirsiniz.

## Tahmini enerji tasarrufu

Liste sayfası **Tahmini enerji tasarrufu (son 30 gün): X kWh = Y para birimi** gösterir. Bu bir tahmindir, ölçüm değildir.

- PC'nin **onayladığı** her kapatma için PC, kapatmanın PC'de zamanının geldiği andan (kapatmayı zamanlanmış olarak bildirdiği an artı uyarı süresi)
  şunlardan en erken olanına kadar kapalı sayılır: PC'yi kapsayan bir zamanlamanın sonraki uyandırması, o andan sonra DMS'nin gördüğü ilk bağlantı
  (3 dakikadan fazla sonra; böylece iptal edilen kapatma tasarruf sağlamaz) ve 24 saat.
- Kapalı saat x **PC başına watt** = kWh. Varsayılan 60 W'tır; PC'lerinize uyan değeri girin. İsteğe bağlı **kWh fiyatı** ve serbest metin
  **para birimi etiketi** kWh'yi maliyete çevirir. Üçü de sizin varsayımlarınızdır.
- Kimsenin onaylamadığı kapatma (atlanan, başarısız, çevrimdışı) tasarruf sağlamaz. Henüz geçmemiş süre sayılmaz.
- Zamanlamayı silmek geçmişini de siler; tasarrufu 30 günlük rakamdan çıkar.

## PC'leri elle dokunmadan uyandırma (Wake-on-LAN hazırlığı)

DMS PC'leri yalnızca Wake-on-LAN ile uyandırır. Bunun çalışması için PC'de üç şey doğru olmalıdır: ağ kartı PC'yi uyandırabilir, Hızlı Başlangıç
kapalıdır ve Wake-on-LAN BIOS'ta açıktır. Zamanlama sayfasındaki **Uyandırmaya hazırlık** tablosu ve cihaz sayfasındaki panel, her PC'de bu
üçünden hangilerinin olduğunu gösterir. Ajan 1.15.0 gerekir; daha eski ajanlar "Ajan 1.15.0 veya daha yeni olmalı" olarak listelenir ve iş almaz.

| Düğme | Ne yapar | Parola |
|---|---|---|
| Denetle | PC'yi okur, hiçbir şeyi değiştirmez (`power_prepare` işi, `check` kipi). | Hayır |
| Hazırla | Kablolu ağ kartının PC'yi uyandırmasına izin verir (yalnızca magic packet), Hızlı Başlangıç'ı kapatır ve kutuyu işaretlerseniz BIOS'ta Wake-on-LAN'ı açar. Hızlı Başlangıç'ı zorla açan bir Grup İlkesi'ne uyulur ve bildirilir. | Evet |
| Geri al | Son Hazırla'nın kaydettiklerini geri koyar. | Evet |

- **BIOS (isteğe bağlı).** Dell, HP ve Lenovo iş PC'lerinde ajan üreticinin kendi WMI arayüzünü kullanır ve yalnızca Wake-on-LAN'ı ve onu engelleyen
  tek güç tasarrufu anahtarını (Dell Deep Sleep, HP S5 Maximum Power Savings) değiştirir. **Diğer tüm PC'lerde Wake-on-LAN'ın BIOS'ta bir kez elle
  açılması gerekir.** Hazırlık tablosu bunların hangileri olduğunu gösterir ("Emin değil: Wake-on-LAN'ı BIOS'ta elle açın"); DMS böyle bir PC'nin
  uyandırılabileceğini asla iddia etmez.
- **BIOS yönetici parolası.** Yalnızca BIOS'ta varsa: zamanlama sayfasında kaydedin (**BIOS yönetici parolası**, parolanızı ister). Uygulama anahtarıyla
  şifreli saklanır ve bir daha gösterilmez (yalnızca "ayarlı" veya "ayarlı değil" ve bir kaldırma düğmesi). Sunucudan yalnızca tek bir PC'nin kendi
  anahtarına mühürlenmiş olarak çıkar (`dms-bios-v1`: P-256 ECDH + HKDF-SHA256 + AES-256-GCM, bilgi `dms-bios-v1|anahtar kimliği|küçük harfli cihaz
  kimliği|bios`, `dms-backup-v1`'in ikizi). Her hazırlık sonucu PC'nin açık anahtarını taşır; DMS'in henüz denetlemediği PC, **Denetle** çalıştırılana
  kadar parola almaz. Parola sonuçtan sonra iş kaydında, denetim kayıtlarında, günlüklerde ve sayfalarda yoktur; denetim kaydı yalnızca
  `bios_password_used: yes/no` der.
- **Doğrulandı.** Wake-on-LAN yalnızca gerçek bir uyandırmadan sonra doğrulanmış gösterilir: PC, zamanlanmış bir uyandırma sinyalinden sonra bağlandı.

### Ağ başına bir aktarıcı

Magic packet'i aynı ağda açık bir PC göndermelidir. Bir kapatma bir ağdaki (DMS biliyorsa IPAM alt ağı, yoksa /24) çevrimiçi **tüm** DMS PC'lerini
kapatacaksa DMS zamanlamanın **bir** PC'sini açık tutur: önce cihaz sayfasında **Ağı için uyandırma aktarıcısı** olarak işaretlenen PC
(`power.manage` gerekir, denetlenir), yoksa en son görülen PC. Kaydı "Uyandırma aktarıcısı olarak açık bırakıldı" der. Başka bir PC zaten açık kalan ağ
aktarıcı gerektirmez. **Uyandırma aktarıcısı olarak her ağda bir PC'yi açık tut** seçeneğini yalnızca bunu sürekli açık bir PC yapıyorsa kapatın. Zamanlama
sayfası ağ başına aktarıcıyı veya "Aktarıcı yok: bu PC'lerin uyandırılması başarısız olacak." satırını gösterir. Tek PC'li bir ağda o PC açık kalır; çünkü
onu başka kimse uyandıramaz.

### Uyandırmanın kanıtı

Uyandırma saatinden itibaren sinyal gönderildikten sonra bağlanan PC **Uyandı** olarak kaydedilir ve hazırlığına doğrulama zamanı yazılır.
Uyandırma saatinden 30 dakika sonra hâlâ bağlanmamış PC, "BIOS'taki Wake-on-LAN ayarını, ağ kartı ayarını veya o ağda açık bir aktarıcı PC olup olmadığını
kontrol edin." ipucuyla **Uyanmadı** olarak kaydedilir.

### Kapatmadan sonra uyandırma

DMS'in kapatmasını onayladığı (`down_at`) ve son bağlanmasından sonra veya aynı anda olan PC, o bağlanma hâlâ çevrimdışı eşiği içinde olsa bile kapalıdır.
Bu düzeltmeden önce onaylı kapatmadan 7 dakika sonraki uyandırma "PC zaten açık" diye atlanıyordu. Bu PC'ler artık uyandırılır (komut `known_off` taşır).

## Diğer özelliklerle ilişki

- *Yinelenen güç zamanlaması* ilke ön ayarı, biri çalışırken bile PC'leri sabit bir saatte kapatır. Güç zamanlamaları daha iyi bir yerine geçer.
  Ön ayar kullanılabilir kalır.
- Derslikler: çalışan dersi olan odadaki PC güç zamanlamasıyla asla kapatılmaz.
- Bakım zamanlamaları, güncelleme çalıştırmaları ve yasak dönemleri aynı şekilde gözetilir.
- `power_action` ve `wake_on_lan` için ajan desteği gerekir; aracıda zaten vardır.

## Testlerle kanıtlanmayanlar

Otomatik testler zamanlamayı, hedeflemeyi, güvenceleri, yükleri ve Wake-on-LAN planlamasını kapsar. Oturum açmış bir oturumun ajanın reddetmesine yol
açtığını, kapatma uyarısının gösterildiğini, PC'nin kapandığını ve sihirli paketin bir PC'yi uyandırdığını (BIOS ve anahtar ayarları önemlidir) yalnızca
gerçek bir PC kanıtlar.
