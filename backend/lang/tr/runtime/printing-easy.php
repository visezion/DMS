<?php

// Printing made easy: paste a printer address, give many printers to a group at once, queue names in the printer form, why a print server cannot import queues.
return [
    // Printers page: add by address
    'Paste a printer address' => 'Yazıcı adresi yapıştırın',
    'The fastest way to add a printer: paste the address you copied from the print server or a PC. DMS works out the rest.' => 'Yazıcı eklemenin en hızlı yolu: yazdırma sunucusundan veya bir PC\'den kopyaladığınız adresi yapıştırın. Gerisini DMS çözer.',
    'Examples: http://print.example.org:631/printers/lab1, ipps://print.example.org/printers/lab1 or \\\\print.example.org\\lab1 (the print server must be connected in DMS first).' => 'Örnekler: http://print.example.org:631/printers/lab1, ipps://print.example.org/printers/lab1 veya \\\\print.example.org\\lab1 (yazdırma sunucusu önce DMS\'ye bağlanmış olmalıdır).',
    'Printer "#" is ready. Choose who gets it below.' => '"#" yazıcısı hazır. Kimin alacağını aşağıdan seçin.',
    // Printers page: give to a group
    'Give the ticked printers to a group' => 'İşaretli yazıcıları bir gruba verin',
    'No groups yet. Create a group first, then give printers to all its PCs at once.' => 'Henüz grup yok. Önce bir grup oluşturun, sonra yazıcıları tüm PC\'lerine bir kerede verin.',
    'Your password (only for groups of more than # PCs)' => 'Parolanız (yalnızca # PC\'den büyük gruplar için)',
    'Give to group' => 'Gruba ver',
    'ticked' => 'işaretli',
    'Select this printer' => 'Bu yazıcıyı seç',
    'Select this queue' => 'Bu kuyruğu seç',
    'ipp://printer.example.org/ipp/print or socket://printer.example.org:9100' => 'ipp://printer.example.org/ipp/print veya socket://printer.example.org:9100',
    'lab1-laser' => 'lab1-laser',
    'Select all' => 'Tümünü seç',
    'and # more' => 've # tane daha',
    'Tick at least one printer first.' => 'Önce en az bir yazıcı işaretleyin.',
    'Choose a group.' => 'Bir grup seçin.',
    'This reaches more than # PCs. Type your password to confirm.' => 'Bu, # PC\'den fazlasına ulaşır. Onaylamak için parolanızı yazın.',
    '# printer(s) given to "#". PCs that are on get them at their next check-in.' => '# yazıcı "#" grubuna verildi. Açık PC\'ler bunları bir sonraki yoklamada alır.',
    '# printer(s) given to "#". # skipped: the group already gets them. PCs that are on get them at their next check-in.' => '# yazıcı "#" grubuna verildi. # atlandı: grup bunları zaten alıyor. Açık PC\'ler bunları bir sonraki yoklamada alır.',
    // Import queues
    'Give the new printers to this group (optional)' => 'Yeni yazıcıları bu gruba verin (isteğe bağlı)',
    '# printer(s) added from the print server. Choose who gets them: tick them and use the Give to group button.' => 'Yazdırma sunucusundan # yazıcı eklendi. Kimin alacağını seçin: işaretleyin ve Gruba ver düğmesini kullanın.',
    '# printer(s) added from the print server (# skipped). Choose who gets them: tick them and use the Give to group button.' => 'Yazdırma sunucusundan # yazıcı eklendi (# atlandı). Kimin alacağını seçin: işaretleyin ve Gruba ver düğmesini kullanın.',
    '# printer(s) added and given to "#". PCs that are on get them at their next check-in.' => '# yazıcı eklendi ve "#" grubuna verildi. Açık PC\'ler bunları bir sonraki yoklamada alır.',
    '# printer(s) added and given to "#" (# skipped). PCs that are on get them at their next check-in.' => '# yazıcı eklendi ve "#" grubuna verildi (# atlandı). Açık PC\'ler bunları bir sonraki yoklamada alır.',
    // Printer form
    'The name of the queue on the CUPS server, for example lab1. Only used when a CUPS print server is chosen.' => 'CUPS sunucusundaki kuyruğun adı, örneğin lab1. Yalnızca bir CUPS yazdırma sunucusu seçildiğinde kullanılır.',
    'The name the print server shares the printer as (the part after the server name in the shared address).' => 'Yazdırma sunucusunun yazıcıyı paylaştığı ad (paylaşım adresinde sunucu adından sonraki kısım).',
    'Load queue names' => 'Kuyruk adlarını yükle',
    'DMS can read the queue names from this print server. You can still type any name.' => 'DMS bu yazdırma sunucusundan kuyruk adlarını okuyabilir. Yine de istediğiniz adı yazabilirsiniz.',
    'Queue names loaded. Pick one or type your own.' => 'Kuyruk adları yüklendi. Birini seçin ya da kendiniz yazın.',
    'DMS could not read the queues.' => 'DMS kuyrukları okuyamadı.',
    'DMS cannot list the queues of this print server. Turn on SSH in the server settings first.' => 'DMS bu yazdırma sunucusunun kuyruklarını listeleyemez. Önce sunucu ayarlarında SSH\'yi açın.',
    // Print servers: why queues can or cannot be imported
    'Can DMS import queues?' => 'DMS kuyrukları içe aktarabilir mi?',
    'Can import queues' => 'Kuyrukları içe aktarabilir',
    'Windows print server: DMS lists its shared printers below' => 'Windows yazdırma sunucusu: DMS paylaşılan yazıcılarını aşağıda listeler',
    'Waiting for the host key.' => 'Ana makine anahtarı bekleniyor.',
    'Confirm the host key' => 'Ana makine anahtarını onaylayın',
    'SSH is off.' => 'SSH kapalı.',
    'Turn on SSH in the server settings' => 'Sunucu ayarlarında SSH\'yi açın',
    'No print server can import queues yet. Follow the fix next to the server, use "Prepare a new print server" below, or turn on "Manage queues over SSH" in the print server settings.' => 'Henüz kuyruk içe aktarabilen bir yazdırma sunucusu yok. Sunucunun yanındaki çözümü izleyin, aşağıdaki "Yeni bir yazdırma sunucusu hazırla" bölümünü kullanın veya yazdırma sunucusu ayarlarında "Kuyrukları SSH ile yönet"i açın.',
];
