<?php

// Dashboard changelog card for 0.17.0 (production readiness).
return [
    '0.17.0: Production readiness: limited roles see only what they may use, safer server upgrades and Turkish everywhere.' => '0.17.0: Üretime hazırlık: sınırlı roller yalnızca kullanabildiklerini görür, daha güvenli sunucu yükseltmeleri ve her yerde Türkçe.',
    '- New: buttons, links and forms that lead to an action a role lacks are hidden or read-only, in both views. A user who is disabled while signed in is signed out at the next click. The sign-in page follows the browser language on a first visit.' => '- Yeni: bir rolün sahip olmadığı bir işleme götüren düğmeler, bağlantılar ve formlar her iki görünümde de gizlenir veya salt okunur olur. Oturum açıkken devre dışı bırakılan bir kullanıcının oturumu sonraki tıklamada kapatılır. Oturum açma sayfası ilk ziyarette tarayıcı dilini izler.',
    '- New: server upgrades check for free disk space first, keep the newest 10 database dumps, clean up old image layers and rotate container logs. An upgrade whose pages fail is rolled back.' => '- Yeni: sunucu yükseltmeleri önce boş disk alanını denetler, en yeni 10 veritabanı dökümünü saklar, eski imaj katmanlarını temizler ve kapsayıcı günlüklerini döndürür. Sayfaları hata veren bir yükseltme geri alınır.',
    '- Fixed: an integration whose saved secret cannot be decrypted asks for it again instead of showing an error page; long package imports no longer fail while they still run; dates and times are translated for every month and unit.' => '- Düzeltildi: kayıtlı gizli bilgisi çözülemeyen bir entegrasyon hata sayfası göstermek yerine bu bilgiyi yeniden ister; uzun paket içe aktarmaları hâlâ çalışırken artık başarısız olmaz; tarih ve saatler her ay ve birim için çevrilir.',
    '- Agent 1.15.13: a program that writes a lot of error output can no longer hang a job.' => '- Ajan 1.15.13: çok fazla hata çıktısı yazan bir program artık bir işi kilitleyemez.',
];
