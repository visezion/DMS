<?php

// Printing: PaperCut connector (manifest texts, status and validation messages).
return [
    'PaperCut (print accounting, read only)' => 'PaperCut (yazdırma muhasebesi, salt okunur)',
    'Shows the status of your PaperCut server next to the DMS Printing pages and lets DMS point PCs at it. Read only: DMS never changes anything in PaperCut. You run PaperCut with your own licence; DMS ships no PaperCut files.' => 'PaperCut sunucunuzun durumunu DMS Yazdırma sayfalarının yanında gösterir ve DMS\'in bilgisayarları ona yönlendirmesini sağlar. Salt okunur: DMS PaperCut\'ta hiçbir şeyi değiştirmez. PaperCut\'ı kendi lisansınızla çalıştırırsınız; DMS hiçbir PaperCut dosyası içermez.',
    'PaperCut server address' => 'PaperCut sunucu adresi',
    'Must be a host name or IPv4 address (no https://, no port).' => 'Bir ana bilgisayar adı veya IPv4 adresi olmalıdır (https:// ve bağlantı noktası olmadan).',
    'papercut.example.org' => 'papercut.example.org',
    'Host name or IPv4 address of the PaperCut application server. No https:// and no port.' => 'PaperCut uygulama sunucusunun ana bilgisayar adı veya IPv4 adresi. https:// ve bağlantı noktası olmadan.',
    'Name PCs use (optional)' => 'Bilgisayarların kullandığı ad (isteğe bağlı)',
    'Must be a host name.' => 'Bir ana bilgisayar adı olmalıdır.',
    'The server name written into the PaperCut client config on PCs. Leave empty to use the address above.' => 'Bilgisayarlardaki PaperCut istemci yapılandırmasına yazılan sunucu adı. Yukarıdaki adresi kullanmak için boş bırakın.',
    'Client port' => 'İstemci bağlantı noktası',
    'The port PaperCut clients connect to (default 9191).' => 'PaperCut istemcilerinin bağlandığı bağlantı noktası (varsayılan 9191).',
    'API port (https)' => 'API bağlantı noktası (https)',
    'The https port of the PaperCut web interface and API (default 9192).' => 'PaperCut web arayüzünün ve API\'sinin https bağlantı noktası (varsayılan 9192).',
    'CA certificate (PEM, optional)' => 'CA sertifikası (PEM, isteğe bağlı)',
    'Only needed when the PaperCut server uses a certificate from your own CA. Paste the CA certificate (public part only).' => 'Yalnızca PaperCut sunucusu kendi CA\'nızdan bir sertifika kullanıyorsa gerekir. CA sertifikasını yapıştırın (yalnızca açık kısım).',
    'PaperCut is on a private network address' => 'PaperCut özel bir ağ adresinde',
    'I confirm my organisation has its own PaperCut licence' => 'Kuruluşumun kendi PaperCut lisansı olduğunu onaylıyorum',
    'DMS does not include or sell PaperCut. This must be ticked to save.' => 'DMS PaperCut içermez ve satmaz. Kaydetmek için bu kutunun işaretlenmesi gerekir.',
    'This must be confirmed.' => 'Bunun onaylanması gerekir.',
    'XML-RPC authentication token' => 'XML-RPC kimlik doğrulama belirteci',
    'The PaperCut "auth.webservices.auth-token" value. Stored encrypted, never shown again.' => 'PaperCut "auth.webservices.auth-token" değeri. Şifreli saklanır, bir daha gösterilmez.',
    'Health API key' => 'Sağlık API anahtarı',
    'The PaperCut health monitoring API key. Stored encrypted, never shown again.' => 'PaperCut sağlık izleme API anahtarı. Şifreli saklanır, bir daha gösterilmez.',
    'This organisation already has a PaperCut connection. Edit that one instead.' => 'Bu kuruluşun zaten bir PaperCut bağlantısı var. Onu düzenleyin.',
];
