<?php

// Round 6 GUI findings (security and identity): release form error, policy validator, access flash messages, directory, audit and logon dates.
return [
    // Engine release form: the artifact-path message after "Paket yolu:" (R5-20, R5-22)
    'Must point to a file inside storage/app/protection-engine-releases/.' => 'storage/app/protection-engine-releases/ içindeki bir dosyayı göstermelidir.',

    // Policy "Validate": the key the admin typed stays inside the quotes as typed (R5-47)
    'Unknown workstation_protection setting "#".' => 'Bilinmeyen workstation_protection ayarı "#".',

    // Access flash messages (R5-48)
    'Role created.' => 'Rol oluşturuldu.',
    'Role deleted.' => 'Rol silindi.',
    'User updated.' => 'Kullanıcı güncellendi.',
    'User deleted.' => 'Kullanıcı silindi.',
    'User update could not be saved.' => 'Kullanıcı güncellemesi kaydedilemedi.',

    // Access users counters in a page without scopes (R5-52)
    'Users without a role' => 'Rolü olmayan kullanıcılar',
    'Tenant users' => 'Kiracı kullanıcıları',
    'users' => 'kullanıcı',

    // Directory person: refused "more details" lines (R5-50). The lines the admin typed follow in their own element.
    'These lines are not "#" (name: letters, digits, _ . -, at most #; at most # lines):' => 'Şu satırlar "ad = değer" biçiminde değil (ad: harf, rakam, _ . -, en çok #2 karakter; en çok #3 satır):',

    // Security keys page help (R5-51): the button is "Anahtar ekle"
    'Add a key: type a name, enter your password and press the "Add key" button. Your browser then asks you to use the key.' => 'Anahtar ekleme: bir ad yazın, parolanızı girin ve "Anahtar ekle" düğmesine basın. Tarayıcınız ardından anahtarı kullanmanızı ister.',

    // Logon activity filter messages (R5-53)
    'The "From" date is not a valid date and is not used.' => '"Başlangıç" tarihi geçerli bir tarih değil ve kullanılmıyor.',
    'The "To" date is not a valid date and is not used.' => '"Bitiş" tarihi geçerli bir tarih değil ve kullanılmıyor.',
    'The "To" date is before the "From" date, so the "To" date is not used. Swap the two dates.' => '"Bitiş" tarihi "Başlangıç" tarihinden önce olduğu için "Bitiş" tarihi kullanılmıyor. İki tarihi birbiriyle değiştirin.',
    'The time window is not one of the choices and is not used.' => 'Zaman aralığı seçeneklerden biri değil ve kullanılmıyor.',
];
