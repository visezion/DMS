<?php

// Group Policy without a stored Administrator password (unlock per session): banner, setup page, messages, docs.
return [
    'Changes are locked: the Administrator password is not stored. Unlock with it to make changes; it is kept in your session only, for a few minutes.' => 'Değişiklikler kilitli: Administrator parolası saklanmıyor. Değişiklik yapmak için parolayla kilidi açın; parola yalnızca oturumunuzda, birkaç dakika tutulur.',
    'Administrator password' => 'Administrator parolası',
    'Unlock changes' => 'Değişikliklerin kilidini aç',
    'DMS checks the password with the domain controller and keeps it encrypted in your session only. It is never stored, logged or shown.' => 'DMS parolayı etki alanı denetleyicisiyle doğrular ve yalnızca oturumunuzda şifreli olarak tutar. Hiçbir zaman saklanmaz, günlüğe yazılmaz veya gösterilmez.',
    'Group Policy changes are unlocked in this session for' => 'Grup İlkesi değişikliklerinin kilidi bu oturumda şu süre açık:',
    'more minutes.' => 'dakika daha.',
    'Lock now' => 'Şimdi kilitle',
    'Do not store the password: unlock per session' => 'Parolayı saklama: her oturumda kilidi aç',
    'DMS keeps only the user name. Whoever makes Group Policy changes types the Administrator password on the Group Policy pages; it is kept in that person\'s session for a few minutes and never stored. Re-imaging PCs (domain rejoin) then does not work.' => 'DMS yalnızca kullanıcı adını tutar. Grup İlkesi değişikliği yapan kişi Administrator parolasını Grup İlkesi sayfalarına yazar; parola o kişinin oturumunda birkaç dakika tutulur ve hiçbir zaman saklanmaz. Bu durumda bilgisayarların yeniden kalıplanması (etki alanına yeniden katılma) çalışmaz.',
    'Not stored. Group Policy changes are unlocked with the password per session, for # minutes at a time.' => 'Saklanmıyor. Grup İlkesi değişikliklerinin kilidi her oturumda parolayla, her seferinde # dakikalığına açılır.',
    'Stored encrypted for Group Policy changes. To keep it out of the database, remove it and unlock per session instead.' => 'Grup İlkesi değişiklikleri için şifreli olarak saklanıyor. Veritabanında tutulmaması için kaldırın ve bunun yerine her oturumda kilidi açın.',
    'Type FORGET to confirm' => 'Onaylamak için FORGET yazın',
    'Remove the stored password' => 'Saklanan parolayı kaldır',
    'This connection stores its Group Policy login, so there is nothing to unlock.' => 'Bu bağlantı Grup İlkesi oturum bilgisini saklıyor; açılacak bir kilit yok.',
    'The domain controller refused that password. Group Policy stays locked.' => 'Etki alanı denetleyicisi bu parolayı reddetti. Grup İlkesi kilitli kalıyor.',
    'Group Policy changes are unlocked for # minutes in this session. The password is not stored.' => 'Grup İlkesi değişikliklerinin kilidi bu oturumda # dakikalığına açıldı. Parola saklanmadı.',
    'Group Policy changes are locked again.' => 'Grup İlkesi değişiklikleri yeniden kilitlendi.',
    'Type FORGET to remove the stored password.' => 'Saklanan parolayı kaldırmak için FORGET yazın.',
    'The stored Administrator password was removed. Unlock Group Policy changes with it per session from now on.' => 'Saklanan Administrator parolası kaldırıldı. Bundan sonra Grup İlkesi değişikliklerinin kilidini her oturumda parolayla açın.',
    'Setup finished. The Administrator login is stored encrypted for Group Policy changes.' => 'Kurulum tamamlandı. Administrator oturum bilgisi Grup İlkesi değişiklikleri için şifreli olarak saklanıyor.',
    'Only the user name is kept. Group Policy changes are unlocked with this password per session; it is never stored.' => 'Yalnızca kullanıcı adı tutulur. Grup İlkesi değişikliklerinin kilidi her oturumda bu parolayla açılır; parola hiçbir zaman saklanmaz.',

    // Handbook and changelog
    'Not storing the Administrator password' => 'Administrator parolasını saklamamak',
    'during setup, or press' => 'seçeneğini kurulum sırasında işaretleyin veya şuna basın:',
    'on the Domain connection page. DMS then keeps only the user name. The Group Policy pages say changes are locked; type the Administrator password and press' => '(Etki alanı bağlantısı sayfasında). DMS bundan sonra yalnızca kullanıcı adını tutar. Grup İlkesi sayfaları değişikliklerin kilitli olduğunu söyler; Administrator parolasını yazın ve şuna basın:',
    '. DMS checks it with the domain controller and keeps it encrypted in your session for 15 minutes (you can change this), then forgets it.' => '. DMS parolayı etki alanı denetleyicisiyle doğrular ve oturumunuzda 15 dakika (değiştirilebilir) şifreli olarak tutar, sonra unutur.',
    'forgets it at once. Other people and scheduled tasks never use your unlock.' => 'parolayı hemen unutur. Başka kişiler ve zamanlanmış görevler sizin açtığınız kilidi hiçbir zaman kullanmaz.',
    'Imaging needs the stored password' => 'Kalıplama saklanan parolayı gerektirir',
    'Re-imaging a PC rejoins it to the domain without anybody signed in to DMS, so it cannot use an unlock. Keep the password stored if you re-image PCs with DMS.' => 'Bir bilgisayarı yeniden kalıplamak, onu DMS\'te kimse oturum açmadan etki alanına yeniden katar; bu yüzden açılmış bir kilidi kullanamaz. Bilgisayarları DMS ile yeniden kalıplıyorsanız parolayı saklı tutun.',
    'Group Policy without a stored Administrator password.' => 'Saklanan Administrator parolası olmadan Grup İlkesi.',
    '- New choice in the Samba AD setup: do not store the Administrator password, unlock per session. DMS keeps only the user name; whoever changes Group Policy types the password on the Group Policy pages, DMS checks it with the domain controller and keeps it encrypted in that person\'s session for 15 minutes. Lock now forgets it at once; scheduled tasks never use it, so re-imaging PCs (domain rejoin) needs the stored password.' => '- Samba AD kurulumunda yeni seçenek: Administrator parolasını saklama, her oturumda kilidi aç. DMS yalnızca kullanıcı adını tutar; Grup İlkesini değiştiren kişi parolayı Grup İlkesi sayfalarına yazar, DMS bunu etki alanı denetleyicisiyle doğrular ve o kişinin oturumunda 15 dakika şifreli tutar. Şimdi kilitle onu hemen unutur; zamanlanmış görevler onu hiçbir zaman kullanmaz, bu yüzden bilgisayarların yeniden kalıplanması (etki alanına yeniden katılma) saklanan parolayı gerektirir.',
    '- An install that already stores the password can remove it on the Domain connection page (type FORGET). Every unlock, failed unlock and lock is audited, never with the password.' => '- Parolayı zaten saklayan bir kurulum onu Etki alanı bağlantısı sayfasında kaldırabilir (FORGET yazın). Her kilit açma, başarısız kilit açma ve kilitleme parola olmadan denetim günlüğüne yazılır.',
];
