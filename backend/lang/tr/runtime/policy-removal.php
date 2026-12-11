<?php

// 0.11.1: policy removal fixes, rule type choice on Publish New Version, agent build version floor.
return [
    'Choose a rule type' => 'Bir kural türü seçin',
    // Changelog card
    '0.11.1: Removing a policy undoes what it set.' => '0.11.1: Bir ilkeyi kaldırmak, ayarladıklarını geri alır.',
    '- Fixed: removing a USB / device control policy left USB storage blocked. It now allows again exactly what the policy blocked, except what another policy of the PC still blocks.' => '- Düzeltildi: bir USB / aygıt denetimi ilkesini kaldırmak USB depolamayı engelli bırakıyordu. Artık, bilgisayarın başka bir ilkesinin hâlâ engellediği dışında, ilkenin engellediğine tam olarak yeniden izin verir.',
    '- Fixed: removing a Windows Update policy now deletes the update settings it wrote and sets active hours back to the Windows default (8 to 17). It no longer removes a WSUS server set by something else.' => '- Düzeltildi: bir Windows Update ilkesini kaldırmak artık yazdığı güncelleme ayarlarını siler ve etkin saatleri Windows varsayılanına (8 ile 17 arası) döndürür. Başka bir şeyin ayarladığı WSUS sunucusunu artık kaldırmaz.',
    '- Fixed: firewall policies no longer add the same rule again on every re-apply, and removing one deletes the rules it added. The firewall stays on.' => '- Düzeltildi: güvenlik duvarı ilkeleri artık her yeniden uygulamada aynı kuralı tekrar eklemez ve birini kaldırmak eklediği kuralları siler. Güvenlik duvarı açık kalır.',
    '- Fixed: Publish New Version no longer starts with a firewall rule for every policy. It starts with the policy\'s own rule type or asks you to choose one.' => '- Düzeltildi: Yeni Sürüm Yayımla artık her ilke için bir güvenlik duvarı kuralıyla başlamaz. İlkenin kendi kural türüyle başlar veya bir tür seçmenizi ister.',
    '- Fixed: the agent build form suggests a version at least 1.10.0 and refuses lower numbers, so printing and imaging no longer see new agents as too old.' => '- Düzeltildi: ajan derleme formu en az 1.10.0 olan bir sürüm önerir ve daha düşük numaraları reddeder; böylece yazdırma ve görüntüleme yeni ajanları artık çok eski saymaz.',
    'The suggested number or higher: printing, imaging and Group Policy refuse PCs whose agent reports a lower number.' => 'Önerilen numara veya daha yükseği: yazdırma, görüntüleme ve Grup İlkesi, ajanı daha düşük bir numara bildiren bilgisayarları reddeder.',
    'The version must be 1.10.0 or higher: this build contains the current agent, and printing, imaging and Group Policy refuse PCs whose agent reports a lower number. No build was started.' => 'Sürüm 1.10.0 veya daha yüksek olmalıdır: bu derleme güncel ajanı içerir ve yazdırma, görüntüleme ve Grup İlkesi, ajanı daha düşük bir numara bildiren bilgisayarları reddeder. Derleme başlatılmadı.',
    'Firewall rule entry "name" must be at most 200 characters without quotes or control characters.' => 'Güvenlik duvarı kural girdisinin "name" değeri tırnak veya denetim karakteri içermeden en fazla 200 karakter olmalıdır.',
    'Firewall rule entry "protocol" must be any, tcp, udp, icmpv4, icmpv6 or a protocol number (0-255).' => 'Güvenlik duvarı kural girdisinin "protocol" değeri any, tcp, udp, icmpv4, icmpv6 veya bir protokol numarası (0-255) olmalıdır.',
    'Firewall rule entry "local_port" must be any, a port, a range (1000-2000) or a comma list.' => 'Güvenlik duvarı kural girdisinin "local_port" değeri any, bir bağlantı noktası, bir aralık (1000-2000) veya virgüllü bir liste olmalıdır.',
    'Firewall rule entry "remote_port" must be any, a port, a range (1000-2000) or a comma list.' => 'Güvenlik duvarı kural girdisinin "remote_port" değeri any, bir bağlantı noktası, bir aralık (1000-2000) veya virgüllü bir liste olmalıdır.',
    'Firewall rule entry "profile" must be any, or domain, private and/or public separated by commas.' => 'Güvenlik duvarı kural girdisinin "profile" değeri any ya da virgülle ayrılmış domain, private ve/veya public olmalıdır.',
    'Firewall rule entry "program" must be a path of at most 260 characters without quotes.' => 'Güvenlik duvarı kural girdisinin "program" değeri tırnak içermeyen, en fazla 260 karakterlik bir yol olmalıdır.',
];
