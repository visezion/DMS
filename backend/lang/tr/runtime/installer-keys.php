<?php

// Turkish for the 0.10.1 changelog card (installer keys under curl | sudo bash).
return [
    '0.10.1: The Ubuntu installer menu reacts to keys with curl | sudo bash.' => '0.10.1: Ubuntu kurulum menüsü curl | sudo bash ile tuşlara yanıt veriyor.',
    '- Fixed: started as curl ... | sudo bash on Ubuntu 24.04, the menu showed but ignored every key. It now reads the keys from your terminal directly. An automatic test presses keys in a real terminal under the same sudo version.' => '- Düzeltildi: Ubuntu 24.04\'te curl ... | sudo bash ile başlatıldığında menü görünüyor ama hiçbir tuşa yanıt vermiyordu. Artık tuşları doğrudan terminalinizden okuyor. Otomatik bir test, aynı sudo sürümüyle gerçek bir terminalde tuşlara basıyor.',
    '0.10.2: Upgrades work again on Ubuntu servers.' => '0.10.2: Ubuntu sunucularında yükseltmeler yeniden çalışıyor.',
    '- Fixed: upgrading to 0.10.0 or 0.10.1 failed with "database.sqlite does not exist" and left every page with an error, because server commands could no longer read the settings file. They run as before again, and files they create stay readable by the dashboard.' => '- Düzeltildi: 0.10.0 veya 0.10.1 sürümüne yükseltme "database.sqlite does not exist" hatasıyla başarısız oluyor ve her sayfayı hatalı bırakıyordu, çünkü sunucu komutları ayarlar dosyasını artık okuyamıyordu. Komutlar yine eskisi gibi çalışıyor ve oluşturdukları dosyalar panel tarafından okunabilir kalıyor.',
];
