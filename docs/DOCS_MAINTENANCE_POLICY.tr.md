# Belge Bakım İlkesi

Bu proje, her işlevsel değişiklik için belge güncellemesi gerektirir.

## Zorunlu kural
- Aşağıdakilerde davranışı ekleyen, kaldıran veya değiştiren her değişiklik:
  - yönetici arayüzü
  - API uç noktaları/sözleşmeleri
  - ajan işleyicileri/protokolü
  - işletim/güvenlik denetimleri
- aynı değişiklikte belge güncellemelerini de içermelidir.
- Türkçe kopyası olan bir belgede (yanında `<name>.tr.md`, örneğin `docs/runbooks/operations.tr.md`) yapılan değişiklik, Türkçe kopyayı aynı işlemede (commit) günceller. `DocsTranslationSyncTest` başlıkların ve kod bloklarının eşleştiğini denetler.

## Güncel tutulacak dosyalar
- `docs/FUNCTIONS_GUIDE.md` (temel kullanım başvurusu)
- `docs/runbooks/operations.md` (olay + işletim adımları)
- `docs/architecture/architecture.md` (mimari veya veri akışı değişirse)
- `backend/resources/views/admin/docs.blade.php` (`/admin/docs` operatöre dönük el kitabı ve arayüz güncelleme günlüğü)

## Tamamlandı tanımı (DoD)
Aşağıdakilerin tümü sağlanmadıkça bir özellik tamamlanmış sayılmaz:
1. Kod derlenir ve testler geçer.
2. İşlev kullanımı `docs/FUNCTIONS_GUIDE.md` içinde belgelenmiştir.
3. İşletim davranışı değiştiyse kılavuz güncellemeleri eklenmiştir.
4. API değişiklikleri belgelerde istek/yanıt güncellemelerini içerir.
5. Güvenlikle ilgili değişiklikler risk azaltma notlarını içerir.
6. `/admin/docs`, değişen modüller için güncel arayüz davranışını yansıtır.

## Çekme isteği (pull request) denetim listesi (PR açıklamasına kopyalayın)
- [ ] `docs/FUNCTIONS_GUIDE.md` güncellendi
- [ ] `docs/runbooks/operations.md` güncellendi (gerekirse)
- [ ] `docs/architecture/architecture.md` güncellendi (gerekirse)
- [ ] Arayüz/akış değiştiğinde `/admin/docs` (`backend/resources/views/admin/docs.blade.php`) güncellendi
- [ ] Yeni API/arayüz akışı için örnekler eklendi/güncellendi
- [ ] Belgeler çalışan sürüme karşı doğrulandı

## İnceleme kapısı
- İnceleyen, gerekli belge güncellemelerini içermeyen özellik değişikliklerini reddetmelidir.
