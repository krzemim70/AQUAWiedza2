# Fotomodel — lokalne modele 3D ryb ze zdjęć

Narzędzie buduje lekkie modele 3D ryb w formacie GLB z pojedynczego zdjęcia z boku. Pracuje w pełni lokalnie, bez usług zewnętrznych i bez dorysowywania brakujących fragmentów: sylwetka ryby jest wycinana ze zdjęcia, a następnie „napompowywana” wzdłuż mapy odległości (`z = ±grubość · H · sqrt(d / dmax)`), z tą samą teksturą po obu bokach.

## Instalacja środowiska na dysku E: (bez zapisów na C:)

Wszystkie zależności, pamięć podręczna `pip` oraz wagi segmentacji powinny znajdować się na dysku `E:`.

```powershell
# Ustawienie katalogów roboczych na E: (w bieżącej sesji PowerShell)
$env:PIP_CACHE_DIR = "E:\workspace\aqua\tools\pip-cache"
$env:U2NET_HOME = "E:\workspace\aqua\tools\fotomodel-models"
$env:TEMP = "E:\workspace\aqua\tools\tmp"
$env:TMP = "E:\workspace\aqua\tools\tmp"

# Utworzenie środowiska Python 3.12 na E:
py -3.12 -m venv E:\workspace\aqua\tools\fotomodel-venv

# Instalacja zależności (CPU, bez pakietów GPU)
E:\workspace\aqua\tools\fotomodel-venv\Scripts\python.exe -m pip install --upgrade pip
E:\workspace\aqua\tools\fotomodel-venv\Scripts\python.exe -m pip install -r scripts\fotomodel\requirements.txt
```

Pliki wag sesji (domyślnie `isnet-general-use.onnx`, opcjonalnie `birefnet-general` lub `birefnet-general-lite`) są przechowywane w katalogu wskazanym przez `U2NET_HOME` (`E:/workspace/aqua/tools/fotomodel-models`). Skrypt `fotomodel.py` ustawia tę zmienną automatycznie, jeśli nie została zdefiniowana w powłoce.

Do podglądu 3D (`podglad`) wymagane są zainstalowane zależności JavaScript repozytorium (`node_modules/three`).

## Kolejność poleceń

Domyślny katalog roboczy to `E:/workspace/aqua/tools/tmp/fotomodel` (poza repozytorium). Można go zmienić parametrem `--katalog`.

### 1. Wycięcie tła (`wytnij`)

```powershell
E:\workspace\aqua\tools\fotomodel-venv\Scripts\python.exe scripts\fotomodel\fotomodel.py wytnij storage\app\public\kb\2026\10\*.jpg
```

Polecenie automatycznie **pomija zdjęcia już wycięte** w katalogu roboczym (obecne w `indeks.json` z kompletem plików w `oryginaly/`, `wycinki/` i `maski/`). Aby wyciąć ponownie wszystkie podane pliki, dodaj flagę `--od-nowa`. Podczas pracy wypisywany jest postęp z szacowanym czasem pozostałym do końca, a `indeks.json` jest zapisywany po każdym zdjęciu (przerwane przetwarzanie można bezpiecznie wznowić).

Parametry wyboru sesji, odbarwiania płetw i wycinania wybranych ryb:
- `--sesja <nazwa>` - wybór sesji `rembg` (domyślnie `isnet-general-use`; dozwolone także `birefnet-general` i `birefnet-general-lite`). Nazwa użytej sesji zapisuje się w `indeks.json` i jest widoczna na karcie ryby w przeglądzie.
- `--odbarwienie <0..1>` - domyślna siła odbarwiania półprzezroczystych płetw z lokalnego koloru tła (domyślnie `0.65`, `0` wyłącza odbarwienie). Indywidualne nadpisanie dla pojedynczej ryby zapisywane jest w `korekty/<id>.json` i przeżywa ponowne wycięcie.
- `--tylko <id...>` - ponowne wycięcie wyłącznie wskazanych ryb (korekty z `korekty/<id>.png`, nadpisania odbarwienia z `korekty/<id>.json` oraz parametry w `decyzje.json` pozostają nietknięte, a status ryby wraca na **Oczekuje**, ponieważ wycinek się zmienił). Dla ryb już zapisanych w indeksie nie trzeba powtarzać ścieżki do całego katalogu zdjęć:

```powershell
E:\workspace\aqua\tools\fotomodel-venv\Scripts\python.exe scripts\fotomodel\fotomodel.py wytnij --sesja birefnet-general-lite --tylko Paracheirodon-innesi-1 Ancistrus-dolichopterus-6
```

**Kiedy użyć innej sesji wycinania:**
- `isnet-general-use` (domyślna) — szybka na CPU; sprawdza się dla większości wyraźnych ryb na jednolitym lub kontrastowym tle.
- `birefnet-general-lite` — lepiej zachowuje półprzezroczyste płetwy oraz ciemne fragmenty ryby na ciemnym tle przy umiarkowanym czasie na CPU; dobry pierwszy wybór dla problematycznych gatunków wycinanych punktowo przez `--tylko`.
- `birefnet-general` — najdokładniejsza na delikatnych promieniach płetw i zdjęciach o niskim kontraście, ale wyraźnie wolniejsza na CPU (wymaga też większego pliku wag w `U2NET_HOME`); najlepiej stosować ją wybiórczo z `--tylko <id...>`.

Co powstaje w katalogu roboczym:
- `oryginaly/<Nazwa>.jpg` — kopie zdjęć źródłowych z uwzględnieniem orientacji EXIF,
- `wycinki/<Nazwa>.png` — wycinki RGBA,
- `maski/<Nazwa>.png` — 8-bitowe miękkie maski alfy w skali szarości (zachowana największa spójna część, wypełnione małe zamknięte dziury, odcięte oderwane fragmenty tła i znaków wodnych),
- `korekty/<Nazwa>.png` - opcjonalne 8-bitowe warstwy ręcznej korekty maski z przeglądu (`255` = dodaj do ryby, `0` = usuń z ryby, `128` = bez zmiany); przeżywają ponowne wycięcie i mają pierwszeństwo przed maską,
- `korekty/<Nazwa>.odbarwienie.png` - opcjonalne 8-bitowe warstwy pędzla odbarwienia z przeglądu (`255` = Odbarw, waga 1; `0` = Chroń, waga 0; `128` = waga automatyczna); przeżywają ponowne wycięcie i działają w `wytnij`, `przeglad` oraz `zbuduj`,
- `korekty/<Nazwa>.json` - opcjonalne nadpisanie siły odbarwienia tła płetw (`0..1`) dla pojedynczej ryby z przeglądu; przeżywa ponowne wycięcie i jest używane w `wytnij`, `przeglad` oraz `zbuduj`,
- `indeks.json` - lista przetworzonych zdjęć wraz z nazwą sesji (`sesja`), domyślną siłą odbarwienia (`odbarwienie`), podpowiedzią kierunku głowy i ostrzeżeniami:
  - `glowa_podpowiedz` (`prawo` / `lewo`) - prosta heurystyka z mapy odległości maski porównująca grubość ciała w skrajnych 20% długości (koniec z wąską nasadą ogona i płetwą traktowany jest jako ogon),
  - `ostrzezenia` - lista sygnałów do ręcznej weryfikacji (nie odrzucają ryby automatycznie): więcej niż jedna duża spójna część (kilka ryb), maska dotykająca krawędzi zdjęcia (ryba ucięta), udział maski poniżej 4% kadru, proporcje nietypowe dla widoku z boku (`wysokość > szerokość × 1,6` przy braku wyraźnych wysokich płetw) oraz `przebarwienie_tlem` (znaczny odsetek pikseli płetw i krawędzi o barwie bliskiej lokalnemu tłu w przestrzeni Lab).

### 2. Ręczny przegląd i decyzje (`przeglad`)

```powershell
E:\workspace\aqua\tools\fotomodel-venv\Scripts\python.exe scripts\fotomodel\fotomodel.py przeglad
```

Otwórz wypisany przy starcie adres lokalny (`http://127.0.0.1:8765/`) lub adres IPv4 komputera w sieci lokalnej (domyślny nasłuch `--host 0.0.0.0`). Serwery `przeglad` i `podglad` działają bez logowania, więc uruchamiaj je tylko w zaufanej sieci; opcja `--host 127.0.0.1` ogranicza dostęp do tego komputera. Interfejs wspiera przegląd pojedynczy i wsadowy:
- filtry: **Wszystkie**, **Oczekujące**, **Do sprawdzenia** (ryby z ostrzeżeniami z wycinania), **Przebarwione płetwy** (ryby z ostrzeżeniem `przebarwienie_tlem`), **Zatwierdzone**, **Odrzucone** oraz wyszukiwanie po nazwie,
- **ostrzeżenia** oraz nazwa użytej **sesji wycinania** wyświetlane wyraźnie na karcie (ostrzeżenia nie odrzucają automatycznie),
- **Kierunek głowy na zdjęciu** wstępnie ustawiony według podpowiedzi z maski z oznaczeniem **„podpowiedź — sprawdź”**,
- podgląd na żywo na ciemnym i jasnym tle, regulacja **Progu alfy (bryła 3D)**, **Odbarwienia tła płetw** (suwak `0,00..1,00` zapisujący nadpisanie w `korekty/<id>.json` i ponownie przeliczający wycinek tej ryby) oraz **Grubości** (domyślnie `0,12` wysokości na stronę),
- **pędzel korekty maski i odbarwienia** do naprawy brakujących płetw, krawędzi i zafarbu tła: tryby **Dodaj do ryby** (`D`) / **Usuń z ryby** (`U`) / **Odbarw** (`B`, waga 1) / **Chroń** (`C`, waga 0), rozmiar pędzla, półprzezroczysta nakładka maski nad oryginałem z podglądem na żywo, przybliżenie **1× / 2× / 3×**, **Cofnij** / **Ponów** i **Wyczyść korekty**; obsługuje mysz, dotyk i rysik (`PointerEvent`), a zmiany zapisuje automatycznie do `<katalog>/korekty/<id>.png` oraz `<katalog>/korekty/<id>.odbarwienie.png`,
- przycisk wsadowy **„Zatwierdź wszystkie bez ostrzeżeń z bieżącym filtrem”** z licznikiem i oknem potwierdzenia (obejmuje oczekujące ryby bez ostrzeżeń, nie nadpisuje wcześniej odrzuconych),
- **skróty klawiszowe** z widoczną pomocą i przełącznikiem włączenia/wyłączenia (WCAG 2.2 AA): `Z` — zatwierdź aktywną kartę i przejdź dalej, `O` — odrzuć i przejdź dalej, `←` / `→` — poprzednia / następna karta, `D` — Dodaj do ryby, `U` — Usuń z ryby, `M` — nakładka maski, `[` / `]` — rozmiar pędzla, `1` / `2` / `3` — przybliżenie, `Ctrl+Z` / `Ctrl+Y` — cofnij / ponów korektę, `Esc` — wyłącz pędzel (nie ingerują w pola tekstowe).

**Jak poprawiać brakujące płetwy:**
1. Jeśli na karcie brakuje przezroczystej płetwy ogonowej lub ciemnego fragmentu pyska, najpierw spróbuj ponownego wycięcia lepszą sesją (`wytnij --sesja birefnet-general-lite --tylko <id>` lub `birefnet-general`).
2. Na stronie przeglądu włącz przybliżenie **2×** lub **3×** (`2` / `3`) i upewnij się, że **Nakładka maski** (`M`) jest włączona: turkus pokazuje bryłę po progu, jasnoniebieski miękkie półprzezroczyste płetwy, zieleń obszary ręcznie dodane, a czerwień usunięte.
3. Wybierz **Dodaj do ryby** (`D`), dobierz rozmiar pędzla (`[` / `]`) i domaluj brakujący fragment płetwy na oryginale — efekt pojawia się od razu w podglądach na ciemnym i jasnym tle. Nadmiar tła usuń trybem **Usuń z ryby** (`U`).
4. Po zakończeniu zatwierdź rybę (`Z`) i uruchom ponownie `zbuduj`. Warstwa korekty zostaje w `korekty/<id>.png` nawet po kolejnym uruchomieniu `wytnij`.

**Dostępność edytora maski:** wszystkie przyciski, przełączniki trybu, przybliżenie, rozmiar pędzla, cofanie/ponawianie i czyszczenie korekt mają czytelne etykiety i pełną obsługę z klawiatury (a jednoliterowe skróty można wyłączyć przełącznikiem w nagłówku). Samo precyzyjne malowanie warstwy korekty na obrazie wymaga jednak urządzenia wskazującego (myszy, ekranu dotykowego lub rysika).

Decyzje zapisują się na bieżąco w `<katalog>/decyzje.json`, a warstwy korekty w `<katalog>/korekty/<id>.png`.

### 3. Zbudowanie modeli GLB (`zbuduj`)

```powershell
E:\workspace\aqua\tools\fotomodel-venv\Scripts\python.exe scripts\fotomodel\fotomodel.py zbuduj
```

Parametry opcjonalne:
- `--trojkaty` (domyślnie `2500`) — docelowa liczba trójkątów siatki na rybę; steruje bezpośrednio gęstością siatki (krawędź sylwetki nadal wyznacza alfa tekstury, a jakość i rozdzielczość tekstury pozostają bez zmian),
- `--limit-kb` (domyślnie `60`) — docelowy próg rozmiaru pliku GLB w KB do raportowania (`[OK]` / `[>60 KB]`).

Dla każdej **zatwierdzonej** ryby polecenie generuje:
- `<katalog>/glb/<Nazwa>.glb` — lekki dwuarkuszowy model 3D (ok. 2 500 trójkątów, cel rozmiaru ≤ 60 KB, długość wzdłuż osi `X = 1,0`, głowa w stronę `+X`, góra w stronę `+Y`, materiał PBR `alphaMode: BLEND`, `roughness: 0,45`, kolory tekstury rozlane pod przezroczyste piksele). Wypukłość geometrii powstaje z maski po **Progu alfy** i warstwie korekty, natomiast kanał alfa tekstury używa wygładzonej 8-bitowej surowej maski obciętej poniżej niskiego progu (`16`) i połączonej z `korekty/<Nazwa>.png` (obszary dodane = pełne krycie, usunięte = zero), co zachowuje delikatne, półprzezroczyste płetwy bez obwódki,
- `<katalog>/manifest-szkic.json` — szkic manifestu w formacie `ImportVisualAssets` ze ścieżkami `creator/fauna/<Nazwa>.glb`.

Pola `licence`, `author`, `source` są puste, a flagi `verified`, `publication`, `modification`, `frame_export` mają wartość `false`. Import przez `ImportVisualAssets` celowo zakończy się błędem walidacji, dopóki właściciel nie potwierdzi praw do każdego zdjęcia.

### 4. Podgląd 3D (`podglad`)

```powershell
E:\workspace\aqua\tools\fotomodel-venv\Scripts\python.exe scripts\fotomodel\fotomodel.py podglad
```

Otwórz wypisany adres lokalny (`http://127.0.0.1:8766/`) lub adres IPv4 w sieci lokalnej (domyślny nasłuch `--host 0.0.0.0`, można ograniczyć przez `--host 127.0.0.1`). Podgląd korzysta lokalnie z `node_modules/three` (przez `importmap`), wyświetla zatwierdzone ryby w ciemnej wodzie z falą ciała w shaderze wierzchołków oraz pozwala przełączać widok z boku, widok 3/4, pojedynczą rybę i kolor tła.

Do powtarzalnych zrzutów porównawczych służy parametr `?zrzut=1` (zatrzymuje animację w stałej pozie, ustawia stałą kamerę i ukrywa pasek sterowania):
- `http://127.0.0.1:8766/?zrzut=1` — widok 3/4,
- `http://127.0.0.1:8766/?zrzut=1&widok=bok` — widok z boku,
- `http://127.0.0.1:8766/?zrzut=1&ryba=<Nazwa>` — pojedyncza ryba.

## Wybór formatu tekstury i geometrii w GLB

W plikach GLB zastosowano dwa standardowe rozszerzenia glTF 2.0 obsługiwane natywnie przez `GLTFLoader` w Three.js bez dodatkowych dekoderów:
- **`EXT_texture_webp`** (tekstura RGBA WebP bez duplikowania zapasowego PNG, jakość 88) — zachowuje szczegółowość rysunku i płynną krawędź alfy przy niskiej wadze pliku.
- **`KHR_mesh_quantization`** (`INT16` dla pozycji, `INT8` dla normalnych, `UINT16` dla UV) — zmniejsza rozmiar siatki o połowę względem nieskompresowanego `FLOAT32`, dzięki czemu siatka ok. 2 500 trójkątów razem z teksturą mieści się w docelowych ≤ 60 KB na rybę (do scen z wieloma rybami jednocześnie).

## Kryteria akceptacji

- Ryba ostra (w granicach rozdzielczości źródła), bez ząbkowanej krawędzi siatki (krawędź wyznacza alfa tekstury).
- Brak jasnej ani ciemnej obwódki wokół płetw zarówno na ciemnej wodzie, jak i na jasnym tle testowym.
- Brak fragmentów tła, znaków wodnych i uciętych płetw w sylwetce.
- Poprawna orientacja: głowa skierowana w `+X`, grzbiet w `+Y`, długość sylwetki = `1,0`.
- Naturalna wypukłość boków w widoku 3/4 bez ostrych załamań cieniowania wzdłuż linii grzbietu.
- Płynna fala ogona w podglądzie 3D przy niemal nieruchomej głowie.
- Siatka ok. 2 500 trójkątów (domyślnie) i rozmiar pliku GLB ≤ 60 KB na rybę.

## Ograniczenia

- **Zdjęcie z boku:** metoda wymaga ujęcia z profilu; ryby fotografowane pod dużym skosem, z przodu lub zwinięte w łuk należy odrzucić w przeglądzie.
- **Rozdzielczość źródła:** obecne zdjęcia `450×300 px` ograniczają szczegółowość przy dużym zbliżeniu; po otrzymaniu plików pełnowymiarowych od dostawcy wystarczy ponownie przejść kroki `wytnij --od-nowa` → `przeglad` → `zbuduj`.
- **Symetria boków:** obie strony modelu korzystają z tego samego zdjęcia (nic nie jest dorysowywane).
- **Licencja:** przed skopiowaniem GLB do zasobów kreatora i uruchomieniem `ImportVisualAssets` licencja zdjęcia źródłowego musi jawnie pozwalać na modyfikację (wycięcie i przetworzenie do bryły 3D), publikację oraz eksport kadru.

## Jak dodać kolejne ryby

1. Uruchom `wytnij` z katalogiem zdjęć i tym samym `--katalog` — już wycięte zdjęcia zostaną automatycznie pominięte (istniejące wpisy w `indeks.json` i decyzje w `decyzje.json` pozostają nietknięte).
2. Uruchom `przeglad`, sprawdź najpierw filtr **Do sprawdzenia**, a dla pozostałych użyj skrótów `Z`/`O`/`←`/`→` lub przycisku wsadowego w filtrze **Oczekujące**.
3. Uruchom `zbuduj` — zaktualizuje pliki w `glb/` oraz `manifest-szkic.json`.
4. Sprawdź efekt w `podglad`.
