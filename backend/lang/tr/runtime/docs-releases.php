<?php

// Documentation page: installing on Ubuntu with the guided installer, versions, stable releases and upgrades.
return [
    'Ubuntu or Debian (Docker). Run as a user with sudo. The installer asks for the server address.' => 'Ubuntu veya Debian (Docker). sudo yetkisi olan bir kullanıcıyla çalıştırın. Yükleyici sunucu adresini sorar.',
    'It checks the server (memory, disk, port 80, clock, internet), installs every dependency including Docker, and installs the newest stable release. For scripts give the answers:' => 'Sunucuyu denetler (bellek, disk, 80 numaralı bağlantı noktası, saat, internet), Docker dahil tüm bağımlılıkları kurar ve en yeni kararlı sürümü yükler. Betikler için yanıtları verin:',
    'Versions and upgrades' => 'Sürümler ve yükseltmeler',
    'DMS is released in versions (MAJOR.MINOR.PATCH, listed in CHANGELOG.md). A server installs only stable releases.' => 'DMS sürümler halinde yayımlanır (MAJOR.MINOR.PATCH, CHANGELOG.md dosyasında listelenir). Bir sunucu yalnızca kararlı sürümleri yükler.',
    'Stable release:' => 'Kararlı sürüm:',
    'a tag vX.Y.Z on GitHub, published only after every test and check passed. Pre-releases (v1.0.0-rc.1) and branches are for test servers.' => 'GitHub\'da vX.Y.Z etiketi; yalnızca tüm testler ve denetimler geçtikten sonra yayımlanır. Ön sürümler (v1.0.0-rc.1) ve dallar test sunucuları içindir.',
    'Check:' => 'Denetleme:',
    'shows the installed version and the newest stable release.' => 'yüklü sürümü ve en yeni kararlı sürümü gösterir.',
    'Upgrade:' => 'Yükseltme:',
    'installs the newest stable release: free-disk check, database dump, build, migrations, a health check that includes the sign-in page, and the previous version back if something fails. Afterwards it removes unused image layers and old build cache and keeps the newest 10 pre-upgrade dumps.' => 'en yeni kararlı sürümü yükler: boş disk denetimi, veritabanı dökümü, derleme, geçişler, oturum açma sayfasını da içeren bir sağlık denetimi ve bir sorun olursa önceki sürüme geri dönüş. Ardından kullanılmayan imaj katmanlarını ve eski derleme önbelleğini siler, yükseltme öncesi alınan en yeni 10 dökümü tutar.',
    'Going back:' => 'Geri dönme:',
    'downgrades are refused, because database changes are not undone. Restore a backup made with the older version instead.' => 'veritabanı değişiklikleri geri alınmadığı için eski sürüme dönüş reddedilir. Bunun yerine eski sürümle alınmış bir yedeği geri yükleyin.',
    'From GitHub:' => 'GitHub\'dan:',
    'an organization can let GitHub install each stable release on its server after a person approves it (docs/RELEASING.md). It is off until configured.' => 'bir kuruluş, her kararlı sürümün bir kişi onayladıktan sonra GitHub tarafından sunucusuna yüklenmesini sağlayabilir (docs/RELEASING.md). Yapılandırılana kadar kapalıdır.',
    'Try every new release on a test server first, and read its changelog.' => 'Her yeni sürümü önce bir test sunucusunda deneyin ve değişiklik günlüğünü okuyun.',

    // Pieces between code elements (the localizer translates each side of a <code> as its own text)
    ', a release such as' => ', örneğin bir sürüm:',
    ', or a branch on test servers only),' => ', ya da yalnızca test sunucularında bir dal),',
    '. Running it again upgrades the install, with a database dump first and an automatic rollback. Step-by-step guide:' => '. Yeniden çalıştırmak kurulumu yükseltir; önce veritabanı dökümü alınır ve hata olursa otomatik geri alınır. Adım adım kılavuz:',
    '; for a live server use a stable release tag such as' => '; canlı bir sunucu için şu gibi kararlı bir sürüm etiketi kullanın:',
    'DMS is released in versions (MAJOR.MINOR.PATCH, listed in' => 'DMS sürümler halinde yayımlanır (MAJOR.MINOR.PATCH, listesi:',
    '). A server installs only stable releases.' => '). Bir sunucu yalnızca kararlı sürümleri yükler.',
    'a tag' => 'bir etiket:',
    'on GitHub, published only after every test and check passed. Pre-releases (' => 'GitHub\'da; yalnızca tüm testler ve denetimler geçtikten sonra yayımlanır. Ön sürümler (',
    ') and branches are for test servers.' => ') ve dallar test sunucuları içindir.',
    'an organization can let GitHub install each stable release on its server after a person approves it (' => 'bir kuruluş, her kararlı sürümün bir kişi onayladıktan sonra GitHub tarafından sunucusuna yüklenmesini sağlayabilir (',
    '). It is off until configured.' => '). Yapılandırılana kadar kapalıdır.',

    // Full-screen installer menu
    'In a terminal the installer is a full-screen menu: install, upgrade, HTTPS and Windows sign-in, services and logs, backup and restore, diagnostics, repair and uninstall, with a progress screen for every step. Open it again later with' => 'Terminalde yükleyici tam ekran bir menüdür: kurulum, yükseltme, HTTPS ve Windows oturum açma, hizmetler ve günlükler, yedekleme ve geri yükleme, tanılama, onarım ve kaldırma; her adım için bir ilerleme ekranı vardır. Daha sonra yeniden açmak için:',
    '. Uninstall keeps all data unless you type the server\'s name to delete everything.' => '. Kaldırma, her şeyi silmek için sunucunun adını yazmadığınız sürece tüm verileri korur.',
    '- The installer is a full-screen menu with a progress screen (install, upgrade, integrations, services, backup and restore, diagnostics, repair, uninstall); sudo dms-setup opens it again.' => '- Yükleyici, ilerleme ekranı olan tam ekran bir menüdür (kurulum, yükseltme, tümleştirmeler, hizmetler, yedekleme ve geri yükleme, tanılama, onarım, kaldırma); sudo dms-setup onu yeniden açar.',

    // Release upload limits: the PHP values themselves are marked translate="no"
    'The server accepts up to # MB, but PHP currently allows uploads of' => 'Sunucu en çok # MB kabul eder, ancak PHP şu anda en fazla şu boyutta yüklemelere izin veriyor:',
    'with a request limit of' => 've istek sınırı:',
    '(php.ini: upload_max_filesize, post_max_size).' => '(php.ini: upload_max_filesize, post_max_size).',

    // Agent backend: no start button any more, the server runs it as a service
    'The server restarts it by itself. If this stays, check it on the server:' => 'Sunucu onu kendiliğinden yeniden başlatır. Bu uyarı kalırsa sunucuda denetleyin:',
    'The server runs it as its own service and restarts it by itself. If it stays not running, check it on the server:' => 'Sunucu onu kendi hizmeti olarak çalıştırır ve kendiliğinden yeniden başlatır. Çalışmamaya devam ederse sunucuda denetleyin:',
    // Classroom timetable: the time zone is shown next to it, untranslated
    'Starts' => 'Başlangıç',
    // Changelog
    'Versions and releases; guided installer; Laravel 12 and security updates.' => 'Sürümler ve yayımlar; rehberli yükleyici; Laravel 12 ve güvenlik güncellemeleri.',
    '- DMS now has versions (first: 0.9.0, for a pilot). A release is published on GitHub only after every test and check passed; servers install stable releases only.' => '- DMS artık sürümlere sahip (ilki: 0.9.0, pilot için). Bir sürüm GitHub\'da yalnızca tüm testler ve denetimler geçtikten sonra yayımlanır; sunucular yalnızca kararlı sürümleri yükler.',
    '- The Ubuntu installer checks the server, installs every dependency, asks for the server address and shows each step. New commands: dmsctl version and dmsctl upgrade (newest stable release, no downgrades).' => '- Ubuntu yükleyicisi sunucuyu denetler, tüm bağımlılıkları kurar, sunucu adresini sorar ve her adımı gösterir. Yeni komutlar: dmsctl version ve dmsctl upgrade (en yeni kararlı sürüm, eski sürüme dönüş yok).',
    '- Laravel 12 and updated libraries: no known security advisory left in the server dependencies.' => '- Laravel 12 ve güncellenmiş kitaplıklar: sunucu bağımlılıklarında bilinen hiçbir güvenlik uyarısı kalmadı.',
    '0.9.5: dangerous actions are confirmed with your own password, no second person.' => '0.9.5: tehlikeli işlemler kendi parolanızla onaylanır, ikinci bir kişi gerekmez.',
    '- Protection, commands that run as SYSTEM, privileged policies, application control, local administrator passwords, temporary administrator rights, role rules, patch runs, automation, remote support and helpdesk changes ask for your password and then run at once. Everything is in the audit log.' => '- Koruma, SYSTEM olarak çalışan komutlar, ayrıcalıklı ilkeler, uygulama denetimi, yerel yönetici parolaları, geçici yönetici hakları, rol kuralları, yama çalıştırmaları, otomasyon, uzak destek ve yardım masası değişiklikleri parolanızı ister ve ardından hemen yürütülür. Her şey denetim günlüğündedir.',
    '- Actions proposed by the AI assistant or an automation still wait until an admin confirms them with their password.' => '- Yapay zekâ asistanının veya bir otomasyonun önerdiği işlemler, bir yönetici parolasıyla onaylayana kadar bekler.',
    '- The Start Agent Backend button is gone: the server restarts the agent backend by itself. Uploaded logos now show whatever address the dashboard is opened with.' => '- Ajan Arka Ucunu Başlat düğmesi kaldırıldı: sunucu aracı arka ucunu kendisi yeniden başlatır. Yüklenen logolar artık pano hangi adresle açılırsa açılsın görünür.',
];
