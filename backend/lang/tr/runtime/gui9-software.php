<?php

// GUI test round 9: software packages, catalog, policies, updates, software usage, imaging, automation.
return [
    // Updates: schedule a run, overview and list.
    'The ring you picked has no PCs yet, so there is nobody to patch.' => 'Seçtiğiniz halkada henüz PC yok, bu yüzden yama uygulanacak kimse yok.',
    'The group you picked has no PCs yet, so there is nobody to patch.' => 'Seçtiğiniz grupta henüz PC yok, bu yüzden yama uygulanacak kimse yok.',
    '# PC is waiting for a restart.' => '# PC yeniden başlatılmayı bekliyor.',
    '# PCs are waiting for a restart.' => '# PC yeniden başlatılmayı bekliyor.',
    'Suggestions only. Nothing is approved or run until a person does it.' => 'Yalnızca öneriler. Bir kişi yapana kadar hiçbir şey onaylanmaz veya çalıştırılmaz.',
    'is rated critical and missing on # PC.' => 'kritik olarak derecelendirilmiş ve # PC\'de eksik.',
    'is rated critical and missing on # PCs.' => 'kritik olarak derecelendirilmiş ve # PC\'de eksik.',
    'Suggestion: approve it for the pilot ring first.' => 'Öneri: önce pilot halka için onaylayın.',
    'awaiting approval' => 'onay bekliyor',
    'needs attention' => 'ilgilenmeniz gerekiyor',
    'can request reboot' => 'yeniden başlatma isteyebilir',
    'can request a restart' => 'yeniden başlatma isteyebilir',
    'never restarts' => 'hiç yeniden başlatmaz',
    'always restarts' => 'her zaman yeniden başlatır',
    'important' => 'önemli',
    'Nothing is waiting for a decision' => 'Karar bekleyen bir şey yok',
    'Every update that PCs are missing has been approved or declined.' => 'PC\'lerde eksik olan her güncelleme onaylandı veya reddedildi.',
    'No approved updates are missing' => 'Eksik onaylı güncelleme yok',
    'No PC is missing an update that you approved.' => 'Hiçbir PC\'de onayladığınız bir güncelleme eksik değil.',
    'No declined updates are missing' => 'Eksik reddedilmiş güncelleme yok',
    'No PC is missing an update that you declined.' => 'Hiçbir PC\'de reddettiğiniz bir güncelleme eksik değil.',

    // Imaging.
    'not used' => 'kullanılmıyor',
    'wipes without asking when there is one disk' => 'tek disk varsa sormadan siler',

    // Policy categories and the preset catalog.
    'Policy category deleted. Its policies and presets moved to the replacement category.' => 'İlke kategorisi silindi. İlkeleri ve hazır ayarları yerine seçilen kategoriye taşındı.',
    'Same as the rule type' => 'Kural türüyle aynı',
    'e.g. Disable USB Write' => 'örn. USB yazmayı kapat',
    'e.g. USB Storage Lockdown' => 'örn. USB depolama kilidi',
    'e.g. usb-storage-lockdown' => 'örn. usb-storage-lockdown',
    'e.g. security/device_control' => 'örn. security/device_control',
    'e.g. Short note for admins using this preset' => 'örn. Bu hazır ayarı kullanan yöneticiler için kısa not',

    // Software usage.
    'No saving possible' => 'Tasarruf mümkün değil',

    // Automation: the action reference of the new workflow page.
    'write' => 'yazma',
    'Params: check (protection_state|online|patch_clean), expect (for protection_state), within_minutes (online), timeout_minutes (default 30), device_ids.' => 'Parametreler: check (protection_state|online|patch_clean), expect (protection_state için), within_minutes (online), timeout_minutes (varsayılan 30), device_ids.',
    'Params: hours (1 to 8760), group_id (optional), limit (default 25). Replaces the run\'s device list; nothing found ends the run early.' => 'Parametreler: hours (1 ile 8760 arası), group_id (isteğe bağlı), limit (varsayılan 25). Çalıştırmanın cihaz listesinin yerine geçer; hiçbir şey bulunmazsa çalıştırma erken biter.',
    'Runs the "diagnostics" protection command on the run\'s devices. Params: params (the action\'s own parameters), reason, expires_in_minutes, device_ids.' => 'Çalıştırmanın cihazlarında "diagnostics" koruma komutunu çalıştırır. Parametreler: params (eylemin kendi parametreleri), reason, expires_in_minutes, device_ids.',
    'Runs the "discard_maintenance" protection command on the run\'s devices. Params: params (the action\'s own parameters), reason, expires_in_minutes, device_ids.' => 'Çalıştırmanın cihazlarında "discard_maintenance" koruma komutunu çalıştırır. Parametreler: params (eylemin kendi parametreleri), reason, expires_in_minutes, device_ids.',
    'Runs the "maintenance" protection command on the run\'s devices. Params: params (the action\'s own parameters), reason, expires_in_minutes, device_ids.' => 'Çalıştırmanın cihazlarında "maintenance" koruma komutunu çalıştırır. Parametreler: params (eylemin kendi parametreleri), reason, expires_in_minutes, device_ids.',
    'Runs the "power" protection command on the run\'s devices. Params: params (the action\'s own parameters), reason, expires_in_minutes, device_ids.' => 'Çalıştırmanın cihazlarında "power" koruma komutunu çalıştırır. Parametreler: params (eylemin kendi parametreleri), reason, expires_in_minutes, device_ids.',
    'Runs the "set_mode" protection command on the run\'s devices. Params: params (the action\'s own parameters), reason, expires_in_minutes, device_ids.' => 'Çalıştırmanın cihazlarında "set_mode" koruma komutunu çalıştırır. Parametreler: params (eylemin kendi parametreleri), reason, expires_in_minutes, device_ids.',
    'Runs the "status" protection command on the run\'s devices. Params: params (the action\'s own parameters), reason, expires_in_minutes, device_ids.' => 'Çalıştırmanın cihazlarında "status" koruma komutunu çalıştırır. Parametreler: params (eylemin kendi parametreleri), reason, expires_in_minutes, device_ids.',
    'Params: ticket_id, note.' => 'Parametreler: ticket_id, note.',
    'Params: ticket_id, priority (default critical), note.' => 'Parametreler: ticket_id, priority (varsayılan critical), note.',
    'Params: minutes (1 to 1440). The run sleeps, it does not block a worker.' => 'Parametreler: minutes (1 ile 1440 arası). Çalıştırma uyur, bir işçiyi engellemez.',
    '# PC affected' => '# PC etkileniyor',
    '# PCs affected' => '# PC etkileniyor',
    '# PC has not been scanned yet and is not counted as up to date.' => '# PC henüz taranmadı ve güncel olarak sayılmıyor.',
    '# PCs have not been scanned yet and are not counted as up to date.' => '# PC henüz taranmadı ve güncel olarak sayılmıyor.',
    'missing on # PC' => '# PC\'de eksik',
    'missing on # PCs' => '# PC\'de eksik',
];
