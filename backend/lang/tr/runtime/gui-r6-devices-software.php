<?php

/*
 * Turkish texts for the devices, groups, jobs, policies, packages, catalog, updates, lockdown and configuration history pages
 * (GUI test round 6). Keys are the English text as rendered, whitespace collapsed, numbers as "#".
 */
return [
    // Job detail run row: "Attempt 0 | Updated ...".
    'Attempt' => 'Deneme',
    'version:' => 'sürüm:',

    // Group names must be unique.
    'A group with this name already exists. Choose a different name.' => 'Bu adda bir grup zaten var. Başka bir ad seçin.',

    // One spelling in English (Organize); the Turkish stays the same.
    'Organize devices into groups' => 'Cihazları gruplar halinde düzenleyin',
    'Organize policies by category' => 'İlkeleri kategoriye göre düzenleyin',

    // Configuration history.
    'Version numbers here count every saved change of a setting, so they can be higher than the number of policy versions shown on the Policies page.' => 'Buradaki sürüm numaraları bir ayarın kaydedilen her değişikliğini sayar; bu yüzden İlkeler sayfasında görünen ilke sürümü sayısından büyük olabilir.',

    // Update ring validation: the message names the field.
    'Wait before quality updates (days) must be a number from # to #.' => 'Kalite güncellemelerinden önce bekleme (gün) #1 ile #2 arasında bir sayı olmalıdır.',
    'Wait before feature updates (days) must be a number from # to #.' => 'Özellik güncellemelerinden önce bekleme (gün) #1 ile #2 arasında bir sayı olmalıdır.',
    'Active hours start must be a number from # to #.' => 'Etkin saatlerin başlangıcı #1 ile #2 arasında bir sayı olmalıdır.',
    'Active hours end must be a number from # to #.' => 'Etkin saatlerin bitişi #1 ile #2 arasında bir sayı olmalıdır.',
    'Automatic update mode must be a number from # to #.' => 'Otomatik güncelleme modu #1 ile #2 arasında bir sayı olmalıdır.',
    'Order must be a number from # to #.' => 'Sıralama #1 ile #2 arasında bir sayı olmalıdır.',
];
