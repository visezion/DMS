<?php

// Printing: texts of the CUPS and SMB print server connectors (manifest, health and test messages).
return [
    'CUPS print server' => 'CUPS yazdırma sunucusu',
    'A CUPS print server of your organization. DMS deploys its queues to PCs as IPP printers and, if you turn on SSH, can create and remove queues on it. You run CUPS yourself; DMS bundles nothing.' => 'Kurumunuzun CUPS yazdırma sunucusu. DMS kuyruklarını PC\'lere IPP yazıcısı olarak dağıtır; SSH\'yi açarsanız üzerinde kuyruk oluşturup kaldırabilir. CUPS\'i siz çalıştırırsınız; DMS hiçbir şey paketlemez.',
    'Print server address' => 'Yazdırma sunucusu adresi',
    'Host name or IPv4 address of the CUPS server, as the PCs reach it.' => 'CUPS sunucusunun, PC\'lerin ulaştığı şekliyle ana bilgisayar adı veya IPv4 adresi.',
    'print.example.org' => 'print.example.org',
    'IPP port' => 'IPP bağlantı noktası',
    'Use encrypted IPP (ipps)' => 'Şifreli IPP kullan (ipps)',
    'Leave on. PCs then print to ipps://. Turn off only for a CUPS server without a certificate.' => 'Açık bırakın. PC\'ler o zaman ipps:// adresine yazdırır. Yalnızca sertifikasız bir CUPS sunucusu için kapatın.',
    'CA certificate (optional)' => 'CA sertifikası (isteğe bağlı)',
    'PEM of the CA that signed the CUPS certificate, if PCs do not already trust it. A certificate is public: this is not a secret.' => 'PC\'ler zaten güvenmiyorsa, CUPS sertifikasını imzalayan CA\'nın PEM\'i. Sertifika herkese açıktır: bu bir gizli bilgi değildir.',
    'The print server is on a private network address' => 'Yazdırma sunucusu özel ağ adresinde',
    'Manage queues over SSH' => 'Kuyrukları SSH ile yönet',
    'Lets DMS list, create and remove print queues on this server. Off: DMS only deploys printers to PCs.' => 'DMS\'nin bu sunucudaki yazdırma kuyruklarını listelemesine, oluşturmasına ve kaldırmasına izin verir. Kapalı: DMS yalnızca yazıcıları PC\'lere dağıtır.',
    'SSH host' => 'SSH ana bilgisayarı',
    'Empty: the print server address above.' => 'Boş: yukarıdaki yazdırma sunucusu adresi.',
    'SSH port' => 'SSH bağlantı noktası',
    'SSH user' => 'SSH kullanıcısı',
    'A normal Linux user in the lpadmin group, without sudo. It only runs lpstat and lpadmin.' => 'lpadmin grubunda, sudo yetkisi olmayan sıradan bir Linux kullanıcısı. Yalnızca lpstat ve lpadmin çalıştırır.',
    'dms-print' => 'dms-print',
    'SSH host key fingerprint (SHA-256)' => 'SSH ana bilgisayar anahtarı parmak izi (SHA-256)',
    'On the server: ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub. DMS refuses any other host. Required when SSH is on.' => 'Sunucuda: ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub. DMS başka hiçbir ana bilgisayarı kabul etmez. SSH açıkken zorunludur.',
    'SHA256:... or 64 hex characters' => 'SHA256:... veya 64 onaltılık karakter',
    'SSH private key' => 'SSH özel anahtarı',
    'OpenSSH or PEM private key. Put the matching public key in ~/.ssh/authorized_keys of the SSH user. Stored encrypted, never shown again.' => 'OpenSSH veya PEM özel anahtarı. Eşleşen genel anahtarı SSH kullanıcısının ~/.ssh/authorized_keys dosyasına koyun. Şifreli saklanır, bir daha gösterilmez.',
    'SSH key passphrase (optional)' => 'SSH anahtar parolası (isteğe bağlı)',

    'SMB print server (Samba or Windows)' => 'SMB yazdırma sunucusu (Samba veya Windows)',
    'A Samba print server with CUPS, or a Windows print server. DMS deploys its shared printers to PCs as \\\\server\\queue connections. For Samba with CUPS DMS can also create and remove queues over SSH. You run the server yourself.' => 'CUPS\'li bir Samba yazdırma sunucusu veya bir Windows yazdırma sunucusu. DMS paylaşımlı yazıcılarını PC\'lere \\\\sunucu\\kuyruk bağlantıları olarak dağıtır. CUPS\'li Samba için DMS ayrıca SSH ile kuyruk oluşturup kaldırabilir. Sunucuyu siz çalıştırırsınız.',
    'Host name or IPv4 address of the print server, as the PCs reach it.' => 'Yazdırma sunucusunun, PC\'lerin ulaştığı şekliyle ana bilgisayar adı veya IPv4 adresi.',
    'Samba with CUPS (queues can be managed)' => 'CUPS\'li Samba (kuyruklar yönetilebilir)',
    'On: Samba with CUPS, manageable over SSH. Off: a Windows print server, which DMS does not manage.' => 'Açık: CUPS\'li Samba, SSH ile yönetilebilir. Kapalı: DMS\'nin yönetmediği bir Windows yazdırma sunucusu.',

    // Connector category and permission slugs (shown on the Integrations and Roles pages).
    'Printing' => 'Yazdırma',
    'printing.view' => 'printing.view',
    'printing.manage' => 'printing.manage',
    'printing.deploy' => 'printing.deploy',
    'View printers, print servers, printer assignments and the printing status of computers' => 'Yazıcıları, yazdırma sunucularını, yazıcı atamalarını ve bilgisayarların yazdırma durumunu görüntüle',
    'Create, change and delete printers, print servers, server queues and the printing settings' => 'Yazıcıları, yazdırma sunucularını, sunucu kuyruklarını ve yazdırma ayarlarını oluştur, değiştir ve sil',
    'Assign printers to computers and groups and ask computers to apply their printers now' => 'Yazıcıları bilgisayarlara ve gruplara ata, bilgisayarlardan yazıcılarını hemen uygulamalarını iste',

    // Health and test messages.
    'The print server address is not a valid host name.' => 'Yazdırma sunucusu adresi geçerli bir ana bilgisayar adı değil.',
    'SSH queue management needs Samba with CUPS; turn SSH off for a Windows print server.' => 'SSH ile kuyruk yönetimi CUPS\'li Samba gerektirir; Windows yazdırma sunucusu için SSH\'yi kapatın.',
    'SSH is on but no SSH user is set.' => 'SSH açık ama SSH kullanıcısı ayarlanmadı.',
    'SSH is on but the host key fingerprint is not pinned.' => 'SSH açık ama ana bilgisayar anahtarı parmak izi sabitlenmedi.',
    'SSH is on but no private key is saved.' => 'SSH açık ama kayıtlı özel anahtar yok.',
    'Loopback, link-local and reserved addresses are not allowed.' => 'Geri döngü, bağlantı-yerel ve ayrılmış adreslere izin verilmez.',
    'Private network addresses are blocked unless "allow private network" is enabled for this connector.' => 'Özel ağ adresleri, bu bağlayıcı için "özel ağa izin ver" açılmadıkça engellenir.',
];
