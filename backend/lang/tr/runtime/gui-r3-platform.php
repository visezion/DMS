<?php

// Third GUI test round: platform pages (helpdesk, intelligence, automation, settings, integrations, docs, profile MFA).
// Format: 'English phrase as rendered (numbers as #)' => 'Türkçe'.
return [
    // Ticket page
    'Move to New' => 'Yeni durumuna taşı',
    'Move to Closed' => 'Kapatıldı durumuna taşı',
    'Write a comment' => 'Bir yorum yazın',
    'Go to' => 'Şuraya git',
    'Health detail' => 'Sağlık ayrıntısı',
    'Health score' => 'Sağlık puanı',
    'not installed' => 'kurulu değil',
    'no score yet' => 'henüz puan yok',
    'A change ticket also opens an approval request. Work on it can start only after a person who manages the helpdesk approves it by confirming with their password.' => 'Değişiklik kaydı ayrıca bir onay isteği açar. Üzerinde çalışma, yardım masasını yöneten bir kişi parolasını girerek onayladıktan sonra başlayabilir.',
    'Waiting for a person who manages the helpdesk, who confirms with their password.' => 'Yardım masasını yöneten ve parolasıyla onaylayacak bir kişi bekleniyor.',

    // Helpdesk settings and public request form
    'Copy this link now. It is shown only once.' => 'Bu bağlantıyı şimdi kopyalayın. Yalnızca bir kez gösterilir.',
    'Request help' => 'Yardım isteyin',
    'Describe the problem or what you need. Do not include passwords.' => 'Sorunu veya ihtiyacınız olanı anlatın. Parola yazmayın.',
    'Thank you. Your request was received and the help desk will contact you at the e-mail address you gave.' => 'Teşekkürler. İsteğiniz alındı; yardım masası verdiğiniz e-posta adresinden sizinle iletişime geçecek.',
    'Your name' => 'Adınız',
    'Your e-mail address' => 'E-posta adresiniz',
    'What is the problem?' => 'Sorun nedir?',
    'Leave this empty' => 'Burayı boş bırakın',
    'Send request' => 'İsteği gönder',

    // Settings, environment
    'Production' => 'Üretim',
    'Staging' => 'Hazırlık',
    'Local' => 'Yerel',
    'Testing' => 'Test',

    // Assistant sources
    'Riskiest devices' => 'En riskli cihazlar',
    'Devices matching the question' => 'Soruyla eşleşen cihazlar',
    'Latest risk scores' => 'Son risk puanları',
    'Latest health scores' => 'Son sağlık puanları',
    'Protection of all devices' => 'Tüm cihazların koruması',
    'This device' => 'Bu cihaz',
    'This group' => 'Bu grup',
    'This package' => 'Bu paket',
    'This finding' => 'Bu bulgu',
    'Protection of this device' => 'Bu cihazın koruması',

    // Docs runbooks
    'English only' => 'Yalnızca İngilizce',
    'The runbooks below are written in English and are not translated.' => 'Aşağıdaki çalıştırma kılavuzları İngilizce yazılmıştır ve çevrilmemiştir.',
    'Functions Guide' => 'İşlev Rehberi',

    // AI helpers
    'No patch runs yet. Start one under Updates, then come back here.' => 'Henüz yama çalıştırması yok. Güncellemeler bölümünden bir tane başlatın, sonra buraya dönün.',
    'No devices yet. Enrol a PC first.' => 'Henüz cihaz yok. Önce bir PC kaydedin.',
    'No workflow runs yet.' => 'Henüz iş akışı çalıştırması yok.',
    'For example: tell me when a PC has been offline for more than 3 days' => 'Örneğin: bir PC 3 günden uzun süre çevrimdışı kaldığında bana haber ver',

    // Autonomous response: statuses, simulation, rationale
    'Generated' => 'Oluşturuldu',
    'Executed' => 'Çalıştırıldı',
    'Blocked' => 'Engellendi',
    'Recommended Action' => 'Önerilen İşlem',
    'Mode / Status' => 'Mod / Durum',
    'Technical data (JSON)' => 'Teknik veri (JSON)',
    'Nothing is run and nothing is saved: the preview on the right shows what DMS would recommend.' => 'Hiçbir şey çalıştırılmaz ve hiçbir şey kaydedilmez: sağdaki önizleme DMS\'nin neyi önereceğini gösterir.',
    'Creates a real decision that appears on the Decisions page. Pick a device, or leave it empty for a decision about the whole fleet.' => 'Kararlar sayfasında görünen gerçek bir karar oluşturur. Bir cihaz seçin veya tüm filo hakkında bir karar için boş bırakın.',
    'Risk score (0 to 100)' => 'Risk puanı (0 ile 100 arası)',
    'Decided by the autonomy policy' => 'Otonomi ilkesi belirler',
    'Telemetry corroboration' => 'Telemetri doğrulaması',
    'Safety class' => 'Güvenlik sınıfı',
    'Policy alignment' => 'İlke uyumu',
    'Malware Detected' => 'Kötü Amaçlı Yazılım Algılandı',
    'Suspicious Login' => 'Şüpheli Oturum Açma',
    'Cpu Anomaly High' => 'Yüksek CPU Anomalisi',
    'Repeated Non Compliance' => 'Tekrarlanan Uyumsuzluk',
    'Suspicious Network Burst' => 'Şüpheli Ağ Yoğunluğu',
    'Repeated Agent Failure' => 'Tekrarlanan Ajan Hatası',
    'Policy Drift Detected' => 'İlke Sapması Algılandı',
    'Agent Health Degradation' => 'Ajan Sağlığında Bozulma',
    'Sharply Elevated Device Risk' => 'Cihaz Riskinde Keskin Artış',
    'Protection Not Enforced' => 'Koruma Uygulanmıyor',
    'Protection Overlay Critical' => 'Koruma Katmanı Kritik',
    'Protection Overlay Exhausted' => 'Koruma Katmanı Doldu',
    'Protection Volume Failed' => 'Koruma Birimi Başarısız',
    'Protection State Not Durable' => 'Koruma Durumu Kalıcı Değil',
    'Protection Engine Unreachable' => 'Koruma Motoruna Ulaşılamıyor',
    'Protection Maintenance Failures' => 'Koruma Bakımı Hataları',

    // Profile, multi-factor sign-in
    'Policy:' => 'İlke:',
    'MFA is required by admin auth policy. Disable and rotate actions are restricted to prevent lockout.' => 'Yönetici kimlik doğrulama ilkesi MFA\'yı zorunlu kılar. Kilitlenmeyi önlemek için kapatma ve yenileme işlemleri kısıtlanmıştır.',
    'MFA is optional for this account.' => 'Bu hesap için MFA isteğe bağlıdır.',
    'Disable policy requirement first before rotating a currently enabled MFA secret.' => 'Şu anda etkin olan bir MFA sırrını yenilemeden önce ilke zorunluluğunu kapatın.',
    'otpauth URI' => 'otpauth adresi',
    'Recovery codes (shown once). Each works one time if you lose your authenticator.' => 'Kurtarma kodları (bir kez gösterilir). Doğrulayıcınızı kaybederseniz her biri yalnızca bir kez işe yarar.',
    'Disable is blocked while global "Require MFA" policy is enabled.' => 'Genel "MFA zorunlu" ilkesi açıkken kapatma engellenir.',
    'Scan MFA QR Code' => 'MFA QR Kodunu Tarayın',
    'Scan with Microsoft Authenticator, Google Authenticator, or similar app.' => 'Microsoft Authenticator, Google Authenticator veya benzeri bir uygulamayla tarayın.',
    'The form labels and preview headings are written out in plain words (for example Trigger source, Risk score); the rationale lists the matched signals and the recommended action in your language.' => 'Form etiketleri ve önizleme başlıkları sade sözcüklerle yazılır (örneğin Tetikleyici kaynağı, Risk puanı); gerekçe eşleşen sinyalleri ve önerilen eylemi sizin dilinizde listeler.',
];
