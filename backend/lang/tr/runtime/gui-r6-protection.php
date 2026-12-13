<?php

// Sixth GUI test round: Workstation Protection pages (inline form errors, services banner, plain labels for internal identifiers).
// Format: 'English phrase as rendered (numbers as #)' => 'Türkçe'.
return [
    // Maintenance schedule and blackout validation (shown under the field and in the summary)
    'The description must be text of at most # characters.' => 'Açıklama en çok # karakterlik bir metin olmalıdır.',
    'Choose what the schedule applies to: all devices, a group or one device.' => 'Takvimin neye uygulanacağını seçin: tüm cihazlar, bir grup veya tek bir cihaz.',
    'This option must be on or off.' => 'Bu seçenek açık veya kapalı olmalıdır.',
    'A failed maintenance always returns the device to its protected mode.' => 'Başarısız bir bakım, cihazı her zaman korumalı moduna geri döndürür.',
    'Restart delay must be a whole number of seconds from # to #.' => 'Yeniden başlatma gecikmesi # ile # arasında tam sayıda saniye olmalıdır.',
    'Devices at once must be a whole number from # to #.' => 'Aynı anda cihaz sayısı # ile # arasında bir tam sayı olmalıdır.',
    'The restart message needs a title and a text.' => 'Yeniden başlatma iletisi için bir başlık ve bir metin gerekir.',
    'The message title must be at most # characters.' => 'İleti başlığı en çok # karakter olmalıdır.',
    'The message text must be at most # characters.' => 'İleti metni en çok # karakter olmalıdır.',
    'The schedule would never run again because the end date has already passed.' => 'Bitiş tarihi geçtiği için takvim bir daha hiç çalışmaz.',
    'Choose how often the schedule repeats.' => 'Takvimin ne sıklıkla tekrarlanacağını seçin.',
    'Choose at least one day of the week.' => 'Haftanın en az bir gününü seçin.',
    'Days of the week may only be Monday to Sunday.' => 'Haftanın günleri yalnızca Pazartesi ile Pazar arasında olabilir.',
    'Day of month must be a whole number from # to # (months with fewer days run on their last day).' => 'Ayın günü # ile # arasında bir tam sayı olmalıdır (daha az günü olan aylarda son günde çalışır).',
    'The end date must be a date.' => 'Bitiş tarihi bir tarih olmalıdır.',
    'The end date cannot be before the start date.' => 'Bitiş tarihi başlangıç tarihinden önce olamaz.',
    'The start date must be a date.' => 'Başlangıç tarihi bir tarih olmalıdır.',
    'Every N must be # for a one-time schedule.' => 'Tek seferlik takvimde “Her N” değeri # olmalıdır.',
    'Every N must be a whole number from # to # for a daily schedule.' => 'Günlük takvimde “Her N” değeri # ile # arasında bir tam sayı olmalıdır.',
    'Every N must be a whole number from # to # for a weekly schedule.' => 'Haftalık takvimde “Her N” değeri # ile # arasında bir tam sayı olmalıdır.',
    'Every N must be a whole number from # to # for a monthly schedule.' => 'Aylık takvimde “Her N” değeri # ile # arasında bir tam sayı olmalıdır.',
    'Window length must be between # and # minutes.' => 'Pencere uzunluğu # ile # dakika arasında olmalıdır.',
    'The time zone must be a valid IANA time zone such as Europe/Nicosia.' => 'Saat dilimi, Europe/Nicosia gibi geçerli bir IANA saat dilimi olmalıdır.',
    'Enter a valid start date and time.' => 'Geçerli bir başlangıç tarihi ve saati girin.',
    'Enter a valid end date and time.' => 'Geçerli bir bitiş tarihi ve saati girin.',
    'The end must be after the start.' => 'Bitiş, başlangıçtan sonra olmalıdır.',
    'Choose what the blackout applies to: all devices, a group or one device.' => 'Yasak döneminin neye uygulanacağını seçin: tüm cihazlar, bir grup veya tek bir cihaz.',
    'The reason must be text of at most # characters.' => 'Gerekçe en çok # karakterlik bir metin olmalıdır.',
    'Enabled must be on or off.' => '“Etkin” seçeneği açık veya kapalı olmalıdır.',

    // Local console password
    'Enter the password.' => 'Parolayı girin.',
    'Repeat the password.' => 'Parolayı tekrar girin.',
    'The two passwords do not match.' => 'İki parola eşleşmiyor.',

    // Services banner
    'Address' => 'Adres',
    'Error reported by the system' => 'Sistemin bildirdiği hata',

    // Engine releases
    'Platform (operating system)' => 'Platform (işletim sistemi)',

    // Saved-data (persistent) space: plain sentences, the engine's code stays as small muted text
    'a device whose volume is frozen refuses the change.' => 'birimi dondurulmuş bir cihaz değişikliği reddeder.',
    'Thaw the device, change the spaces, then freeze again.' => 'Cihazın korumasını çözün, alanları değiştirin, sonra yeniden dondurun.',
    'The UWF provider does not support persistent spaces.' => 'UWF sağlayıcısı kalıcı alanları desteklemez.',
    'The engine also keeps its own' => 'Motor ayrıca kendi',
    'Sends a configuration command with one persistent space. The host volume must be thawed (a frozen device refuses the change). You review the devices first and see how many have a frozen volume.' => 'Tek bir kalıcı alan içeren bir yapılandırma komutu gönderir. Ana birimin çözülmüş olması gerekir (dondurulmuş bir cihaz değişikliği reddeder). Önce cihazları gözden geçirirsiniz ve kaçında birimin dondurulmuş olduğunu görürsünüz.',

    // Protection settings notes
    'the volume layout no longer matches the disk (rebuild it while thawed)' => 'birim düzeni artık diskle eşleşmiyor (çözülmüşken yeniden oluşturun)',
    'the engine state disk did not attach' => 'motor durum diski bağlanmadı',
    '. Both are critical and show the device as Error. Recovery of a machine that no longer boots is in the freeze recovery guide (WinRE: remove' => '. İkisi de kritiktir ve cihazı Hata olarak gösterir. Artık açılmayan bir makinenin kurtarılması dondurma kurtarma kılavuzundadır (WinRE: şunu kaldırın:',
    'is the choice for Windows Pro: Windows boots from a protected VHDX baseline plus a disposable differencing child, using only Microsoft-signed boot components. It is' => 'Windows Pro için seçimdir: Windows, korumalı bir VHDX taban görüntüsünden ve atılabilir bir fark diskinden, yalnızca Microsoft imzalı önyükleme bileşenleriyle açılır. Şu durumdadır:',
    'works only on editions that include it (Enterprise, Education, IoT). Provider ids in stored policies and reports never change.' => 'yalnızca bunu içeren sürümlerde (Enterprise, Education, IoT) çalışır. Kayıtlı ilkelerdeki ve raporlardaki sağlayıcı kimlikleri hiç değişmez.',

    // Protection policies page
    'On Windows Pro (most lab and office PCs) use DMS Native Protection' => 'Windows Pro üzerinde (çoğu laboratuvar ve ofis bilgisayarı) şunu kullanın: DMS Native Protection',
    ': it needs no driver certificate and no Microsoft UWF, but it is' => ': sürücü sertifikası ve Microsoft UWF gerektirmez, ancak',
    ', or' => ', veya',
    ', and BitLocker is not available with it. Microsoft UWF' => ', ve BitLocker onunla kullanılamaz. Microsoft UWF',
    'is the choice for Enterprise, Education and IoT editions, which include it.' => 'bunu içeren Enterprise, Education ve IoT sürümleri için doğru seçimdir.',
    'is experimental and not production-ready. BitLocker is not available with this provider.' => 'deneyseldir ve üretime hazır değildir. Bu sağlayıcıyla BitLocker kullanılamaz.',
    'Settings you can give it: the volume (C: only), how many baseline versions to keep (#-#)' => 'Verebileceğiniz ayarlar: birim (yalnızca C:), kaç taban görüntüsü sürümü saklanacağı (#-#)',
    ', the free-space warning and critical levels in MB' => ', MB cinsinden boş alan uyarı ve kritik düzeyleri',
    ', and folders kept outside the protected disk' => ' ve korumalı diskin dışında tutulan klasörler',
    '. No overlay, exclusions or persistent spaces.' => '. Katman, dışlama veya kalıcı alan yoktur.',
    'on editions that include UWF, or add a protection rule' => 'UWF içeren sürümlerde kullanın veya bir ilke sürümüne bir koruma kuralı',
    'to a policy version. Exclusions that would let system changes persist are rejected.' => 'ekleyin. Sistem değişikliklerinin kalıcı olmasına yol açacak dışlamalar reddedilir.',
    'A policy shows up here when one of its versions has a protection rule. Create one from the catalog preset on the Policies pages.' => 'Bir ilkenin sürümlerinden birinde koruma kuralı olduğunda ilke burada görünür. İlkeler sayfalarında katalog hazır ayarından bir tane oluşturun.',
    'Paste a protection configuration (JSON) to validate it, including the exclusion deny-list, without saving anything.' => 'Bir koruma yapılandırmasını (JSON) yapıştırın; hiçbir şey kaydedilmeden, dışlama yasak listesi dahil doğrulanır.',

    // Page help and docs
    'A refused form shows each problem in red under its field, in the same words as the field labels, and in a list at the top of the page.' => 'Reddedilen bir form, her sorunu alanın altında kırmızıyla, alan etiketleriyle aynı sözcüklerle ve sayfanın üstünde bir listede gösterir.',
    'Edit opens the schedule form. Delete removes the schedule after a confirmation; its run history is kept.' => 'Düzenle, takvim formunu açar. Sil, onaydan sonra takvimi kaldırır; çalışma geçmişi saklanır.',
    'A refused schedule or blackout form shows each problem under its field. A schedule can be deleted from its list row and from its own page.' => 'Reddedilen bir takvim veya yasak dönemi formu her sorunu alanının altında gösterir. Bir takvim, liste satırından ve kendi sayfasından silinebilir.',
    'Creating or deleting a persistent space changes the volume layout, so the host volume must be thawed' => 'Kalıcı bir alan oluşturmak veya silmek birim düzenini değiştirir, bu yüzden ana birimin çözülmüş olması gerekir',
];
