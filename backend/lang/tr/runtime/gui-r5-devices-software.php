<?php

/*
 * Turkish texts for the devices, groups, jobs, policies, packages, catalog, updates, lockdown and configuration history pages
 * (GUI test round 5). Keys are the English text as rendered, whitespace collapsed, numbers as "#".
 */
return [
    // Placeholders of the policy forms (a textarea placeholder is translated in the view, an input placeholder by the page).
    'Short note about what this group is for.' => 'Bu grubun ne için olduğunu anlatan kısa not.',
    'e.g. #' => 'örn. #',
    'e.g. powershell.exe -NoProfile -Command "Stop-Computer -Force"' => 'örn. powershell.exe -NoProfile -Command "Stop-Computer -Force"',

    // Job and device statuses as words.
    'Received' => 'Alındı',
    'Job:' => 'Görev:',
    'Created:' => 'Oluşturuldu:',
    'Job succeeded' => 'Görev başarılı',
    'Job failed' => 'Görev başarısız',
    'Runs Failed' => 'Başarısız Çalıştırmalar',

    // Policy rule types, scopes and remove modes as words.
    'Registry' => 'Kayıt defteri',
    'Firewall' => 'Güvenlik duvarı',
    'DNS' => 'DNS',
    'Network adapter' => 'Ağ bağdaştırıcısı',
    'BitLocker' => 'BitLocker',
    'Local group' => 'Yerel grup',
    'Windows Update' => 'Windows Update',
    'Scheduled task' => 'Zamanlanmış görev',
    'Baseline profile' => 'Taban profili',
    'Reboot restore mode' => 'Yeniden başlatmada geri yükleme kipi',
    'Write filter (UWF)' => 'Yazma filtresi (UWF)',
    'Both' => 'Her ikisi',
    'Automatic' => 'Otomatik',
    'JSON rule' => 'JSON kuralı',
    'Applies:' => 'Uygulanır:',
    'Remove:' => 'Kaldırma:',
    'Remove mode: Automatic' => 'Kaldırma modu: otomatik',
    'Remove mode: JSON rule' => 'Kaldırma modu: JSON kuralı',

    // Job form and policy forms without raw keys.
    'Assign now and queue a policy job' => 'Şimdi ata ve ilke görevini kuyruğa al',
    'Queue policy jobs to current group members now' => 'İlke görevlerini grubun mevcut üyeleri için şimdi kuyruğa al',
    'Run command is off by default on agents.' => 'Komut çalıştırma ajanlarda varsayılan olarak kapalıdır.',
    'Run command is off by default on agents. A device runs it only after a signed agent policy enables it, and only for allowlisted script hashes.' => 'Komut çalıştırma ajanlarda varsayılan olarak kapalıdır. Bir cihaz bunu yalnızca imzalı bir ajan ilkesi etkinleştirdikten sonra ve yalnızca izin listesindeki betik karmaları için çalıştırır.',
    'Run As (Run command)' => 'Çalıştırma Bağlamı (Komut çalıştırma)',
    'Timeout Seconds (Run command)' => 'Zaman Aşımı Saniyesi (Komut çalıştırma)',
    'Reason (Run command)' => 'Gerekçe (Komut çalıştırma)',
];
