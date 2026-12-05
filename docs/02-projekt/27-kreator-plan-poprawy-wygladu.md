# Kreator akwarium — plan poprawy wyglądu i warstwy gry (stan na 02.12.2026)

Ocena właściciela po obejrzeniu kreatora: wygląd jest nie do przyjęcia. Wymaganie: kreator ma być „prawie grą”, a wszystko eleganckie. Ten dokument zbiera diagnozę, ograniczenia i kolejność prac. Uzupełnia `19-kreator-fotorealistyczny.md` i `23-kreator-symulacja.md`; twarda zasada pozostaje bez zmian: każda informacja o organizmach pochodzi z bazy wiedzy, brak danych → spokojny, uczciwy stan.

## 1. Stan

**Mechanika jest gotowa** (gałąź `krok/kreator-symulacja`, za przełącznikami domyślnie wyłączonymi): zapis aranżacji z kotwicami każdej sztuki, edycja sceny (dodaj, przesuń, obróć, usuń, cofnij), fakty specjalisty i silnik wyniku dla okresu (PHP i JS), podróż w czasie z „Dlaczego?”, lista zakupów z ofertami „Na stanie” i dowozem.

**Wygląd nie istnieje.** Obecna scena to druciana bryła z beżową płytą na płaskim niebieskim tle, a sterowanie to surowe kontrolki formularza nad krokami. Prototyp nowej sceny (`prototyp/` w kopii akwarium, poza repozytorium) ma już właściwy układ i działający edytor, ale wizualnie jest daleko od rendrów koncepcyjnych.

Wnioski z testu prototypu w przeglądarce (1440×900):

| Problem | Przyczyna | Rozwiązanie |
|---|---|---|
| Ciemne, błotniste dno bez ziarna | Tekstura Sand 02 przedstawia ciemny piasek; tło i blat nie reagują na światło | Jasny piasek Ground 092 A (pobrany), materiał ściany i blatu oświetlany, światło z lewej góry |
| „Korzeń” wygląda jak bryła ziemi | Root Cluster to korzenie drzewa w glebie, nie drewno akwarystyczne | Suche gałęzie Dry Branches Medium 01 (pobrane), dwie sztuki o różnym obrysie |
| Rośliny to poszarpane wycinki | W katalogu nie ma żadnego zdjęcia rośliny; wycinki pochodziły ze zdjęć ryb | Do czasu materiału: karta „Model w przygotowaniu”, roślina nie trafia do sceny |
| Ryby rozmyte przy zbliżeniu | Wszystkie 189 licencjonowanych zdjęć ma 450×300 px — tak wgrano je do biblioteki mediów | Pełne pliki od dostawcy; do tego czasu ryby nie są powiększane ponad naturalną wielkość |
| Pierwszy kadr to obraz koncepcyjny | Prototyp pokazywał wygenerowany render zamiast własnej sceny | Pierwszy kadr eksportowany z tej samej sceny i kamery |
| Przeciąganie upuszcza nazwę pliku w wyszukiwarce | Natywne przeciąganie HTML przekazuje tekst | Przeciąganie na zdarzeniach wskaźnika z progiem 6 px |

## 2. Co znaczy „prawie gra” i „elegancko”

- **Pętla: wybierz, postaw, obejrzyj, popraw.** Każda próba jest tania i odwracalna. Podczas przeciągania cień pokazuje miejsce styku z dnem; po puszczeniu element krótko osiada, poruszając kilka ziaren piasku.
- **Nagroda to obraz.** „Przewiń czas” (Dziś / Za 3 miesiące / Za rok) zmienia światło i pokazuje wynik silnika tylko tam, gdzie są fakty; „Podziwiaj” chowa interfejs i prowadzi powolny przelot kamery.
- **Postęp jest prawdziwy.** „Gotowość akwarium” w czterech spokojnych wierszach (obsada, wyposażenie, dojrzewanie, obciążenie), wyłącznie z wyników doradcy; bez punktów, odznak i konfetti.
- **Życie.** Ryba znika za gałęzią i wypływa po drugiej stronie (wspólny render kart i brył, przesłanianie, paralaksa, łagodny nawrót). Strefa i ławica tylko z zatwierdzonych faktów; bez nich ryba stoi spokojnie, z podpisem.
- **Elegancja.** Jasna, oddychająca strona w stylu serwisu, scena jako bohater (szkło 84% szerokości przy otwarciu, 89% w edycji), jeden pasek „Widok · Dziś · pauza” na scenie, biblioteka ¼ szerokości na komputerze. Ruch: 150 ms podświetlenie, 250 ms osiadanie i inspektor, 400 ms zmiana rzutu lub okresu; `prefers-reduced-motion` bez przelotów i cząsteczek. Dźwięk wody domyślnie wyłączony.

## 3. Kolejność prac

| Etap | Zakres | Warunek wyjścia |
|---|---|---|
| **E1. Materiały** (blokuje fotorealizm) | Pełnowymiarowe zdjęcia ryb od dostawcy licencji; decyzja o źródle roślin; wycięcie tła (karty alfa) z ręczną kontrolą krawędzi płetw; dobór brył dekoracji do pozycji katalogu (CC0 jako „przykład”, docelowo zdjęcia i modele od sklepów lub producentów) | Co najmniej 6 gatunków ryb i 4 rośliny w jakości ≥1600 px po dłuższym boku, z licencją i podpisem; 2 gałęzie, 2 skały, 2 podłoża |
| **E2. Prototyp — wygląd** | Plan poprawek z §1 i nastawy: kamera ortograficzna z elewacją ok. 4°, ekspozycja dobrana do jasnego piasku, szkło z transmisją i rantem, linia wody, absorpcja w głębi, cień styku, oświetlony blat i ściana | Trzy zrzuty 1440×900 (pusty zbiornik, otwarta biblioteka, zaznaczona gałąź) obok rendrów koncepcyjnych; akceptacja właściciela |
| **E3. Prototyp — warstwa gry** | Przeciąganie z cieniem i osiadaniem, „Przewiń czas”, „Podziwiaj”, „Gotowość akwarium” (na danych testowych z wyraźnym podpisem), mikrointerakcje, pierwsze 10 sekund | Krótki film lub seria zrzutów z przebiegu: pusty piasek → gałąź → skała → ryby → czas → podziwiaj; akceptacja właściciela |
| **E4. Telefony i wydajność** | Widok 390 px i 320 px, DPR ≤1,5, poziomy jakości, widok statyczny | Pomiary z §6 dokumentu 23 na telefonach właściciela |
| **E5. Przeniesienie do kreatora** | Wdrożenie zaakceptowanego prototypu w `stage3d/` i widokach kreatora (wycinek KS6) z zachowaniem zapisu, symulacji i zakupów | Zielona bramka jakości, zrzuty tych samych kadrów z aplikacji, odbiór wizualny |

Etapy E2 i E3 można prowadzić równolegle z E1 na materiałach zastępczych, ale **akceptacja fotorealizmu wymaga materiałów z E1**.

## 4. Decyzje właściciela

1. **Zdjęcia ryb:** prośba do dostawcy licencji o oryginały w pełnej rozdzielczości (najlepiej na jednolitym tle).
2. **Rośliny:** źródło — zakup licencjonowanego pakietu zdjęć, własna sesja na jednolitym tle albo modele 3D; darmowych realistycznych roślin akwariowych na licencji CC0 praktycznie nie ma.
3. **Dekoracje:** czy w kreatorze pokazujemy przykładowe bryły CC0 z podpisem „przykład”, dopóki sklepy nie dostarczą zdjęć i modeli swoich produktów.
4. **Kto wykonuje E2–E3:** prototyp jest statyczny (HTML, JS, Three.js), więc nadaje się dla wykonawcy pracującego wyłącznie na plikach; ocena odbywa się na zrzutach z przeglądarki.

## 5. Kryteria odbioru wyglądu (zrzuty)

- Pusty zbiornik: szkło w całości w kadrze, widać lustro wody, grubość rantu, ziarno piasku przy przedniej szybie i cień podstawy; jasne, ciepłe światło z lewej.
- Edycja: gałąź styka się z dnem, ma prześwity, rzuca cień; piasek bez widocznej kratki powtórzeń; inspektor i pasek nie zasłaniają szkła.
- Ryby: ostre (bez powiększania ponad rozdzielczość źródła), bez jasnej obwódki płetw, przechodzą za dekoracją.
- Czas: przy braku faktu roślina wygląda identycznie jak „Dziś”, a „Dlaczego?” mówi to wprost.
- Telefon: całe szkło widoczne przy 320 px, brak poziomego przewijania, cele 44 px, fokus widoczny.

## 6. Odbiór prototypu (03.12.2026)

Właściciel zaakceptował kierunek prototypu (E2 i E3) do wdrożenia w kreatorze (E5). Ustalenia z odbioru:

- **Tło akwarium.** Wybór folii na zewnętrznej stronie tylnej szyby: czarna (domyślna), granatowa, mleczna (szkło mrożone) i przezroczysta, opcjonalnie także na bocznych szybach. Tło jest częścią zapisu aranżacji i historii cofania. Dla folii innej niż przezroczysta lista zakupów zawiera pozycję „Folia tła akwarium” z wymiarami zbiornika, bez ceny, dopóki sklep jej nie oferuje.
- **Rośliny bez materiału.** Roślinę można dodać jak każdy element; trafia do składu, gotowości i zakupów. Do czasu zdjęć lub modeli scena pokazuje znacznik miejsca sadzenia (owal na piasku i przezroczysty słupek o wysokości z bazy wiedzy, a przy jej braku bez wysokości) z etykietą „Model w przygotowaniu”, widoczną tylko w edycji. Miniatury roślin pochodzą wyłącznie z zatwierdzonych zdjęć roślin; kadry z tła zdjęć ryb nie trafiają do aplikacji.
- **Do dopracowania przy wdrożeniu:** jaśniejszy pas między rantem a lustrem wody na ciemnym tle; kafelki „Rośliny” i „Tło” w zachęcie startowej na telefonie.

## 7. Zapis ustawień sceny

W układzie sceny w wersji 2 pole `backdrop` zawiera rodzaj folii i przełącznik bocznych szyb. Nowy szkic zaczyna z czarną folią. Szkic z wersji 1 lub bez zapisanego układu otwiera się z przezroczystą szybą. Zmiana folii lub wyglądu dna zapisuje układ w wersji 2. Historia odtwarza skład, kotwice i wykończenie przy bieżącej geometrii, kamerze, świetle i okresie.

W walcu folia na tył i boki pozostawia z przodu odsłonięty łuk 0,64 radiana. Lista zakupów podaje długość folii dla pozostałej części obwodu. Z listy sceny można odczytać podpis zatwierdzonej fotokarty także wtedy, gdy jej format nie pozwala wyświetlić miniatury.

Walec ma kołową taflę na wysokości menisku. Fotokarta ryby z zatwierdzoną strefą obraca się płynnie podczas nawrotu. Wybranie obiektu na liście „Scena” zachowuje kadr edycji i etykietę rośliny także przy zamkniętej bibliotece. Otwarcie biblioteki przenosi fokus do panelu, a zamknięcie zwraca go na przycisk, który ją otworzył. W gotowości akwarium ogrzewanie i CO₂ mają osobne podpisy i dowody w „Dlaczego?”.

Znacznik rośliny pokazuje wysokość tylko wtedy, gdy jest podana w centymetrach w rekordzie lub zwrócona przez silnik z zatwierdzonego faktu. Pasmo katalogowe wyznacza granicę znacznika. Dla przedziału lub wartości „powyżej” jest to dolna granica, a dla „poniżej” górna. Lista pokazuje pełną wartość z rekordu. Przy braku wymiarów akwarium widoczny jest sam owal. Fotokarty ryb korzystają z zatwierdzonych kart alfa ze skalą zapisaną w katalogu. Zasoby CC0 do pokoju, dna i poglądowych dekoracji oraz ich autorzy są w manifeście `public/creator-materials/manifest.json`.

Ryby mogą korzystać z zatwierdzonych modeli 3D ze zdjęć (`glb`, przygotowywanych narzędziem `scripts/fotomodel`) obok kart `alpha`. Gdy gatunek ma zarejestrowany model `glb`, scena wyświetla go ze skalą z katalogu, falą ciała w shaderze (wyłączaną przy `prefers-reduced-motion` i w eksporcie PNG) oraz atrybucją „model ze zdjęcia”; przy braku modelu używa karty `alpha`. Po przekroczeniu progu trójkątów ryb z ustawienia `advisor.creator.fish_triangle_limit` (domyślnie 60 000) kolejne egzemplarze korzystają z karty `alpha`, jeśli jest dostępna.
