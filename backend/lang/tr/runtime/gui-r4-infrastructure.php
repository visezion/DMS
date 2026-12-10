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
    'The tabs at the top open Hardware inventory, Software inventory and Client management. Users with the View assets permission also see Asset register, Software licences, Replacement planning and Reports.' => 'Üstteki sekmeler Donanım envanterini, Yazılım envanterini ve İstemci yönetimini açar. "Varlıkları görüntüle" iznine sahip kullanıcılar ayrıca Varlık kaydını, Yazılım lisanslarını, Yenileme planlamasını ve Raporları görür.',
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
    'Add a licence (Manage assets permission): name, publisher, a text that the installed title must contain, seats, expiry, supplier, key, cost and invoice reference.' => 'Lisans ekleyin (Varlıkları yönet izni): ad, yayıncı, kurulu başlığın içermesi gereken bir metin, kullanıcı sayısı, bitiş tarihi, tedarikçi, anahtar, maliyet ve fatura referansı.',
    'Viewing needs the View assets permission. Adding, editing and deleting need the Manage assets permission.' => 'Görüntülemek için "Varlıkları görüntüle" izni gerekir. Ekleme, düzenleme ve silme için "Varlıkları yönet" izni gerekir.',
    'Save thresholds stores the rules. Without the Manage assets permission the form is replaced by a note.' => 'Eşikleri kaydet, kuralları saklar. "Varlıkları yönet" izni olmadan form yerine bir not gösterilir.',
    'Viewing needs the View assets permission. Changing thresholds needs the Manage assets permission.' => 'Görüntülemek için "Varlıkları görüntüle" izni gerekir. Eşikleri değiştirmek için "Varlıkları yönet" izni gerekir.',
    'Needs the View assets permission.' => '"Varlıkları görüntüle" izni gerekir.',

    // ---- Help text: classrooms ----
    'The tabs open Timetable, Rooms and PCs, Lab profiles and Usage (these need the View classrooms or Manage classrooms permission).' => 'Sekmeler Ders programını, Odalar ve PC\'leri, Laboratuvar profillerini ve Kullanımı açar (bunlar için "Sınıfları görüntüle" veya "Sınıfları yönet" izni gerekir).',
    'Permissions: View classrooms to look, Teach in a classroom to operate a room during your own class, Manage classrooms for everything.' => 'İzinler: bakmak için "Sınıfları görüntüle", kendi dersiniz sırasında bir odayı yönetmek için "Sınıfta ders ver", her şey için "Sınıfları yönet".',
    'Users without control rights see "You can look at this room but not control it". Lecturers can control only while their own class runs; the Manage classrooms permission can control any room at any time.' => 'Denetim hakkı olmayan kullanıcılar "Bu odaya bakabilirsiniz ama denetleyemezsiniz" iletisini görür. Öğretim görevlileri yalnızca kendi dersleri sürerken denetleyebilir; "Sınıfları yönet" izni olan kullanıcı her odayı her zaman denetleyebilir.',
    'Edit a room (Manage classrooms permission): name, building, site, seats, notes, and Save room.' => 'Bir odayı düzenleyin (Sınıfları yönet izni): ad, bina, yerleşke, koltuklar, notlar ve Odayı kaydet.',
    'Without the Manage classrooms permission you only see the PC count and the building and site.' => '"Sınıfları yönet" izni olmadan yalnızca PC sayısını, binayı ve yerleşkeyi görürsünüz.',
    'Changing rooms needs the Manage classrooms permission. Viewing needs the View classrooms or Manage classrooms permission.' => 'Odaları değiştirmek için "Sınıfları yönet" izni gerekir. Görüntülemek için "Sınıfları görüntüle" veya "Sınıfları yönet" izni gerekir.',
    'Edit a profile (Manage classrooms permission): name, description, website limit, program limit, end-of-class action, check interval and options. Save profile stores it.' => 'Bir profili düzenleyin (Sınıfları yönet izni): ad, açıklama, web sitesi sınırı, program sınırı, ders sonu eylemi, denetim aralığı ve seçenekler. Profili kaydet, onu saklar.',
    'Add a class (Manage classrooms permission): title, course code, room, lab profile, lecturer, student group, start time, length (# to # minutes) and repeat (once, every day, every week, with an end date).' => 'Ders ekleyin (Sınıfları yönet izni): başlık, ders kodu, oda, laboratuvar profili, öğretim görevlisi, öğrenci grubu, başlangıç saati, süre (# - # dakika) ve tekrar (bir kez, her gün, her hafta, bitiş tarihiyle).',
    'Adding, cancelling and ending classes needs the Manage classrooms permission. Viewing needs the View classrooms permission.' => 'Ders eklemek, iptal etmek ve sonlandırmak için "Sınıfları yönet" izni gerekir. Görüntülemek için "Sınıfları görüntüle" izni gerekir.',
    'Needs the View classrooms or Manage classrooms permission.' => '"Sınıfları görüntüle" veya "Sınıfları yönet" izni gerekir.',
];
