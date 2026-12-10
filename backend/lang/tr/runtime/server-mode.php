<?php

// Server mode (testing = plain HTTP only, production = HTTPS only): Security hardening, Docs page, changelog card.
return [
    // Security hardening (App\Services\Security\HardeningControls)
    'Run the server in production mode' => 'Sunucuyu üretim modunda çalıştır',
    'Production mode: HTTPS only, plain HTTP is redirected to HTTPS.' => 'Üretim modu: yalnızca HTTPS; düz HTTP istekleri HTTPS\'e yönlendirilir.',
    'Testing mode: plain HTTP only, for a test server. Switch to production in the server menu: sudo dms-setup, Configure Integrations, Server mode.' => 'Test modu: yalnızca düz HTTP, bir test sunucusu için. Sunucu menüsünden üretim moduna geçin: sudo dms-setup, Configure Integrations, Server mode.',
    'No server mode chosen. Choose it in the server menu: sudo dms-setup, Configure Integrations, Server mode.' => 'Sunucu modu seçilmedi. Sunucu menüsünden seçin: sudo dms-setup, Configure Integrations, Server mode.',

    // Docs page: Prepare the server before you enroll PCs
    'Switch the server to production mode (HTTPS only).' => 'Sunucuyu üretim moduna geçirin (yalnızca HTTPS).',
    ', or open' => 'çalıştırın ya da şunu açın:',
    'and choose Configure Integrations, then Server mode (Windows Server: install with' => 've Configure Integrations, ardından Server mode seçeneğini seçin (Windows Server: kurulumda',
    '. See' => '. Ayrıntılar:',
    'Server mode' => 'Sunucu modu',

    // Docs page: Server mode section
    'Server mode: testing or production' => 'Sunucu modu: test veya üretim',
    'The Ubuntu server runs in one of two modes. Choose it in the server menu (' => 'Ubuntu sunucusu iki moddan birinde çalışır. Modu sunucu menüsünden seçin (',
    ', then Configure Integrations, then Server mode) or with' => ', ardından Configure Integrations, ardından Server mode) ya da şu komutlardan biriyle:',
    'shows the current mode.' => 'geçerli modu gösterir.',
    'Testing mode:' => 'Test modu:',
    'plain HTTP only, for a test server or a first look. A new server starts in this mode, because the certificate HTTPS needs is made in the setup wizard. Passwords and agent commands cross the network unencrypted, so never use it with real accounts. PCs need the lab HTTP override, which the PC install script sets when plain HTTP is allowed.' => 'yalnızca düz HTTP; bir test sunucusu veya ilk inceleme için. Yeni bir sunucu bu modda başlar, çünkü HTTPS\'in gerektirdiği sertifika kurulum sihirbazında oluşturulur. Parolalar ve ajan komutları ağda şifrelenmeden iletilir; bu yüzden gerçek hesaplarla asla kullanmayın. PC\'lerde laboratuvar HTTP istisnası gerekir; PC kurulum betiği düz HTTP\'ye izin verildiğinde bunu ayarlar.',
    'Production mode:' => 'Üretim modu:',
    'HTTPS only. Every HTTP request is redirected to HTTPS, sign-in cookies travel over HTTPS only and every link uses https. It needs the server certificate, and the certificate must name the address PCs use: DMS checks this before it switches.' => 'yalnızca HTTPS. Her HTTP isteği HTTPS\'e yönlendirilir, oturum açma çerezleri yalnızca HTTPS üzerinden gönderilir ve her bağlantı https kullanır. Sunucu sertifikası gerekir ve sertifika PC\'lerin kullandığı adresi içermelidir: DMS geçişten önce bunu denetler.',
    'The mode wins over the address and the secure cookie setting saved in Settings. If the dashboard does not answer after a switch, the previous mode comes back by itself. Agents installed with an http address stop checking in after the switch to production: install them again with the https address. Security hardening shows the mode.' => 'Mod, Ayarlar\'da kaydedilen adresin ve güvenli çerez ayarının önüne geçer. Geçişten sonra pano yanıt vermezse önceki mod kendiliğinden geri gelir. Http adresiyle kurulan ajanlar üretim moduna geçişten sonra bağlanmayı bırakır: onları https adresiyle yeniden kurun. Güvenlik sıkılaştırma sayfası modu gösterir.',

    // Changelog card
    '- Server mode: the Ubuntu server menu (sudo dms-setup, Configure Integrations, Server mode) switches between testing mode, plain HTTP only for a test server, and production mode, HTTPS only. Production mode checks the server certificate first, and a switch that leaves the dashboard unreachable is undone.' => '- Sunucu modu: Ubuntu sunucu menüsü (sudo dms-setup, Configure Integrations, Server mode) test modu (bir test sunucusu için yalnızca düz HTTP) ile üretim modu (yalnızca HTTPS) arasında geçiş yapar. Üretim modu önce sunucu sertifikasını denetler; panoyu erişilemez bırakan bir geçiş geri alınır.',
];
