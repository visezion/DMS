<?php

// Documentation page: agent lifecycle "Leave" step, the "Remove a PC from DMS and the domain" guide and its changelog entry.
return [
    'Leave.' => 'Ayrılma.',
    '"Remove from DMS and the domain" on the device page takes the PC out of management (below).' => 'Cihaz sayfasındaki "DMS\'den ve etki alanından kaldır", PC\'yi yönetimden çıkarır (aşağıda).',
    'Remove a PC from DMS and the domain' => 'Bir PC\'yi DMS\'den ve etki alanından kaldırma',
    'Device page, Danger Zone, "Remove from DMS and the domain" (permission devices.decommission). Use it when a PC leaves the organisation. DMS shows what it will do on this PC; you confirm with a reason, the PC name and your password.' => 'Cihaz sayfası, Tehlike Bölgesi, "DMS\'den ve etki alanından kaldır" (devices.decommission izni). Bir PC kurumdan ayrıldığında kullanın. DMS bu PC\'de ne yapacağını gösterir; bir gerekçe, PC adı ve parolanızla onaylarsınız.',
    'DMS Native Protection and the protection engine are removed. The PC may restart; DMS waits until it reports the protection gone.' => 'DMS Yerel Koruma ve koruma motoru kaldırılır. PC yeniden başlayabilir; DMS, korumanın kaldırıldığını bildirene kadar bekler.',
    'Temporary administrator rights are removed.' => 'Geçici yönetici hakları kaldırılır.',
    'The PC leaves its DMS groups, and the apps DMS installed are uninstalled.' => 'PC DMS gruplarından ayrılır ve DMS\'nin kurduğu uygulamalar kaldırılır.',
    'DMS policy settings, application control, the Windows Update policy and the Windows sign-in package are removed.' => 'DMS ilke ayarları, uygulama denetimi, Windows Update ilkesi ve Windows oturum açma paketi kaldırılır.',
    'The managed local administrator gets a new password. It stays viewable in DMS, so you can sign in after the domain is gone.' => 'Yönetilen yerel yönetici yeni bir parola alır. DMS\'de görüntülenebilir kalır; böylece etki alanı gittikten sonra oturum açabilirsiniz.',
    'The PC leaves the domain and joins the workgroup WORKGROUP.' => 'PC etki alanından çıkar ve WORKGROUP çalışma grubuna katılır.',
    'The DMS agent removes itself, its watchdog task and its device certificate; the PC restarts a minute later.' => 'DMS aracısı kendisini, bekçi görevini ve cihaz sertifikasını kaldırır; PC bir dakika sonra yeniden başlar.',
    'DMS deletes the computer account from Samba AD (when Samba AD is connected), revokes the device certificate and marks the device "Removed from DMS".' => 'DMS bilgisayar hesabını Samba AD\'den siler (Samba AD bağlıysa), cihaz sertifikasını iptal eder ve cihazı "DMS\'den kaldırıldı" olarak işaretler.',
    'Each step waits for the PC. A failed step stops the run: retry it, skip it or cancel. User files, profiles and apps DMS did not install are never touched. The PC must be online and have a managed local administrator before you start.' => 'Her adım PC\'yi bekler. Başarısız bir adım işlemi durdurur: yeniden deneyin, atlayın veya iptal edin. Kullanıcı dosyalarına, profillere ve DMS\'nin kurmadığı uygulamalara asla dokunulmaz. Başlamadan önce PC çevrimiçi olmalı ve yönetilen bir yerel yöneticisi bulunmalıdır.',
    'Remove a PC from DMS and the domain.' => 'Bir PC\'yi DMS\'den ve etki alanından kaldırın.',
    '- New on the device page: DMS removes its protection, the apps and settings it installed and temporary admin rights, sets a final local administrator password, takes the PC out of the domain, removes the agent and deletes the computer account from Samba AD. Each step waits for the PC; user files and other apps stay.' => '- Cihaz sayfasında yeni: DMS korumasını, kurduğu uygulamaları ve ayarları ve geçici yönetici haklarını kaldırır, son bir yerel yönetici parolası belirler, PC\'yi etki alanından çıkarır, aracıyı kaldırır ve bilgisayar hesabını Samba AD\'den siler. Her adım PC\'yi bekler; kullanıcı dosyaları ve diğer uygulamalar kalır.',
    '- Uninstalling the agent now also removes its watchdog task.' => '- Aracıyı kaldırmak artık bekçi görevini de kaldırır.',
];
