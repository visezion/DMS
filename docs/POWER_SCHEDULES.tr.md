# Güç zamanlamaları

Laboratuvar PC'lerini ilk dersten önce uyandırın, seçtiğiniz hafta günlerinde son dersten sonra kapatın; oturum açmış birini asla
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
- **Meşgul**: nedeni belirtilerek dokunulmaz: odasında ders sürüyor (Derslikler), üzerinde bir bakım penceresi veya bakım çalıştırması etkin,
  bir güncelleme çalıştırması ya da imaj dağıtımı çalışıyor veya bir koruma yasak dönemi (örneğin sınav haftası) kapsıyor.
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

## Diğer özelliklerle ilişki

- *Yinelenen güç zamanlaması* ilke ön ayarı, biri çalışırken bile PC'leri sabit bir saatte kapatır. Güç zamanlamaları daha iyi bir yerine geçer.
  Ön ayar kullanılabilir kalır.
- Derslikler: çalışan dersi olan odadaki PC güç zamanlamasıyla asla kapatılmaz.
- Bakım zamanlamaları, güncelleme çalıştırmaları ve yasak dönemleri aynı şekilde gözetilir.
- `power_action` ve `wake_on_lan` için aracı desteği gerekir; aracıda zaten vardır.

## Testlerle kanıtlanmayanlar

Otomatik testler zamanlamayı, hedeflemeyi, güvenceleri, yükleri ve Wake-on-LAN planlamasını kapsar. Oturum açmış bir oturumun aracının reddetmesine yol
açtığını, kapatma uyarısının gösterildiğini, PC'nin kapandığını ve sihirli paketin bir PC'yi uyandırdığını (BIOS ve anahtar ayarları önemlidir) yalnızca
gerçek bir PC kanıtlar.
