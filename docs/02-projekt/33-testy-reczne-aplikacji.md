# Ręczne testy aplikacji Android

## Przygotowanie

Konto testowe opisuje plik `E:/workspace/aqua/tools/tmp-mobile/test-account.txt`. Pracuj wyłącznie na lokalnych danych. Po migracjach polecenie `php artisan mobile:seed-test E:/workspace/aqua/tools/tmp-mobile/test-account.txt` przygotowuje katalog referencyjny, sklep, konto i zbiornik. Jeżeli konto już istnieje, polecenie nie zmienia jego danych. Działa tylko w środowisku local.

W Git Bash uruchom środowisko: `source /e/workspace/aqua/tools/env.sh; unset PHPRC`. W katalogu projektu uruchom MySQL i serwer: `powershell.exe -File E:/workspace/aqua/tools/mysql-start.ps1`, następnie `php artisan serve --host=0.0.0.0 --port=8000`. Komputer i telefon muszą być w tej samej sieci Wi-Fi; zapora musi dopuszczać połączenie z portem 8000.

Adres API jest wpisywany podczas budowy. Dla emulatora ustaw `EXPO_PUBLIC_API_URL=http://10.0.2.2:8000`. Alternatywnie ustaw `http://localhost:8000` i wykonaj `adb reverse tcp:8000 tcp:8000`. Dla telefonu znajdź adres IPv4 komputera poleceniem `ipconfig` i ustaw np. `EXPO_PUBLIC_API_URL=http://192.168.1.10:8000`, używając rzeczywistego adresu. Zmiana adresu wymaga ponownego zbudowania APK.

W `mobile/` wykonaj `export EXPO_PUBLIC_TEST_HTTP=1`, ustaw właściwy `EXPO_PUBLIC_API_URL`, następnie `npx expo prebuild --platform android --clean` i w `mobile/android/` uruchom `./gradlew.bat assembleRelease`. Flaga HTTP jest przeznaczona wyłącznie do lokalnych testów; dla produkcji nie ustawiaj jej i użyj HTTPS. Dla emulatora zbuduj wariant z adresem `10.0.2.2:8000`.

Emulator: uruchom urządzenie, następnie `adb install -r E:/workspace/aqua/tools/tmp-mobile/aikwarium-test.apk` i otwórz Aikwarium. Telefon: włącz debugowanie USB, podłącz telefon i wykonaj to samo polecenie instalacji po zbudowaniu APK z adresem Wi-Fi telefonu. Można też skopiować APK na telefon i uruchomić instalację, dopuszczając ją w ustawieniach Androida.

Przy każdym scenariuszu wpisz wynik: **OK / błąd / uwagi**. Gdy brakuje konfiguracji lub danych, zapisz to w uwagach, nie uznawaj scenariusza za zaliczony.

## Scenariusze

1. **Logowanie i rejestracja.** Otwórz logowanie, wpisz dane z pliku konta i zaloguj się. Wyloguj się i przejdź do rejestracji, wprowadź nowe dane i wykonaj wymagane kroki weryfikacji. Oczekiwane: konto loguje się, formularz rejestracji sprawdza dane i pokazuje dalsze kroki. Google i Apple: wymaga konfiguracji. Wynik: __________
2. **Zgody.** Na nowym koncie sprawdź ekran zgód, spróbuj kontynuować bez wymaganych zgód, następnie je zaakceptuj. Oczekiwane: wymagane zgody blokują dalsze kroki do ich zaakceptowania. Wynik: __________
3. **Wiedza offline.** Przy połączeniu pobierz lub otwórz dostępne dane wiedzy, następnie wyłącz sieć i wróć do tych samych treści. Oczekiwane: pobrane dane są dostępne, brakujące dane i brak sieci są jasno sygnalizowane. Wynik: __________
4. **Katalog.** Otwórz katalog, wyszukaj pozycję i przejdź do jej szczegółów. Oczekiwane: lista i szczegóły odpowiadają dostępnym rekordom. Wynik: __________
5. **Doradca.** Otwórz Doradcę, wybierz dostępne dane i uruchom ocenę. Sprawdź uzasadnienie oraz przypadek brakujących danych. Oczekiwane: wynik ma podstawę w danych, a brak informacji jest oznaczony. Wynik: __________
6. **Kalkulatory.** Otwórz kalkulator, wprowadź poprawne wartości i oblicz wynik, następnie sprawdź puste lub nieprawidłowe pole. Oczekiwane: wynik jest czytelny, błędne dane są odrzucane. Wynik: __________
7. **Asystent.** Otwórz zakładkę, wybierz zbiornik i sprawdź dostępne wskazania oraz ich uzasadnienie. Oczekiwane: widoczne są dane zbiornika albo komunikat o ich braku. Wynik: __________
8. **Zbiorniki i pomiary.** Dodaj zbiornik, otwórz go, zapisz pomiar i ponownie otwórz szczegóły. Oczekiwane: zbiornik i pomiar pozostają zapisane; nieprawidłowe wartości są zgłaszane. Wynik: __________
9. **Skaner i zapasy.** Otwórz skaner, zezwól na aparat, zeskanuj kod produktu i zapisz go w zapasach. Sprawdź też odmowę dostępu do aparatu i nieznany kod. Oczekiwane: dostępny produkt można dodać, a pozostałe sytuacje mają czytelny komunikat. Wynik: __________
10. **Kup ponownie.** W zapasach wybierz zapisany produkt i opcję ponownego zakupu. Oczekiwane: aplikacja pokazuje dostępne oferty lub informuje o ich braku. Wynik: __________
11. **Plany.** Utwórz plan akwarium, dodaj dostępną pozycję i otwórz symulację oraz listę zakupów. Oczekiwane: zapisane pozycje są widoczne, a brak danych jest oznaczony. Wynik: __________
12. **Koszyk i dostawa.** Dodaj dostępną ofertę do koszyka, zmień ilość, wybierz odbiór lub dostawę i uzupełnij wymagane dane. Oczekiwane: koszyk przelicza podsumowanie i pokazuje dostępne sposoby realizacji. Wynik: __________
13. **Zamówienia i kod odbioru.** Złóż testowe zamówienie z odbiorem, otwórz jego szczegóły i sprawdź kod odbioru po osiągnięciu odpowiedniego stanu. Oczekiwane: szczegóły i kod odpowiadają stanowi zamówienia. Wynik: __________
14. **Obserwacje.** Wybierz ofertę lub rekord do obserwowania i otwórz listę obserwowanych; usuń obserwację. Oczekiwane: lista odzwierciedla dodanie i usunięcie. Wynik: __________
15. **Eksport danych.** W Koncie wybierz „Pobierz moje dane” i zapisz lub udostępnij plik. Oczekiwane: system pokazuje możliwość zapisania danych należących do konta. Wynik: __________
16. **Free, Pro i okres próbny.** Sprawdź plan w Koncie, uruchom okres próbny, jeśli jest dostępny, a następnie sprawdź stan i opcję rezygnacji. Oczekiwane: uprawnienia i komunikaty odpowiadają stanowi konta. Wynik: __________
17. **Kalendarz przypomnień.** Dodaj przypomnienie dla zbiornika, otwórz kalendarz i oznacz wystąpienie jako wykonane. Oczekiwane: termin i stan są widoczne po odświeżeniu. Wynik: __________
18. **Dziennik.** W szczegółach zbiornika otwórz dziennik, dodaj wpis i wróć do listy. Oczekiwane: zapisany wpis jest widoczny we właściwym zbiorniku. Wynik: __________
19. **Powiadomienia i preferencje.** W Koncie otwórz preferencje, zmień ustawienie i otwórz ekran ponownie; sprawdź też zgodę systemową. Oczekiwane: wybór zostaje zapisany. Dostarczenie push FCM: wymaga konfiguracji. Wynik: __________
