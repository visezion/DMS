<?php

// Raw command jobs (run_command) held for a second person's approval: Jobs page, job page, API and housekeeping messages.
return [
    'Reason for the second person (run_command)' => 'İkinci kişi için gerekçe (run_command)',
    'Why this command must run on these devices' => 'Bu komutun bu cihazlarda neden çalışması gerektiği',
    'A command job is held until a second person with the policies.privileged_execute permission approves it on the job page. Writing one needs that permission too.' => 'Bir komut işi, policies.privileged_execute iznine sahip ikinci bir kişi iş sayfasında onaylayana kadar bekletilir. Böyle bir iş yazmak için de bu izin gerekir.',
    'Command jobs run as SYSTEM on the devices. Writing one needs the "policies.privileged_execute" permission.' => 'Komut işleri cihazlarda SYSTEM olarak çalışır. Böyle bir iş yazmak için "policies.privileged_execute" izni gerekir.',
    'Write a reason (at least 5 characters) for the second person who approves this command.' => 'Bu komutu onaylayacak ikinci kişi için bir gerekçe yazın (en az 5 karakter).',
    'Job saved and held: a second person with the policies.privileged_execute permission must approve it before any device receives it.' => 'İş kaydedildi ve bekletiliyor: herhangi bir cihaz almadan önce policies.privileged_execute iznine sahip ikinci bir kişinin onaylaması gerekiyor.',
    'Copy saved and held: a command job needs a second person\'s approval again (open the new job to ask for it).' => 'Kopya kaydedildi ve bekletiliyor: bir komut işi yeniden ikinci bir kişinin onayını gerektirir (istemek için yeni işi açın).',
    'Approval requested. Another person with the policies.privileged_execute permission must decide.' => 'Onay istendi. policies.privileged_execute iznine sahip başka bir kişinin karar vermesi gerekiyor.',
    'Approved. The devices receive the command at their next check-in.' => 'Onaylandı. Cihazlar komutu bir sonraki bağlantılarında alır.',
    'Refused. The job was cancelled.' => 'Reddedildi. İş iptal edildi.',
    'This command runs as SYSTEM on the devices. It is held until a second person approves it.' => 'Bu komut cihazlarda SYSTEM olarak çalışır. İkinci bir kişi onaylayana kadar bekletilir.',
    'Approved by a second person.' => 'İkinci bir kişi tarafından onaylandı.',
    'Refused by a second person. The job was cancelled.' => 'İkinci bir kişi tarafından reddedildi. İş iptal edildi.',
    'Command job.' => 'Komut işi.',
    'Reason given:' => 'Verilen gerekçe:',
    'Decision:' => 'Karar:',
    'Script (passwords and tokens masked)' => 'Betik (parolalar ve belirteçler gizlendi)',
    'You cannot decide on a job you created or asked about yourself.' => 'Kendi oluşturduğunuz ya da onayını istediğiniz bir iş hakkında karar veremezsiniz.',
    'Only people with the policies.privileged_execute permission can ask for or give this approval.' => 'Bu onayı yalnızca policies.privileged_execute iznine sahip kişiler isteyebilir veya verebilir.',
    'This job is not waiting for approval.' => 'Bu iş onay beklemiyor.',
    'You need the "policies.privileged_execute" permission to ask for approval of a command job.' => 'Bir komut işinin onayını istemek için "policies.privileged_execute" iznine ihtiyacınız var.',
    'You need the "policies.privileged_execute" permission to approve or refuse command jobs.' => 'Komut işlerini onaylamak veya reddetmek için "policies.privileged_execute" iznine ihtiyacınız var.',
    'The job changed after the request; ask again.' => 'İş, istekten sonra değişti; yeniden isteyin.',
    'A second person must decide. You created this job or asked for its approval yourself.' => 'İkinci bir kişinin karar vermesi gerekiyor. Bu işi siz oluşturdunuz ya da onayını siz istediniz.',
    'Write a reason (at least 5 characters): why this command must run on these devices.' => 'Bir gerekçe yazın (en az 5 karakter): bu komutun bu cihazlarda neden çalışması gerektiği.',
    'awaiting_approval' => 'onay bekliyor',

    // Handbook and changelog
    'Command jobs need a second person.' => 'Komut işleri ikinci bir kişi gerektirir.',
    '- A run_command job runs its script as SYSTEM. It is now held (awaiting approval) until a second person with the policies.privileged_execute permission approves it on the job page or through the API; writing one needs that permission and a reason. This covers every command job, also those a remediation rollback, autonomous response or a re-run creates.' => '- Bir run_command işi betiğini SYSTEM olarak çalıştırır. Artık policies.privileged_execute iznine sahip ikinci bir kişi iş sayfasında veya API üzerinden onaylayana kadar bekletilir (onay bekliyor); böyle bir iş yazmak bu izni ve bir gerekçeyi gerektirir. Bu, bir düzeltme geri alımının, otonom yanıtın veya yeniden çalıştırmanın oluşturduğu işler dahil her komut işi için geçerlidir.',
    '- The approval is bound to the exact job: a job changed afterwards is not delivered. Requests nobody decides expire after 24 hours with the job. The job page shows the script with passwords and tokens masked, and the audit log never stores the unmasked script. Command jobs still queued at the upgrade are held as well.' => '- Onay tam olarak o işe bağlıdır: sonradan değiştirilen iş teslim edilmez. Kimsenin karar vermediği istekler 24 saat sonra işle birlikte sona erer. İş sayfası betiği parolalar ve belirteçler gizlenmiş olarak gösterir; denetim günlüğü gizlenmemiş betiği hiçbir zaman saklamaz. Yükseltme sırasında hâlâ sırada olan komut işleri de bekletilir.',
    'A run_command job runs its script as SYSTEM, so it is held (awaiting approval) until a second person with the policies.privileged_execute permission approves it on the job page. Writing one needs that permission and a reason. This applies to every command job, also one a rollback or a re-run creates, and a job changed after approval is not delivered. Unanswered requests expire after 24 hours.' => 'Bir run_command işi betiğini SYSTEM olarak çalıştırır; bu yüzden policies.privileged_execute iznine sahip ikinci bir kişi iş sayfasında onaylayana kadar bekletilir (onay bekliyor). Böyle bir iş yazmak bu izni ve bir gerekçeyi gerektirir. Bu, bir geri alımın veya yeniden çalıştırmanın oluşturduğu işler dahil her komut işi için geçerlidir ve onaydan sonra değiştirilen iş teslim edilmez. Yanıtsız istekler 24 saat sonra sona erer.',
    'Ask a colleague with the policies.privileged_execute permission to approve it on the job page.' => 'policies.privileged_execute iznine sahip bir çalışma arkadaşınızdan iş sayfasında onaylamasını isteyin.',
    'Queue a run_command job with a simple payload such as hostname against a single device, with a reason.' => 'Tek bir cihaza hostname gibi basit bir yükle, bir gerekçe vererek run_command işi sıraya koyun.',
];
