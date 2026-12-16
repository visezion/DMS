<?php

// GUI test round 4, infrastructure group: help text names permissions by label, imaging messages, asset retire confirmation.
// Keys are the English text as rendered (whitespace collapsed); a "#" stands for a number that is put back in order.
return [
    // ---- Imaging ----
    '"#" image created. Now add its first version.' => '"#" imajı oluşturuldu. İlk sürümünü şimdi ekleyin.',
    'Seal this PC' => 'Bu PC\'yi mühürle',

    // ---- Assets ----
    'Retire or dispose of this asset? It leaves active use and the change is recorded in its history.' => 'Bu varlık kullanımdan kaldırılsın veya elden çıkarılsın mı? Varlık etkin kullanımdan çıkar ve değişiklik geçmişine kaydedilir.',
    'Only people with the Manage assets permission can change thresholds.' => 'Eşikleri yalnızca "Varlıkları yönet" iznine sahip kişiler değiştirebilir.',

    // ---- Help text: permissions by label ----
    'The tabs at the top open Hardware inventory, Software inventory and Client management. Users with the View assets permission also see Asset register, Software licenses, Replacement planning and Reports.' => 'Üstteki sekmeler Donanım envanterini, Yazılım envanterini ve İstemci yönetimini açar. "Varlıkları görüntüle" iznine sahip kullanıcılar ayrıca Varlık kaydını, Yazılım lisanslarını, Yenileme planlamasını ve Raporları görür.',
    'Asset register card (only with the View assets permission): total assets, how many are managed from inventory and how many are unmanaged.' => 'Varlık kaydı kartı (yalnızca "Varlıkları görüntüle" izniyle): toplam varlık sayısı, kaçının envanterden yönetildiği ve kaçının yönetilmediği.',
    'This page needs the View devices permission. It only reads data; nothing here changes a device.' => 'Bu sayfa "Cihazları görüntüle" iznini gerektirir. Yalnızca veri okur; burada hiçbir şey bir cihazı değiştirmez.',
    'Needs the View devices permission. The page is read-only.' => '"Cihazları görüntüle" izni gerekir. Sayfa salt okunurdur.',
    'Needs the View devices permission.' => '"Cihazları görüntüle" izni gerekir.',
    'Add asset and Import CSV (only with the Manage assets permission): add equipment by hand, or load many rows from a file.' => 'Varlık ekle ve CSV içe aktar (yalnızca "Varlıkları yönet" izniyle): ekipmanı elle ekleyin veya bir dosyadan çok sayıda satır yükleyin.',
    'Sync from inventory (only with the Manage assets permission): creates an asset for every enrolled device that has none yet.' => 'Envanterden eşitle (yalnızca "Varlıkları yönet" izniyle): henüz varlığı olmayan her kayıtlı cihaz için bir varlık oluşturur.',
    'Viewing, export and labels need the View assets permission. Adding, editing, import and sync need the Manage assets permission.' => 'Görüntüleme, dışa aktarma ve etiketler için "Varlıkları görüntüle" izni gerekir. Ekleme, düzenleme, içe aktarma ve eşitleme için "Varlıkları yönet" izni gerekir.',
    'Needs the Manage assets permission.' => '"Varlıkları yönet" izni gerekir.',
    'Edit (only with the Manage assets permission): opens the edit form.' => 'Düzenle (yalnızca "Varlıkları yönet" izniyle): düzenleme formunu açar.',
    'Record repair or maintenance (Manage assets permission): choose Repair, Maintenance or Note, an outcome and a summary, then Add to history. "Repair started" sets the status to In repair; "Repair completed" puts it back in service.' => 'Onarım veya bakım kaydı (Varlıkları yönet izni): Onarım, Bakım veya Not, bir sonuç ve bir özet seçin, ardından Geçmişe ekle\'ye basın. "Onarım başladı" durumu Onarımda yapar; "Onarım tamamlandı" varlığı yeniden kullanıma alır.',
    'Retire (Manage assets permission): mark the asset Retired (kept) or Disposed, with an optional disposal method and note. It is hidden once the asset is retired or disposed.' => 'Kullanımdan kaldır (Varlıkları yönet izni): varlığı Kullanımdan kaldırıldı (saklanır) veya Elden çıkarıldı olarak işaretleyin; isteğe bağlı bir elden çıkarma yöntemi ve notla. Varlık kullanımdan kaldırıldıktan veya elden çıkarıldıktan sonra gizlenir.',
    'Seeing this needs the View assets permission; changes need the Manage assets permission.' => 'Bunu görmek için "Varlıkları görüntüle" izni, değiştirmek için "Varlıkları yönet" izni gerekir.',
    'Add a license (Manage assets permission): name, publisher, a text that the installed title must contain, seats, expiry, supplier, key, cost and invoice reference.' => 'Lisans ekleyin (Varlıkları yönet izni): ad, yayıncı, kurulu başlığın içermesi gereken bir metin, kullanıcı sayısı, bitiş tarihi, tedarikçi, anahtar, maliyet ve fatura referansı.',
    'Viewing needs the View assets permission. Adding, editing and deleting need the Manage assets permission.' => 'Görüntülemek için "Varlıkları görüntüle" izni gerekir. Ekleme, düzenleme ve silme için "Varlıkları yönet" izni gerekir.',
    'Save thresholds stores the rules. Without the Manage assets permission the form is replaced by a note.' => 'Eşikleri kaydet, kuralları saklar. "Varlıkları yönet" izni olmadan form yerine bir not gösterilir.',
    'Viewing needs the View assets permission. Changing thresholds needs the Manage assets permission.' => 'Görüntülemek için "Varlıkları görüntüle" izni gerekir. Eşikleri değiştirmek için "Varlıkları yönet" izni gerekir.',
    'Needs the View assets permission.' => '"Varlıkları görüntüle" izni gerekir.',

    // ---- Help text: classrooms ----
    'The tabs open Bookings, Rooms and PCs, Room profiles and Usage (these need the View rooms or Manage rooms permission).' => 'Sekmeler Rezervasyonları, Odalar ve PC’leri, Oda profillerini ve Kullanımı açar (bunlar için "Odaları görüntüle" veya "Odaları yönet" izni gerekir).',
    'Permissions: View rooms to look, Host sessions in a room to operate a room during your own session, Manage rooms for everything.' => 'İzinler: bakmak için "Odaları görüntüle", kendi oturumunuz sırasında bir odayı yönetmek için "Odada oturum yönet", her şey için "Odaları yönet".',
    'Users without control rights see "You can look at this room but not control it". Hosts can control only while their own session runs; the Manage rooms permission can control any room at any time.' => 'Denetim hakkı olmayan kullanıcılar "Bu odaya bakabilirsiniz ama denetleyemezsiniz" iletisini görür. Sorumlular yalnızca kendi oturumları sürerken denetleyebilir; "Odaları yönet" izni olan kullanıcı her odayı her zaman denetleyebilir.',
    'Edit a room (Manage rooms permission): name, building, site, seats, notes, and Save room.' => 'Bir odayı düzenleyin (Odaları yönet izni): ad, bina, yerleşke, koltuklar, notlar ve Odayı kaydet.',
    'Without the Manage rooms permission you only see the PC count and the building and site.' => '"Odaları yönet" izni olmadan yalnızca PC sayısını, binayı ve yerleşkeyi görürsünüz.',
    'Changing rooms needs the Manage rooms permission. Viewing needs the View rooms or Manage rooms permission.' => 'Odaları değiştirmek için "Odaları yönet" izni gerekir. Görüntülemek için "Odaları görüntüle" veya "Odaları yönet" izni gerekir.',
    'Edit a profile (Manage rooms permission): name, description, website limit, program limit, end-of-session action, check interval and options. Save profile stores it.' => 'Bir profili düzenleyin (Odaları yönet izni): ad, açıklama, web sitesi sınırı, program sınırı, oturum sonu eylemi, denetim aralığı ve seçenekler. Profili kaydet, onu saklar.',
    'Add a session (Manage rooms permission): title, session code, room, room profile, host, participant group, start time, length (# to # minutes) and repeat (once, every day, every week, with an end date).' => 'Oturum ekleyin (Odaları yönet izni): başlık, oturum kodu, oda, oda profili, sorumlu, katılımcı grubu, başlangıç saati, süre (# - # dakika) ve tekrar (bir kez, her gün, her hafta, bitiş tarihiyle).',
    'Adding, canceling and ending sessions needs the Manage rooms permission. Viewing needs the View rooms permission.' => 'Oturum eklemek, iptal etmek ve sonlandırmak için "Odaları yönet" izni gerekir. Görüntülemek için "Odaları görüntüle" izni gerekir.',
    'Needs the View rooms or Manage rooms permission.' => '"Odaları görüntüle" veya "Odaları yönet" izni gerekir.',
];
