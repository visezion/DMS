<?php

// Agent trust root: Settings > Certificates and trust card and create action, Agent delivery and Enroll Devices warning, Security hardening
// control, setup summary line, the E_SIG_UNKNOWN_KID explanation on job and device pages, page help, Docs page and changelog card.
return [
    // Certificates and trust card
    'Agent trust root' => 'Ajan güven kökü',
    'The key that signs the command keys of this server. Every agent pins its public part when it is installed from an installer of this server, and refuses every command it cannot verify. Without it, no agent can run a job.' => 'Bu sunucunun komut anahtarlarını imzalayan anahtar. Her ajan, bu sunucunun bir yükleyicisinden kurulurken onun genel kısmını sabitler ve doğrulayamadığı her komutu reddeder. Bu anahtar olmadan hiçbir ajan iş çalıştıramaz.',
    'Key id:' => 'Anahtar kimliği:',
    'One-time offer to agents enrolled before:' => 'Daha önce kayıtlı ajanlara tek seferlik teklif:',
    'closed' => 'kapalı',
    'Devices that do not trust the root yet:' => 'Kök anahtara henüz güvenmeyen cihazlar:',
    'Some devices do not trust this root. Their jobs fail with E_SIG_UNKNOWN_KID. Reinstall the agent on them with an installer downloaded from this server (Agent delivery).' => 'Bazı cihazlar bu kök anahtara güvenmiyor. Bu cihazlardaki işler E_SIG_UNKNOWN_KID ile başarısız olur. Ajanı bu cihazlarda, bu sunucudan indirilen bir yükleyiciyle yeniden kurun (Ajan dağıtımı).',
    'Affected:' => 'Etkilenen:',
    'The trust root exists but its private key cannot be read (APP_KEY changed or the key file is missing). The server cannot sign keysets. Restore the key folder and APP_KEY from a backup (dmsctl restore).' => 'Güven kökü var ama özel anahtarı okunamıyor (APP_KEY değişti veya anahtar dosyası eksik). Sunucu anahtar kümelerini imzalayamaz. Anahtar klasörünü ve APP_KEY değerini bir yedekten geri yükleyin (dmsctl restore).',
    'No trust root exists on this server. A newly installed agent refuses the unsigned command keys and every job on it fails with E_SIG_UNKNOWN_KID. Create the trust root, then download a new agent installer. PCs installed before the root existed must be reinstalled with it.' => 'Bu sunucuda güven kökü yok. Yeni kurulan bir ajan imzasız komut anahtarlarını reddeder ve üzerindeki her iş E_SIG_UNKNOWN_KID ile başarısız olur. Güven kökünü oluşturun, ardından yeni bir ajan yükleyicisi indirin. Kök var olmadan önce kurulan PC\'ler bununla yeniden kurulmalıdır.',
    'Let agents that are already enrolled pin this root once (days, 0 = never)' => 'Zaten kayıtlı ajanların bu kökü bir kez sabitlemesine izin ver (gün, 0 = asla)',
    'Use 0 when no PC was installed yet, or when you will reinstall the agents. A number above 0 opens a one-time window in which agents that were enrolled while the server had no root can pin it at their next check-in.' => 'Henüz hiçbir PC kurulmadıysa veya ajanları yeniden kuracaksanız 0 kullanın. 0\'dan büyük bir sayı, sunucuda kök yokken kaydolmuş ajanların bir sonraki bildirimlerinde kökü sabitleyebileceği tek seferlik bir pencere açar.',
    'Create the agent trust root' => 'Ajan güven kökünü oluştur',
    'download the installer from Agent delivery after the agent trust root above exists: it carries the trust root and the root CA (' => 'yukarıdaki ajan güven kökü oluştuktan sonra yükleyiciyi Ajan dağıtımı sayfasından indirin: güven kökünü ve kök CA\'yı taşır (',
    '). Script installs use' => '). Betikle kurulumlar şunu kullanır:',
    '. A PC installed before the trust root existed must be reinstalled with a new installer.' => '. Güven kökü var olmadan önce kurulan bir PC, yeni bir yükleyiciyle yeniden kurulmalıdır.',
    'Agent trust root created. Download a new agent installer from Agent delivery; PCs installed before this need to be reinstalled with it.' => 'Ajan güven kökü oluşturuldu. Ajan dağıtımından yeni bir ajan yükleyicisi indirin; bundan önce kurulan PC\'ler bununla yeniden kurulmalıdır.',
    'A trust root already exists. Use rotate to replace it.' => 'Bir güven kökü zaten var. Değiştirmek için rotate kullanın.',
    'APP_KEY is empty, so the trust root private key cannot be encrypted.' => 'APP_KEY boş olduğundan güven kökünün özel anahtarı şifrelenemiyor.',

    // Agent delivery and Enroll Devices
    'No agent trust root exists on this server.' => 'Bu sunucuda ajan güven kökü yok.',
    'Installers cannot be built now: an agent installed without the trust root refuses every command (E_SIG_UNKNOWN_KID) and can never run a job. Create the trust root first, then build the installer.' => 'Şu anda yükleyici oluşturulamaz: güven kökü olmadan kurulan bir ajan her komutu reddeder (E_SIG_UNKNOWN_KID) ve hiçbir zaman iş çalıştıramaz. Önce güven kökünü oluşturun, sonra yükleyiciyi hazırlayın.',
    'Ask a platform administrator to create it in Settings, Certificates and trust.' => 'Bir platform yöneticisinden bunu Ayarlar, Sertifikalar ve güven bölümünde oluşturmasını isteyin.',
    'No agent trust root exists on this server, so an installer built now would install an agent that can never run a job (E_SIG_UNKNOWN_KID). Create the trust root first (Settings, Certificates and trust, Create the agent trust root; or run php artisan dms:trust-root ensure on the server), then build the installer again.' => 'Bu sunucuda ajan güven kökü yok; şimdi hazırlanan bir yükleyici hiçbir zaman iş çalıştıramayan bir ajan kurardı (E_SIG_UNKNOWN_KID). Önce güven kökünü oluşturun (Ayarlar, Sertifikalar ve güven, Ajan güven kökünü oluştur; veya sunucuda php artisan dms:trust-root ensure çalıştırın), sonra yükleyiciyi yeniden hazırlayın.',

    // Security hardening
    'Fix it' => 'Düzelt',
    'No agent trust root exists: agents cannot verify commands and every job fails with E_SIG_UNKNOWN_KID. Create it.' => 'Ajan güven kökü yok: ajanlar komutları doğrulayamaz ve her iş E_SIG_UNKNOWN_KID ile başarısız olur. Oluşturun.',
    'The agent trust root private key cannot be read (APP_KEY changed or key file missing). Restore it from a backup.' => 'Ajan güven kökünün özel anahtarı okunamıyor (APP_KEY değişti veya anahtar dosyası eksik). Bir yedekten geri yükleyin.',
    'Some devices do not trust the agent trust root (their jobs fail with E_SIG_UNKNOWN_KID). Reinstall their agent with a new installer.' => 'Bazı cihazlar ajan güven kökine güvenmiyor (işleri E_SIG_UNKNOWN_KID ile başarısız olur). Ajanlarını yeni bir yükleyiciyle yeniden kurun.',
    'The agent trust root exists and all reporting devices trust it.' => 'Ajan güven kökü var ve bildirim yapan tüm cihazlar ona güveniyor.',
    'Open Certificates' => 'Sertifikaları Aç',

    // Job and device pages
    'This PC does not trust this server\'s command keys. Reinstall the agent with an installer downloaded from this server after the trust root exists.' => 'Bu PC, bu sunucunun komut anahtarlarına güvenmiyor. Güven kökü oluştuktan sonra bu sunucudan indirilen bir yükleyiciyle ajanı yeniden kurun.',
    'Check the trust root of this server' => 'Bu sunucunun güven kökünü kontrol edin',
    'Run script' => 'Betik çalıştır',
    'Re-run this failed run for this device?' => 'Bu cihazdaki başarısız çalıştırma yeniden çalıştırılsın mı?',

    // Setup summary
    'Agent trust root:' => 'Ajan güven kökü:',
    'will be created when you finish' => 'bitirdiğinizde oluşturulacak',
    '. Without it no agent can run a job.' => '. Bu olmadan hiçbir ajan iş çalıştıramaz.',
    'exists' => 'var',
    '. Agent installers carry it, so agents can verify commands.' => '. Ajan yükleyicileri onu taşır; böylece ajanlar komutları doğrulayabilir.',
    'its private key cannot be read' => 'özel anahtarı okunamıyor',
    '. Restore the key folder and APP_KEY from a backup.' => '. Anahtar klasörünü ve APP_KEY değerini bir yedekten geri yükleyin.',

    // Page help
    'Create the agent trust root: shown only while none exists. Needs your password and is audited.' => 'Ajan güven kökünü oluştur: yalnızca hiç yokken görünür. Parolanızı ister ve denetim kaydına yazılır.',
    'Agent trust root card: key id, fingerprint, the one-time offer window and how many devices do not trust the root yet.' => 'Ajan güven kökü kartı: anahtar kimliği, parmak izi, tek seferlik teklif penceresi ve kaç cihazın köke henüz güvenmediği.',
    'The agent trust root must exist before you build an installer: without it no agent can run a job (E_SIG_UNKNOWN_KID). The install creates it. PCs installed before it existed must be reinstalled with a new installer.' => 'Yükleyici hazırlamadan önce ajan güven kökü var olmalıdır: bu olmadan hiçbir ajan iş çalıştıramaz (E_SIG_UNKNOWN_KID). Kurulum onu oluşturur. O var olmadan önce kurulan PC\'ler yeni bir yükleyiciyle yeniden kurulmalıdır.',
    'Browsers on PCs without the root certificate show a certificate warning. That is expected.' => 'Kök sertifikası olmayan PC\'lerdeki tarayıcılar sertifika uyarısı gösterir. Bu beklenen bir durumdur.',
    'An installer cannot be built while the server has no agent trust root: a red warning explains it and links to Settings, Certificates and trust, where a platform administrator creates the root.' => 'Sunucuda ajan güven kökü yokken yükleyici hazırlanamaz: kırmızı bir uyarı bunu açıklar ve bir platform yöneticisinin kökü oluşturduğu Ayarlar, Sertifikalar ve güven bölümüne bağlanır.',

    // Docs page (Getting started, Settings) and changelog card
    'Check the agent trust root.' => 'Ajan güven kökünü kontrol edin.',
    'It is the key every PC pins to verify the commands of this server, and it is created for you by the install and the setup wizard. Open' => 'Bu, her PC\'nin bu sunucunun komutlarını doğrulamak için sabitlediği anahtardır ve kurulum ile kurulum sihirbazı tarafından sizin için oluşturulur. Şunu açın:',
    ': the card' => ': kart',
    'must show a key id (on the server:' => 'bir anahtar kimliği göstermelidir (sunucuda:',
    'prints it). If it says that none exists, create it there. Without it every job on a new PC fails with' => 'bunu yazdırır). Hiç olmadığını söylüyorsa orada oluşturun. Bu olmadan yeni bir PC\'deki her iş şu hatayla başarısız olur:',
    'and Agent delivery refuses to build an installer. A PC installed before the root existed must be reinstalled with an installer built afterwards.' => 've Ajan dağıtımı yükleyici hazırlamayı reddeder. Kök var olmadan önce kurulan bir PC, sonradan hazırlanan bir yükleyiciyle yeniden kurulmalıdır.',
    'manages the internal certificate authority, the agent trust root (the key agents pin to verify commands; a platform administrator can create it there if it is missing) and the optional mutual TLS switch.' => 'iç sertifika yetkilisini, ajan güven kökünü (ajanların komutları doğrulamak için sabitlediği anahtar; eksikse bir platform yöneticisi orada oluşturabilir) ve isteğe bağlı karşılıklı TLS anahtarını yönetir.',
    '- Fixed: on a new server every job on the first PC failed with E_SIG_UNKNOWN_KID, because nothing ever created the agent trust root. The install, upgrade and restore commands, the Windows installer and the setup wizard now create it when none exists and no PC is enrolled yet (it is never replaced or rotated). A server that already has PCs and no root is only warned about.' => '- Düzeltildi: yeni bir sunucuda ilk PC\'deki her iş E_SIG_UNKNOWN_KID ile başarısız oluyordu, çünkü ajan güven kökünü hiçbir şey oluşturmuyordu. Kurulum, yükseltme ve geri yükleme komutları, Windows yükleyicisi ve kurulum sihirbazı artık hiç yoksa ve henüz kayıtlı PC yoksa onu oluşturuyor (asla değiştirilmez veya döndürülmez). Zaten PC\'si olan ve kökü olmayan bir sunucu için yalnızca uyarı verilir.',
    '- Settings, Certificates and trust has an Agent trust root card, and a platform administrator can create the root there (password confirmed, audited). Agent delivery and Enroll Devices warn in red and refuse to build an installer while there is no root. Security hardening has an Agent trust root check and the setup summary shows it.' => '- Ayarlar, Sertifikalar ve güven sayfasında bir Ajan güven kökü kartı var ve bir platform yöneticisi kökü orada oluşturabilir (parola onaylı, denetim kaydıyla). Ajan dağıtımı ve Cihaz Kaydı kırmızı uyarı verir ve kök yokken yükleyici hazırlamayı reddeder. Güvenlik sıkılaştırmada bir Ajan güven kökü denetimi vardır ve kurulum özeti onu gösterir.',
    '- Job details and the device page now explain E_SIG_UNKNOWN_KID and a not_provisioned or rejected keyset status: reinstall the agent with an installer downloaded from this server after the trust root exists.' => '- İş ayrıntıları ve cihaz sayfası artık E_SIG_UNKNOWN_KID hatasını ve not_provisioned veya rejected anahtar kümesi durumunu açıklıyor: güven kökü oluştuktan sonra bu sunucudan indirilen bir yükleyiciyle ajanı yeniden kurun.',
    '- Fixed: the device page failed with an error on PostgreSQL for a PC that is in no group (a printing query compared a uuid column with a text placeholder), and a package version in a job that is not a valid id no longer breaks it.' => '- Düzeltildi: hiçbir grupta olmayan bir PC için cihaz sayfası PostgreSQL\'de hata veriyordu (bir yazdırma sorgusu uuid sütununu metin yer tutucuyla karşılaştırıyordu) ve bir işteki geçerli olmayan paket sürümü kimliği artık sayfayı bozmuyor.',
];
