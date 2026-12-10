<?php

// Fifth GUI test round: platform pages (helpdesk, intelligence, automation, settings, integrations, docs).
// Format: 'English phrase as rendered (numbers as #)' => 'Türkçe'.
return [
    // AI helpers (the answers stay English and say so; the labels and fixed messages are Turkish)
    'Rule-based answer' => 'Kural tabanlı yanıt',
    'AI proposal (not applied)' => 'Yapay zekâ önerisi (uygulanmadı)',
    'Saved as an internal draft comment on the ticket. Only a person can publish it.' => 'Talepte dahili bir taslak yorum olarak kaydedildi. Onu yalnızca bir kişi yayımlayabilir.',
    'Open the draft to review it' => 'Taslağı incelemek için açın',
    'No template matches that description. Start from one of the three templates and edit it.' => 'Hiçbir şablon bu açıklamayla eşleşmiyor. Üç şablondan birinden başlayıp düzenleyin.',
    'Choose a device first.' => 'Önce bir cihaz seçin.',
    'Choose a patch run first.' => 'Önce bir yama çalıştırması seçin.',
    'Choose a workflow run first.' => 'Önce bir iş akışı çalıştırması seçin.',
    'Choose a ticket first.' => 'Önce bir destek talebi seçin.',
    'Describe what the workflow should do.' => 'İş akışının ne yapması gerektiğini yazın.',

    // Workflow pages
    'Workflow run' => 'İş akışı çalıştırması',
    'Mark pre-approved' => 'Önceden onaylı olarak işaretle',
    'Remove pre-approval' => 'Önceden onayı kaldır',
    'Pre-approval removed.' => 'Önceden onay kaldırıldı.',

    // Settings
    'APP_URL must start with https:// to enforce HTTPS.' => 'HTTPS’i zorunlu kılmak için APP_URL, https:// ile başlamalıdır.',

    // Integrations: connector test results
    'The server answered on that port.' => 'Sunucu bu bağlantı noktasında yanıt verdi.',
    'Reached PaperCut.' => 'PaperCut’a ulaşıldı.',
    'Reached PaperCut (# users).' => 'PaperCut’a ulaşıldı (# kullanıcı).',
    'Signed in to LibreNMS; # device(s) listed.' => 'LibreNMS’e oturum açıldı; # cihaz listelendi.',

    // Docs: runbooks
    'Commands and file names stay exactly as written, so they can be copied as they are.' => 'Komutlar ve dosya adları yazıldığı gibi kalır; böylece olduğu gibi kopyalanabilir.',
    // Assistant: textarea placeholder
    'Example: Which endpoints need action now, and what can be safely remediated without approval?' => 'Örnek: Hangi uç noktalar şimdi işlem gerektiriyor ve hangileri onaysız güvenle düzeltilebilir?',
];
