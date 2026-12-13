<?php

/*
 * Turkish texts for the devices, groups, jobs, policies and packages pages (GUI test round 7). Keys are the English text as
 * rendered, whitespace collapsed, numbers as "#" and quoted values as "#".
 */
return [
    // Policy form labels (the word-by-word fallback gave "Uygula Mod", "Uygula Katalog", "Uygula JSON").
    'Apply Mode' => 'Uygulama modu',
    'Apply Catalog' => 'Kataloğu Uygula',
    'Apply JSON' => "Uygulama JSON'u",
    'Remove Mode' => 'Kaldırma modu',
    'Remove JSON' => "Kaldırma JSON'u",

    // Policy status versus version status.
    'The policy stays a draft until you change its status here. Each version below has its own status; publishing a version makes that version active.' => 'İlke, durumunu burada değiştirene kadar taslak kalır. Aşağıdaki her sürümün kendi durumu vardır; bir sürümü yayımlamak o sürümü etkin yapar.',

    // Duplicate slug (Rules\FreeSlug).
    'The slug "#" is already used. Choose another one.' => 'Bu kısa ad "#" zaten kullanılıyor. Başka bir kısa ad seçin.',

    // Group page confirmations.
    'Remove this package from group and queue uninstall on all current group devices?' => 'Bu paket gruptan kaldırılsın ve grubun şu anki tüm cihazlarında kaldırma işi kuyruğa alınsın mı?',
    'Remove this policy from the group? DMS queues remove jobs on every PC of the group.' => 'Bu ilke gruptan kaldırılsın mı? DMS, grubun her bilgisayarı için kaldırma işi kuyruğa alır.',
    'Remove this PC from the group? DMS queues remove jobs for the policies and uninstalls for the software of the group on it.' => 'Bu bilgisayar gruptan çıkarılsın mı? DMS, grubun ilkeleri için kaldırma işlerini ve grubun yazılımları için kaldırma işlerini bu bilgisayarda kuyruğa alır.',
    'Please confirm' => 'Lütfen onaylayın',

    // Group page empty states and the membership choice.
    'Dynamic: PCs join by a rule' => 'Dinamik: bilgisayarlar bir kurala göre katılır',
    'Every PC is already in this group.' => 'Tüm bilgisayarlar zaten bu grupta.',
    'Every package version is already assigned to this group.' => 'Tüm paket sürümleri zaten bu gruba atanmış.',
    'Every policy version is already assigned to this group.' => 'Tüm ilke sürümleri zaten bu gruba atanmış.',
    'PCs join and leave by a rule, for example every PC in an OU.' => 'Bilgisayarlar bir kurala göre katılır ve ayrılır; örneğin bir OU içindeki her bilgisayar.',

    // Help text of the group pages.
    'The tabs under the summary switch between PCs, Software, Policies, Printing and Advanced. One section shows at a time; the address keeps the tab (for example #software) and a form you send returns to the same tab.' => "Özetin altındaki sekmeler PC'ler, Yazılım, İlkeler, Yazdırma ve Gelişmiş bölümleri arasında geçiş yapar. Her seferinde tek bölüm görünür; adres sekmeyi (örneğin #software) tutar ve gönderdiğiniz form aynı sekmeye döner.",
    'Removing a policy or a PC from a group also asks for confirmation. A PC that leaves gets remove jobs for the group policies and uninstalls for the group software.' => "Bir ilkeyi veya bir PC'yi gruptan çıkarmak da onay ister. Gruptan çıkan PC için grubun ilkelerinin kaldırma işleri ve grubun yazılımlarının kaldırma işleri kuyruğa alınır.",
    'A package is listed once per version, also after you re-run its job from the Jobs page; removing it uninstalls it once per PC.' => "Bir paket, işini İşler sayfasından yeniden çalıştırsanız bile sürüm başına bir kez listelenir; kaldırınca her PC'de bir kez kaldırılır.",
    'How PCs join this group: Static (you add the PCs) or Dynamic (PCs join and leave by a rule, for example every PC in an OU). Choose Dynamic and fill in the rule to make a dynamic group in one step.' => "PC'ler gruba nasıl katılır: Statik (PC'leri siz eklersiniz) veya Dinamik (PC'ler bir kurala göre katılır ve ayrılır, örneğin bir OU içindeki her PC). Tek adımda dinamik grup oluşturmak için Dinamik'i seçip kuralı doldurun.",
    'Members (optional, static groups) is a multi-select of devices. Hold Ctrl or Cmd to pick several.' => 'Üyeler (isteğe bağlı, statik gruplar), cihazların çoklu seçimidir. Birkaçını seçmek için Ctrl veya Cmd tuşuna basılı tutun.',
    'Group Detail opens with who is in the group and what it gives its PCs, with tabs for PCs, Software, Policies, Printing and Advanced (one section at a time; the address keeps the tab). Rare or risky settings (the kiosk lockdown bundle and the agent policy) are folded away under Advanced.' => "Grup Detayı, grupta kimin olduğunu ve grubun PC'lerine ne verdiğini gösterir; PC'ler, Yazılım, İlkeler, Yazdırma ve Gelişmiş sekmeleri vardır (her seferinde tek bölüm; adres sekmeyi tutar). Nadir veya riskli ayarlar (kiosk kilitleme paketi ve ajan ilkesi) Gelişmiş altında katlı durur.",

    // Counts (one and many).
    '# version' => '# sürüm',
    '# assignment' => '# atama',

    // Statistic labels of the device and package lists.
    'Online on this page' => 'Bu sayfada çevrimiçi',
    'Offline on this page' => 'Bu sayfada çevrimdışı',
    'Pending on this page' => 'Bu sayfada beklemede',
    'Quarantined on this page' => 'Bu sayfada karantinada',
    'Publishers on this page' => 'Bu sayfadaki yayımcılar',
    'Updated in last # days on this page' => 'Bu sayfada son # günde güncellenen',

    // Agent policy messages (AgentPolicyController, AgentPolicyService).
    'Agent policy saved and sent as signed set_agent_policy to # device(s).' => 'Ajan ilkesi kaydedildi ve imzalı set_agent_policy olarak # cihaza gönderildi.',
    'Agent policy re-sent to # device(s) (revision #).' => 'Ajan ilkesi # cihaza yeniden gönderildi (revizyon #).',
    'Allowlist entry is not a SHA-256 (64 hex characters): "#"' => 'İzin listesi girdisi bir SHA-256 değil (64 onaltılık karakter): "#"',
    'Download origin must look like https://host[:port] (no path, credentials or query): "#"' => 'İndirme kaynağı https://sunucu[:port] biçiminde olmalı (yol, kimlik bilgisi veya sorgu olmadan): "#"',
    'Full inventory interval must be between # and #.' => 'Tam envanter aralığı # ile # arasında olmalıdır.',
    'Inventory collect interval must be between # and #.' => 'Envanter toplama aralığı # ile # arasında olmalıdır.',
];
