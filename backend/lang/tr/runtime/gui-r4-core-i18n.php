<?php

// Round 4 GUI findings (core i18n): validation messages built in services (the field names themselves are in lang/*/validation.php).
return [
    'Must be a number from # to #.' => '#1 ile #2 arasında bir sayı olmalıdır.',
    '"#" is not a valid domain name. Use names such as example.com (no http://, paths, ports or IP addresses).' => '"#" geçerli bir alan adı değil. example.com gibi adlar kullanın (http://, yol, bağlantı noktası veya IP adresi olmadan).',
    'local_start_time must be HH:MM (00:00 - 23:59).' => 'Başlangıç saati SS:DD biçiminde olmalıdır (00:00 - 23:59).',
    // The wording the schedule service uses once its messages start with the field name in words (handed off).
    'The start date must be a date (YYYY-MM-DD).' => 'Başlangıç tarihi geçerli bir tarih olmalıdır (YYYY-MM-DD).',
    'The start time must be HH:MM (00:00 - 23:59).' => 'Başlangıç saati SS:DD biçiminde olmalıdır (00:00 - 23:59).',
    'The time zone must be a valid IANA time zone such as Europe/Nicosia.' => 'Saat dilimi, Europe/Istanbul gibi geçerli bir IANA saat dilimi olmalıdır.',
];
