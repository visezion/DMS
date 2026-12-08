<?php

// Texts added by the fixes of the GUI test (2026-12-08): pages, messages after an action, confirmations.
return [
    // Approvals
    'Approval requests' => 'Onay istekleri',
    'The latest # requests, waiting ones first' => 'Son # istek, bekleyenler önce',
    'Waiting over # min' => '# dakikadan uzun bekleyen',
    'Decide on the change ticket' => 'Değişiklik kaydında karar verin',
    'Decided in:' => 'Karar yeri:',
    'the Directory pages' => 'Dizin sayfaları',
    'the Automation pages' => 'Otomasyon sayfaları',
    'the policy page (permission policies.privileged_execute, confirmed with your password)' => 'ilke sayfası (policies.privileged_execute izni, parolanızla onaylanır)',
    'the job page (permission policies.privileged_execute, confirmed with your password)' => 'iş sayfası (policies.privileged_execute izni, parolanızla onaylanır)',
    'the Windows sign-in roles page (confirmed with your password)' => 'Windows oturum açma rolleri sayfası (parolanızla onaylanır)',
    'the change ticket in the Helpdesk' => 'Yardım masasındaki değişiklik kaydı',
    'the remediation plan (POST /api/v1/admin/remediation/plans/{id}/approve)' => 'iyileştirme planı (POST /api/v1/admin/remediation/plans/{id}/approve)',
    'the autonomous response decision (its own approve endpoint)' => 'otonom yanıt kararı (kendi onay uç noktası)',
    'Saving the decision...' => 'Karar kaydediliyor...',
    'Approved.' => 'Onaylandı.',
    'Rejected.' => 'Reddedildi.',
    'The decision could not be saved.' => 'Karar kaydedilemedi.',
    'The decision could not be saved: the server did not answer.' => 'Karar kaydedilemedi: sunucu yanıt vermedi.',
    'Approve (on a pending row): approves the request; a short message confirms it and the list reloads.' => 'Onayla (bekleyen satırda): isteği onaylar; kısa bir mesaj bunu doğrular ve liste yenilenir.',
    'Decide on the change ticket / Decided in: requests with their own decision flow (Helpdesk changes, protection, privileged policies and jobs, Directory and Automation requests) are decided on their own page, which the row names or links to.' => 'Değişiklik kaydında karar verin / Karar yeri: kendi karar akışı olan istekler (Yardım masası değişiklikleri, koruma, ayrıcalıklı ilkeler ve işler, Dizin ve Otomasyon istekleri) kendi sayfalarında karara bağlanır; satır bu sayfanın adını verir veya bağlantısını gösterir.',
    'Table columns: Request (type and reason), Risk level, Status, Expires (time left or none) and Action.' => 'Tablo sütunları: İstek (tür ve gerekçe), Risk düzeyi, Durum, Bitiş (kalan süre veya yok) ve İşlem.',
    'The latest 40 requests, waiting ones first. Only pending rows that can be decided here show buttons; other rows are history.' => 'Son 40 istek, bekleyenler önce. Yalnızca burada karara bağlanabilen bekleyen satırlarda düğme vardır; diğer satırlar geçmiştir.',
    'A message under the table after each click (or the reason it was refused).' => 'Her tıklamadan sonra tablonun altında bir mesaj (veya reddedilme nedeni).',
    'Action history shows what the response actions did: which ran, which failed and which were rolled back.' => 'Eylem geçmişi, yanıt eylemlerinin ne yaptığını gösterir: hangileri çalıştı, hangileri başarısız oldu ve hangileri geri alındı.',
    'Current stage: Review' => 'Geçerli aşama: İnceleme',

    // Packages, policies (slug), jobs
    'The slug may only contain lower-case letters, digits and - _ . between them, for example lab-browser-2.' => 'Kısa ad yalnızca küçük harf, rakam ve aralarında - _ . içerebilir, örneğin lab-browser-2.',
    'Removing or replacing the agent needs your password, as on the device page.' => 'Ajanı kaldırmak veya değiştirmek, cihaz sayfasında olduğu gibi parolanızı gerektirir.',
    'Your password is not correct. Nothing was queued.' => 'Parolanız doğru değil. Hiçbir şey kuyruğa alınmadı.',
    'Job queued. The kill switch is on: nothing is sent to devices until dispatch is restored.' => 'İş kuyruğa alındı. Acil durdurma açık: gönderim yeniden başlatılana kadar cihazlara hiçbir şey gönderilmez.',
    'awaiting_approval' => 'onay bekliyor',

    // Settings, protection, network, group policy
    'Client PCs cannot reach localhost. Use this server\'s LAN address or DNS name.' => 'İstemci PC\'ler localhost adresine ulaşamaz. Bu sunucunun yerel ağ adresini veya DNS adını kullanın.',
    'timezone must be a valid IANA time zone such as Europe/Nicosia.' => 'Saat dilimi, Europe/Istanbul gibi geçerli bir IANA saat dilimi olmalıdır.',
    'Group Policy appears once DMS is connected to your Samba AD domain: add and enable a "Samba AD (Windows sign-in)" connection in Settings > Integrations.' => 'Grup İlkesi, DMS Samba AD etki alanınıza bağlandığında görünür: Ayarlar > Entegrasyonlar bölümünde bir "Samba AD (Windows sign-in)" bağlantısı ekleyip etkinleştirin.',
    'Remove this SNMP credential?' => 'Bu SNMP kimlik bilgisi kaldırılsın mı?',
    'How to change it' => 'Nasıl değiştirilir',
    'Server settings (.env)' => 'Sunucu ayarları (.env)',
    'Some settings belong to the server, not the dashboard:' => 'Bazı ayarlar panoya değil, sunucuya aittir:',
    '(use https://),' => '(https:// kullanın),',
    '(production),' => '(production),',
    '(false in production) and' => '(üretimde false) ve',
    '(true with HTTPS). Change them in' => '(HTTPS ile true). Bunları',
    'on the DMS server, then run' => 'dosyasında DMS sunucusunda değiştirin, ardından şunu çalıştırın:',
    '. Security hardening shows whether they are set.' => '. Güvenlik sıkılaştırma sayfası bunların ayarlı olup olmadığını gösterir.',
    'This check refreshes automatically every # seconds. Closing this notice hides it in this browser tab until the service has recovered and stops again.' => 'Bu denetim her # saniyede bir kendiliğinden yenilenir. Bu bildirimi kapatırsanız, hizmet düzelip yeniden durana kadar bu tarayıcı sekmesinde gizlenir.',

    // Import from URL (network errors)
    'The address could not be found: check the link and the DNS settings of the DMS server.' => 'Adres bulunamadı: bağlantıyı ve DMS sunucusunun DNS ayarlarını denetleyin.',
    'The website refused the connection.' => 'Web sitesi bağlantıyı reddetti.',
    'The website did not answer in time. Try again later.' => 'Web sitesi zamanında yanıt vermedi. Daha sonra yeniden deneyin.',
    'The secure connection could not be checked: the DMS server does not trust the website\'s certificate (check its date and time and its CA certificates).' => 'Güvenli bağlantı denetlenemedi: DMS sunucusu web sitesinin sertifikasına güvenmiyor (sunucunun tarih ve saatini ve CA sertifikalarını denetleyin).',
    'The link redirects too many times.' => 'Bağlantı çok fazla yönlendiriyor.',
    'DMS could not download the file (network error #).' => 'DMS dosyayı indiremedi (ağ hatası #).',

    // Intelligence, classroom, assets, access, profile
    'Decision executed through the remediation pipeline.' => 'Karar, iyileştirme hattı üzerinden yürütüldü.',
    'The maximum risk score must not be lower than the minimum.' => 'En yüksek risk puanı en düşük puandan küçük olamaz.',
    'The end date of a repeating class cannot be before its first class.' => 'Tekrarlanan bir dersin bitiş tarihi ilk dersinden önce olamaz.',
    'The warranty cannot end before the purchase date.' => 'Garanti, satın alma tarihinden önce bitemez.',
    'No asset matches this filter' => 'Bu filtreyle eşleşen varlık yok',
    'Clear the search or choose another status or kind.' => 'Aramayı temizleyin veya başka bir durum ya da tür seçin.',
    'Staff account created without a role: it can sign in but sees nothing until you give it a role.' => 'Personel hesabı rol olmadan oluşturuldu: oturum açabilir ancak ona bir rol verene kadar hiçbir şey göremez.',
    'MFA is already off for your account.' => 'Hesabınız için MFA zaten kapalı.',

    // Policies, patching, catalog, protection
    'Use lower case and the form area/topic, for example security/device_control.' => 'Küçük harf ve alan/konu biçimini kullanın, örneğin security/device_control.',
    'Delete this ring?' => 'Bu halka silinsin mi?',
    'Cancel this run? PCs that already started are taken to a safe end first.' => 'Bu çalıştırma iptal edilsin mi? Başlamış PC\'ler önce güvenli bir şekilde sonlandırılır.',
    'Communication' => 'İletişim',
    'no limit' => 'sınır yok',
    'not reported' => 'bildirilmiyor',
    'The server accepts packages up to # MB. PHP limits on this server: file' => 'Sunucu en fazla # MB boyutunda paket kabul eder. Bu sunucudaki PHP sınırları: dosya',
    ', request' => ', istek',
    '(php.ini: upload_max_filesize, post_max_size); the smaller limit applies.' => '(php.ini: upload_max_filesize, post_max_size); küçük olan sınır geçerlidir.',
    'Check these fields:' => 'Şu alanları denetleyin:',
    'Choose the group or device.' => 'Grubu veya cihazı seçin.',

    'No OUs yet: create them in Directory or sync a directory source' => 'Henüz OU yok: bunları Dizin bölümünde oluşturun veya bir dizin kaynağını eşitleyin',
    'No directory groups yet: create them in Directory or sync a directory source' => 'Henüz dizin grubu yok: bunları Dizin bölümünde oluşturun veya bir dizin kaynağını eşitleyin',
    'Add an e-mail, syslog or webhook integration first.' => 'Önce bir e-posta, syslog veya webhook entegrasyonu ekleyin.',

    'Queued commands are handed to the devices again at their next check-in.' => 'Kuyruktaki komutlar, cihazlara bir sonraki bağlantılarında yeniden verilir.',
    'Jobs that expired or were cancelled in the meantime do not come back.' => 'Bu arada süresi dolan veya iptal edilen işler geri gelmez.',

    'The buttons act on the ticked PCs, or on every PC of the room when none is ticked.' => 'Düğmeler işaretli PC\'lerde, hiçbiri işaretli değilse odadaki tüm PC\'lerde çalışır.',

    'No agent release exists yet. Build or upload one in' => 'Henüz bir ajan sürümü yok. Bir sürümü şurada oluşturun veya yükleyin:',
    ', make it active, then come back here.' => ', etkinleştirin ve sonra buraya geri dönün.',

    // Audit log
    'Action contains' => 'Eylem şunu içerir',
    'Done by' => 'Yapan',
    'Anyone' => 'Herkes',
    'for example policy.' => 'örneğin policy.',
    'This page is past the end of the list' => 'Bu sayfa listenin sonundan sonra geliyor',
    'Go back to the first page.' => 'İlk sayfaya dönün.',
    'No audit event matches this filter' => 'Bu filtreyle eşleşen denetim kaydı yok',
    'Change or clear the filter.' => 'Filtreyi değiştirin veya temizleyin.',
    '- Every page and button was tested through the browser. Fixed from that: clearer error messages instead of database errors, Turkish pages without half-English sentences, no data lost by a typing mistake, helpdesk assignment, safer integrations and job forms, filters on the audit log and many smaller texts.' => '- Her sayfa ve düğme tarayıcı üzerinden test edildi. Bunun sonucunda düzeltilenler: veritabanı hataları yerine daha anlaşılır hata mesajları, yarı İngilizce cümle içermeyen Türkçe sayfalar, yazım hatası yüzünden kaybolan veri olmaması, yardım masası atamaları, daha güvenli entegrasyon ve iş formları, denetim kaydında filtreler ve birçok küçük metin.',
];
