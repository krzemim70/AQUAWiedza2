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

Plik wag sesji `isnet-general-use.onnx` musi znajdować się w katalogu wskazanym przez `U2NET_HOME` (`E:/workspace/aqua/tools/fotomodel-models`). Skrypt `fotomodel.py` ustawia tę zmienną automatycznie, jeśli nie została zdefiniowana w powłoce.

Do podglądu 3D (`podglad`) wymagane są zainstalowane zależności JavaScript repozytorium (`node_modules/three`).

## Kolejność poleceń

Domyślny katalog roboczy to `E:/workspace/aqua/tools/tmp/fotomodel` (poza repozytorium). Można go zmienić parametrem `--katalog`.

### 1. Wycięcie tła (`wytnij`)

```powershell
E:\workspace\aqua\tools\fotomodel-venv\Scripts\python.exe scripts\fotomodel\fotomodel.py wytnij storage\app\public\kb\2026\10\*.jpg
```

Polecenie automatycznie **pomija zdjęcia już wycięte** w katalogu roboczym (obecne w `indeks.json` z kompletem plików w `oryginaly/`, `wycinki/` i `maski/`). Aby wyciąć ponownie wszystkie podane pliki, dodaj flagę `--od-nowa`. Podczas pracy wypisywany jest postęp z szacowanym czasem pozostałym do końca, a `indeks.json` jest zapisywany po każdym zdjęciu (przerwane przetwarzanie można bezpiecznie wznowić).

Co powstaje w katalogu roboczym:
- `oryginaly/<Nazwa>.jpg` — kopie zdjęć źródłowych z uwzględnieniem orientacji EXIF,
- `wycinki/<Nazwa>.png` — wycinki RGBA,
- `maski/<Nazwa>.png` — miękkie maski alfy (zachowana największa spójna część, wypełnione małe zamknięte dziury, odcięte oderwane fragmenty tła i znaków wodnych),
- `indeks.json` — lista przetworzonych zdjęć wraz z:
  - `glowa_podpowiedz` (`prawo` / `lewo`) — prosta heurystyka z mapy odległości maski porównująca grubość ciała w skrajnych 20% długości (koniec z wąską nasadą ogona i płetwą traktowany jest jako ogon),
  - `ostrzezenia` — lista sygnałów do ręcznej weryfikacji (nie odrzucają ryby automatycznie): więcej niż jedna duża spójna część (kilka ryb), maska dotykająca krawędzi zdjęcia (ryba ucięta), udział maski poniżej 4% kadru, proporcje nietypowe dla widoku z boku (`wysokość > szerokość × 1,6` przy braku wyraźnych wysokich płetw).

### 2. Ręczny przegląd i decyzje (`przeglad`)

```powershell
E:\workspace\aqua\tools\fotomodel-venv\Scripts\python.exe scripts\fotomodel\fotomodel.py przeglad
```

Otwórz `http://127.0.0.1:8765/`. Interfejs wspiera przegląd pojedynczy i wsadowy:
- filtry: **Wszystkie**, **Oczekujące**, **Do sprawdzenia** (ryby z ostrzeżeniami z wycinania), **Zatwierdzone**, **Odrzucone** oraz wyszukiwanie po nazwie,
- **ostrzeżenia** wyświetlane wyraźnie na karcie (bez automatycznego odrzucania),
- **Kierunek głowy na zdjęciu** wstępnie ustawiony według podpowiedzi z maski z oznaczeniem **„podpowiedź — sprawdź”**,
- podgląd na żywo **Progu alfy** na ciemnym i jasnym tle oraz regulacja **Grubości** (domyślnie `0,12` wysokości na stronę),
- przycisk wsadowy **„Zatwierdź wszystkie bez ostrzeżeń z bieżącym filtrem”** z licznikiem i oknem potwierdzenia (obejmuje oczekujące ryby bez ostrzeżeń, nie nadpisuje wcześniej odrzuconych),
- **skróty klawiszowe** z widoczną pomocą i przełącznikiem włączenia/wyłączenia (WCAG 2.2 AA): `Z` — zatwierdź aktywną kartę i przejdź dalej, `O` — odrzuć i przejdź dalej, `←` / `→` — poprzednia / następna karta (nie ingerują w pola tekstowe, suwaki ani przełączniki).

Decyzje zapisują się na bieżąco w `<katalog>/decyzje.json`.

### 3. Zbudowanie modeli GLB (`zbuduj`)

```powershell
E:\workspace\aqua\tools\fotomodel-venv\Scripts\python.exe scripts\fotomodel\fotomodel.py zbuduj
```

Parametry opcjonalne:
- `--trojkaty` (domyślnie `2500`) — docelowa liczba trójkątów siatki na rybę; steruje bezpośrednio gęstością siatki (krawędź sylwetki nadal wyznacza alfa tekstury, a jakość i rozdzielczość tekstury pozostają bez zmian),
- `--limit-kb` (domyślnie `60`) — docelowy próg rozmiaru pliku GLB w KB do raportowania (`[OK]` / `[>60 KB]`).

Dla każdej **zatwierdzonej** ryby polecenie generuje:
- `<katalog>/glb/<Nazwa>.glb` — lekki dwuarkuszowy model 3D (ok. 2 500 trójkątów, cel rozmiaru ≤ 60 KB, długość wzdłuż osi `X = 1,0`, głowa w stronę `+X`, góra w stronę `+Y`, materiał PBR `alphaMode: BLEND`, `roughness: 0,45`, kolory tekstury rozlane pod przezroczyste piksele),
- `<katalog>/manifest-szkic.json` — szkic manifestu w formacie `ImportVisualAssets` ze ścieżkami `creator/fauna/<Nazwa>.glb`.

Pola `licence`, `author`, `source` są puste, a flagi `verified`, `publication`, `modification`, `frame_export` mają wartość `false`. Import przez `ImportVisualAssets` celowo zakończy się błędem walidacji, dopóki właściciel nie potwierdzi praw do każdego zdjęcia.

### 4. Podgląd 3D (`podglad`)

```powershell
E:\workspace\aqua\tools\fotomodel-venv\Scripts\python.exe scripts\fotomodel\fotomodel.py podglad
```

Otwórz `http://127.0.0.1:8766/`. Podgląd korzysta lokalnie z `node_modules/three` (przez `importmap`), wyświetla zatwierdzone ryby w ciemnej wodzie z falą ciała w shaderze wierzchołków oraz pozwala przełączać widok z boku, widok 3/4, pojedynczą rybę i kolor tła.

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
