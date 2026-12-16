<?php

// Turkish dashboard text for the Endpoint intelligence, Automation, Security hardening and Platform (SaaS) page redesign.
// Keys are the English text as rendered (whitespace collapsed); "#" stands for a number.

return [
    // Hero states and shared pieces
    'No health scores yet' => 'Henüz sağlık puanı yok',
    'Critical devices need review' => 'Kritik cihazlar incelenmeli',
    'Some devices need review' => 'Bazı cihazlar incelenmeli',
    'All scored devices are healthy' => 'Puanlanan tüm cihazlar sağlıklı',
    'High-priority findings are open' => 'Yüksek öncelikli bulgular açık',
    'Open findings to review' => 'İncelenecek açık bulgular var',
    'No open findings' => 'Açık bulgu yok',

    // Fleet health
    'Devices appear here when their health score drops into warning, degraded or critical.' => 'Cihazların sağlık puanı uyarı, düşük veya kritik banda indiğinde burada görünür.',
    'Findings show up here when devices report a high or critical signal.' => 'Cihazlar yüksek veya kritik bir sinyal bildirdiğinde bulgular burada görünür.',

    // Risk dashboard
    'Confirm the signal is current' => 'Sinyalin güncel olduğunu doğrulayın',
    'Start with high and critical findings' => 'Yüksek ve kritik bulgularla başlayın',
    'Open the affected device' => 'Etkilenen cihazı açın',
    'Move into approvals or remediation' => 'Onaylara veya düzeltmeye geçin',
    'Scores appear after devices report telemetry. Open the health page to check data freshness.' => 'Puanlar, cihazlar telemetri bildirdikten sonra görünür. Veri güncelliğini görmek için sağlık sayfasını açın.',
    'Findings appear here when a device reports a risky signal.' => 'Bir cihaz riskli bir sinyal bildirdiğinde bulgular burada görünür.',
    'No device attached' => 'Bağlı cihaz yok',

    // Incidents
    'Critical incidents are open' => 'Kritik olaylar açık',
    'Incidents are open' => 'Açık olaylar var',
    'No open incidents' => 'Açık olay yok',
    'Start with critical incidents' => 'Kritik olaylarla başlayın',
    'Read the summary first' => 'Önce özeti okuyun',
    'Open the timeline' => 'Zaman çizelgesini açın',
    'Move to remediation if needed' => 'Gerekirse düzeltmeye geçin',
    'Incidents are created when related findings are grouped. Check the risk queue for open findings.' => 'Olaylar, ilgili bulgular gruplandığında oluşturulur. Açık bulgular için risk kuyruğuna bakın.',

    // Remediation
    'Plans are waiting for approval' => 'Planlar onay bekliyor',
    'Plans are running' => 'Planlar çalışıyor',
    'Nothing is waiting' => 'Bekleyen bir şey yok',
    'No remediation plans yet' => 'Henüz düzeltme planı yok',
    'Plans are created from the assistant or from autonomous decisions. Ask the assistant for a safe next step.' => 'Planlar asistandan veya otonom kararlardan oluşturulur. Asistandan güvenli bir sonraki adımı isteyin.',
    'Results appear here after a plan has been executed.' => 'Sonuçlar, bir plan çalıştırıldıktan sonra burada görünür.',

    // Approvals
    'The human checkpoint before higher-impact response actions are allowed to run' => 'Daha etkili yanıt eylemlerinin çalışmasına izin verilmeden önceki insan denetim noktası',
    'Review each request and approve or reject it.' => 'Her isteği inceleyin, onaylayın veya reddedin.',
    'Requests are waiting a long time' => 'İstekler uzun süredir bekliyor',
    'Requests are waiting for a decision' => 'İstekler karar bekliyor',
    'Nothing is waiting for a decision' => 'Karar bekleyen bir şey yok',
    'No approval requests yet.' => 'Henüz onay isteği yok.',
    'Requests appear here when a response action needs a person to decide.' => 'Bir yanıt eylemi için bir kişinin karar vermesi gerektiğinde istekler burada görünür.',

    // Action history
    'Some actions failed' => 'Bazı eylemler başarısız oldu',
    'No failed actions' => 'Başarısız eylem yok',
    'No actions have run yet' => 'Henüz çalışan eylem yok',
    'Results appear here after a remediation plan has been executed.' => 'Sonuçlar, bir düzeltme planı çalıştırıldıktan sonra burada görünür.',
    'Reversible actions store a rollback entry here.' => 'Geri alınabilir eylemler burada bir geri alma kaydı saklar.',

    // Autonomy
    'Control how much the platform can act on its own' => 'Platformun kendi başına ne kadar işlem yapabileceğini denetleyin',
    'Autonomy policies define where automation is allowed, how aggressive it can be, and how many actions can run at the same time. Use this page to keep automation useful but controlled.' => 'Özerklik ilkeleri, otomasyona nerede izin verildiğini, ne kadar agresif olabileceğini ve aynı anda kaç eylemin çalışabileceğini belirler. Otomasyonu yararlı ama denetimli tutmak için bu sayfayı kullanın.',
    'Automation is allowed by at least one policy' => 'Otomasyona en az bir ilke izin veriyor',
    'No active policy: nothing runs on its own' => 'Etkin ilke yok: hiçbir şey kendi kendine çalışmaz',
    'No autonomous action.' => 'Otonom eylem yok.',
    'Recommend only, operator decides.' => 'Yalnızca önerir, operatör karar verir.',
    'Some actions can progress with tighter controls.' => 'Bazı eylemler daha sıkı denetimlerle ilerleyebilir.',
    'The platform can act automatically within policy boundaries.' => 'Platform, ilke sınırları içinde otomatik işlem yapabilir.',
    'Without a policy, nothing runs on its own. Save a policy to set the first boundary.' => 'İlke olmadan hiçbir şey kendi kendine çalışmaz. İlk sınırı belirlemek için bir ilke kaydedin.',

    // Autonomous response
    'Newest first. Open a decision to see its rationale and evidence.' => 'En yeniler önce. Gerekçesini ve kanıtını görmek için bir karar açın.',
    'Decisions appear when a trigger is evaluated. Try the simulation to see how a policy would decide.' => 'Kararlar, bir tetikleyici değerlendirildiğinde görünür. Bir ilkenin nasıl karar vereceğini görmek için simülasyonu deneyin.',
    'Without a policy, decisions stay recommendations. Create one to set when automation may act.' => 'İlke olmadan kararlar öneri olarak kalır. Otomasyonun ne zaman işlem yapabileceğini belirlemek için bir ilke oluşturun.',
    'Create a mapping to connect a finding type to the actions DMS may propose.' => 'Bir bulgu türünü DMS’nin önerebileceği eylemlere bağlamak için bir eşleme oluşturun.',
    'Safety class, approval mode, supported targets and execution strategy of every autonomous action.' => 'Her otonom eylemin güvenlik sınıfı, onay modu, desteklenen hedefleri ve çalıştırma stratejisi.',

    // Device pages and incident timeline
    'No health score yet' => 'Henüz sağlık puanı yok',
    'The breakdown appears after the next health score is calculated.' => 'Döküm, bir sonraki sağlık puanı hesaplandığında görünür.',
    'Findings appear here when this device reports a risky signal.' => 'Bu cihaz riskli bir sinyal bildirdiğinde bulgular burada görünür.',
    'Outcomes appear here after a remediation plan runs on this device.' => 'Sonuçlar, bu cihazda bir düzeltme planı çalıştıktan sonra burada görünür.',
    'This device has an open incident' => 'Bu cihazın açık bir olayı var',
    'Generated summaries' => 'Oluşturulan özetler',
    'Narrative Versions' => 'Anlatı sürümleri',
    'No incident narratives built yet.' => 'Henüz olay anlatısı oluşturulmadı.',
    'A summary is written once the timeline has enough events.' => 'Zaman çizelgesinde yeterli olay olduğunda bir özet yazılır.',
    'No timeline events are attached yet.' => 'Henüz zaman çizelgesine bağlı olay yok.',
    'Events appear here as findings and actions are linked to this incident.' => 'Bulgular ve eylemler bu olaya bağlandıkça olaylar burada görünür.',
    'Live preview generated' => 'Canlı önizleme oluşturuldu',
    'Behavior events' => 'Davranış olayları',
    'Jump to a section' => 'Bir bölüme git',

    // Remediation plan guidance
    'Approve this plan before execution can begin.' => 'Çalıştırma başlamadan önce bu planı onaylayın.',
    'Execution is in progress. Monitor result updates before making more changes.' => 'Çalıştırma sürüyor. Başka değişiklik yapmadan önce sonuç güncellemelerini izleyin.',
    'This plan is ready for execution when you confirm the target and action list.' => 'Hedefi ve eylem listesini onayladığınızda bu plan çalıştırılmaya hazırdır.',
    'Review the related results and consider rollback or manual intervention.' => 'İlgili sonuçları inceleyin ve geri alma veya elle müdahaleyi düşünün.',
    'Approve this plan' => 'Bu planı onaylayın',
    'A human decision is required before it can run.' => 'Çalışmadan önce bir insan kararı gerekir.',
    'Execute when ready' => 'Hazır olunca çalıştırın',
    'The plan has passed review and is ready to run.' => 'Plan incelemeden geçti ve çalıştırılmaya hazır.',
    'Monitor progress' => 'İlerlemeyi izleyin',
    'Wait for results before retrying or changing direction.' => 'Yeniden denemeden veya yön değiştirmeden önce sonuçları bekleyin.',
    'Review the failure' => 'Hatayı inceleyin',
    'Check the result log and decide whether rollback is needed.' => 'Sonuç günlüğüne bakın ve geri almanın gerekip gerekmediğine karar verin.',
    'No actions attached yet.' => 'Henüz bağlı eylem yok.',
    'View evidence' => 'Kanıtı göster',

    // Automation
    'Workflows run on a schedule, on a DMS event or by hand. Anything that changes protection, power or software waits for a person\'s approval, and every step is recorded.' => 'İş akışları bir zamanlamayla, bir DMS olayında veya elle çalışır. Korumayı, gücü veya yazılımı değiştiren her şey bir kişinin onayını bekler ve her adım kaydedilir.',
    'Runs are waiting for an approval' => 'Çalıştırmalar onay bekliyor',
    'No run is waiting for an approval' => 'Onay bekleyen çalıştırma yok',
    'Waiting for an approval' => 'Onay bekliyor',
    'A workflow is a list of steps that runs on a schedule, on an event or by hand.' => 'İş akışı; bir zamanlamayla, bir olayda veya elle çalışan adımlar listesidir.',
    'Runs appear here as soon as a workflow starts.' => 'Bir iş akışı başlar başlamaz çalıştırmalar burada görünür.',
    'Try a dry run first: it shows what the workflow would do without changing anything.' => 'Önce bir deneme çalıştırması yapın: iş akışının hiçbir şeyi değiştirmeden ne yapacağını gösterir.',

    // Security hardening
    'Critical controls need action' => 'Kritik denetimler için işlem gerekiyor',
    'Some controls need action' => 'Bazı denetimler için işlem gerekiyor',
    'All checks are good' => 'Tüm denetimler iyi',
    'No security controls were reported.' => 'Hiçbir güvenlik denetimi bildirilmedi.',
    'The checks run when this page opens. Reload the page to run them again.' => 'Denetimler bu sayfa açıldığında çalışır. Yeniden çalıştırmak için sayfayı yenileyin.',

    // Platform (SaaS)
    'Create the first tenant to separate one organization from another.' => 'Bir kuruluşu diğerinden ayırmak için ilk kiracıyı oluşturun.',
    'Use the form above to create the first tenant.' => 'İlk kiracıyı oluşturmak için yukarıdaki formu kullanın.',
    'Steps appear here as the run reaches them.' => 'Adımlar, çalıştırma onlara ulaştıkça burada görünür.',
];
