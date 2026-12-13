<?php

// GUI test round 6, backups / relays / sealed agent. Keys are the English text as rendered.
return [
    'Set a backup passphrase first' => 'Önce bir yedek parolası belirleyin',
    'Set a backup passphrase first (Encryption key below): backups are never written unencrypted.' => 'Önce bir yedek parolası belirleyin (aşağıdaki Şifreleme anahtarı): yedekler hiçbir zaman şifrelenmeden yazılmaz.',
    'No backup passphrase is set. Set a backup passphrase first: backups are never written unencrypted.' => 'Yedek parolası belirlenmemiş. Önce bir yedek parolası belirleyin: yedekler hiçbir zaman şifrelenmeden yazılmaz.',
    'No backup passphrase is set yet. Backups are never written unencrypted, so set a passphrase below first.' => 'Henüz bir yedek parolası belirlenmedi. Yedekler hiçbir zaman şifrelenmeden yazılmaz; önce aşağıdan bir parola belirleyin.',
    'Backup failed.' => 'Yedekleme başarısız oldu.',
    'Stored encrypted; delivered sealed to each PC. After an error the names are kept but the values must be typed again.' => 'Şifrelenmiş olarak saklanır; her PC\'ye mühürlü iletilir. Hatadan sonra adlar korunur, ancak değerler yeniden yazılmalıdır.',
    'The address devices use must start with https:// and name a server, for example https://relay.branch.example.org.' => 'Cihazların kullandığı adres https:// ile başlamalı ve bir sunucu adı içermelidir; örneğin https://relay.branch.example.org.',
    'Only a revoked relay can be removed. Revoke it first.' => 'Yalnızca iptal edilmiş bir aktarıcı kaldırılabilir. Önce iptal edin.',
    'Relay removed. Its id can be registered again.' => 'Aktarıcı kaldırıldı. Kimliği yeniden kaydedilebilir.',
    'Remove this revoked relay from the list? Its id can then be registered again.' => 'Bu iptal edilmiş aktarıcı listeden kaldırılsın mı? Kimliği daha sonra yeniden kaydedilebilir.',
    'storage credential name' => 'depolama kimlik bilgisi adı',
    'storage credential value' => 'depolama kimlik bilgisi değeri',
    'path of restic.exe' => 'restic.exe yolu',
    'folders to back up' => 'yedeklenecek klasörler',
    'applies to' => 'uygulandığı yer',
    'DMS cannot use this restic repository. Start it with s3:, b2:, azure:, gs:, swift:, rest:, rclone: or sftp:, or give a network share or a folder path.' => 'DMS bu restic deposunu kullanamaz. s3:, b2:, azure:, gs:, swift:, rest:, rclone: veya sftp: ile başlatın ya da bir ağ paylaşımı veya klasör yolu girin.',
    'Back up now stays disabled until a backup passphrase is set. Revoked branch relays can be removed from the Branch relays page, which frees their id; relay addresses must start with https://.' => 'Bir yedek parolası belirlenene kadar Şimdi yedekle düğmesi devre dışı kalır. İptal edilmiş şube aktarıcıları Şube aktarıcıları sayfasından kaldırılabilir ve kimlikleri serbest kalır; aktarıcı adresleri https:// ile başlamalıdır.',
    ') from this server, your off-server copy, or the Download button in the table above, and keep your secret key or passphrase ready.' => ') bu sunucudan, sunucu dışı kopyanızdan veya yukarıdaki tablodaki İndir düğmesinden alın ve gizli anahtarınızı veya parolanızı hazır tutun.',
];
