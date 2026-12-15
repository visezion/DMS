<?php

// Sixth GUI test round: classrooms (time zones, lab profile summary) and the lockdown policy page.
// Format: 'English phrase as rendered (numbers as #)' => 'Türkçe'.
return [
    'Times are shown in the time zone' => 'Saatler şu saat diliminde gösterilir:',
    'Times are shown in the time zone of your browser:' => 'Saatler tarayıcınızın saat diliminde gösterilir:',
    '(time zone of your browser)' => '(tarayıcınızın saat dilimi)',
    'Sessions by room and time. When a session starts, its room profile is applied to the room\'s PCs; when it ends, the profile is taken off and the PCs are cleaned up. Times are in the organization\'s time zone, or in your browser\'s when none is set.' => 'Oturumların oda ve saate göre listesi. Bir oturum başladığında oda profili odadaki PC’lere uygulanır; bittiğinde profil kaldırılır ve PC’ler temizlenir. Saatler kurumun saat dilimindedir; tanımlı değilse tarayıcınızın saat dilimi kullanılır.',
    'Change or remove this policy' => 'Bu ilkeyi değiştirin veya kaldırın',
    'The list of allowed apps only grows: allow a program or folder from the' => 'İzin verilen uygulamalar listesi yalnızca büyür: bir programa veya klasöre şuradan izin verin:',
    'Application control overview' => 'Uygulama denetimi genel görünümü',
    '(blocked programs list). Every change appears as a new revision in the history above.' => '(engellenen programlar listesi). Her değişiklik yukarıdaki geçmişte yeni bir revizyon olarak görünür.',
    'To loosen or stop blocking, use "Back to audit" above. Nothing is blocked in audit mode.' => 'Engellemeyi gevşetmek veya durdurmak için yukarıdaki "Denetime dön" düğmesini kullanın. Denetim kipinde hiçbir şey engellenmez.',
    'To take application control off a PC, open the PC from the table above and use "Remove application control from this PC". A policy cannot be deleted here, because deleting it would leave the PCs with rules that DMS can no longer change.' => 'Bir PC\'den uygulama denetimini kaldırmak için PC\'yi yukarıdaki tablodan açın ve "Uygulama denetimini bu PC\'den kaldır" seçeneğini kullanın. İlke burada silinemez; silinirse PC\'lerde DMS\'in artık değiştiremeyeceği kurallar kalırdı.',
    'Times are shown in the organization time zone (Settings, Organization). When none is set, your browser\'s time zone is used for the times you type and the times shown, and the zone is named on the page. Sessions are stored in UTC.' => 'Saatler kurumun saat diliminde gösterilir (Ayarlar, Kurum). Tanımlı değilse yazdığınız ve gösterilen saatler için tarayıcınızın saat dilimi kullanılır ve dilim sayfada belirtilir. Oturumlar UTC olarak saklanır.',
    'Repeating sessions keep the same UTC time, so their local time moves by an hour when daylight saving time starts or ends. Set the organization time zone under Settings to keep them at their local time.' => 'Tekrarlanan oturumlar aynı UTC saatini korur; bu yüzden yaz saati başladığında veya bittiğinde yerel saatleri bir saat kayar. Yerel saatlerinde kalmaları için Ayarlar altında kurumun saat dilimini belirleyin.',
];
