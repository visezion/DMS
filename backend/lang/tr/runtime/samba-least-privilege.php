<?php

// Group Policy > Domain connection > Set up automatically: least-privilege accounts, the DMS password policy (PSO), restoring domain rules.
return [
    'Account lifecycle account' => 'Hesap yaşam döngüsü hesabı',
    'disables, enables and moves the accounts of people who lose or regain access in OpenLDAP, only in the managed OU. It cannot set passwords.' => 'OpenLDAP\'te erişimini kaybeden veya yeniden kazanan kişilerin hesaplarını yalnızca yönetilen OU içinde devre dışı bırakır, etkinleştirir ve taşır. Parola belirleyemez.',
    'Password policy for people who sign in with DMS' => 'DMS ile oturum açan kişiler için parola ilkesi',
    'a fine-grained password policy, for their group only, turns complexity, history and age off, so every password OpenLDAP accepts also works in Windows. Lockout stays on and the domain\'s own rules do not change.' => 'yalnızca onların grubu için ayrıntılı bir parola ilkesi karmaşıklığı, geçmişi ve süreyi kapatır; böylece OpenLDAP\'in kabul ettiği her parola Windows\'ta da çalışır. Kilitleme açık kalır ve etki alanının kendi kuralları değişmez.',
    'Restore the domain\'s default password rules' => 'Etki alanının varsayılan parola kurallarını geri yükle',
    'older DMS versions turned complexity, history and age off for the whole domain. This turns them back on (complexity, history 24, minimum length 7, minimum age 1 day). Set up the password policy above first, or University sign-in can refuse passwords.' => 'eski DMS sürümleri karmaşıklığı, geçmişi ve süreyi tüm etki alanı için kapatmıştı. Bu seçenek onları yeniden açar (karmaşıklık, geçmiş 24, en az uzunluk 7, en az süre 1 gün). Önce yukarıdaki parola ilkesini kurun, yoksa Üniversite oturum açma parolaları reddedebilir.',

    // Setup steps and their results.
    'Remove the full control older DMS versions granted' => 'Eski DMS sürümlerinin verdiği tam denetimi kaldır',
    'Lifecycle rights on the managed OU only' => 'Yalnızca yönetilen OU üzerinde yaşam döngüsü hakları',
    'Group for people who sign in with DMS' => 'DMS ile oturum açan kişiler için grup',
    'Password policy for those people only' => 'Yalnızca bu kişiler için parola ilkesi',
    'Sign-in account may add people to the group' => 'Oturum açma hesabı gruba kişi ekleyebilir',
    'People who already signed in' => 'Daha önce oturum açmış kişiler',
    'Domain password rules back to the defaults' => 'Etki alanı parola kuralları varsayılana döndü',
    'Create users, reset their passwords, and write userAccountControl and the marker attribute in the managed OU. Nothing else.' => 'Yönetilen OU içinde kullanıcı oluşturur, parolalarını sıfırlar, userAccountControl ve işaret özniteliğini yazar. Başka bir şey yapmaz.',
    'Disable, enable, move and (only if you allow deletion) delete people\'s accounts in the managed OU. No password rights.' => 'Yönetilen OU içinde kişilerin hesaplarını devre dışı bırakır, etkinleştirir, taşır ve (yalnızca silmeye izin verirseniz) siler. Parola hakkı yoktur.',
    'Their AD password is a copy of the OpenLDAP one, so complexity, history and age are off for them only. Lockout after 10 attempts stays on. The domain\'s own password rules are unchanged.' => 'AD parolaları OpenLDAP parolasının bir kopyasıdır; bu yüzden karmaşıklık, geçmiş ve süre yalnızca onlar için kapalıdır. 10 denemeden sonra kilitleme açık kalır. Etki alanının kendi parola kuralları değişmez.',
    'New accounts join the group before their first password is set.' => 'Yeni hesaplar ilk parolaları belirlenmeden önce gruba katılır.',
    '# account(s) in the group.' => 'Grupta # hesap var.',
    'Complexity on, history 24, minimum length 7, minimum age 1 day for the domain. The maximum age was not changed.' => 'Etki alanı için karmaşıklık açık, geçmiş 24, en az uzunluk 7, en az süre 1 gün. En fazla süre değiştirilmedi.',
    'None found.' => 'Bulunamadı.',
    'Removed.' => 'Kaldırıldı.',
    'Set up the Windows sign-in account first (tick it as well).' => 'Önce Windows oturum açma hesabını kurun (onu da işaretleyin).',

    // Page help, handbook and changelog.
    'Least privilege: the Windows sign-in account may only create users, reset their passwords and write userAccountControl and the marker in the managed OU; the account lifecycle account may only disable, enable and move them. Running the setup removes the full control older versions granted (needs Samba 4.17 or later, otherwise it says what to remove by hand).' => 'En az yetki: Windows oturum açma hesabı yönetilen OU içinde yalnızca kullanıcı oluşturabilir, parolalarını sıfırlayabilir, userAccountControl ve işaret özniteliğini yazabilir; hesap yaşam döngüsü hesabı yalnızca onları devre dışı bırakabilir, etkinleştirebilir ve taşıyabilir. Kurulumu çalıştırmak eski sürümlerin verdiği tam denetimi kaldırır (Samba 4.17 veya daha yenisi gerekir; aksi halde neyin elle kaldırılacağını söyler).',
    'The password policy for people who sign in with DMS is a fine-grained policy on their group, so the domain\'s own password rules stay as they are. Restore the domain\'s default password rules if an older DMS version relaxed them.' => 'DMS ile oturum açan kişiler için parola ilkesi, onların grubuna uygulanan ayrıntılı bir ilkedir; böylece etki alanının kendi parola kuralları olduğu gibi kalır. Eski bir DMS sürümü gevşettiyse etki alanının varsayılan parola kurallarını geri yükleyin.',
    'for the account that disables leavers, and' => 'seçeneğini ayrılanları devre dışı bırakan hesap için, ve',
    'so their passwords follow OpenLDAP without relaxing the rules of the whole domain.' => 'seçeneğini parolaları tüm etki alanının kurallarını gevşetmeden OpenLDAP\'i izlesin diye işaretleyin.',
    'Tick' => 'İşaretleyin:',
    'Samba AD: least-privilege accounts and a password policy that leaves the domain rules alone.' => 'Samba AD: en az yetkili hesaplar ve etki alanı kurallarına dokunmayan bir parola ilkesi.',
    '- The Windows sign-in account no longer has full control over users in the managed OU: it may create users, reset their passwords and write two attributes. A separate account lifecycle account disables, enables and moves accounts and cannot set passwords. Running the automatic setup again removes the old full control.' => '- Windows oturum açma hesabının artık yönetilen OU\'daki kullanıcılar üzerinde tam denetimi yok: kullanıcı oluşturabilir, parolalarını sıfırlayabilir ve iki öznitelik yazabilir. Ayrı bir hesap yaşam döngüsü hesabı hesapları devre dışı bırakır, etkinleştirir ve taşır; parola belirleyemez. Otomatik kurulumu yeniden çalıştırmak eski tam denetimi kaldırır.',
    '- "Let OpenLDAP own the password rules" relaxed the whole domain; it is replaced by a fine-grained password policy for the group of people who sign in with DMS (lockout stays on). A new option restores the domain\'s default password rules.' => '- "Parola kurallarını OpenLDAP belirlesin" seçeneği tüm etki alanını gevşetiyordu; yerini DMS ile oturum açan kişilerin grubu için ayrıntılı bir parola ilkesi aldı (kilitleme açık kalır). Yeni bir seçenek etki alanının varsayılan parola kurallarını geri yükler.',

    // Samba AD connection field.
    'Password policy group (optional)' => 'Parola ilkesi grubu (isteğe bağlı)',
    'New accounts join this group before their first password is set, so the DMS fine-grained password policy applies to them and not the domain rules. The automatic setup creates it.' => 'Yeni hesaplar ilk parolaları belirlenmeden önce bu gruba katılır; böylece onlara etki alanı kuralları değil, DMS ayrıntılı parola ilkesi uygulanır. Otomatik kurulum bu grubu oluşturur.',
];
