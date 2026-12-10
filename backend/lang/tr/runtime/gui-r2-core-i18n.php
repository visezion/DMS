<?php

// GUI test round 2: messages that stayed English on Turkish pages (directory, network, backups, remote rules, schedules).
// A "#" is a number or, between double quotes, a name typed by the admin (put back unchanged, in order).
return [
    // Directory
    'The user name "#" is already in use.' => 'Kullanıcı adı "#" zaten kullanılıyor.',
    'The unit name is required, at most # characters, and cannot contain "#".' => 'Birim adı zorunludur, en çok # karakter olabilir ve "#" karakterini içeremez.',
    'The group name is required, at most # characters, and cannot contain "#".' => 'Grup adı zorunludur, en çok # karakter olabilir ve "#" karakterini içeremez.',
    'The computer name is required, at most # characters, and cannot contain "#".' => 'Bilgisayar adı zorunludur, en çok # karakter olabilir ve "#" karakterini içeremez.',
    'A group named "#" already exists.' => '"#" adlı bir grup zaten var.',
    'A computer named "#" already exists.' => '"#" adlı bir bilgisayar zaten var.',
    '"#" is not a valid email address.' => '"#" geçerli bir e-posta adresi değil.',
    'That device is already linked to the computer "#".' => 'Bu cihaz, "#" bilgisayarına zaten bağlı.',
    'Unknown rule comparison "#".' => 'Bilinmeyen kural karşılaştırması: "#".',

    // Network: switches and subnets
    'Network switch' => 'Ağ anahtarı',
    'Ports' => 'Bağlantı noktaları',
    'Poll now' => 'Şimdi yokla',
    'not read yet' => 'henüz okunmadı',
    'last read failed' => 'son okuma başarısız',
    'read # second ago' => '# saniye önce okundu',
    'read # seconds ago' => '# saniye önce okundu',
    'read # minute ago' => '# dakika önce okundu',
    'read # minutes ago' => '# dakika önce okundu',
    'read # hour ago' => '# saat önce okundu',
    'read # hours ago' => '# saat önce okundu',
    'read # day ago' => '# gün önce okundu',
    'read # days ago' => '# gün önce okundu',
    'read # week ago' => '# hafta önce okundu',
    'read # weeks ago' => '# hafta önce okundu',
    'read # month ago' => '# ay önce okundu',
    'read # months ago' => '# ay önce okundu',
    'No ports yet. Poll the switch.' => 'Henüz bağlantı noktası yok. Anahtarı yoklayın.',
    'Remove this switch and its port list?' => 'Bu anahtar ve bağlantı noktası listesi kaldırılsın mı?',
    'Switch removed.' => 'Anahtar kaldırıldı.',
    'Use the form #/#.' => 'Şu biçimi kullanın: #/#.',
    'Subnet #/# added.' => '#/# alt ağı eklendi.',

    // Remote access rules
    'Rule removed.' => 'Kural kaldırıldı.',

    // Backups
    'Backups are enabled but the last successful one is older than # hours (or there is none).' => 'Yedekleme açık ama son başarılı yedek # saatten eski (ya da hiç yedek yok).',
    'OK (structure)' => 'Tamam (yapı)',
    'FAILED' => 'BAŞARISIZ',
    'Checksum matches.' => 'Sağlama toplamı eşleşiyor.',
    'chunk(s), key' => 'parça, anahtar',
    'Manifest matches.' => 'Bildirim dosyası eşleşiyor.',

    // Maintenance schedules and blackouts: field names the way the form names them
    'duration_minutes must be an integer between # and #.' => 'Süre (dakika), # ile # arasında bir tam sayı olmalıdır.',

    // Imaging group images: no image yet
    'Create an image first.' => 'Önce bir imaj oluşturun.',
    'Open the image library' => 'İmaj kitaplığını aç',

    // Round 2 integration: helpdesk device/asset pickers, sign-out notice
    'No device' => 'Cihaz yok',
    'No asset' => 'Varlık yok',
    'You have been signed out.' => 'Oturumunuz kapatıldı.',
];
