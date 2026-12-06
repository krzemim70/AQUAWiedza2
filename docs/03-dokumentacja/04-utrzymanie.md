# Utrzymanie

## Harmonogram

Zadania rejestruje [routes/console.php](../../routes/console.php). Wszystkie mają blokady `onOneServer()` i `withoutOverlapping()`. Przy wielu instancjach użyj wspólnego cache z tym samym prefiksem. Na serwerze uruchamiaj `php artisan schedule:run` co minutę i sprawdź konfigurację przez `php artisan schedule:list`.

| Zadanie | Częstotliwość | Działanie |
|---|---|---|
| `scheduler-heartbeat` | Co minutę | Zapisuje w cache aktualny znacznik czasu działania harmonogramu dla kontroli zdrowia (`/up/szczegoly`). |
| `expire-fishroom` | Codziennie | Kończy wygasłe nadania Fishroom i zapisuje zmianę w historii. |
| `purge-unverified-accounts` | Codziennie | Usuwa stare niepotwierdzone konta inne niż administracyjne. |
| `expire-offers` | Co godzinę | Oznacza wygasłe opublikowane oferty i zamyka okresy ich cen. |
| `expire-overdue-orders` | Co minutę | Zamyka zamówienia po upływie terminu decyzji sklepu, korekty, płatności online lub odbioru oraz zwalnia rezerwacje. |
| `purge-offer-imports` | Co godzinę | Czyści pliki i wiersze importów po terminie retencji. |
| `purge-shop-archives` | Co godzinę | Usuwa wygasłe pliki archiwów danych sklepu (ZIP) z dysku prywatnego (`local`) oraz przeterminowane rekordy `shop_archive_exports`. |
| `purge-shop-api-logs` | Codziennie | Usuwa wygasłe klucze idempotencji API sklepów i przeterminowane logi dostarczeń webhooków. |
| `shop-daily-reports` | Co godzinę | Po osiągnięciu ustawionej godziny tworzy brakujący raport za poprzednią lokalną dobę dla sklepu aktywnego lub zawieszonego. Domyślnie od 10:00 w strefie `Europe/Warsaw`. |
| `pseudonymize-orders` | Codziennie | Pseudonimizuje zamówienia po upływie retencji kontaktu. |
| `notify-record-watchers` | Co 15 minut | Sprawdza dostępność, kolejkuje wiadomości i wygasza powiadomione obserwacje po okresie retencji. |
| `send-due-reminders` | Co godzinę | Po ustawionej godzinie wysyła dzienne powiadomienia push o przypomnieniach z terminem na dziś oraz uruchamia kontrolę zapasów. |
| `backup-run` | Codziennie (pora z `BACKUP_SCHEDULE_AT`, domyślnie `02:30` UTC) | Tworzy kopię zapasową bazy (`mysqldump`) i plików `storage/app/{public,private}` oraz usuwa kopie starsze niż retencja. |
| `backup-verify` | Codziennie (pora z `BACKUP_VERIFY_SCHEDULE_AT`, domyślnie `03:30` UTC) | Odtwarza najnowszą kopię do osobnej bazy próbnej (`BACKUP_VERIFY_DATABASE`) i sprawdza integralność tabel, liczby wierszy kluczowych tabel oraz archiwum plików. |

Godzina codziennych wywołań harmonogramu bez wskazanej godziny to północ strefy aplikacji (UTC). Doba raportu jest liczona w `APP_DISPLAY_TIMEZONE`. Starszy pominięty dzień uzupełnij przez `php artisan shops:daily-reports --date=RRRR-MM-DD`. Klucz sklepu i dnia zapobiega dublowaniu raportu. Gdy raport już istnieje, a jego wysyłka zakończyła się błędem, ponów zadanie wysyłki z kolejki.

## Kolejka i poczta

- Używaj `QUEUE_CONNECTION=database` i nadzoruj proces `php artisan queue:work database --sleep=3 --timeout=60`. Czas workera musi być krótszy niż `DB_QUEUE_RETRY_AFTER` (domyślnie 90 s). Po wdrożeniu lub zmianie konfiguracji odśwież cache konfiguracji i wykonaj `php artisan queue:restart`.
- Globalne `after_commit` połączenia bazodanowego ma wartość `false`. Operacje zależne od zapisu używają jawnie `DB::afterCommit`, `->afterCommit()` lub `ShouldQueueAfterCommit`, np. zdarzenie rejestracji, import CSV i poczta o zamówieniach.
- Kolejkowana poczta korzystająca z `QueuedMail` ma trzy próby, z odstępami 60 i 300 s. Import CSV ma trzy próby na zadanie, zapisuje w partiach do 100 wierszy i po wyczerpaniu prób odnotowuje błąd importu. Wiadomość z wynikiem importu jest wysyłana w trakcie obsługi zadania przy błędach w raporcie lub nieudanym imporcie, jeśli odbiorca nadal należy do zespołu. Sprawdzaj log oraz `php artisan queue:failed`. Po usunięciu przyczyny ponów konkretne zadanie przez `php artisan queue:retry <uuid>`.
- E-maile obejmują weryfikację, reset hasła, zdarzenia zamówień, raporty dobowe, wynik importu CSV i dostępność obserwowanego rekordu. W produkcji skonfiguruj SMTP przez `MAIL_*` i zweryfikowany adres `MAIL_FROM_ADDRESS`. Ustaw SPF, DKIM i DMARC po stronie domeny nadawcy, a przed publikacją sprawdź doręczenie i linki pod docelową domeną.
- Lokalnie można użyć `MAIL_MAILER=log` i [podglądu HTML](01-uruchomienie.md#podgląd-poczty). Przy sprawdzaniu obserwacji znacznik jest zapisywany po przyjęciu wiadomości przez kolejkę. Awaria pomiędzy tymi krokami może spowodować ponowienie.

## Retencja i prywatność

| Dane | Zachowanie |
|---|---|
| Niepotwierdzone konta | Domyślnie usuwane po 30 dniach od rejestracji, po ponownym sprawdzeniu stanu konta. Wiek i wielkość porcji są w `identity.pending.*`. |
| Import CSV | `shops.import.csv.retention_hours`, domyślnie 24 godziny. Zadanie usuwa plik i wiersz partii po wygaśnięciu. |
| Archiwum danych sklepu (ZIP) | `shops.archive.export.retention_hours`, domyślnie 24 godziny (odstęp generowania `cooldown_minutes`, domyślnie 60 min). Pliki ZIP trafiają wyłącznie na dysk prywatny (`storage/app/private/shop-archives`), są udostępniane przez podpisany wygasający link dla właściciela sklepu z audytem pobrań, a zadanie `purge-shop-archives` usuwa wygasłe pliki i rekordy co godzinę. |
| Obserwacje z wysłaną wiadomością | Po upływie `shops.watch.retention_days` od powiadomienia (domyślnie 14 dni) są oznaczane jako usunięte. |
| Kontakt zamówienia | Po terminie liczonym od stanu końcowego (`shops.orders.pseudonymize_days`, domyślnie 90 dni) lub przy usunięciu konta. Pseudonimizacja usuwa migawkę kontaktu i powiązanie z klientem oraz czyści notatkę i powody w historii. Pozostają m.in. kod zamówienia, stany, daty, pozycje i kwoty. Odczyt ukrywa kontakt już z upływem terminu. |
| Usunięcie konta | Usuwa prywatne dane konta z zależnościami, token resetu i sesje bazodanowe. Zamówienia są pseudonimizowane, a opinie tracą powiązanie z autorem. |

## Wdrożenie

Wzorzec konfiguracji produkcyjnej znajduje się w [.env.production.example](../../.env.production.example), a skrypt wdrożenia dla Linuxa w [scripts/deploy.sh](../../scripts/deploy.sh).

| Obszar | Konfiguracja |
|---|---|
| Aplikacja | `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` z publicznym adresem HTTPS, `APP_LOCALE=pl` i `APP_DISPLAY_TIMEZONE` dla prezentacji dat. Ten sam `APP_KEY` w aplikacji HTTP i workerze. |
| Logi | `LOG_STACK=daily`, `LOG_LEVEL=warning`, `LOG_DAILY_DAYS=14` (w produkcji `config/logging.php` domyślnie stosuje rotację dzienną i poziom `warning`). |
| Reverse proxy | Ustaw `TRUSTED_PROXIES` (np. `127.0.0.1` lub listę adresów CIDR po przecinku; podłączone w `bootstrap/app.php` przez `config/trustedproxy.php`), aby aplikacja poprawnie rozpoznawała HTTPS (`X-Forwarded-Proto`), HSTS, podpisane linki i adresy klientów w limitach żądań. Puste pole wyłącza ufanie nagłówkom proxy. |
| Baza i procesy | Ustaw `DB_*`, `QUEUE_CONNECTION=database`, `CACHE_STORE=database` i `SESSION_DRIVER=database`. Wdrożenie wykonuj przez `bash scripts/deploy.sh` (tryb konserwacji `down --render="errors::503"`, `composer install --no-dev`, `npm ci && npm run build`, `migrate --force`, `storage:link --force`, `optimize`, `queue:restart`, `up`). Uruchom nadzorowanego workera i harmonogram. |
| Tryb konserwacji i błędy | Strony `403`, `404`, `419`, `429`, `500` i `503` mają polskie komunikaty. Strony `500` i `503` nie generują linków ani wywołań `route()`, dzięki czemu prerenderowana strona `errors::503` działa bezpiecznie podczas wdrożenia i awarii. |
| Sesje | Używaj HTTPS, ustaw `SESSION_SECURE_COOKIE=true` i zachowaj `SESSION_HTTP_ONLY=true`. |
| Powiadomienia Web Push | Ustaw `VAPID_SUBJECT`, `VAPID_PUBLIC_KEY` i `VAPID_PRIVATE_KEY` dla powiadomień przeglądarek. |
| Indeksowanie | `APP_INDEXABLE=true` dla wdrożenia przeznaczonego do indeksowania. Na stagingu ustaw jawnie `false`, zwłaszcza przy `APP_ENV=production`. Przy `false` aplikacja zwraca `X-Robots-Tag: noindex` i `Disallow: /` w robots. Panele dostają `noindex` także na produkcji indeksowanej. |
| Import CSV | W konfiguracji PHP serwera ustaw `upload_max_filesize = 12M` i `post_max_size = 13M`, a na serwerze WWW odpowiedni limit żądań, np. `client_max_body_size 13m;` dla nginx. Limity aplikacji nadal wynikają z `shops.import.csv`. |
| Eksport archiwum ZIP sklepu | Wymagane jest aktywne rozszerzenie PHP `zip` (`ZipArchive`) na serwerze HTTP oraz workerze kolejki. Upewnij się, że katalog `storage/app/private` ma uprawnienia zapisu dla procesu workera oraz że harmonogram uruchamia `purge-shop-archives` (sprzątanie wygasłych plików). |
| Płatności online | Sterownik testowy `fake` (`PAYMENTS_DRIVER=fake`) działa wyłącznie w `local`/`testing` albo przy jawnym `PAYMENTS_ALLOW_FAKE=true` poza `production`. Na produkcji bez realnego operatora (np. `PAYMENTS_DRIVER=disabled` lub `fake`) inicjacja płatności online jest wyłączona (oferty działają wyłącznie z płatnością w sklepie), a `/_symulator-platnosci/*` i `POST /webhooki/platnosci/fake` zwracają `404`. |
| Nagłówki i CSP | Middleware `SecurityHeaders` wysyła `Content-Security-Policy-Report-Only` (domyślnie `CSP_ENFORCE=false`) albo egzekwujący `Content-Security-Policy` (`CSP_ENFORCE=true`) z dyrektywą `report-uri /csp-raport`. Odbiornik `POST /csp-raport` (limit 30/min na IP, bez CSRF) zapisuje oczyszczone raporty naruszeń w logu aplikacji (`warning`). Ścieżki `/api/*` otrzymują `X-Content-Type-Options: nosniff`, `Referrer-Policy`, `X-Frame-Options: DENY` oraz HSTS na produkcji po HTTPS. |
| Limity żądań | Osobne limity `throttle` chronią logowanie po IP (`POST /logowanie`, 20/min oprócz limitu 5/min na `email\|ip`), zmianę hasła (`POST /moje-konto/haslo`, 6/min), usunięcie konta (`DELETE /moje-konto/prywatnosc/konto`, 5/min), wysyłkę koszyka (`POST /koszyk/wyslij`, 10/min), inicjację płatności (`POST /zamowienia/{order}/oplac`, 10/min), webhooki płatności (`POST /webhooki/platnosci/{provider}`, 60/min) i raporty CSP (`POST /csp-raport`, 30/min). |
| Administrator i przełączniki startowe | Panel używa osobnego guarda i obsługuje logowanie aplikacją uwierzytelniającą z kodami odzyskiwania. Wymóg 2FA (`accounts.admin_two_factor_required = true`), ukrycie zdjęć testowych (`knowledge_base.photos.show_test = false`) oraz wymóg zatwierdzania zdjęć od sklepów (`knowledge_base.photos.shop_requires_approval = true`) są włączone domyślnie. `DatabaseSeeder` wyłącza wymóg 2FA wyłącznie przy uruchomieniu w `APP_ENV=local`, a konfiguracja `DEV_*` nie jest wczytywana poza środowiskami `local` i `testing`. Kreator akwarium ma globalny wyłącznik `advisor.creator.enabled` (domyślnie `true`). |
| Baza wiedzy | Po wdrożeniu normalizacji tekstów ponownie uruchom import katalogu (`php artisan kb:import <katalog>`), aby znormalizować istniejące teksty. |

## Kopie i monitoring

### Monitoring

- `GET /up` pozostaje lekkim sprawdzeniem startu aplikacji (zwolnionym z trybu konserwacji i z przekierowań SEO).
- `GET /up/szczegoly` to szczegółowa kontrola zdrowia w formacie JSON (`Cache-Control: no-store, private`, `X-Robots-Tag: noindex`), chroniona tokenem `HEALTH_CHECK_TOKEN` przekazywanym w nagłówku `Authorization: Bearer <token>` lub `X-Health-Token: <token>`. Bez ustawionego tokenu endpoint zwraca `403`, a przy błędnym tokenie `401`.
- Odpowiedź `/up/szczegoly` zwraca status `200` (`status: "ok"`) lub `503` (`status: "degraded"`) oraz sekcję `checks`:
  - `database` — połączenie z bazą (`SELECT 1`),
  - `queue` — liczba zadań w tabeli `jobs` i wiek najstarszego gotowego zadania względem `HEALTH_MAX_JOB_AGE_SECONDS` (domyślnie `300` s),
  - `failed_jobs` — liczba rekordów w `failed_jobs` względem `HEALTH_MAX_FAILED_JOBS` (domyślnie `0`),
  - `scheduler` — czas ostatniego zapisu zadania `scheduler-heartbeat` i jego wiek względem `HEALTH_HEARTBEAT_MAX_AGE_SECONDS` (domyślnie `180` s).

### Kopie zapasowe i próba odtworzenia

- Konfiguracja znajduje się w [config/operations.php](../../config/operations.php): katalog `BACKUP_DIRECTORY` (domyślnie `storage/backups`, w produkcji zalecany katalog poza repozytorium, np. `/var/backups/aikwarium`), retencja `BACKUP_RETENTION_DAYS` (domyślnie `14` dni), pory w harmonogramie `BACKUP_SCHEDULE_AT` (`02:30`) i `BACKUP_VERIFY_SCHEDULE_AT` (`03:30`) oraz baza próbna `BACKUP_VERIFY_DATABASE`.
- `php artisan backup:run` uruchamia `mysqldump` z poświadczeniami przekazanymi w tymczasowym pliku opcji `--defaults-extra-file` (uprawnienia `0600`, usuwany po zakończeniu; hasło nigdy nie trafia do argumentów procesu), kompresuje zrzut do `database.sql.gz`, tworzy archiwum `storage.tar.gz` z katalogów `storage/app/public` i `storage/app/private`, zapisuje `manifest.json` (sumy SHA-256, liczba tabel i liczba wierszy kluczowych tabel) oraz usuwa kopie starsze niż `BACKUP_RETENTION_DAYS`.
- `php artisan backup:verify` weryfikuje sumy SHA-256 i strukturę `storage.tar.gz`, czyści osobną bazę próbną `BACKUP_VERIFY_DATABASE` (odmawia uruchomienia, jeśli nie jest skonfigurowana lub pokrywa się z bazą główną), odtwarza zrzut przez `mysql` z tymczasowym plikiem `--defaults-extra-file`, a następnie sprawdza liczbę tabel oraz zgodność liczby wierszy kluczowych tabel (`migrations`, `users`, `setting_versions`, `catalog_records`, `shops`) z `manifest.json`.
