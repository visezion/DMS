# Başlarken: önce ve sonra ne yapılır

[English](GETTING_STARTED.md)

Bu sayfa DMS içindeki kısa yoldur: kurulum sırası ve bir şey çalışmadığında bakma sırası. Aynı metin panelde **Belgeler** altında da vardır. Panelin **Başlarken** sayfası (menü, Genel Bakış) aşağıdaki her adımı sisteminizin gerçek durumundan canlı olarak denetler.

## Genel görünüm

Sunucuda panel, bir zamanlayıcı, bir kuyruk işçisi ve veritabanı bulunur. Yönetilen her bilgisayardaki ajan HTTPS üzerinden sunucuya bağlanır ve aldığı imzalı görevleri çalıştırır. Bir dizin (LDAP veya OpenLDAP), Samba AD ve bir yazdırma sunucusu isteğe bağlıdır.

![DMS nasıl çalışır: yöneticinin tarayıcısı, panel, zamanlayıcı, kuyruk işçisi ve veritabanıyla DMS sunucusu, bilgisayarlardaki ajanlar ve isteğe bağlı dizin, Samba AD ve yazdırma sunucusu](../backend/public/images/docs/how-dms-works.svg)

## Kurulum yolu

DMS dört bölümde kurulur. Bunları bu sırayla yapın. Düz çerçeveli kutular üretim için gereklidir, kesikli kutular isteğe bağlıdır. (Şemadaki yazılar İngilizcedir.)

![Dört bölümde 16 kurulum adımı, gerekli adımlar düz, isteğe bağlı adımlar kesikli](../backend/public/images/docs/setup-path.svg)

### 1. Bölüm. Sunucuyu güvenceye alın

| Adım | Gereklilik | Ayrıntı |
|---|---|---|
| Sunucu HTTPS kullanıyor | Gerekli | Belgeler sayfasında Sunucu modu; `sudo dmsctl mode production` |
| Hesabınız iki adımlı girişi kullanıyor | Gerekli | Kurulum sihirbazı (`/setup`) ilk yöneticiyi kimlik doğrulama uygulamasıyla oluşturur |
| İkinci bir yönetici var | Gerekli | Erişim, Kullanıcılar |
| Yedekler çalışıyor ve günceldir | Gerekli | [`BACKUP_AND_DR.md`](strategy/BACKUP_AND_DR.md) |
| Arka plan hizmetleri çalışıyor (zamanlayıcı ve kuyruk işçisi) | Gerekli | `sudo dmsctl status`; aşağıdaki hata ayıklama sırasına bakın |

### 2. Bölüm. Kuruluşunuzu bağlayın

| Adım | Gereklilik | Ayrıntı |
|---|---|---|
| Kuruluş adı ve saat dilimi | Gerekli | Ayarlar, Kuruluş |
| Kullanıcı dizininiz (LDAP, OpenLDAP veya SSO) bağlı | İsteğe bağlı | [`INTEGRATIONS_FRAMEWORK.md`](strategy/INTEGRATIONS_FRAMEWORK.md) |
| Windows etki alanı (Samba AD) bağlı | İsteğe bağlı | [`IDENTITY.md`](strategy/IDENTITY.md) |
| Uyarılar için e-posta (SMTP) | İsteğe bağlı | Ayarlar, Entegrasyonlar |

### 3. Bölüm. Bilgisayarları hazırlayın

| Adım | Gereklilik | Ayrıntı |
|---|---|---|
| Ajan yükleyicisi hazır | Gerekli | Ajan teslimi: Derle ve Kaydet, bir sürüm Etkin |
| İlk bilgisayar kayıtlı | Gerekli | Cihaz Kaydet: tek tıkla ajan kurulumu, bilgisayarda Yönetici olarak çalıştırın |
| Bilgisayarlar gruplarda | Gerekli | Gruplar |

### 4. Bölüm. Yazılım ve ayarları gönderin

| Adım | Gereklilik | Ayrıntı |
|---|---|---|
| Kurulacak yazılım | İsteğe bağlı | Yazılım Paketleri |
| Bir ilke atanmış | İsteğe bağlı | İlkeler, bir gruba atanır |
| Koruma motoru hazır (DMS kendisi derler) | İsteğe bağlı | Koruma (DMS Freeze) |
| Bir test bilgisayarında sağlık denetimi geçiyor | İsteğe bağlı | Ayarlar, Sağlık denetimi (sunucuyu ve her zaman açık bir bilgisayarı sınar; her gün çalışır) |
| Yazıcılar bilgisayarlara ulaşıyor | İsteğe bağlı | Yazdırma |

## Başlarken sayfası

![Beş numaralı işaretle Başlarken sayfası](../backend/public/images/docs/getting-started-page.svg)

1. **İlerleme.** Kaç gerekli ve isteğe bağlı adımın tamamlandığını gösterir.
2. **Üretime hazır.** Gerekli her adım tamamlandığında bir yönetici "Bu sistem üretime hazır" kutusunu işaretler. Denetim günlüğüne yazılır. Gerekli bir adım sonradan bozulursa sayfada "Hazırdı, şimdi ilgilenmek gerekiyor" görünür.
3. **Sonraki adım.** Tamamlanmamış ilk adım ve doğru sayfayı açan bir düğme. O sayfanın üstündeki bir çubuk sizi Başlarken sayfasına geri getirir.
4. **Bölümler ve adımlar.** Her adım, durumu, nasıl yapılacağı ve Yeniden denetle.
5. **Atla.** İhtiyacınız olmayan isteğe bağlı bir adım atlanabilir. Geri getirmek için Atlamayı geri al'ı kullanın.

İlk girişten sonra Genel Bakış'taki bir şerit sizi bu sayfaya yönlendirir. "Kurulumu şimdilik atla" şeridi yalnızca sizin için gizler; sayfa menüde kalır.

## Bir şey çalışmadığında: şu sırayla kontrol edin

Tamam olmayan ilk aşamada durun: onu düzeltmek çoğu zaman altındakilerin hepsini düzeltir.

Tek bir bilgisayar mı bozuk? Bilgisayarı açın ve önce **Bu bilgisayarı tanıla** düğmesine tıklayın. Bilgisayarı denetler ve neyin yanlış olduğunu en kötüden başlayarak, bir sonraki adımla listeler. Tüm sistemi sınamak için **Ayarlar, Sağlık denetimi** sayfasını çalıştırın.

![Altı hata ayıklama aşamasının akış şeması](../backend/public/images/docs/debug-path.svg)

1. **Sunucu ve arka plan hizmetleri.** Sunucuda `sudo dmsctl status` ve `sudo dmsctl logs` çalıştırın (tek bir günlük için hizmet adı ekleyin, örneğin `sudo dmsctl logs agent-backend`; `sudo dmsctl doctor` daha geniş bir kontrol yapar). Zamanlayıcı ve kuyruk işçisi bir kalp atışı yazar; biri durursa panelin üstünde "Gerekli hizmetler çalışmıyor" bildirimi görünür. `sudo dmsctl restart` ile yeniden başlatın.
2. **HTTPS, sertifika ve bilgisayarların kullandığı adres.** Ayarlar, Sertifikalar ve güven bölümünde sunucu sertifikasının adreslerini kurulum komutundaki adresle karşılaştırın. Ajan başka bir adres için yapılmış sertifikayı reddeder. Bilgisayar sunucuya TCP 443 üzerinden, çözebildiği bir adla ulaşabilmelidir.
3. **Bilgisayardaki ajan.** Cihazlar sayfası bilgisayarın Son Bağlantı bilgisini gösterir. Bilgisayarda Windows Olay Görüntüleyicisi, Windows Günlükleri, Uygulama bölümünde DMS ajan hizmetinin iletileri bulunur. Reddedilen bir kayıt belirteci `C:\ProgramData\DMS\Diagnostics\last-enrollment-error.txt` dosyasına yazılır. Sunucuda Ajan teslimi sayfasında **Bağlantı Testini Çalıştır** vardır.
4. **Görev.** Görevler, sonra görev: her bilgisayarın kendi çalıştırması, durumu, çıktısı ve son hatası vardır. İptal edilmiş veya süresi dolmuş görünen bir görev nedenini o son hatada açıklar.
5. **Modülün kendi sayfası.** Yazdırma sayfasındaki **Yazdırmayı kurun** kontrol listesi, **İmajlama hazırlık durumu**, **Koruma hazırlık durumu** ve Ayarlar, Entegrasyonlar altındaki her bağlantıda **Test** düğmesi.
6. **Denetim günlüğü.** Denetim günlükleri kimin neyi ne zaman değiştirdiğini gösterir. Düzenlenemez.

Daha fazlası: [İşletim kılavuzu](runbooks/operations.tr.md), [İşlev kılavuzu](FUNCTIONS_GUIDE.tr.md).
