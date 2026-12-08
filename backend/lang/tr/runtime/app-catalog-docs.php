<?php

// Documentation page: app catalog, Import from URL, detection check, and their changelog entry.
return [
    'App catalog' => 'Uygulama kataloğu',
    '(Software Packages, App catalog): common free apps such as Chrome, Firefox, 7-Zip, VLC, LibreOffice and VS Code. Add creates a winget package that installs for the whole PC; any other winget id can be added too. The PCs need internet access and App Installer (winget).' => '(Yazılım Paketleri, Uygulama kataloğu): Chrome, Firefox, 7-Zip, VLC, LibreOffice ve VS Code gibi yaygın ücretsiz uygulamalar. Ekle, tüm PC için kurulan bir winget paketi oluşturur; başka herhangi bir winget kimliği de eklenebilir. PC\'lerin internet erişimine ve Uygulama Yükleyicisi\'ne (winget) ihtiyacı vardır.',
    'Import from URL' => 'URL\'den içe aktar',
    ': paste an installer\'s download link. DMS downloads the MSI or EXE onto its server, checks it, recognises Inno Setup, NSIS, WiX and Squirrel installers and suggests the silent switches. PCs then download the file from DMS, also without internet access.' => ': bir yükleyicinin indirme bağlantısını yapıştırın. DMS, MSI veya EXE dosyasını sunucusuna indirir, denetler, Inno Setup, NSIS, WiX ve Squirrel yükleyicilerini tanır ve sessiz kurulum parametrelerini önerir. PC\'ler dosyayı ardından DMS\'den, internet erişimi olmadan da indirir.',
    'A version\'s detection check (file, product_code, registry key path|value name|expected value, version file path|minimum version) tells the PC whether the install really worked.' => 'Bir sürümün algılama denetimi (file, product_code, registry anahtar yolu|değer adı|beklenen değer, version dosya yolu|en düşük sürüm), kurulumun gerçekten çalışıp çalışmadığını PC\'ye söyler.',
    'App catalog and Import from URL.' => 'Uygulama kataloğu ve URL\'den içe aktarma.',
    '- Software Packages, App catalog: common free apps become a ready winget package with one click; any other winget id can be added.' => '- Yazılım Paketleri, Uygulama kataloğu: yaygın ücretsiz uygulamalar tek tıkla hazır bir winget paketine dönüşür; başka herhangi bir winget kimliği eklenebilir.',
    '- Import from URL: DMS downloads an installer, recognises its type, suggests the silent switches and keeps the file on its own server for the PCs.' => '- URL\'den içe aktar: DMS bir yükleyiciyi indirir, türünü tanır, sessiz kurulum parametrelerini önerir ve dosyayı PC\'ler için kendi sunucusunda saklar.',
    '- Fixed: the detection check entered on the package form now reaches the PCs, and winget installs work when the agent runs as SYSTEM.' => '- Düzeltildi: paket formuna girilen algılama denetimi artık PC\'lere ulaşıyor ve aracı SYSTEM olarak çalışırken winget kurulumları çalışıyor.',
];
