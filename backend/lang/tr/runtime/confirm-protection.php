<?php

// Workstation Protection: dangerous actions are confirmed with the acting admin's own password and run at once (no second person).
return [
    // Recovery Management page
    '"Uninstall the protection engine": choose a group, matching PCs or all PCs, then "Review uninstall request". You confirm it with your own password.' => '"Koruma motorunu kaldır": bir grup, eşleşen bilgisayarlar veya tüm bilgisayarları seçin, ardından "Kaldırma isteğini gözden geçir"e basın. Kendi parolanızla onaylarsınız.',
    '(needed for emergency recovery)' => '(acil kurtarma için gerekli)',
    'An emergency recovery code needs your own password below; the code is shown at once and the confirmation is audited. The response is shown once, on the next page, and is not stored anywhere. Do not refresh that page. Each request is audited with the reason and the last three digits of the challenge only.' => 'Acil kurtarma kodu için aşağıya kendi parolanızı girmeniz gerekir; kod hemen gösterilir ve onay denetim kaydına yazılır. Yanıt bir kez, sonraki sayfada gösterilir ve hiçbir yerde saklanmaz. O sayfayı yenilemeyin. Her istek yalnızca gerekçe ve istek kodunun son üç hanesiyle denetlenir.',
    'Approve (with your own password and an optional note) or Reject requests waiting in "Approvals waiting for a decision", if you have the required permission.' => 'Gerekli izniniz varsa, "Karar bekleyen onaylar" bölümündeki istekleri kendi parolanızla (ve isteğe bağlı bir notla) onaylayın veya reddedin.',
    'Codes and approvals' => 'Kodlar ve onaylar',
    'Emergency recovery (needs your password)' => 'Acil kurtarma (parolanız gerekir)',
    'Removes the engine from the devices you choose. You confirm it with your own password on the next page and the jobs are created at once. A device refuses while a volume is protected in the current or next session: thaw it first.' => 'Motoru seçtiğiniz cihazlardan kaldırır. Sonraki sayfada kendi parolanızla onaylarsınız ve işler hemen oluşturulur. Bir birim geçerli veya sonraki oturumda korunurken cihaz reddeder: önce çözün.',
    'Requests made by the automated assistant wait here until one admin confirms them with their own password. Until then no job exists. Approvals expire after 24 hours.' => 'Otomatik asistanın yaptığı istekler, bir yönetici kendi parolasıyla onaylayana kadar burada bekler. O zamana kadar hiçbir iş oluşturulmaz. Onaylar 24 saat sonra sona erer.',
    'Waiting for an admin\'s password' => 'Bir yöneticinin parolası bekleniyor',
    'Give a recovery code to someone locked out at a PC, and decide requests that are waiting for an admin\'s password.' => 'Bir bilgisayarda kilitli kalan birine kurtarma kodu verin ve bir yöneticinin parolasını bekleyen istekleri karara bağlayın.',

    // Review page, batch page, overview, notices
    'This is a dangerous action: confirm it with your own password below. It is sent as soon as you confirm, and the confirmation is recorded in the audit log.' => 'Bu tehlikeli bir eylemdir: aşağıda kendi parolanızla onaylayın. Onayladığınız anda gönderilir ve onay denetim kaydına yazılır.',
    'No job exists until this is approved with an admin\'s password. It expires' => 'Bir yönetici parolasıyla onaylanana kadar hiçbir iş oluşturulmaz. Sona erme:',
    'Nothing happens on the PC until an admin confirms with their password.' => 'Bir yönetici parolasıyla onaylayana kadar bilgisayarda hiçbir şey olmaz.',
    'An admin with the permission that decides this request must confirm it with their password first, and nothing is sent to the devices before that. Approvals wait 24 hours.' => 'Bu isteğe karar verme iznine sahip bir yönetici önce parolasıyla onaylamalıdır; o zamana kadar cihazlara hiçbir şey gönderilmez. Onaylar 24 saat bekler.',

    // Native protection card and device detail
    'You confirm an install with your own password; it is sent as soon as you confirm.' => 'Kurulumu kendi parolanızla onaylarsınız; onayladığınız anda gönderilir.',
    'Installing needs the protection.manage permission and your password.' => 'Kurulum için protection.manage izni ve parolanız gerekir.',
    'An admin with the protection.manage permission has to confirm this with their password on the Recovery & Approvals page.' => 'protection.manage iznine sahip bir yönetici bunu Kurtarma ve Onaylar sayfasında parolasıyla onaylamalıdır.',
    'Recovery boot starts the original Windows on the next boot only. Uninstall needs a reason and your password; the PC then restarts into the recovery system, which removes the protected disk and returns the PC to its original Windows.' => 'Kurtarma önyüklemesi yalnızca bir sonraki açılışta özgün Windows\'u başlatır. Kaldırma için gerekçe ve parolanız gerekir; bilgisayar ardından kurtarma sistemine yeniden başlar, korumalı diski kaldırır ve bilgisayarı özgün Windows\'una döndürür.',
    'Everything else you can do, including actions that turn protection off, uninstall software or need your password. Each one shows a review page first.' => 'Yapabileceğiniz diğer her şey; korumayı kapatan, yazılım kaldıran veya parolanızı isteyen eylemler dahil. Her biri önce bir gözden geçirme sayfası gösterir.',

    // Action descriptions (UiOperations)
    'Throws away everything changed on the device while it was thawed or in maintenance and goes back to its protected state. Needs your password and a reason.' => 'Cihaz çözülmüşken veya bakımdayken yapılan tüm değişiklikleri atar ve korumalı durumuna döner. Parolanız ve bir gerekçe gerekir.',
    'Removes the protection engine. Needs your password and a reason.' => 'Koruma motorunu kaldırır. Parolanız ve bir gerekçe gerekir.',
    'The PC restarts and then boots from the protected disk. Experimental: test on a spare lab PC with a full disk backup first. BitLocker must be off. Needs your password.' => 'Bilgisayar yeniden başlar ve ardından korumalı diskten açılır. Deneysel: önce tam disk yedeği alınmış yedek bir laboratuvar bilgisayarında deneyin. BitLocker kapalı olmalıdır. Parolanız gerekir.',
    'Everything stored only inside the protected disk since the last baseline is lost. Needs your password and a reason.' => 'Son temel görüntüden beri yalnızca korumalı disk içinde saklanan her şey kaybolur. Parolanız ve bir gerekçe gerekir.',

    // Messages
    'Recovery request approved. The person who asked can repeat the request with their password to receive the code.' => 'Kurtarma isteği onaylandı. İsteği yapan kişi, kodu almak için isteği parolasıyla yineleyebilir.',
    'Confirm with your password to get an emergency recovery code.' => 'Acil kurtarma kodu almak için parolanızla onaylayın.',

    // Page help (resources/page-help/protection.php)
    'An amber box shows how many requests are waiting for approval. Nothing happens on the PC until an admin confirms with their password.' => 'Sarı bir kutu, kaç isteğin onay beklediğini gösterir. Bir yönetici parolasıyla onaylayana kadar bilgisayarda hiçbir şey olmaz.',
    'Before anything is sent you see how many PCs are affected and must confirm; dangerous actions also ask for a reason and your own password.' => 'Hiçbir şey gönderilmeden önce kaç bilgisayarın etkileneceğini görürsünüz ve onaylamanız gerekir; tehlikeli eylemler ayrıca bir gerekçe ve kendi parolanızı ister.',
    '"More actions for this PC" holds every other action, including ones that turn protection off, uninstall software or ask for your password.' => '"Bu bilgisayar için diğer eylemler", korumayı kapatan, yazılım kaldıran veya parolanızı isteyen eylemler dahil diğer tüm eylemleri içerir.',
    'For dangerous actions, a notice and a password field: you confirm with your own password and the action is sent at once.' => 'Tehlikeli eylemler için bir uyarı ve parola alanı: kendi parolanızla onaylarsınız ve eylem hemen gönderilir.',
    'Uninstall asks for your own password. When it is correct the jobs are created at once; a wrong password changes nothing. The confirmation is recorded in the audit log.' => 'Kaldırma kendi parolanızı ister. Doğruysa işler hemen oluşturulur; yanlış parola hiçbir şeyi değiştirmez. Onay denetim kaydına yazılır.',
    'Approve (with your own password and an optional note) or Reject when the batch is waiting for a decision and you have the required permission.' => 'Toplu iş karar beklerken ve gerekli izniniz varsa, kendi parolanızla (ve isteğe bağlı bir notla) onaylayın veya reddedin.',
    'While a request waits for a decision no job exists. It expires after 24 hours.' => 'Bir istek karar beklerken hiçbir iş oluşturulmaz. 24 saat sonra sona erer.',
    'Uninstall and emergency recovery need your own password and run at once. Requests left waiting (for example from the automated assistant) expire after 24 hours.' => 'Kaldırma ve acil kurtarma kendi parolanızı ister ve hemen çalışır. Bekleyen istekler (örneğin otomatik asistandan) 24 saat sonra sona erer.',

    // Docs page
    'Recovery code responses for people standing at a locked device (shown once), the inbox of requests waiting for one admin\'s password (for example from the automated assistant), and the audit of issued codes.' => 'Kilitli bir cihazın başındaki kişiler için kurtarma kodu yanıtları (bir kez gösterilir), bir yöneticinin parolasını bekleyen isteklerin (örneğin otomatik asistandan) gelen kutusu ve verilen kodların denetimi.',
    'Offline threshold, command expiry, maintenance concurrency, retention, the artifact base URL, and the local console password.' => 'Çevrimdışı eşiği, komut süresi, bakım eşzamanlılığı, saklama süresi, yapıt temel adresi ve yerel konsol parolası.',
    'Engine uninstall, Native Protection install and uninstall, discarding maintenance changes and emergency recovery codes ask you for your own password. When it is right the action runs at once; a wrong password changes nothing. Both are recorded in the audit log. There is no second-person rule.' => 'Motor kaldırma, Yerel Koruma kurulumu ve kaldırması, bakım değişikliklerini atma ve acil kurtarma kodları kendi parolanızı ister. Doğruysa eylem hemen çalışır; yanlış parola hiçbir şeyi değiştirmez. İkisi de denetim kaydına yazılır. İkinci kişi kuralı yoktur.',
];
