<?php

// Seventh GUI test round: helpdesk, intelligence, automation workflows, security hardening and the header search.
// Format: 'English phrase as rendered (numbers as #)' => 'Türkçe'.
return [
    // Helpdesk
    'Choose a person from the directory or type an e-mail address.' => 'Dizinden bir kişi seçin veya bir e-posta adresi yazın.',

    // Page help and the docs changelog for this round
    'The requester must be a person from the directory or a valid e-mail address. Anything else is refused with a message under the field.' => 'Talep eden, dizinden bir kişi veya geçerli bir e-posta adresi olmalıdır. Başka bir değer, alanın altında bir iletiyle reddedilir.',
    'Start from an example: pick a ready workflow to fill the text box. It replaces what is in the box, and you can edit it afterwards.' => 'Örnekle başla: metin kutusunu doldurmak için hazır bir iş akışı seçin. Kutudaki içeriği değiştirir, sonrasında düzenleyebilirsiniz.',
    'Available actions: the list of step actions you can use, shown next to the editor.' => 'Kullanılabilir eylemler: kullanabileceğiniz adım eylemlerinin listesi, düzenleyicinin yanında gösterilir.',
    'Devices: which devices a run uses without a chosen device, and a warning when more devices match than the workflow limit allows.' => 'Cihazlar: cihaz seçilmeden başlatılan bir çalıştırmanın hangi cihazları kullanacağı ve iş akışı sınırının izin verdiğinden fazla cihaz eşleştiğinde bir uyarı.',
    'A run with more devices than the limit of the workflow does not start at all: it is not cut to the first devices. Raise the limit on purpose or narrow the targets.' => 'İş akışının sınırından fazla cihazı olan bir çalıştırma hiç başlamaz: ilk cihazlara indirilmez. Sınırı bilerek yükseltin veya hedefleri daraltın.',
    '0.13.0: Quick search finds PCs and tickets, workflow examples, clearer helpdesk and autonomy pages.' => '0.13.0: Hızlı arama bilgisayarları ve destek taleplerini buluyor, iş akışı örnekleri, daha anlaşılır destek masası ve özerklik sayfaları.',
    '- New: the quick search (Ctrl K) now also finds PCs by host name or serial number and helpdesk tickets by number or subject, up to five of each, and only the ones you may open.' => '- Yeni: hızlı arama (Ctrl K) artık bilgisayarları ana bilgisayar adı veya seri numarasıyla, destek taleplerini numara veya konuyla da buluyor; her birinden en çok beş sonuç ve yalnızca açmanıza izin verilenler.',
    '- New: New workflow has a Start from an example list that fills the editor, and the Available actions list stands next to it. A workflow page now says which devices a run would use and warns when more devices match than the workflow limit allows (such a run does not start).' => '- Yeni: Yeni iş akışı sayfasında düzenleyiciyi dolduran bir Örnekle başla listesi var ve Kullanılabilir eylemler listesi onun yanında duruyor. İş akışı sayfası artık bir çalıştırmanın hangi cihazları kullanacağını söylüyor ve iş akışı sınırının izin verdiğinden fazla cihaz eşleştiğinde uyarıyor (böyle bir çalıştırma başlamaz).',
    '- Fixed: a new ticket refuses a requester that is neither a directory person nor an e-mail address, the ticket page breadcrumb ends with the ticket number, and the ticket history uses the same words as the ticket header.' => '- Düzeltildi: yeni bir talep, ne dizinden bir kişi ne de e-posta adresi olan bir talep edeni reddeder; talep sayfasının yol izi talep numarasıyla biter ve talep geçmişi, talep başlığıyla aynı sözcükleri kullanır.',
    '- Fixed: the autonomy simulation says Blocked by policy when the policy blocks every proposed action, shows confidence as a rounded percentage, and form errors appear under their field. The language, theme and security score are reachable from the account menu on small screens. /admin/intelligence opens the first intelligence page you may use.' => '- Düzeltildi: özerklik benzetimi, ilke önerilen tüm eylemleri engellediğinde İlke tarafından engellendi der, güveni yuvarlanmış yüzde olarak gösterir ve form hataları ilgili alanın altında görünür. Dil, tema ve güvenlik puanına küçük ekranlarda hesap menüsünden ulaşılır. /admin/intelligence, kullanabileceğiniz ilk istihbarat sayfasını açar.',

    // Header quick search (PCs and tickets) and the account menu on small screens
    'Search pages, settings, PCs and tickets' => 'Sayfalarda, ayarlarda, bilgisayarlarda ve destek taleplerinde ara',
    'PC' => 'Bilgisayar',

    // Intelligence
    'Choose a scope, or set the scope type to Global.' => 'Bir kapsam seçin veya kapsam türünü Genel olarak ayarlayın.',
    'Policies that allow DMS to act on its own.' => 'DMS’in kendi başına işlem yapmasına izin veren ilkeler.',
    'Technical name' => 'Teknik ad',
    'Blocked by policy' => 'İlke tarafından engellendi',
    'DMS will not run the proposed action. A person has to investigate by hand.' => 'DMS önerilen eylemi çalıştırmaz. Bir kişi konuyu elle incelemelidir.',
    'Preview confidence, rationale, and execution mode before allowing autonomous actions.' => 'Otonom eylemlere izin vermeden önce güveni, gerekçeyi ve yürütme kipini önizleyin.',
    'Stays a recommendation' => 'Öneri olarak kalır',

    // Automation: new workflow page
    'Start from an example' => 'Örnekle başla',
    'Choose an example to fill the editor' => 'Düzenleyiciyi doldurmak için bir örnek seçin',
    'Use this example' => 'Bu örneği kullan',
    'Choosing an example replaces what is in the editor. You can edit it afterwards.' => 'Bir örnek seçmek düzenleyicideki içeriği değiştirir. Sonrasında düzenleyebilirsiniz.',
    'A workflow is one JSON object. It has a name, a trigger, optional targets and limits, and a list of steps. Each step has an id and an action; the box below starts with a working example. The actions you can use are listed next to the editor.' => 'Bir iş akışı tek bir JSON nesnesidir. Bir adı, bir tetikleyicisi, isteğe bağlı hedefleri ve sınırları, ayrıca bir adım listesi vardır. Her adımın bir kimliği ve bir eylemi vardır; aşağıdaki kutu çalışan bir örnekle başlar. Kullanabileceğiniz eylemler düzenleyicinin yanında listelenir.',
    'Say hello (manual)' => 'Merhaba de (elle)',
    'One notification when someone starts it. The smallest workflow, good for trying a dry run.' => 'Biri başlattığında tek bir bildirim gönderir. En küçük iş akışı, deneme çalıştırması için uygundur.',
    'Weekly reminder and ticket' => 'Haftalık hatırlatma ve destek talebi',
    'Every Monday at 08:00: notify the team and open one ticket. Changes nothing on devices.' => 'Her pazartesi 08:00’de: ekibi bilgilendirir ve bir destek talebi açar. Cihazlarda hiçbir şeyi değiştirmez.',

    // Automation: workflow page, which devices a run uses
    'This workflow names no devices of its own. A run acts on the device you pick, or on the device of the event that starts it.' => 'Bu iş akışı kendi başına hiçbir cihaz belirtmez. Bir çalıştırma, seçtiğiniz cihaz üzerinde veya onu başlatan olayın cihazı üzerinde işlem yapar.',
    '# devices match but the limit is #. A run does not start with more devices than the limit: raise the limit on purpose or narrow the targets.' => '# cihaz eşleşiyor ancak sınır #. Çalıştırma, sınırdan fazla cihazla başlamaz: sınırı bilerek yükseltin veya hedefleri daraltın.',
    '# devices would run:' => '# cihaz çalışacak:',
];
