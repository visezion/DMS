# DMS İşlev Kılavuzu

DMS çalışma alanının eksiksiz işlev envanteri.

Son güncelleme: 2026-12-01

## Kapsam
Bu kılavuz şunları kapsar:
- Laravel web/yönetici işlevleri (Blade arayüz rotaları)
- Laravel API işlevleri (`/api/v1`)
- Konsol/Artisan işlevleri
- Arka uç işletim betikleri (`backend/scripts`)
- Ajan çalışma zamanı işlevleri ve desteklenen iş işleyicileri
- İş İstasyonu Koruması (DMS Freeze): panel sayfaları, `/api/v1/protection` API'si, artisan komutları ve ajanın koruma işleri

## 0. Proje Yetenekleri (DMS Neler Yapabilir)
Bu bölümü, platformun ne yaptığının ve neden var olduğunun hızlı haritası olarak kullanın.

- **Windows uç noktalarını kaydetme**
  - Anlamı: Bir bilgisayarı kaydeden ve ajan hizmetini başlatan imzalı bir PowerShell kurulum betiği üretir.
  - Örnek: `LAB-PC-22` bilgisayarını ekleyin, ardından birkaç dakika içinde Cihazlar sayfasında göründüğünü doğrulayın.
- **Cihaz envanterini sürdürme**
  - Anlamı: Ana bilgisayar adlarını, işletim sistemini, ajan sürümünü, IP adreslerini ve son bağlantı durumunu izler.
  - Örnek: Bir personel dizüstü bilgisayarını bulun, çevrimiçi olduğunu doğrulayın ve donanım envanterini inceleyin.
- **Gruplarla hedefleme**
  - Anlamı: Grupları ilkeler, paketler ve işler için hedefleme katmanı olarak kullanır.
  - Örnek: Tüm oda cihazlarını `Lab - Floor 2` grubuna ekleyin ve tek bir birim olarak yönetin.
- **Yazılım paketlerini dağıtma**
  - Anlamı: Özetler/algılama kurallarıyla paket sürümleri oluşturur ve bunları cihazlara veya gruplara dağıtır.
  - Örnek: Notepad++'ı Muhasebe grubuna dağıtın ve iş sonuçlarını izleyin.
- **İlke kurallarını uygulama**
  - Anlamı: Temizleme mantığı olan, sürümlü ilke kuralları (kayıt defteri, güvenlik duvarı, DNS, zamanlanmış görevler vb.) atar.
  - Örnek: Laboratuvar PC'lerinde Denetim Masası'nı devre dışı bırakın, ardından varsayılanları geri yüklemek için ilkeyi kaldırın.
- **İşleri ve eylemleri çalıştırma**
  - Anlamı: Kurma/kaldırma, run_command, anlık görüntüler ve yeniden başlatma gibi işleri hedeflere göre kuyruğa alır.
  - Örnek: Bağlantıyı doğrulamak için tek bir uç noktaya karşı tek bir `hostname` komutu çalıştırın.
- **Ajan sürüm yaşam döngüsü**
  - Anlamı: Ajan sürümlerini yükler/otomatik derler, etkinleştirir ve güncellemeleri tüm bilgisayarlara gönderir.
  - Otomatik derleme (Derle ve Kaydet), bir Windows sunucuda `scripts/build-agent.ps1` dosyasını (PowerShell; yalnızca Windows
    ortam değişkenleriyle, panelin .env değerleri asla kullanılmaz) veya Linux/Docker üzerinde `scripts/build-agent.sh` dosyasını çalıştırır. Ajan her zaman
    kendi içinde eksiksizdir (güncelleyici de öyle olmalıdır ve bilgisayarlarda .NET çalışma zamanı yoktur); zip dosyası `agent/` ve `installer/` klasörlerini içerir. Betikler
    yalnızca zip dosyasını saklar, çalışma klasörlerini saklamaz.
  - Derleyiciler farklıdır: Windows, `agent/global.json` içinde sabitlenen .NET SDK'yı (10.x) indirir; Docker imajı
    `DOTNET_CHANNEL` (8.0) kurar ve bunun eski C# derleyicisi, yenisinin kabul ettiği bazı kodları reddeder. "Agent build on
    Linux" CI işi (`.github/workflows/agent-engine.yml`), her ajan/motor değişikliğinde `build-agent.sh` betiğini bu SDK ile çalıştırır.
  - İmzalama: derlemeden sonra sunucu, DMS programlarını (`Dms.*.exe`, `Dms.*.dll`) kendi kod imzalama sertifikasıyla imzalar
    (Docker imajında `osslsigncode`, Windows sunucuda PowerShell `Set-AuthenticodeSignature`), her imzayı denetler ve ancak
    ondan sonra zip dosyasının SHA-256 değerini alır. Ajan dağıtımı her sürüm için "İmzalayan <parmak izi>" veya "İmzasız" gösterir. Ajan,
    bilgisayarda yalnızca bu sertifikaya güvenir (yalnızca kod imzalama için). PC'lerinizde doğrulanmış bir yayıncı ve değişiklik
    kanıtı sağlar; SmartScreen veya antivirüs itibarını iyileştirmez. Bkz. `docs/strategy/SETUP_AND_PKI.md`.
  - Örnek: Ajan 1.3.0'ı etkinleştirin, bir cihazda pilot uygulayın, ardından güncellemeyi tüm cihazlara gönderin.
- **Güvenlik ve operasyon denetimleri**
  - Anlamı: Acil durdurma anahtarı, imza/izin listesi denetimleri, kimlik doğrulama duruşu ve ortam sertleştirme ayarları.
  - Örnek: Dağıtımı duraklatmak için bakım sırasında acil durdurma anahtarını etkinleştirin.
- **Denetim ve erişim kontrolü**
  - Anlamı: Değişiklikler ve eylemler için rol tabanlı erişim ve değiştirilemez denetim izi.
  - Örnek: Yardım masasına salt okunur erişim verin ve bir ilkeyi kimin değiştirdiğini denetleyin.
- **Uç nokta zekâsı (isteğe bağlı)**
  - Anlamı: Sağlık/davranış telemetrisi toplar; olayları, riski ve düzeltme kuyruklarını gösterir. Puanlar sabit ağırlıklı kurallardır; bir OpenAI anahtarı veya HTTP danışman uç noktası yapılandırılmadıkça asistan ve danışman kural tabanlı modda çalışır. Hiçbir model eğitilmez.
  - Örnek: Yeni bir olayı inceleyin, düzeltmeyi onaylayın ve eylem geçmişini izleyin.
- **İş İstasyonu Koruması (DMS Freeze)**
  - Durum: **deneysel, üretime hazır değil.** Çekirdek sürücüsü yalnızca araştırma amaçlıdır (`feature/dms-freeze-kernel-driver` dalı). Üretim adayı, Secure Boot AÇIK ve Memory Integrity ile bir laboratuvar sanal makinesinde doğrulanan DMS Native Protection'dır (`vhdx`, sertifikasız) (`freeze/docs/native-protection/PRODUCTION_READINESS_REPORT.md`); fiziksel donanımda yalnızca bir Windows 11 Pro bilgisayarda dönüştürerek kurulum denendi (korumalı başladı); dondurma, bakım, kurtarma önyüklemesi, kaldırma ve Görüntüden kurulum orada henüz denenmedi. PC sayfası kurulum ilerlemesini (yüzde, aşama, son bildirim, çalışma süresi), koruma motoru çalışmadığında bir uyarıyı ve bilgisayar DMS'e bir VPN üzerinden ulaştığında bir uyarıyı gösterir. UWF isteğe bağlıdır ve yalnızca Enterprise/Education sürümlerinde bulunur.
  - Anlamı: Windows bilgisayarlar için yeniden başlatınca geri yükleme koruması. Korunan birimler her yeniden başlatmada temel durumlarına döner. DMS, her cihazın doğruladığı durumu gösterir, dondurma, çözme ve bakım komutları gönderir ve değişikliklerin kalıcı olabileceği bakım pencerelerini zamanlar.
  - Örnek (yalnızca motorun doğrulandığı yerlerde çalışır; bugün yalnızca laboratuvar kullanımı): `Lab - Floor 2` grubunu koruyun, ardından Cuma akşamı bir bakım penceresinde yeni yazılım kurun.
- **Samba AD için Grup İlkesi (isteğe bağlı)**
  - Anlamı: Alanın yerel Grup İlkesini (GPO'lar, ayarlar, bağlantılar, OU'lar) DMS'den yönetir ve hangi bilgisayarların her GPO'yu uyguladığını görür. Yalnızca bir Samba AD bağlantısı etkinken gösterilir; etki alanı denetleyicisinde elle hiçbir şey kurulmaz.
  - Örnek: "Users - restrictions" GPO'sunu "Komut istemine erişimi engelle" ayarıyla oluşturun, kullanıcıların OU'suna bağlayın ve bir bilgisayarın raporunda uygulandığını doğrulayın.
- **Altın imajlar (İmajlama)**
  - Durum: **geliştirildi, yalnızca pilot.** İmaj kitaplığı (sürümler, onay kuralları), WinPE önyükleme ortamları, sürücü paketleri, kayıtlı bilgisayarların panelden yeniden imajlanması (adlarını, cihaz kayıtlarını ve gruplarını korurlar ve etki alanına kendiliğinden yeniden katılırlar), bir referans bilgisayarın kitaplığa yakalanması, yeni veya bozuk bilgisayarlar için USB kitleri, zamanlanmış değişimli grup imajları, altın imajın içinde bulunabilen mühürlü bir DMS ajanı (ondan yapılan her bilgisayar, imajı hangi araç dağıtırsa dağıtsın, kendi kimliğiyle kendiliğinden kaydolur) ve bir hazırlık sayfası. Hazırlık sayfası tüm denetimlerin geçtiğini göstermedikçe (bir sanal makine ve bir fiziksel pilot bilgisayar yeniden imajlanmış, etki alanına katılmış, yakalanmış ve kitle imajlanmış olmalıdır) bunu pilot olarak değerlendirin.
  - Anlamı: Numaralı sürümlerle standart Windows imajlarını (WIM) tutar ve bunları, kendi disklerinden yeniden imajlanan, adlarını, DMS kayıtlarını ve gruplarını koruyan ve etki alanına yeniden katılan laboratuvar bilgisayarlarına dağıtır.
  - Örnek: install.wim dosyasını yükleyin, "Windows 11 Education" sürümünü "Lab 2" imajının 1. sürümü olarak ekleyin, genelleştirildiğini doğrulayın ve onaylayın.

## 1. Web/Yönetici İşlevleri
Kaynak: `backend/routes/web.php`

### 1.1 Herkese Açık ve Konuk Kimlik Doğrulama
- `GET /` -> karşılama sayfası
- `GET /login` -> `/admin/login` adresine yönlendirme
- `GET /admin/login` -> yönetici oturum açma formu
- `POST /admin/login` -> yöneticiyi doğrula
- `GET /admin/login/captcha-refresh` -> captcha sorusunu yenile
- `GET /admin/login/mfa` -> MFA doğrulama formu
- `POST /admin/login/mfa` -> MFA kodunu doğrula
- `POST /admin/login/mfa/cancel` -> MFA akışını iptal et

### 1.2 Yönetici Oturumu
- `POST /admin/logout` -> yönetici oturumunu sonlandır

### 1.3 Panel
- `GET /admin/` -> operasyon paneli

### 1.4 Cihazlar
- `GET /admin/devices` -> cihazları listele
- `GET /admin/enroll-devices` -> kayıt iş akışı sayfası
- `GET /admin/devices/{deviceId}` -> cihaz ayrıntısı
- `GET /admin/devices/{deviceId}/live` -> canlı cihaz ayrıntı paneli
- `PATCH /admin/devices/{deviceId}` -> cihaz üst verisini güncelle
- `DELETE /admin/devices/{deviceId}` -> cihazı geçici sil
- `POST /admin/devices/{deviceId}/force-delete` -> kalıcı sil
- `DELETE /admin/devices/{deviceId}/policy-assignments/{assignmentId}` -> cihaz ilke atamasını kaldır
- `POST /admin/devices/{deviceId}/packages/uninstall` -> paket kaldırmayı kuyruğa al
- `POST /admin/devices/{deviceId}/agent/uninstall` -> ajan kaldırmayı kuyruğa al
- `POST /admin/devices/{deviceId}/reboot` -> yeniden başlatma eylemini kuyruğa al
- `POST /admin/devices/{deviceId}/reenroll` -> kayıt kimliğini/belirtecini yeniden oluştur
- `POST /admin/devices/enrollment-token` -> kayıt belirteci oluştur
- DMS'den ve etki alanından kaldırma (`App\Services\Devices\DeviceDecommissionService`, izin `devices.decommission`, tablo `device_decommissions`):
  - `GET /admin/devices/{deviceId}/remove-from-dms` -> inceleme: bu bilgisayar için adımlar ve başlamayı engelleyenler (bilgisayar 15 dakikadır görülmedi, emanete alınmış LAPS parolası yok, etki alanı denetleyicisine benziyor, korumasına ilişkin `protection.manage` / `protection.recovery` eksik). `POST` (`reason` 5-500, `confirm_hostname` bilgisayar adına eşit, `confirm_password`; hız sınırlı) bir çalıştırma başlatır; yanlış parola denetim kaydına yazılır (`device.decommission.denied`).
  - `GET .../remove-from-dms/{runId}` -> ilerleme; `POST .../remove-from-dms/{runId}/retry|skip|cancel`.
  - Adımlar; her biri yalnızca bilgisayar önceki adımı onayladıktan sonra gönderilir (bir `JobRun::updated` kancası ve her dakika çalışan `dms:devices:decommission-run` çalıştırmayı ilerletir): `remove_protection` (DMS Native Protection, ardından motor; yöneticinin adına onaylanan `ProtectionCommandService` aracılığıyla; bilgisayar yerleşimin veya motorun gittiğini bildirene kadar bekler), `revoke_admin_rights` (`TempAdminService::revoke`), `remove_software` (bilgisayar gruplarından çıkar ve cihaz ilke atamalarını düz silmelerle kaybeder, ardından kurulu her sürüm için `PackageUninstallService`), `remove_settings` (hatırlanan sürümlerin ilke kaldırma profilleri, `app_control_remove`, `remove: true` ile `patch_policy`, `identity_logon_uninstall`), `final_password` (`local_admin_rotate`), `leave_domain` (ajan işi `domain_leave`, çalışma grubu `WORKGROUP`), `remove_agent` (`remove_device_certificate` ve `restart_after_seconds: 60` ile `uninstall_agent`; cihaz kaydı korunur), `server_cleanup` (`samba-tool computer delete` ile `GpoService::deleteComputer`, asla bir etki alanı denetleyicisi değil, Samba AD bağlı değilse notla atlanır; PKI iptali; açık iş çalıştırmaları iptal edilir; cihaz durumu `decommissioned`).
  - Yapacak bir şeyi olmayan adım atlanır. Başarısız bir adım çalıştırmayı durdurur (`E_UNSUPPORTED` ajanın güncellenmesi gerektiğini söyler); bekleyen bir adım 4 saat sonra zaman aşımına uğrar (koruma, uygulamalar ve ayarlar için 24 saat). İptal, geçerli adımın bekleyen işlerini geri çeker; bilgisayarın zaten kaldırdığı şeyler kaldırılmış kalır. Parolanın sonradan gösterilebilmesi için LAPS satırı kalır. Denetim: `device.decommission.started|confirmed|denied|step_failed|step_retried|step_skipped|cancelled|server_cleanup|completed`.
  - `domain_leave` ayrılmıştır: `POST /api/v1/admin/jobs` (`decommission_job_type_reserved`), Görevler sayfasındaki yeniden çalıştırma ve düzeltme/yapay zekâ (`decommission_person_only`) tarafından reddedilir.

- Yük testleri: `php artisan dms:loadtest:devices seed --count=N --out=devices.json`, Ed25519 istek imzalama anahtarlarıyla `LOADTEST-00001...` adlı N cihaz oluşturur (özel anahtarlar yalnızca dosyadadır; `--allow-production` verilmedikçe APP_ENV=production iken reddedilir); `... purge` bunları ve satırlarını kaldırır. `tools/loadtest/dms-loadtest.php` sürücüsü, ajan gibi giriş, sinyal, oturum açmış kullanıcılar ve ilke listesi isteklerini imzalar ve uç nokta başına gecikme yüzdeliklerini raporlar.

### 1.5 Gruplar
- `GET /admin/groups` -> grupları listele
- `GET /admin/groups/{groupId}` -> grup ayrıntısı
- `POST /admin/groups` -> grup oluştur
- `DELETE /admin/groups/{groupId}` -> grubu sil
- `POST /admin/groups/bulk-assign` -> cihazları toplu olarak gruba ata
- `POST /admin/groups/{groupId}/dynamic-rule` -> grubu dinamik yap (`mode=dynamic`, `match`, `rule_attribute[]` ou|hostname|os|os_version|agent_version, `rule_op[]` equals|not_equals|starts_with|contains|in|within, `rule_value[]`) veya yeniden statik yap (`mode=static`); üyeler hemen eşitlenir. `POST /admin/groups/{groupId}/dynamic-sync` üyeleri şimdi günceller (güvenlik sınırını aşmak için `force=1` + `confirm=SYNC`). İkisi de `groups.write`.
- Dinamik gruplar (`App\Services\Groups\DynamicDeviceGroups`, `device_groups.dynamic_rule`): `ou`, cihaza bağlı bilgisayarın dizin OU yoludur (`directory_computers.device_id`, LDAP/AD eşitlemesinden); `within` OU'yu ve altındaki her OU'yu eşleştirir. Katılma ve ayrılma, elle yapılan bir değişiklikle tamamen aynı şekilde `DeviceGroupMembership` kullanır (grup ilkeleri ve paketler kuyruğa alınır; ayrılırken kaldırma profilleri, uzlaştırma ve kaldırmalar). Dinamik bir grubun üyeleri elle eklenemez veya çıkarılamaz. `dms:groups:sync-dynamic` her 15 dakikada ve her başarılı dizin eşitlemesinden sonra (`dms:identity:run-due`) çalışır; 10'dan fazla üyesi olan bir grubun üyelerinin yarısından fazlasını kaldıracak bir eşitleme, zorlanmadıkça durur (`group.dynamic.sync_stopped`). Denetim: `group.dynamic.rule_saved|rule_cleared|synced|sync_stopped`.
- `POST /admin/groups/{groupId}/members` -> üye ekle
- `DELETE /admin/groups/{groupId}/members/{deviceId}` -> üyeyi çıkar
- `POST /admin/groups/{groupId}/kiosk-lockdown` -> kiosk kilitleme profilini uygula
- `POST /admin/groups/{groupId}/policy-assignments` -> gruba ilke ata
- `DELETE /admin/groups/{groupId}/policy-assignments/{assignmentId}` -> grup ilke atamasını kaldır
- `POST /admin/groups/{groupId}/package-assignments` -> gruba paket ata/dağıt
- `DELETE /admin/groups/{groupId}/package-assignments/{jobId}` -> paket atama işini kaldır

### 1.6 Paketler
- `GET /admin/packages` -> paketleri listele
- `GET /admin/packages/icon/windows-store` -> paket simgesini Windows Store üst verisinden çöz
- `POST /admin/packages/hash-from-uri` -> paket URL'sinden SHA256 türet
- `GET /admin/packages/{packageId}` -> paket ayrıntısı
- `POST /admin/packages` -> paket oluştur
- `POST /admin/packages/{packageId}/versions` -> paket sürümü oluştur. Dosya veya bağlantı ve `install_args_json`/`uninstall_args_json` dışında düz alanlar alır: `silent_args` (exe/custom), `msi_args`, `product_code` (`{GUID}`, MSI kaldırmada da kullanılır), `winget_id` + `winget_scope` (machine|user), `extract_to` (ZIP için zorunlu) ile `clean_target`/`strip_top_level`/`post_install_command`, `uninstall_command`, `remove_path`. Düz alan aynı JSON anahtarından önce gelir. Sayfa formu XHR ile gönderir (ilerleme çubuğu); JSON isteği `{status, version_id, redirect}` ya da alan başına bir mesajla 422 `{message, errors}` alır, normal form gönderimi eskisi gibi yönlendirilir. Sayfa formu en yeni sürümden doldurur (`PackagePayloadBuilder::detectionToForm` algılama kuralını formun türüne ve değerine geri çevirir).
- `DELETE /admin/packages/{packageId}` -> paketi sil
- `DELETE /admin/packages/{packageId}/versions/{versionId}` -> paket sürümünü sil
- `POST /admin/packages/versions/{versionId}/deploy` -> sürümü dağıt (işleri kuyruğa al)
- Algılama (`PackagePayloadBuilder::detectionFromForm`): sürüm formundaki tür ve değer, ajanın denetlediği kural olur: `file` (bir yol), `product_code` (`{GUID}`), `registry` (`key path|value name|expected value`), `version` (`file path|minimum version`). Uymayan bir değer reddedilir. Daha önce `{type, value}` olarak kaydedilen sürümler gönderilirken dönüştürülür (eskiden ajana algılama olmadan ulaşıyorlardı).
- Uygulama kataloğu (`App\Services\Packages\AppCatalogService`, girdiler `config/app_catalog.php` içinde ve isteğe bağlı bir `config/app_catalog_local.php`):
  - `GET /admin/packages/catalog` (packages.read) -> uygulamalar; zaten paketi olan bir winget kimliği için "In your packages" ("Paketlerinizde") gösterilir.
  - `POST /admin/packages/catalog/add` (`key`) ve `POST /admin/packages/catalog/winget` (`winget_id`, `name`, `scope` machine|user) -> `latest` sürümlü bir `winget` paketi, `install_args {winget_id, scope, installer_type?}`, `uninstall_args {winget_id, uninstall_command?}` ve girdinin algılama dosyası (veya boş bir kural). Her girdi, eklenmeden önce bir Windows 11 bilgisayarda DMS aracılığıyla kuruldu ve kaldırıldı (ilk 24'ü 2026-12-08'de, 22 tanesi daha 2026-12-11'de; bunun neyi değiştirdiği için `config/app_catalog.php` başlığına bakın: winget kaldırması ardında kalıntı bırakan uygulamalar kendi sessiz `uninstall_command` komutunu taşır). Kategoriler: Tarayıcılar, İletişim, Ofis ve PDF, Medya ve grafik, Yardımcı programlar, Geliştirme, Bilim ve eğitim, Mühendislik ve CAD, Çalışma zamanları. Kimlikler denetlenir (`^[A-Za-z0-9][A-Za-z0-9._+-]{0,127}$`); hiçbir şey iki kez eklenmez. Denetim `package.catalog.added`.
  - Tüm herkese açık winget kataloğunda arama (`App\Services\Packages\WingetIndex`): `GET /admin/packages/catalog?q=...` en fazla 50 eşleşme gösterir (ad, winget kimliği, son sürüm; önce tam kimlik, ad veya moniker, sonra sözcüklerle başlayan adlar, sonra bunları içeren herhangi bir kimlik, ad, moniker veya etiket). Ekleme, form gibi `POST /admin/packages/catalog/winget` adresine gönderilir. Dizin, Microsoft'un herkese açık `source2.msix` dosyasıdır (`DMS_WINGET_INDEX_URL`, varsayılan `https://cdn.winget.microsoft.com/cache/source2.msix`; `Public/index.db` içeren bir MSIX zip, SQLite, yaklaşık 17.000 uygulama); denetimli indirici (`RemoteArtifactService`, boyut sınırı `DMS_WINGET_INDEX_MAX_BYTES`, 64 MiB) ile indirilir, açılır, denetlenir (SQLite üst bilgisi, `packages`/`tags2` tabloları, en az bir uygulama) ve `storage/app/winget-index/` altında atomik olarak yerine konur (güncelleme root olarak çalıştığında, örneğin Docker zamanlayıcısında, php-fpm okuyabilsin diye klasör ve dosyalar `storage/app` sahibine verilir); tek kopya her kuruma hizmet verir (herkese açık veri). Başarısız bir güncelleme önceki dizini korur ve nedenini gösterir. `php artisan dms:packages:winget-index [--if-stale]` (saatlik ve `--if-stale` ile zamanlanır, yani günde yaklaşık bir kez indirir); `POST /admin/packages/catalog/winget-index` (packages.write, 10 dakikada 6) "Şimdi güncelle" işlemidir ve `packages.winget_index.refreshed` olarak denetlenir. Paket formunun reddedeceği kimlikler asla önerilmez. `DMS_WINGET_INDEX_ENABLED=false` aramayı gizler (internetsiz sunucular). Dizin yalnızca uygulamaları listeler; bilgisayar winget ile kurar ve winget yükleyiciyi denetler. Kurulumdan sonra kişilerin oturum açtığı ücretli uygulamalar (`Microsoft.Office` olarak Microsoft 365, Adobe Creative Cloud) aynı şekilde bulunur ve kurulur; DMS üzerinden hiçbir lisans anahtarı geçmez.
  - winget yükleri (kurma ve kaldırma, üç oluşturucunun tümü ve `PackageUninstallService`), kurulum bağımsız değişkenlerinden `scope` ve isteğe bağlı kesin bir `version` taşır (`PackagePayloadBuilder::wingetOptions`).
- İndirme URL'sinden içe aktarma (`PackageUrlImportService`, iş `ImportPackageFromUrlJob`):
  - `GET|POST /admin/packages/import-url` (packages.write; başlatma hız sınırlı) -> `RemoteArtifactService::downloadToFile` (her yönlendirme denetlenir, özel/bağlantı-yerel adresler reddedilir, bağlantı sabitlenir, `dms.max_package_artifact_kb`) ile `package-imports/<id>/` içine; `InstallerInspector`, baytlardan MSI, Inno Setup, NSIS, WiX Burn ve Squirrel'i tanır (hiçbir şey çalıştırılmaz) ve sessiz anahtarlar önerir. ZIP ve yükleyici olmayanlar reddedilir.
  - `GET .../import-url/{id}/status` (JSON), `POST .../{id}/confirm` (`name`, `version`, `publisher`, tanınmayan bir EXE için `silent_args` zorunlu, isteğe bağlı algılama) -> dosyası bir yükleme gibi saklanan (`uploaded://package-artifacts/...`, `signature_metadata.imported_from`) bir `msi` veya `exe` paketi; böylece bilgisayarlar onu DMS'den indirir. `POST .../{id}/discard`. İçe aktarma önbellekte bir gün yaşar ve onu başlatan yöneticiye aittir. Denetim `package.import.started|created`.

### 1.7 İlkeler ve Katalog
- `GET /admin/policies` -> ilkeleri listele
- `GET /admin/policy-categories` -> kategori yönetimi sayfası
- `GET /admin/policies/{policyId}` -> ilke ayrıntısı
- `POST /admin/policies` -> ilke oluştur
- `GET /admin/catalog` -> ilke kataloğu hazır ayarları
- `POST /admin/policies/catalog` -> hazır ayar oluştur
- `PATCH /admin/policies/catalog/{catalogKey}` -> hazır ayarı güncelle
- `DELETE /admin/policies/catalog/{catalogKey}` -> hazır ayarı sil
- `POST /admin/policies/categories` -> kategori oluştur
- `PATCH /admin/policies/categories` -> kategoriyi güncelle
- `DELETE /admin/policies/categories` -> kategoriyi sil
- `PATCH /admin/policies/{policyId}` -> ilkeyi güncelle (`priority` 0-1000, varsayılan 50: bir bilgisayardaki iki DMS ilkesi aynı kayıt defteri değerini farklı ayarlarsa yüksek öncelik kazanır; ajanın `PolicyPrecedence` bileşeni, kaybeden kurala uygulama sırasında ve sapma denetimlerinde dokunmaz, eşit öncelikler raporlanan bir çakışma olarak kalır). Değişen bir öncelik, ilkenin etkin sürümlerini her atama için yeniden kuyruğa alır; çünkü bilgisayarlar bunu imzalı `apply_policy` yükünden (`policy_priority`) öğrenir.
- `DELETE /admin/policies/{policyId}` -> ilkeyi sil
- `POST /admin/policies/{policyId}/versions` -> ilke sürümü oluştur
- `PATCH /admin/policies/{policyId}/versions/{versionId}` -> ilke sürümünü güncelle
- `POST /admin/policies/{policyId}/versions/{versionId}/assignments` -> bir sürüm ata. `target_type`: `device` | `group` (`target_id`), `ou` (`target_id` = dizin OU'su: DMS her OU için bir dinamik cihaz grubu tutar, `device_groups.system_kind = ou_target`, kural `ou within <path>`, ve sürümü ona atar; kuralı düzenlenemez), `directory_group` (`target_id`) veya `directory_user` (`target_username`): `user_policy_assignments` içinde kişi başına ilkeler. Kişilere yönelik bir sürüm yalnızca HKCU kayıt defteri kuralları içerebilir (`UserPolicyDelivery::assertAssignable`). `DELETE .../user-assignments/{assignmentId}` kişi başına bir atamayı kaldırır (zaten yazılmış değerler profillerde kalır).
- Kişi başına teslimat (`App\Services\Policies\UserPolicyDelivery`): ajan 1.9.0, oturum açmış etki alanı hesaplarını gönderir (`POST /api/v1/device/signed-in-users`, `accounts[]` = `DOMAIN\user`, en fazla 50, yalnızca adlar, değiştiklerinde ve her 30 dakikada bir). Her hesap, etkin bir dizin kişisiyle eşleştirilir (o sAMAccountName'e sahip DMS tarafından yönetilen AD hesabı, yoksa aynı kullanıcı adı); onların (iç içe) grupları sürümleri belirler; bir sürüm için hesap kümesi değiştiğinde bilgisayar için `user_scope.accounts` içeren bir `apply_policy` işi kuyruğa alınır (`device_user_policy_deliveries`) ve `GET /device/policies` bu sürümleri listeler, böylece sapma denetimleri bunları korur. Ajan kuralları yalnızca o kişilerin yüklü kovanlarına uygular ve HKCU kayıt defteri kuralı olmayan her kuralı reddeder. Denetim `policy.user_scope.delivered`, `policy.user_assignment.create.web|delete.web`.
- `DELETE /admin/policies/{policyId}/versions/{versionId}` -> ilke sürümünü sil
- `POST /admin/policies/{policyId}/versions/{versionId}/assignments` -> ilke sürümünü ata
- `DELETE /admin/policies/{policyId}/versions/{versionId}/assignments/{assignmentId}` -> ilke atamasını kaldır
- `POST /admin/policies/{policyId}/versions/{versionId}/privileged/request` -> ayrıcalıklı bir sürümü kendi parolanızla onaylayın (`policies.write` + `policies.privileged_execute`, `reason` ve `confirm_password` zorunlu): istek kaydedilir ve tek adımda sizin adınıza onaylanır, sürüm hemen gönderilebilir
- `POST /admin/policies/{policyId}/versions/{versionId}/privileged/approve` -> açık bir isteği (API veya bir katalog hazır ayarı tarafından otomatik oluşturulan) tam içerik için onayla (`policies.privileged_execute`, `reason` ve `confirm_password` zorunlu; yazar veya isteyen yapabilir)
- `POST /admin/policies/{policyId}/versions/{versionId}/privileged/reject` -> reddet (`policies.privileged_execute`, gerekçe zorunlu)
- `POST /admin/policies/{policyId}/versions/{versionId}/privileged/cancel` -> acil iptal: sürümün kuyruktaki veya teslim edilmemiş her `apply_policy` işini iptal eder ve onayını geri alır (`policies.privileged_execute`, gerekçe zorunlu)

Sürekli uygulama (ajan 1.9.0+, `Dms.Agent.Core.Policies`):
- Bir cihaz bir ilke sürümünü uyguladığında (`policy_version_id` ile `apply_policy`), ajan sunucunun imzaladığı komutu geldiği haliyle saklar (`PolicyEnforcementStore`, ajan güvenlik dizini altında sürüm başına bir `SignedStateFile`); sürüm için bir temizleme komutu bunu kaldırır. Yerelde yazılan hiçbir şey asla uygulanmaz: her okuma imzayı, yük özetini, cihazı ve yaşı yeniden doğrular (`DMS_POLICY_ENFORCEMENT_MAX_AGE_DAYS`, varsayılan 180; sunucu ilkeyi yeniden gönderene kadar daha eski kopyalar bırakılır).
- `PolicyDriftMonitor` her `DMS_POLICY_DRIFT_INTERVAL_MINUTES` dakikada çalışır (varsayılan 30, en az 5, 0 = kapalı). Hangi sürümlerin hâlâ atanmış olduğunu `GET /api/v1/device/policies` ile sorar ve diğerlerini bırakır (çevrimdışıyken: korur), kuralları hiçbir şeyi değiştirmeden denetler, türü tekrarlamak için güvenliyse (`registry`, `windows_update`, `firewall`, `dns`, `time`, `device_control`, `remote_desktop`; `DMS_POLICY_DRIFT_REMEDIATE=false` ile kapalı) sapan kuralları geri ayarlar, yeniden denetler ve durum değiştiğinde veya bir şey onarıldığında `POST /api/v1/device/compliance-report` gönderir (`details.source = drift_monitor`, `drifted`, `repaired`, `still_drifted`).
- Aynı kayıt defteri değerini farklı ayarlayan iki saklı ilke her çalıştırmada birbirini geri alır: bu tür değerler `conflicts` olarak raporlanır ve bir ilke değiştirilene veya sunucuda kaldırılana kadar asla onarılmaz.
- Denetlenir ama asla değiştirilmez: `local_group`, `bitlocker`, `network_adapter` ve denetim modundaki kurallar. İzleyici tarafından hiç çalıştırılmayanlar: `command`, `scheduled_task`, `uwf`, `reboot_restore_mode`, `workstation_protection`, `app_control`, `baseline_profile`.
- Kullanıcı başına kayıt defteri kuralları (`HKCU\…`): ajan SYSTEM olarak çalışır, bu nedenle böyle bir kural SYSTEM'in kendi kovanına değil, oturum açmış her kişinin kovanına (yerel, etki alanı ve Entra ID hesaplarının `HKEY_USERS\<SID>` kaydı) uygulanır. Kimsenin oturum açmamış olması hata değildir; sonradan oturum açanlar kuralı sonraki sapma denetiminde alır. Yüklü olmayan profillere asla dokunulmaz (DMS başka bir kişinin `NTUSER.DAT` dosyasını yüklemez).

Ayrıcalıklı yürütme (komutlar SYSTEM olarak çalışır):
- Herhangi bir uygulama veya kaldırma kuralı serbest biçimli bir komut çalıştırabiliyorsa bir ilke sürümü **ayrıcalıklıdır**: `command`, komut, betik veya işlem adımları olan `scheduled_task`, `reboot_restore_mode`/`uwf` içindeki `reboot_command`, bir `baseline_profile` içinde iç içe geçen her şey veya `command`/`script` taşıyan bilinmeyen bir kural türü. Her komut metni, DMS'nin katalogda sunduğu metinlerden biriyle tam olarak aynıysa (normalleştirilmiş metnin SHA-256 değeri; bir düzenleme onu ayrıcalıklı yapar) **denetlenmiştir**. Geri kalan her şey **standarttır**.
- Ayrıcalıklı kurallar yazmak veya düzenlemek (sayfalar, API, katalog hazır ayarları) `policies.privileged_execute` iznini gerektirir. Sıradan ilke yöneticileri denetlenmiş hazır ayarları ve komut olmayan her kural türünü kullanmaya devam eder.
- Ayrıcalıklı bir sürüm, yalnızca tam içeriğinin onayı (bir yöneticinin kendi parolasıyla doğrulanan) geçerli olduğu sürece cihazlara gönderilir (atama, uzlaştırma, yeniden çalıştırma, kaldırma, Görevler sayfası, API). Onay, uygulama ve kaldırma kurallarının SHA-256 değeri, bir gerekçe ve bir son kullanma tarihiyle `approval_requests` içinde saklanır (`request_type = policy_privileged_exec`; `DMS_POLICY_PRIVILEGED_APPROVAL_DAYS`, varsayılan 7, ilk gönderime kadar sayılır). Yazar onaylayabilir; ikinci kişi kuralı yoktur (eski `DMS_POLICY_PRIVILEGED_REQUIRE_SECOND_PERSON` ayarı kaldırıldı). Yanlış parola hiçbir şeyi değiştirmez ve denetlenir (`policy.privileged.denied`; başarıda `.confirmed`).
- Teslimat denetimi (`PrivilegedExecutionService::blockDelivery`, her girişte): bir apply_policy yükündeki komut, sunulan metin, işin sürümünün bir komutu veya o sürümün DMS'nin kendi gönderim biçimi (`PolicyDispatchService::dispatchRules`: zamanlanmış görev tırnakları `\"` olarak kaçırılır, adımlar yeniden başlatınca geri yükleme seçeneklerinden oluşturulur) olmalıdır; aksi halde çalıştırma iptal edilir (`payload_not_in_version`). Ayrıcalıklı komutu olmayan bir sürüm onay gerektirmez.
- Kaldırma kuralları: bir `command` kuralının otomatik kaldırması yoktur (yalnızca sürümün tanımladığı `remove_rules` çalışır); `reboot_restore_mode` kaldırma kuralları, cihazın başka bir etkin ilkesinde aynı türde bir kural yoksa olduğu gibi gönderilir; bir `device_control` kuralı anahtar anahtar geri alınır (`PolicyRemovalRuleBuilder::deviceControlReverseConfig`: adı geçen her depolama sınıfı `allow` olur, `deny_all` false olur, ayarladığı her aygıt kurulum listesi `[]` olur, `layered` false olur), sürümün tüm kaldırma kuralları tek bir kuralda birleştirilir ve cihazın başka bir etkin ilkesinin ayarladığı anahtarlar dışarıda bırakılır; bir `windows_update` kuralı 8 ile 17 arası etkin saatlerle (Windows varsayılanı; kişinin daha önce seçtiği değer hatırlanmaz) ve yazdığı her Windows Update ilke değeri (AUOptions, NoAutoRebootWithLoggedOnUsers, ertelemeler, WSUS değerleri) için `registry` `ensure: absent` ile geri alınır, başka bir etkin windows_update ilkesinin yazdığı değerler korunur ve 0.11.1 öncesi saklanan kaldırma (zorlanan `update_source: microsoft`) yok sayılır; bir `firewall` kuralı, eklediği adlandırılmış kurallar silinerek geri alınır (`ensure: absent`, başka bir etkin ilkenin eklediği bir ad asla), başka bir etkin güvenlik duvarı ilkesinin durumu veya `on` ile (kaldırma güvenlik duvarını asla kapatmaz). Ajan, adlandırılmış bir güvenlik duvarı kuralını eklemeden önce siler (netsh `add rule` her yeniden uygulamada kuralı çoğaltıyordu); adlar, bağlantı noktaları, protokol, profil ve program netsh'ten önce tırnaksız doğrulanır. Yeni Sürüm Yayımla, ilkenin son kural türü ve yapılandırmasıyla başlar (sayfa bunu gizlenmiş gösterecekse önceden doldurulmaz), yoksa aynı kısa adlı katalog hazır ayarıyla, yoksa "Kural türü seçin" ile (`PolicyRuleTypes::FORM_TYPES` form ve doğrulaması için tek listedir). Bir cihazın son `app_control` ilkesini kaldırmak `app_control_remove` işini kuyruğa alır (öncelik 190); kayıt defteri kaldırmaları, `PolicyRemovalRuleBuilder::REGISTRY_WINDOWS_DEFAULTS` içindeki Windows değerleri (USBSTOR, AppIDSvc başlangıç türü, Winlogon Shell, CachedLogonsCount, EnableLUA, fDenyTSConnections, ClearPageFileAtShutdown) dışında değeri siler; bunlar Windows varsayılanlarını alır.
- Bir Windows laboratuvar bilgisayarında test edilen yerleşik hazır ayarlar (2026-12-08): DNS/IPv4 statik (örnek adresler), UWF, İş İstasyonu Koruması ve Uygulama Denetimi zorlama dışındaki her hazır ayar DMS ile uygulandı ve kaldırıldı.
- Uzlaştırma (bir atama kaldırıldıktan, bir grup değiştikten vb. sonra), aynı sürüm, öncelik ve kurallara sahip kuyruktaki bir iş hedefin her cihazı için beklerken bir sürümü yeniden kuyruğa almaz. Bir atamayı kaldırmak, cihaz sürümü hâlâ bir grup aracılığıyla almıyorsa o sürümün cihazdaki bekleyen uygulama çalıştırmalarını iptal eder (`last_error` nedenini söyler).
- Ayrıcalıklı bir sürüm, "Bu geniş kapsamı onaylıyorum" kutusu işaretlenmedikçe `DMS_POLICY_PRIVILEGED_MAX_DEVICES` (varsayılan 25) cihazdan fazlasına atanamaz.
- Komut metni 15000 karakterle sınırlıdır, NUL veya denetim karakterleri içeremez ve bir `command` kuralının zaman sınırı vardır (30 ile 3600 saniye arası, ajanda varsayılan 10 dakika; aşıldığında işlem ağacı sonlandırılır).
- Sayfalardaki, denetim satırlarındaki ve saklanan iş sonuçlarındaki komut metni maskelenir (`-Password x`, `password=`, `/p:`, `ConvertTo-SecureString '...'`, taşıyıcı belirteçler, URL kimlik bilgileri). İmzalı iş yükü gerçek komutu korur.
- Denetim eylemleri: `policy.privileged.classification_changed`, `.approval_requested`, `.approved`, `.rejected`, `.approval_refused`, `.approval_invalidated`, `.approval_expired`, `.dispatch`, `.dispatch_blocked`, `.cancelled`, `.write_denied`.
- Yükseltme: bu sürümden önce zaten atanmış veya gönderilmiş sürümler, eski haklarla tanınan bir onay sayesinde çalışmaya devam eder (düzenlenene kadar); hiç kullanılmamış sürümlerin ilk gönderimi için onay gerekir.

Geçerli denetleyici doğrulamasında desteklenen ilke kural türleri:
- `firewall`
- `remote_desktop` (`enabled` varsayılan true, `allow_from` varsayılan `["localsubnet"]`: `localsubnet`, bir IPv4/IPv6 adresi, öneki en az 1 olan bir CIDR bloğu veya bir a-b aralığından 1 ile 32 girdi; `any` ve /0 reddedilir). Ajan `fDenyTSConnections` değerini ayarlar ve bilgisayarın gerçekten kullandığı RDP bağlantı noktası (`WinStations\RDP-Tcp\PortNumber`, varsayılan 3389) için iki gelen Windows Güvenlik Duvarı kuralı, "DMS Remote Desktop (TCP-In)" ve "(UDP-In)", ekler veya günceller; tüm profiller, yalnızca `allow_from` kaynaklarından. Uzak Masaüstü'nü kapatan bir Grup İlkesini (Terminal Services ilke değeri `fDenyTSConnections=1`) onunla savaşmak yerine uyumsuz olarak raporlar. `enabled: false` Uzak Masaüstü'nü kapatır ve her iki kuralı da siler; bir etkinleştirme ilkesini kaldırmak tam olarak bunu kuyruğa alır. Sapma izleyicisi bunu denetler ve onarır (Uzak Masaüstü yeniden kapalı, bir DMS kuralı silinmiş); elle devre dışı bırakılan bir DMS kuralı algılanmaz (netsh çıktısı yerelleştirilmiştir), sonraki uygulama onu geri ayarlar. "Enable Remote Desktop" katalog hazır ayarı 0.12.1'den beri bu türü kullanır (öncesinde yalnızca kayıt defteri değerini ayarlıyordu; böylece Genel bir ağdaki bilgisayar 3389'u dinliyor, Windows Güvenlik Duvarı ise her bağlantıyı düşürüyordu).
- `dns`
- `network_adapter`
- `registry`
- `bitlocker`
- `local_group`
- `windows_update`
- `scheduled_task`
- `command`
- `baseline_profile`
- `reboot_restore_mode`
- `uwf`
- `workstation_protection` (yalnızca yapılandırma: zaten bir moda sahip bir cihazın dondurma veya çözme modunu asla değiştirmez; bkz. 1.12)

### 1.8 İşler ve Operasyonlar
- `GET /admin/jobs` -> işleri listele
- `GET /admin/jobs/{jobId}` -> iş ayrıntısı
- `POST /admin/jobs` -> iş oluştur/kuyruğa al
- `POST /admin/jobs/{jobId}/rerun` -> işin tamamını yeniden çalıştır (İş İstasyonu Koruması işleri için reddedilir)
- `POST /admin/job-runs/{runId}/rerun` -> belirli bir çalıştırmayı yeniden çalıştır (İş İstasyonu Koruması işleri için reddedilir)
- `POST /admin/jobs/store-clear` -> iş geçmişinin anlık görüntüsünü al ve temizle
- `POST /admin/ops/settings` -> çalışma zamanı denetimlerini güncelle
- `POST /admin/ops/rotate-signing-key` -> komut imzalama anahtarını döndür

Geçerli doğrulamada desteklenen arayüz iş türleri:
- `install_package`
- `uninstall_package`
- `install_msi`
- `install_exe`
- `install_custom`
- `install_archive`
- `uninstall_msi`
- `uninstall_exe`
- `uninstall_archive`
- `apply_policy`
- `run_command`
- `create_snapshot`
- `restore_snapshot`
- `update_agent`
- `uninstall_agent`
- `reconcile_software_inventory`

Komut işleri (`run_command`) betiklerini ajanın haklarıyla (SYSTEM) çalıştırır ve yöneticinin kendi parolasını gerektirir (`App\Services\Jobs\PrivilegedJobApproval`; ikinci kişi yoktur):
- Her yeni `run_command` işi, onu ne oluşturursa oluştursun (Görevler sayfası, `POST /api/v1/admin/jobs`, bir düzeltme geri alması, otonom yanıt, bir yeniden çalıştırma), `awaiting_approval` durumuyla oluşturulur (`DmsJob` üzerindeki model kancası, güvenlik ağı). Görevler sayfası (`confirm_password` ile) ve API (`confirm_password` ve `reason` ile) işi bekletilmiş olarak oluşturur ve aynı istekte yöneticinin adına kaydedilen bir onayla serbest bırakır; böylece iş hemen kuyruğa alınır; yanlış parola hiçbir şey oluşturmaz. Giriş, bekletilen bir işi asla teslim etmez ve kuyruktaki bir `run_command` işi için tam içerik özeti (iş türü, hedef, yük) için onaylı bir isteğin bulunduğunu da denetler; onaydan sonra değişen bir iş teslim edilmez.
- Elle bir tane yazmak `policies.privileged_execute` izni, bir gerekçe (formda `approval_reason`, API gövdesinde `reason`; 403 `privileged_permission_required`, 422 `reason_required`) ve yöneticinin kendi parolasını (`confirm_password`) gerektirir; bu, onaylı bir `approval_requests` satırı kaydeder (`request_type=job_privileged_exec`). `confirm_password` olmayan bir API isteği işi bekletilmiş bırakır.
- `POST /admin/jobs/{id}/request-approval` ve `POST /admin/jobs/{id}/decide` ile `POST /api/v1/admin/jobs/{id}/decide` (`decision=approve|reject`, `reason` ve onaylamak için `confirm_password`; `policies.privileged_execute`) bekletilen bir işi onaylar (otomasyonun, yapay zekânın veya bir geri almanın oluşturduğu iş de dahil). Oluşturan kişi onaylayabilir. Onaylamak işi kuyruğa alır; reddetmek işi ve çalıştırmalarını iptal eder.
- `policies.privileged.job_approval_ttl_hours` (24) içinde onaylanmayan bekletilmiş bir iş, çalıştırmalarıyla birlikte sona erer (temizlik, sayaç `approval_expired`).
- İş Detayı, betiği parolalar ve belirteçler maskelenmiş olarak gösterir; denetim satırları (`job.create.web`, `job.create`, `job.privileged.confirmed|denied|approved|rejected|expired`) maskelenmemiş betiği asla içermez.
- Ajanın kendi kapısı kalır: `run_command` yalnızca imzalı bir ajan ilkesinin etkinleştirdiği yerde ve yalnızca izin verilen betik özetleri için çalışır.

Koruma iş türleri (`protection_*`, `power_action`, `notify_users`, `wake_on_lan`) bu listede yoktur. Burada veya `POST /api/v1/admin/jobs` aracılığıyla oluşturulamazlar (`403 protection_job_type_reserved`):
izinlerin, onayların ve denetimin geçerli olması için İş İstasyonu Koruması'nı (1.12) kullanın. Görevler sayfası ve İş Detayı, bir koruma işi için Yeniden Çalıştır düğmesi göstermez ve yukarıdaki iki yeniden çalıştırma rotası, "Workstation Protection jobs cannot be re-run here. Send the action again from Workstation Protection, where its permissions and approvals apply." hatasıyla onu reddeder (`freeze/docs/IMPLEMENTATION_STATUS.md`, bulgu S-1). İş Detayı ve `GET /api/v1/admin/jobs`, bir `protection_set_local_password` işinin yükündeki konsol parolası özetini `[redacted]` olarak gösterir (bulgu S-2).

İş temizliği (`App\Services\Jobs\JobHousekeeping`, her 15 dakikada `dms:jobs:housekeeping` komutu) hiçbir işin sonsuza dek açık kalmamasını sağlar. Kapatılan her çalıştırma `finished_at` değerini ve nedenini `last_error` içinde alır:
- Bir cihazı silmek (hem yöneticinin zorla silmesi hem de başarılı bir ajan kaldırmasından sonraki temizleme), yalnızca o cihazı bekleyen işleri iptal eder; başka cihazları olan işler kalan çalıştırmalarından toplanır.
- Artık var olmayan cihazların açık çalıştırmaları ve zaten iptal edilmiş veya süresi dolmuş bir işin bekleyen çalıştırmaları -> `cancelled`.
- İşin `expires_at` zamanından sonra hâlâ `pending` olan çalıştırmalar (giriş bunları asla teslim etmez) -> `expired`.
- `jobs.stale_running_hours` (denetim düzlemi ayarı, varsayılan 24, 1 ile 720 arası) sonra hâlâ sonuç vermeyen `acked` veya `running` çalıştırmalar -> `expired`. Cihazın sonradan doğrudan gönderdiği gerçek bir sonuç bunun yerine yine geçer (bir dal aktarıcısı üzerinden iletilen geç sonuç yok sayılır).
- Hiç çalıştırması olmayan ve bir saatten eski `queued` veya `running` işler -> `cancelled`. Onay bekleyen işlere dokunulmaz.
- İş İstasyonu Koruması komutları hariç tutulur: onlara `ProtectionCommandService::expireStale()` bakar.
Giriş, işi `cancelled` veya `expired` olan bir çalıştırmayı asla teslim etmez. İş durumu toplaması: herhangi bir açık çalıştırma -> `queued`; herhangi bir başarısız -> `failed`; hepsi başarılı -> `success`; aksi halde `expired` veya `cancelled`. Görevler sayfası, çalıştırması olmayan bir işin saklı durumunu korur.

### 1.9 Ajan Dağıtımı
- `GET /admin/agent` -> ajan dağıtım sayfası
- `POST /admin/agent/releases` -> sürüm yapıtını yükle
- `POST /admin/agent/releases/autobuild` -> sürümü depodan derle (sürüm en az `AgentVersionGuard::SOURCE_FEATURE_LEVEL`, 1.10.0 olmalıdır; bu, herhangi bir özelliğin gerektirdiği en yüksek asgari ajandır; form en yeni sürümün bir yama üstünü önerir)
- `POST /admin/agent/releases/{releaseId}/activate` -> sürümü etkinleştir
- `DELETE /admin/agent/releases/{releaseId}` -> sürümü sil
- `POST /admin/agent/releases/generate` -> imzalı yükleyici URL'si/betiği oluştur
- `POST /admin/agent/push-update` -> güncelleme işini gönder
- `POST /admin/agent/test-connectivity` -> yükleyici yolu için API bağlantısını sına
- `POST /admin/agent/backend/start` -> isteğe bağlı yerel arka uç yardımcısını başlat
- `GET /admin/agent/backend/status` -> arka uç yardımcısı durumu

### 1.10 Dokümanlar, Notlar, Profil, Ayarlar, RBAC, Denetim
- Diller: her yönetici sayfası İngilizce ve Türkçe sunulur (Profil > Dil, kullanıcı başına ve oturumda saklanır). `ApplyLocalizedUiStrings`, oluşturulan HTML'yi `App\Support\UiTextLocalizer` ve `backend/lang/tr/runtime.php` (gezinme ve ortak sözcükler) ile `lang/tr/runtime/*.php` (çeviri turlarından üretilen `pages.php`, `docs.php`, `messages.php`; elle bakımı yapılan `manual.php`) tümce sözlükleriyle çevirir: İngilizce tümce => Türkçe, sayı için `#` (`#1`, `#2` yeniden sıralar). Önce tüm metin, sonra sayı şablonu, sonra sözcük sınırlarında en uzun tümceler; ancak yalnızca geride İngilizce kalmadığında (aksi halde metin yarı çevrilmiş olmak yerine İngilizce kalır: "Taşı to Open", bir kişinin adı içinde çevrilmiş bir sözcük); " · ", " | ", " - ", " — " veya ": " ile birleştirilen parçalardan oluşan bir metin (bir sayfa başlığı ve kuruluş adı, bir etiket ve bir değer) parça parça çevrilir; her parça ya bütünüyle ya hiç çevrilmez. Laravel'in doğrulama iletileri `lang/tr/validation.php` dosyasından gelir; kod, `pre`, form alanları ve betikler çevrilmez; yalnızca tam olarak bilinen bir tümce olan betik dizgisi değişmezleri bunun dışındadır. `tests/Feature/Web/TurkishCoverageTest.php` her yönetici sayfasını oluşturur ve geride kalan İngilizce için başarısız olur; `DMS_I18N_REPORT=<file.json> php artisan test --filter=TurkishCoverageTest` eksik tümceleri sayfalarıyla listeler.
- `GET /admin/getting-started` -> Başlarken denetim listesi (`App\Services\Setup\GettingStartedGuide`): dört bölümde 16 adım, her biri gerçek durumdan okunan `{key, done, optional, skipped, managed, detail}`. `GET /admin/getting-started/go/{step}` adımı oturumda hatırlar (yerleşim sonra "Başlarken'e dön" çubuğunu gösterir) ve sayfasına yönlendirir; `POST /admin/getting-started/leave` bu çubuğu kapatır. `POST /admin/getting-started/steps/{step}/skip|unskip` ve `POST /admin/getting-started/production` (`ready=1|0`, gerekli bir adım eksikken reddedilir) `settings.manage` ister ve denetim kaydına yazılır (`setup.step.skipped|unskipped`, `setup.production_ready.confirmed|withdrawn`). `POST /admin/getting-started/banner` (`hidden=1|0`) oturum açmış yönetici için Genel bakış bandını gizler veya gösterir. Denetim düzlemi ayarlarında `onboarding.skipped`, `onboarding.production_ready` ve `users.onboarding.<id>` olarak saklanır.
- `GET /admin/docs` -> doküman sayfası
- `GET /admin/notes` -> notlar sayfası
- `POST /admin/notes` -> not oluştur
- `PATCH /admin/notes/{noteId}` -> notu güncelle
- `DELETE /admin/notes/{noteId}` -> notu sil
- `GET /admin/profile` -> profil sayfası
- `POST /admin/profile` -> profili güncelle
- `POST /admin/profile/mfa/setup` -> MFA kurulumu oluştur
- `POST /admin/profile/mfa/enable` -> MFA'yı etkinleştir
- `POST /admin/profile/mfa/disable` -> MFA'yı devre dışı bırak
- `GET /admin/settings` -> ayarlar sayfası
- `GET /admin/settings/organization` -> kuruluş temel bilgileri. **Saat dilimi** (`org.timezone`) uygulamanın saat dilimidir: başlangıçta uygulanır; böylece DMS'nin gösterdiği, zamanladığı ve yerel olarak sakladığı her tarih ve saat onu kullanır.
- `GET /admin/security-hardening` -> güvenlik komuta merkezi
- `GET /admin/security-command-center` -> güvenlik komuta merkezinin takma adı
- `GET /admin/settings/branding` -> markalama ayarları sayfası
- `POST /admin/settings/branding` -> markalamayı güncelle
- `POST /admin/settings/signature-bypass` -> imza atlatma ilkesini güncelle
- `POST /admin/settings/auth-policy` -> kimlik doğrulama sertleştirme ilkesini güncelle
- `POST /admin/settings/https-app-url` -> HTTPS uygulama URL'sini güncelle
- `POST /admin/settings/environment-posture` -> ortam duruşunu güncelle
- `GET /admin/access` -> erişim kontrolü sayfası
- `POST /admin/access/users` -> personel kullanıcısı oluştur
- `POST /admin/access/roles` -> rol oluştur
- `PATCH /admin/access/roles/{roleId}/permissions` -> rol izinlerini güncelle
- `DELETE /admin/access/roles/{roleId}` -> rolü sil
- `PATCH /admin/access/users/{userId}/roles` -> kullanıcı rollerini ata
- `GET /admin/audit` -> denetim günlüğü sayfası (filtreler `action` (içerir), `user`, `from`, `to` (YYYY-MM-DD); eylemi yapanlar adıyla gösterilir; sondan sonraki bir sayfa bunu belirtir)
- `GET /admin/intelligence/health` -> filo sağlığı genel bakışı
- `GET /admin/intelligence/risk` -> risk paneli
- `GET /admin/intelligence/incidents` -> olay gezgini
- `GET /admin/intelligence/assistant` -> asistan çalışma alanı (yanıtlar sayfa dili ne olursa olsun İngilizce yazılır; çevrelerindeki başlıklar ve etiketler çevrilir; önerilen bir soru sayfa dilinde gönderilir)
- `POST /admin/intelligence/autonomous/policies` ve `PATCH .../policies/{id}` -> otonom yanıt ilkeleri; bir `group` veya `device` kapsamı, bu kuruluşun var olan bir grup veya cihaz UUID'sini belirtmelidir (aksi halde bir `scope_id` doğrulama hatası), `global` kimlik almaz
- Herkese açık istek formu (`/helpdesk/request/{token}`): IP başına hız sınırlı, gizli bir bal küpü alanı ve yaklaşık 2 saniyelik asgari doldurma süresi vardır; daha hızlı gönderilen form "Your request was not sent. Please send it again." iletisiyle reddedilir ve yazılanları korur
- `GET /admin/intelligence/remediation` -> düzeltme kuyruğu
- `GET /admin/intelligence/approvals` -> onay merkezi
- `GET /admin/intelligence/actions` -> düzeltme eylem geçmişi
- `GET /admin/intelligence/autonomy` -> otonomi ilkesi sayfası
- `GET /admin/intelligence/tuning` -> Otonomi sayfasına 301 yönlendirmesi (ayar sayfası kaldırıldı; hiçbir ayarlama uygulanmaz)

### 1.11 İmzalı/Harici İndirmeler
- `GET /agent/releases/{releaseId}/download` -> imzalı ajan sürümü indirmesi
- `GET /agent/releases/{releaseId}/install-script` -> imzalı yükleyici betiği
- `GET /agent/releases/{releaseId}/install-launcher` -> imzalı yükleyici başlatıcısı
- `GET /packages/files/{packageFileId}/download` -> imzalı paket dosyası indirmesi
- `GET /packages/files/{packageFileId}/download-public` -> herkese açık paket dosyası indirmesi

### 1.12 İş İstasyonu Koruması (DMS Freeze)
Kaynak: `backend/routes/web.php` (`admin.protection.*`), `backend/app/Http/Controllers/Web/Protection/*`.
Her rota bir `permission:protection.*` kısa adı taşır. Sayfalar `protection.view` gerektirir; eylemler eylemin iznini
(`protection.operate`, `.manage`, `.recovery`, `.releases`) gerektirir. REST karşılığı `freeze/docs/api/DMS_PROTECTION_API.md` dosyasında belgelenmiştir.
- `GET /admin/protection` -> genel bakış: koruma durumuna göre cihazlar, motor sürümleri, yaklaşan bakım, son komutlar ve olaylar
- `GET /admin/protection/devices` -> korunan cihazlar listesi (durum sekmeleri, filtreler, sıralama, toplu eylemler) (`protection.view`)
- `GET /admin/protection/devices/{deviceId}` -> tek cihaz: rapor, birimler, kaplama, hatalar, olaylar, komut geçmişi, kurtarma kodu formu ve "Saklanan anahtarı unut"
- `POST /admin/protection/devices/{deviceId}/recovery-key/forget` -> bir cihazın saklanan kurtarma anahtarını unut; böylece motorunun teslim ettiği sonraki anahtar ilk anahtar olarak saklanır (`protection.recovery`, 5 ile 500 karakter arası bir gerekçe, denetlenir; yalnızca bir `recovery_key_refused` olayından sonra sunulur ve izin verilir, bkz. `freeze/docs/RECOVERY_GUIDE.md` R9)
- `GET /admin/protection/groups` ve `GET /admin/protection/groups/{groupId}` -> grup başına durum ve grup üyeleri üzerindeki eylemler
- `GET /admin/protection/policies` -> koruma ilkeleri (`workstation_protection` kuralları); `POST /admin/protection/policies/validate` bir yapılandırmayı kaydetmeden denetler (`protection.manage`)
- `GET /admin/protection/volumes` -> birim başına yeniden başlatınca geri yükleme (değişiklikler `protection.manage` gerektirir)
- `GET /admin/protection/persistent-storage` -> kalıcı alanlar (geçerli motor sürümü boş olmayan listeleri reddeder)
- `GET /admin/protection/schedules` (sekmeler: zamanlamalar, geçmiş, yasak pencereler, şimdi) -> bakım zamanlamaları; `GET .../schedules/create`, `POST .../schedules`, `GET|PUT|DELETE .../schedules/{id}`, `POST .../schedules/{id}/toggle`, `POST .../schedules/preview`, `POST|PUT|DELETE .../blackouts` (`protection.manage`)
- `GET /admin/protection/events` -> filtreler ve günlük eğilimle koruma olayları
- `GET /admin/protection/recovery` -> anahtar kapsamı, onay gelen kutusu, verilen kodlar; `POST /admin/protection/recovery/response` -> kurtarma kodu yanıtı, bir kez gösterilir (`protection.recovery`, hız sınırlı; acil kurtarma, `confirm_password` içinde yöneticinin kendi parolasını gerektirir ve kod hemen verilir, denetlenir; ikinci kişi yoktur)
- `GET /admin/protection/releases` -> motor sürümleri (sürücü sürümü yoktur); `POST .../releases`, `PATCH|DELETE .../releases/{id}`, `POST .../releases/{id}/activate|retire` (`protection.releases`)
- `POST /admin/protection/releases/build` -> motoru şimdi bu sunucuda derle (`protection.releases`, 10 dakikada en fazla 6). Zamanlayıcı çalışıyorsa sonraki dakikaya sıraya alınır; çalışmıyorsa istek sırasında derlenir. `GET /admin/protection/releases/build-status` (`protection.view`) -> sayfanın derleme sürerken sorguladığı JSON `{status, version, message}`. Sürümlerin bir `origin` alanı vardır: `upload`, `registered` veya `server_build`.
- `GET /admin/protection/reports` -> bakım ve komut sonuçları, dikkat sayıları
- `GET /admin/protection/settings` -> sınırlar, eşikler ve konsol parolası; `POST .../settings`, `POST|DELETE .../settings/local-password` (`protection.manage`)
- `POST /admin/protection/actions` -> seçili cihazlarda bir eylem başlat (hemen çalışır veya bir inceleme açar); `GET|POST /admin/protection/actions/review/{token}` -> inceleme (cihaz sayısı, etki, gerekçe) ve onay
- `GET /admin/protection/batches/{batchId}` -> tek bir isteğin oluşturduğu her şey; `POST .../commands/{id}/cancel`; `POST .../approvals/{id}/approve|reject` (onaylamak yöneticinin kendi parolasını gerektirir)
- `GET /admin/protection/readiness` -> Native hazırlığı: bu kurulumun kayıtlarından ölçülen on ölçüt (dönüştürülen bilgisayarlar, dondurma ve çözme döngüleri, kaldırma ve kurtarma önyükleme testleri, HTTPS, hatalar), "Karşılandı" veya "Henüz değil" ve kanıtla (`protection.view`). DMS "deneysel" etiketini kendiliğinden asla kaldırmaz.
- Mevcut sayfalara kancalar: Cihaz Detayı üzerinde bir İş İstasyonu Koruması kartı ve İş Detayı üzerinde "yeniden başlatmada atıldı" uyarısı.

### 1.13 Grup İlkesi (Samba AD)
Kaynak: `backend/routes/group-policy.php` (`admin.gpo.*`), `backend/app/Http/Controllers/Web/GroupPolicy/*`, `backend/app/Services/GroupPolicy/*`, `backend/config/gpo.php`.
Modül yalnızca etkin bir `samba_ad` entegrasyonu varken bulunur (ara katman `module.gpo`): aksi halde menü, yardım ve ayar bağlantıları gizlenir, her rota 404 yanıtı verir ve `dms:gpo:tick` yalnızca bekleyen Grup İlkesi işlerini iptal eder. Sayfalar `gpo.view` gerektirir; her değişiklik `gpo.manage` gerektirir (dakikada 20 ile sınırlı; kurulum ve toplu bilgisayar işleri dakikada 5). Her değişiklik `gpo_changes` içine (çalışmadan önce bekliyor, sonra başarılı veya başarısız, önce/sonra, gizli bilgi yok) ve denetim günlüğüne `gpo.<action>` olarak yazılır.
- `GET /admin/group-policy` -> durum, sürüm, bağlantılar, uygulanan bilgisayarlar ve çakışma uyarılarıyla GPO'lar; `POST .../gpos` oluştur; `POST .../gpos/{guid}/rename|status|delete` (silme önce bir `samba-tool gpo backup` alır ve yazılan adı gerektirir). Default Domain Policy ve Default Domain Controllers Policy salt okunurdur.
- `POST /admin/group-policy/gpos/{guid}/copy` (`name`) -> DMS'nin düzenleyebildiği kayıt defteri ayarlarıyla (oluştur + yükle) yeni, bağlanmamış bir GPO; güvenlik ayarları, betikler ve kayıt defteri olmayan diğer bölümler kopyalanmaz ve ileti kaç tanesinin dışarıda kaldığını söyler. Yerleşik GPO'lar için de izin verilir (yalnızca okunurlar).
- `GET /admin/group-policy/gpos/{guid}` -> GPO ayrıntısı (sekmeler Ayarlar, Bağlantılar, Durum, Geçmiş, Bilgisayarlar); `POST .../gpos/{guid}/settings` eklenen, değişen ve kaldırılan girdileri kaydeder (sayfa okunduktan sonra GPO `versionNumber` değiştiyse reddedilir; asla `--replace` kullanmaz); `POST .../gpos/{guid}/settings/read` bunları etki alanından yeniden okur.
- `GET /admin/group-policy/containers` ("Kuruluş yapısı", `?ou=<DN>` bir OU seçer, `?ou=unplaced` hiçbir OU'da olmayan bilgisayarları) -> OU ağacı (`OuTree`: OU başına bilgisayarlar, DMS cihazları ve çevrimiçi durumlarıyla, bağlantı sayıları) ve seçili OU, bağlantıları ve ona ulaşan GPO'lar öncelik sırasıyla (etki alanından aşağı doğru zorunlu olanlar, sonra OU'nun kendisinden etki alanına veya devralmayı engelleyen ilk OU'ya kadar yukarı; kapatılmış bağlantılar dışarıda bırakılır); `POST .../containers/ou/rename` ve `.../containers/ou/move` bir OU'yu içeriğiyle yeniden adlandırır veya taşır (`samba-tool ou rename|move`; asla Domain Controllers OU'su, "DMS Service Accounts" veya yönetilen OU değil; asla kendi içine değil), `.../containers/ou/many` girintili bir ana hatlardan en fazla 40 OU oluşturur (var olanlar korunur), `.../containers/gpos` bir GPO oluşturur ve kapsayıcıya bağlar, `.../containers/computers/move` ayrıca `computers[]` alır (en fazla 25); `POST .../links` bağla, `.../links/update` zorunlu kıl veya devre dışı bırak, `.../links/move` bağlantı sırası, `.../links/delete` bağlantıyı kaldır, `.../containers/inheritance` devralmayı engelle (Domain Controllers OU'sunda reddedilir), `.../containers/ou` ve `.../containers/ou/delete` bir OU oluşturur veya siler (yalnızca boş olanı, asla korunmuş olanı değil), `.../containers/computers/move`, `.../containers/jobs` bir kapsayıcıdaki her bilgisayarı yeniler veya raporlar (en fazla 200).
- `GET /admin/group-policy/settings-list` -> yerleşik hazır ayarlar ve sizin kendi ayarlarınız; `POST .../settings-list`, `.../settings-list/{id}`, `.../settings-list/{id}/delete`.
- ADMX şablonları (`App\Services\GroupPolicy\AdmxImporter`): `POST .../settings-list/admx` (`admx` dosyası, isteğe bağlı `adml`), DMS'nin yazabildiği her ilke değerini (ilkenin kendi değeri Etkin/Devre dışı olarak ve boole, ondalık, metin ve sıralama öğeleri; Both sınıfı bir Bilgisayar ve bir Kullanıcı girdisi verir) `source = admx:<file>` ve kategori yoluyla `gpo_catalog_entries` içine ekler; listeler ve çok satırlı metin atlanır; listede zaten bulunan değerler iki kez eklenmez; bir dosyayı yeniden içe aktarmak onun yerine geçer; `POST .../settings-list/admx/delete` (`source`) bir şablonu kaldırır. Yalnızca veri olarak ayrıştırılır (DOCTYPE/varlık yok, ağ yok, 8 MB, 2500 girdi). Düzenleyici bunları "Imported Administrative Templates (ADMX)" altında, şablon kategorisi başına bir katlanır bölümle gösterir.
- Güvenlik filtreleme (`GpoFilters`): GPO'nun Filtreleme sekmesi, GPO nesnesinin SDDL'ini okur (`samba-tool dsacl get`); `POST .../gpos/{guid}/security-filter` (`sids[]`: etki alanı güvenlik grubu SID'leri ve/veya `S-1-5-11` Authenticated Users), yeni gruplar için `(A;CI;LCRPLORC;;;SID)(OA;CI;CR;edacfd8f-ffb3-11d1-b41d-00a0c968f939;;SID)` ekler ve artık seçilmeyen sorumluların yalnızca uygulama kuralını kaldırır (`dsacl set|delete`, kurallar DMS tarafından oluşturulur, `SambaToolCommands::gpoFilterAcl` tarafından denetlenir). Authenticated Users okuma erişimini korur (MS16-072). Yerleşik gruplar (S-1-5-32) ve yerleşik GPO'lar reddedilir; sonuç geri okunur ve karşılaştırılır. SYSVOL klasör izinleri değiştirilmez (Windows dizin nesnesiyle karar verir; GPMC bir fark bildirirse DC üzerinde `samba-tool ntacl sysvolreset` çalıştırın). Geçmiş/denetim eylemi `security_filter`.
- WMI filtreleri: `GET .../wmi-filters`, `POST .../wmi-filters` (`name`, `description`, `query[]`, `namespace[]`: en fazla 10 WQL `SELECT ... FROM` sorgusu), `CN=SOM,CN=WMIPolicy,CN=System` altına bir `msWMI-Som` nesnesi ekler (GPMC biçiminde `msWMI-Parm2`); `POST .../wmi-filters/{id}/delete` (bir GPO kullanırken reddedilir); `POST .../gpos/{guid}/wmi-filter` (`filter_id` veya boş), GPO'nun `gPCWQLFilter` değerini (`[domain;{id};0]`) karşılaştır-ve-değiştir olarak yazar. Eylemler `wmi_filter_create|delete|link`.
- Dışa/içe aktarma (`GpoTransfer`): `GET .../gpos/{guid}/export` `<name>.dms-gpo.json` dosyasını indirir (biçim `dms-gpo-export` v1: ad, bölümler açık/kapalı, düzenlenebilir kayıt defteri ayarları, WMI filtre adı ve sorguları, güvenlik filtresi grup adları; bağlantı yok); `POST .../import` (`name`, `kind` dms|registry_pol, `file`, Registry.pol için `class` MACHINE|USER, `with_filters`) yeni bir GPO oluşturur (asla üzerine yazmaz; kullanımdaki bir ad reddedilir), denetlenen ayarları yükler ve istenirse güvenlik filtresini grup adına göre (eksik gruplar raporlanır) ve WMI filtresini (eksikse oluşturulur) uygular. Registry.pol (`GpoRegistryPol`, bir GPMC yedeğinden PReg v1) REG_SZ/EXPAND_SZ/DWORD/QWORD değerlerini korur ve gerisini atlanmış sayar.
- `GET /admin/group-policy/history` -> tüm değişiklikler; `GET /admin/group-policy/devices/{deviceId}` -> bir bilgisayarın son raporu; `POST .../devices/{deviceId}/refresh` (`gpo_refresh`) ve `.../report` (`gpo_report`).
- `GET /admin/group-policy/connection` (`gpo.manage`) -> Etki alanı bağlantısı: `POST .../connection/host-key` SSH ana bilgisayar anahtarını okur, `.../connection/host-key/trust` onu sabitler, `.../connection/setup` etki alanının yerleşik Administrator oturumuyla otomatik kurulumu çalıştırır ("DMS Service Accounts" OU'sunu ve TLS üzerinden devredilmiş haklara sahip Windows oturum açma hesabını oluşturur, Administrator SID'inin -500 ile bittiğini doğrular, onu şifreli olarak saklar). Parçalar: `signin` (`dms-signin`: kullanıcı oluşturma, Parola Sıfırlama, şema GUID'ine göre yönetilen OU'daki kullanıcı nesneleri üzerinde `userAccountControl` ve işaretleyici özniteliğini yazma; eski kurulumların verdiği `GenericAll` ve `CCDC` girdilerini `samba-tool dsacl delete` ile kaldırır, Samba 4.17+, aksi halde elle neyin kaldırılacağını bildirir), `lifecycle` (`dms-sync`, `sync_bind_dn` olarak saklanır: yönetilen OU'da `userAccountControl`, işaretleyici, `name`, `cn` yazma, kullanıcı oluşturma/silme ve OU oluşturma; parola hakkı yok), `gpo`, `password_policy` (hizmet OU'sunda genel grup `dms-password-policy`, ona uygulanan öncelik 10'lu "DMS OpenLDAP users" PSO'su: karmaşıklık kapalı, geçmiş 0, uzunluk 1, süreler 0, kilitleme 10/30/30; `dms-signin` yalnızca o grubun `member` değerini yazabilir; mevcut yönetilen kullanıcılar eklenir; `password_policy_group_dn` olarak saklanır, böylece Kimlik Doğrulama Hizmeti yeni hesapları ilk parolalarından önce ekler), `restore_password_rules` (etki alanı: karmaşıklık açık, geçmiş 24, uzunluk 7, asgari yaş 1 gün; azami yaş değişmez). Eski sürümlerin etki alanı genelindeki gevşetmesi artık sunulmuyor. `POST .../capability` samba-tool'un çalıştığını denetler.
- Kanal (Samba AD entegrasyonu, "samba-tool nerede çalışır"): `local`, `samba-tool` komutunu DMS ana bilgisayarında çalıştırır (Docker imajı onu içerir; DC'ye TCP 389 ve 445 gerekir); `ssh` onu Samba araçlarının bulunduğu bir Linux ana bilgisayarında normal kullanıcı olarak çalıştırır (özel bir geçici klasöre SFTP yüklemesi, temiz ortam, sonra kaldırılır; ana bilgisayar anahtarı SHA-256 olarak sabitlenir). samba-tool 4.19 bunları yapamadığı için yeniden adlandırma, durum ve bağlantı sırası LDAP üzerinden karşılaştır-ve-değiştir ile yazılır.
- Mevcut sayfalara kancalar: Cihaz Detayı üzerinde bir Grup İlkesi kartı (uygulanan ve reddedilen sayıları, son yenileme, Yenile ve Rapor topla) ve İlke Detayı üzerinde DMS ilkesi/GPO çakışmaları.
- Çakışmalar kapsama duyarlıdır (`GpoScope` ve `App\Services\Policies\PolicyScope` ile `GpoConflictDetector`): `overlap` (GPO, DMS ilkesinin atandığı bilgisayarlara ulaşır; kaç tane), `no_overlap` (aynı değer, bugün farklı bilgisayarlar; GPO listesinde sayılmaz), `user` (kullanıcı tarafı HKCU ayarı kişinin OU'sunu izler), `unknown` (etki alanı okunamıyor). İlke Detayı ayrıca başka bir DMS ilkesinin farklı ayarladığı kayıt defteri değerlerini (`PolicyConflictDetector`) ve her ikisini de alan bilgisayar sayısını listeler; ajan bu tür değerleri çakışma olarak raporlar ve asla çevirmez.
- Oturum başına kilit açma (saklanan Administrator parolası yok; `App\Services\GroupPolicy\GpoSessionUnlock`): bağlantıda `gpo_admin_user` var ancak `gpo_admin_password` yoksa yönetim `locked` raporlar ve her sayfa bir kilit açma formu gösterir. `POST /admin/group-policy/unlock` (`gpo.manage`, 5/dk) parolayı tek bir LDAP bağlamasıyla denetler (`GpoLdapWriter::verifyLogin`) ve onu, kişiye ve bağlantıya bağlı olarak `gpo.unlock_minutes` (`DMS_GPO_UNLOCK_MINUTES`, varsayılan 15) süresince o kişinin sunucu tarafı oturumunda şifreli olarak tutar; `POST .../lock` onu unutur. Zamanlanmış görevler, kuyruk işçileri ve cihaz istekleri asla kilit açma kullanmaz; bu nedenle DMS'nin bir kişi olmadan yaptığı iş (İmajlama'nın çevrimdışı etki alanı katılımı) saklanan parolayı gerektirir. "Parolayı saklama: oturum başına kilidini aç" kurulum seçeneği (`gpo_per_session=1`) yalnızca kullanıcı adını tutar; `POST .../connection/forget-admin-password` (`confirm=FORGET`, gpo.manage + settings.manage) saklanan bir parolayı kaldırır. Denetim: `gpo.unlock`, `gpo.unlock.failed`, `gpo.lock`, `gpo.admin_password.forgotten`; parolanın kendisi hiçbir günlükte, denetim satırında veya veritabanında bulunmaz.

### 1.13a Windows oturum açma (kimlik)
Kaynak: `backend/app/Services/Identity/Logon/*`, `backend/resources/views/admin/identity/logon/*`, `identity/auth-service`, `identity/logon-service`, `identity/credential-provider`, sözleşme `docs/strategy/IDENTITY_LOGON_CONTRACT.md`.
- `GET/POST /admin/identity/logon/settings` (`identity.logon.view` / `identity.logon.manage`) -> seçimler ve ilkeler. **Oturum açma kullanılabilirliği** (`on_bridge_unavailable`): `deny` (varsayılan, katı çevrimiçi: döşeme oturum açma hizmetinin kullanılamadığını söyler), `offline_grace` (yerel geri dönüş yalnızca `offline_grace_hours` içinde, 1 ile 720 arası, varsayılan 24, DMS'nin o bilgisayarda doğruladığı bir kullanıcı için) ve `native` (eski, güvensiz; `confirm_insecure_native` gerekir). Yerel hesaplar (`.\name`, `COMPUTERNAME\name`) her modda her zaman Windows üzerinden oturum açar; parola değişiklikleri asla geri dönüşe düşmez. Yapılandırma işi `on_bridge_unavailable` (eski anahtar; `offline_grace` için `deny`, böylece eski yazılım katı kalır) ile `sign_in_availability` ve `offline_grace_hours` değerlerini taşır; bilinmeyen değerler `deny` anlamına gelir. `deny`, standart döşeme üzerinden Windows önbelleğe alınmış oturum açmalarını durdurmaz: `university_only` ve `CachedLogonsCount` GPO'sunu kullanın.
- Samba AD bağlantısı (Entegrasyonlar): `align_other_dcs`, `align_dcs` (parolayı ve işaretleyiciyi de alan diğer yazılabilir DC'ler, elinden gelenin en iyisi, paralel, oturum açma kaydında `ad_replicas_ok` / `ad_replicas_failed`) ve `password_policy_group_dn` (yeni kişiler ilk parolalarından önce o gruba eklenir). Hizmet bunları `LogonServiceManager::configForService()` üzerinden `samba.align_other_dcs`, `samba.align_dcs`, `samba.password_policy_group_dn` olarak çeker.
- Hesaplar: yeni bir Samba AD hesabı devre dışı oluşturulur ve `description=dms-provisioned` ile etiketlenir; devre dışı, etiketli ve işaretleyicisiz bir hesap sonraki oturum açmada tamamlanır; herhangi bir işaretleyici (`dms-off:`, `dms-pwd:`) veya eksik bir etiket `ad_account_disabled` durumunu korur.

### 1.14 İmajlama (altın Windows imajları)
Kaynak: `backend/routes/imaging.php` (`admin.imaging.*`), `backend/app/Http/Controllers/Web/Imaging/*`, `backend/app/Services/Imaging/*`, `backend/config/imaging.php`.
İzinler: `imaging.view` (sayfalar), `imaging.manage` (kitaplık değişiklikleri, yüklemeler, indirmeler), `imaging.deploy` (yeniden imajlama, grup imajları, USB kitleri) ve `imaging.capture` (bir referans bilgisayarı yakalama). Her değişiklik `imaging.*` olarak denetlenir.
- `GET /admin/imaging` -> son ve onaylı sürümüyle imajlar; `POST .../images` oluştur; `POST .../images/{id}` yeniden adlandır; `POST .../images/{id}/delete` (yalnızca sürümü yokken).
- `GET /admin/imaging/images/{id}` -> sürümler; `POST .../images/{id}/versions` denetlenmiş bir WIM'den sürüm ekler (`source` = `<file id>:<image index>`; sürüm, imajın mimarisiyle eşleşmelidir); `POST .../versions/{id}` notlar, gereken pilot bilgisayarlar (0 ile 50), bilinmiyorsa önyükleme imzalayıcısı; `.../versions/{id}/attest` sunucu okuyamadığında yönetici genelleştirilmiş / içinde ajan olduğunu onaylar (okuduğunu asla geçersiz kılmaz); `.../versions/{id}/approve` (genelleştirilmiş ve kayıtlı DMS ajanı olmadan değilse reddedilir; mühürlü bir ajana izin verilir); `.../retire`; `.../delete` (yalnızca taslak veya emekli; başka hiçbir şey kullanmıyorsa dosyayı siler).
- `GET /admin/imaging/boot` -> müşterinin ADK ile oluşturduğu WinPE önyükleme ortamları (`dmsfreeze recovery build-winpe`): ADK sürümü, önyükleme imzalayıcısı ve eklenen depolama/ağ sürücüleriyle, denetlenmiş bir boot.wim (kurulum türü WindowsPE) ve boot.sdi (`$SDI` üst bilgisi) üzerinden `POST .../boot`; `.../boot/{id}/activate` (mimari başına bir etkin, öncekisi emekli edilir), `.../retire`, `.../delete` (etkin olan değil).
- `GET /admin/imaging/drivers` -> üretici + model + isteğe bağlı SKU ile eşleşen, ajanların bildirdiği modellerle birlikte sürücü paketleri (INF klasörlerinin zip'i; .inf yoksa veya yollar güvensizse reddedilir); `POST .../drivers`, `.../drivers/{id}/toggle`, `.../drivers/{id}/delete`.
- Yüklemeler (JSON, sürdürülebilir): `POST /admin/imaging/uploads` {kind: image|boot_wim|boot_sdi|driver_pack, file_name, size_bytes, fingerprint} başlatır veya sürdürür (aynı kişi, ad, boyut ve ilk MiB'in parmak izi) ve `chunk_bytes` döndürür (64 MiB, PHP `post_max_size` değerinin 1 MiB altında tutulur); `PUT /admin/imaging/uploads/{id}` `Content-Range: bytes <start>-<end>/<total>` ile ham parça (kesinlikle sırayla; yanlış bir kayma `offset` ile 409 yanıtı verir); `GET .../uploads/{id}` durum; `DELETE .../uploads/{id}` iptal eder. `POST /admin/imaging/files/register`, `storage/app/imaging/incoming/` içine kopyalanan bir dosyayı kitaplığa taşır.
- Son parçadan sonra dosya `hashing` durumundadır: sunucu dosyanın ve her 64 MiB parçanın SHA-256 değerini hesaplar, WIM üst bilgisini ve XML'ini (sürümler, yapı, mimari, uygulandığında boyut; bölünmüş WIM'ler reddedilir) ve `wimlib-imagex` ile (Docker imajı) genelleştirilmiş durumu (`State.ini`), DMS ajanının içinde olup olmadığını ve önyükleme imzalayıcısını (2011 veya 2023 CA) okur. Sonra `ready` veya nedeniyle birlikte `failed`.
- `GET /admin/imaging/files/{id}/download` (`imaging.manage`), HTTP Range ile; `DMS_IMAGING_X_ACCEL_PREFIX=/protected-imaging/` ile nginx arkasında PHP yalnızca yetkilendirir ve dosyayı nginx gönderir.
- Yeniden imajlama (`imaging.deploy`): `GET /admin/imaging/versions/{id}/deploy` bilgisayarları seçer (yalnızca onaylı sürümler); `POST .../deploy/review` bilgisayar başına denetimleri çalıştırır ve ne olacağını gösterir; `POST .../deploy` {device_ids[], reason, pilot, scheduled_at?, reinstall_engine (varsayılan açık: koruma motoru sonradan yeniden kurulur), confirm = `REIMAGE`} uygun her bilgisayar için bir dağıtım oluşturur. Bilgisayar başına denetimler: ajan 1.8.0+, koruma motoru 0.7.0+, mimari için etkin bir önyükleme ortamı, başka bir yeniden imajlama veya yakalama sürmüyor, Windows'un kabul ettiği bir bilgisayar adı (1 ile 15 harf, rakam, tire) ve etki alanına katılmış bir bilgisayar için çalışan bir çevrimdışı etki alanı katılımı. Pilotunu geçmemiş bir sürüm (`pilot_succeeded` < `pilot_required`) yalnızca pilot olarak, en fazla `pilot_required` bilgisayara dağıtılabilir.
- `GET /admin/imaging/deployments` (`imaging.view`) durumlarıyla tüm yeniden imajlamalar ve yakalamalar; `GET .../deployments/{id}` zaman çizelgesi, işler, çalıştırıcı sonucu ve hata; `POST .../deployments/{id}/cancel` kuyruktayken, hazırlanırken, hazırlandığında, silahlanırken veya silahlıyken (silahlı bir bilgisayar, yeniden başlamadan önce tek seferlik önyüklemeyi kaldıran `image_cancel` alır).
- Durumlar: `queued` -> `staging` (`image_stage`: imaj, WinPE ve sürücü paketi indirilir ve motor tarafından içe aktarılır) -> `staged` -> `arming` (`image_deploy`: kişiselleştirme alınır, tek seferlik WinPE önyüklemesi silahlandırılır, yeniden başlatma) -> `armed` -> yeniden imajlanan Windows kayıt yenileme belirteciyle yeniden kaydolduğunda ve çalıştırıcı sonucu bildirildiğinde `done`. `failed`, `cancelled` ve `stalled` (`imaging.stall_hours`, varsayılan 6, süresinden uzun süre silahlı olup geri dönmemiş; kayıtlı ama 24 saattir sonuç yok; 2 gündür ilerleme olmayan bir yakalama yüklemesi). `scheduled_at` olan hazırlanmış bir dağıtım o zamana kadar bekler. Her geçiş yalnızca beklenen durumdan gerçekleşir (geç veya tekrarlanan iş sonuçları ve raporlar yok sayılır), silahlandırma sürümün hâlâ onaylı olduğunu ve silinmediğini yeniden denetler (daha yeni bir sürümü etkinleştirerek emekli edilen bir WinPE sorun değildir), `dms:imaging:tick` işi artık ulaşamayacak dağıtımları başarısız yapar (1 saatten fazla kuyrukta, 3 günden fazla indirmede, 12 saatten fazla silahlandırmada) ve silahlandırılmamış hazırlanmış olanları yeniden dener. Durmuş bir dağıtım, bir yönetici onu kapatana kadar o bilgisayar için yenilerini engeller (`POST .../deployments/{id}/cancel` kayıtlı, yüklenen ve durmuş dağıtımları bilgisayarla iletişime geçmeden kapatır). Silahlı bir dağıtımı iptal etmek, bilgisayar geri çekmeyi onaylayana kadar kayıt yenileme belirtecini geçerli tutar ve bundan sonra kişiselleştirmeyi reddeder. Bir bilgisayarın yeniden imajlanması için bildirilmiş bir SMBIOS UUID'sine ihtiyacı vardır (kayıt yenileme belirteci ona bağlıdır). Bitmemiş bir dağıtımın, kullanılabilir bir kitin veya sabitlenmiş bir grup imajının kullandığı bir sürüm veya önyükleme ortamı silinemez. USB kitleri, yapılandırma indirmeleri boyunca kaydettikleri her bilgisayarı sayar (`imaging_kits.enrolled_count`).
- `GET /admin/imaging` üzerindeki kurulum denetim listesi (`ImagingSetupGuide`): önyükleme ortamı, imaj sürümü, onay, hazır bilgisayarlar (ajan ve motor sürümleri), pilot, etki alanı katılımı (isteğe bağlı), zamanlayıcı sinyali (son 15 dakikada `dms:imaging:tick`), disk alanı (en büyük imajın iki katı, en az 20 GB), HTTPS ve wimlib (isteğe bağlı); her biri, sorunu gideren sayfayla birlikte.
- Yakalama (`imaging.capture`): imaj sayfasında `POST /admin/imaging/images/{id}/capture` {device_id, reason, confirm = `CAPTURE`}. Referans bilgisayar Native Protection kullanmamalıdır (sanal makine en iyisidir) ve önce Uygulama Denetimi kilitlemesinden çıkmalıdır. `image_capture` WinPE'yi hazırlar, ajanı ve motoru kaldırır, `sysprep /generalize /oobe` çalıştırır, WinPE'de C: sürücüsünü yakalar, kayıt yenileme belirteciyle yeniden kaydolur ve WIM'i parçalar halinde yükler; sunucu bilgisayarın bildirdiği SHA-256 değerini denetler ve genelleştirilmiş olarak işaretlenmiş bir taslak sürüm ekler.
- Grup imajları (`imaging.deploy`): `GET /admin/imaging/group-images` bilgisayar başına uyumlulukla atamalar (ajanın bildirdiği `HKLM\SOFTWARE\DMS\Image` kayıt defteri işaretleyicisinden); `POST .../group-images` {group_id, golden_image_id, pinned_version_id? (yoksa pilotunu geçmiş en son onaylı sürüm), auto_replace, replace_weekday? (0 = Pazar), replace_time? (SS:DD, sunucu saat dilimi), wave_size (1 ile 100)}; `POST .../group-images/{id}/delete`. Otomatik değiştirme açıkken `dms:imaging:tick`, `replace_time` sonrasındaki saatte (ayarlıysa `replace_weekday` gününde) günde bir kez uyumsuz bilgisayarlardan en fazla `wave_size` tanesini yeniden imajlar.
- USB kitleri (`imaging.deploy`): `GET /admin/imaging/kits`; `POST .../kits` {golden_image_version_id, group_id, name, name_pattern (en fazla 10 karakterlik bir önek artı `{serial}`, `{mac}` veya `{n:3}`, örn. `LAB1-{n:3}`), max_uses (1 ile 1000), days (1 ile 30), unattended_wipe, domain_join}; `POST .../kits/{id}/configuration` `dms-kit.json` dosyasını indirir (her seferinde yeni bir çok kullanımlık kit belirteci, kitin süresi dolana kadar geçerli imzalı dosya bağlantıları; gizli olarak ele alın); `POST .../kits/{id}/revoke`; `GET .../kit-tool`, Windows ADK ile bir yönetici bilgisayarında belleği oluşturan `New-DmsImagingKit.ps1` dosyasını indirir. Bir kitten imajlanan bilgisayar kitin grubuna kaydolur ve etki alanı katılımıyla `domain_join_odj` alır.
- Mühürlü ajan (görmek için `imaging.view`, değiştirmek için `imaging.deploy`): `GET /admin/imaging/sealed-agent` profiller; `POST .../sealed-agent` {name, group_id, max_uses (1 ile 5000), days (1 ile 730), domain_join, reuse_records} çok kullanımlık bir imaj kayıt belirteciyle (`purpose = seal`, gruba kapsamlı, şifreli saklanır) bir profil oluşturur ve belirteci ile kurulum komutlarını sayfada (asla oturumda değil) yanıtlar; `POST .../sealed-agent/{id}/token` onu yeniden gösterir (`imaging.seal.token_viewed` olarak denetlenir); `POST .../sealed-agent/{id}/revoke` onu taşıyan her imajı durdurur; `POST .../sealed-agent/{id}/seal` {device_id, reason, confirm = `SEAL`} kayıtlı bir referans bilgisayarı (ajan 1.8.1+) `agent_seal` işiyle mühürler. Yeni bir referans bilgisayar `installer\windows-service-install.ps1 -Sealed -SealTokenFile <file> -ApiBaseUrl <url>` ile mühürlü kurulur. Yakalama, mühürlü bir ajanı imajda tutabilir: `seal_profile_id` ile `POST .../images/{id}/capture` (belirteç bilgisayara yalnızca tek seferlik kişiselleştirmede ulaşır). Sürümler `agent_sealed` kaydeder: mühürlü ajanlı bir imaj onaylanabilir, kayıtlı ajanlı olan onaylanamaz; mühürlü bir imajla yeniden imajlama motor 0.7.1+ gerektirir (çalıştırıcısı mührü kaldırır, böylece DMS bilgisayarı kendi belirteciyle kaydeder).
- `GET /admin/imaging/readiness` (`imaging.view`): İmajlama'nın hâlâ pilot olup olmadığına karar veren kanıtlar (etkin WinPE, pilotunu geçmiş onaylı bir sürüm, yeniden imajlanmış bir sanal ve bir fiziksel bilgisayar, çevrimdışı bir etki alanına yeniden katılım, bir yakalama, bir kit kaydı, en az 5 son yeniden imajlamada 10'da 1'den az hata, durmuş hiçbir şey yok, HTTPS indirmeleri).

### 1.15 Windows oturum açma: hesap yaşam döngüsü (OpenLDAP'tan Samba AD'ye)
Kaynak: `backend/routes/identity-logon.php` (`admin.identity.logon.lifecycle*`), `backend/app/Http/Controllers/Web/Identity/AccountLifecycleController.php`, `backend/app/Services/Identity/Lifecycle/*`, tablo `directory_ad_accounts`.
Yönetilen OU'daki Samba AD hesaplarını, LDAP eşitlemesinin (`LdapSyncService`) OpenLDAP'tan okuduğu kişilerle uyumlu tutar; böylece OpenLDAP'ta erişimi kaybetmek yalnızca DMS döşemesini değil, standart Windows oturum açmayı, AD'deki parola kopyasını, Uzak Masaüstü'nü, dosya paylaşımlarını ve Kerberos'u da sonlandırır.
- `GET /admin/identity/logon/lifecycle` (`identity.logon.view`): mod, son çalıştırma ve son önizleme (dokunulan her hesap ve nedeni), DMS'nin bildiği hesaplar (`?state=enabled|disabled|missing|deleted`, `?filter=problems`). `POST .../lifecycle` ayarları kaydeder, `.../lifecycle/preview` bir önizleme çalıştırır, `.../lifecycle/run` şimdi çalıştırır (`confirm=DISABLE` ile `force=1` güvenlik sınırını aşar); üçü de `identity.logon.manage` gerektirir. Ayarlar `control_plane_settings` içinde `identity.lifecycle.*` olarak bulunur; her değişiklik `identity.lifecycle.settings.updated` olarak denetlenir.
- Modlar: `off`; `report` (varsayılan: her çalıştırma bir önizlemedir, AD'de hiçbir şey değişmez); `enforce`. `dms:identity:run-due` bunu her `interval_minutes` (varsayılan 15) ve her başarılı eşitlemeden hemen sonra çalıştırır; böylece ayrılan birinin Windows erişimini koruduğu en uzun süre, eşitleme aralığı artı bu aralıktır.
- Bir çalıştırmanın yaptığı (`AdAccountLifecycleService`): kişi `disabled`, `suspended` veya `deleted` -> AD hesabı devre dışı bırakılır (`userAccountControl` ACCOUNTDISABLE) ve işaretleyicisi `dms-off:<unix time>` olarak ayarlanır, isteğe bağlı olarak yönetilen OU içindeki bir karantina OU'suna taşınır (varsayılan `OU=Disabled by DMS`) ve oturumu kapatılır (`user` ile `power_action` logoff; yalnızca kişinin son 12 saatte DMS ile oturum açtığı ajan 1.9.0+ sürümlerine); kişi yeniden etkin -> DMS'nin devre dışı bıraktığı hesap yeniden etkinleştirilir, geri taşınır ve işaretleyicisi `dms-pwd:reenabled` olarak ayarlanır; böylece sonraki DMS oturum açma parolayı yeniden hizalar; `delete_after_days` süresince silinmiş (varsayılan 0 = asla) -> DMS'nin devre dışı bıraktığı AD hesabı silinir (dosyalar veya profiller asla); hiçbir kişinin eşleşmediği DMS ile hizalanmış hesap -> öksüz, raporlanır veya `orphan_action=disable` ile `orphan_grace_hours` sonra devre dışı bırakılır.
- Eşleştirme: `directory_ad_accounts` içinde bağlandıktan sonra `objectGUID` ile (böylece OpenLDAP'ta yeniden adlandırma aynı AD hesabını korur), aksi halde Kimlik Doğrulama Hizmeti ile tamamen aynı eşlenen sAMAccountName ile (`SamAccountName`, en fazla 20 karakter, asla yeniden adlandırılmaz).
- Güvenlik: OpenLDAP bağlantısının son eşitlemesi yoksa, durdurulmuşsa veya `max_sync_age_hours` (6) süresinden eskiyse hiçbir şey çalışmaz; `max(max_changes_per_run, max_percent_per_run % of enabled accounts)` (25, %10) sayısından fazlasını devre dışı bırakacak veya silecek bir çalıştırma, zorlanmadıkça durur; başkasının devre dışı bıraktığı bir hesap asla etkinleştirilmez; her değişiklik `identity.ad_account.disable|enable|delete` olarak ve çalıştırma `identity.lifecycle.run|preview` olarak denetlenir; başarısız olan bir hesap kaydedilir (`last_error`) ve diğerleri sürer.
- Hesap: ayarlıysa Samba AD bağlantısının `sync_bind_dn` / `sync_bind_password` (yaşam döngüsü hesabı), değilse oturum açma hesabı (`bind_dn`). Yönetilen OU'da `userAccountControl` ve işaretleyici özniteliğine yazma erişimi ve karantina kullanıldığında orada kullanıcı nesneleri oluşturma/silme hakkı gerekir.
- Sınırlar: çevrimdışı bir bilgisayar, bir etki alanı denetleyicisine ulaşana kadar önbelleğe alınmış Windows kimlik bilgilerini kabul etmeye devam eder; zaten verilmiş Kerberos biletleri süreleri dolana kadar (varsayılan 10 saat) geçerli kalır. Önemliyse paylaşımlı bilgisayarlarda `CachedLogonsCount` değerini Grup İlkesi ile sınırlayın.

### 1.16 Windows oturum açma: rol kuralları (rol başına OU ve güvenlik grupları)
Kaynak: `backend/routes/identity-logon.php` (`admin.identity.logon.roles*`), `backend/app/Http/Controllers/Web/Identity/RoleRulesController.php`, `backend/app/Services/Identity/Roles/{RoleRuleService,RolePlacement}.php`, tablolar `identity_role_rules`, `directory_ad_groups`, `directory_ad_group_members`, sütun `directory_ad_accounts.placed_ou_dn`.
Her kişinin Samba AD hesabını, OpenLDAP verilerinden, yönetilen OU içindeki bir OU'ya ve DMS güvenlik gruplarına yerleştirir; böylece kullanıcı GPO'ları aynı bilgisayarda rol başına (katılımcılar, sorumlular, personel) bağlanabilir.
- `GET /admin/identity/logon/roles` (`identity.logon.view`): öncelik sırasıyla kurallar ve durum (`active`, `needs_request`, `pending`, `rejected`, `off`), `?test=<username>` yürürlükteki kuralların o kişiye ne verdiğini gösterir, `?edit=<id>` bir kuralı forma yükler, ayrıca DMS grupları ve DMS'nin kaç üye eklediği. `POST .../roles`, `.../roles/{rule}`, `.../roles/{rule}/delete`, `.../roles/{rule}/request-approval` `identity.logon.manage` gerektirir; `POST .../roles/{rule}/decide` (`decision=approve|reject`, `reason`) `identity.roles.approve` gerektirir.
- Bir kural: `conditions` {tümü|herhangi biri eşleşir, öznitelik/işleç/değer en fazla 20}, isteğe bağlı `exceptions` (herhangi biri eşleşirse kural atlanır), `target_ou` (`Participants/Team 1` gibi göreli yol, en fazla 5 düzey, yönetilen OU içinde oluşturulur), `ad_groups` (en fazla 10 ad, `groups_ou` içinde genel güvenlik grupları olarak oluşturulur, varsayılan `OU=DMS Groups,<managed OU>`), `priority` (en düşük önce), `privileged`. Öznitelikler: `group` (eşitlenmiş dizin grubu, iç içe üyelik dahil), `username`, `department`, `title`, `location`, `employee_id`, `email`, `ou`, `attr.<name>` (LDAP kaynağının kopyaladığı ek öznitelik). İşleçler: `equals`, `not_equals`, `contains`, `starts_with`, `in` (virgüllü liste), `has` (çok değerli bir özniteliğin bir değeri).
- Değerlendirme: hedef OU'su olan ilk eşleşen kural OU'ya karar verir; eşleşen tüm kuralların grupları birleştirilir.
- Hesap yaşam döngüsü çalıştırmasıyla uygulanır (`AdAccountLifecycleService` -> `RolePlacement`), aynı önizleme/rapor/zorlama modlarıyla: etkin kişilerin etkin hesapları (karantina OU'sunda olmayan, aynı çalıştırmada yaşam döngüsü tarafından değiştirilmeyen), yönetilen OU'nun kendisinde, bir kuralın OU'sunda veya `placed_ou_dn` içinde bulunuyorlarsa taşınır (aksi halde `placed_elsewhere` olarak raporlanır); eksik gruplar oluşturulur; üyeler eklenir; DMS'nin eklediği (`directory_ad_group_members`) ancak artık hiçbir kuralın vermediği üyelikler kaldırılır. Elle eklenen üyeler asla kaldırılmaz; gruplar ve OU'lar asla silinmez. Rapor türleri `place`, `group_add`, `group_remove`, `group_create`, `placed_elsewhere`; yapılan sayaçlar `placed`, `group_added`, `group_removed`, `groups_created`. Kendi sınırı (yaşam döngüsü sınırıyla aynı sayılar) yalnızca yerleştirmeyi durdurur (`placement_aborted`); ayrılanları devre dışı bırakma sürer. Denetim: `identity.role_rule.created|updated|deleted|approval_requested|approved|rejected|approval_refused`, `identity.ad_account.placed`, `identity.ad_group.created|member_added|member_removed`.
- Güvenlik: yerleşik AD grup adları (Domain Admins, Administrators, Account Operators, Remote Desktop Users ve `RoleRuleService::PROTECTED_GROUPS` içindeki diğerleri) reddedilir. Bir kural, öyle işaretlendiğinde, bir grup adı admin/operator/owner/root/sudo/privileg ile eşleştiğinde veya ayrıcalıklı bir kural gruplarından birini zaten kullandığında ayrıcalıklıdır (ayrıcalıklı olmayan bir kural onu yeniden kullanamaz). Ayrıcalıklı bir kural, en az bir `group` veya `username` koşuluyla (equals/in/has) "tümü" eşleşmesini kullanmalıdır ve yalnızca, tam `content_sha256` değeri için (koşullar, istisnalar, OU, gruplar, ayrıcalıklı bayrağı) onu oluşturmayan, son değiştirmeyen veya istemeyen biri tarafından onaylanmış bir `approval_requests` satırı (`request_type=identity_role_rule`) ile yürürlüktedir; böyle bir düzenleme onayı geçersiz kılar ve sonraki çalıştırma verdiği üyelikleri kaldırır. Bekleyen istekler 14 gün sonra sona erer.
- Haklar: otomatik Samba kurulumu (yaşam döngüsü bölümü) `groups_ou` oluşturur ve `dms-sync` hesabına yalnızca orada grup oluşturma ve üye yazma hakkı verir (`SambaSetupService::groupAces`). Taşımalar, yönetilen OU üzerindeki yaşam döngüsü haklarını kullanır (kullanıcı oluşturma/silme, name/cn yazma, OU oluşturma).
- Sınırlar: ilk DMS oturum açmasında oluşturulan bir hesap yönetilen OU'da başlar ve sonraki yaşam döngüsü çalıştırmasında taşınır (en fazla `interval_minutes` ve her eşitlemeden hemen sonra).

### 1.17 OpenLDAP'tan dizin eşitlemesi: grup türleri, kilit, sona erme, ek öznitelikler
Kaynak: `backend/app/Integrations/Connectors/LdapConnector.php`, `backend/app/Services/Identity/Sync/LdapSyncService.php`.
- `attr_group_member` birkaç öznitelik alır (`member, uniqueMember, memberUid`). DN değerleri kişilere, bilgisayarlara ve iç içe gruplara çözülür; düz değerler kullanıcı adlarına çözülür; isteğe bağlı uniqueMember `#'…'B` soneki kaldırılır. `gidNumber` değeri olan gruplar, birincil `gidNumber` değeri eşleşen kişileri de içerir (posixGroup).
- `attr_locked` (varsayılan `pwdAccountLockedTime`): `000001010000Z` değeri (yönetici kilidi) kişiyi `disabled` yapar (`dms.disabled_reason=locked`); diğer her değer geçici bir kilitlenmedir, `dms.lock=lockout` olarak kaydedilir ve devre dışı bırakmaz.
- `attr_expires` (varsayılan `accountExpires`): AD FILETIME (0 ve 9223372036854775807 = asla), `shadowExpire` günleri veya genelleştirilmiş zaman. Geçmişte kalan bir sona erme kişiyi `disabled` yapar (`dms.disabled_reason=expired`); gelecekteki `dms.expires_at` olarak saklanır.
- `extra_attributes`: `custom_attributes` içine kopyalanan en fazla 20 öznitelik adı (çok değerliler ", " ile birleştirilir); pass, pwd, secret, key, credential veya hash içeren adlar asla istenmez. Kişi sayfasında gösterilir ve dinamik gruplarda ve rol kurallarında `attr.<name>` olarak kullanılabilir (büyük/küçük harfe duyarsız ad araması).

### 1.18 Operasyon metrikleri (Prometheus)
Kaynak: `backend/app/Http/Controllers/Ops/MetricsController.php`, rota `ops.metrics`, yapılandırma `dms.metrics.token` (`DMS_METRICS_TOKEN`).
- `GET /metrics` -> Prometheus metin biçimi 0.0.4. Belirteç boşken 404; `Authorization: Bearer <token>` yoksa 401; dakikada 60 ile sınırlı. Tüm kuruluşlar boyunca sayılar ve zaman damgaları; asla adlar, adresler veya gizli bilgiler değil.
- Göstergeler: `dms_up`, `dms_devices{state=total|online|unseen_7d}`, `dms_jobs{status}`, `dms_job_runs{status}`, `dms_approval_requests_pending{type}`, `dms_queue_failed_jobs`, `dms_backup_last_success_timestamp_seconds`, `dms_directory_sync_last_finished_timestamp_seconds{source}`, `dms_directory_sync_aborted{source}`, `dms_identity_lifecycle_last_finished_timestamp_seconds`, `dms_identity_lifecycle_aborted`, `dms_identity_lifecycle_placement_aborted`, `dms_audit_log_entries`, `dms_metrics_errors` (tarama sırasında başarısız olan sorgular; tarama hiçbir zaman bu yüzden başarısız olmaz).

### 1.19 Yazdırma (pilot)
Kaynak: `backend/routes/printing.php` (`admin.printing.*`), `backend/app/Http/Controllers/Web/Printing/*`, `backend/app/Services/Printing/*` (`Server/` dahil), `backend/app/Integrations/Connectors/{CupsConnector,SmbPrintServerConnector,PaperCutConnector}.php`, `agent/src/Dms.Agent.Core/Printing/*`. Sözleşme: `docs/strategy/PRINTING.md`. Durum: **pilot**. Arka uç ve ajan, sahte nesnelerle otomatik testlerle kapsanır. Gerçek bir Samba yazdırma sunucusu ve canlı bir PaperCut sunucusu henüz uçtan uca **test edilmemiştir**; bunları doğrulanmış saymayın.
- Bir yönetici açana kadar kapalıdır (`printing.enabled`, Yazdırma, Ayarlar). Kapalıyken hiçbir `print_sync` işi oluşturulmaz ve her bilgisayar "refused: printing is off" ("reddedildi: yazdırma kapalı") olarak gösterilir.
- İzinler: `printing.view` (bakmak), `printing.manage` (yazıcılar, yazdırma sunucuları, kuyruklar, ayarlar), `printing.deploy` (kime hangi yazıcının verileceği, "Şimdi eşitle"). Her değişiklik denetlenir (`printing.printer.*`, `printing.assignment.*`, `printing.queue.*`, `printing.settings.*`).
- Sayfalar: `GET /admin/printing` (genel bakış ve kurulum denetim listesi: aç, yazdırma sunucusu ekle, yazıcı ekle, ata, bilgisayarları denetle; PaperCut kartı), `GET .../servers` (yazdırma sunucuları ve kuyruk yönetimi), `GET .../printers` (liste), `GET .../printers/new` ve `.../printers/{id}/edit` (oluştur, düzenle), `GET .../settings`. Eylemler: `POST .../printers`, `POST .../printers/{id}` (güncelle), `POST .../printers/{id}/delete`, `POST .../printers/{id}/assignments` ve `.../assignments/{assignmentId}/delete` (bir gruba veya tek bir bilgisayara), `POST .../devices/{deviceId}/sync` (şimdi eşitle), `POST .../settings`. Cihaz Detayı ve Grup Detayı üzerindeki paneller, bir bilgisayarın veya grubun yazıcılarını ve durumlarını gösterir.
- Yazdırma sunucuları kuruluş başına bağlayıcılardır (Entegrasyonlar): `cups` (IPP üzerinden CUPS), `smb_print_server` (CUPS'lu Samba veya bir Windows yazdırma sunucusu) ve isteğe bağlı `papercut`. Bir yazıcı sunucusunu açıkça adlandırır; "varsayılan sunucu" yoktur. DMS bir yazdırma sunucusu kurmaz veya barındırmaz: kuruluşun işlettiği sunucuya bağlanır. Bir bağlayıcıyı devre dışı bırakmak yazıcıları bilgisayarlardan asla kaldırmaz. Yazıcıların hâlâ kullandığı bir bağlayıcıyı silmek reddedilir.
- Yazıcı türleri: `ipp` (`ipp://` veya `ipps://`, Microsoft IPP Class Driver, varsayılan ve Windows korumalı yazdırma modu açıkken izin verilen tek tür), `smb` (`\\server\queue`, `printui /ga` aracılığıyla makine başına bağlantı, sonraki kullanıcı oturum açmasından sonra gösterilir), `tcpip` (doğrudan bağlantı noktası, sürücü zaten Windows sürücü deposunda olmalıdır).
- SSH üzerinden kuyruk yönetimi (bağlayıcıda `ssh_enabled`, sabitlenmiş bir ana bilgisayar anahtarı SHA-256 ve DMS'nin şifreli tuttuğu bir anahtar gerekir): sunucunun zaten sahip olduğu kuyrukları içe aktar (salt okunur), kuyruk oluştur, kuyruk kaldır. Yalnızca sabit `lpstat` ve `lpadmin` komutları oluşturulur (`Server\LpadminCommands`); kabuğa hiçbir serbest metin ulaşmaz. Oluşturma ve kaldırma yöneticinin parolasını yeniden gerektirir, denetlenir ve `print_server_changes` içinde tutulur. DMS bir Samba sunucusuna asla Windows sürücüsü yüklemez; bunu yönetici Windows Yazdırma Yönetimi ile yapar.
- Eşitleme motoru: bilgisayar başına bir `print_sync` işi, bilgisayarın sahip olması gereken yazıcıların tam listesini (kendi atamaları ile gruplarının atamalarının birleşimi) taşır. İstenen özet, son uygulanan özetle karşılaştırılır. Her düzenleme etkilenen bilgisayarları kirli olarak işaretler; `dms:printing:tick` (her 5 dakikada) ayrıca istenen özeti farklı olan her bilgisayar için iş kuyruğa alır; böylece her yerde yapılan grup değişiklikleri (kit kaydı, giriş, hizmet dışı bırakma) yakalanır. Daha yeni bir iş bekleyenlerin yerini alır. Ajanı 1.10.0'dan eski olan, Windows olmayan veya hizmet dışı bırakılan bir bilgisayar nedeni gösterilerek reddedilir ve yükseltmeden sonra ele alınır.
- Bilgisayar başına durumlar (`print_device_syncs.status`): `idle`, `queued`, `applied`, `partial`, `failed`, `refused`. Yazıcı başına durumlar (`print_device_states`): `installed`, `pending_logon` (smb bağlantısı eklendi, sonraki oturum açmada görünür), `refused_wpp` (Windows korumalı yazdırma modu smb ve tcpip'i engeller), `conflict_existing` (DMS'nin oluşturmadığı o adda bir yazıcı var; asla dokunulmaz), `failed` (ileti nedenini söyler, örneğin "driver not installed"). Kaldırma durumları: `removed`, `pending_removal_logon`, `failed`.
- Güvenlik: DMS yalnızca kendi eklediği yazıcıları kaldırır (ajan imzalı bir defter tutar). `PointAndPrintGuard`, standart kullanıcıların yazıcı sürücüsü kurmasına veya yazdırma şifrelemesini kapatmasına izin verecek her ilkeyi, Grup İlkesi girdisini veya katalog girdisini reddeder (0 dışında `NoWarningNoElevationOnInstall`, 0 dışında `UpdatePromptSettings`, `RestrictDriverInstallationToAdministrators` = 0, 0 dışında `RpcUseNamedPipeProtocol`, `RpcAuthnLevelPrivacyEnabled` = 0). Samba'lı Windows 11: yanıt TCP üzerinden RPC veya IPP'dir, asla adlandırılmış kanal geçici çözümü değil.
- Envanter: ajan 1.10.0+ bir `printers` envanter bölümü bildirir (yerel yazıcılar, hangilerinin DMS tarafından eklendiği, makine genelindeki bağlantılar, Point and Print değerleri, korumalı yazdırma modu). Zayıf değerler Cihaz Detayı üzerinde işaretlenir ve asla değiştirilmez.
- PaperCut (isteğe bağlı, `papercut` bağlayıcısı, kuruluş başına bir): DMS, PaperCut'tan hiçbir şey dağıtmaz. Yönetici, kendi PaperCut sunucusunun istemci klasörünü (`\\<server>\PCClient\win`) PaperCut istemci sayfasında ZIP olarak yükler; sayfa onu denetler ve paketi oluşturur; ardından `print_sync` istemcinin `config.properties` değerlerini yazar (`server-name`, `server-ip`, `server-port`, başka bir şey değil). Bağlayıcı salt okunurdur: sunucu sağlığı, hatadaki yazıcılar ve bir kullanıcı adı denetimi. PaperCut'ın `auth.webservices.allowed-addresses` ayarında DMS'nin adresine ihtiyaç duyar. Yazıcı yetkilisi olarak "PaperCut Print Deploy" ile DMS yalnızca istemci ayarlarını kurar ve hiçbir yazıcı eklemez veya kaldırmaz. **Canlı bir PaperCut sunucusuna karşı test edilmedi.**
- Ajan işi `print_sync` (ajan 1.10.0+) 5.2'de listelenir; yalnızca Yazdırma modülü tarafından oluşturulur ve `POST /api/v1/admin/jobs` ile Görevler sayfası tarafından reddedilir (ayrılmış tür). Sonuçlar `PrintResultIngestor` tarafından saklanır.
- Yazdırma profilleri (0.13.0): `GET /admin/printing/profiles` (liste, içe aktar), `.../profiles/new`, `.../profiles/{id}` (düzenle, kime verileceği, bilgisayarların bildirdikleri, araçlar). Eylemler (`printing.manage`): `POST .../profiles`, `.../profiles/{id}` (güncelle), `.../profiles/{id}/delete`, `.../profiles/{id}/duplicate`, `GET .../profiles/{id}/export` (dosya `dms.print-profile.v1`), `POST .../profiles/import/preview` ve `.../profiles/import` (önce plan, sonra içe aktarma; profil kapalı başlar), `POST .../profiles/printers/quick-add` (adresini yapıştırarak yazıcı ekle), `.../profiles/tickets/upload` (PrintTicket XML, en fazla 256 KB, `SafeXml`/`PrintTicketXml` tarafından denetlenir), `.../profiles/capture` (bir yazıcının seçeneklerini bir bilgisayardan oku). Eylemler (`printing.deploy`): `POST .../profiles/{id}/assignments`, `.../profiles/assignments` (profil formda seçilir, grup sayfası tarafından kullanılır), `.../profiles/{id}/assignments/{assignmentId}/delete`. Bir profil, yazıcı başına ayarlarla yazıcıları (renk, çift taraflı, kâğıt boyutu, yön, harmanlama, kalite, yaprak başına sayfa, kâğıt tepsisi, kâğıt türü, en fazla 20 üretici seçeneği, temel olarak isteğe bağlı bir PrintTicket), bir varsayılan yazıcıyı (`set_once` veya `always`, oturum açmada kişi başına ayarlanır), bir PaperCut seçimini ve bir önceliği tutar. Çakışma kuralı: bilgisayara doğrudan verilen, bir grup aracılığıyla verilenden önce gelir, sonra daha yüksek öncelik, sonra ad; yazıcılar birleşimdir, bir yazıcının ayarları onu içeren ilk profilden bütünüyle gelir. Cihaz Detayı, bilgisayarın profillerini bu sırayla, yazıcı başına ayarları ve sonuçlarını gösterir; Grup Detayı, grubun profillerini hızlı atamayla listeler. Bir profili 25'ten fazla bilgisayarlık bir gruba vermek veya 25'ten fazla bilgisayara ulaşan birini silmek parola ister. Denetlenir (`printing.profile.*`, `printing.ticket.uploaded`, `printing.capture.requested`). Sözleşme: `docs/strategy/PRINTING.md`, "Print profiles". Yazıcı ayarları, varsayılan yazıcı ve seçenekleri okuma ajan 1.13.0 veya daha yenisini gerektirir; daha eski ajanlar yalnızca yazıcıları alır ve sayfa bunu belirtir.
- Ajan işi `print_capture` (ajan 1.13.0+, salt okunur, yalnızca Yazdırma modülü tarafından oluşturulur): bilgisayar kurulu bir yazıcının özelliklerini ve seçeneklerini, geçerli ayarlarını ve PrintTicket'ını okur; sonuç `print_captures` içinde saklanır (200 seçenekten en fazla 100 özellik) ve profil düzenleyicisinin Gelişmiş seçimlerini doldurur.
- PaperCut istemci sayfası `GET /admin/printing/papercut-client`: kendi PaperCut sunucunuzun istemci klasörünün ZIP'ini yükleyin (DMS MSI'yi ve yanındaki dosyaları denetler ve paketi oluşturur), bilgisayarlar başka bir adres kullanacaksa sunucu adresini ayarlayın, istemciyi alacak grupları işaretleyin.

### 1.20 Bu bilgisayarı tanıla ve Sağlık denetimi
Kaynak: `backend/routes/diagnostics.php`, `docs/DIAGNOSTICS.tr.md`, `docs/HEALTH_CHECK.tr.md`. Bilgisayar tarafı için ajan 1.14.0 veya daha yenisi gerekir.
- Bu bilgisayarı tanıla (Cihaz Detayı): `POST /admin/devices/{device}/diagnose` (`admin.devices.diagnose`, `devices.diagnose`, salt okunur `collect_diagnostics` ajan işini kuyruğa alır), `GET /admin/devices/{device}/diagnose/status` (`admin.devices.diagnose.status`, `devices.read`, JSON). Sonuç bulguları en kötüden başlayarak bir sonraki adımla listeler; bilgisayar başına son 10 sonuç saklanır. Kullanılabilir ajan yoksa veya bilgisayar çevrimdışıysa sonuç yalnızca sunucuya aittir ve nedenini söyler. Bilgisayarda hiçbir şey değiştirilmez.
- Sağlık denetimi (Ayarlar, Sağlık denetimi): `GET /admin/health-check` (`admin.health-check`), `POST .../health-check/settings` (`admin.health-check.settings`, test bilgisayarını seçer), `POST .../health-check/run` (`admin.health-check.run`, Şimdi çalıştır), `GET .../health-check/status` (`admin.health-check.status`, JSON). Hepsi `settings.manage` ister. Sunucuyu (veritabanı, bekleyen geçişler, zamanlayıcı ve kuyruk nabızları, depolama, komut imzalama, ajan sürüm dosyası, motor sürümü, yedekler, disk) ve her zaman açık bir test bilgisayarını (çevrimiçi, 5 dakika içinde bir tanılama işini yanıtlar, kritik bulgu yok) sınar. Her gün 04:10'da, bir yükseltmeden sonra bir kez ve Şimdi çalıştır ile çalışır; son 20 çalışma saklanır ve Genel bakış, hata veya uyarıda bir dikkat öğesi gösterir.
- Komutlar: `dms:health-check` ve `dms:health:tick` (bkz. 3).

### 1.21 Yazılım kullanımı
Kaynak: `backend/routes/software-usage.php` (`admin.software-usage.*`), `docs/SOFTWARE_USAGE.tr.md`. Menü: Yazılım ve güncellemeler, Yazılım kullanımı.
- Sayfalar (`software_usage.view`): `GET /admin/software-usage` (30, 90 veya 365 gün için lisanslı programlar), `.../all` (tüm programlar, "Lisanslı program olarak izle" ile), `.../programs/{id}` (program ayrıntısı), `.../export` (CSV). Eylemler (`software_usage.manage`): `GET .../programs/new`, `.../programs/{id}/edit`, `POST .../programs`, `.../programs/{id}` (güncelle), `.../programs/{id}/delete`, `.../settings` (para birimi etiketi). Bilgisayar sayfasında bir kullanım paneli vardır.
- Veri ajan 1.14.0+ sürümünden gelir: etkileşimli oturumlarda hangi programların çalıştığını dakikada bir not eder (kullanıcı adı, komut satırı veya pencere başlığı yok) ve program başına günlük dakika ve başlatma sayısını yaklaşık saatte bir `POST /api/v1/device/usage-report` adresine gönderir (cihaz kimlik doğrulaması). 400 gün saklanır; `dms:software-usage:prune` daha eski satırları siler.

### 1.22 Güç programları
Kaynak: `backend/routes/power.php` (`admin.power.*`), `docs/POWER_SCHEDULES.tr.md`. Menü: Cihazlar, Güç programları.
- Sayfalar: `GET /admin/power-schedules` (`power.view`), `.../{id}` (`power.view`, bilgisayar başına sonuçlar), `.../new` ve `.../{id}/edit` (`power.manage`). Eylemler (`power.manage`): `POST /admin/power-schedules` (oluştur), `.../{id}` (güncelle), `.../{id}/toggle`, `.../{id}/delete`, `.../settings` (bilgisayar başına watt, fiyat, para birimi etiketi), `.../{id}/run/{action}` (`shutdown` veya `wake`: Kapatmayı şimdi çalıştır, Şimdi uyandır).
- Bir program grupları veya bilgisayarları, hafta içi günleri, açılış saatini, kapanış saatini, saat dilimini ve tatilleri içerir. Kapanış saatinde meşgul olmayan (odasında oturum, bakım penceresi, güncelleme çalışması, yasak dönem) her çevrimiçi bilgisayar normal güç komutunu alır; biri oturum açmış bilgisayar, kutunun işareti kaldırılmadıkça açık bırakılır (kaldırılırsa 0 ile 30 dakika uyarı). Açılış saatinde çevrimdışı bilgisayarlara aynı ağdaki başka bir çevrimiçi bilgisayar üzerinden Wake-on-LAN gönderilir. Her eylem bir kez ve en fazla 10 dakika gecikmeyle çalışır. Tasarruf edilen enerji (son 30 gün) bir tahmindir. Oluşturma, etkinleştirme, Kapatmayı şimdi çalıştır ve Şimdi uyandır parola ister ve denetlenir. `dms:power:tick` (her dakika) ile yürütülür.

### 1.23 Oda takvimi
Kaynak: `backend/routes/classroom.php` (`admin.classroom.calendar*`), `docs/ROOM_CALENDAR.tr.md`. Menü: Odalar, Takvim.
- `GET /admin/classrooms/calendar` (tüm odaların veya tek odanın hafta tablosu; `classroom.view`), `GET .../calendar/rooms/{roomId}.ics` (bir odanın haftasını indir; `classroom.view`), `POST .../calendar/book` (bir oturumu tek seferlik rezerve oturum olarak rezerve et; `classroom.manage`; aynı odadaki çakışma "Yine de rezerve et" seçilmedikçe reddedilir, bakım penceresi uyarı verir), `POST .../calendar/exam-profile` (standart sıkı mod profilini oluştur; `classroom.manage`). Saatler kurumun saat dilimini kullanır.

## 2. API İşlevleri (`/api/v1`)
Kaynak: `backend/routes/api.php`

### 2.1 Cihaz ve Kimlik Doğrulama Herkese Açık Uç Noktaları
- `POST /api/v1/auth/login` -> Sanctum belirteci ver (`auth.token_ttl_minutes` sonra sona erer, varsayılan 8 sa). MFA'lı kullanıcılar `mfa_code` göndermelidir (TOTP veya tek kullanımlık kurtarma kodu); `auth.require_mfa` açıkken kayıtsız kullanıcılar 403 `mfa_enrollment_required` alır.
- `POST /api/v1/auth/tokens` -> adlandırılmış, kapsamlı, süreli API belirteci (`password` ve `mfa_code` yeniden girilir; `abilities` = izin kısa adları; asla `platform.*` değil)
- `POST /api/v1/auth/logout-all` -> çağıranın her belirtecini iptal et
- `POST /api/v1/device/enroll` -> uç noktayı kaydet ve cihaz kimliği ver. Belirteç amaçları: normal (tek kullanımlık, yeni cihaz); `rebind` (İmajlama: tek kullanımlık, bir cihaza ve bilgisayarın SMBIOS UUID'sine bağlı; aynı cihaz kaydı geri gelir, eski kimlikleri ve sertifikaları iptal edilir ve yerel yönetici LAPS'a devredilir; donanım uyuşmazlığı belirteç kullanılmadan reddedilir); `kit` (İmajlama USB kiti: en fazla `max_uses` yeni cihaz, her biri kitin grubuna eklenir); `seal` (altın imajdaki mühürlü ajan: en fazla `max_uses` bilgisayar, her biri profilin grubuna eklenir; `reuse_records` ile, SMBIOS UUID'si ve seri numarası o gruptan 15 dakikadır sessiz olan bir cihazla eşleşen bir bilgisayar, eski kimlikleri ve sertifikaları iptal edilerek o kaydı geri alır; `domain_join` ile etki alanı dışındaki bir bilgisayar `domain_join_odj` alır)
- İmajlama (aksi belirtilmedikçe cihaz imzalı): `GET /api/v1/device/imaging/deployments/{id}/personalize` (dağıtım başına bir kez: bilgisayar adı ve çevrimdışı etki alanı katılım blobuyla unattend, kayıt yenileme belirteci, önyükleme, ajan paketi bağlantısı; asla günlüğe yazılmaz); `POST /api/v1/device/imaging/report` (yeniden kayıttan sonra WinPE çalıştırıcısının result.json dosyası); `POST /api/v1/device/imaging/deployments/{id}/capture` bir yakalama yüklemesini başlatır veya sürdürür {size_bytes, sha256}; `PUT` aynı yol, `Content-Range` ile ham parça (dakikada 600 sınır); `POST /api/v1/device/imaging/domain-join` (kit ve mühürlü imaj bilgisayarları, `domain_join_odj` işi başına bir kez); `POST /api/v1/device/imaging/seal` (bekleyen `agent_seal` işi olan bir referans bilgisayar: imaj belirteci, iş başına bir kez); `GET /api/v1/imaging/files/{id}/download` (bir dağıtıma veya kite bağlı göreli imzalı URL, HTTP Range)
- `POST /api/v1/device/heartbeat` -> sinyal/güncelleme canlılığı
- `POST /api/v1/device/checkin` -> komutlar için yokla
- `GET /api/v1/device/keyset` -> etkin + emekli olan imzalama anahtarlarını getir
- `GET /api/v1/device/policies` -> cihaz için geçerli ilkeleri getir
- `POST /api/v1/device/job-ack` -> komut alındısını onayla
- `POST /api/v1/device/job-result` -> yürütme sonucunu yükle
- `POST /api/v1/device/compliance-report` -> uyumluluk raporunu yükle
- `POST /api/v1/device/usage-report` -> günlük program kullanım dakikalarını ve başlatma sayılarını yükle (ajan 1.14.0+, cihaz kimlik doğrulaması; bkz. 1.21)
- `POST /api/v1/device/behavior-log` -> davranışsal telemetri olaylarını al (oturum açma/uygulama başlatma/dosya erişimi)
- `GET /api/v1/device/packages/{packageVersionId}/download-meta` -> paket üst verisini getir (URI/özet/boyut). Cihaz istek imzalamayı gerektirir ve sürüm çağıran cihaza atanmış olmalıdır (aksi halde 404)

### 2.2 Kimliği Doğrulanmış API Uç Noktaları (`auth:sanctum`)
- `GET /api/v1/auth/me` -> belirteç kimliği
- `POST /api/v1/auth/logout` -> geçerli belirteci iptal et

### 2.3 Kimliği Doğrulanmış Yönetici API'si (`/api/v1/admin`)
- Cihazlar:
  - `GET /devices`
  - `GET /devices/{id}`
  - `PATCH /devices/{id}`
  - `POST /enrollment-tokens`
- Gruplar:
  - `GET /groups`
  - `POST /groups`
- Paketler:
  - `GET /packages`
  - `POST /packages`
  - `POST /packages/{packageId}/versions`
- İlkeler:
  - `GET /policies`
  - `POST /policies`
  - `POST /policies/{policyId}/versions`
- İşler:
  - `GET /jobs`
  - `POST /jobs`
- Denetim:
  - `GET /audit-logs`

Her uç nokta, aşağıdaki gibi ara katmanlarla izne bağlıdır:
- `permission:devices.read`
- `permission:devices.write`
- `permission:groups.read`
- `permission:groups.write`
- `permission:packages.read`
- `permission:packages.write`
- `permission:policies.read`
- `permission:policies.write`
- `permission:jobs.read`
- `permission:jobs.write`
- `permission:audit.read`

### 2.4 İş İstasyonu Koruması API'si (`/api/v1/protection`)
Kaynak: `backend/routes/api.php` (`/protection` grubu), `backend/app/Http/Controllers/Api/V1/Protection/*`. İstek ve yanıt biçimleriyle tam başvuru: `freeze/docs/api/DMS_PROTECTION_API.md`.
Kimlik doğrulama Sanctum taşıyıcı belirtecidir. Her rota bir `permission:protection.*` kısa adı taşır (`view`, `operate`, `manage`, `recovery`, `releases`); `POST /commands`, eylemin iznini denetleyicide denetler.
Hatalar `{message, code, errors?, details?}` biçimini kullanır.
- Genel bakış ve raporlar: `GET /overview`, `GET /reports/summary`
- Cihazlar, gruplar, birimler: `GET /devices`, `GET /devices/{deviceId}`, `GET /groups`, `GET /groups/{groupId}/devices`, `GET /volumes`, `GET /volumes/totals`, `GET /persistent-spaces`
- Olaylar: `GET /events`, `GET /events/types`, `GET /events/trend`
- İlkeler: `GET /policies`, `POST /policies/validate` (bir `workstation_protection` yapılandırmasını kaydetmeden denetler)
- Komutlar: `POST /commands` (hedef cihaz başına bir komut; eylemler `set_mode`, `configure`, `status`, `diagnostics`, `maintenance`, `maintenance_cancel`, `discard_maintenance`, `engine_install`, `engine_uninstall`, `set_local_password`, `power`, `notify`, `wake_on_lan`; `Idempotency-Key` üst bilgisi desteklenir), `GET /commands`, `GET /commands/catalog`, `GET /commands/{commandId}`, `GET /command-batches/{batchId}`, `POST /commands/{commandId}/cancel`, `POST /approvals/{approvalId}/approve|reject`
- Bakım: `GET|POST /schedules`, `POST /schedules/preview`, `GET|PUT|PATCH|DELETE /schedules/{id}`, `GET /schedules/{id}/executions`, `GET /maintenance-executions`, `GET|POST /blackouts`, `PUT|PATCH|DELETE /blackouts/{id}`
- Motor sürümleri: `GET|POST /releases`, `PUT|PATCH|DELETE /releases/{id}`, `POST /releases/{id}/activate|retire|deploy` (deploy `force` ve `allow_downgrade` kabul eder)
- Kurtarma: `POST /recovery/response` (hız sınırlı; 10 haneli kodu bir kez döndürür), `POST /devices/{deviceId}/recovery-key/forget` (saklanan kurtarma anahtarını unutur, böylece motorun teslim ettiği sonraki anahtar saklanır; gövde `reason`, 5 ile 500 karakter; anahtar saklı değilken `409 recovery_key_unavailable`, cihaz farklı bir anahtar sunmadığında `409 no_refused_recovery_key`), `GET /recovery/operations`, `GET /recovery/coverage`
- Ayarlar: `GET|PUT|PATCH /settings`, `PUT|DELETE /settings/local-password`, `POST /settings/local-password/push`
- Cihaz tarafı (herkese açık grup, cihaz kimlik doğrulaması): `POST /api/v1/device/checkin` ve `/heartbeat` isteğe bağlı bir `protection` nesnesi kabul eder ve `protection_ack` ile yanıtlar (saklanandan farklı bir kurtarma anahtarı yalnızca istek cihazın anahtarıyla imzalandığında saklanır ve onaylanır; aksi halde reddedilir, onaylanmaz ve `recovery_key_refused` olarak kaydedilir); `POST /api/v1/device/job-result` `result.protection` kabul eder ve ayrıca `protection_ack` ile yanıtlar; `GET /api/v1/protection/engine-releases/{releaseId}/download` bir motor paketini akıtır ve göreli imzalı bir URL gerektirir.

## 3. Konsol/Artisan İşlevleri
Kaynak: `backend/routes/console.php`

- `php artisan inspire`
  - İlham verici bir söz yazdırır.
- `php artisan dms:keys:rotate {kid?}`
  - Komut imzalama anahtarını döndürür/etkinleştirir.
- `php artisan dms:device-keys:renew {device_id?*} [--expired]`
  - Adı verilen cihazların istek imzalama anahtarlarına bir yıl daha verir; `--expired` ile bitiş tarihi geçmiş, iptal edilmemiş her anahtara verir (ikisi birlikte: yalnızca adı verilen cihazların süresi dolmuş anahtarları). Her anahtar için `device.signing_key.renewed` denetim kaydını yazar; bitiş tarihi olmayan anahtarlara dokunulmaz.
  - Doğrulanmış imzalı bir cihaz isteği anahtarını zaten yeniler (ayda en fazla bir kez); bu nedenle komut, bir yıldır doğrulanmış istek göndermeyen cihaz içindir. Anahtarı yenilenene kadar o cihazın istekleri eski tür olarak günlüğe yazılır (varsayılan mod) veya `signing_key_expired` nedeniyle reddedilir (`DMS_DEVICE_REQUEST_AUTH_MODE=required_for_all`).
- `php artisan dms:behavior:dataset:backfill --days=30`
  - Saklanan davranış günlüklerinden yerel yapay zekâ eğitim veri kümesi JSONL dosyasını yeniden oluşturur.
- `php artisan dms:approvals:sweep`
  - `expires_at` süresini aşan bekleyen onay isteklerini sona erdirir ve SLA ihlallerini raporlar.
- `php artisan dms:devices:decommission-run` (her dakika zamanlanır)
  - Süren "DMS'den ve etki alanından kaldırma" çalıştırmalarını ilerletir: zaman aşımları ve yeniden başlatmadan sonra geri gelen bilgisayarlar.
- `php artisan dms:protection:dispatch-maintenance [--now=<ISO-8601>] [--skip-housekeeping]`
  - İş İstasyonu Koruması zamanlayıcı vuruşu (her dakika, çakışmadan): zamanı gelen bakım pencerelerini açar, bunları eşzamanlılık sınırlı dalgalar halinde gönderir, biten pencereleri kapatır, teslim edilmemiş komutların süresini doldurur. `php artisan schedule:run` komutunun her dakika çalışmasını (veya Docker `scheduler` kapsayıcısını ya da `dms-scheduler` supervisor programını) gerektirir.
  - `--now` başka bir andaki duruma göre değerlendirir (tanılama: gerçek işler gönderir). `--skip-housekeeping` teslim edilmemiş komutların süresini doldurmayı atlar. Sayaçları yazdırır (açılan, kaçırılan ve biten pencereler, atlananlar, gönderilenler, başarısız olanlar, zaman aşımına uğrayanlar, süresi dolan komutlar). İş acil durdurma anahtarı açıkken hiçbir şey gönderilmez.
- `php artisan dms:protection:engine-build [--if-needed] [--force]`
  - Koruma motorunu birlikte gelen kaynaktan (`../freeze` veya `/var/www/freeze` ya da `DMS_ENGINE_BUILD_SOURCE_PATH`) .NET SDK ile derler, DMS programlarını imzalar, bu sürüme sahip olmayan her kuruluş için kaydeder ve elle yüklenmiş bir paket etkin değilse etkinleştirir. `--if-needed` (her dakika zamanlanır) her kuruluşta sürüm varsa veya bir hata altı saatten yeniyse hiçbir şey yapmaz; `--force` yeniden derler ve yeniden kaydeder. Yaklaşık 200 MB boş disk alanı ve ilk derlemede nuget.org erişimi gerekir.
- `php artisan dms:protection:prune-events [--days=N]`
  - Saklama süresinden eski koruma olaylarını ve biten bakım çalıştırmalarını siler (`--days`, varsayılan `protection.events.retention_days` ayarı, 365). Komutlar ve denetim günlükleri korunur. Her gün 03:15'te zamanlanır.
- `php artisan dms:intelligence:prune [--days=N]`
  - Saklama süresinden eski uç nokta zekâsı geçmişini siler (`--days`, varsayılan `DMS_INTELLIGENCE_HISTORY_DAYS`, 30): sağlık anlık görüntüleri, sağlık ve risk puanları ile özellik anlık görüntüleri. Her giriş bunların her birine bir satır ekler; bu komut olmadan veritabanı sınırsız büyür. Her bilgisayarın en yeni satırı her zaman korunur. Bulgulara, olaylara, kararlara ve denetim günlüklerine dokunulmaz. Her gün 03:20'de zamanlanır.
  - Yalnızca bir bilgisayarın en yeni sağlık anlık görüntüsü ham telemetrinin tamamını (envanter, olay ve işlem listeleri, yaklaşık 300 KB) tutar; eski anlık görüntüler ölçümlerini korur. Mevcut bir sunucuda, güncellemeden sonra komutu bir kez çalıştırın ve ardından alanı geri alın (SQLite: `VACUUM`; MySQL: `OPTIMIZE TABLE device_health_snapshots`).
- `php artisan dms:jobs:housekeeping`
  - Silinen cihazların ve iptal edilen işlerin çalıştırmalarını, işleri sona ermeden önce alınmayan çalıştırmaları, `jobs.stale_running_hours` (varsayılan 24) sonra yanıtsız çalıştırmaları ve çalıştırması kalmayan işleri kapatır (bkz. 1.8). Neleri kapattığını yazdırır. Her 15 dakikada, çakışmadan zamanlanır.
- `php artisan dms:imaging:process [--limit=3]`
  - İmajlama (1.14): hiçbir kuyruk işçisinin almadığı (`sync` kuyruğu, durmuş bir işçi) tamamlanmış yüklemeleri özetler ve inceler ve `imaging.abandon_after_hours` (48) boyunca ilerlemeyen yüklemeleri siler. Her dakika, çakışmadan zamanlanır.
- `php artisan dms:imaging:tick`
  - İmajlama (1.14): zamanlanmış zamanı gelen hazırlanmış yeniden imajlamaları başlatır, `imaging.stall_hours` (6) içinde geri dönmeyen silahlı yeniden imajlamaları durmuş olarak işaretler ve grup imajlarının zamanlanmış değişimlerini kuyruğa alır. Her beş dakikada zamanlanır.
- `php artisan dms:identity:run-due`
  - Her dakika: zamanı gelen yerel yönetici parola döndürmelerini kuyruğa alır, geçici yönetici yetkilerini sona erdirir, zamanı gelen dizin eşitlemelerini çalıştırır, ardından aralığı geçtiğinde veya bir eşitleme az önce başarılı olduğunda hesap yaşam döngüsünü (1.15) çalıştırır.
- `php artisan dms:printing:tick`
  - Yazdırma (1.19). Her 5 dakikada, kuruluş başına: istenen yazıcıları son uygulananlardan farklı olan her bilgisayar için bir `print_sync` kuyruğa alır (geri çekilmeye uyarak), reddedilen bilgisayarları yeniden denetler (örneğin bir ajan yükseltmesinden sonra) ve önbellekteki PaperCut durumunu yeniler. Yazdırması kapalı bir kuruluş için hiçbir şey yapmaz.
- `php artisan dms:gpo:tick`
  - Grup İlkesi (1.13). Modül kapalıyken bekleyen `gpo_refresh` ve `gpo_report` işlerini ve çalıştırmalarını iptal eder. Aksi halde, ajan 1.7.9 veya üstü olan çevrimiçi, etki alanına katılmış bilgisayarlardan, raporları `gpo.report_interval_hours` süresinden (varsayılan 24; 0 kapatır) eskiyse yeni bir rapor ister; çalıştırma başına en fazla 50. Saatlik zamanlanır.

- `php artisan dms:health-check [--trigger=manual|upgrade|daily]`
  - Sağlık denetimini (1.20) çalıştırır: sunucu testleri ve test bilgisayarı. Her gün 04:10'da zamanlanır (`--trigger=daily`); bir yükseltmeden sonra da bir kez başlatılır.
- `php artisan dms:health:tick`
  - Sağlık denetimi (1.20). Her dakika: bekleyen bir çalışmayı başlatır, test bilgisayarı yanıt vermiş veya zaman aşımına uğramış çalışmaları bitirir ve dikkat öğesini ekler veya kaldırır.
- `php artisan dms:power:tick`
  - Güç programları (1.22). Her dakika: etkin programların zamanı gelen kapatma ve uyandırma eylemlerini kuyruğa alır, meşgul bilgisayarları atlar ve sonuçları bilgisayar bazında kaydeder.
- `php artisan dms:software-usage:prune [--days=400]`
  - Yazılım kullanımı (1.21). `--days` değerinden (varsayılan 400) eski kullanım satırlarını siler. Her gün 03:55'te zamanlanır.

## 4. Arka Uç Betik İşlevleri
Kaynak klasör: `backend/scripts`

### 4.1 Yedekleme/Geri Yükleme ve Derleme
- `backup.ps1` -> arka uç yedek arşivi oluştur
- `restore.ps1` -> yedek arşivinden geri yükle
- `build-agent.ps1` -> ajan yapıtlarını derle/paketle
- `bootstrap-enable-remote-deploy.ps1` -> Windows ana bilgisayarı uzaktan dağıtım önkoşulları için yapılandır

### 4.2 Hata Ayıklama/Yardımcı Betikler
- `e2e-device-test.php` -> uçtan uca cihaz API akışı denetimleri
- `queue-one-run.php` -> test/hata ayıklama için bir çalıştırmayı kuyruğa al
- `queue-debug-runs.php` -> hata ayıklama çalıştırmalarını kuyruğa al
- `requeue-run.php` -> başarısız/bekleyen çalıştırmayı yeniden kuyruğa al
- `inspect-run.php` -> çalıştırma yükünü/durumunu incele
- `inspect-run-eloquent.php` -> çalıştırmayı Eloquent ile incele
- `find-device-assignment.php` -> ilke/paket atama durumunu incele
- `print-php-canonical.php` -> kanonik JSON/özet tanılama yardımcısı

### 4.3 Örnek Yük Dosyaları
- `command-sample.json`
- `command-sample-new.json`
- `keyset-sample.json`
- `last-checkin.json`

## 5. Ajan Çalışma Zamanı İşlevleri
Birincil kaynaklar:
- `agent/src/Dms.Agent.Service/Worker.cs`
- `agent/src/Dms.Agent.Core/Jobs/JobProcessor.cs`
- `agent/src/Dms.Agent.Core/Jobs/Handlers/Handlers.cs`
- `agent/src/Dms.Agent.Core/Transport/*`

### 5.1 Çekirdek Çalışma Zamanı
- Düzenli giriş ve yürütme için Windows hizmeti çalışan döngüsü
- Cihaz kaydı önyüklemesi ve kimliğin kalıcı hale getirilmesi
- Yeniden oynatma korumalı imzalı komut doğrulaması
- Arka uca ACK/sonuç iletimi
- Uyumluluk ve envanter toplama yardımcıları

### 5.2 Desteklenen Ajan İş İşleyicileri (JobProcessor'da etkin)
- `install_package`
- `uninstall_package`
- `install_msi`
- `uninstall_msi`
- `install_exe`
- `uninstall_exe`
- `install_custom`
- `install_archive`
- `uninstall_archive`
- `reconcile_software_inventory`
- `apply_policy`
- `run_command`
- `create_snapshot`
- `restore_snapshot`
- `update_agent`
- `uninstall_agent`: `DMSAgent-Watchdog` zamanlanmış görevini her zaman siler; isteğe bağlı `remove_device_certificate` (yalnızca `CN=<device id>` sertifikalarını ve DMS anahtarlarını kaldırır) ve `restart_after_seconds` (30-600, temizlikten sonra bilgisayarı yeniden başlatır).
- `install_package` / `uninstall_package` (winget): `winget_id`, isteğe bağlı `scope` (machine|user), `version` (yalnızca kurulum), `source` (varsayılan `winget`); her biri katı bir desene karşı denetlenir. winget.exe önce PATH içinde, yoksa Program Files\WindowsApps altındaki en yüksek `Microsoft.DesktopAppInstaller_*_x64|arm64__8wekyb3d8bbwe` klasöründe (hizmet LocalSystem olarak çalışır), yoksa kullanıcı takma adında bulunur; eksikse: `winget_not_found`. Zaten kurulu (0x8A150061) ve daha yenisi yok (0x8A15002B) kurulu sayılır; bulunmayan bir uygulamanın kaldırılması (0x8A150014) `already_absent` ile başarılı olur. Kaldırma yalnızca kimlikle eşleşir (`--source`/`--scope` yok). App Installer'ın winget'i kendi klasöründe, kendi klasörü ve mimarisinin en yeni `Microsoft.VCLibs.140.00(.UWPDesktop)` klasörleri PATH'in önüne konarak başlatılır (aksi halde Visual C++ Redistributable olmayan bilgisayarlarda 0xC0000135). `installer_type` (msi, msix, exe, ...) birkaç yükleyici sunan bir paketin yükleyicisini seçer. Bir başarısızlık `error` alanını boş bırakır (winget nedenini yalnızca bilgisayarın dilinde yazdırır); bu nedenle sunucu çıkış kodunu `last_error` içinde adlandırır (`App\Services\Packages\WingetFailure`); bir yükleyici özet uyuşmazlığı (0x8A150011: yayıncı, winget kataloğu güncellenmeden dosyayı değiştirdi) ve bilinmeyen bir kimlik (0x8A150014) kendiliğinden yeniden denenmez, diğer winget kodları denenir. DMS özet denetimini asla geçersiz kılmaz; hemen kurmak için yayıncının yükleyicisini bir MSI veya EXE paketi olarak ekleyin.
- Kaldırma doğrulaması (`UninstallVerification`): başarı bildiren bir winget, EXE veya MSI kaldırmasından sonra, sürümün algılaması (her kaldırmayla gönderilir) 2 dakika içinde uygulamayı bulmayı bırakmalıdır; aksi halde iş `still_installed` ile başarısız olur. Bir winget paketi, üreticinin kendi sessiz kaldırmasını `uninstall_args.uninstall_command` içinde belirtebilir (`uninstall_exe` olarak gönderilir).
- `domain_leave`: yük `workgroup` (varsayılan `WORKGROUP`, 1-15 harf, rakam, tire) ve isteğe bağlı `expected_domain`. `state_conflict` (dondurulmuş), `is_domain_controller`, `domain_mismatch` durumlarında reddeder; AD hesabını devre dışı bırakmadan `NetUnjoinDomain` (etki alanı kimlik bilgisi yok; sunucu hesabı siler), ardından çalışma grubu. Başarı `{previous_domain, workgroup, already_workgroup, restart_required, workgroup_set}`; hatalar `unjoin_failed` (`win32_error`), `join_state_unknown`, `invalid_request`. Kendiliğinden yeniden başlatılmaz.
- `gpo_refresh` (ajan 1.7.9+): stdin kapalı olarak `gpupdate.exe /target:computer /force /wait:600` (bilgisayarı asla yeniden başlatmaz), ardından bir rapor. Kendiliğinden yeniden denenmez. Dondurulmuş bir bilgisayarda sonuç "yeniden başlatmada atıldı" bildirimini taşır.
- `gpo_report` (ajan 1.7.9+): `gpresult.exe /scope computer /x` (ve oturum açmış etki alanı kullanıcısı için `/scope user`), DTD işleme kapalı olarak ayrıştırılır; sunucu uygulanan ve reddedilen GPO'ları nedeniyle saklar (`gpo_device_reports`, `gpo_device_report_gpos`). Yalnızca etki alanına katılmış bilgisayarlar için.
- İmajlama (ajan 1.8.0+, motor 0.7.0+; yalnızca İmajlama sayfaları tarafından oluşturulur, asla genel iş API'si üzerinden değil, kendiliğinden asla yeniden denenmez): `image_stage` (64 MiB parça başına SHA-256 ile sürdürülebilir indirme, ardından `dmsfreeze recovery import-image` / `import-winpe`), `image_deploy` (kişiselleştirmeyi al, `recovery reimage --personalize`, yeniden başlat), `image_capture` (WinPE'yi hazırla, ayrık SYSTEM görevi: ajanı ve motoru kaldır, sysprep, `recovery arm-capture`, yeniden başlat), `image_cancel` (silahlanmış tek seferlik önyüklemeyi kaldır), `domain_join_odj` (kit bilgisayarları: sunucudan gelen blobla `djoin /requestODJ /loadfile <blob> /windowspath %SystemRoot% /localos`, ardından yeniden başlat). Yeniden imajlamadan sonra önyükleme, ajanı kayıt yenileme belirteciyle yeniden kurar; ajan `\DMSRecovery\result.json` dosyasını bildirir ve bir yakalamayı oradan yükler. Envanter `smbios_uuid`, `system_sku` ve `imaging` (imaj işaretleyicisi) ekler.
- `print_sync` (ajan 1.10.0+, Yazdırma 1.19; yalnızca Yazdırma modülü tarafından oluşturulur, asla genel iş API'si üzerinden değil, kendiliğinden asla yeniden denenmez): yük, istenen yazıcıların tam listesi (`ipp`, `smb`, `tcpip`) ve PaperCut istemci ayarlarıdır. Ajan her girdiyi doğrular (bir kötü girdi işin tamamını reddeder ve hiçbir şeyi değiştirmez), eksik olanları ekler, yalnızca kendi eklediği yazıcıları kaldırır (`ProgramData\DMS\Agent\state\printing` altında imzalı defter), yazıcı başına bir durum bildirir ve hizmet başlangıcında saklı durumu yeniden uygular (dondurulmuş bilgisayarlar). Yazıcı işleri, `-File` ile gönderilen `dms-printing.ps1` üzerinden çalışır; Point and Print değerleri yalnızca okunur.
- `agent_seal` (ajan 1.8.1+, İmajlama): hâlâ kayıtlıyken imaj belirtecini alır, yanıtlar, ardından kimliğini kaldırır (tutulacaklar listesi: yalnızca sunucu adresi ve aktarıcılar, güven paketi, sabitlenmiş güven deposu, anahtar kümesi önbelleği, bütünlük bildirimi ve motor klasörü kalır; cihaz sertifikası ve anahtarı gider) ve sessiz kalır. Mühürlü bir ajan (makine SID'li `%ProgramData%\DMS\seal.json`), makine SID'i değişene (sysprep /generalize) ve kurulumun `ImageState` değeri tamamlanana kadar hiçbir şey göndermez; ardından artakalan kimlik dosyasını kaldırır, imaj belirteciyle kaydolur ve mührü kaldırır. Hizmet fiilleri: `Dms.Agent.Service.exe seal --token-file <file> [--api-base-url <url>]` (hiç kaydolmamış bir kurulum yönetici olarak, veya herhangi bir kurulum SYSTEM olarak), `unseal`, `seal-status` (JSON; belirteç asla yazdırılmaz).
- Koruma iş türleri (5.3): `protection_set_mode`, `protection_configure`, `protection_status`, `protection_diagnostics`, `protection_maintenance`, `protection_maintenance_cancel`, `protection_discard_maintenance`, `protection_engine_install`, `protection_engine_uninstall`, `protection_set_local_password`, `power_action`, `notify_users`, `wake_on_lan`

### 5.3 İş İstasyonu Koruması (ajan)
Kaynak: `agent/src/Dms.Agent.Core/Protection/**`, `agent/src/Dms.Agent.Core/Jobs/Handlers/RebootRestoreProfiles.cs`. Sözleşme: `freeze/docs/INTEGRATION_CONTRACT.md` bölüm 4.
Ajan, DMS Freeze motoruyla (Windows hizmeti `DmsFreeze`) `\\.\pipe\dms-freeze-v1` adlı kanal üzerinden `Dms.Freeze.Client` istemci SDK'sı ile konuşur. Ajan SYSTEM olarak çalışır ve motor kimlik olarak SYSTEM'e güvenir.
- Koruma iş türleri: `protection_set_mode`, `protection_configure`, `protection_status`, `protection_diagnostics`; `protection_maintenance` (bakım orkestratörü: ön kontrol, bildirim, çözme, görevler, yeniden dondurma, doğrulama; durumu `C:\ProgramData\DMS\Agent\state\maintenance` içindedir) ve `protection_maintenance_cancel`; `protection_engine_install` ve `protection_engine_uninstall`; `protection_set_local_password`; `power_action` (`restart`, `shutdown`, `logoff`, `lock`), `notify_users` ve `wake_on_lan`. Bakım görevleri yazılım iş türleri ve `run_command` olabilir.
- Koruma raporu: her giriş isteğe bağlı `protection` nesnesini taşır (motorun raporu veya motor kurulu değilse ya da çalışmıyorsa salt okunur bir yoklama). Sunucu `protection_ack` ile yanıtlar ve ajan ancak o zaman motora kurtarma anahtarını ve onaylanan olayları göndermeyi bırakmasını söyler. Ajan cihaz isteklerini kayıtta kaydettiği anahtarla imzalar. Sunucu, saklanan bir kurtarma anahtarını farklı biriyle değiştirmeden önce bu imzaya güvenir; bir anahtarı reddettiğinde `protection_ack` anahtar kimliği taşımaz ve motor onu sunmaya devam eder. Koruma işlerinin sonuçları, işlemden sonra alınan bir `protection` raporu taşır.
- Idempotency (tekrar güvenliği): yinelenen bir `command_id` özgün sonucu döndürür. Motor kendi yeniden oynatma önbelleğini tutar; `power_action`, `notify_users`, `wake_on_lan`, `protection_engine_install` ve `protection_engine_uninstall` ayrıca kalıcı bir günlük kullanır: `C:\ProgramData\DMS\Agent\state\commands\journal.json` (200 girdi, iki gün).
- Asgari yeniden başlatma gecikmesi: ajanın başlattığı her yeniden başlatma veya kapatma, `delay_seconds` veya `restart_delay_seconds` ne derse desin en az 10 saniye bekler (`power_action` sonuçları `requested_delay_seconds` bildirir). Bir iş yükünün `restart` nesnesi içindeki `force` yok sayılır.
- `apply_policy`, `workstation_protection` kuralını motorun `configure` işlevine yönlendirir. Yalnızca yapılandırmadır: istenen bir modu asla değiştirmez ve asla yeniden başlatmaz. Her koruma işi gibi, `DMS_SIGNATURE_BYPASS` açıkken reddedilir.
- `protection_engine_install`, `version`, `artifact_url`, `sha256` ve `size_bytes` gerektirir ve isteğe bağlı `allow_downgrade` alır. Ajan sürüm paketini indirir, boyutu ve SHA-256'yı denetler, `C:\Program Files\DMS Agent\engine-staging\<guid>` içine açar (SYSTEM ve Administrators ile sınırlı), `installer\install-engine.ps1` dosyasını çalıştırır ve motorun el sıkışmasını denetler. Geçerli oturum korunurken `state_conflict` ile ve `allow_downgrade` true değilse kurulu olandan düşük bir sürüm için reddedilir.
- `DMS_ALLOW_INSECURE_RECOVERY_KEY`: sunucu adresi başka bir bilgisayara düz `http` olduğunda motorun kurtarma anahtarı gönderilmez (rapor `recovery_key: null` ve bir uyarı taşır). Anahtarı yine de göndermek için ajanda `true` olarak ayarlayın (bir sistem ortam değişkeni; ajan hizmetini yeniden başlatın). Varsayılan: ayarlı değil.
- `uninstall_agent` retleri: geçerli oturumda herhangi bir birim korunurken veya motor kurulu ama durumu okunamıyorsa `state_conflict`; güvensiz bir `install_dir` veya `data_dir` için `invalid_request`. `C:\ProgramData\DMS\Freeze` klasörünü asla silmez.
- Yazılım işleri, `run_command` ve `update_agent` davranışlarını korur. Geçerli oturum korunuyor ve bakımda değilken sonuçları `protection_notice` (`changes_discarded_on_restart`) taşır.
- Bir seferde bir yazılım işi veya bakım görevi çalışır; başka bir yazılım işi geçici `E_TRANSIENT` hatasını alır ve sunucu onu yeniden dener. Başka bir cihaz için imzalanmış bir komut `E_WRONG_DEVICE` ile reddedilir (onaylanmaz, yürütülmez).
- `reboot_restore_mode` profili `full_restore_fast` tarafsız addır; eski ad hâlâ kabul edilir.

## 6. İşlev Sahiplik Haritası
- Web/arayüz denetleyicileri:
  - `backend/app/Http/Controllers/Web/<Area>/*Controller.php` (Dashboard, Devices, Groups, Packages, Policies, Jobs, Agent, Access, Settings, Security, Profile, Saas, Docs, Notes, Audit; eski `AdminConsoleController` bölündü, bkz. `docs/strategy/MODULES.md`)
  - ortak yardımcılar: `backend/app/Services/{Policies,Packages,Agent,Devices,Assets}/*`, `backend/app/Support/Admin/*`
  - `backend/app/Http/Controllers/Web/AdminAuthController.php`
- API denetleyicileri:
  - `backend/app/Http/Controllers/Api/V1/*`
- API rota kaydı:
  - `backend/routes/api.php`
- Web rota kaydı:
  - `backend/routes/web.php`
- Konsol rota kaydı:
  - `backend/routes/console.php`
- Ajan komut yürütme:
  - `agent/src/Dms.Agent.Core/Jobs/JobProcessor.cs`
  - `agent/src/Dms.Agent.Core/Jobs/Handlers/Handlers.cs`
- İş İstasyonu Koruması:
  - API denetleyicileri: `backend/app/Http/Controllers/Api/V1/Protection/*`; web denetleyicileri: `backend/app/Http/Controllers/Web/Protection/*`; görünümler: `backend/resources/views/admin/protection/*`
  - Hizmetler ve zamanlayıcı: `backend/app/Services/Protection/**`, `backend/app/Console/Commands/*Protection*.php`
  - Yapay zekâ eylemleri ve bekçi: `backend/app/Domain/Remediation/Protection*.php`, `backend/app/Domain/Common/DeviceProtectionFactsBuilder.php`
  - Ajan: `agent/src/Dms.Agent.Core/Protection/**`
  - Motor, istemci SDK'sı ve konsol: `freeze/src/**` (bkz. `freeze/README.md`)

## 7. Güncelleme Kuralı
Herhangi bir rota/iş türü/betik eklerken veya değiştirirken, işlevsel envanterin doğru kalması için bu dosyayı aynı PR'da güncelleyin.

## 8. Yapay Zekâ/Zekâ Operasyonları
- Asistan önerileri, geçerli uç nokta zekâsı bağlamından ve isteğe bağlı OpenAI yanıtlarından üretilir.
- Davranış telemetrisi alma uç noktası:
  - `POST /api/v1/device/behavior-log`
  - `X-DMS-Behavior-Token` veya yakın zamanlı geçerli bir `checkin_id` yedek eşleşmesi gerektirir.
- Veri kümesi yardımcısı:
  - `php artisan dms:behavior:dataset:backfill --days=30`
  - `storage/app/behavior_models/datasets/latest.jsonl` dosyasını saklanan davranış günlüklerinden yeniden oluşturur.
- Onay hijyeni yardımcısı:
  - `php artisan dms:approvals:sweep`
  - Eskimiş bekleyen onay isteklerini sona erdirir ve SLA'yı aşan bekleyen istekleri görünür kılar.

### 8.1 İş İstasyonu Koruması ve Yapay Zekâ
Kaynak: `backend/app/Domain/Remediation/ProtectionAiActions.php`, `ProtectionActionExecutor.php`, `ProtectionJobGuard.php`, `backend/app/Domain/Common/DeviceProtectionFactsBuilder.php`.
Asistan, düzeltme planlayıcısı ve otonom yanıt motoru tam olarak üç koruma eylemi önerebilir. Parametreleri kodda sabittir ve asla yapay zekâ çıktısından alınmaz.

| Eylem | Cihaza ne gönderir | Onaylar |
|---|---|---|
| `protection_refresh_status` | `protection_status` (salt okunur rapor) | plan adımı dışında yok |
| `protection_collect_diagnostics` | `protection_diagnostics` (ön kontroller, olaylar, günlük sonu; salt okunur) | plan adımı dışında yok |
| `protection_refreeze` | yeniden başlatma `none` ile dondurulmuş `protection_set_mode` (sonraki yeniden başlatmada dondurulur; hiçbir şey yeniden başlatılmaz) | Onaylı bir düzeltme planı, ardından `protection.operate` iznine sahip bir kullanıcının komutu ikinci kez onaylaması |

- Yapay zekâya asla sunulmayanlar: her türlü çözme, güç eylemleri, Wake-on-LAN, bildirimler, bakım, yapılandırma, motor kurma veya kaldırma, konsol parolası, kurtarma kodları. `ProtectionJobGuard`, her genel düzeltme, geri alma ve otonomi yolunda koruma iş türlerini ve UWF, motor, disk ve sürücü araçlarını reddeder (`403 protection_job_type_reserved`).
- Yeniden dondurma yalnızca çevrimiçi olan, korunması beklenen, `unprotected` bildiren, bakımda veya acil kurtarmada olmayan ve açık başka bir mod veya bakım komutu bulunmayan cihaz için önerilir. Denetim plan yürütülürken tekrarlanır. İş acil durdurma anahtarı bunu engeller.
- Otonom motor, ilke modu ne derse desin yeniden dondurmayı onay gerektiren olarak ele alır. Genel onay uç noktaları koruma onaylarını reddeder (`409`): bunlara İş İstasyonu Koruması sayfalarında veya `POST /api/v1/protection/approvals/{id}/approve|reject` ile karar verin; onaylamak karar veren yöneticiden kendi parolasını ister (`confirm_password`) ve isteyen kişi onaylayabilir.
- Asistan salt okunur koruma olgularını alır. Durumu tam olarak `protected` değilse bir cihaza korunuyor demez; hiç rapor vermemiş bir cihaz bilinmiyor olarak tanımlanır.
- Risk sinyalleri (`RiskScoringService`): koruma zorlanmıyor (korunması beklenir, ancak 240 dakika boyunca unprotected veya hata; 1440 sonrası daha yüksek), kaplama kritik veya tükenmiş, `state_not_durable`, motor kurulu ama ulaşılamıyor, tekrarlanan bakım başarısızlıkları, 1440 dakikadır bekleyen yeniden başlatma. Eşikler: `DMS_PROTECTION_RISK_NOT_ENFORCED_AFTER_MINUTES` (240), `DMS_PROTECTION_RISK_NOT_ENFORCED_ESCALATE_AFTER_MINUTES` (1440), `DMS_PROTECTION_RISK_RESTART_PENDING_AFTER_MINUTES` (1440), `DMS_PROTECTION_RISK_MAINTENANCE_FAILURES` (2) ve `DMS_PROTECTION_RISK_MAINTENANCE_WINDOW_DAYS` (14). Otonom yanıt tohumlayıcısı her sinyali yukarıdaki eylemlerle eşler.

## 9. Çekirdek Modüller Nasıl Çalışır (Örnekler)

### 9.1 Genel Bakış Paneli
- Önce filo sağlığını, yayılım riskini ve güvenlik duruşunu görmek için kullanın.
- Örnek:
  - Bir ilke yayılımı başarısız işler oluşturur.
  - `Genel Bakış` sayfasını açın, ani artışı belirleyin, ardından hatalı atamayı düzeltmek veya kaldırmak için `Görevler` veya `İlkeler` sayfasına geçin.

### 9.2 Cihaz Kaydetme
- İlk bilgisayardan önce (Dokümanlar, Başlangıç, "Bilgisayarları kaydetmeden önce sunucuyu hazırlayın"): kurulum sihirbazını bitirin, HTTPS'i açın, sunucu sertifikasının bilgisayarların kullandığı adresi kapsadığını denetleyin, Ajan dağıtımında (`/admin/agent`, Derle ve Kaydet) bir ajan sürümü derleyip etkinleştirin, Bağlantı Testi'ni çalıştırın ve bilgisayarlardan TCP 443'ü açın.
- İsteğe bağlı, ilk bilgisayarlar kaydedildikten sonra: yazıcılar. Dokümanlar, Başlangıç, "Yazdırma"yı isteğe bağlı bir adım olarak listeler; Yazdırma altında kurun (1.19, işletim kılavuzu `docs/runbooks/operations.md` "Set up printing"). Bir bilgisayar yazıcıları yalnızca ajan 1.10.0 veya daha yenisiyle alır; bu nedenle yazıcı atamadan önce o kadar yeni bir ajan derleyip etkinleştirin. Bir USB kitiyle veya mühürlü bir imajla bir gruba kaydedilen bilgisayarlar artık o grubun ilkelerini, paketlerini ve yazıcılarını da alır.
- Tek Tıkla Ajan Kur'a tıklayarak imzalı bir PowerShell betiği oluşturun, ardından Windows'ta Yönetici olarak çalıştırın.
- DMS iç sertifikasıyla HTTPS üzerinden, her kurulum komutu (kopyalama komutu, `.cmd` başlatıcısı, `.ps1` betiği, yapılandırma dosyası gönderimi) DMS kök sertifikasını (yalnızca genel kısım) taşır ve sunucuyu yalnızca sertifikası o kök sertifikaya zincirleniyorsa ve komuttaki adı içeriyorsa kabul eder (`App\Services\Agent\InstallerTls`). Bilgisayarın sertifika deposuna hiçbir şey eklenmez. Veren CA'yı veya kökü yeniden düzenledikten sonra komutları yeniden oluşturun.
- Komuttaki adres sunucu sertifikasında bulunmalıdır (ajan başka her adresi reddeder). Bulunmadığında Ajan Dağıtımı ve Cihaz Kaydetme, kapsanan adreslerle birlikte kırmızı bir uyarı gösterir. Çözüm: Ayarlar > Sertifikalar ve güven, sunucu sertifikasını adresle birlikte düzenleyin, `sudo dmsctl reload-proxy` komutunu çalıştırın, ardından komutu yeniden oluşturun.
- Örnek:
  - `LAB-PC-22` bilgisayarını ekleyin.
  - `Cihazları kaydet` sayfasını açın, Tek Tıkla Ajan Kur'a tıklayın, betiği cihazda çalıştırın, ardından `Lab` grubuna ekleyin.

### 9.3 Cihazlar
- Envanteri, ağ durumunu, atamaları ve tek seferlik eylemleri incelemek için `Cihazlar` ve `Cihaz Detayı` sayfalarını kullanın.
- Örnek:
  - Bir dizüstü bilgisayar yayılımdan sonra sorun çıkarıyor.
  - Ayrıntı sayfasını açın, atamaları inceleyin, ardından yalnızca o cihaz için yeniden başlatın veya hatalı atamayı kaldırın.

### 9.4 Gruplar
- Gruplar; üye cihazlar, ilke sürümleri ve paket dağıtımları için ana hedefleme katmanıdır.
- Örnek:
  - `Lab - Floor 2` grubunu oluşturun.
  - Oda cihazlarını ekleyin, kiosk kilitleme paketini bağlayın, ardından gerekli paketleri tüm laboratuvar için bir kez atayın.

### 9.5 Paketler
- Önce bir paket kabuğu oluşturun, ardından algılama kurallarıyla sürümler oluşturun ve bu sürümleri cihazlara veya gruplara dağıtın.
- Örnek:
  - `Notepad++` paketini oluşturun, `8.9.2` sürümünü ekleyin, ardından `Paket Detayı` sayfasından `Accounting` grubuna dağıtın.

### 9.6 İlkeler
- İlkeler, atamayı ve temizlemeyi destekleyen sürümlü kurallardır.
- Örnek:
  - `Disable Control Panel` ilkesini `Lab` grubuna atayın.
  - İlke atamasını kaldırdığınızda temizleme, Windows varsayılan davranışını geri yükler.

### 9.7 Ağ İlkeleri
- Ham komut yükleri yerine rehberli DNS ve IPv4 yönetimi için `dns` ve `network_adapter` kurallarını kullanın.
- Örnek:
  - `Ethernet` bağdaştırıcısında şube ofisi DNS sunucularını ayarlayın.
  - Daha sonra ilkeyi kaldırın; böylece bağdaştırıcı otomatik DNS veya DHCP'ye döner.

### 9.8 Görevler
- Her uzaktan eylem bir iş ve pending, running, acked, completed veya failed gibi durumlara sahip cihaz çalıştırmaları olur.
- Örnek:
  - Tek bir uç noktaya karşı `hostname` ile `run_command` kuyruğa alın.
  - Cihazın işi ACK ile onayladığını ve son sonucu gönderdiğini doğrulayın.

### 9.8a Komut bütünlüğü ve çevrimdışı iş sonuçları

- Amaç: bir cihazın yalnızca sunucunun imzaladığı içerikle işlem yapmasını ve cihaz çevrimdışıyken bir sonucun kaybolmamasını sağlamak.
- Komut yükü özeti: ajanda varsayılan olarak zorunlu kılınır. `DMS_ALLOW_UNHASHED_PAYLOADS=true` yalnızca laboratuvar için bir vazgeçmedir (cihaz girişinde `payload_hash_enforced=false` olarak raporlanır).
- Geri yükleme bildirimleri (`reboot_restore_mode`): sunucu imzalı bir kapsayıcı olarak saklanır ve her başlangıçta yeniden doğrulanır; imzasız, düzenlenmiş, süresi dolmuş veya yabancı dosyalar reddedilir ve `restore_last_apply_status = refused` olarak gösterilir. Yeni bir kapsayıcı yazmak için ilkeyi cihaza yeniden uygulayın.
- Çevrimdışı sonuçlar: cihazda kuyruğa alınır (şifreli, 500 sonuç, 32 MB veya 72 saatle sınırlı, en eskiler önce atılır ve sayılır) ve yeniden bağlandıktan sonra sırayla gönderilir. Tekrarlanan sonuçlar bir kez kabul edilir (`idempotency_key`); tekrara verilen yanıt `{"ok": true, "duplicate": true}` olur.
- Nereye bakılır: Cihazlar > çalışma zamanı tanılaması (`payload_hash_enforced`, `restore_last_apply_status`, `result_outbox_pending`, `result_outbox_dropped_total`); `docs/runbooks/operations.md` içindeki "Agent integrity" işletim kılavuzu.

### 9.9 Ajan Dağıtımı
- Ajan Dağıtımı sürümleri, yükleyici oluşturmayı ve filo güncellemelerini yönetir.
- Örnek:
  - `1.10.1` sürümünü yükleyin veya otomatik derleyin, etkinleştirin, ardından bir pilot gruba güncelleme gönderin.

### 9.10 Davranış Yapay Zekâsı
- Davranış Yapay Zekâsı, uç nokta davranış günlüklerini vakalara, önerilere ve model eğitim iş akışlarına dönüştürür.
- Örnek:
  - Mesai dışı şüpheli bir araç başlatma bir vaka oluşturur.
  - Vakayı inceleyin, geçerliyse öneriyi onaylayın veya beklenen bir etkinlikse reddedin.

### 9.11 Ayarlar, Erişim ve Denetim
- Ayarlar genel güvenlik korkuluklarını tanımlar, Erişim Kontrolü kimin neyi değiştirebileceğini sınırlar ve Denetim Günlükleri önemli eylemleri kaydeder.
- Örnek:
  - Bakımdan önce acil durdurma anahtarını etkinleştirin, salt okunur bir yardım masası rolü oluşturun, ardından bir ilkeyi kimin değiştirdiğini daha sonra Denetim Günlükleri'nde doğrulayın.

### 9.12 İş İstasyonu Koruması
- Laboratuvar bilgisayarlarını bilinen bir durumda tutmak için kullanın: korunan birimler her yeniden başlatmada temel durumlarına döner. Bir cihaz yalnızca motoru onayladığında Korunuyor olarak gösterilir.
- Örnek:
  - Motoru `Lab - Floor 2` grubuna dağıtın (Korunan Cihazlar, Motoru dağıt), bir `workstation_protection` ilkesi atayın ve cihazları yeniden başlatın. Korunuyor olarak göründüklerini doğrulayın.
  - Yeni yazılımı bir bakım zamanlamasıyla kurun: her cihaz çözülür, kurar ve yeniden dondurulur. Bir pencerenin dışında korunan bir cihaza gönderilen yazılım işi başarı bildirir ve değişiklik bir sonraki yeniden başlatmadan sonra kaybolur.

### 2.5 Uygulama denetimi (kilitleme) API'si ve işleri

- İlke sürümleri (`POST /api/v1/admin/policies/{id}/versions`) `app_control` ve `device_control` kural türlerini kabul eder (sözleşme: `docs/strategy/APP_CONTROL_LOCKDOWN.md`). `mode: enforce` olan bir `app_control` kuralı, `config.approval.approval_id` panelin kaydettiği bir onay değilse (bir insan tarafından onaylanmış, tam bu içeriğe bağlı) reddedilir (422). İhlaller `rules.N.config` hataları olarak döner.
- `POST /api/v1/admin/jobs`, `app_control_revert_to_audit`, `app_control_remove` ve `app_control_report` işlerini (403 `lockdown_job_type_reserved`) ve geçersiz bir kilitleme kuralı olan bir `apply_policy` yükünü (422 `lockdown_rule_invalid`) reddeder. Bu işler yalnızca panelden (`/admin/lockdown`), oturum açmış bir kişi tarafından oluşturulur; bir onayı oluşturan veya karara bağlayan bir API yoktur.
- Cihaz tarafı: `POST /api/v1/device/job-result`, ajanın Uygulama Denetimi raporunu `apply_policy` kural satırlarından (`app_control_report`), `app_control_report` sonuçlarından ve acil durdurma ile kaldırma sonuçlarının `details.app_control_report` alanından saklar.
