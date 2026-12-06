<?php

// Priority between DMS policies (policy page, conflict warning) and its docs.
return [
    'Priority (0-1000)' => 'Öncelik (0-1000)',
    'When two DMS policies on the same PC set a registry value differently, the one with the higher priority wins and the other one leaves that value alone. Equal priorities are reported as a conflict. Default 50.' => 'Aynı bilgisayardaki iki DMS ilkesi bir kayıt defteri değerini farklı ayarladığında önceliği yüksek olan kazanır, diğeri o değere dokunmaz. Eşit öncelikler çakışma olarak bildirilir. Varsayılan 50.',
    'Policy updated. The new priority was sent to # assignment(s).' => 'İlke güncellendi. Yeni öncelik # atamaya gönderildi.',
    'Another DMS policy sets the same registry value differently.' => 'Başka bir DMS ilkesi aynı kayıt defteri değerini farklı ayarlıyor.',
    'On a PC that gets both, the policy with the higher priority wins and the other leaves that value alone. With equal priorities the one applied last wins, and the drift check there reports the value as a conflict and does not change it back. Give one policy a higher priority, keep each setting in one policy, or make sure the two never reach the same PCs.' => 'İkisini de alan bir bilgisayarda önceliği yüksek olan ilke kazanır, diğeri o değere dokunmaz. Öncelikler eşitse en son uygulanan kazanır; oradaki sapma denetimi değeri çakışma olarak bildirir ve geri değiştirmez. Bir ilkeye daha yüksek öncelik verin, her ayarı tek bir ilkede tutun ya da ikisinin asla aynı bilgisayarlara ulaşmamasını sağlayın.',
    'This policy wins (priority # over #)' => 'Bu ilke kazanır (öncelik #, diğeri #)',
    'The other policy wins (priority # over #)' => 'Diğer ilke kazanır (öncelik #, bu ilke #)',
    '# left to a policy with a higher priority.' => '# ayar önceliği daha yüksek bir ilkeye bırakıldı.',
    'Same priority (#): no winner' => 'Aynı öncelik (#): kazanan yok',
    // Page help, handbook, changelog
    'Priority: when two DMS policies on one PC set the same registry value differently, the higher priority wins. Changing it sends the policy to its PCs again.' => 'Öncelik: bir bilgisayardaki iki DMS ilkesi aynı kayıt defteri değerini farklı ayarladığında yüksek öncelik kazanır. Değiştirmek ilkeyi bilgisayarlarına yeniden gönderir.',
    'Priority between DMS policies: the higher priority wins a conflicting value.' => 'DMS ilkeleri arasında öncelik: çakışan bir değerde yüksek öncelik kazanır.',
    '- Every DMS policy has a priority (0-1000, default 50, on the policy page). When two policies on one PC set the same registry value differently, the agent keeps the value of the higher priority: the other policy does not apply it and the drift check does not set it back. Equal priorities are still reported as a conflict. Changing the priority sends the policy to its PCs again.' => '- Her DMS ilkesinin bir önceliği vardır (0-1000, varsayılan 50, ilke sayfasında). Bir bilgisayardaki iki ilke aynı kayıt defteri değerini farklı ayarladığında ajan yüksek önceliğin değerini korur: diğer ilke onu uygulamaz ve sapma denetimi onu geri almaz. Eşit öncelikler yine çakışma olarak bildirilir. Önceliği değiştirmek ilkeyi bilgisayarlarına yeniden gönderir.',
    'Two DMS policies that set the same registry value differently: the one with the higher priority wins on the PC (the other one leaves the value alone, also during drift checks). With equal priorities the value is reported as a conflict and not set back.' => 'Aynı kayıt defteri değerini farklı ayarlayan iki DMS ilkesi: bilgisayarda önceliği yüksek olan kazanır (diğeri sapma denetimlerinde de değere dokunmaz). Öncelikler eşitse değer çakışma olarak bildirilir ve geri alınmaz.',
];
