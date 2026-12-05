<?php

// Turkish dashboard text maintained by hand (new or changed text; the generated files are pages.php, docs.php and messages.php).
// Keys are the English text as rendered (whitespace collapsed); "#" stands for a number (#1, #2 to reorder).

return [
    'Open Agent Delivery' => 'Ajan Dağıtımını Aç',
    'Open Approval Center' => 'Onay Merkezini Aç',
    'Scope Type' => 'Kapsam Türü',
    'Close' => 'Kapat',
    'Open: #' => 'Açık: #',
    'Page # of # | Showing # / #' => 'Sayfa #1 / #2 | Gösterilen #3 / #4',
    'Showing #-# of #' => 'Gösterilen #1-#2 / #3',
    'Columns: # (entry number), Action, Entity (type and ID), Actor User, Actor Device and When.' => 'Sütunlar: # (kayıt numarası), Eylem, Nesne (tür ve kimlik), Eylemi Yapan Kullanıcı, Eylemi Yapan Cihaz ve Zaman.',

    // Imaging: setup checklist and the safety review.
    'Setup checklist' => 'Kurulum kontrol listesi',
    'The setup checklist at the top shows the next step and server problems (scheduler not running, low disk space, plain HTTP).' => 'Üstteki kurulum kontrol listesi bir sonraki adımı ve sunucu sorunlarını (zamanlayıcı çalışmıyor, disk alanı az, şifresiz HTTP) gösterir.',
    'New to Imaging? The' => 'İmajlamada yeni misiniz?',
    'at the top of Windows images shows the next step and server problems (scheduler not running, low disk space).' => 'Windows imajları sayfasının üstündeki bu liste bir sonraki adımı ve sunucu sorunlarını (zamanlayıcı çalışmıyor, disk alanı az) gösterir.',
    ': go to the PC; the logs are in . When you have checked it, press' => ': PC’ye gidin; günlükler şu konumdadır: . Kontrol ettikten sonra şuna basın:',
    'on the deployment so the PC can be re-imaged again. A PC that stays off fails by itself (nothing on it changed).' => '(dağıtımda); böylece PC yeniden imajlanabilir. Kapalı kalan bir PC kendiliğinden başarısız olur (üzerinde hiçbir şey değişmez).',
    'Windows images: setup checklist and safety review.' => 'Windows imajları: kurulum kontrol listesi ve güvenlik incelemesi.',
    '- Windows images opens with a setup checklist: the next step (boot environment, image, approval, PCs ready, pilot) and server problems (scheduler not running, low disk space, plain HTTP, no wimlib), each with a link to fix it.' => '- Windows imajları bir kurulum kontrol listesiyle açılır: bir sonraki adım (önyükleme ortamı, imaj, onay, hazır PC’ler, pilot) ve sunucu sorunları (zamanlayıcı çalışmıyor, disk alanı az, şifresiz HTTP, wimlib yok); her birinde düzeltme bağlantısı vardır.',
    '- Safer re-imaging after an independent review: late or repeated results can no longer restart a cancelled or finished re-image; a retired or deleted version is never put on a PC; deployments whose PC stays off fail by themselves; stalled ones can be closed; a cancelled armed PC can still come back; PCs need a hardware ID; versions in use cannot be deleted; USB kits count all their PCs. The agent (1.8.2) resumes and restarts reliably after its own restart and never loops on a broken download; the WinPE step (engine 0.7.2) never stops at a prompt, checks it found the right disk and never offers the USB stick as a target.' => '- Bağımsız bir incelemeden sonra daha güvenli yeniden imajlama: geç gelen veya tekrarlanan sonuçlar artık iptal edilmiş ya da bitmiş bir yeniden imajlamayı yeniden başlatamaz; kullanımdan kaldırılmış veya silinmiş bir sürüm hiçbir PC’ye kurulmaz; PC’si kapalı kalan dağıtımlar kendiliğinden başarısız olur; takılan dağıtımlar kapatılabilir; iptal edilen ancak hazırlanmış bir PC yine de geri dönebilir; PC’lerin donanım kimliği olmalıdır; kullanımdaki sürümler silinemez; USB kitleri tüm PC’lerini sayar. Ajan (1.8.2) kendi yeniden başlatmasından sonra güvenilir biçimde kaldığı yerden devam eder ve yeniden başlatır, bozuk bir indirmede asla döngüye girmez; WinPE adımı (motor 0.7.2) asla bir komut isteminde durmaz, doğru diski bulduğunu denetler ve USB çubuğunu asla hedef olarak sunmaz.',
    'The whole dashboard in Turkish.' => 'Panonun tamamı Türkçe.',
    '- Every page, help panel, message and this handbook are now available in Turkish (Profile, Language). The translation keeps product names, commands and file names as they are, uses proper Turkish letters, and no longer changes parts of longer words. A test checks every page so new text cannot stay English.' => '- Her sayfa, yardım paneli, ileti ve bu el kitabı artık Türkçe olarak kullanılabilir (Profil, Dil). Çeviri ürün adlarını, komutları ve dosya adlarını olduğu gibi bırakır, doğru Türkçe harfleri kullanır ve artık daha uzun kelimelerin parçalarını değiştirmez. Bir test her sayfayı denetler; böylece yeni metinler İngilizce kalamaz.',
    'Next:' => 'Sonraki:',
    '(optional)' => '(isteğe bağlı)',
    'Imaging is set up; the optional checks below improve it.' => 'İmajlama kuruldu; aşağıdaki isteğe bağlı denetimler kurulumu iyileştirir.',
];
