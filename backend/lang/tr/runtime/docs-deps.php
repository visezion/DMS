<?php

// Documentation page changelog: server library security updates and phpseclib 4.
return [
    'Security updates of the server libraries; SSH library phpseclib 4.' => 'Sunucu kitaplıklarının güvenlik güncellemeleri; SSH kitaplığı phpseclib 4.',
    '- Updated the PHP and JavaScript libraries the dashboard uses (Symfony, Guzzle, CommonMark, axios, vite and others) to their current fixed versions.' => '- Panonun kullandığı PHP ve JavaScript kitaplıkları (Symfony, Guzzle, CommonMark, axios, vite ve diğerleri) güncel, düzeltilmiş sürümlerine yükseltildi.',
    '- The SSH and SFTP connection to the domain controller (Group Policy) and the SFTP backup target now use phpseclib 4. Checked against a Samba domain controller: host key pinning, samba-tool runs, SFTP upload, list and delete.' => '- Etki alanı denetleyicisine giden SSH ve SFTP bağlantısı (Grup İlkesi) ve SFTP yedekleme hedefi artık phpseclib 4 kullanıyor. Bir Samba etki alanı denetleyicisinde denendi: ana bilgisayar anahtarı sabitleme, samba-tool çalıştırma, SFTP ile yükleme, listeleme ve silme.',
    '- If samba-tool runs longer than the set time limit, DMS reports it as failed and still removes its private working folder on the host.' => '- samba-tool belirlenen süre sınırından uzun çalışırsa DMS bunu başarısız olarak bildirir ve ana bilgisayardaki özel çalışma klasörünü yine de kaldırır.',
];
