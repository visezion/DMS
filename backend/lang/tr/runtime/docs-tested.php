<?php

// Documentation page: what has been tested on real systems, the load test, Policies guide additions, user Group Policy timing.
return [
    // Policies guide
    'when two policies on one PC set the same value differently, the higher priority wins (0 to 1000, default 50). Equal priorities are reported as a conflict.' => 'bir bilgisayardaki iki ilke aynı değeri farklı ayarladığında yüksek öncelikli olan kazanır (0 ile 1000 arası, varsayılan 50). Eşit öncelikler çakışma olarak raporlanır.',
    'Drift checks:' => 'Sapma denetimleri:',
    'agent 1.9.0 checks the applied policies every 30 minutes and sets back a value someone changed, also a change made by a GPO or by hand.' => 'aracı 1.9.0 uygulanan ilkeleri 30 dakikada bir denetler ve birinin değiştirdiği bir değeri geri ayarlar; bir GPO ile ya da elle yapılan değişiklikleri de.',
    'Assign to an OU:' => 'Bir OU\'ya atama:',
    'the policy reaches every PC whose computer account is in that OU or below it. DMS needs the computer accounts for this: when people come from OpenLDAP, add a second directory source for the Samba AD domain that reads only computers (a people filter that matches nothing, groups off).' => 'ilke, bilgisayar hesabı o OU\'da veya altında olan her bilgisayara ulaşır. Bunun için DMS\'nin bilgisayar hesaplarını bilmesi gerekir: kişiler OpenLDAP\'tan geliyorsa, Samba AD etki alanı için yalnızca bilgisayarları okuyan ikinci bir dizin kaynağı ekleyin (hiçbir şeyle eşleşmeyen bir kişi filtresi, gruplar kapalı).',
    'Assign to people:' => 'Kişilere atama:',
    'a version with only per-user registry settings (HKCU) can follow the people of a directory group, or one person, to every managed PC they sign in to with their domain account.' => 'yalnızca kullanıcı başına kayıt defteri ayarları (HKCU) içeren bir sürüm, bir dizin grubunun kişilerini veya tek bir kişiyi, etki alanı hesaplarıyla oturum açtıkları her yönetilen bilgisayara kadar izleyebilir.',

    // Group Policy timing
    'The refresh applies computer settings at once. User settings reach a person at the next sign-in or at Windows\' own background refresh, about every 90 minutes, so a new user GPO can be missing from the report until then.' => 'Yenileme bilgisayar ayarlarını hemen uygular. Kullanıcı ayarları kişiye bir sonraki oturum açışta veya Windows\'un kendi arka plan yenilemesinde (yaklaşık 90 dakikada bir) ulaşır; bu yüzden yeni bir kullanıcı GPO\'su o zamana kadar raporda görünmeyebilir.',

    // Tested so far
    'Tested so far' => 'Şimdiye kadar test edilenler',
    'What ran against real systems (a Samba AD domain controller, an OpenLDAP server, a virtual PC and a physical PC) on 2026-12-06. Everything else has automated tests only. Treat the first deployment as a pilot on a few PCs.' => '2026-12-06 tarihinde gerçek sistemlerde (bir Samba AD etki alanı denetleyicisi, bir OpenLDAP sunucusu, bir sanal ve bir fiziksel bilgisayar) çalıştırılanlar. Geri kalan her şeyin yalnızca otomatik testleri var. İlk dağıtımı birkaç bilgisayarda pilot olarak yapın.',
    'Policies: priority, drift repair after a change made outside DMS, per-person policies, OU targeting with real computer accounts.' => 'İlkeler: öncelik, DMS dışında yapılan bir değişiklikten sonra sapma onarımı, kişi başına ilkeler, gerçek bilgisayar hesaplarıyla OU hedefleme.',
    'Group Policy: security filtering and WMI filters applied and refused by Windows, export and import, Administrative Templates.' => 'Grup İlkesi: Windows tarafından uygulanan ve reddedilen güvenlik filtreleme ve WMI filtreleri, dışa ve içe aktarma, Yönetim Şablonları.',
    'Windows sign-in: the sign-in tile on a physical PC, account creation at the first sign-in with the restricted rights, sealed delivery of the directory passwords.' => 'Windows oturum açma: fiziksel bir bilgisayarda oturum açma kutucuğu, kısıtlı haklarla ilk oturum açışta hesap oluşturma, dizin parolalarının mühürlü teslimi.',
    'People who leave: an administrator lock in OpenLDAP disabled the domain account, moved it to quarantine and signed the person out of a PC; Kerberos and file shares refused it; unlocking reversed everything.' => 'Ayrılan kişiler: OpenLDAP\'taki bir yönetici kilidi etki alanı hesabını devre dışı bıraktı, karantinaya taşıdı ve kişinin bir bilgisayardaki oturumunu kapattı; Kerberos ve dosya paylaşımları hesabı reddetti; kilidin kaldırılması her şeyi geri aldı.',
    'Agent updates through DMS on a virtual and a physical PC.' => 'Bir sanal ve bir fiziksel bilgisayarda DMS üzerinden aracı güncellemeleri.',
    'Not tested yet on real systems: offline grace, several domain controllers, command-job approval by two people, Native Protection and re-imaging on physical PCs, and the load of a large site on the Linux server stack.' => 'Henüz gerçek sistemlerde test edilmeyenler: çevrimdışı ek süre, birden fazla etki alanı denetleyicisi, iki kişinin komut işi onayı, fiziksel bilgisayarlarda Yerel Koruma ve yeniden görüntüleme, Linux sunucu yığınında büyük bir sitenin yükü.',

    // Load test
    'Load test' => 'Yük testi',
    'Before a large roll-out, run the load test against a staging copy, never against production. It acts like many enrolled agents and signs every request the way the agent does. The steps are in the Operations Runbook below and in tools/loadtest/README.md.' => 'Büyük bir dağıtımdan önce yük testini üretim ortamında değil, bir hazırlık (staging) kopyasında çalıştırın. Test, kayıtlı birçok aracı gibi davranır ve her isteği aracının yaptığı gibi imzalar. Adımlar aşağıdaki İşletim Çalışma Kitabı\'nda ve tools/loadtest/README.md dosyasındadır.',
    'The agent checks in about once a minute: 2,000 PCs mean about 100 requests per second at peak.' => 'Aracı yaklaşık dakikada bir bağlanır: 2.000 bilgisayar en yoğun anda saniyede yaklaşık 100 istek demektir.',
    'Measured on a Windows desktop with PostgreSQL: about 40 requests per second with no errors. A Linux server with php-fpm should do better; measure it on staging.' => 'PostgreSQL ile bir Windows masaüstü bilgisayarda ölçülen: hatasız olarak saniyede yaklaşık 40 istek. php-fpm kullanan bir Linux sunucunun daha iyi olması beklenir; bunu hazırlık ortamında ölçün.',
    'Use PostgreSQL and cache the configuration. SQLite and the built-in PHP server cannot carry the load.' => 'PostgreSQL kullanın ve yapılandırmayı önbelleğe alın. SQLite ve yerleşik PHP sunucusu bu yükü kaldıramaz.',

    // Troubleshooting
    'If a new user GPO is missing from a PC\'s report after Refresh Group Policy now, the person has not signed in again yet. User settings arrive at the next sign-in or at Windows\' own refresh, about every 90 minutes.' => 'Grup İlkesini şimdi yenile\'den sonra yeni bir kullanıcı GPO\'su bir bilgisayarın raporunda yoksa, kişi henüz yeniden oturum açmamıştır. Kullanıcı ayarları bir sonraki oturum açışta veya Windows\'un kendi yenilemesinde (yaklaşık 90 dakikada bir) gelir.',
    'If an OU group stays empty, DMS does not know the computer accounts. Add a directory source for the Samba AD domain that syncs computers (see Policies).' => 'Bir OU grubu boş kalıyorsa DMS bilgisayar hesaplarını bilmiyordur. Samba AD etki alanı için bilgisayarları eşitleyen bir dizin kaynağı ekleyin (bkz. İlkeler).',

    // Changelog
    'Documentation: what has been tested on real systems, load test, user Group Policy timing.' => 'Belgeler: gerçek sistemlerde test edilenler, yük testi, kullanıcı Grup İlkesi zamanlaması.',
    '- New parts in Security and operations: Tested so far (what ran against a real domain controller, OpenLDAP server and PCs) and Load test (how to measure a site\'s load before a roll-out, with the first figures).' => '- Güvenlik ve işletim bölümünde yeni kısımlar: Şimdiye kadar test edilenler (gerçek bir etki alanı denetleyicisi, OpenLDAP sunucusu ve bilgisayarlarda çalıştırılanlar) ve Yük testi (bir dağıtımdan önce sitenin yükünün nasıl ölçüleceği, ilk rakamlarla).',
    '- Policies guide: priority, drift checks, assigning to an OU (needs a directory source that syncs computer accounts) and to people.' => '- İlkeler kılavuzu: öncelik, sapma denetimleri, bir OU\'ya (bilgisayar hesaplarını eşitleyen bir dizin kaynağı gerekir) ve kişilere atama.',
    '- Group Policy: Refresh Group Policy now applies computer settings at once; user settings arrive at the next sign-in or Windows\' own refresh. Two new troubleshooting entries.' => '- Grup İlkesi: Grup İlkesini şimdi yenile bilgisayar ayarlarını hemen uygular; kullanıcı ayarları bir sonraki oturum açışta veya Windows\'un kendi yenilemesinde gelir. İki yeni sorun giderme maddesi.',
    '- The load-test tool now shows the server\'s reason for each refused request.' => '- Yük testi aracı artık reddedilen her istek için sunucunun gerekçesini gösteriyor.',
];
