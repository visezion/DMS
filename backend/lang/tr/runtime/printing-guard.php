<?php

// Point and Print guard: refusals and the Group Policy printer driver setting.
return [
    'DMS does not offer "No": it would let users install printer drivers without an administrator (PrintNightmare). An existing GPO that still holds No is shown and flagged; choose Yes or Not configured to fix it.' => 'DMS "Hayır" seçeneğini sunmaz: kullanıcıların yönetici olmadan yazıcı sürücüsü yüklemesine izin verir (PrintNightmare). "Hayır" değerini hâlâ taşıyan bir GPO gösterilir ve işaretlenir; düzeltmek için Evet veya Yapılandırılmadı seçin.',
    '# - not offered any more, weakens security: choose another value' => '# - artık sunulmuyor, güvenliği zayıflatır: başka bir değer seçin',
    'not offered any more, weakens security: choose another value' => 'artık sunulmuyor, güvenliği zayıflatır: başka bir değer seçin',
    'must stay 0: any other value weakens Point and Print and allows driver installation without an administrator. DMS does not write it.' => '0 kalmalıdır: başka her değer Point and Print özelliğini zayıflatır ve yönetici olmadan sürücü yüklenmesine izin verir. DMS bunu yazmaz.',
    'must not be 0: that weakens print spooler security and lets standard users install print drivers. DMS does not write it (PrintNightmare, KB5005010).' => '0 olmamalıdır: yazdırma biriktiricisinin güvenliğini zayıflatır ve standart kullanıcıların yazıcı sürücüsü yüklemesine izin verir. DMS bunu yazmaz (PrintNightmare, KB5005010).',
    'is a Point and Print security setting and takes a number. DMS does not write it otherwise.' => 'bir Point and Print güvenlik ayarıdır ve sayı alır. DMS bunu başka biçimde yazmaz.',
];
