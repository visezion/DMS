<?php

// GUI test round 5, infrastructure group: sealed agent page, relay certificate fields, room cards.
// Keys are the English text as rendered (whitespace collapsed); a "#" stands for a number that is put back in order.
return [
    // ---- Imaging: sealed agent ----
    'Show token' => 'Belirteci göster',
    'Anyone with this token can enrol PCs into' => 'Bu belirtece sahip olan herkes şu gruba PC kaydedebilir:',
    'the group' => 'grup',
    'This stays so until the profile expires or is revoked. It is baked into every image sealed with it: revoke the profile if an image leaks.' => 'Bu durum profilin süresi dolana veya profil iptal edilene kadar sürer. Belirteç, onunla mühürlenen her imajın içine gömülüdür: bir imaj sızarsa profili iptal edin.',
    'Type SEAL to confirm' => 'Onaylamak için SEAL yazın',
    'Type the word SEAL in capital letters, in English, whatever the language of the page.' => 'SEAL sözcüğünü büyük harflerle ve İngilizce olarak yazın; sayfanın dili ne olursa olsun bu sözcük değişmez.',

    // ---- Relays ----
    'The certificate serial number must be hexadecimal (digits 0-9 and letters A-F, optionally separated by colons).' => 'Sertifika seri numarası onaltılık olmalıdır (0-9 rakamları ve A-F harfleri; isteğe bağlı olarak iki nokta üst üste ile ayrılmış).',
    'The SHA-256 fingerprint must be 64 hexadecimal characters (digits 0-9 and letters A-F), optionally written as 32 pairs separated by colons.' => 'SHA-256 parmak izi 64 onaltılık karakter olmalıdır (0-9 rakamları ve A-F harfleri); isteğe bağlı olarak iki nokta üst üste ile ayrılmış 32 çift biçiminde yazılabilir.',

    // ---- Classrooms ----
    '# seats' => '# koltuk',
];
