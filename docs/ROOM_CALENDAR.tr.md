# Oda takvimi

Odalar > Takvim (`/admin/classrooms/calendar`) her odanın haftasını tek bakışta gösterir ve bir odada bir dakikadan kısa sürede oturum ayırtır. Oturum, bir odada yürüttüğünüz her şeydir: eğitim, toplantı, atölye, ders veya sınav; sıkı oturum ise oda profilinde sıkı mod açık olan oturumdur (örneğin sınavlar, değerlendirmeler veya sertifikasyon testleri için). Oda modülünü genişletir: bir ayırtma sıradan bir `once` (tek seferlik) rezerve oturumdur; mevcut zamanlayıcı (`dms:classroom:tick`, her dakika) onu bir çalıştırmaya çevirir, başlangıçta oda profilini (sıkı mod dahil) uygular ve bitişte kaldırır. Bilgisayarlarda yeni bir şey çalışmaz ve ajan değişmez.

## Ne görürsünüz

- Her oda için bir durum şeridi: "Şu an: oturum, 10:30'a kadar" veya "14:00'e kadar boş".
- Pazartesi'den Pazar'a hafta ızgarası. Saatler 08:00 ile 20:00 arasındadır; daha erken başlayan veya daha geç biten oturum olursa genişler. Her blok adı, odayı, saatleri ve oda profilini gösterir.
- Sıkı mod blokları (sıkı mod açık oda profili) kehribar renkli, sol kenarı kesik çizgili ve Sıkı rozetlidir; yani yalnızca renge bağlı değildir. Şu an süren oturumun yeşil bir çerçevesi ve Şu an sürüyor rozeti vardır.
- Yinelenen oturumlar (tek seferlik, her gün, her hafta) gösterilen hafta için bitiş tarihleriyle açılır. İptal edilmiş tek bir oturum atlanır. Gece yarısını aşan oturum iki günde de görünür.
- Izgaranın altında aynı hafta gün gün listelenir. Küçük ekranlar yalnızca bu listeyi gösterir.
- Önceki hafta, Bu hafta, Sonraki hafta ve oda süzgeci (tüm odalar veya tek oda).

Saatler kurumun saat dilimindedir (`APP_TIMEZONE`; rezervasyon yinelemesinin kullandığı saat dilimi). Haftalar Pazartesi başlar.

## Ayırtma

Izgaranın altında "Oturum ayırt": Oturum ya da Sıkı oturum, oda, tarih, başlangıç, bitiş, oda profili (sıkı mod profilleri önce listelenir) ve isteğe bağlı bir ad. Izgarada boş bir saate tıklamak oda, tarih ve başlangıç saatini doldurur. Bir ayırtma tek gündür ve gece yarısını aşamaz (iki parça ayırtın).

- Sıkı oturum için sıkı mod açık bir oda profili gerekir. Yoksa "Standart sıkı mod profili oluştur" şunları içeren bir profil oluşturur: sıkı mod, USB depolama engelli, mesajlaşma engelli, uzaktan denetim ve sohbet programları engelli (AnyDesk, TeamViewer, Discord, WhatsApp, Telegram, Skype) ve bitişte oturum kapatma. Web siteleri açık kalır çünkü hangi sitelerin gerektiğini yalnızca kurumunuz bilir; sınırlamak için Oda profilleri bölümünden düzenleyin.
- Çift ayırtma: aynı odadaki başka bir oturumla çakışan ayırtma reddedilir ve diğer oturum adıyla gösterilir. Üstüne ayırtmak için "Yine de ayırt" kutusunu işaretleyin. Arka arkaya ayırtmalar çakışma sayılmaz.
- Bakım: bir bakım planı (Koruma > Bakım) ayırtma sırasında odadaki bir bilgisayarı (tüm bilgisayarlar, bilgisayarın kendisi veya gruplarından biri) hedefliyorsa ayırtma yapılır ve bir uyarı planın adını verir. Güç planları denetlenmez.

## iCalendar

"Bu haftayı iCalendar dosyası (.ics) olarak indir" gösterilen haftada bir odanın oturumlarını verir: UTC saatler, CRLF satırlar, 75 baytta katlanmış, oturum başına bir etkinlik (sıkı mod etkinlikleri STRICT ile işaretlenir). Oturum açmış kullanıcılar için bir indirmedir, herkese açık bir akış değildir: belirteç yoktur ve paylaşılacak bir takvim bağlantısı yoktur.

## İzinler

| İzin | Yapabildikleri |
|---|---|
| Odaları görüntüle | Takvimi görür, .ics indirir |
| Odaları yönet | Ayrıca ayırtır ve standart sıkı mod profilini oluşturur |
| Odada oturum yönet | Burada hiçbir şey (canlı oda konsolu içindir) |

## Bilmekte fayda var

- Ayırtma, Rezervasyonlar sayfasında oturum eklemekle aynı denetim kaydını (`classroom.session.create`) yazar; başka bir ayırtmanın üstüne yapılan ayırtma kayıtta işaretlenir.
- Bir ayırtmayı iptal etmek için Rezervasyonlar sayfasını kullanın (Bunu iptal et veya Seriyi iptal et).
- Gerçek bir bilgisayarda denenmedi: ayrılan saatler sıkı modu mevcut oda işleriyle başlatır ve durdurur; bunlar oda testleriyle kapsanır, bu sayfa yeni bir iş eklemez.
