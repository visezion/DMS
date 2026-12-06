<?php

// DMS policies for OUs and people (policy page assignment form, messages, group guard) and their docs.
return [
    'OU (and below)' => 'OU (ve altı)',
    'People in a directory group' => 'Bir dizin grubundaki kişiler',
    'One person' => 'Tek kişi',
    'Type the user name below' => 'Kullanıcı adını aşağıya yazın',
    'User name (for One person)' => 'Kullanıcı adı (Tek kişi için)',
    'OU: every PC whose computer account is in the OU or below it, also PCs that move there later. People: the per-user (HKCU) registry settings of this version follow them to every managed PC they sign in to; only versions with per-user registry rules can be assigned to people.' => 'OU: bilgisayar hesabı OU\'da veya altında olan her bilgisayar, sonradan oraya taşınanlar da. Kişiler: bu sürümün kullanıcıya özel (HKCU) kayıt defteri ayarları, oturum açtıkları her yönetilen bilgisayarda onlarla gelir; kişilere yalnızca kullanıcıya özel kayıt defteri kuralları olan sürümler atanabilir.',
    'People in group' => 'Gruptaki kişiler',
    'Person' => 'Kişi',
    'Assigned to people. It reaches them on every managed PC they sign in to; sent now to # PC(s) where they are signed in.' => 'Kişilere atandı. Oturum açtıkları her yönetilen bilgisayarda onlara ulaşır; şu an oturum açık oldukları # bilgisayara gönderildi.',
    'Assignment removed. PCs stop checking the setting for these people; values already written stay in their profiles until a removal rule changes them.' => 'Atama kaldırıldı. Bilgisayarlar bu kişiler için ayarı denetlemeyi bırakır; zaten yazılmış değerler bir kaldırma kuralı değiştirene kadar profillerinde kalır.',
    'Only versions with per-user registry rules (HKCU) can follow people. Assign the other rules to devices, groups or an OU.' => 'Kişileri yalnızca kullanıcıya özel kayıt defteri kuralları (HKCU) olan sürümler izleyebilir. Diğer kuralları cihazlara, gruplara veya bir OU\'ya atayın.',
    'This version has no rules.' => 'Bu sürümün kuralı yok.',
    'No person with that user name in the directory.' => 'Dizinde bu kullanıcı adına sahip kişi yok.',
    'Directory group not found.' => 'Dizin grubu bulunamadı.',
    'DMS keeps this group for policies assigned to an OU; its rule cannot be changed. Assign the policy to another OU instead.' => 'DMS bu grubu bir OU\'ya atanmış ilkeler için tutar; kuralı değiştirilemez. Bunun yerine ilkeyi başka bir OU\'ya atayın.',
    'Kept by DMS for policies assigned to this OU and the OUs below it. Its members follow the directory sync.' => 'DMS tarafından bu OU\'ya ve altındaki OU\'lara atanan ilkeler için tutulur. Üyeleri dizin eşitlemesini izler.',
    // Page help, handbook, changelog
    'Add Assignment can target an OU (every PC in it or below, through a group DMS keeps), the people of a directory group or one person. A version for people may only contain per-user (HKCU) registry rules; it reaches them on every managed PC they sign in to.' => 'Atama Ekle bir OU\'yu (DMS\'in tuttuğu bir grup aracılığıyla içindeki veya altındaki her bilgisayar), bir dizin grubunun kişilerini veya tek bir kişiyi hedefleyebilir. Kişilere yönelik bir sürüm yalnızca kullanıcıya özel (HKCU) kayıt defteri kuralları içerebilir; oturum açtıkları her yönetilen bilgisayarda onlara ulaşır.',
    'DMS policies for OUs and people.' => 'OU\'lar ve kişiler için DMS ilkeleri.',
    '- A policy version can be assigned to an OU: it reaches every PC whose computer account is in that OU or below it, also PCs that move there later (DMS keeps a dynamic group for the OU).' => '- Bir ilke sürümü bir OU\'ya atanabilir: bilgisayar hesabı o OU\'da veya altında olan her bilgisayara, sonradan oraya taşınanlara da ulaşır (DMS, OU için dinamik bir grup tutar).',
    '- A version with per-user registry settings (HKCU) can be assigned to the people of a directory group or to one person. The agent (1.9.0) reports which domain accounts are signed in; DMS sends the settings of those people to that PC and the agent writes them only into their own profiles. Rules that would change the computer are refused for people.' => '- Kullanıcıya özel kayıt defteri ayarları (HKCU) olan bir sürüm bir dizin grubunun kişilerine veya tek bir kişiye atanabilir. Ajan (1.9.0) hangi etki alanı hesaplarının oturum açtığını bildirir; DMS o kişilerin ayarlarını o bilgisayara gönderir ve ajan bunları yalnızca kendi profillerine yazar. Bilgisayarı değiştirecek kurallar kişiler için reddedilir.',
    'A policy version can also go to an OU (every PC whose computer account is in it or below, through a dynamic group DMS keeps for the OU) or to people: the people of a directory group or one person. A version for people may only contain per-user (HKCU) registry rules; the agent reports which domain accounts are signed in and writes the settings only into those people\'s profiles, on every managed PC they use.' => 'Bir ilke sürümü bir OU\'ya (DMS\'in OU için tuttuğu dinamik bir grup aracılığıyla, bilgisayar hesabı içinde veya altında olan her bilgisayar) veya kişilere de gidebilir: bir dizin grubunun kişileri veya tek bir kişi. Kişilere yönelik bir sürüm yalnızca kullanıcıya özel (HKCU) kayıt defteri kuralları içerebilir; ajan hangi etki alanı hesaplarının oturum açtığını bildirir ve ayarları kullandıkları her yönetilen bilgisayarda yalnızca o kişilerin profillerine yazar.',
];
