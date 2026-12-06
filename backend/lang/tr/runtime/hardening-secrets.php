<?php

// Turkish dashboard text: sealed secret delivery to the Windows sign-in service (token and key rotation, revocation, legacy switch).
// Keys are the English text as rendered (whitespace collapsed); "#" stands for a number.

return [
    // Windows sign-in service page
    'Legacy unsealed delivery is on.' => 'Eski, mühürsüz teslimat açık.',
    'A sign-in service that has not registered a key still receives the directory account passwords in clear text over this server\'s loopback address. Update the service, wait until it shows a registered key below, then switch this off.' => 'Anahtar kaydetmemiş bir oturum açma hizmeti, dizin hesap parolalarını bu sunucunun geri döngü (loopback) adresi üzerinden hâlâ düz metin olarak alır. Hizmeti güncelleyin, aşağıda kayıtlı bir anahtar gösterene kadar bekleyin, sonra bunu kapatın.',
    'The unsealed form was last served' => 'Mühürsüz biçim en son şu zaman sunuldu:',
    'The running service picks up the new token by itself. The old token keeps working for # minutes so nothing is interrupted.' => 'Çalışan hizmet yeni belirteci kendiliğinden alır. Hiçbir şey kesilmesin diye eski belirteç # dakika daha çalışır.',
    'The running service picks up the new token by itself. The old token keeps working for' => 'Çalışan hizmet yeni belirteci kendiliğinden alır. Hiçbir şey kesilmesin diye eski belirteç şu kadar süre daha çalışır:',
    'minutes so nothing is interrupted.' => 'dakika.',
    'Sealed secret delivery' => 'Mühürlü sır teslimi',
    'The directory account passwords reach the service encrypted to a key that only the service holds.' => 'Dizin hesap parolaları hizmete, yalnızca hizmetin elinde bulunan bir anahtarla şifrelenerek ulaşır.',
    'Registered key fingerprint (SHA-256):' => 'Kayıtlı anahtar parmak izi (SHA-256):',
    'Fingerprint confirmed' => 'Parmak izi onaylandı',
    'Not confirmed yet' => 'Henüz onaylanmadı',
    'Registered' => 'Kaydedildi',
    'Sealed settings last delivered' => 'Mühürlü ayarlar en son şu zaman teslim edildi:',
    'A key rotation is waiting for the service until' => 'Hizmet için bir anahtar yenilemesi şu saate kadar bekliyor:',
    'Compare the fingerprint with the one in the service log on the server (line "Sealed delivery key"), then confirm it.' => 'Parmak izini sunucudaki hizmet günlüğündeki ("Sealed delivery key" satırı) ile karşılaştırın, sonra onaylayın.',
    'The service has not registered a key yet. It does this by itself the first time it starts with this version.' => 'Hizmet henüz bir anahtar kaydetmedi. Bu sürümle ilk kez başladığında bunu kendiliğinden yapar.',
    'Confirm fingerprint' => 'Parmak izini onayla',
    'Rotate the key' => 'Anahtarı yenile',
    'Rotate token and key' => 'Belirteci ve anahtarı yenile',
    'Revoke delivery' => 'Teslimatı iptal et',
    'Stop delivering settings to the sign-in service now?' => 'Oturum açma hizmetine ayar teslimatı şimdi durdurulsun mu?',
    'Allow legacy unsealed delivery:' => 'Eski mühürsüz teslimata izin ver:',
    'Switch off' => 'Kapat',
    'Switch on' => 'Aç',
    'On lets an old service that cannot register a key keep working; it then receives the passwords unsealed. New installs start with it off.' => 'Açık olduğunda anahtar kaydedemeyen eski bir hizmet çalışmaya devam eder; parolaları mühürsüz alır. Yeni kurulumlarda kapalı başlar.',

    // messages after an action
    'The old token keeps working for # minutes so nothing is interrupted.' => 'Hiçbir şey kesilmesin diye eski belirteç # dakika daha çalışır.',
    'A new service token was written to the token file on the server. The running service picks it up by itself; the old token keeps working for # minutes.' => 'Sunucudaki belirteç dosyasına yeni bir hizmet belirteci yazıldı. Çalışan hizmet bunu kendiliğinden alır; eski belirteç # dakika daha çalışır.',
    'Key rotation started. The running service creates a new key and registers it the next time it asks for its settings; the old key keeps working for # minutes after that.' => 'Anahtar yenileme başlatıldı. Çalışan hizmet, ayarlarını bir sonraki isteyişinde yeni bir anahtar üretip kaydeder; eski anahtar bundan sonra # dakika daha çalışır.',
    'A new service token was written and key rotation started. The running service picks both up by itself; the old token keeps working for # minutes.' => 'Yeni bir hizmet belirteci yazıldı ve anahtar yenileme başlatıldı. Çalışan hizmet ikisini de kendiliğinden alır; eski belirteç # dakika daha çalışır.',
    'Delivery to the sign-in service was revoked. Turn the service on again in Windows sign-in settings to enrol it with a new token and key.' => 'Oturum açma hizmetine teslimat iptal edildi. Yeni bir belirteç ve anahtarla yeniden kaydetmek için hizmeti Windows oturum açma ayarlarından tekrar açın.',
    'The key fingerprint was confirmed.' => 'Anahtar parmak izi onaylandı.',
    'The service has not registered a key yet.' => 'Hizmet henüz bir anahtar kaydetmedi.',
    'There is no sign-in service to revoke.' => 'İptal edilecek bir oturum açma hizmeti yok.',
    'Legacy unsealed delivery is allowed again. Switch it off as soon as the service is updated.' => 'Eski mühürsüz teslimata yeniden izin verildi. Hizmet güncellenir güncellenmez kapatın.',
    'Legacy unsealed delivery is switched off. Only a service with a registered key receives settings.' => 'Eski mühürsüz teslimat kapatıldı. Ayarları yalnızca kayıtlı anahtarı olan bir hizmet alır.',

    // in-dashboard docs (Docs page, Windows sign-in guide) and the change log
    'Sealed secret delivery, token and key rotation' => 'Mühürlü sır teslimi, belirteç ve anahtar yenileme',
    'The sign-in service gets the directory account passwords from DMS only in sealed form. At its first start it creates its own key pair and registers the public key with DMS. From then on DMS encrypts the passwords to that key and every request from the service is signed, so listening on the local connection or holding a copied token is not enough to read the passwords.' => 'Oturum açma hizmeti, dizin hesap parolalarını DMS\'den yalnızca mühürlü biçimde alır. İlk başlangıcında kendi anahtar çiftini oluşturur ve genel anahtarı DMS\'ye kaydeder. Bundan sonra DMS parolaları bu anahtarla şifreler ve hizmetten gelen her istek imzalanır; bu yüzden yerel bağlantıyı dinlemek ya da kopyalanmış bir belirtece sahip olmak parolaları okumaya yetmez.',
    'On the Windows sign-in service page, the card Sealed secret delivery shows the key fingerprint. Compare it with the line Sealed delivery key in the service log, then press Confirm fingerprint.' => 'Windows oturum açma hizmeti sayfasında, Mühürlü sır teslimi kartı anahtar parmak izini gösterir. Bunu hizmet günlüğündeki "Sealed delivery key" satırıyla karşılaştırın, sonra Parmak izini onayla düğmesine basın.',
    'Create a new token, Rotate the key, or Rotate token and key whenever you want. The running service picks the new values up by itself and the old ones keep working for # minutes.' => 'Yeni belirteç oluşturabilir, anahtarı yenileyebilir ya da belirteci ve anahtarı birlikte yenileyebilirsiniz. Çalışan hizmet yeni değerleri kendiliğinden alır ve eskileri # dakika daha çalışır.',
    'Revoke delivery stops everything at once: the token and the key are wiped. Turn the service on again to enrol it with new ones.' => 'Teslimatı iptal et her şeyi hemen durdurur: belirteç ve anahtar silinir. Yenileriyle kaydetmek için hizmeti tekrar açın.',
    'Every rotation and revocation is written to the audit log. Passwords and keys never are.' => 'Her yenileme ve iptal denetim günlüğüne yazılır. Parolalar ve anahtarlar asla yazılmaz.',
    'Legacy unsealed delivery' => 'Eski mühürsüz teslimat',
    'Installs that existed before this feature have the switch Allow legacy unsealed delivery on, so an old service keeps working, and the page shows a warning while it is on. Update the service, wait until a key is shown, then switch it off. New installs start with it off.' => 'Bu özellikten önce var olan kurulumlarda Eski mühürsüz teslimata izin ver anahtarı açıktır; böylece eski bir hizmet çalışmaya devam eder ve sayfa açık olduğu sürece uyarı gösterir. Hizmeti güncelleyin, bir anahtar görünene kadar bekleyin, sonra kapatın. Yeni kurulumlarda kapalı başlar.',
    'If the sign-in service log says the backend already has a different key for it, open the Windows sign-in service page and press Rotate the key. The service registers its key again by itself.' => 'Oturum açma hizmeti günlüğü, arka uçta ona ait farklı bir anahtar olduğunu söylüyorsa Windows oturum açma hizmeti sayfasını açıp Anahtarı yenile düğmesine basın. Hizmet anahtarını kendiliğinden yeniden kaydeder.',
    'Windows sign-in: sealed secrets, token and key rotation, revoke.' => 'Windows oturum açma: mühürlü sırlar, belirteç ve anahtar yenileme, iptal.',
    '- The directory account passwords now reach the sign-in service encrypted to a key only the service holds, and the service signs its requests, so sniffing the local connection or copying the service token no longer reveals them. Needs the updated sign-in service; it registers its key by itself.' => '- Dizin hesap parolaları artık oturum açma hizmetine yalnızca hizmetin elindeki bir anahtarla şifrelenerek ulaşır ve hizmet isteklerini imzalar; bu yüzden yerel bağlantıyı dinlemek ya da hizmet belirtecini kopyalamak onları ele vermez. Güncellenmiş oturum açma hizmeti gerekir; anahtarını kendisi kaydeder.',
    '- On the Windows sign-in service page: create a new token or rotate the key with a # minute grace window, confirm the key fingerprint, and revoke delivery at once. All of it is audited, never with a secret.' => '- Windows oturum açma hizmeti sayfasında: # dakikalık geçiş süresiyle yeni belirteç oluşturun ya da anahtarı yenileyin, anahtar parmak izini onaylayın ve teslimatı hemen iptal edin. Hepsi denetlenir, hiçbir sır yazılmaz.',
    '- Installs that already existed keep the switch Allow legacy unsealed delivery on so nothing stops working, and show a warning while it is on. New installs start with it off. Plain HTTP to the local backend is acceptable only because the payload is sealed; HTTPS to the backend is supported with normal certificate checks.' => '- Önceden var olan kurulumlarda Eski mühürsüz teslimata izin ver anahtarı açık kalır, böylece hiçbir şey çalışmaz hale gelmez; açık olduğu sürece uyarı gösterilir. Yeni kurulumlarda kapalı başlar. Yerel arka uca düz HTTP yalnızca yük mühürlü olduğu için kabul edilebilir; arka uca HTTPS, normal sertifika denetimleriyle desteklenir.',

    // page help: Windows sign-in service
    'Create a new token if you suspect the token file was exposed. The running service picks it up by itself and the old token works for # more minutes.' => 'Belirteç dosyasının ele geçirildiğinden şüphelenirseniz yeni bir belirteç oluşturun. Çalışan hizmet bunu kendiliğinden alır ve eski belirteç # dakika daha çalışır.',
    'Rotate the key, or the token and the key together, with the same grace window. Confirm the key fingerprint after comparing it with the service log.' => 'Anahtarı ya da belirteci ve anahtarı birlikte, aynı geçiş süresiyle yenileyin. Anahtar parmak izini hizmet günlüğüyle karşılaştırdıktan sonra onaylayın.',
    'Revoke delivery to stop sending settings to the service at once, then turn the service on again to enrol it with a new token and key.' => 'Hizmete ayar göndermeyi hemen durdurmak için teslimatı iptal edin, sonra yeni bir belirteç ve anahtarla kaydetmek için hizmeti tekrar açın.',
    'The directory account passwords live in Integrations (encrypted) and are handed to the service sealed: encrypted to a key only the service holds. Plain HTTP on the local channel is acceptable only because of that.' => 'Dizin hesap parolaları Entegrasyonlar\'da (şifreli) durur ve hizmete mühürlü teslim edilir: yalnızca hizmetin elindeki bir anahtarla şifrelenir. Yerel kanalda düz HTTP yalnızca bu yüzden kabul edilebilir.',
    'While Allow legacy unsealed delivery is on, a service without a key still gets the passwords unsealed and this page shows a warning. Switch it off once the service is updated.' => 'Eski mühürsüz teslimata izin ver açıkken anahtarı olmayan bir hizmet parolaları hâlâ mühürsüz alır ve bu sayfa uyarı gösterir. Hizmet güncellenir güncellenmez kapatın.',
];
