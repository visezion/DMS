<?php

// Browser re-test round 9: print profile import errors, package/policy/job pages, group tabs, policy search, intelligence labels.
return [
    // Print profile import: each error names the value found in the file ("#" stands for the value).
    'The priority must be a whole number from # to # (the file has "#").' => 'Öncelik # ile # arasında bir tam sayı olmalıdır (dosyadaki değer: "#").',
    'The default printer mode must be none, set_once or always (the file has "#").' => 'Varsayılan yazıcı kipi none, set_once veya always olmalıdır (dosyadaki değer: "#").',
    'The PaperCut mode must be inherit, on or off (the file has "#").' => 'PaperCut kipi inherit, on veya off olmalıdır (dosyadaki değer: "#").',
    'Give the PaperCut server as a host name or IPv4 address and a port from # to # (the file has "#").' => 'PaperCut sunucusunu bir ana bilgisayar adı veya IPv4 adresi ve # ile # arasında bir bağlantı noktası olarak verin (dosyadaki değer: "#").',
    'The default printer of the profile is not one of the printers in the file ("#").' => 'Profilin varsayılan yazıcısı dosyadaki yazıcılardan biri değil ("#").',

    // PaperCut client page
    'The IP address is not valid. Use four numbers from 0 to 255 separated by dots.' => 'IP adresi geçerli değil. Noktalarla ayrılmış 0 ile 255 arasında dört sayı kullanın.',

    // Policies page
    '# total' => '# toplam',
    '# of # shown' => '# / # gösteriliyor',
    'No policies match this search.' => 'Bu aramayla eşleşen ilke yok.',

    // Policy detail page
    'Publish Version' => 'Sürümü yayınla',
    'Save Version Changes' => 'Sürüm değişikliklerini kaydet',
    'Version Status' => 'Sürüm durumu',
    'custom JSON / command' => 'özel JSON / komut',

    // Jobs page
    'apply_policy sends the rules of the payload straight to the devices. Prefer assigning a policy version.' => 'apply_policy, yükteki kuralları doğrudan cihazlara gönderir. Bunun yerine bir ilke sürümü atamayı tercih edin.',

    // Device page, package page, flash messages
    'Open package' => 'Paketi aç',
    'Uninstall' => 'Kaldır',
    'The policy assignment was removed before the device received this job.' => 'İlke ataması, cihaz bu işi almadan önce kaldırıldı.',
    'Agent policy saved and sent as a signed agent policy to # device(s).' => 'Ajan ilkesi kaydedildi ve # cihaza imzalı ajan ilkesi olarak gönderildi.',
    'e.g. {"extract_to":"C:\\\\Apps\\\\MyApp","clean_target":false,"strip_top_level":true,"post_install_command":"powershell -File C:\\\\Apps\\\\MyApp\\\\post.ps1"}' => 'örn. {"extract_to":"C:\\\\Apps\\\\MyApp","clean_target":false,"strip_top_level":true,"post_install_command":"powershell -File C:\\\\Apps\\\\MyApp\\\\post.ps1"}',
    'e.g. {"remove_path":"C:\\\\Apps\\\\MyApp"} or {"command":"cmd /c rmdir /s /q C:\\\\Apps\\\\MyApp"}' => 'örn. {"remove_path":"C:\\\\Apps\\\\MyApp"} veya {"command":"cmd /c rmdir /s /q C:\\\\Apps\\\\MyApp"}',
    'e.g. {"product_code":"{GUID}"} or {"command":"C:\\\\Apps\\\\MyApp\\\\uninstall.exe /S"}' => 'örn. {"product_code":"{GUID}"} veya {"command":"C:\\\\Apps\\\\MyApp\\\\uninstall.exe /S"}',
    'Send again to all members' => 'Tüm üyelere yeniden gönder',
    'Send again to this device' => 'Bu cihaza yeniden gönder',
    'Sent to agents as a signed agent policy job. Agents start with' => 'Ajanlara imzalı bir ajan ilkesi görevi olarak gönderilir. Ajanlar şu değerle başlar:',
    'Sent to agents as a signed agent policy job. Agents start with off and only download from this server; nothing here is active on a device until the job has been delivered and applied (see the job list). Package signatures' => 'Ajanlara imzalı bir ajan ilkesi görevi olarak gönderilir. Ajanlar kapalı başlar ve yalnızca bu sunucudan indirir; görev teslim edilip uygulanana kadar buradaki hiçbir şey cihazda etkin olmaz (görev listesine bakın). Paket imzaları',
];
