# Plan implementacji (stan na 30.11.2026)

Źródła: inwentaryzacja repozytorium i gałęzi, `16-zakupy-i-platnosci.md`, `19-kreator-fotorealistyczny.md`, `20-panel-admina-styl.md`, `21-system-dla-sklepow.md`, `04-utrzymanie.md`. Zasada: najpierw ścieżka do startu produkcyjnego (rezerwacja z płatnością w sklepie), równolegle prace niezależne.

## Fala 0 — porządek w gałęziach (krótko, bez nowego kodu)

| Gałąź | Co zrobić |
|---|---|
| `krok/zakupy-ustawienia` (ustawienia etapu I, regulamin dla sklepów) | aktualizacja z `master`, pełna bramka, scalenie |
| `krok/admin-seo` (SEO w panelu, przekierowania, mapa strony) | jw.; sprawdzić wpisy kreatora i kalkulatorów w mapie strony |
| `krok/kreator-kosmetyka` | jw. (jedna zmiana widoku) |
| `krok/admin-filtry` | brak kodu — wykonać od nowa pakiet filtrów (wchodzi w falę 1, panel admina) |
| `krok/kreator-interaktywny-projekt` | **nie scalać** (zastępuje go kreator fotorealistyczny); wydzielić i przejrzeć osobno zmiany niezwiązane z kreatorem (2FA, uruchamianie lokalne) |

## Fala 1 — ścieżka do startu + panel admina (równolegle)

| Tor | Pakiety | Zależność |
|---|---|---|
| **Zakupy etap I** | pakiet 2: sprzedawcy z NIP, dane sprzedawcy przy ofercie, oświadczenie o gatunkach zakazanych; pakiet 3: cykl zamówienia z płatnością przy odbiorze, częściowa dostępność, terminy i wygaszanie (równolegle); potem pakiet 4: koszyk i ekrany klienta (zamiast instrukcji przelewu) | po scaleniu ustawień etapu I |
| **Panel admina w stylu Demo Shop** (`20-panel-admina-styl.md`) | pakiet 1: motyw marki, powłoka, powiadomienia; pakiet 2: pulpit z widżetami i dziennik audytu; pakiet 3: kampanie i `/promocje` (równolegle); potem pakiet 4: zasoby (liczniki, wyszukiwanie globalne, zakładki, układ 2/3+1/3, filtry) i pakiet 5: panel sklepu | pakiety 4–5 po pakiecie 1 |
| **Przygotowanie startu** (praca ludzi) | serwer/staging (HTTPS, produkcyjne `.env`, `APP_LOCALE=pl`, worker, harmonogram), włączenie wymogu 2FA dla administratorów w `/admin/ustawienia` przed startem produkcyjnym, monitoring i kopie z próbą odtworzenia, SMTP z SPF/DKIM/DMARC, klucze VAPID, limity wgrywania, dane firmy, regulamin i polityka prywatności z prawnikiem (w tym P2B, Omnibus, pouczenie o żywych zwierzętach), zatwierdzenie zdjęć | — |

**Start produkcyjny** po fali 1: pełna bramka na zintegrowanym kodzie, testy E2E na stagingu (gość, akwarysta, sklep, admin; telefon), próba odtworzenia kopii.

## Fala 2 — utrzymanie sklepów: „Sklep i Magazyn” (MVP, `21-system-dla-sklepow.md` §4)

Pięć pakietów MVP: umowa powierzenia (RODO) i plany w ustawieniach; kartoteka magazynowa spięta z ofertami i etykiety z kodami; dostawy (ręcznie i CSV) z partiami i kwarantanną; straty/śnięcia; sprzedaż z lady z podsumowaniem stawek PTU do kasy fiskalnej; przychody i rozchody z eksportem dla biura rachunkowego. Bez własnego fakturowania i bez wirtualnej kasy. Etap rozszerzony później: spis z natury, faktury zakupowe z KSeF (XML), `JPK_MAG` na żądanie.

## Fala 3 — kreator fotorealistyczny (`19-kreator-fotorealistyczny.md`)

Architektura: 3D w przeglądarce (szkło, woda, dno, skały, korzenie, sprzęt jako modele) + fotograficzne karty dla ryb i roślin (wycięte zdjęcia z zachowaną półprzezroczystością płetw i liści, animowane w shaderze); zero grafik rysowanych kodem. Pakiety techniczne wg §6 dokumentu; równolegle praca ludzi: weryfikacja praw do posiadanych zdjęć, własne sesje zdjęciowe (80 najpopularniejszych gatunków w pierwszym rzucie), kilka skał i korzeni do skanowania, zgody producentów sprzętu, rejestr pochodzenia zasobów. Orientacyjnie 50–70 h pracy ludzi i 1,5–6,2 tys. zł.

## Później

Płatności online (etap II: oferty Tpay/Przelewy24, przełącznik momentu płatności), wysyłka paczkomatem/kurierem (bez żywych zwierząt), API i aplikacja mobilna, odbiór danych z urządzeń (Zigbee/Matter), dalsza redakcja bazy wiedzy.

## Decyzje właściciela potrzebne do startu fal

1. Kreator: akceptacja architektury (3D + karty zdjęciowe) i budżetu zasobów; kto robi sesje zdjęciowe.
2. Sklep i Magazyn: rekomendacje z `21-system-dla-sklepow.md` §5 (bez własnego fakturowania w MVP, sprzedaż z lady bez integracji z kasą, magazyn także dla towarów spoza katalogu, umowa powierzenia, dwa plany + 60 dni próby, `JPK_MAG` w etapie rozszerzonym).
3. Prawnik: dokumenty startowe oraz prawa do zdjęć i modeli (wg `19-kreator-fotorealistyczny.md` §5).
