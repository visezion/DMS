<?php

// Commands run as SYSTEM and privileged policies are confirmed with the acting admin's own password (no second person).
// Key = the exact English text. Text split by <code> or translate="no" elements is translated piece by piece.
return [
    // Job page and Jobs form
    'This command runs as SYSTEM on the devices. It is held until an administrator confirms it with their password.' => 'Bu komut cihazlarda SYSTEM olarak çalışır. Bir yönetici parolasıyla onaylayana kadar bekletilir.',
    'Confirmed with the administrator\'s password.' => 'Yöneticinin parolasıyla onaylandı.',
    'Refused. The job was cancelled.' => 'Reddedildi. İş iptal edildi.',
    'Confirm and run' => 'Onayla ve çalıştır',
    'Only people with the policies.privileged_execute permission can confirm this command.' => 'Bu komutu yalnızca policies.privileged_execute iznine sahip kişiler onaylayabilir.',
    'Reason (run_command)' => 'Gerekçe (run_command)',
    'A command job runs as SYSTEM. Writing one needs the policies.privileged_execute permission, and you confirm with your own password; it is then queued at once.' => 'Bir komut işi SYSTEM olarak çalışır. Yazmak için policies.privileged_execute izni gerekir ve kendi parolanızla onaylarsınız; iş hemen kuyruğa alınır.',
    'Confirmed. The devices receive the command at their next check-in.' => 'Onaylandı. Cihazlar komutu bir sonraki bağlanışlarında alır.',
    'Write a reason (at least 5 characters): why this command must run on these devices.' => 'Bir gerekçe yazın (en az 5 karakter): bu komut bu cihazlarda neden çalışmalı.',
    'This job is not waiting for confirmation.' => 'Bu iş onay beklemiyor.',
    'Copy saved and held: a command job must be confirmed with your password again (open the new job to confirm it).' => 'Kopya kaydedildi ve bekletiliyor: bir komut işi parolanızla yeniden onaylanmalıdır (onaylamak için yeni işi açın).',

    // Policy page (privileged versions)
    'Every command in this version is exactly the text shipped with DMS. It needs no confirmation. Any edit to a command makes it privileged.' => 'Bu sürümdeki her komut tam olarak DMS ile gelen metindir. Onay gerektirmez. Bir komutta yapılan her düzenleme sürümü ayrıcalıklı yapar.',
    'This version can run a free-form command as SYSTEM on devices. It is sent to devices only after an administrator with the privileged execution permission confirms exactly this content with their own password. Any edit cancels the confirmation.' => 'Bu sürüm cihazlarda SYSTEM olarak serbest biçimli bir komut çalıştırabilir. Yalnızca ayrıcalıklı yürütme iznine sahip bir yönetici tam olarak bu içeriği kendi parolasıyla onayladıktan sonra cihazlara gönderilir. Her düzenleme onayı iptal eder.',
    'Confirm and allow' => 'Onayla ve izin ver',
    'Reason for confirming' => 'Onay gerekçesi',
    'Only people with the privileged execution permission can confirm or reject.' => 'Yalnızca ayrıcalıklı yürütme iznine sahip kişiler onaylayabilir veya reddedebilir.',
    'Waiting for confirmation' => 'Onay bekleniyor',
    'This policy version runs commands as SYSTEM and has no approval. It was not sent to any device. Confirm it with your password on the policy page (needs the "policies.privileged_execute" permission).' => 'Bu ilke sürümü komutları SYSTEM olarak çalıştırır ve onayı yoktur. Hiçbir cihaza gönderilmedi. İlke sayfasında parolanızla onaylayın ("policies.privileged_execute" izni gerekir).',
    'This policy version runs commands as SYSTEM and is waiting for confirmation with a password. It was not sent to any device.' => 'Bu ilke sürümü komutları SYSTEM olarak çalıştırır ve parola ile onay bekliyor. Hiçbir cihaza gönderilmedi.',
    'Confirmed. This exact content can now be assigned and sent to devices for # days (until its first dispatch); any edit needs a new confirmation.' => 'Onaylandı. Bu içerik artık # gün boyunca (ilk gönderime kadar) atanabilir ve cihazlara gönderilebilir; her düzenleme yeni bir onay gerektirir.',
    'This job would run commands as SYSTEM. Rules that run commands can only be sent from an approved policy version: put them in a policy, confirm it with your password, then assign it.' => 'Bu iş komutları SYSTEM olarak çalıştırır. Komut çalıştıran kurallar yalnızca onaylı bir ilke sürümünden gönderilebilir: bunları bir ilkeye koyun, parolanızla onaylayın, sonra atayın.',
    'There is already a request waiting for confirmation.' => 'Onay bekleyen bir istek zaten var.',

    // Page help
    'A policy with the "Privileged (runs as SYSTEM)" badge has a version that can run a free-form command on devices. It cannot be sent to a device until an administrator with the privileged execution permission confirms it with their own password on the policy page.' => '"Ayrıcalıklı (SYSTEM olarak çalışır)" rozetli bir ilkenin, cihazlarda serbest biçimli bir komut çalıştırabilen bir sürümü vardır. Ayrıcalıklı yürütme iznine sahip bir yönetici ilke sayfasında kendi parolasıyla onaylayana kadar cihaza gönderilemez.',
    'A privileged version shows its commands (secrets masked), its approval status and these buttons: Confirm and allow (policies.privileged_execute, with a reason and your own password; the author may do it and the version can be sent at once), Reject, and Cancel queued jobs and revoke approval (emergency stop, policies.privileged_execute).' => 'Ayrıcalıklı bir sürüm, komutlarını (gizli bilgiler maskelenir), onay durumunu ve şu düğmeleri gösterir: Onayla ve izin ver (policies.privileged_execute, gerekçe ve kendi parolanızla; yazar da yapabilir ve sürüm hemen gönderilebilir), Reddet ve Kuyruktaki görevleri iptal et ve onayı geri al (acil durdurma, policies.privileged_execute).',
    'A preset whose command text is not exactly the shipped text is privileged: saving it needs the policies.privileged_execute permission, and versions made from it must be confirmed with your own password before they are sent.' => 'Komut metni tam olarak gelen metin olmayan bir hazır ayar ayrıcalıklıdır: kaydetmek için policies.privileged_execute izni gerekir ve ondan yapılan sürümler gönderilmeden önce kendi parolanızla onaylanmalıdır.',
    'The confirmation is bound to the exact content: any edit cancels it and you confirm again. It expires if the version is not sent within the configured days (default 7).' => 'Onay tam içeriğe bağlıdır: her düzenleme onayı iptal eder ve yeniden onaylarsınız. Sürüm yapılandırılan gün içinde gönderilmezse süresi dolar (varsayılan 7).',

    // Docs page
    'A run_command job runs its script as SYSTEM, so writing one needs the policies.privileged_execute permission, a reason and your own password; it is then queued at once. A command job that nobody confirmed (a rollback, a re-run, automation, the API without confirm_password) is held (awaiting approval) until one administrator with that permission confirms it with their password on the job page. A job changed after confirmation is not delivered. Unconfirmed jobs expire after 24 hours.' => 'Bir run_command işi betiğini SYSTEM olarak çalıştırır; bu yüzden yazmak için policies.privileged_execute izni, bir gerekçe ve kendi parolanız gerekir; iş hemen kuyruğa alınır. Kimsenin onaylamadığı bir komut işi (geri alma, yeniden çalıştırma, otomasyon, confirm_password olmadan API) bu izne sahip bir yönetici iş sayfasında parolasıyla onaylayana kadar bekletilir (onay bekliyor). Onaydan sonra değiştirilen iş teslim edilmez. Onaylanmayan işlerin süresi 24 saat sonra dolar.',
    'Rules that can run a free-form command as SYSTEM (command rules, scheduled task commands, script steps, removal commands) are privileged. Only people with the policies.privileged_execute permission can write them, and the administrator confirms the exact content with their own password before it is sent to any device (no second person is needed). Built-in presets with unchanged command text are vetted and need no approval.' => 'SYSTEM olarak serbest biçimli komut çalıştırabilen kurallar (komut kuralları, zamanlanmış görev komutları, betik adımları, kaldırma komutları) ayrıcalıklıdır. Bunları yalnızca policies.privileged_execute iznine sahip kişiler yazabilir ve yönetici, herhangi bir cihaza gönderilmeden önce tam içeriği kendi parolasıyla onaylar (ikinci bir kişi gerekmez). Komut metni değişmemiş yerleşik hazır ayarlar denetlenmiştir ve onay gerektirmez.',

    // Agent policy panel
    '(confirm with your password below)' => '(aşağıda parolanızla onaylayın)',
    'Confirm with your password (needed only when this enables or widens' => 'Parolanızla onaylayın (yalnızca bu, şunu etkinleştirir veya genişletirse gerekir:',
    'Requested' => 'İstendi',
    'Confirm and send' => 'Onayla ve gönder',
    'Waiting for confirmation (enables run_command without an allowlist).' => 'Onay bekleniyor (run_command değerini izin listesi olmadan etkinleştirir).',
    'Waiting for confirmation (enables run_command with # allowlisted hash(es)).' => 'Onay bekleniyor (run_command değerini # izin listeli özetle etkinleştirir).',
    'Policy saved but NOT sent: it is waiting for confirmation with a password.' => 'İlke kaydedildi ancak GÖNDERİLMEDİ: parola ile onay bekliyor.',
    'Agent policy confirmed and sent to # device(s).' => 'Aracı ilkesi onaylandı ve # cihaza gönderildi.',
    'That agent policy is waiting for confirmation with a password.' => 'Bu aracı ilkesi parola ile onay bekliyor.',
    'Your password (needed to widen run_command)' => 'Parolanız (run_command değerini genişletmek için gerekir)',

];
