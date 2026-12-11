<?php

// App catalog: search over the whole public winget catalog (WingetIndex), its page help, messages and the 0.11.0 changelog card.
return [
    // Page
    'Search all winget apps' => 'Tüm winget uygulamalarında ara',
    'Every app in the public winget catalog. Click Add and the PCs install it with winget, from the vendor.' => 'Herkese açık winget kataloğundaki her uygulama. Ekle\'ye tıklayın, PC\'ler onu winget ile üreticiden kursun.',
    'Free apps are ready to use. Paid apps (for example Microsoft 365 or Adobe Creative Cloud) install the same way; people then sign in with an account that has a licence your organisation owns.' => 'Ücretsiz uygulamalar kullanıma hazırdır. Ücretli uygulamalar (örneğin Microsoft 365 veya Adobe Creative Cloud) aynı şekilde kurulur; ardından kişiler kurumunuzun sahip olduğu bir lisansa sahip hesapla oturum açar.',
    'App name, publisher or winget id' => 'Uygulama adı, yayımcı veya winget kimliği',
    'apps' => 'uygulama',
    'The winget catalog has not been downloaded yet. It is downloaded automatically within the hour, or now:' => 'winget kataloğu henüz indirilmedi. Bir saat içinde kendiliğinden indirilir ya da şimdi:',
    'Last update failed:' => 'Son güncelleme başarısız oldu:',
    'Update now' => 'Şimdi güncelle',
    'No winget app matches your search.' => 'Aramanızla eşleşen winget uygulaması yok.',
    'App' => 'Uygulama',
    'winget id' => 'winget kimliği',
    'The first 50 matches are shown. Type more of the name to narrow it down.' => 'İlk 50 eşleşme gösteriliyor. Daraltmak için adın daha fazlasını yazın.',
    'No app matches your search. Use "Search all winget apps" above, or add it by its winget id below.' => 'Aramanızla eşleşen uygulama yok. Yukarıdaki "Tüm winget uygulamalarında ara"yı kullanın veya aşağıda winget kimliğiyle ekleyin.',

    // Messages
    'The winget catalog was updated.' => 'winget kataloğu güncellendi.',
    'The winget catalog search is turned off on this server (DMS_WINGET_INDEX_ENABLED).' => 'winget kataloğu araması bu sunucuda kapalı (DMS_WINGET_INDEX_ENABLED).',
    'PHP has no zip extension, which is needed to open the winget catalog.' => 'PHP\'de winget kataloğunu açmak için gereken zip uzantısı yok.',
    'The new winget catalog could not be put in place.' => 'Yeni winget kataloğu yerine konamadı.',
    'The downloaded winget catalog is not a valid package.' => 'İndirilen winget kataloğu geçerli bir paket değil.',
    'The winget catalog database is larger than the size limit.' => 'winget kataloğu veritabanı boyut sınırından büyük.',
    'The winget catalog could not be unpacked.' => 'winget kataloğu açılamadı.',
    'The winget catalog database is not a SQLite file.' => 'winget kataloğu veritabanı bir SQLite dosyası değil.',
    'The winget catalog database is empty.' => 'winget kataloğu veritabanı boş.',

    // Page help
    'Common free apps (browsers, office and PDF, media, utilities, development, runtimes) that become a ready package with one click, and a search over every app in the public winget catalog.' => 'Tek tıkla hazır pakete dönüşen yaygın ücretsiz uygulamalar (tarayıcılar, ofis ve PDF, medya, araçlar, geliştirme, çalışma zamanları) ve herkese açık winget kataloğundaki her uygulamada arama.',
    '"Search all winget apps" searches the whole public winget catalog by name, publisher, id or tag; Add turns a result into a winget package.' => '"Tüm winget uygulamalarında ara" herkese açık winget kataloğunun tamamında ada, yayımcıya, kimliğe veya etikete göre arar; Ekle bir sonucu winget paketine dönüştürür.',
    '"Update now" downloads the winget catalog at once; otherwise the server updates it once a day.' => '"Şimdi güncelle" winget kataloğunu hemen indirir; aksi halde sunucu onu günde bir kez günceller.',
    'Search results: name, winget id and latest version, up to 50 at a time. Under the search box: how many apps the catalog lists and when it was updated.' => 'Arama sonuçları: ad, winget kimliği ve en son sürüm, bir seferde en fazla 50. Arama kutusunun altında: katalogda kaç uygulama olduğu ve ne zaman güncellendiği.',
    'Paid apps found by the search (for example Microsoft 365 or Adobe Creative Cloud) install the same way; people then sign in with an account that has a licence your organisation owns.' => 'Aramada bulunan ücretli uygulamalar (örneğin Microsoft 365 veya Adobe Creative Cloud) aynı şekilde kurulur; ardından kişiler kurumunuzun sahip olduğu bir lisansa sahip hesapla oturum açar.',
    'Servers without internet access: turn the search off with DMS_WINGET_INDEX_ENABLED=false.' => 'İnternet erişimi olmayan sunucular: aramayı DMS_WINGET_INDEX_ENABLED=false ile kapatın.',

    // Changelog card
    '0.11.0: Search every winget app in the App catalog.' => '0.11.0: Uygulama kataloğunda her winget uygulamasını arayın.',
    '- New: Software packages, App catalog has a search over the whole public winget catalog (about 17,000 apps). Search by name, publisher or id, click Add, then deploy the package to PCs or groups. Paid apps that people sign in to after install, such as Microsoft 365 or Adobe Creative Cloud, are found and installed the same way. The server updates the catalog once a day; "Update now" does it at once.' => '- Yeni: Yazılım paketleri, Uygulama kataloğunda herkese açık winget kataloğunun tamamında (yaklaşık 17.000 uygulama) arama var. Ada, yayımcıya veya kimliğe göre arayın, Ekle\'ye tıklayın, ardından paketi PC\'lere veya gruplara dağıtın. Kurulumdan sonra kişilerin oturum açtığı Microsoft 365 veya Adobe Creative Cloud gibi ücretli uygulamalar da aynı şekilde bulunur ve kurulur. Sunucu kataloğu günde bir kez günceller; "Şimdi güncelle" bunu hemen yapar.',
];
