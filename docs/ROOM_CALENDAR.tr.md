# Oda takvimi

Derslikler > Takvim (`/admin/classrooms/calendar`) her odanın haftasını tek bakışta gösterir ve bir odada bir dakikadan kısa sürede sınav veya ders ayırtır. Derslik modülünü genişletir: bir ayırtma sıradan bir `once` (tek seferlik) ders programı oturumudur; mevcut zamanlayıcı (`dms:classroom:tick`, her dakika) onu bir çalıştırmaya çevirir, başlangıçta laboratuvar profilini (sınav modu dahil) uygular ve bitişte kaldırır. Bilgisayarlarda yeni bir şey çalışmaz ve ajan değişmez.

## Ne görürsünüz

- Her oda için bir durum şeridi: "Şu an: ders, 10:30'a kadar" veya "14:00'e kadar boş".
- Pazartesi'den Pazar'a hafta ızgarası. Saatler 08:00 ile 20:00 arasındadır; daha erken başlayan veya daha geç biten ders olursa genişler. Her blok adı, odayı, saatleri ve laboratuvar profilini gösterir.
- Sınav blokları (sınav modu açık laboratuvar profili) kehribar renkli, sol kenarı kesik çizgili ve Sınav rozetlidir; yani yalnızca renge bağlı değildir. Şu an süren dersin yeşil bir çerçevesi ve Şu an sürüyor rozeti vardır.
- Yinelenen dersler (tek seferlik, her gün, her hafta) gösterilen hafta için bitiş tarihleriyle açılır. İptal edilmiş tek bir ders atlanır. Gece yarısını aşan ders iki günde de görünür.
- Izgaranın altında aynı hafta gün gün listelenir. Küçük ekranlar yalnızca bu listeyi gösterir.
- Önceki hafta, Bu hafta, Sonraki hafta ve oda süzgeci (tüm odalar veya tek oda).

Saatler kurumun saat dilimindedir (`APP_TIMEZONE`; ders programı yinelemesinin kullandığı saat dilimi). Haftalar Pazartesi başlar.

## Ayırtma

Izgaranın altında "Sınav veya ders ayırt": Sınav ya da Ders, oda, tarih, başlangıç, bitiş, laboratuvar profili (sınav profilleri önce listelenir) ve isteğe bağlı bir ad. Izgarada boş bir saate tıklamak oda, tarih ve başlangıç saatini doldurur. Bir ayırtma tek gündür ve gece yarısını aşamaz (iki parça ayırtın).

- Sınav için sınav modu açık bir laboratuvar profili gerekir. Yoksa "Standart sınav profili oluştur" şunları içeren bir profil oluşturur: sınav modu, USB depolama engelli, mesajlaşma engelli, uzaktan denetim ve sohbet programları engelli (AnyDesk, TeamViewer, Discord, WhatsApp, Telegram, Skype) ve bitişte oturum kapatma. Web siteleri açık kalır çünkü sınav sitesini yalnızca okulunuz bilir; sınırlamak için Laboratuvar profilleri bölümünden düzenleyin.
- Çift ayırtma: aynı odadaki başka bir dersle çakışan ayırtma reddedilir ve diğer ders adıyla gösterilir. Üstüne ayırtmak için "Yine de ayırt" kutusunu işaretleyin. Arka arkaya ayırtmalar çakışma sayılmaz.
- Bakım: bir bakım planı (Koruma > Bakım) ayırtma sırasında odadaki bir bilgisayarı (tüm bilgisayarlar, bilgisayarın kendisi veya gruplarından biri) hedefliyorsa ayırtma yapılır ve bir uyarı planın adını verir. Güç planları denetlenmez.

## iCalendar

"Bu haftayı iCalendar dosyası (.ics) olarak indir" gösterilen haftada bir odanın derslerini verir: UTC saatler, CRLF satırlar, 75 baytta katlanmış, ders başına bir etkinlik (sınav etkinlikleri EXAM ile işaretlenir). Oturum açmış kullanıcılar için bir indirmedir, herkese açık bir akış değildir: belirteç yoktur ve paylaşılacak bir takvim bağlantısı yoktur.

## İzinler

| İzin | Yapabildikleri |
|---|---|
| Derslikleri görüntüle | Takvimi görür, .ics indirir |
| Derslikleri yönet | Ayrıca ayırtır ve standart sınav profilini oluşturur |
| Derslikte ders ver | Burada hiçbir şey (canlı oda konsolu içindir) |

## Bilmekte fayda var

- Ayırtma, Ders programı sayfasında ders eklemekle aynı denetim kaydını (`classroom.session.create`) yazar; başka bir ayırtmanın üstüne yapılan ayırtma kayıtta işaretlenir.
- Bir ayırtmayı iptal etmek için Ders programını kullanın (Bunu iptal et veya Seriyi iptal et).
- Gerçek bir bilgisayarda denenmedi: ayrılan saatler sınav modunu mevcut derslik işleriyle başlatır ve durdurur; bunlar derslik testleriyle kapsanır, bu sayfa yeni bir iş eklemez.
