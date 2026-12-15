<?php

// Settings area redesign: All settings, Organization, Branding, General settings, Certificates, Integrations, Backups,
// Endpoint file backup, Configuration history, Audit logs, Admin notes, Documentation, error pages and the setup wizard.
return [
    // All settings, Organization
    'Settings pages you can open' => 'Açabileceğiniz ayar sayfaları',
    'No setting matches that filter' => 'Bu süzgece uyan ayar yok',
    'Try a shorter word, or clear the filter.' => 'Daha kısa bir sözcük deneyin veya süzgeci temizleyin.',
    'Your organization' => 'Kuruluşunuz',
    'Organization name not set' => 'Kuruluş adı ayarlanmadı',
    'Time zone: server default' => 'Saat dilimi: sunucu varsayılanı',
    'No support contact yet' => 'Henüz destek iletişimi yok',
    'Identity and language' => 'Kimlik ve dil',
    'Who you are, and how times and text appear.' => 'Kim olduğunuz ve saatlerin ve metinlerin nasıl görüneceği.',

    // Audit logs, Admin notes
    'Events matching the filter' => 'Süzgece uyan olaylar',
    'Recorded events' => 'Kaydedilen olaylar',
    'Append-only: entries cannot be edited or removed.' => 'Yalnızca eklenir: kayıtlar düzenlenemez veya silinemez.',
    'Filter is on.' => 'Süzgeç açık.',
    'Newest first.' => 'En yeni önce.',
    'Search notes' => 'Notlarda ara',

    // Branding
    'Current identity' => 'Geçerli kimlik',
    'Colors and shape' => 'Renkler ve biçim',
    'The name and logo people see everywhere.' => 'İnsanların her yerde gördüğü ad ve logo.',
    'Text and buttons always get a readable variant of the primary color.' => 'Metin ve düğmeler her zaman ana rengin okunaklı bir tonunu alır.',

    // General settings
    'Security posture' => 'Güvenlik durumu',
    'Command dispatch is halted' => 'Komut gönderimi durduruldu',
    'Some settings need attention' => 'Bazı ayarlar dikkat istiyor',
    'Production-safe settings are on' => 'Üretime uygun güvenli ayarlar açık',

    // Certificates and trust
    'Ready' => 'Hazır',
    'Cannot be read' => 'Okunamıyor',
    'Some devices do not trust it' => 'Bazı cihazlar buna güvenmiyor',
    'Soonest expiry' => 'En yakın bitiş',
    'days left' => 'gün kaldı',
    'Trust for agents' => 'Ajanlar için güven',
    'What the agents on your PCs check before they run anything.' => 'Bilgisayarlarınızdaki ajanların herhangi bir şey çalıştırmadan önce denetlediği şeyler.',
    'Server certificates' => 'Sunucu sertifikaları',
    'The certificate chain that browsers and devices see.' => 'Tarayıcıların ve cihazların gördüğü sertifika zinciri.',
    'Renew certificates and control device certificates.' => 'Sertifikaları yenileyin ve cihaz sertifikalarını denetleyin.',
    'Install it on every device and browser that should trust this server.' => 'Bu sunucuya güvenmesi gereken her cihaza ve tarayıcıya yükleyin.',
    'Names' => 'Adlar',
    'Mutual TLS' => 'Karşılıklı TLS',

    // Integrations
    'Partly working, or deliveries that gave up.' => 'Kısmen çalışıyor veya vazgeçilen teslimatlar.',
    'Every integration is optional; DMS keeps working without them.' => 'Her entegrasyon isteğe bağlıdır; DMS onlar olmadan da çalışmaya devam eder.',
    'Messages sent to your integrations will be listed here.' => 'Entegrasyonlarınıza gönderilen iletiler burada listelenir.',
    'Add integration' => 'Entegrasyon ekle',
    'The DMS agent only trusts the root below (it is pinned at install time through the installer trust bundle). Browsers on PCs where this root is not installed will show a certificate warning; that is expected, not a fault.' => 'DMS ajanı yalnızca aşağıdaki köke güvenir (kurulum sırasında yükleyici güven paketiyle sabitlenir). Bu kökün yüklü olmadığı bilgisayarlardaki tarayıcılar sertifika uyarısı gösterir; bu beklenen bir durumdur, arıza değildir.',
    'Connection details' => 'Bağlantı ayrıntıları',
    'Fields marked with a star are required.' => 'Yıldızla işaretli alanlar zorunludur.',
    'Saving does not switch the integration on; test it first.' => 'Kaydetmek entegrasyonu açmaz; önce sınayın.',

    // Backups and recovery
    'Server backup status' => 'Sunucu yedekleme durumu',
    'Backups are not set up yet' => 'Yedekleme henüz kurulmadı',
    'The last backup check failed' => 'Son yedek denetimi başarısız oldu',
    'No backup has run yet' => 'Henüz hiç yedek alınmadı',
    'The last backup is out of date' => 'Son yedek güncel değil',
    'Backups are working' => 'Yedekleme çalışıyor',
    'Scheduled backups' => 'Zamanlanmış yedekler',
    'Copies off this server' => 'Bu sunucu dışındaki kopyalar',
    'Set up backups' => 'Yedeklemeyi kurun',
    'Three short steps. Each one is on this page, below the backup list.' => 'Üç kısa adım. Her biri bu sayfada, yedek listesinin altında.',
    'Set an encryption key' => 'Bir şifreleme anahtarı belirleyin',
    'Backups are never written unencrypted. Use the Encryption key card.' => 'Yedekler asla şifresiz yazılmaz. Şifreleme anahtarı kartını kullanın.',
    'Turn on scheduled backups' => 'Zamanlanmış yedekleri açın',
    'Pick how often and how long to keep them in the Schedule card.' => 'Ne sıklıkla alınacağını ve ne kadar saklanacağını Zamanlama kartında seçin.',
    'Copy backups off this server' => 'Yedekleri bu sunucunun dışına kopyalayın',
    'Optional but wise: a folder, share, SFTP or S3-compatible target.' => 'İsteğe bağlı ama akıllıca: bir klasör, paylaşım, SFTP veya S3 uyumlu hedef.',
    'Set an encryption key, then back up now or turn on the schedule.' => 'Bir şifreleme anahtarı belirleyin, sonra şimdi yedekleyin veya zamanlamayı açın.',

    // Endpoint file backup
    'Failed recently' => 'Son zamanlarda başarısız',
    'Create the first policy below: choose who, which folders, and where the copies go.' => 'Aşağıda ilk ilkeyi oluşturun: kimin, hangi klasörlerin ve kopyaların nereye gideceğini seçin.',
    'Four short steps: who, what, where, and how often.' => 'Dört kısa adım: kim, ne, nereye ve ne sıklıkla.',
    'Who is backed up' => 'Kimin yedeği alınır',
    'What is backed up' => 'Neyin yedeği alınır',
    'Where the copies go' => 'Kopyalar nereye gider',
    'How often, and how to restore' => 'Ne sıklıkla ve nasıl geri yüklenir',
    'Queued backups and restores will be listed here.' => 'Sıraya alınan yedekler ve geri yüklemeler burada listelenir.',

    // Configuration history
    'Items with history' => 'Geçmişi olan öğeler',
    'Newest changes first.' => 'En yeni değişiklikler önce.',
    'Versions of the selected item' => 'Seçili öğenin sürümleri',
    'Pick an item on the left.' => 'Soldan bir öğe seçin.',
    'Current' => 'Geçerli',
    'No versions recorded yet.' => 'Henüz kayıtlı sürüm yok.',
    'They appear the next time a policy, agent policy or integration changes.' => 'Bir ilke, ajan ilkesi veya entegrasyon bir sonraki değiştiğinde burada görünürler.',

    // Documentation
    'Find a topic with the search box, or jump straight to one of these.' => 'Arama kutusuyla bir konu bulun veya doğrudan bunlardan birine gidin.',

    // Error pages and the setup wizard
    'Go back' => 'Geri dön',
    'Setup progress' => 'Kurulum ilerlemesi',
];
