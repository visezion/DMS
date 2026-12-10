<?php

// Printing: texts added or changed in the second GUI test round (refusal counts, device panel, group panel, PaperCut and SSH errors).
return [
    // Overview, checklist, refused list
    'Only the first # of # PCs are listed.' => 'Toplam #2 PC\'den yalnızca ilk #1 tanesi listelendi.',
    'Turn the connector on.' => 'Bağlayıcıyı açın.',
    'The PaperCut server does not answer yet. Refresh its status.' => 'PaperCut sunucusu henüz yanıt vermiyor. Durumunu yenileyin.',
    'Choose the PaperCut client package in Printing settings.' => 'Yazdırma ayarlarında PaperCut istemci paketini seçin.',
    'To finish:' => 'Tamamlamak için:',
    'PaperCut Print Deploy manages the printers, so DMS does not add or remove printers on PCs. This step does not apply.' => 'Yazıcıları PaperCut Print Deploy yönetir; bu yüzden DMS PC\'lere yazıcı eklemez ve kaldırmaz. Bu adım geçerli değildir.',
    'The last test failed:' => 'Son sınama başarısız oldu:',

    // Settings
    'The box below is ticked for you. Click Save to turn printing on.' => 'Aşağıdaki kutu sizin için işaretlendi. Yazdırmayı açmak için Kaydet\'e tıklayın.',
    'A PaperCut server is connected:' => 'Bir PaperCut sunucusu bağlı:',

    // Printers
    'Of these, # cannot get it yet because their agent is too old or they do not run Windows.' => 'Bunlardan # tanesi, ajanı çok eski olduğu veya Windows çalıştırmadığı için yazıcıyı henüz alamıyor.',
    'Delete this printer? It is removed from # PC(s) that have it.' => 'Bu yazıcı silinsin mi? Yazıcıyı taşıyan # PC\'den kaldırılır.',
    'Give the printer a name.' => 'Yazıcıya bir ad verin.',
    'This printer was already assigned there. Nothing changed.' => 'Bu yazıcı oraya zaten atanmıştı. Hiçbir şey değişmedi.',
    'Every group already gets this printer.' => 'Her grup bu yazıcıyı zaten alıyor.',
    'DMS cannot tell driver packages from other packages, so the list shows every package. Choose the one that installs your printer driver.' => 'DMS sürücü paketlerini diğer paketlerden ayıramaz; bu yüzden liste her paketi gösterir. Yazıcı sürücünüzü kuran paketi seçin.',
    'Add a printer yourself, or import the queues your print server already has.' => 'Kendiniz bir yazıcı ekleyin veya yazdırma sunucunuzda zaten bulunan kuyrukları içe aktarın.',

    // Group panel
    'Each printer reaches the PCs of this group. Assign printers on the printer\'s page.' => 'Her yazıcı bu grubun PC\'lerine ulaşır. Yazıcıları yazıcının kendi sayfasında atayın.',
    'PCs in this group:' => 'Bu gruptaki PC\'ler:',
    ', of which' => ', bunlardan',
    'cannot get printers yet (agent too old or not Windows).' => 'tanesi henüz yazıcı alamıyor (ajan çok eski veya Windows değil).',
    'Assign printers on the printer\'s page.' => 'Yazıcıları yazıcının kendi sayfasında atayın.',

    // Print servers
    'Waiting for the host key' => 'Ana makine anahtarı bekleniyor',
    'The SSH host key of the print server does not match the pinned fingerprint. Check it on the server before pinning it.' => 'Yazdırma sunucusunun SSH ana makine anahtarı sabitlenen parmak iziyle eşleşmiyor. Sabitlemeden önce sunucuda denetleyin.',
    'Pin the SSH host key fingerprint of the print server first, so DMS knows it talks to the right server.' => 'Önce yazdırma sunucusunun SSH ana makine anahtarı parmak izini sabitleyin; böylece DMS doğru sunucuyla konuştuğunu bilir.',
    'DMS could not reach the print server by SSH. Check the address, the SSH port and the firewall.' => 'DMS yazdırma sunucusuna SSH ile ulaşamadı. Adresi, SSH bağlantı noktasını ve güvenlik duvarını denetleyin.',
    'The SSH private key of the print server could not be read. Use an OpenSSH or PEM key.' => 'Yazdırma sunucusunun SSH özel anahtarı okunamadı. OpenSSH veya PEM biçiminde bir anahtar kullanın.',
    'The print server refused the SSH login. Check the SSH user and the key.' => 'Yazdırma sunucusu SSH girişini reddetti. SSH kullanıcısını ve anahtarı denetleyin.',
    'Set the SSH host and the SSH user of the print server.' => 'Yazdırma sunucusunun SSH ana makinesini ve SSH kullanıcısını belirleyin.',
    'DMS could not connect to the print server by SSH.' => 'DMS yazdırma sunucusuna SSH ile bağlanamadı.',
    'The print server did not answer in time.' => 'Yazdırma sunucusu zamanında yanıt vermedi.',

    // PaperCut errors
    'PaperCut did not answer in time. Check the address, the API port and the firewall.' => 'PaperCut zamanında yanıt vermedi. Adresi, API bağlantı noktasını ve güvenlik duvarını denetleyin.',
    'The PaperCut server name could not be found. Check the address.' => 'PaperCut sunucusunun adı bulunamadı. Adresi denetleyin.',
    'DMS could not connect to the PaperCut server. Check the address, the API port and the firewall.' => 'DMS PaperCut sunucusuna bağlanamadı. Adresi, API bağlantı noktasını ve güvenlik duvarını denetleyin.',
    'The certificate of the PaperCut server is not trusted. Paste the CA certificate that signed it, or check the address.' => 'PaperCut sunucusunun sertifikasına güvenilmiyor. Onu imzalayan CA sertifikasını yapıştırın veya adresi denetleyin.',
    'DMS could not reach the PaperCut server. Check the address, the API port and the firewall.' => 'DMS PaperCut sunucusuna ulaşamadı. Adresi, API bağlantı noktasını ve güvenlik duvarını denetleyin.',
    'PaperCut refused the XML-RPC token or the health key. Check them in the connector.' => 'PaperCut XML-RPC belirtecini veya sağlık anahtarını reddetti. Bağlayıcıda denetleyin.',
    'Nothing to send' => 'Gönderilecek bir şey yok',
];
