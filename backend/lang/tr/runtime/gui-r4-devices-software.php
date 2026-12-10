<?php

/*
 * Turkish texts for the devices, groups, jobs, policies, packages, catalog, updates, lockdown and configuration history pages
 * (GUI test round 4). Keys are the English text as rendered, whitespace collapsed, numbers as "#".
 */
return [
    // Agent delivery: build form.
    'The version must look like 1.2.3 (numbers separated by dots). No build was started.' => 'Sürüm 1.2.3 gibi görünmelidir (noktayla ayrılmış sayılar). Hiçbir derleme başlatılmadı.',
    'The runtime may only contain letters, numbers, dots, dashes and underscores (for example win-x64). No build was started.' => 'Çalışma zamanı yalnızca harf, rakam, nokta, tire ve alt çizgi içerebilir (örneğin win-x64). Hiçbir derleme başlatılmadı.',
    'The agent build failed. Open the technical details below the form for the cause.' => 'Ajan derlemesi başarısız oldu. Nedenini görmek için formun altındaki teknik ayrıntıları açın.',
    'The agent build failed. Open the technical details below the form for the cause. The server disk is full: free space on the disk that holds storage/ and the agent source.' => 'Ajan derlemesi başarısız oldu. Nedenini görmek için formun altındaki teknik ayrıntıları açın. Sunucu diski dolu: storage/ klasörünü ve ajan kaynağını tutan diskte yer açın.',

    // Devices.
    'No device matches your search' => 'Aramanıza uyan cihaz yok',
    'Change the search text or the status filter, or press Clear to see every device.' => 'Arama metnini ya da durum süzgecini değiştirin ya da tüm cihazları görmek için Temizle\'ye basın.',

    // Device detail: labels next to values, job run list and live panel.
    'Build:' => 'Derleme:',
    'Attempt:' => 'Deneme:',
    'Disconnected' => 'Bağlantı kesildi',
    'Idle' => 'Boşta',
    'console' => 'konsol',
    'This agent has not reported its security status (older agent build).' => 'Bu ajan güvenlik durumunu bildirmedi (eski ajan derlemesi).',

    // Job types as words.
    'Install package' => 'Paket kur',
    'Uninstall package' => 'Paketi kaldır',
    'Install MSI' => 'MSI kur',
    'Uninstall MSI' => 'MSI kaldır',
    'Install EXE' => 'EXE kur',
    'Uninstall EXE' => 'EXE kaldır',
    'Install custom package' => 'Özel paket kur',
    'Install archive' => 'Arşiv kur',
    'Uninstall archive' => 'Arşivi kaldır',
    'Apply policy' => 'İlke uygula',
    'Run command' => 'Komut çalıştır',
    'Create snapshot' => 'Anlık görüntü oluştur',
    'Restore snapshot' => 'Anlık görüntüyü geri yükle',
    'Update agent' => 'Ajanı güncelle',
    'Uninstall agent' => 'Ajanı kaldır',
    'Reconcile software inventory' => 'Yazılım envanterini eşitle',
    'Not compliant' => 'Uyumsuz',
    'Awaiting approval' => 'Onay bekliyor',

    // Jobs page.
    'No jobs match this filter.' => 'Bu süzgece uyan görev yok.',
    'No jobs have been queued yet.' => 'Henüz kuyruğa alınmış görev yok.',
    'Jobs that match the status filter.' => 'Durum süzgecine uyan görevler.',
    'Jobs whose runs failed and none is still waiting or running.' => 'Çalıştırmaları başarısız olan ve hiçbiri hâlâ beklemeyen ya da çalışmayan görevler.',
    'Archive and clear completed' => 'Tamamlananları arşivle ve temizle',
    'Archive and clear all' => 'Tümünü arşivle ve temizle',
    'A command job runs as SYSTEM. Writing one needs the Run privileged policy actions permission, and you confirm with your own password; it is then queued at once.' => 'Bir komut görevi SYSTEM olarak çalışır. Yazmak için "Yetkili ilke eylemlerini çalıştır" izni gerekir ve kendi parolanızla onaylarsınız; görev hemen kuyruğa alınır.',
    'Quick Templates fill in a payload for a chosen job type, such as Run command, Create snapshot, Restore snapshot, Update agent, Uninstall agent, Install custom package, Uninstall EXE or Reconcile software inventory.' => 'Hızlı Şablonlar, Komut çalıştır, Anlık görüntü oluştur, Anlık görüntüyü geri yükle, Ajanı güncelle, Ajanı kaldır, Özel paket kur, EXE kaldır veya Yazılım envanterini eşitle gibi seçilen bir görev türü için yükü doldurur.',
    'Archive and clear completed saves a snapshot and clears completed jobs. Archive and clear all does the same for all jobs.' => '"Tamamlananları arşivle ve temizle" bir anlık görüntü kaydeder ve tamamlanan görevleri temizler. "Tümünü arşivle ve temizle" aynı işlemi tüm görevler için yapar.',
    'Statuses: pending, acked, running, completed, failed, not compliant, cancelled, expired.' => 'Durumlar: bekliyor, alındı, çalışıyor, tamamlandı, başarısız, uyumsuz, iptal edildi, süresi doldu.',
    'Archive and clear all cannot be undone in the interface.' => '"Tümünü arşivle ve temizle" işlemi arayüzde geri alınamaz.',
    'Leaving the domain cannot be re-run here.' => 'Etki alanından ayrılma buradan yeniden çalıştırılamaz.',

    // Groups: confirm dialog and flash messages.
    'Delete group "#"? Members will be detached and cleanup jobs will be queued.' => '"#" grubu silinsin mi? Üyeler gruptan ayrılacak ve temizleme görevleri kuyruğa alınacak.',
    'Group deleted. Queued # policy remove job(s), # policy reconcile job(s), and # package uninstall job(s).' => 'Grup silindi. # ilke kaldırma görevi, # ilke eşitleme görevi ve # paket kaldırma görevi kuyruğa alındı.',
    'Bulk group assignment complete. Added # device(s), queued # policy job(s), # package run(s).' => 'Toplu grup ataması tamamlandı. # cihaz eklendi, # ilke görevi ve # paket çalıştırması kuyruğa alındı.',
    'Device added to group. Queued # policy job(s) and # package run(s).' => 'Cihaz gruba eklendi. # ilke görevi ve # paket çalıştırması kuyruğa alındı.',
    'Device removed from group. Queued # policy remove job(s), # policy reconcile job(s), and # uninstall job(s).' => 'Cihaz gruptan çıkarıldı. # ilke kaldırma görevi, # ilke eşitleme görevi ve # kaldırma görevi kuyruğa alındı.',
    'Policy removed from group. Queued # remove policy job(s) and # reconcile job(s).' => 'İlke gruptan kaldırıldı. # ilke kaldırma görevi ve # eşitleme görevi kuyruğa alındı.',
    'Package assigned to group and deployment queued. Runs: #.' => 'Paket gruba atandı ve dağıtım kuyruğa alındı. Çalıştırma sayısı: #.',
    'Package removed from group. Queued # uninstall job(s) to current group devices.' => 'Paket gruptan kaldırıldı. Gruptaki mevcut cihazlar için # kaldırma görevi kuyruğa alındı.',

    // Packages and policies: flash messages.
    'Package created.' => 'Paket oluşturuldu.',
    'Package deleted. Queued # uninstall job(s).' => 'Paket silindi. # kaldırma görevi kuyruğa alındı.',
    'Package version deleted. Queued # uninstall job(s).' => 'Paket sürümü silindi. # kaldırma görevi kuyruğa alındı.',
    'Package deploy queued. Jobs: #, runs: #.' => 'Paket dağıtımı kuyruğa alındı. Görev sayısı: #, çalıştırma sayısı: #.',
    'Policy deleted.' => 'İlke silindi.',
    'Policy version deleted. Queued # reconcile job(s).' => 'İlke sürümü silindi. # eşitleme görevi kuyruğa alındı.',
    'Edit this policy\'s settings and manage its versions below.' => 'Bu ilkenin ayarlarını düzenleyin ve sürümlerini aşağıdan yönetin.',
    'Add versions of this software package and review its rollouts below.' => 'Bu yazılım paketine sürüm ekleyin ve dağıtımlarını aşağıdan inceleyin.',
    'Apply command' => 'Uygulama komutu',
    'Remove command' => 'Kaldırma komutu',
    'Apply command (example: reg add HKLM\\...)' => 'Uygulama komutu (örnek: reg add HKLM\\...)',
    'Remove command (example: reg delete HKLM\\... /v NoDrives /f)' => 'Kaldırma komutu (örnek: reg delete HKLM\\... /v NoDrives /f)',
    'A dynamic group needs at least one condition, for example OU of the computer is in or below /Campus/Lab 1.' => 'Dinamik bir grubun en az bir koşulu olmalıdır; örneğin bilgisayarın OU\'su /Campus/Lab 1 içinde veya altında.',

    // Package detection types as words.
    'MSI product code' => 'MSI ürün kodu',
    'File version' => 'Dosya sürümü',
    'How the PC checks that the app is installed. File: a file path. MSI product code: for example {23170F69-40C1-2702-2409-000001000000}. Registry value: key path|value name|expected value. File version: file path|minimum version.' => "PC'nin uygulamanın kurulu olduğunu nasıl denetlediği. Dosya: bir dosya yolu. MSI ürün kodu: örneğin {23170F69-40C1-2702-2409-000001000000}. Kayıt defteri değeri: anahtar yolu|değer adı|beklenen değer. Dosya sürümü: dosya yolu|en düşük sürüm.",

    // Policy categories.
    'Education / application control' => 'Eğitim / uygulama denetimi',
    'Education / lab lockdown' => 'Eğitim / laboratuvar kilitleme',
    'Education / local accounts' => 'Eğitim / yerel hesaplar',
    'Education / maintenance' => 'Eğitim / bakım',
    'Education / network security' => 'Eğitim / ağ güvenliği',
    'Education / non persistent' => 'Eğitim / kalıcı olmayan oturum',
    'Education / shared device' => 'Eğitim / ortak cihaz',
    'Operations / baseline' => 'Operasyon / temel yapılandırma',
    'Operations / maintenance' => 'Operasyon / bakım',
    'Operations / restore' => 'Operasyon / geri yükleme',
    'Operations / time' => 'Operasyon / saat',
    'Security / antimalware' => 'Güvenlik / kötü amaçlı yazılımdan koruma',
    'Security / application control' => 'Güvenlik / uygulama denetimi',
    'Security / device control' => 'Güvenlik / aygıt denetimi',
    'Security / encryption' => 'Güvenlik / şifreleme',
    'Security / endpoint hardening' => 'Güvenlik / uç nokta sıkılaştırma',
    'Security / local accounts' => 'Güvenlik / yerel hesaplar',
    'Security / network' => 'Güvenlik / ağ',
    'Security / privacy' => 'Güvenlik / gizlilik',
    'Security / remote access' => 'Güvenlik / uzaktan erişim',
    'Update / Windows Update' => 'Güncelleme / Windows Update',
];
