# İşletim Kılavuzu

Yeni kurulum mu? Panoda **Başlarken** sayfasını açın (Genel bakış altında): her kurulum adımını canlı denetler. Aynı yol ve hata ayıklama sırası [docs/GETTING_STARTED.tr.md](../GETTING_STARTED.tr.md) dosyasındadır.

## Günlük kontroller
- Kuyruk derinliği ve işçi (worker) sağlığı.
- Cihazların çevrimiçi/çevrimdışı değişimleri.
- Başarısız iş çalıştırmaları ve en sık görülen hata kodları.
- Uç Nokta Zekâsı veri tazeliği:
  - `Health -> Data Freshness`: `stale_*` ve `missing_*` sayılarının düşük kaldığını doğrulayın.
  - `Risk -> Risk Freshness`: son risk güncellemesinin hedef süre içinde olduğunu doğrulayın.
  - Bulgular "2 hafta önce güncellendi" gösteriyorsa, bunun o uç noktanın son telemetri/yoklama zamanıyla eşleştiğini doğrulayın.
- Saat doğruluğu:
  - DMS'nin gösterdiği ve zamanladığı saat dilimi **Ayarlar, Kuruluş, Saat dilimi** (`org.timezone`) alanıdır; başlangıçta `backend/.env` içindeki `APP_TIMEZONE` değerinin yerine geçer. Değiştirdikten sonra kuyruk işçilerini ve zamanlayıcıyı yeniden başlatın.
  - `php artisan tinker --execute="echo now()->toIso8601String();"` kullanılan saat farkını gösterir.
  - Sunucu saatinin/NTP'nin eşitlendiğini doğrulayın.

## Uç Nokta Zekâsı veri tazeliği hedefinin aşılması
Sağlık/risk verisi tazeliği `DMS_INTELLIGENCE_FRESHNESS_STALE_MINUTES` değerini aştığında bunu kullanın.

1. İşçilerin zekâ kuyruğunu da kapsadığını doğrulayın:
   - `backend/scripts/runtime/queue-worker.sh`
   - Kuyruk listesi `default` ve `health_compute` değerlerini içermelidir.
2. Dağıtım hattının çalıştığını doğrulayın:
   - Son cihaz yoklamalarına (check-in) bakın.
   - `BuildDeviceIntelligenceJob` kuyruğa alma/işleme hızlarına bakın.
3. Uç nokta telemetrisinin hâlâ geldiğini doğrulayın:
   - Etkilenen uç noktalar için `Endpoint Intelligence -> Telemetry Detail`.
4. Yalnızca eskidiği için gürültü yaratan bulguları kontrol edin:
   - Yeni telemetri gelmediyse bulgular eski `last_seen_at` değeriyle açık kalabilir.
5. Kademeli olarak toparlayın:
   - Kuyruk işçilerini yeniden çalıştırın.
   - Bir pilot cihazda telemetri toplamayı/yoklamayı zorlayın.
   - Geniş ölçekte yeniden başlatmadan önce tazelik kartlarının eski durumdan güncel duruma geçtiğini doğrulayın.

## Olay: paket dağıtım hatalarında ani artış
1. Yeni kurulum işlerini duraklatın.
2. Paket özetini (hash) ve kaynak URI bütünlüğünü inceleyin.
3. winget kaynağının sağlığını ve uç nokta DNS/TLS durumunu doğrulayın.
4. Doğrulamadan sonra kademeli dağıtıma devam edin.

## Olay: şüpheli komut tekrarı/kurcalama
1. Komut dağıtımını genel olarak kapatın.
2. İmzalama anahtarlarını döndürün ve yeni anahtar kümesini yayımlayın.
3. Ajanların bir sonraki yoklamada anahtar kümesini yenilemesini zorlayın.
4. Etkilenen cihaz kimliklerini ve komut kimliklerini inceleyin.

## Yedekleme ve geri yükleme tatbikatı
1. Yedek oluşturun:
   - `powershell -ExecutionPolicy Bypass -File backend/scripts/backup.ps1`
2. Hazırlık (staging) ortamına geri yükleyin:
   - `powershell -ExecutionPolicy Bypass -File backend/scripts/restore.ps1 -BackupZip <path-to-zip>`
3. `audit_logs` satır özet zincirinde bütünlük kontrollerini çalıştırın.
4. API okuma yolunu ve en son iş/uyumluluk verilerini doğrulayın.

## Acil durdurma anahtarı
- `Overview -> Operations Controls -> Pause all command dispatch` yolunu kullanın.
- Ajanlar kalp atışı/raporlamayı sürdürür ancak yeni komut almaz.

## Yeniden deneme ve bekleme süresi
- `Overview -> Operations Controls` içinde yapılandırın:
  - `Max retries`
  - `Base backoff (seconds)`
- Cihaz sayfası, bekleyen yeniden denemeleri ve başarısız çalıştırmaları izlemek için `Retry/PFail` değerini gösterir.

## Anahtar döndürme
1. `Overview -> Rotate Signing Key` yoluna tıklayın.
2. Yeni anahtarın `GET /api/v1/device/keyset` çıktısında göründüğünü doğrulayın.
3. `Replay Rejects` ölçümünde anormallik olup olmadığını izleyin.

## Filo ilkesini en az kesintiyle uygulama
Amaç: geniş çaplı uç nokta aksamasına yol açmadan bir ilkeyi tüm ajanlara uygulamak.

### 1) Ön kontroller (dağıtımdan önce geçmeli)
1. `Devices`:
   - Hedef cihazların yakın zamanda çevrimiçi olduğunu doğrulayın.
   - `Agent` ve `Build` değerlerinin dağıtım kapsamında tutarlı olduğunu doğrulayın.
2. `Overview -> Operations Controls`:
   - `Pause all command dispatch` KAPALI olmalıdır.
   - Yeniden deneme değerleri ayarlanmış olmalıdır (`Max retries`, `Base backoff`).
3. `Jobs` / `Device Detail`:
   - `E_SIG_INVALID` hatasında veya tekrarlanan `failed` çalıştırmalarında süregelen bir artış olmamalıdır.
4. Saat doğruluğu:
   - Uygulama saat dilimi beklendiği gibi olmalı ve sunucu saati doğru olmalıdır.

### 2) Dağıtım gruplarını oluşturun
1. `Groups` sayfasını açın.
2. Şu grupları oluşturun/doğrulayın:
   - `Policy-Pilot` (5-10 temsili cihaz)
   - `Policy-Wave1` (%25-30)
   - `Policy-Wave2` (kalan uç noktalar)
3. Her cihazın tam olarak bir dağıtım dalgası grubunda olduğundan emin olun.

### 3) İlkeyi oluşturun ve sürümü yayımlayın
1. `Policies` sayfasını açın.
2. İlke oluşturun (veya mevcut bir ilkeyi yeniden kullanın).
3. Yeni sürümü yayımlayın:
   - Hazır ayar (preset) veya özel kural JSON'u kullanın.
   - Geri alma sürümünü (ters ayarlar) hazır tutun.
4. İlkeyi bir anda `all` hedefine atamayın; `Policy-Pilot` ile başlayın.

### 4) Pilot dağıtım
1. İlke sürümünün `Assignments` bölümünde `target_type=group`, `target_id=Policy-Pilot` ekleyin.
2. `queue job now` seçeneğini açık tutun.
3. En az bir ajan yoklama döngüsü artı yeniden denemeler kadar bekleyin.
4. `Jobs` ve `Device Detail` içinde doğrulayın:
   - Kritik hata yok.
   - Uyumluluk eğilimi iyileşiyor.
   - Pilot cihazlarda hizmeti etkileyen davranış yok.

### 5) Pilot sonrası devam/durma kararı
Yalnızca aşağıdakilerin hepsi doğruysa ilerleyin:
1. Sistemik imza veya aktarım hatası yok.
2. Hata oranı düşük ve açıklanabilir.
3. Pilot uç noktalar kullanılabilir durumda kalıyor.

Karar olumsuzsa:
1. Acil durdurma anahtarını etkinleştirin (`Overview -> Pause all command dispatch`).
2. Sorunlu atamayı kaldırın veya duraklatın.
3. Geri alma ilke sürümünü pilota yayımlayın/atayın.
4. Yeniden test edin ve yalnızca sonuçlar kararlı olduktan sonra devam edin.

### 6) Dalga dağıtımı
1. Aynı ilke sürümünü `Policy-Wave1` grubuna atayın.
2. Durum kararlı olana kadar izleyin.
3. `Policy-Wave2` grubuna atayın.
4. İzlemeyi sürdürün:
   - başarısız çalıştırma sayısı
   - yeniden deneme birikimi
   - uyumluluk durumu

### 7) Tamamlanma ölçütleri
Dağıtım şu durumda tamamlanmıştır:
1. Tüm dağıtım gruplarında hedeflenen ilke sürümüne atama vardır.
2. Yeni `apply_policy` çalıştırmaları sistemik hata olmadan son durumlarına ulaşır.
3. Uç nokta kullanılabilirliği etkilenmez.
4. Uyumluluk verileri beklenen duruma yakınsar.

### 8) Acil geri alma yordamı
1. Acil durdurma anahtarını AÇIN.
2. Geri alma ilke sürümünü yayımlayın/atayın.
3. Etkilenen gruplar için uygulama işlerini kuyruğa alın.
4. Pilot alt kümede toparlanmayı doğrulayın.
5. Acil durdurma anahtarını KAPATIN ve kademeli toparlamaya devam edin.

## İş İstasyonu Koruması (DMS Freeze)
Sayfalar: kenar çubuğundaki **İş İstasyonu Koruması** (`/admin/protection`). İzinler: `protection.view`, `.operate`, `.manage`, `.recovery`, `.releases`.

### Kurulum kontrolleri
1. `php artisan migrate` çalıştırılmıştır (modül tablolarını ve beş izni ekler; süper yönetici bunları alır). Dağıtım betikleri `php artisan migrate --force` çalıştırır.
2. Laravel zamanlayıcısı çalışıyor: bir cron işi veya Görev Zamanlayıcı kaydı her dakika `php artisan schedule:run` çalıştırır. Bu olmadan hiçbir bakım penceresi açılmaz. Belirti: Bakım zamanlamaları sayfasında bir zamanlama "gecikmiş: zamanlayıcı çalışıyor mu?" gösterir ve çalıştırmalar `window_missed` ile biter. Docker yığınında bir `scheduler` kapsayıcısı vardır; supervisor şablonu `deploy/supervisor/dms-scheduler.conf` `php artisan schedule:work` çalıştırır.
3. Koruma ayarları -> Artifact base URL, istemci bilgisayarların ulaşabildiği bir adrestir. localhost'a işaret eden bağlantı reddedilir ve motor kurulumu veya paket görevi `public_base_url_unreachable` ile başarısız olur.
4. Modülü işleten roller doğru slug'lara sahiptir. Sayfalar kullanıcının kullanamayacağı denetimleri gizler; zorlanan istek 403 ile reddedilir.
5. Ön yüz varlıkları bu sürüm için derlenmiştir: `backend/` içinde `npm ci` ve `npm run build`. `deploy/scripts/docker-deploy.sh` bunları her zaman derler; `deploy/scripts/deploy.sh` yalnızca `ENABLE_ASSET_BUILD=1` ile derler (varsayılan 0). Güncel derleme olmadan İş İstasyonu Koruması sayfalarında stiller eksik olabilir.
6. `FREEZE_DIR` (Docker dağıtımları) ana bilgisayardaki `freeze/` kaynaklarına işaret eder. Varsayılan `${APP_BASE}/repo/freeze`, `/var/www/freeze` altına salt okunur bağlanır. Ajan projesi `freeze/src/Dms.Freeze.Client` yolunu kullanır; bu yüzden ajan derlemesi (Ajan Dağıtımı) buna ihtiyaç duyar ve yanlışsa `docker-deploy.sh` "FREEZE_DIR does not exist on host" veya "DMS Freeze client project file missing" iletisiyle durur. Docker dışında `backend/scripts/build-agent.ps1` için `-FreezeRoot <path>` veya `build-agent.sh` için `--freeze-root <path>` verin (varsayılan, `agent` klasörünün yanındaki `freeze` klasörüdür).
7. Cihazlardaki ajanlar korumayı tanıyan bir sürümdür: Ajan Dağıtımı'nda yeni bir ajan sürümü derleyip etkinleştirin, ardından güncellemeyi gönderin. Eski bir ajan `protection` raporu göndermez ve Bilinmiyor olarak görünür.

### Durumu okuma
Bir cihazın durumu yalnızca motorunun bildirdiğinden gelir: **Korumalı** yalnızca motor geçerli oturumda korumayı doğruladıysa; **Çevrimdışı**, cihaz çevrimdışı eşiği (varsayılan 15 dakika) içinde yoklama yapmadıysa, en son ne bildirdiğine bakılmaksızın; **Bilinmiyor**, hiç rapor vermediyse. Eski UWF ilke uyumluluğu hiçbir zaman kullanılmaz.

### Güvenli değişiklikler
- Korumalı bir cihazda yapılan değişiklikler yeniden başlatmada silinir. Yazılımı bir bakım penceresi içinde kurun ve güncelleyin (Bakım zamanlamaları veya "Bakımı şimdi başlat"). Bir sonuç değişikliğin silineceğini söylediğinde Görev Detayı uyarır.
- Çözen, yeniden başlatan, kapatan, oturumu kapatan, bakım çalıştıran veya motoru kaldıran her işlem, cihaz sayısını tam olarak gösteren bir gözden geçirmeden geçer. Bakım ve motor kaldırma için gerekçe gerekir.
- Motor kaldırma, DMS Native Protection kurma/kaldırma, bakım değişikliklerini silme ve acil kurtarma kodları, işlemi yapan yöneticiden kendi parolasını ister (`confirm_password`; gözden geçirme sayfası ve API istek gövdesi). Parola doğruysa işlem hemen çalışır; yanlış parola hiçbir şeyi değiştirmez. Her iki sonuç da denetlenir (`protection.<action>.confirmed` / `.denied`). Artık ikinci kişi kuralı ve `protection.approvals.require_distinct_approver` ayarı yoktur. Otomatik yardımcının istekleri, bir yönetici bunları parolasıyla onaylayana kadar Kurtarma yönetimi'nde bekler (24 saat sonra sona erer); zaten bekleyen onayları isteyen kişi de onaylayabilir.
- Bir koruma işi Görevler sayfasından asla yeniden çalıştırılmaz: Görev Detayı ve Görevler listesi böyle bir iş için Yeniden çalıştır düğmesi göstermez ve sunucu isteği reddeder. Bir işlemi yinelemek için, izni ve onayı geçerli olduğu İş İstasyonu Koruması sayfasından yeniden başlatın.
- Geçerli oturum korumalıyken bir motor kurulamaz veya yükseltilemez (`state_conflict`): cihazı çözün, kurun, yeniden dondurun ("Motor yükseltme ve geri alma" bölümüne bakın).
- Bir bakım son tarihi geçtiğinde motor, cihazı sonraki açılış için önceki moduna döndürür ve yeniden başlatma ister: varsayılan olarak biri oturum açmışken istemeyi sürdürür, kimse kalmayınca 120 saniyelik geri sayımla yeniden başlatma başlatır. Yeniden başlatma döngüsü koruması bunu bırakabilir. Ajanın başlattığı yeniden başlatmalar ve kapatmalar en az 10 saniye bekler.
- Bir cihaz aynı anda yalnızca bir yazılım işi veya bakım görevi çalıştırır. İkinci bir yazılım işi geçici hata alır ve yeniden denenir.
- Bakımı cihazlardan uzak tutmak için bir kısıtlama dönemi (örneğin yoğun bir hafta) kullanın; pencere açılırken ve dağıtım sırasında yeniden denetlenir.
- PC sayfasında DMS Native Protection kurulumu (deneysel): motoru olan ama UWF'si olmayan bir Windows Pro bilgisayar "DMS Yerel Koruma için hazır" der (henüz korunmuyor, hâlâ Dikkat gerekiyor altında sayılır). Kurulum sürerken sayfa yüzdeyi, aşamayı sade sözcüklerle, bilgisayarın en son ne zaman bildirdiğini ve ne kadar süredir çalıştığını gösterir; 15 dakika bildirim gelmezse bir not çıkar. Dönüştürme, Windows'un şu an kullandığı alanın yaklaşık 1,7 katı boş alan ister, çünkü özgün Windows saklanır (Windows iki kez saklanır). DMS trafiğini taşıyan bir VPN bağdaştırıcısı uyarı çıkarır: her korumalı yeniden başlatmadan sonra, biri oturum açıp VPN'i bağlayana kadar bilgisayar çevrimdışı kalır.
- Motoru çalışmadığı halde Korumalı bildiren bir bilgisayar (`engine_reachable` false veya donmuş bir oturumda `boot.next_child_ready` false) Hata olarak saklanır ve gösterilir, Dikkat gerekiyor altında sayılır ve "Koruma motoru çalışmıyor: bir sonraki yeniden başlatma temiz başlamayabilir." yazar. Çözüm: bilgisayarı yeniden başlatın; sürerse Bu bilgisayarı tanıla'yı çalıştırın.
- Yeniden kaydet, bilgisayarın kimliğini iptal eder: ajan kurulum komutu bilgisayarda yönetici olarak yeniden çalıştırılana kadar bilgisayar yönetilmez. Onay penceresi bunu söyler.
- Şimdiye kadar gerçek donanımda denenen: bir Windows 11 Pro bilgisayarda dönüştürerek kurulum; korumalı başladı. Henüz denenmeyen: orada dondurma, bakım, kurtarma önyüklemesi ve kaldırma ile Görüntüden kurulum.

### Motor yükseltme ve geri alma
1. Motor ve sürücü sürümleri: `freeze\scripts\build-release.ps1` çıktısındaki zip ile "Motor sürümü kaydet" (sürüm, kanal, platform `windows-x64`). Sunucu SHA-256 özetini ve boyutu hesaplar. Etkinleştirin. Bir pilot grupla başlayın.
2. **Önce çözün.** Cihazın geçerli oturumu korumalıyken motor kurulumu `state_conflict` ile reddedilir, çünkü kurulum sonraki yeniden başlatmada silinirdi. Her cihaz için: "Şimdi çöz (şimdi yeniden başlat)", Korumasız bildirene kadar bekleyin, "Motor dağıt" çalıştırın (Korumalı Cihazlar veya sürümde "Dağıtımı gözden geçir"), ardından yeniden dondurun. Bakım penceresi içinde yükseltme sunulmaz.
3. "Aynı sürümün zaten çalıştığı yerlere de kur" işaretlenmedikçe o sürümde olan cihazlar atlanır (`already_current`).
4. **Geri alma.** Eski sürümü dağıtın ve "Eski sürüme geri almaya izin ver" (`allow_downgrade`) seçeneğini işaretleyin. Bu olmadan daha yeni motordaki cihazlar `downgrade_not_allowed` ile atlanır ve işi yine de alan cihaz bunu reddeder (`state_conflict`). Kullanımdan kaldırılmış bir sürüm dağıtılamaz: önce yeniden etkinleştirin.
5. Sonucu toplu işlem sayfasında ve cihaz sayfasında kontrol edin: `install_failed`, `download_failed`, `artifact_hash_mismatch` ve `verification_failed`, `freeze/docs/INSTALLATION_GUIDE.md` 8. bölümde listelenmiştir. Motorun verileri (kimlik, kurtarma anahtarı, yerel parola, durum) yükseltmeden etkilenmez.

### Olay: bir cihazın kurtarma anahtarı yok
Belirti: bir kurtarma kodu isteği `recovery_key_unavailable` yanıtı verir veya Kurtarma yönetimi'ndeki "Anahtarsız kurulan" karosu sıfırın üzerindedir.
1. Cihaz sayfasını açın. `internal_error` kodlu bir uyarı ("The recovery key was withheld because the DMS server address is not https"), ajanın anahtarı tuttuğu anlamına gelir: sunucu adresi başka bir bilgisayara düz `http` ile gidiyor.
2. Adresi düzeltin: ajanların kullandığı adres için `https` kullanın. Yalnızca https kullanamayan kapalı bir ağda, cihazda sistem ortam değişkeni olarak `DMS_ALLOW_INSECURE_RECOVERY_KEY=true` ayarlayın ve DMS ajan hizmetini yeniden başlatın. Motor, sunucu onaylayana kadar anahtarı tutar; böylece anahtar, düzeltmeden sonraki ilk yoklamayla ulaşır.
3. Motor kurulduğundan beri yoklama yapmamış bir cihaz anahtarını henüz iletmemiştir: ilk raporunu bekleyin.
4. `recovery_key_unreadable`, saklanan anahtarın, saklandığından beri uygulama anahtarı değiştiği için çözülemediği anlamına gelir. Önceki uygulama anahtarını geri yükleyin. O zamana kadar bu cihazlar için kod hesaplanamaz.
5. Bir cihazın, anahtarı gelmeden kurtarılması gerekiyorsa `freeze/docs/RECOVERY_GUIDE.md` içindeki R3'ü (yerel yönetici) kullanın.

### Olay: sunucu bir cihazın yeni kurtarma anahtarını reddetti
Belirti: Koruma olayları bir cihaz için kritik bir `recovery_key_refused` gösterir (ayrıntılar: reddedilen anahtarın `key_id` değeri ve `stored_key_id`) veya motor, sunucunun hesapladığı bir kurtarma kodunu reddeder.
Anlamı: motor, sunucunun sakladığından farklı bir anahtar iletti ve istek cihazın anahtarıyla imzalanmamıştı. Sunucu saklanan anahtarı korur, yenisini onaylamaz (motor her raporda sunmaya devam eder), olayı reddedilen her anahtar kimliği için bir kez kaydeder ve raporun geri kalanını uygular. İmzalı bir istekteki farklı anahtar, saklananın yerini hiçbir işlem gerekmeden alır (`recovery_key_rotated`, bir uyarı).
1. Anahtarın neden değiştiğini bulun. Olağan nedenler: motor verileri silinerek yeniden kuruldu (`uninstall-engine.ps1 -RemoveData`) veya motor sırrını koruyamayıp yenisini oluşturdu (motor olayı `recovery_secret_regenerated`). Sahte bir yoklama da aynı görünür.
2. Cihazla ilgilenen kişiye motorun yeniden kurulup kurulmadığını sorun. Kimse kurmadıysa anahtarı unutmayın: tanılama verilerini toplayın, cihazı şüpheli sayın ve Laravel günlüğünde "Legacy unsigned device request accepted" uyarısını arayın (cihaz kimliğini ve kaynak adresi belirtir).
3. Değişiklik beklenen bir şeyse cihaz sayfasını açın, Kurtarma kodu panelinde "Saklanan anahtarı unut" öğesini açın, bir gerekçe girin (5 ile 500 karakter) ve onaylayın. `protection.recovery` izni gerekir ve denetlenir (`protection.recovery_key.forgotten`, gerekçeyle birlikte). API çağrısı `POST /api/v1/protection/devices/{deviceId}/recovery-key/forget` olur. Panel yalnızca bir `recovery_key_refused` olayından sonra görünür ve sunucu işlemi yalnızca o zaman kabul eder (aksi halde `409 no_refused_recovery_key`): motor, sunucu onaylayana kadar anahtarı gönderir; bu yüzden motorun zaten ilettiği bir anahtar geri gelmezdi.
4. Bunu cihaz çevrimiçiyken yapın. Sonraki raporu, motorun hâlâ sunduğu anahtarı ilk anahtar olarak saklar. O zamana kadar kod üretilemez (`recovery_key_unavailable`). Cihaz sayfasının yeni anahtar kimliğini gösterdiğini kontrol edin.
5. Uzun vadede: `DMS_DEVICE_REQUEST_AUTH_MODE=required_for_all` ayarlanmadan önce her cihazın geçerli, kayıtlı bir imzalama anahtarı olmalıdır (`freeze/docs/INSTALLATION_GUIDE.md` 5. adım). Güncel ajan, kayıt sırasında kaydettiği anahtarla imzalar; doğrulanan her istek anahtarı yeniler ve anahtar yalnızca bir yıl istek gelmezse sona erer (`freeze/docs/KNOWN_LIMITATIONS.md` içinde F-18). Anahtarı sona ermiş bir cihaz (günlük nedeni `signing_key_expired`), `php artisan dms:device-keys:renew <device id>` anahtara bir yıl daha verene kadar hiç imzalamamış gibi ele alınır (`device.signing_key.renewed` olarak denetlenir).

### Olay: bir cihaz `state_not_durable` bildiriyor
Anlamı: cihaz geçerli oturumda korumalıdır ve motorun kendi dizinlerinden biri (`C:\ProgramData\DMS\Freeze\state`, `events`, `logs`, `secrets`) bu oturumda yazma filtresinden hariç tutulmamıştır. Motorun oraya yazdıkları sonraki yeniden başlatmada silinirdi. Cihaz Hata gösterir (kritik rapor hatası). Motor kurtarma kodlarını `state_conflict` ile reddeder (kod harcanmaz), eksik hariç tutmaları sonraki açılış için kuyruğa alır ve bu sırada durum dosyalarını yazma filtresi üzerinden kaydeder. Ajan durum klasörü hariç tutulmamış korumalı bir cihazda bakım penceresi de açılmaz.
1. Neden: genellikle zaten korumalı olan bir cihazda motor kurulması veya yapılandırmanın değiştirilmesi. Yazma filtresi hariç tutmaları yalnızca yeniden başlatmadan sonra etkili olur.
2. Cihazı bir kez yeniden başlatın (Korumalı Cihazlar, "Yeniden başlat"), ardından "Durumu yenile". Hata, hariç tutmalar kuyruğa alındıktan sonraki ilk yeniden başlatmada temizlenir.
3. Geri gelirse "Tanılama verilerini topla" çalıştırın ve `state_durability` ile `engine_exclusions` denetimlerini, `state_not_durable` ve `engine_exclusions_queued` olaylarını okuyun. `C:\ProgramData\DMS\Freeze` klasörünü silmeyin.
4. Hata giderilene kadar cihaz için kurtarma kodu vermeyin.

### Olay: bir cihaz konsolunun dışında kaldı
1. Cihazı Korumalı Cihazlar'da (veya Kurtarma yönetimi'nde) açın ve kurtarma kodu formunu kullanın. Cihazdaki kişi ekrandaki 9 haneli meydan okumayı (challenge) okur.
2. 10 haneli yanıt yanıt sayfasında bir kez gösterilir; saklanmaz. Sayfayı yenilemeyin. Kaybolursa yeni bir meydan okuma isteyin.
3. Saklanan kurtarma anahtarı olmayan bir cihaz kod alamaz; motor anahtarını kurulumdan sonraki ilk raporuyla iletir.
4. Denetim: Kurtarma yönetimi, kimin, neden istediğini ve meydan okumanın son üç hanesini listeler. Kodlar ve sırlar asla saklanmaz veya günlüğe yazılmaz.
5. Motor, sunucunun hesapladığı bir kodu reddederse ve motor yakın zamanda yeniden kurulduysa sunucu hâlâ eski anahtarı tutuyor olabilir: bkz. "Olay: sunucu bir cihazın yeni kurtarma anahtarını reddetti". Reddedilen her kod başarısız deneme sayılır (beş deneme kod girişini 15 dakika kilitler).

### Olay: yeniden kurulan bir bilgisayar hiç görünmüyor (401 `unknown_device`)

- Başka bir DMS sunucusuna kayıtlı olmuş bir bilgisayar (eski `C:\ProgramData\DMS\device-id.txt` ya da makine değişkeni `DMS_DEVICE_ID`) 401 `unknown_device` alır. Aracıyı yeni bir kayıt belirteciyle yeniden kurun: aracı 1.15.2 ve sonrası eski kimliği bırakır ve yeniden kaydolur. Daha eski aracılarda önce hizmeti durdurun, `device-id.txt` dosyasını silin ve makine değişkeni `DMS_DEVICE_ID`’yi temizleyin.

### Olay: komutlar cihazlara ulaşmıyor
- Teslim için cihazın yoklama yapması gerekir (ajan yaklaşık dakikada bir yoklar). Çevrimdışı bir cihaz, komut sona erene kadar (Koruma ayarları, varsayılan 60 dakika) döndüğünde komutu alır.
- Acil durdurma anahtarı (`jobs.kill_switch`), yoklamanın komut dağıtmasını ve bakım zamanlayıcısının dağıtım yapmasını durdurur.
- Aynı cihaz için daha yeni bir mod veya yapılandırma komutu, teslim edilmemiş eski olanın yerini alır (`superseded`).
- Komut sonuçları ve hata kodları cihaz sayfasında (Komut geçmişi) ve toplu işlem sayfasında bulunur.

### Bilinen sınırlar
- Yerel çekirdek sürücüsü, test sanal makineleri için bir geçiş (pass-through) prototipidir (`freeze/driver/README.md`): hiçbir şeyi korumaz ve sıradan bilgisayarlarda yüklenen bir sürüm Microsoft imzası gerektirir (EV sertifikası ve Hardware Dev Center hesabı). Yalnızca motor sürümleri vardır. Cihazlar, Windows Enterprise, Education veya IoT Enterprise gerektiren Windows Unified Write Filter ile korunur.
- Güncel motor derlemesi `thawed_locked`, `audit_only`, bakım sırasında kullanıcıları kilitlemeyi ve boş olmayan kalıcı alanları reddeder; sayfalar bunları devre dışı gösterir veya bunu belirtir.
- Henüz hiçbir şey fiziksel bir Windows makinesinde doğrulanmadı: bir pilot grupla başlayın. Sayfalara yalnızca tek bir tarayıcı motorunda, başsız (headless) Edge'de bakıldı (`freeze/docs/TEST_RESULTS.md` bölüm 5.5); stillerinin varlık derlemesine girmesi için güncellemeden sonra `npm run build` çalıştırın.
- Tepsi uygulaması ve standart kullanıcılar için durum ekranı yoktur. Bağımsız bir motor kurtarma sırrını dışa aktaramaz.
- Tam liste: `freeze/docs/KNOWN_LIMITATIONS.md`.

## Ajan bütünlüğü: yük özeti, imzalı geri yükleme bildirimleri, sonuç giden kutusu

Ne değişti (ajan 1.8.x ve 2026-12-13 sertleştirmesi; ayrıntılar `docs/strategy/AGENT_HARDENING.md`, bulgular 11 ile 13):

- Her komutun yük özeti (payload hash) artık zorunludur. `DMS_ALLOW_UNHASHED_PAYLOADS=true` (makine değişkeni) yalnızca laboratuvar için bir muafiyettir; hizmet her başlangıçta kritik bir ileti günlüğe yazar ve cihaz yoklama tanılamasında `payload_hash_enforced=false` bildirir. Bunu üretimdeki bir cihazda asla ayarlamayın.
- Cihazdaki ayrıcalıklı dosyalar yalnızca sunucu imzalı bir kapsayıcıysa çalıştırılır. `Restore\persistent-restore.json` ve `pending-restore.json`, `reboot_restore_mode` ilke kuralı tarafından yazılır ve her başlangıçta yeniden doğrulanır (imza, yük özeti, cihaz, yaş). Düz dosyalar reddedilir.
- Teslim edilemeyen iş sonuçları `%ProgramData%\DMS\Security\result-outbox` içinde (makine için şifreli) bekler ve sunucuya yeniden ulaşılabildiğinde sırayla gönderilir.

### Olay: bir geri yükleme bildirimi reddedildi
1. Cihaz `restore_last_apply_status = refused` gösterir (Cihazlar, çalışma zamanı tanılaması) ve ajan olay günlüğünde "Refused N startup restore manifest(s)" bulunur. `Restore\last-apply.json`, `runs[].error_code` içinde dosya başına nedeni listeler: `E_UNSIGNED` (düz dosya veya hasarlı kapsayıcı), `E_SIG_INVALID` (düzenlenmiş veya henüz kök imzalı anahtar kümesi önbelleğe alınmamış), `E_WRONG_DEVICE` (dosya başka bir bilgisayardan kopyalanmış veya cihaz kimliği okunamıyor), `E_EXPIRED` (`DMS_RESTORE_MANIFEST_MAX_AGE_HOURS` değerinden eski, varsayılan 720), `E_PAYLOAD_HASH`.
2. Dosyadan hiçbir şey çalıştırılmadı. Dosyayı elle yeniden oluşturmayın. `reboot_restore_mode` kuralını içeren ilkeyi cihaza yeniden uygulayın (İlkeler, şimdi kuyruğa al): ajan yeni bir imzalı kapsayıcı yazar ve sonraki başlangıç onu uygular.
3. İlk kurulumdan hemen sonra `E_SIG_INVALID`, genellikle cihazın henüz kök imzalı bir anahtar kümesi almadığı anlamına gelir; ilk başarılı yoklamadan sonra düzelir.

### Olay: kesintiden sonra sonuçlar eksik veya geç
1. Cihazda `%ProgramData%\DMS\Security\result-outbox\outbox-state.json` içinde `DroppedTotal`, `RejectedTotal` ve `ReplayedTotal` bulunur; yoklama tanılaması `result_outbox_pending` ve `result_outbox_dropped_total` taşır.
2. Bekleyen sonuçlar her yoklamada, 15 sn'den başlayıp 30 dakikaya kadar ikiye katlanan bir bekleme süresiyle yeniden denenir. 72 saatten eski sonuçlar veya 500 kayıt ya da 32 MB üzerindekiler en eskiden başlayarak atılır (`DMS_OUTBOX_MAX_AGE_HOURS`, `DMS_OUTBOX_MAX_ENTRIES`, `DMS_OUTBOX_MAX_MB` ile ayarlanır); atılan bir sonuç, sunucunun o komutu eskisi gibi yeniden kuyruğa alacağı anlamına gelir.
3. Yinelenen bir sonuç zararsızdır: sunucu `duplicate: true` yanıtı verir ve hiçbir şeyi değiştirmez (aynı `idempotency_key`).

### Otonom düzeltme (`DMS_AUTONOMOUS_REMEDIATION`)
Varsayılan olarak kapalıdır. Açık olsa bile yalnızca `autonomous-remediation.json` içinde saklanan, sunucu imzalı bir `autonomous_remediation_rules` komutundaki kuralları çalıştırır; sunucuda bu komut için henüz bir yayımlayıcı yoktur, bu yüzden bugün hiçbir şey yapmaz. Düz bir JSON dosyası reddedilir ("Autonomous remediation rules refused" olarak günlüğe yazılır).

## Kuyrukta kalan veya iptal edilmiş/süresi dolmuş görünen işler
- `php artisan dms:jobs:housekeeping` her 15 dakikada bir çalışır (zamanlayıcı gerekir). Neyi kapattığını görmek için elle çalıştırın.
- `last_error` değeri "cancelled: the device was deleted" veya "the job was cancelled" olan **İptal edildi**: yapılacak bir şey yok; hâlâ gerekiyorsa başka bir cihazda yeniden çalıştırın.
- **Süresi doldu**, "not picked up by the device before the job expired": bilgisayar tüm pencere boyunca çevrimdışıydı. Çevrimiçi olduğunda yeniden çalıştırın.
- **Süresi doldu**, "no result from the device within N hours": ajan işi aldı ve hiç yanıt vermedi (ajan yeniden kuruldu, bilgisayar yeniden yapıldı, çökme). Bilgisayardaki ajanı kontrol edin (`DMSAgent` hizmeti çalışıyor, verileri `C:\ProgramData\DMS` altında), ardından yeniden çalıştırın. `jobs.stale_running_hours` değerini (1 ile 720) yalnızca gerçek bir iş türü 24 saatten uzun sürüyorsa artırın.
- Bekleyen çalıştırmasıyla uzun süre kuyrukta kalan bir iş: bilgisayar çevrimdışıdır veya iş acil durdurma anahtarı açıktır.

## Group Policy (Samba AD)
### Kurulum kontrolleri
- Samba AD entegrasyonu etkin ve sağlığı yeşil; Grup İlkesi, Etki alanı bağlantısı sayfasında kanal, güvenilir bir ana makine anahtarı (ssh) ve "Kurulum" tamamlandı bilgisi görünür.
- Docker: `docker compose exec app samba-tool --version` çalışır ve DC adı kapsayıcının içinde çözümlenir; DC'ye giden TCP 389 ve 445 portları açıktır.
- Windows DMS sunucusu: kanal `ssh`, Samba araçlarının bulunduğu bir Linux ana makinesine (bir DC olabilir), sudo yetkisi olmayan normal bir kullanıcıyla bağlanır.

### Olay: Grup İlkesi sayfalarında "değişiklikler kullanılamıyor"
- Başlıktaki uyarıyı okuyun: Administrator oturumu eksik (Kurulum'u yeniden çalıştırın), ana makine anahtarı güvenilir değil veya değişmiş (güvenmeden önce yeniden okuyun ve ana makinedeki `ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub` çıktısıyla karşılaştırın) ya da samba-tool eksik.
- Sunucu yeniden kurulmadan değişen bir ana makine anahtarı güvenlik olayıdır: açıklanana kadar güvenmeyin.
- "Değişiklikler kilitli": kurulum Administrator parolasını saklamaz (oturum başına kilit açma). Parolayı uyarı başlığına yazın; yalnızca sizin oturumunuzda `DMS_GPO_UNLOCK_MINUTES` (15) süre geçerlidir. "Etki alanı denetleyicisi bu parolayı reddetti": parola yanlış veya hesap AD'de kilitlenmiş. Başarısız kilit açma denemeleri `gpo.unlock.failed` olarak denetlenir; aynı kişiden art arda gelenlere bakmaya değer.
- İmajlama bir bilgisayarı etki alanına yeniden katamıyor ve "kilitli" diyor: kurulum Administrator parolasını saklamaz; yeniden katılma bir kişi olmadan çalışır, bu yüzden saklanmış parolaya ihtiyaç duyar.
- Mevcut bir kurulumda Administrator parolasını saklamayı bırakmak için: Etki alanı bağlantısı, Administrator parolası, FORGET yazın. Yeniden saklamak için Kurulum'u Grup İlkesi işaretli ve "Parolayı saklama" işaretsiz olarak çalıştırın.

### Olay: oluşturma veya ayar kaydetme "erişim reddedildi" ile başarısız oluyor
- Saklanan oturum yerleşik Administrator (RID 500) değil. Samba 4.19 GPO dosyalarını yalnızca bu hesap için yazar. Kurulum'u onunla yeniden çalıştırın.
- Başarısız bir oluşturma DMS tarafından temizlenir (adı olmayan yarım oluşturulmuş GPO da); sonuç için Geçmiş'e bakın.

### Olay: bir GPO bilgisayarda uygulanmıyor
- Cihaz Ayrıntısı'nda Grup İlkesini şimdi yenile düğmesine basın, sonra raporu açın: reddedilen bir GPO nedenini gösterir (güvenlik filtresi, WMI filtresi, devre dışı GPO veya bağlantı, erişilemez, boş).
- Bilgisayarın GPO'nun bağlı olduğu OU içinde olduğunu kontrol edin (Grup İlkesi, Organizasyon: OU'yu açın, bilgisayarın listelendiğini ve GPO'nun Buradaki bilgisayarlara uygulananlar altında olduğunu görün) ve GPO'nun bilgisayar veya kullanıcı bölümünün açık olduğunu doğrulayın.
- Dondurulmuş bir bilgisayar, bir bakım penceresinde çalışmadıysa yenilemeyi bir sonraki yeniden başlatmada unutur.
- Rapor başarısız oluyor: bilgisayar etki alanına katılmamış veya ajan 1.7.9'dan eski.

### Silinen bir GPO'yu kurtarma
- Her silme işleminden önce `samba-tool gpo backup` çalışır; yol Geçmiş'te yazar (samba-tool ana makinesinde, ssh için SSH kullanıcısının `~/dms-gpo-backups/` klasöründe). O ana makinede `samba-tool gpo restore` ile geri yükleyin.

## İmajlama (golden image)
Durum: pilot. Kitaplık, yeniden imajlama, yakalama, USB kitleri ve grup imajları hazırdır; Windows imajları > Hazırlık, gerçek bilgisayarlarda hâlâ kanıtlanmamış olanları gösterir.

### Kurulum kontrolleri
- Disk alanı: her imaj sürümü `storage/app/imaging/` içinde 4 ile 15 GB arasında bir WIM'dir; yükleme sürerken aynı boyutta ek alan gerekir. En büyük imajın en az iki katı kadar boş alan bırakın.
- Zamanlayıcı her dakika `dms:imaging:process` çalıştırır; o (veya bir kuyruk işçisi) olmadan yüklemeler "denetleniyor" durumunda kalır.
- Docker: nginx `storage/app/imaging` klasörünü salt okunur bağlar ve `.env` içinde `DMS_IMAGING_X_ACCEL_PREFIX=/protected-imaging/` bulunur; böylece imaj indirmeleri bir PHP işçisini meşgul etmez. Çıplak sunucuda nginx: `deploy/nginx/dms.conf` içindeki `/protected-imaging/` bölümü ve aynı `.env` satırı. `wimlib-imagex --version` uygulama kapsayıcısında çalışır (DMS'nin imajların genelleştirilmiş durumunu okumasını sağlar).
- En az 65 MB'lık PHP istek gövdeleri (`post_max_size`); aksi halde yüklemeler otomatik olarak daha küçük parçalar kullanır.
- Zamanlayıcı her beş dakikada bir `dms:imaging:tick` çalıştırır (zamanlanmış yeniden imajlamalar, takılma tespiti, grup imajı değiştirmeleri).
- Yeniden imajlama her bilgisayarda şunları gerektirir: ajan 1.8.0+ ve koruma motoru 0.7.0+ (önce her iki sürümü de etkinleştirin), mimarisi için etkin bir önyükleme ortamı, C: üzerinde BitLocker kapalı. Etki alanına katılmış bir bilgisayar için ayrıca samba-tool'a erişilebilen Samba AD entegrasyonu gerekir (Ayarlar > Samba AD; aynı kanal `net offlinejoin provision` komutunu çalıştırır).
- `APP_URL` bilgisayarların eriştiği adres olmalıdır: indirme bağlantıları ve kişiselleştirmedeki ajan paketi bağlantısı ondan üretilir. Laboratuvar dışında HTTPS kullanın (Hazırlık bunu denetler).

### Bir bilgisayarı yeniden imajlamadan önce
- Anlık görüntü alın (sanal makine) veya C: üzerinde gerekli hiçbir şey olmadığından emin olun: C: üzerindeki her şey değiştirilir; diğer birimlere dokunulmaz.
- Önce yeni sürümü pilot olarak dağıtın. Dağıtım sayfasını izleyin: kuyrukta -> hazırlanıyor (indirme, yavaş bağlantılarda bir saat sürebilir) -> hazırlandı -> kuruluyor -> kuruldu (WinPE'ye yeniden başlatıldı) -> tamam (bilgisayar yeniden kayıt oldu).

### Olay: yeniden imajlama başarısız oldu veya takıldı
- "Kuruldu"dan önce başarısız: bilgisayarda hiçbir şey değişmedi. Hata dağıtım sayfasında yazar (indirme, özet, disk alanı, motor içe aktarma). Düzeltip yeniden dağıtın.
- Takıldı (kuruldu ve `imaging.stall_hours` süresince sessiz, varsayılan 6): bilgisayara gidin.
  - WinPE ekranında veya başarısız bir uygulamadan sonra, çalıştırıcı kendiliğinden WinPE'ye yeniden başlar (kurtarma girdisini varsayılan yaptı); günlükleri ana makine biriminde `\DMSRecovery\logs` içindedir (WinPE'de genellikle `C:` veya `D:`).
  - Windows başladı ama kayıt olmadı: `C:\DMSRecovery\logs\bootstrap.log` dosyasını ve `DMS\Bootstrap` zamanlanmış görevini kontrol edin (her 15 dakikada bir yeniden dener; 24 saat sonra yanıt dosyasını ve sırlarını kaldırır ve durur). Yeniden bağlama belirteci `imaging.rebind_token_hours` (72) süresince geçerlidir; sonrasında bilgisayarı normal bir belirteçle elle kayıt edin (yeni bir cihaz kaydı olur).
  - Windows başladı ama etki alanında değil: çevrimdışı katılma verisi kurulum sırasında kullanılır; `C:\Windows\Panther\UnattendGC\setupact.log` dosyasını ve `djoin` olaylarını kontrol edin. Bilgisayar hesabı yeniden kullanılır, hiç silinmez; bu yüzden aynı adla sonradan yapılan normal bir katılma gruplarını korur.
- İptal, bilgisayar WinPE'ye yeniden başlayana kadar çalışır (kuyrukta ile kuruldu arasındaki durumlar). Kuruldu durumundaki bilgisayara geri çekilmesi söylenir; onaylayana kadar belirteci geçerli kalır, böylece yine de imajlanırsa geri dönebilir. Yeniden başlatmadan sonra sonucu bekleyin.
- Bilgisayarda kontrol ettiğiniz takılmış, kayıt olmuş veya yüklenen bir dağıtım: sayfasındaki **Kapat** düğmesine basın. O zamana kadar bilgisayar yeniden imajlanamaz.
- Bilgisayarı çok uzun süre kapalı kalan dağıtımlar kendiliğinden başarısız olur (indirme 3 gün içinde başlamadı, 12 saat içinde kurulmadı); bilgisayarda hiçbir şey değişmez. Bilgisayar çevrimiçi olunca yeniden dağıtın.
- İlk adımlar ve sunucu sorunları (zamanlayıcı, disk alanı, HTTPS): Windows imajları sayfasındaki **Kurulum kontrol listesi** nelerin eksik olduğunu gösterir.
- Geri alma: önceki onaylı sürümü aynı şekilde dağıtın.

### Olay: bir yakalama başarısız oldu
- "sysprep başarısız": genellikle yalnızca bir kullanıcı için kurulmuş bir Mağaza uygulaması. Referans bilgisayarda `C:\Windows\System32\Sysprep\Panther\setuperr.log` dosyasını okuyun, o uygulamayı kullanıcı için kaldırın (`Remove-AppxPackage`) ve yeniden yakalayın. Başarısızlıkta yakalama betiği ajanı kendiliğinden yeniden kurar (aynı cihaz kaydı) ve hata dağıtımda görünür; günlüğü `\DMSRecovery\logs\capture-prep.log` dosyasıdır. Ajan geri gelmediyse `\DMSRecovery\prep\bootstrap\imaging-bootstrap.ps1` dosyasını yönetici olarak çalıştırın veya ajanı yeniden kurun.
- Yakalama hiç yüklenmiyor: WinPE yakalamasından sonra bilgisayar genelleştirilmiş Windows'una yeniden başlar, yeniden kayıt olur ve WIM'i `\DMSRecovery\images` içinden yükler. Dağıtım sayfası yükleme ilerlemesini gösterir; yüklemeler yeniden başlatmadan sonra devam eder.
- Uygulama Denetimi kilidi olan bir bilgisayar: yakalamadan önce o bilgisayar için kilidi kapatın (yakalama betiği ajan gittikten sonra PowerShell çalıştırır).

### Golden image içinde mühürlü ajan
- İmajlar başka araçlarla (veya bir bilgisayar üreticisi tarafından) da dağıtılıyorsa kullanın: imajdan yapılan her bilgisayar kendiliğinden kayıt olur. Windows imajları > Mühürlü ajan: bir profil oluşturun (grup, kaç bilgisayar, ne kadar süre) ve belirteci parola gibi saklayın.
- Yeni referans bilgisayar: ajan paketini açın ve gösterilen komutları çalıştırın (`windows-service-install.ps1 -Sealed -SealTokenFile ... -ApiBaseUrl ...`). Kayıtlı referans bilgisayar: "Referans bilgisayarı mühürle" (ajan 1.8.1+); kaydı rapor vermeyi bırakır. Veya DMS ile "Mühürlü ajanı koru" seçeneğiyle yakalayın.
- Referans bilgisayarda kontrol: `& 'C:\Program Files\DMS Agent\Dms.Agent.Service.exe' seal-status` çıktısı `sealed_agent: true, will_enrol: false` göstermelidir. Sonra `sysprep /generalize /oobe /shutdown` çalıştırın ve yakalayın.
- İmajdan yapılan bir bilgisayar görünmüyor: üzerinde `seal-status` nedenini söyler (kurulum sürerken veya sysprep çalışmadıysa `will_enrol` false olur: sysprep'siz bir klon bilerek hiç kayıt olmaz). `C:\ProgramData\DMS\Diagnostics\last-enrollment-error.txt` reddedilen bir belirteci gösterir (süresi dolmuş, tükenmiş, iptal edilmiş).
- Bir imaj sızarsa profili iptal edin; zaten kayıtlı bilgisayarlar çalışmaya devam eder. Referans bilgisayardaki mührü geri almak için: `Dms.Agent.Service.exe unseal` (sonra yeni bir cihaz olarak kayıt olur).
- DMS ile mühürlü imajla yeniden imajlama, bilgisayarlarda motor 0.7.1+ gerektirir. USB kitleri: önyükleme ortamını motor 0.7.1+ ile yeniden oluşturun (`dmsfreeze recovery build-winpe`); aksi halde mühürlü ajan bilgisayarı kit yerine profili üzerinden kayıt edebilir.

### USB kitleri
- Windows ADK ve WinPE eklentisi olan bir yönetici bilgisayarında oluşturun: `dms-kit.json` dosyasını (Windows imajları > USB kitleri > Yapılandırmayı indir) ve `New-DmsImagingKit.ps1` dosyasını indirin, sonra yönetici olarak `-Config dms-kit.json -DiskNumber <USB disk>` ile çalıştırın (belleği silmeden önce disk numarasını yeniden yazmanızı ister). Betik her indirmeyi SHA-256 ile doğrular.
- `dms-kit.json` bir kit belirteci içerir: parola gibi saklayın, bir bellek kaybolursa kiti iptal edin. Yapılandırmanın her indirilişi yeni bir belirteç üretir (eskisi çalışmaz).
- Bellek yalnızca iç diskleri sunar (USB diskleri hiç sunmaz). Kitte "gözetimsiz silme" açık değilse veya bilgisayarda tam olarak bir iç disk yoksa disk numarasını ve ERASE sözcüğünü sorar. Yeni bilgisayar adını kalıptan alır, kitin grubuna kayıt olur ve etki alanına katılma açıksa kayıttan sonra etki alanına katılır (`domain_join_odj`).

### Olay: bir yükleme durdu
- Yükleyici kendiliğinden yeniden dener (aralıklarla 8 kez), sonra Devam et gösterir. Tarayıcıyı kapattıktan sonra imaj sayfasını açın, aynı dosyayı seçin ve Yükle'ye basın: sunucunun kaldığı yerden devam eder.
- 48 saat boyunca ilerleme olmayan yüklemeler silinir (`imaging.abandon_after_hours`).
- Çok büyük dosyalar veya yavaş bağlantılar için dosyayı sunucudaki `storage/app/imaging/incoming/` klasörüne kopyalayın ve "Sunucuda zaten bulunan bir dosyayı kaydet" seçeneğini kullanın.

### Olay: bir dosya denetimlerden geçemedi
- Neden henüz kullanılmayan dosyalar listesinde gösterilir. Yaygın olanlar: WIM değil (bir ESD `dism /Export-Image /SourceImageFile:install.esd /SourceIndex:N /DestinationImageFile:install.wim /Compress:max` ile dışa aktarılmalıdır), bölünmüş bir WIM (.swm), WinPE olmayan bir boot.wim, .inf dosyası içermeyen bir sürücü zip'i.
- 10 dakikadan uzun süre "denetleniyor" durumunda kalan dosya: `php artisan dms:imaging:process` çalıştırın ve çıktısını okuyun.

### Olay: bir sürüm onaylanamıyor
- "Genelleştirildiği bilinmiyor": sunucuda wimlib yok veya imajda `State.ini` yok. Sürümde ne olduğunu doğrulayın (Microsoft kurulum ortamları genelleştirilmiştir; çalışan bir bilgisayarın kopyası değildir). Çalışan bir bilgisayarın kopyasını başka bilgisayarlar için asla onaylamayın: etki alanı kimliğini paylaşırlar.

## Bir bilgisayarı DMS'den ve etki alanından kaldırma
Cihaz sayfası, Tehlikeli Bölge, "DMS'den ve etki alanından kaldır" (izin `devices.decommission`). Bir bilgisayar kuruluştan ayrıldığında veya tedarikçiye geri döndüğünde kullanın.
### Başlamadan önce
- Bilgisayar açık ve son 15 dakika içinde yoklama yapmış.
- Saklanan parolası olan yönetilen bir yerel yöneticisi var (Dizin, Yerel yönetici parolaları). Etki alanından ayrıldıktan sonra yalnızca yerel bir hesap oturum açabilir; son parola o sayfada görüntülenebilir kalır.
- DMS Yerel Koruma veya koruma motoru varsa `protection.manage` / `protection.recovery` iznine sahipsiniz. Yerel Korumayı kaldırmak bilgisayarı özgün Windows'una yeniden başlatır ve son temel durumdan beri yalnızca korumalı disk içinde saklanan verileri kaybettirir: gerekenleri önce kopyalayın.
- DMS'ye bağlı Samba AD (Grup İlkesi ayarları) DMS'nin bilgisayar hesabını silmesini sağlar; o olmadan hesabı sonradan elle silin (`samba-tool computer delete <NAME>`).
### Neler olur
Koruma, geçici yönetici hakları, DMS'nin kurduğu uygulamalar (bilgisayar önce gruplarından çıkar), DMS ayarları, son bir yerel yönetici parolası, etki alanından ayrılma (çalışma grubu `WORKGROUP`), ajan (gözcü görev ve cihaz sertifikası da; bilgisayar bir dakika sonra yeniden başlar), ardından AD bilgisayar hesabı, sertifikanın iptali ve `decommissioned` durumu. Her adım bilgisayarı bekler; kullanıcı dosyalarına, profillere ve diğer uygulamalara hiç dokunulmaz.
### Olay: bir adım başarısız oldu
- "Bu bilgisayardaki DMS ajanı çok eski": ajanı güncelleyin (Ajan dağıtımı), sonra Yeniden dene.
- Etki alanından ayrılırken `state_conflict`: bilgisayar dondurulmuş; önce koruma adımı bitmelidir (yeniden deneyin veya bilgisayarın koruma sayfasına bakın).
- "bu adımı zamanında bitirmedi": bilgisayar 4 saatten uzun süre kapalıydı (koruma, uygulamalar ve ayarlar için 24). Açın, sonra Yeniden dene.
- Atla bir sonraki adımla devam eder; başarısız adımın kaldırması gereken şey bilgisayarda kalabilir. İptal çalıştırmayı durdurur; kaldırılanlar kaldırılmış kalır.
### Çalıştırmadan sonra
Yerel yönetici ile oturum açın (parolayı ilerleme sayfasından görüntüleyin). Cihaz kaydı, geçmişi ve denetim günlüğü kalır; isterseniz kaydı sonra Cihazı sil ile silin.

## Windows oturum açma: Kimlik Doğrulama Hizmeti yanıt vermiyor
- `GET https://<dms>:9443/v1/health` her OpenLDAP ana makinesini ve DC'yi `ok` ve `ms` ile gösterir. Hizmet günlüğünde bir ana makine yanıt vermeyi bıraktığında bir satır, geri geldiğinde bir satır bulunur.
- Bir ana makine diğer istemcilere hızlı yanıt verirken `ok: false` gösteriyorsa hizmetteki LDAP kitaplığı takılmıştır. Hizmet 8 çağrı takılınca yeni dizin çağrılarını reddeder ve biri 5 dakika takılı kalırsa 75 koduyla çıkar; systemd (`Restart=always`), Supervisor (`autorestart=unexpected`) ve Windows hizmeti (kurtarma eylemleri artı `install-windows-service.ps1` tarafından ayarlanan `sc failureflag 1`) onu yeniden başlatır. Bu değişiklikten önce kurulmuş bir Windows hizmeti için bir kez `sc.exe failureflag DmsAuthService 1` gerekir.
- Sürekli yeniden başlıyorsa dizin sunucusunun TLS'ini (StartTLS veya LDAPS sertifikası, CA) ve ağ yolunu kontrol edin; yeniden başlatmalar yalnızca zararı sınırlar.

## Windows oturum açma: ayrılan bir kişi hâlâ Windows'ta oturum açabiliyor
- Windows oturum açma, Hesap yaşam döngüsü sayfasını açın. Kip "Yalnızca önizleme" ise DMS yalnızca rapor verir; bir önizlemeyi kontrol ettikten sonra "Değişiklikleri yap" seçeneğini seçin.
- Son çalıştırmada "Durduruldu": nedeni okuyun. Son OpenLDAP eşitlemesi başarısız oldu, kendi güvenlik freni tarafından durduruldu veya "Güvendiği en yeni eşitleme" süresinden eski; önce eşitlemeyi düzeltin (Dizin, Eşitleme). "Tek seferde N hesabı devre dışı bırakır veya siler": OpenLDAP filtresinin ve arama tabanının doğru olduğunu kontrol edin; değişiklik beklenen bir şeyse (dönem sonu) DISABLE yazarak güvenlik sınırını aşarak çalıştırın.
- Listedeki bir hesapta "Yetersiz erişim hakları" gibi bir hata var: yaşam döngüsü hesabının (veya oturum açma hesabının) yönetilen OU içinde `userAccountControl` veya işaret özniteliğine yazma erişimi yok. Grup İlkesi, Etki alanı bağlantısı, Otomatik kur adımını yeniden çalıştırın.
- Kişi DMS'de ve AD'de devre dışı görünüyor ama hâlâ oturumu var: oturum kapatma ajan 1.9.0+ ve son 12 saatte bir DMS oturum açması gerektirir. Cihazda Kullanıcıların oturumunu kapat'ı kullanın. Çevrimdışı bir bilgisayar, bir etki alanı denetleyicisine ulaşana kadar önbelleğe alınmış kimlik bilgilerini kabul eder.
- AD'de başka biri tarafından devre dışı bırakılan bir hesabı DMS asla etkinleştirmez ("Dokunulmadı"); yanlışlıksa AD'de kendiniz etkinleştirin.
- OpenLDAP'de kilitlenen (ppolicy yönetici kilidi) veya hesabı sona eren kişi, ayrılan biri gibi devre dışı bırakılır; kişi sayfası nedenini "Dizinden" altında gösterir. Yanlış parolalardan sonraki geçici kilitlenme kimseyi devre dışı bırakmaz.

## Windows oturum açma: rol kuralları (yanlış OU, yanlış grup, rol başına GPO)
- Biri yanlış kullanıcı ayarları alıyor: Windows oturum açma, Rol kuralları, Bir kişiyi sına, ve Grup İlkesi ile karşılaştırın (o OU'ya hangi GPO bağlı veya o grupla filtrelenmiş). Yeni bir hesabın ilk oturum açmada değil, bir sonraki yaşam döngüsü çalıştırmasında rol OU'suna taşındığını unutmayın.
- Hesap yaşam döngüsünde "Rol kuralları bu çalıştırmada uygulanmadı": bir kural değişikliği güvenlik sınırından fazla hesabı taşıyacak veya yeniden gruplayacaktı. Önizlemeyi kontrol edin; beklenen bir şeyse güvenlik sınırını aşarak çalıştırın (DISABLE). Ayrılanların devre dışı bırakılması engellenmedi.
- "Dokunulmadı, biri başka bir OU'ya taşıdı": hesap hiçbir kuralın hedeflemediği ve DMS'nin koymadığı bir OU içinde duruyor. DMS yerleştirsin istiyorsanız onu elle yönetilen OU'ya (veya bir kural OU'suna) geri taşıyın.
- "Gruba ekle" veya "Grup oluştur" "Yetersiz erişim hakları" ile başarısız: yaşam döngüsü hesabının OU=DMS Groups üzerinde henüz hakları yok. Grup İlkesi, Etki alanı bağlantısı, Otomatik kur adımını Hesap yaşam döngüsü hesabı işaretli olarak yeniden çalıştırın.
- "Onay bekliyor" veya "Onay gerekli" durumundaki bir kural: yönetici hakları verir; kendi parolanızla onaylayın (kaydetmek bunu yapar). Koşullarında, OU'sunda veya gruplarında her değişiklikten sonra yeni bir parola onayı gerekir ve o zamana kadar DMS verdiği üyelikleri kaldırır; bu bilinçlidir.
- Hakları hemen kaldırmak için: kuralı silin veya kapatın, sonra Hesap yaşam döngüsünde Şimdi önizle ve Şimdi çalıştır'ı kullanın. DMS yalnızca eklediği üyelikleri kaldırır; AD'de elle eklenen üyeleri kendiniz kaldırın.

## Windows oturum açma: DMS erişilemiyor, çevrimdışı tolerans, önbelleğe alınmış oturumlar
- Windows oturum açma, Ayarlar, **Hizmete ulaşılamıyorsa**: `Deny` (varsayılan) kutucukta "DMS oturum açma hizmeti kullanılamıyor" gösterir; `Offline grace` yalnızca DMS'nin o bilgisayarda son N saat içinde doğruladığı kişilerin (1 ile 720, varsayılan 24) oturum açmasına izin verir; `Native` eski ve güvensizdir, onay işareti gerektirir. Sonrasında bilgisayarlarda **Yapılandır** düğmesine basın. Daha eski oturum açma hizmeti veya ajanı olan bir bilgisayar `Offline grace` için `deny` alır.
- Acil erişim: yerel hesaplar (`.\name` veya `COMPUTERNAME\name`, örneğin DMS'nin yönettiği LAPS yöneticisi) her kipte her zaman Windows'un kendisi üzerinden oturum açar. `Deny` uygulamadan önce her laboratuvarda bir kez deneyin.
- `Deny`, standart Windows oturum açma seçeneği üzerinden Windows'un önbelleğe alınmış etki alanı oturumlarını durdurmaz. Bunu gizlemek için `Organization sign-in only` seçeneğini açın; önbelleğe alınmış oturumlar da durmalıysa `Interactive logon: Number of previous logons to cache` (`CachedLogonsCount`) GPO'sunu 0 yapın.
- Çevrimdışı tolerans verisi bilgisayarda `%ProgramData%\DMS\Identity\grace.dat` içindedir (DPAPI, yalnızca SYSTEM, yalnızca kullanıcı özetleri). Tüm kullanıcıların tolerans süresini bir anda bitirmek için silin.
- `ad_account_disabled` ile takılı kalan kullanıcı: yaşam döngüsü işi devre dışı bıraktı (`adminDescription` = `dms-off:<time>`), bir yönetici bıraktı veya `description=dms-provisioned` etiketi olmayan eski bir sürümle oluşturuldu. Yeni yarım kalmış hesaplar bir sonraki oturum açmada otomatik tamamlanır.
- Birden çok etki alanı denetleyicisi varsa parolayı değiştiren her oturum açma onu ulaşılabilen diğer DC'lere de yazar; oturum açma kaydındaki `ad_replicas_failed` kaç tanesine ulaşılamadığını gösterir. Bunu Samba AD bağlantısında sınırlayın veya kapatın (`Domain controllers to align`, `Write the password to the other domain controllers too`).

## Windows oturum açma: hizmet belirtecini veya anahtarını döndürme, iptal, eski teslimat
- Windows oturum açma, Hizmet, Mühürlü sır teslimi kartını açın. Yeni bir belirteç oluşturun (veya anahtarı ya da ikisini birden döndürün): çalışan hizmet yeni değeri kendiliğinden alır ve eskisi 10 dakika daha çalışır (`dms.identity_rotation_grace_seconds`, en az 60). Yeniden başlatma gerekmez. Anahtar döndürmeden sonra hizmet günlüğünde yeni bir `Sealed delivery key` satırı görünür.
- Belirteç dosyası veya sunucu açığa çıkmış olabilirse teslimi iptal edin: belirteç, önceki belirteç ve kayıtlı anahtar hemen çalışmaz olur ve belirteç dosyası silinir. Hizmeti yeni bir belirteçle kaydetmek için Windows oturum açma ayarlarında yeniden açın; anahtarını kendiliğinden yeniden kaydeder. Anahtar dosyasının kendisi kopyalanmış olabilirse Entegrasyonlar'daki dizin hesabı parolalarını da değiştirin.
- Hizmet günlüğünde "The backend already has a different key": arka ucun anahtarı ile hizmetin anahtar dosyası farklı (anahtar dosyası kayboldu, yeniden kuruldu veya yedekten geri yüklendi). Anahtarı döndür'e basın; hizmet geçerli anahtarını bir yoklama içinde kaydeder. `stale_timestamp` ile HTTP 401, sunucu ile hizmet saatleri arasında 5 dakikadan fazla fark olduğu anlamına gelir; saati düzeltin.
- "Eski mühürsüz teslimat açık" uyarısı: eski bir hizmet (veya henüz kaydolmamış yeni bir hizmet) parolaları hâlâ mühürsüz alıyor. Hizmeti güncelleyin, kartın bir parmak izi gösterdiğini kontrol edin, sonra eski seçeneği kapatın. Hizmet anahtarı `Backend:KeyFile` konumunda saklanır; yalnızca belirteç dosyası kadar özenle yedekleyin, asla bir bilette veya sohbette paylaşmayın.

## Ayrıcalıklı ilkeler (SYSTEM olarak çalışan komutlar): onayla, engelle, iptal et
- Komut içeren bir ilke sürümü (komut kuralı, zamanlanmış görev komutu, betik adımı, kaldırma komutu veya düzenlenmiş bir hazır ayar) "Ayrıcalıklı (SYSTEM olarak çalışır)" gösterir ve kendi parolanızla onaylayana kadar hiçbir cihaza gönderilmez (ilke sayfasında Onayla ve izin ver; yazar yapabilir).
- Onaylama: ilke sayfasını açın, komutları okuyun (sırlar maskelenir), sonra gerekçe ve parolanızla onaylayın. `policies.privileged_execute` iznine ihtiyacınız vardır; yazar onaylayabilir (ikinci kişi gerekmez). Yanlış parola hiçbir şeyi değiştirmez ve denetlenir (`policy.privileged.denied`). Onay, ilk gönderime kadar 7 gün geçerlidir (`DMS_POLICY_PRIVILEGED_APPROVAL_DAYS`); her düzenleme onu iptal eder.
- Atama sırasında "Gönderim engellendi" iletisi: sürümün geçerli onayı yok (veya hedefte `DMS_POLICY_PRIVILEGED_MAX_DEVICES` değerinden fazla cihaz var ve geniş kapsam onaylanmadı). Hiçbir şey kuyruğa alınmadı. Uzlaştırma (yeni grup üyeleri, yeniden çalıştırma) engellenen sürümü atlar ve denetim günlüğüne `policy.privileged.dispatch_blocked` yazar; cihazın diğer ilkeleri yine de gider.
- Acil durdurma: sürümde Kuyruktaki işleri iptal et ve onayı geri al (düğme `/admin/policies/{policyId}/versions/{versionId}/privileged/cancel` adresine gönderir). O sürümün kuyruktaki veya teslim edilmemiş her `apply_policy` işi iptal edilir, bir cihazda başlamış çalıştırmaların bitmesine izin verilir ve onay geri alınır. Teslimat yoklamada yeniden denetlenir; bu yüzden daha önce kuyruğa alınmış bir çalıştırma da tutulur.
- Tek yöneticili kurulumlar için ek ayar gerekmez: eski `DMS_POLICY_PRIVILEGED_REQUIRE_SECOND_PERSON` seçeneği kaldırıldı. `php artisan dms:policies:expire-privileged` taraması (saatlik) kullanılmayan onayları sona erdirir ve denetler.
- Yükseltme notu: zaten atanmış veya gönderilmiş ayrıcalıklı sürümler, düzenlenene kadar çalışmaya devam eder (muaf onay, süre sınırı yok).
- Komut çalıştıran bir kural `timeout_seconds` süresinden sonra durdurulur (ajanda varsayılan 600); işlem ağacı sonlandırılır ve çalıştırma 124 çıkış koduyla başarısız olur.

## Komut işleri (run_command): bekletilen, onayla, reddet
- Her `run_command` işi "awaiting_approval" olarak oluşturulur ve onaylanana kadar hiçbir cihaz almaz. İşler sayfasında yazmak bir gerekçe ve kendi parolanızı ister ve işi hemen kuyruğa alır. Kimsenin onaylamadığı bir iş (bir iyileştirme geri alma, otonom yanıt, yeniden çalıştırma, `confirm_password` olmadan API) bekletilir: işi açın, gerekçe verin, parolanızı girin ve Onayla ve çalıştır'a basın (veya `confirm_password` ile `POST /api/v1/admin/jobs/{id}/decide`).
- İkinci kişi kuralı yoktur: oluşturan onaylayabilir. Her onay ve her yanlış parola denetlenir.
- Onaylanmış ama hiç teslim edilmemiş bir iş: işin durumunun queued olduğunu kontrol edin; yükü onaydan sonra değiştirilmişse yoklama bunu bilerek reddeder. İşi yeniden oluşturun.
- Kimsenin karara bağlamadığı istekler işle birlikte `DMS_JOB_APPROVAL_TTL_HOURS` (24) sonra sona erer; temizlik `approval_expired` olarak raporlar.
- Yükseltme notu: yükseltme sırasında hâlâ kuyruktaki `run_command` işleri bir geçişle bekletilmiş olarak işaretlenir; her biri için onay isteyin (veya sona ermelerine izin verin) ve gerekirse yeniden oluşturun.

## Türkçe çeviri: Türkçe sayfada İngilizce metin
- Neyin eksik olduğunu bulun: `DMS_I18N_REPORT=missing.json php artisan test --filter=TurkishCoverageTest` (her ifadeyi ve göründüğü sayfaları listeler).
- İfadeleri `backend/lang/tr/runtime/manual.php` dosyasına ekleyin (tam olarak işlendiği haliyle İngilizce => Türkçe; sayılar için `#`). Doğru Türkçe harfler ve diğer metinlerdeki aynı terimleri kullanın (cihaz, ajan, ilke, görev, imaj, etki alanı).
- Kod bloklarındaki metin, komutlar, dosya adları ve form değerleri bilerek İngilizce kalır. Bir eylemden sonra gösterilen hata iletileri `messages.php` içindedir.
- Belgeler sayfasına gömülü kılavuzlar (bu işletim kılavuzu, mimari, işlev rehberi, belge ilkesi) Markdown dosyalarıdır. Her birinin yanında Türkçe bir kopyası vardır (`<name>.tr.md`); belgeler sayfası Türkçe modda bu kopyayı gösterir. İkisini aynı commit içinde değiştirin: başlıkları veya kod blokları farklı olduğunda `DocsTranslationSyncTest` başarısız olur ve `.dockerignore` dosyasının iki dosyayı da gönderdiğini denetler. Türkçe kopyası olmayan bir kılavuz İngilizce gösterilir ve İngilizce başvuru olarak etiketlenir.
- Yeniden başlatma gerekmez: sözlükler bir dosya değiştiğinde yeniden yüklenir (OPcache ile, yeniden doğrulama aralığından sonra).

## Grup İlkesi: bir GPO uygulanması gereken bilgisayara veya kişiye uygulanmıyor
Grup İlkesini şimdi yenile `gpupdate /target:computer` çalıştırır: bilgisayar ayarları hemen uygulanır, kullanıcı ayarları kişiye bir sonraki oturum açmada veya Windows'un kendi arka plan yenilemesinde (her 90 dakikada bir, ±30) ulaşır. Yenilemeden hemen sonra raporun kullanıcı bölümünde bir kullanıcı GPO'sunun görünmemesi normaldir; kişiden oturumu kapatıp yeniden açmasını isteyin. GPO'nun Filtreleme sekmesini açın. Güvenlik filtreleme kime uygulandığını listeler: bir bilgisayar ayarı için bilgisayar hesabının seçilen bir grupta olması, bir kullanıcı ayarı için kişinin olması gerekir. Grup üyeliğini değiştirdikten sonra Windows'un görmesi için bilgisayarın yeniden başlatılması (bilgisayar grupları) veya kişinin yeniden oturum açması (kullanıcı grupları) gerekir. Hiçbir şey bulmayan bir WMI filtresi bilgisayarın GPO'yu atlamasına neden olur: sorguyu bilgisayarda `Get-CimInstance -Query "..."` ile çalıştırın. Bilgisayarın Grup İlkesi raporu (Cihaz sayfası, Rapor topla) neden olarak "güvenlik filtreleme" veya "WMI filtresi" der. DMS bir GPO'yu filtreledikten sonra GPMC, SYSVOL izinlerinin dizinden farklı olduğunu söyleyebilir; Windows'un eşleşmesine ihtiyacı yoktur ve DC üzerinde `samba-tool ntacl sysvolreset` bunları hizalar.

## Kişi başına bir ilke birine ulaşmıyor
Kişi başına ilkeler (bir dizin grubuna veya tek bir kişiye atanan) bilgisayarda ajan 1.9.0, bir etki alanı oturumu (yerel hesaplar bunları hiç almaz) ve hesapla eşleşen bir dizin kişisi gerektirir: o sAMAccountName'e sahip DMS tarafından yönetilen AD hesabı veya aynı kullanıcı adı. Kişi DMS'de etkin olmalıdır. Bilgisayar, değiştiğinde (ve her 30 dakikada bir) kimin oturum açtığını bildirir; iş sonra cihaz sayfasında görünür. Denetim günlüğünde `policy.user_scope.delivered` kaydını ve cihazın iş listesini kontrol edin. Yalnızca HKCU kayıt defteri kuralları kişileri izleyebilir; başka her şey atadığınızda ve ajan tarafından yeniden reddedilir.

## İki DMS ilkesi bir değer için çakışıyor
Başka bir DMS ilkesi aynı kayıt defteri değerini farklı ayarladığında ilke sayfası uyarır ve hangisinin kazandığını söyler. Kazanması gereken ilkeye daha yüksek öncelik verin (ilke sayfası, 0-1000): bilgisayarlarına yeniden gönderilir ve o andan itibaren düşük olan değere dokunmaz, sapma denetimlerinde de (ajan 1.9.0). Eşit öncelikler çakışma olarak kalır: cihaz sayfası bunu sapma denetimi altında gösterir ve değer geri ayarlanmaz.

## Dinamik cihaz grupları (OU hedefleme)
- OU kuralları, bilgisayar hesaplarının DMS'de olmasını gerektirir. Kişiler OpenLDAP'ten geliyor ve bilgisayarlar Samba AD'deyse, yalnızca bilgisayarları okuyan Samba AD etki alanı için ikinci bir dizin kaynağı ekleyin: hiçbir şeyle eşleşmeyen Kişi filtresi (örneğin `(&(objectClass=user)(cn=dms-no-people))`), Grupları eşitle kapalı, Bilgisayarları eşitle açık, salt okunur bir hesap. Eşitleme her bilgisayar hesabını adıyla cihazına bağlar. O olmadan her bilgisayarın OU'su boş kalır ve OU grupları boş kalır.
- Bir bilgisayar OU grubuna katılmıyor: dizin eşitlemesinin bilgisayar hesabını cihaza bağladığını (Dizin, Bilgisayarlar: cihaz sütunu) ve OU yolunun kuralla eşleştiğini (`within /Site/Lab 1` alt OU'ları da kapsar) kontrol edin. Grup sayfasında Üyeleri şimdi güncelle'ye basın.
- "Kural N / M cihazı gruptan tek seferde çıkarır": genellikle başarısız veya kısmi bir dizin eşitlemesi. Önce eşitlemeyi düzeltin; değişiklik gerçekse güvenlik sınırını aşarak güncelleyin (SYNC yazın). Ayrılma, grup ilkelerinin kaldırma profillerini kuyruğa alır.

## Yazdırma (pilot)

Durum: **pilot.** Sahte (fake) bileşenlerle otomatik testlerle kapsanmıştır. Gerçek bir Samba yazdırma sunucusuna veya
canlı bir PaperCut sunucusuna karşı uçtan uca henüz test edilmemiştir: aşağıdaki adımları önce bir test grubunda uygulayın
ve gördüklerinizi kaydedin. Sözleşme:
`docs/strategy/PRINTING.md`. DMS bir yazdırma sunucusu kurmaz veya barındırmaz; kuruluşunuzun işlettiği CUPS veya Samba
sunucusuna bağlanır.

### Yazdırmayı kurma

1. **Ajanı kontrol edin.** Bilgisayarlarda ajan 1.10.0 veya daha yenisi olmalıdır. Ajanı Ajan teslimi sayfasında derleyin ve
   etkinleştirin, test bilgisayarlarının yükseltilmesini bekleyin. Eski bilgisayarlar "reddedildi: ajan çok eski" olarak
   görünür ve yükseltildikten sonra işleme alınır.
2. **Yazdırmayı açın.** Yazdırma, Ayarlar, "Bu kuruluş için yazdırmayı aç", Kaydet. PaperCut Print Deploy yazıcılarınızı
   dağıtmıyorsa "Yazıcıları kim yönetir" ayarını DMS olarak bırakın.
3. **Yazdırma sunucusunu DMS'ye ekleyin.** Yazdırma, Yazdırma sunucuları, "CUPS sunucusu ekle" veya "Samba ya da Windows
   yazdırma sunucusu ekle" (Entegrasyonlar sayfasını açar). Yalnızca adı ve adresi girip kaydedin. Anahtar girmeyin: DMS
   onu bir sonraki adımda oluşturur ve saklar. Windows yazdırma sunucusu için Samba/CUPS kutusunu kapalı bırakın: DMS bu
   durumda yalnızca paylaşımlarına bağlantıları dağıtır ve kuyruk oluşturamaz (bunun için 4. adımı atlayın).
4. **Yazdırma sunucusunu hazırlayın (Ubuntu 22.04/24.04).** Yazdırma sunucuları sayfasında, "Yeni bir yazdırma sunucusu
   hazırla" bölümünde, kendi sunucunuz için:
   1. "Anahtarı oluştur" (yönetici parolanızı ister). DMS özel anahtarı şifreli olarak saklar ve asla göstermez; yalnızca
      genel anahtarı gösterir.
   2. "Betiği göster": bilgisayar alt ağını (örneğin `192.168.10.0/24`), DMS sunucu adresini (DMS bu alt ağın dışındaysa
      bağlantı testine ve SSH'ye izin verilmesi için) yazın ve SMB yazıcıları için Samba kutusunu işaretleyin. Betiği
      sunucuya kopyalayın, okuyun ve `sudo bash prepare-print-server.sh` komutuyla çalıştırın. Betik CUPS'ı (ve Samba'yı)
      kurar, genel anahtarla sudo hakkı olmayan `lpadmin` kullanıcısını oluşturur, kuyrukları yalnızca alt ağa
      paylaşır, ufw açıksa güvenlik duvarını ayarlar ve sonunda ana bilgisayar anahtarı parmak izini ve CUPS
      sertifikasını yazdırır.
   3. "Sabitle": betiğin yazdırdığı SHA256 parmak izini yapıştırın. DMS bundan sonra anahtarı değişen bir sunucuyu
      reddeder.
   4. Ardından "Kuyrukları içe aktar" sunucudakileri okur (salt okunur) ve bağlantıyı kanıtlar.
   "Şifreli IPP kullan" açık kalırsa, yazdırılan CUPS sertifikasını yazdırma sunucusunun "CA sertifikası" alanına yapıştırın
   (veya bilgisayarlara kurun); CUPS sertifikası kendinden imzalıdır, aksi halde ipps üzerinden yazdırma başarısız olur.
   SMB paylaşımları için etki alanı hesapları istiyorsanız sunucuyu önce kendiniz etki alanına katın; DMS bunu yapmaz.
   Ek (yalnızca betiği çalıştıramıyorsanız): elle kurulum için `apt install cups samba`, `smb.conf` içinde `load printers = yes`,
   `printing = cups` ve `printcap name = cups`, `lpadmin` grubunda sudo hakkı olmayan normal bir kullanıcı ve genel
   anahtarın `authorized_keys` içinde bulunması gerekir; ana bilgisayar anahtarını
   `ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub -E sha256` ile okuyun.
5. **Kuyrukları içe aktarın.** Yazdırma sunucuları, "Kuyrukları içe aktar" sunucuda zaten bulunanları okur (salt okunur).
   Sunucuda hiçbir şey değişmez. İçe aktarılan kuyruklar düzenleyebileceğiniz yazıcılara dönüşür.
6. **Yazıcı ekleyin.** Yazdırma, Yazıcılar, Ekle. Türü seçin: `ipp` (varsayılan; bir CUPS kuyruğu veya IPP konuşan bir
   yazıcı), `smb` (`\\server\queue`) veya `tcpip` (doğrudan, sürücü bilgisayarlarda zaten kurulu). Sunucuda yeni bir kuyruk
   oluşturmak için Yazdırma sunucuları sayfasındaki "Kuyruk oluştur" düğmesini kullanın (parolanızı yeniden ister); işlem
   denetim günlüğüne yazılır. Bir kuyruğu kaldırmak için "Kuyruğu kaldır" düğmesini kullanın (o da parola onaylıdır).
   Bir kuyruğu kaldırmak yazıcıyı bilgisayarlardan kendiliğinden kaldırmaz: önce yazıcıyı DMS'de kaldırın.
7. **SMB yazıcıları için sürücüler.** DMS Samba'ya hiçbir zaman sürücü yüklemez. Ya `ipp` kullanın (yönetilecek sürücü
   yok) ya da sürücüyü Windows Yazdırma Yönetimi ile (Yazdırma Sunucusu, Sürücüler, Sürücü ekle) yazdırma sunucusuna
   yükleyin ve DMS'deki yazıcıya aynı sürücü adını girin. `tcpip` ve sürücüye bağımlı `smb` yazıcıları için sürücü
   paketini önce bilgisayarlara kurun (Yazılım Paketleri'nden normal bir paket).
8. **Bir gruba atayın.** Yazıcıda Atamalar'a gidin, bir grup (veya tek bir bilgisayar) seçin ve kaydedin. Bir pilot grupla
   başlayın.
9. **Bilgisayarları kontrol edin.** Yazdırma genel bakışı ile bilgisayar veya grup sayfasındaki Yazdırma paneli yazıcı
   başına durumu gösterir. Bir `ipp` yazıcısı dakikalar içinde `installed` olur. Bir `smb` yazıcısı bir sonraki kullanıcı
   oturum açmasına kadar `pending_logon` durumunda kalır. Bir bilgisayarda hiçbir şey görünmüyorsa bilgisayarda "Şimdi
   eşitle" düğmesini kullanın ve ret metnini okuyun.

### PaperCut (isteğe bağlı)

DMS beraberinde PaperCut'a ait hiçbir şey getirmez ve kendine ait bir PaperCut lisansı gerektirmez. Kuruluşunuzun zaten
sahip olduğu PaperCut sunucusunu ve istemci dosyalarını kullanırsınız.

1. PaperCut'ta DMS sunucu adresini `auth.webservices.allowed-addresses` ayarına ekleyin (System, Config editor) ve web
   hizmetleri belirtecini ile bir sağlık API anahtarı oluşturun. Bunlar olmadan PaperCut 403 yanıtı verir (aşağıdaki olaya
   bakın).
2. Yazdırma, Ayarlar, "PaperCut'a bağlan" (Entegrasyonlar): sunucu adresi, istemci portu 9191, API portu 9192, PaperCut özel
   bir CA kullanıyorsa CA sertifikanız, belirteç ve sağlık anahtarı; ayrıca kuruluşunuzun PaperCut için lisanslı olduğunu
   işaretleyin. Kaydedin ve sınayın. Bağlayıcı salt okunurdur (sağlık, hatalı yazıcılar, kullanıcı adı denetimi).
3. `pc-client-admin-deploy.msi` dosyasını **kendi** `\\<papercut server>\PCClient\win` klasörünüzden bir paket olarak
   yükleyin (Yazılım Paketleri) ve Yazdırma, Ayarlar, "PaperCut istemci paketi" bölümünde seçin. Bu paketi gruplara diğer
   paketler gibi dağıtın. DMS bu bilgisayarlara `config.properties` dosyasını (`server-name`, `server-ip`,
   `server-port`) ve otomatik başlatma girdisini yazar, yalnızca kendi eklediklerini kaldırır.
4. PaperCut kartındaki kullanıcı adı denetimini kullanarak birkaç dizin oturum açma adının PaperCut'ta bulunduğunu
   doğrulayın. PaperCut'un tanımadığı bir ad başka bir hesap altında yazdırır veya PaperCut tarafından reddedilir.
5. Yazıcıları PaperCut Print Deploy dağıtıyorsa "Yazıcıları kim yönetir" ayarını PaperCut Print Deploy yapın: DMS bu
   durumda yalnızca istemci ayarlarını kurar ve hiçbir yazıcı eklemez veya kaldırmaz.

### Olay: bir yazıcı `pending_logon` durumunda kalıyor

Bir `smb` yazıcısı makine genelinde bir bağlantı olarak eklenir ve Windows onu **bir sonraki kullanıcı oturum açmasında**
gösterir. Kişiden oturumu kapatıp yeniden açmasını (veya bilgisayarı yeniden başlatmasını) isteyin. Oturum açtıktan sonra
hâlâ yoksa şunları kontrol edin: yazdırma sunucusu adı bilgisayardan çözümleniyor mu, TCP 445 ve 135 açık mı,
bilgisayar `\\<server>\<queue>` yolunu Gezgin'de açabiliyor mu ve sürücü sunucuda mı ("sürücü eksik" bölümüne
bakın). Kimsenin oturum açmadığı bir bilgisayar onu hiçbir zaman göstermez: bu bilgisayarlar için `ipp` kullanın.

### Olay: `refused_wpp`

Windows korumalı yazdırma modu açıktır ve `smb` ile `tcpip` yazıcılarını engeller. Yazıcıyı `ipp` olarak değiştirin (CUPS
veya yazıcının kendisi). Korumalı yazdırma modunu yalnızca DMS için kapatmayın; bu sizin Windows ilkenizin kararıdır.

### Olay: `conflict_existing`

Bilgisayarda aynı adlı bir yazıcı zaten var ve onu DMS eklememiş; bu yüzden DMS ona asla dokunmaz. Yazıcıyı DMS'de yeniden
adlandırın veya eskisini bilgisayardan kendiniz kaldırın. DMS'nin onu devralmasını beklemeyin.

### Olay: Windows 11, Samba'dan bir SMB yazıcısı ekleyemiyor (TCP üzerinden RPC)

Windows 11 yazdırma için paket gizliliğiyle TCP üzerinden RPC kullanır. Samba'nın yazdırma hizmetine TCP üzerinden
erişilebilmelidir:
- Yazdırma sunucusunda **TCP 135** (uç nokta eşleyici) ve Samba'nın kullandığı **dinamik RPC aralığını** açın veya
  aralığı `smb.conf` içinde sabitleyip yalnızca onu açın (örneğin `rpc server dynamic port range = 49152-49200`; `smbd`'yi
  yeniden başlatın). SMB için ayrıca TCP 445.
- Bilgisayarlarda adlandırılmış kanal geçici çözümünü (`RpcUseNamedPipeProtocol`) **asla** açmayın ve
  `RpcAuthnLevelPrivacyEnabled` ayarını kapatmayın. DMS bu ayarları ilkelerde ve Grup İlkesi'nde bilerek reddeder: Point
  and Print korumasını zayıflatırlar.
- Yine de olmuyorsa `ipp` kullanın: aynı CUPS kuyruğunu `ipp` yazıcısı olarak ekleyin (bilgisayarlardan 631 portu).
  Bunun için sürücü ve RPC gerekmez.

### Olay: sürücü eksik

Sürücü adı olan bir `smb` yazıcısı, bilgisayarda sürücü yoksa "sürücü kurulu değil" ile `failed` gösterir; bir `tcpip`
yazıcısı ise sürücü sürücü deposunda değilse başarısız olur. DMS sürücüleri hiçbir zaman bir yoldan kurmaz. Sürücüyü önce
bilgisayarlara bir paket olarak kurun (aynı gruba dağıtın) veya `ipp`'ye geçin. Standart kullanıcılar sürücü kuramaz ve
DMS bunu değiştirmez.

### Olay: ajan çok eski

Bilgisayar "reddedildi: ajan çok eski" gösterir. Yazdırma için ajan 1.10.0 veya daha yeni olmalıdır. Ajan teslimi
sayfasında daha yeni bir ajan derleyip etkinleştirin; bilgisayar kendiliğinden yükseltilir ve bir sonraki tick (5 dakika)
yazıcıları gönderir. Başka bir şey gerekmez.

### Olay: PaperCut 403 yanıtı veriyor

PaperCut kartı "403" veya "izin verilmiyor" gösterir. PaperCut DMS'nin adresini reddetmiştir. DMS sunucu adresini
(PaperCut'un gördüğü adres; NAT arkasında NAT adresi) `auth.webservices.allowed-addresses` ayarına ekleyip kaydedin.
Belirteci ve sağlık anahtarını kontrol edin. PaperCut özel bir CA kullanıyorsa onu bağlayıcıya yapıştırın. DMS,
bağlayıcıda "Özel ağa izin ver" açık değilse yönlendirmeleri ve özel adresleri reddeder.

### Olay: bir bilgisayara hiçbir şey ulaşmıyor

Bilgisayarı Yazdırma sayfasında açın ve ret nedenini okuyun (yazdırma kapalı, ajan çok eski, Windows değil, devre dışı
bırakma sürüyor). Reddedilen bir bilgisayar, neden giderildikten sonra tick tarafından işleme alınır. İşler sayfasında
`print_sync` işini ve sonucunu kontrol edin. Yazdırma işleri otomatik olarak yeniden denenmez, çünkü bir sonraki tick zaten
güncel durumu gönderir.

## Büyük bir kullanıma almadan önce yük testi
`tools/loadtest` aracını (README dosyasına bakın) üretimde değil, bir hazırlık (staging) kopyasında kullanın: hazırlık ortamında `php artisan dms:loadtest:devices seed --count=500 --out=devices.json` (APP_ENV=production iken reddedilir), ardından `php tools/loadtest/dms-loadtest.php --base=https://staging/api/v1 --devices=devices.json --concurrency=50 --duration=300`, sonra `php artisan dms:loadtest:devices purge` ve devices.json dosyasını silin (özel anahtarlar içerir). İstekler gerçek ajanlar gibi imzalanır. SQLite ve `php artisan serve` eşzamanlı yükü taşıyamaz; yapılandırması önbelleğe alınmış üretim yığınını (PostgreSQL, php-fpm) kullanın (`php artisan config:cache route:cache event:cache`).
- Reddedilen istekler sunucunun gerekçesiyle sayılır (`HTTP 401 replay_detected`, `invalid_signature`, `missing_signing_identity` ...). Yapılandırması önbelleğe alınmamış, iş parçacıklı PHP'li Apache'de (Windows) çok sayıda `missing_signing_identity`, cihazlardan değil, `.env` dosyasının iş parçacıkları arasında güvenli olmayan biçimde okunmasından kaynaklanır.
- Yaklaşık kapasite: ajan dakikada bir kez yoklama yapar; bu nedenle 2.000 bilgisayar, tepe anında saniyede yaklaşık 35 yoklama ve 100 istek demektir. PostgreSQL 16 ve önbelleğe alınmış yapılandırmaya sahip bir Windows masaüstünde ölçülen değer: hatasız saniyede yaklaşık 40 istek (`tools/loadtest/README.md`).

## Prometheus ile izleme
- `DMS_METRICS_TOKEN` değerini uzun rastgele bir değere ayarlayın ve `https://<dms>/metrics` adresini `authorization: { type: Bearer, credentials: <token> }` ile okuyun. Belirteç olmadan uç nokta 404 yanıtı verir.
- Önerilen uyarılar: `dms_up == 0` veya okumanın başarısız olması; `time() - dms_backup_last_success_timestamp_seconds > 2*86400` (iki gündür yedek yok); `dms_directory_sync_aborted == 1` veya `time() - dms_directory_sync_last_finished_timestamp_seconds > 6*3600` (ayrılan kişiler erişimini korur); `dms_identity_lifecycle_aborted == 1`; 30 dakika boyunca `dms_queue_failed_jobs > 0`; bir iş günü boyunca `dms_approval_requests_pending > 0`; `dms_metrics_errors > 0`.
- Cihaz sağlığı panoda kalır; ölçümler bilerek cihaz adı taşımaz.

## Uzaktan kurulum notu
Tek başına IP dağıtım betikleri bu projeden kaldırıldı.

Şunun için **Dağıtım Merkezi -> Ajan Teslimi** sayfasını kullanın:
- bir sürümü etkinleştirmek,
- imzalı yükleyici bağlantıları/betikleri oluşturmak,
- ve güncellemeleri yönetilen iş akışlarıyla dağıtmak.
