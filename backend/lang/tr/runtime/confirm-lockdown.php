<?php

// Turkish dashboard text: application control (lockdown) confirms with the admin's own password; keys are the exact English text.

return [
    'Blocks programs that are not Windows, not signed by Microsoft and not approved. Needs a finished audit and your password to confirm; create it from Application control > Policies, not from here.' => 'Windows olmayan, Microsoft tarafından imzalanmamış ve onaylanmamış programları engeller. Tamamlanmış bir denetim ve onay için parolanız gerekir; bunu buradan değil, Uygulama denetimi > İlkeler bölümünden oluşturun.',
    'Approve (confirm with your password) or reject older requests that are still waiting (shown at the top when there are any).' => 'Hâlâ bekleyen eski istekleri onaylayın (parolanızla onaylayın) veya reddedin (varsa en üstte gösterilir).',
    'Approve and publish (confirm with your password) or Reject an older request that is still waiting (needs the enforce permission).' => 'Hâlâ bekleyen eski bir isteği onaylayıp yayımlayın (parolanızla onaylayın) veya reddedin (zorunlu kılma izni gerekir).',
    'Enforce asks you to confirm with your own password and then runs at once. Nothing is blocked before then.' => 'Zorunlu kılma, kendi parolanızla onaylamanızı ister ve hemen çalışır. O zamana kadar hiçbir şey engellenmez.',
    'Enforce is not in the preset list. You reach it from an audit policy, confirmed with your password.' => 'Zorunlu kılma hazır ayar listesinde yoktur. Ona bir denetim ilkesinden, parolanızla onaylayarak ulaşırsınız.',
    'Pick what to do and where. A PC can have one application control policy. Enforce is not on this list: you reach it from an audit policy, confirmed with your password.' => 'Ne yapılacağını ve nerede yapılacağını seçin. Bir bilgisayarın tek bir uygulama denetimi ilkesi olabilir. Zorunlu kılma bu listede yoktur: ona bir denetim ilkesinden, parolanızla onaylayarak ulaşırsınız.',
    'Review and enforce opens a policy so you can switch it to enforce.' => 'Gözden geçir ve zorunlu kıl, ilkeyi açar; böylece onu zorunlu kılmaya geçirebilirsiniz.',
    'When the "Ready to enforce" list shows the PCs, click' => '"Zorunlu kılmaya hazır" listesi bilgisayarları gösterdiğinde şuna tıklayın:',
    'and confirm with your own password; it runs at once. The server refuses to enforce unless every PC audited long enough and DMS itself would not be blocked.' => 've kendi parolanızla onaylayın; hemen çalışır. Her bilgisayar yeterince uzun denetlenmediyse ve DMS\'in kendisi engellenecekse sunucu zorunlu kılmayı reddeder.',
    'Enforce is never created directly. Start with the audit policy, review the apps, then enforce it with your password.' => 'Zorunlu kılma doğrudan oluşturulmaz. Denetim ilkesiyle başlayın, uygulamaları gözden geçirin, sonra parolanızla zorunlu kılın.',
    'Enforce is on (' => 'Zorunlu kılma açık (',
    '). The policy was published and the PCs start blocking at their next check-in.' => '). İlke yayımlandı ve bilgisayarlar bir sonraki bağlanışlarında engellemeye başlar.',
    'Enforce is on.' => 'Zorunlu kılma açık.',
    'App allowed. The updated policy goes to the PCs at their next check-in (' => 'Uygulamaya izin verildi. Güncellenen ilke bilgisayarlara bir sonraki bağlanışlarında gider (',
    'Enforce.' => 'Zorunlu kıl.',
    'Enforce' => 'Zorunlu Kıl',
    'Every PC passed. You can enforce.' => 'Her bilgisayar başarılı oldu. Zorunlu kılabilirsiniz.',
    'Review and enforce' => 'Gözden geçir ve zorunlu kıl',
    'is waiting for approval.' => 'onay bekliyor.',
    'is waiting for approval (older request). Decide it below.' => 'onay bekliyor (eski istek). Aşağıda karara bağlayın.',
    'Older requests that were never decided. Confirm with your password to approve one. Nothing is blocked before then.' => 'Hiç karara bağlanmamış eski istekler. Birini onaylamak için parolanızla onaylayın. O zamana kadar hiçbir şey engellenmez.',
    'Confirm with your password (only when the policy is enforcing)' => 'Parolanızla onaylayın (yalnızca ilke zorunlu kılıyorsa)',
    'Enforce mode needs an approval recorded by DMS. Use Application control > Policies > Enforce.' => 'Zorunlu kılma modu, DMS tarafından kaydedilmiş bir onay gerektirir. Uygulama denetimi > İlkeler > Zorunlu kıl bölümünü kullanın.',
];
