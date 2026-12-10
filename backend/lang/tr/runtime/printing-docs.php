<?php

// Docs page: Printing guide (id guide-printing), the optional printing step in "Prepare the server before you enroll PCs", and the
// changelog card ui-update-printing (resources/views/admin/docs.blade.php, resources/views/admin/docs/changelog-entries.blade.php).
return [
    // Checklist step
    'Optional: printing.' => 'İsteğe bağlı: yazdırma.',
    'If you will deploy printers, you need agent 1.10.0 or newer and a CUPS or Samba print server of your own. See' => 'Yazıcı dağıtacaksanız ajan 1.10.0 veya daha yenisine ve kendi CUPS ya da Samba yazdırma sunucunuza ihtiyacınız var. Bkz.',
    '. It can wait until the first PCs are enrolled.' => '. İlk PC\'ler kaydedilene kadar bekleyebilir.',

    // Guide
    'Give lab PCs their printers from one place. DMS connects to the CUPS or Samba print server your organization already runs.' => 'Laboratuvar PC\'lerine yazıcılarını tek yerden verin. DMS, kurumunuzun zaten kullandığı CUPS veya Samba yazdırma sunucusuna bağlanır.',
    'Open the Printing page in the console.' => 'Konsolda Yazdırma sayfasını açın.',
    'Printing is tested with automated tests only. A real Samba print server and a live PaperCut server have not been tested end to end yet: try a small test group first.' => 'Yazdırma yalnızca otomatik testlerle denendi. Gerçek bir Samba yazdırma sunucusu ve canlı bir PaperCut sunucusu henüz baştan sona denenmedi: önce küçük bir deneme grubuyla başlayın.',
    'Turn printing on.' => 'Yazdırmayı açın.',
    'In Printing, Settings, tick "Turn printing on for this organization" and save. Printing is off until you do.' => 'Yazdırma, Ayarlar bölümünde "Bu kurum için yazdırmayı aç" kutusunu işaretleyip kaydedin. Siz açana kadar yazdırma kapalıdır.',
    'Add your print server.' => 'Yazdırma sunucunuzu ekleyin.',
    'In Printing, Print servers, add a CUPS server or a Samba or Windows print server. DMS installs nothing on it. Add the address first (no key). For a new Ubuntu server, then use "Prepare a new print server" on the same page: make the key, run the script it shows, and pin the fingerprint the script prints.' => 'Yazdırma, Yazdırma sunucuları bölümünde bir CUPS sunucusu veya bir Samba ya da Windows yazdırma sunucusu ekleyin. DMS üzerine hiçbir şey kurmaz. Önce adresi ekleyin (anahtar yok). Yeni bir Ubuntu sunucusu için sonra aynı sayfadaki "Yeni bir yazdırma sunucusu hazırla" bölümünü kullanın: anahtarı oluşturun, gösterdiği betiği çalıştırın ve betiğin yazdırdığı parmak izini sabitleyin.',
    'Import the queues.' => 'Kuyrukları içe aktarın.',
    'Import the queues the server already has (read only), or create a new queue from DMS. Creating and removing a queue asks for your password again.' => 'Sunucuda zaten bulunan kuyrukları içe aktarın (salt okunur) veya DMS\'ten yeni bir kuyruk oluşturun. Kuyruk oluşturmak ve kaldırmak parolanızı yeniden ister.',
    'Add printers.' => 'Yazıcı ekleyin.',
    'In Printing, Printers, add each printer and assign it to a group or a PC. Start with a pilot group.' => 'Yazdırma, Yazıcılar bölümünde her yazıcıyı ekleyin ve bir gruba veya bir PC\'ye atayın. Bir deneme grubuyla başlayın.',
    'Check the PCs.' => 'PC\'leri denetleyin.',
    'Each PC shows the state of every printer. Use "Sync printers now" on a PC to send the list again.' => 'Her PC her yazıcının durumunu gösterir. Listeyi yeniden göndermek için bir PC\'de "Yazıcıları şimdi eşitle" düğmesini kullanın.',
    'Printer kinds.' => 'Yazıcı türleri.',
    'IPP is the default and the safest: there is no driver to manage. SMB is a printer shared by your print server and appears at the next user sign-in. A direct TCP/IP printer needs its driver to be on the PC already.' => 'IPP varsayılan ve en güvenli türdür: yönetilecek sürücü yoktur. SMB, yazdırma sunucunuzun paylaştığı bir yazıcıdır ve bir sonraki kullanıcı oturumunda görünür. Doğrudan TCP/IP yazıcısının sürücüsü PC\'de zaten kurulu olmalıdır.',
    'What DMS sends.' => 'DMS ne gönderir.',
    'One list per PC: everything it should have. The agent adds what is missing and removes only printers DMS added. A printer with the same name that DMS did not add is never touched.' => 'PC başına tek bir liste: sahip olması gereken her şey. Ajan eksik olanı ekler ve yalnızca DMS\'in eklediği yazıcıları kaldırır. Aynı adlı ama DMS\'in eklemediği bir yazıcıya asla dokunulmaz.',
    'States.' => 'Durumlar.',
    'A printer is installed, waiting for the next sign-in, refused by protected print mode, blocked because the name is already used, or failed with a reason.' => 'Bir yazıcı kurulu olabilir, bir sonraki oturum açmayı bekleyebilir, korumalı yazdırma modu tarafından reddedilebilir, adı zaten kullanıldığı için engellenebilir veya bir nedenle başarısız olabilir.',
    'Agent version.' => 'Ajan sürümü.',
    'Agent 1.10.0 or newer is needed. Older PCs are shown as refused and get their printers after they upgrade.' => 'Ajan 1.10.0 veya daha yenisi gerekir. Daha eski PC\'ler reddedilmiş görünür ve yükseltildikten sonra yazıcılarını alır.',
    'PaperCut (optional).' => 'PaperCut (isteğe bağlı).',
    'Connect your own PaperCut server (read only: health, printers in error, username check), add the DMS address to the allowed addresses of PaperCut, and upload the client installer from your own PaperCut share as a package. DMS ships nothing of PaperCut.' => 'Kendi PaperCut sunucunuzu bağlayın (salt okunur: sağlık, hatalı yazıcılar, kullanıcı adı denetimi), DMS adresini PaperCut\'ın izin verilen adreslerine ekleyin ve istemci yükleyicisini kendi PaperCut paylaşımınızdan paket olarak yükleyin. DMS, PaperCut\'tan hiçbir şey dağıtmaz.',
    'Windows security is never lowered' => 'Windows güvenliği asla düşürülmez',
    'DMS refuses any policy or Group Policy setting that would let standard users install printer drivers or turn off print encryption. If Windows 11 cannot print to a Samba share, use IPP instead; do not use the named-pipe workaround.' => 'DMS, standart kullanıcıların yazıcı sürücüsü kurmasına izin verecek veya yazdırma şifrelemesini kapatacak her ilkeyi ya da Grup İlkesi ayarını reddeder. Windows 11 bir Samba paylaşımına yazdıramıyorsa bunun yerine IPP kullanın; adlandırılmış kanal (named-pipe) çözümünü kullanmayın.',
    'Firewall on the print server.' => 'Yazdırma sunucusundaki güvenlik duvarı.',
    'Open port 631 from the PCs (IPP), ports 445 and 135 plus the Samba RPC port range for SMB printing, and port 22 from the DMS server only.' => 'PC\'lerden 631 numaralı bağlantı noktasını (IPP), SMB yazdırma için 445 ve 135 numaralı noktaları ile Samba RPC bağlantı noktası aralığını, 22 numaralı noktayı ise yalnızca DMS sunucusundan açın.',
    'AI cannot add, assign or remove a printer.' => 'Yapay zekâ bir yazıcıyı ekleyemez, atayamaz veya kaldıramaz.',

    // Changelog card
    'Printing (pilot): printers from DMS to Windows PCs.' => 'Yazdırma (pilot): DMS\'ten Windows PC\'lere yazıcılar.',
    '- New Printing module: connect your own CUPS or Samba print server, add printers (IPP, SMB or direct TCP/IP) and assign them to groups. It needs agent 1.10.0 or newer and is off until you turn it on.' => '- Yeni Yazdırma modülü: kendi CUPS veya Samba yazdırma sunucunuzu bağlayın, yazıcı ekleyin (IPP, SMB veya doğrudan TCP/IP) ve gruplara atayın. Ajan 1.10.0 veya daha yenisi gerekir ve siz açana kadar kapalıdır.',
    '- DMS can import, create and remove queues on the print server over a pinned SSH connection; every change asks for your password and is audited. An optional read-only PaperCut connector shows health and checks usernames.' => '- DMS, yazdırma sunucusundaki kuyrukları sabitlenmiş bir SSH bağlantısıyla içe aktarabilir, oluşturabilir ve kaldırabilir; her değişiklik parolanızı ister ve denetim kaydına yazılır. İsteğe bağlı, salt okunur bir PaperCut bağlayıcısı sağlığı gösterir ve kullanıcı adlarını denetler.',
    '- Security: DMS refuses any policy or Group Policy setting that would let standard users install printer drivers or turn off print encryption. The Group Policy catalog no longer offers "Only administrators install printer drivers: No".' => '- Güvenlik: DMS, standart kullanıcıların yazıcı sürücüsü kurmasına izin verecek veya yazdırma şifrelemesini kapatacak her ilkeyi ya da Grup İlkesi ayarını reddeder. Grup İlkesi kataloğu artık "Yazıcı sürücülerini yalnızca yöneticiler kurar: Hayır" seçeneğini sunmaz.',
    '- Fixed: a PC enrolled with a USB kit or a sealed image into a group now receives that group\'s policies and packages.' => '- Düzeltildi: USB kiti veya mühürlü imajla bir gruba kaydedilen PC artık o grubun ilkelerini ve paketlerini alır.',
    '- Every page was tested in the browser in English and Turkish and the problems found were fixed: changing your password asks for the current one, Turkish mode no longer changes names you typed, forms keep your input after an error, delete buttons ask first, and the dark theme is readable everywhere.' => '- Her sayfa tarayıcıda İngilizce ve Türkçe olarak test edildi ve bulunan sorunlar düzeltildi: parolanızı değiştirirken mevcut parola sorulur, Türkçe mod yazdığınız adları değiştirmez, formlar hatadan sonra girdiğiniz bilgileri korur, silme düğmeleri önce onay ister ve koyu tema her yerde okunur.',
    '- Fixed: after DMS was moved to another drive or folder, agents stopped running jobs because the signing keys were looked for at their old path. DMS now also finds them in its key folder.' => '- Düzeltildi: DMS başka bir sürücüye veya klasöre taşındıktan sonra imzalama anahtarları eski yollarında arandığı için ajanlar iş çalıştırmayı bırakıyordu. DMS artık onları kendi anahtar klasöründe de bulur.',
    '- Pilot: tested with automated tests only. A real Samba print server and a live PaperCut server have not been tested end to end yet.' => '- Pilot: yalnızca otomatik testlerle denendi. Gerçek bir Samba yazdırma sunucusu ve canlı bir PaperCut sunucusu henüz baştan sona denenmedi.',
];
