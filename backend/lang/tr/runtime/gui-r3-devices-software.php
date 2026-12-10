<?php

/*
 * Turkish texts for the devices, groups, jobs, policies, packages, catalog, updates, lockdown and configuration history pages
 * (GUI test round 3). Keys are the English text as rendered, whitespace collapsed, numbers as "#".
 */
return [
    // Job detail: run section.
    'Re-run This Run' => 'Bu Çalıştırmayı Yeniden Çalıştır',
    'Failure Diagnostics' => 'Hata Tanılama',
    'Rollback Attempted:' => 'Geri Alma Denendi:',
    'Rollback Exit Code:' => 'Geri Alma Çıkış Kodu:',
    'Rollback StdErr' => 'Geri Alma Hata Çıktısı',
    'Next Retry:' => 'Sonraki Deneme:',
    'Unknown Device' => 'Bilinmeyen Cihaz',
    'success' => 'başarılı',
    '# run' => '# çalıştırma',
    '# runs' => '# çalıştırma',

    // Updates: rings, flash messages and the ring type.
    'Broad' => 'Geniş',
    'Late' => 'Geç',
    'Saved ring "#".' => '"#" halkası kaydedildi.',

    // Home dashboard.
    'Active runs' => 'Etkin çalıştırmalar',

    // Lockdown policies.
    'Policy "#" created and sent to the PCs.' => '"#" ilkesi oluşturuldu ve PC\'lere gönderildi.',

    // Device detail.
    'No policy is assigned to this device directly. The policies it gets from its groups are listed under Policies On This Device.' => 'Bu cihaza doğrudan atanmış ilke yok. Cihazın gruplarından aldığı ilkeler "Bu cihazdaki ilkeler" bölümünde listelenir.',

    // Jobs: payload validation.
    'The payload is not valid JSON.' => 'Yük geçerli bir JSON değil.',
    'Enter the payload as JSON.' => 'Yükü JSON olarak girin.',
];
