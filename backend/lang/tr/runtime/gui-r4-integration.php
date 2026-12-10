<?php

// Integration of the round 4 fix batch: changelog lines added at the end.
return [
    '#%' => '%#',
    '- Package versions and the agent build form are now checked, and the form keeps what you typed after an error.' => '- Paket sürümleri ve ajan derleme formu artık denetleniyor; hata sonrasında form yazdıklarınızı koruyor.',
    '- The Jobs page Failed filter and Failed tile use one rule: a job counts as failed only when no run is still pending, acked or running.' => '- Görevler sayfasındaki Başarısız süzgeci ve Başarısız kutucuğu tek kural kullanıyor: bir görev, hiçbir çalıştırması bekleyen, onaylanmış veya çalışıyor durumda değilse başarısız sayılır.',
    '- Lockdown policy names follow the page language, and a policy category an admin made up is shown as typed in both languages.' => '- Kilitleme ilkesi adları sayfa dilini izler; yöneticinin kendi oluşturduğu ilke kategorisi iki dilde de yazıldığı gibi gösterilir.',
    '- Protection actions aimed at several PCs now always open the review page first. Single-PC harmless actions still run at once.' => '- Birden çok bilgisayara yönelik koruma eylemleri artık her zaman önce gözden geçirme sayfasını açar. Tek bilgisayardaki zararsız eylemler yine hemen çalışır.',
    '- Fixed: the database grew by about 300 KB per PC for every check-in. Only the newest health snapshot of a PC keeps the full telemetry, and history older than 30 days is deleted every night (the newest record of each PC is kept).' => '- Düzeltildi: veritabanı her bilgisayar bağlantısında bilgisayar başına yaklaşık 300 KB büyüyordu. Artık tam telemetriyi yalnızca bir bilgisayarın en yeni sağlık anlık görüntüsü tutar ve 30 günden eski geçmiş her gece silinir (her bilgisayarın en yeni kaydı korunur).',
];
