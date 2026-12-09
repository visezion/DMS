<?php

// Agent install commands over HTTPS with the DMS internal CA (InstallerTls) and the certificate coverage warning.
return [
    'The server certificate does not cover this address:' => 'Sunucu sertifikası bu adresi kapsamıyor:',
    'Certificate covers:' => 'Sertifikanın kapsadıkları:',
    'The agent refuses a certificate for another address: PCs would install it and never connect.' => 'Ajan başka bir adres için verilmiş sertifikayı reddeder: PC\'ler ajanı kurar ama hiç bağlanamaz.',
    'Fix: Settings > Certificates and trust, issue the server certificate again with this address added, run dmsctl reload-proxy on the server, then generate the command again.' => 'Çözüm: Ayarlar > Sertifikalar ve güven bölümünde sunucu sertifikasını bu adresi ekleyerek yeniden verin, sunucuda dmsctl reload-proxy çalıştırın, ardından komutu yeniden oluşturun.',
    '0.9.9: Agent install commands work over HTTPS with the DMS certificate.' => '0.9.9: Ajan kurulum komutları DMS sertifikasıyla HTTPS üzerinden çalışır.',
    '- Fixed: on a new PC the install command stopped with "Could not establish trust relationship". The command now trusts only the DMS certificate authority for this download; nothing is added to the certificate store of the PC.' => '- Düzeltildi: yeni bir PC\'de kurulum komutu "Could not establish trust relationship" hatasıyla duruyordu. Komut artık bu indirme için yalnızca DMS sertifika yetkilisine güvenir; PC\'nin sertifika deposuna hiçbir şey eklenmez.',
    '- Agent Delivery and Enroll Devices warn in red when the address in the command is not in the server certificate, and say how to add it.' => '- Ajan Dağıtımı ve Cihaz Kaydı, komuttaki adres sunucu sertifikasında yoksa kırmızı bir uyarı gösterir ve adresin nasıl ekleneceğini söyler.',
    'Over HTTPS the command trusts only the certificate authority of this server, so a new PC needs nothing installed. The address in the command must be in the server certificate; if it is not, a red warning names it.' => 'HTTPS üzerinden komut yalnızca bu sunucunun sertifika yetkilisine güvenir, bu yüzden yeni bir PC\'ye hiçbir şey kurulması gerekmez. Komuttaki adres sunucu sertifikasında olmalıdır; değilse kırmızı bir uyarı adresi belirtir.',
];
