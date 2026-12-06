<?php

// Continuous enforcement (agent drift check reports on the device page) and scope-aware conflicts (GPO and DMS policies).
return [
    'On # PC(s) that get both' => 'Her ikisini de alan # bilgisayarda',
    'Not on the same PCs today' => 'Bugün aynı bilgisayarlarda değil',
    'User setting: depends on where the person\'s account is' => 'Kullanıcı ayarı: kişinin hesabının nerede olduğuna bağlı',
    'The domain could not be read to compare PCs' => 'Bilgisayarları karşılaştırmak için etki alanı okunamadı',
    'Another DMS policy sets the same registry value differently.' => 'Başka bir DMS ilkesi aynı kayıt defteri değerini farklı ayarlıyor.',
    'On a PC that gets both, the one applied last wins; the drift check there reports the value as a conflict and does not change it back. Keep each setting in one policy, or make sure the two never reach the same PCs.' => 'Her ikisini de alan bir bilgisayarda en son uygulanan kazanır; oradaki sapma denetimi değeri çakışma olarak bildirir ve geri değiştirmez. Her ayarı tek bir ilkede tutun ya da iki ilkenin hiçbir zaman aynı bilgisayarlara ulaşmamasını sağlayın.',
    'Drift check on the PC: # setting(s) set back, # still different, # in conflict with another policy.' => 'Bilgisayardaki sapma denetimi: # ayar geri alındı, # ayar hâlâ farklı, # ayar başka bir ilkeyle çakışıyor.',
    'The stored policy was refused:' => 'Saklanan ilke reddedildi:',
    ': this policy' => ': bu ilke',

    // Handbook and changelog
    'If a DMS policy and a GPO set the same registry value they overwrite each other. Both pages show a conflict warning, with how many PCs get both (a conflict on PCs the GPO does not reach is shown but not counted); keep each setting in one place. The policy page also warns when another DMS policy sets the same value differently. On a frozen PC a refresh lasts only until the next restart unless it runs in a maintenance window.' => 'Bir DMS ilkesi ve bir GPO aynı kayıt defteri değerini ayarlarsa birbirlerinin üzerine yazarlar. Her iki sayfa da her ikisini alan bilgisayar sayısıyla birlikte bir çakışma uyarısı gösterir (GPO\'nun ulaşmadığı bilgisayarlardaki bir çakışma gösterilir ama sayılmaz); her ayarı tek bir yerde tutun. İlke sayfası, başka bir DMS ilkesi aynı değeri farklı ayarladığında da uyarır. Dondurulmuş bir bilgisayarda yenileme, bakım penceresinde çalışmadıkça yalnızca bir sonraki yeniden başlatmaya kadar sürer.',
    'Policies stay applied: drift checks, per-user settings, real conflicts.' => 'İlkeler uygulanmış kalır: sapma denetimleri, kullanıcı başına ayarlar, gerçek çakışmalar.',
    '- Agent 1.9.0 checks the DMS policies it applied every 30 minutes. A setting someone changed back (registry, Windows Update, firewall, DNS, time, device control) is set again and reported; commands, scheduled tasks, UWF and other risky rules are never re-run. The device page shows what was set back, what is still different and what is in conflict.' => '- Ajan 1.9.0, uyguladığı DMS ilkelerini 30 dakikada bir denetler. Birinin geri değiştirdiği bir ayar (kayıt defteri, Windows Update, güvenlik duvarı, DNS, saat, aygıt denetimi) yeniden ayarlanır ve bildirilir; komutlar, zamanlanmış görevler, UWF ve diğer riskli kurallar hiçbir zaman yeniden çalıştırılmaz. Cihaz sayfası neyin geri alındığını, neyin hâlâ farklı olduğunu ve neyin çakıştığını gösterir.',
    '- Per-user registry settings (HKCU) now reach every signed-in person instead of the SYSTEM account; people who sign in later get them at the next check.' => '- Kullanıcı başına kayıt defteri ayarları (HKCU) artık SYSTEM hesabı yerine oturum açmış her kişiye ulaşır; sonradan oturum açanlar bunları bir sonraki denetimde alır.',
    '- Conflict warnings say whether a GPO and a DMS policy really reach the same PCs, and the policy page warns when two DMS policies set the same value differently. Such values are reported, never flipped back and forth.' => '- Çakışma uyarıları bir GPO ile bir DMS ilkesinin gerçekten aynı bilgisayarlara ulaşıp ulaşmadığını söyler; ilke sayfası iki DMS ilkesi aynı değeri farklı ayarladığında uyarır. Bu tür değerler bildirilir, hiçbir zaman ileri geri değiştirilmez.',
];
