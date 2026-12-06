<?php

// Dynamic device groups (group page membership rule, sync messages, command) and their docs.
return [
    'Membership' => 'Üyelik',
    'Static: you add PCs by hand. Dynamic: PCs join and leave by a rule, for example every PC whose computer account is in an OU, so the policies and packages of this group reach new PCs of that OU by themselves. The OU comes from the directory sync (the computer linked to the PC).' => 'Statik: bilgisayarları elle eklersiniz. Dinamik: bilgisayarlar bir kurala göre katılır ve ayrılır; örneğin bilgisayar hesabı bir OU\'da olan her bilgisayar. Böylece bu grubun ilkeleri ve paketleri o OU\'nun yeni bilgisayarlarına kendiliğinden ulaşır. OU, dizin eşitlemesinden (bilgisayara bağlı bilgisayar hesabından) gelir.',
    'Static' => 'Statik',
    'Dynamic: when' => 'Dinamik: şu durumda',
    'OU of the computer' => 'bilgisayarın OU\'su',
    'host name' => 'ana bilgisayar adı',
    'operating system' => 'işletim sistemi',
    'OS version' => 'işletim sistemi sürümü',
    'agent version' => 'ajan sürümü',
    'is in or below (OU)' => 'içinde veya altında (OU)',
    'Save membership' => 'Üyeliği kaydet',
    'Update members now' => 'Üyeleri şimdi güncelle',
    'Update past the safety limit' => 'Güvenlik sınırını aşarak güncelle',
    'Type SYNC' => 'SYNC yazın',
    'Update anyway' => 'Yine de güncelle',
    'The members follow the rule above; they are updated every 15 minutes and after each directory sync.' => 'Üyeler yukarıdaki kuralı izler; her 15 dakikada bir ve her dizin eşitlemesinden sonra güncellenir.',
    'The members of a dynamic group follow its rule. Change the rule instead.' => 'Dinamik bir grubun üyeleri kuralını izler. Bunun yerine kuralı değiştirin.',
    'The group is static again. Its members stay until you remove them.' => 'Grup yeniden statik. Üyeleri siz kaldırana kadar kalır.',
    'Rule saved: # device(s) joined, # left. Their policies and packages were queued.' => 'Kural kaydedildi: # cihaz katıldı, # cihaz ayrıldı. İlkeleri ve paketleri sıraya alındı.',
    'Type SYNC to run past the safety limit.' => 'Güvenlik sınırını aşmak için SYNC yazın.',
    'Members updated: # joined, # left.' => 'Üyeler güncellendi: # katıldı, # ayrıldı.',
    'Rules can use: ou, hostname, os, os_version, agent_version.' => 'Kurallarda şunlar kullanılabilir: ou, hostname, os, os_version, agent_version.',
    // Page help, handbook, changelog
    'Membership: choose Dynamic and a rule (for example OU of the computer is in or below /Campus/Lab 1) so PCs join and leave by themselves and get the group policies and packages. Update members now applies the rule at once.' => 'Üyelik: Dinamik\'i ve bir kuralı seçin (örneğin bilgisayarın OU\'su /Campus/Lab 1 içinde veya altında); böylece bilgisayarlar kendiliğinden katılıp ayrılır ve grubun ilkelerini ve paketlerini alır. Üyeleri şimdi güncelle kuralı hemen uygular.',
    'A dynamic group is updated every 15 minutes and after each directory sync; its members cannot be added or removed by hand. A change that would take more than half of the members out at once stops until you confirm it (type SYNC).' => 'Dinamik bir grup her 15 dakikada bir ve her dizin eşitlemesinden sonra güncellenir; üyeleri elle eklenemez veya kaldırılamaz. Üyelerin yarısından fazlasını aynı anda çıkaracak bir değişiklik, siz onaylayana kadar durur (SYNC yazın).',
    'A dynamic group follows a rule instead: every PC whose computer account is in an OU (from the directory sync), or whose host name or operating system matches. New PCs of the OU join and get the group policies and packages by themselves; PCs that move away leave and their policies are removed.' => 'Dinamik bir grup bunun yerine bir kuralı izler: bilgisayar hesabı bir OU\'da olan (dizin eşitlemesinden) ya da ana bilgisayar adı veya işletim sistemi eşleşen her bilgisayar. OU\'nun yeni bilgisayarları kendiliğinden katılır ve grubun ilkelerini ve paketlerini alır; başka yere taşınan bilgisayarlar ayrılır ve ilkeleri kaldırılır.',
    'Dynamic device groups: target DMS policies by OU.' => 'Dinamik cihaz grupları: DMS ilkelerini OU\'ya göre hedefleyin.',
    '- On a group page, Membership can now be Dynamic: PCs join and leave by a rule, such as every PC whose computer account is in or below an OU (from the directory sync), or by host name or operating system. New PCs of the OU get the group policies and packages by themselves; PCs that move away leave and their policies are removed. Updated every 15 minutes and after each directory sync; a change that would take most members out at once waits for a confirmation.' => '- Grup sayfasında Üyelik artık Dinamik olabilir: bilgisayarlar bir kurala göre katılır ve ayrılır; örneğin bilgisayar hesabı bir OU\'nun içinde veya altında olan (dizin eşitlemesinden) her bilgisayar ya da ana bilgisayar adına veya işletim sistemine göre. OU\'nun yeni bilgisayarları grubun ilkelerini ve paketlerini kendiliğinden alır; başka yere taşınanlar ayrılır ve ilkeleri kaldırılır. Her 15 dakikada bir ve her dizin eşitlemesinden sonra güncellenir; üyelerin çoğunu aynı anda çıkaracak bir değişiklik onay bekler.',
    'A dynamic group needs at least one condition, for example ou within /Campus/Lab 1.' => 'Dinamik bir grubun en az bir koşulu olmalı; örneğin ou within /Campus/Lab 1.',
];
