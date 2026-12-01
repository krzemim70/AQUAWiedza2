# Analiza prawna, porównanie operatorów i projekt techniczny płatności Marketplace dla Aikwarium v2

> **Data sprawdzenia stanu kodu, przepisów i ofert operatorów:** 30.11.2026 r.  
> **Zastrzeżenie:** Opracowanie ma charakter architektoniczno-analityczny. Kwalifikacje regulacyjne, podatkowe oraz klauzule regulaminowe oznaczono w tekście jako punkty do wiążącego zatwierdzenia przez radcę prawnego (prawo usług płatniczych i e-commerce) oraz doradcę podatkowego / księgowego przed uruchomieniem produkcyjnym.

---

## 1. Ramy prawne i podatkowe w Polsce oraz Unii Europejskiej

### 1.1. Dlaczego platforma nie może przyjmować pieniędzy sklepów na własne konto bankowe?

W modelu biznesowym Aikwarium stroną umowy sprzedaży towaru z konsumentem jest lokalny sklep akwarystyczny, natomiast serwis pełni funkcję dostawcy internetowej platformy handlowej (pośrednika). Pieniądze płacone przez klienta za ryby, rośliny czy sprzęt należą do sklepu (pomniejszone ewentualnie o prowizję należną platformie).

Gdyby Aikwarium przyjmowało wpłaty kupujących na własny rachunek bankowy, a następnie rozdzielało je i przelewało sklepom, wykonywałoby **usługi płatnicze** w rozumieniu **art. 3 ust. 1 pkt 3, 5 lub 6 ustawy z dnia 19 sierpnia 2011 r. o usługach płatniczych (UUP)** ([Dz.U. 2011 nr 199 poz. 1175 z późn. zm. — ISAP](https://isap.sejm.gov.pl/isap.nsf/DocDetails.xsp?id=WDU201101991175)), stanowiącej polską implementację **dyrektywy PSD2 (UE) 2015/2366** ([EUR-Lex CELEX:32015L2366](https://eur-lex.europa.eu/legal-content/PL/TXT/?uri=CELEX:32015L2366)):
- przyjmowanie płatności instrumentami płatniczymi i obsługa rozliczeń (acquiring — art. 3 ust. 1 pkt 5 UUP),
- transfer środków pieniężnych lub przekaz pieniężny (art. 3 ust. 1 pkt 3 i 6 UUP),
- prowadzenie rachunków rozliczeniowych (sald) na rzecz sprzedawców.

Zgodnie z **art. 4 UUP** działalność taką mogą prowadzić wyłącznie podmioty uprawnione (m.in. banki, Krajowe Instytucje Płatnicze — KIP z zezwoleniem KNF lub Małe Instytucje Płatnicze — MIP wpisane do rejestru KNF). Wykonywanie jej bez uprawnień:
1. **Podlega odpowiedzialności karnej z art. 150 ust. 1 UUP** — grzywna do **5 000 000 zł** albo kara pozbawienia wolności do lat 2, albo obie te kary łącznie.
2. Skutkuje wpisaniem podmiotu na **listę ostrzeżeń publicznych KNF** ([knf.gov.pl — ostrzeżenia publiczne](https://www.knf.gov.pl/dla_konsumenta/ostrzezenia_publiczne)) i wypowiedzeniem umowy rachunku bankowego przez bank prowadzący konto firmy.
3. Nawet uzyskanie własnego wpisu **MIP** (art. 117f i nast. UUP, limit średniomiesięczny 1,5 mln EUR) byłoby nieopłacalne dla serwisu produktowego: nakłada pełne obowiązki instytucji obowiązanej AML/CFT (ustawa z 1.03.2018 r. o przeciwdziałaniu praniu pieniędzy, [ISAP Dz.U. 2018 poz. 723](https://isap.sejm.gov.pl/isap.nsf/DocDetails.xsp?id=WDU20180000723)), wymóg separacji i ochrony środków klientów (safeguarding), raportowanie kwartalne/roczne do KNF oraz ryzyko regulacyjne przy łączeniu usług płatniczych z inną działalnością gospodarczą (art. 117j UUP).

### 1.2. Wyłączenie przedstawiciela handlowego w PSD2 oraz pakiecie PSD3/PSR — czy ma zastosowanie?

- **Stan obecny (PSD2 / art. 6 pkt 1 lit. b UUP):** Przepis wyłącza spod rygorów ustawy transakcje płatnicze dokonywane za pośrednictwem *przedstawiciela handlowego upoważnionego w drodze umowy do negocjowania lub zawierania umowy sprzedaży lub zakupu towarów lub usług **wyłącznie w imieniu płatnika albo wyłącznie w imieniu odbiorcy***.
- **Dlaczego Aikwarium NIE może z niego skorzystać pod PSD2:** Zarówno Europejski Urząd Nadzoru Bankowego (**EBA**, m.in. Q&A 2018_4059, [eba.europa.eu — Single Rulebook Q&A](https://www.eba.europa.eu/single-rulebook-qa)), jak i **UKNF** ([knf.gov.pl](https://www.knf.gov.pl)) konsekwentnie wskazują, że otwarta platforma handlowa (marketplace) obsługująca jednocześnie konta/koszyki kupujących oraz panele ofertowe wielu niezależnych sprzedawców **działa na rzecz obu stron transakcji**, a ponadto nie posiada realnej swobody indywidualnego negocjowania warunków umowy (ceny i stany ustalają sklepy, a system kojarzy strony automatycznie).
- **Stan w pakiecie PSD3 i rozporządzeniu PSR (stan na 30.11.2026 r.):** Po osiągnięciu porozumienia trójstronnego Parlamentu Europejskiego i Rady UE pod koniec listopada 2025 r. oraz zatwierdzeniu tekstów kompromisowych wiosną 2026 r. ([Komisja Europejska — Payment Services](https://finance.ec.europa.eu/consumer-finance-and-payments/payment-services/payment-services_en); 21-miesięczne *vacatio legis*, pełne stosowanie w 2028 r.), dotychczasowa dyrektywa zostaje zastąpiona dyrektywą **PSD3** (licencjonowanie) oraz **bezpośrednio stosowanym w całej UE rozporządzeniem PSR**. Rozporządzenie PSR **jeszcze mocniej zawęża wyłączenie przedstawiciela handlowego**: wymaga działania wyłącznie w imieniu jednej strony na podstawie formalnego mandatu dającego rzeczywisty margines negocjacyjny i wprost wyklucza z tego wyjątku platformy handlu elektronicznego kojarzące kupujących ze sprzedawcami (wraz z mandatem dla EBA do wydania wiążących wytycznych).
- **Wniosek:** Opieranie przepływu środków na wyłączeniu przedstawiciela handlowego jest w przypadku Aikwarium **niedopuszczalne prawnie zarówno dziś, jak i docelowo pod rządami PSR**.

### 1.3. Co daje konstrukcja Marketplace (podział płatności) u licencjonowanego operatora?

*(Uwaga terminologiczna: poniższy mechanizm to komercyjny podział wpłaty u operatora płatniczego — tzw. marketplace split — niezwiązany z podatkowym mechanizmem podzielonej płatności VAT z art. 108a ustawy o VAT).*

W usłudze Marketplace świadczonej przez licencjonowaną instytucję płatniczą (KIP pod nadzorem KNF lub instytucję z paszportem EOG):
1. Kupujący wykonuje jedną płatność online (BLIK, szybki przelew, karta), która wpływa bezpośrednio na **rachunek rozliczeniowy operatora płatności**.
2. Każdy sklep posiada bezpośrednią relację prawną z operatorem (umowa submerchancka / regulamin sprzedawcy pasażu) oraz wydzielony rachunek płatniczy (subkonto) prowadzony przez operatora.
3. Operator na podstawie dyspozycji z API dzieli wpłatę na poziomie własnych ksiąg rozliczeniowych: **należność za towar zasila subkonto sklepu**, a **prowizja platformy zasila rachunek Aikwarium** (w okresie pilotażu prowizja platformy wynosi `0 groszy`, więc 100% kwoty przypisywane jest sklepowi).
4. Środki należne sklepom **nigdy nie wchodzą na rachunek bankowy Aikwarium**, dzięki czemu Aikwarium nie świadczy usług płatniczych, nie potrzebuje licencji KNF i nie przechowuje powierzonych pieniędzy.

### 1.4. Obowiązki operacyjne, podatkowe i konsumenckie (wskazania dla prawnika i księgowego)

| Obszar | Obowiązek i podział ról (Aikwarium vs Sklep vs Operator) | Podstawa prawna / źródło (sprawdzono 30.11.2026) |
|---|---|---|
| **KYC / AML sklepów** | **Operator płatności** (jako instytucja obowiązana) weryfikuje tożsamość właściciela JDG / reprezentantów spółki, beneficjentów rzeczywistych (CRBR), wpis w CEIDG/KRS oraz rachunek bankowy sklepu (IBAN). Aikwarium przekazuje dane rejestrowe przez API lub kieruje sklep do formularza KYC operatora i odbiera status weryfikacji (`verified`/`restricted`). | Ustawa AML z 1.03.2018 r. ([ISAP Dz.U. 2018 poz. 723](https://isap.sejm.gov.pl/isap.nsf/DocDetails.xsp?id=WDU20180000723)) |
| **DSA (KYBC) i P2B** | **Aikwarium:** 1) punkt kontaktowy i zgłaszanie nielegalnych ofert, np. gatunków inwazyjnych (art. 11–12, 16–17 DSA); z pełnego art. 30 DSA (KYBC) mikro- i małe firmy są zwolnione na mocy art. 29 ust. 1 DSA *(status właściciela do potwierdzenia przez prawnika)*, ale zbieranie NIP i adresu jest i tak konieczne pod Omnibus oraz DAC7; 2) osobny Regulamin dla Sklepów z jasnym opisem rankingu, zasad płatności i prowizji oraz min. **15-dniowym** wyprzedzeniem zmian (już wdrożone w [SettingKey.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Settings/SettingKey.php#L506-L510)). | Rozporządzenie DSA (UE) 2022/2065 ([EUR-Lex](https://eur-lex.europa.eu/legal-content/PL/TXT/?uri=CELEX:32022R2065)); Rozporządzenie P2B (UE) 2019/1150 ([EUR-Lex](https://eur-lex.europa.eu/legal-content/PL/TXT/?uri=CELEX:32019R1150)) |
| **Omnibus i informacja przedzakupowa** | **Aikwarium** przed wysłaniem koszyka musi wskazać: pełne dane przedsiębiorcy-sprzedawcy (nazwa, NIP, adres, kontakt — już wdrożone przez `seller_snapshot` i `<x-seller-omnibus-card>`), że sprzedawca jest przedsiębiorcą (przyjmujemy wyłącznie firmy z NIP) oraz **podział obowiązków** (Aikwarium: prowadzenie konta i obsługa techniczna zamówienia; Sklep: zawarcie i wykonanie umowy sprzedaży, wydanie towaru, paragon/faktura, rękojmia i zwroty). | Art. 12a ustawy o prawach konsumenta ([ISAP Dz.U. 2014 poz. 827](https://isap.sejm.gov.pl/isap.nsf/DocDetails.xsp?id=WDU20140000827)) |
| **Paragony fiskalne, faktury i KSeF** | **Sklep** wystawia kupującemu paragon fiskalny (lub fakturę) na **100% ceny brutto towaru** (prowizja operatora i platformy to koszt B2B sklepu, nie pomniejsza podstawy opodatkowania sprzedaży detalicznej). Przy przedpłacie online sklep fiskalizuje zaliczkę niezwłocznie po wpływie na subkonto, najpóźniej z końcem miesiąca wpływu lub w chwili wydania towaru (§ 6 ust. 1 pkt 2 lit. b rozporządzenia o kasach). **Zwolnienie z kasy fiskalnej dla sprzedaży internetowej NIE obowiązuje przy odbiorze osobistym** (poz. 41 załącznika do rozporządzenia MF z 17.12.2024 r. na lata 2025–2027 wymaga wysyłki pocztą/kurierem). Jeśli klient podał NIP w koszyku ([OrderInvoice.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Shops/Models/OrderInvoice.php)), sklep nabija NIP na paragonie (art. 106b ust. 5 VAT). **Aikwarium** wystawia sklepowi w **KSeF** fakturę B2B wyłącznie na własną prowizję i abonament (23% VAT albo zwolnienie podmiotowe z art. 113 VAT — *do potwierdzenia z księgowym*). | Rozp. MF ws. kas ([ISAP Dz.U. 2021 poz. 1625](https://isap.sejm.gov.pl/isap.nsf/DocDetails.xsp?id=WDU20210001625)); Rozp. MF ws. zwolnień 2025–2027 ([ISAP Dz.U. 2024 poz. 1902](https://isap.sejm.gov.pl/isap.nsf/DocDetails.xsp?id=WDU20240001902)); Ustawa o VAT i KSeF ([ISAP Dz.U. 2004 nr 54 poz. 535](https://isap.sejm.gov.pl/isap.nsf/DocDetails.xsp?id=WDU20040540535), [ksef.podatki.gov.pl](https://ksef.podatki.gov.pl/)) |
| **DAC7 (raportowanie do Szefa KAS)** | Ponieważ przy płatnościach online Aikwarium zna kwotę wynagrodzenia przekazywanego sklepom, staje się raportującym operatorem platformy: zbiera i weryfikuje dane sklepów (NIP, adres, KRS, rachunek finansowy) i do **31 stycznia** każdego roku składa elektroniczny raport `DPI-IS` za rok poprzedni dla sklepów mających **≥ 30 transakcji lub > 2000 EUR** obrotu. *(Zakres raportowania zamówień `at_pickup` — do potwierdzenia z doradcą podatkowym).* | Ustawa z 23.05.2024 r. wdrażająca DAC7 ([ISAP Dz.U. 2024 poz. 879](https://isap.sejm.gov.pl/isap.nsf/DocDetails.xsp?id=WDU20240000879)); [podatki.gov.pl — DPI](https://www.podatki.gov.pl/podatkowa-wspolpraca-miedzynarodowa/dpi-digital-platform-information/) |
| **Zwroty, reklamacje i prawo odstąpienia (14 dni) przy odbiorze osobistym** | **Kluczowa pułapka dla prawnika:** Odbiór osobisty **nie wyłącza** 14-dniowego prawa odstąpienia (art. 27 UPK), jeżeli umowa sprzedaży została zawarta na odległość — a tak dzieje się zawsze przy **płatności online** przed wizytą w sklepie ([UOKiK — prawo odstąpienia](https://prawakonsumenta.uokik.gov.pl/prawo-odstapienia-od-umowy/)). Oznacza to, że sprzęt (filtry, grzałki, lampy) i fabrycznie zamknięte pokarmy suche opłacone online podlegają zwrotowi w ciągu 14 dni od odbioru w sklepie. Natomiast przy wyborze płatności w sklepie (`at_pickup`) regulamin może ukształtować czynność online jako niezobowiązującą rezerwację towaru, gdzie sama umowa sprzedaży zawierana jest dopiero przy ladzie w lokalu przedsiębiorstwa *(konstrukcja do zatwierdzenia przez prawnika)*. Za niezgodność towaru z umową (rozdz. 5a UPK, 2 lata) zawsze odpowiada **sklep**. | Art. 2 pkt 1, art. 27, art. 38 oraz art. 43a i nast. UPK ([ISAP Dz.U. 2014 poz. 827](https://isap.sejm.gov.pl/isap.nsf/DocDetails.xsp?id=WDU20140000827)) |
| **Żywe zwierzęta, rośliny i gatunki zakazane** | *Wskazanie dla prawnika:* 1) Wyłączenie 14-dniowego odstąpienia dla żywych ryb, krewetek, ślimaków oraz pokarmów żywych/mrożonych opiera się na **art. 38 ust. 1 pkt 4 UPK** (*rzecz ulegająca szybkiemu zepsuciu lub mająca krótki termin przydatności*), a dla otwartych kultur roślin *in-vitro* i otwartych preparatów — ewentualnie na **pkt 4 lub pkt 5**; wymaga wyraźnego, uprzedniego pouczenia klienta w koszyku (mechanizm już istnieje w [SubmitCart.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Shops/Actions/SubmitCart.php#L108-L122)) i **nie wyłącza reklamacji z tytułu niezgodności z umową** (np. wydania chorych osobników). 2) Zakaz obrotu inwazyjnymi gatunkami obcymi (**IGO**, np. rak marmurkowy, pistia rozetkowa, kabomba karolińska, moczarka nutalla) — oświadczenie sklepu jest już w `shops.prohibited_species_declared_at`. 3) Warunki humanitarnego pakowania żywych ryb przez sklep przy odbiorze osobistym (ustawa o ochronie zwierząt) oraz ewentualne wymogi świadectw pochodzenia **CITES** przy gatunkach chronionych. | Ustawa o ochronie zwierząt ([ISAP Dz.U. 1997 nr 111 poz. 724](https://isap.sejm.gov.pl/isap.nsf/DocDetails.xsp?id=WDU19971110724)); Ustawa o gatunkach obcych ([ISAP Dz.U. 2021 poz. 1718](https://isap.sejm.gov.pl/isap.nsf/DocDetails.xsp?id=WDU20210001718), [gov.pl/gdos — IGO](https://www.gov.pl/web/gdos/inwazyjne-gatunki-obce)); Rozp. Rady (WE) nr 338/97 (CITES) |

---

## 2. Porównanie operatorów z produktem Marketplace / Split Payment dla Polski

*Źródła i cenniki zweryfikowane na dzień 30.11.2026 r.:*
- **Tpay:** [tpay.com/funkcje/marketplace](https://tpay.com/funkcje/marketplace), [tpay.com/cennik](https://tpay.com/cennik), [docs-api.tpay.com/pl](https://docs-api.tpay.com/pl/), [github.com/tpay-com/tpay-openapi-php](https://github.com/tpay-com/tpay-openapi-php)
- **Przelewy24:** [przelewy24.pl/oferta/marketplace](https://www.przelewy24.pl/oferta/marketplace), [przelewy24.pl/oferta/cennik](https://www.przelewy24.pl/oferta/cennik), [developers.przelewy24.pl](https://developers.przelewy24.pl/)
- **PayU:** [poland.payu.com/rozwiazania-platnicze/marketplace](https://poland.payu.com/rozwiazania-platnicze/marketplace/), [poland.payu.com/cennik](https://poland.payu.com/cennik/), [developers.payu.com/europe/pl/docs/marketplace](https://developers.payu.com/europe/pl/docs/marketplace/), [github.com/PayU-EMEA/openpayu_php](https://github.com/PayU-EMEA/openpayu_php)
- **Stripe Connect:** [stripe.com/en-pl/connect](https://stripe.com/en-pl/connect), [stripe.com/en-pl/pricing](https://stripe.com/en-pl/pricing), [stripe.com/en-pl/connect/pricing](https://stripe.com/en-pl/connect/pricing), [docs.stripe.com/connect](https://docs.stripe.com/connect), [github.com/stripe/stripe-php](https://github.com/stripe/stripe-php)
- **Autopay (d. Blue Media):** [autopay.pl/dla-biznesu/marketplace](https://autopay.pl/dla-biznesu/marketplace), [autopay.pl/dla-biznesu/cennik](https://autopay.pl/dla-biznesu/cennik), [developers.autopay.pl](https://developers.autopay.pl/)
- **Adyen for Platforms:** [adyen.com/pl_PL/platforms](https://www.adyen.com/pl_PL/platforms), [adyen.com/pl_PL/pricing](https://www.adyen.com/pl_PL/pricing), [docs.adyen.com/platforms](https://docs.adyen.com/platforms), [github.com/Adyen/adyen-php-api-library](https://github.com/Adyen/adyen-php-api-library)

### 2.1. Tabela porównawcza operatorów

| Kryterium | Tpay Marketplace (KIP KNF) | Przelewy24 Marketplace / Pasaż (KIP KNF) | PayU Marketplace (KIP KNF) | Stripe Connect (EOG — Irlandia) | Autopay Marketplace (KIP KNF) | Adyen for Platforms (Bank UE — Holandia) |
|---|---|---|---|---|---|---|
| **Dostępność dla małych firm / startu** | **Wysoka.** Otwarci na nowe polskie platformy niszowe, brak sztywnego minimum obrotu miesięcznego. | **Wysoka.** Dedykowany dział partnerski dla pasaży; bardzo wysoka znajomość marki wśród małych JDG. | **Średnia.** Chętniej obsługują podmioty z deklarowanym większym wolumenem startowym; dłuższy proces oceny ryzyka. | **Bardzo wysoka (samoobsługa)**, choć kategoria *żywe zwierzęta* bywa objęta dodatkową weryfikacją regulaminu Restricted Businesses. | **Dobra.** Oferta dla polskich platform i agregatorów, indywidualna wycena wdrożenia. | **Niedostępny dla małej skali.** Model Enterprise (wymagane wysokie obroty i minimalna faktura miesięczna). |
| **Metody płatności (PL)** | **Pełne:** BLIK Level 0 (kod na stronie) + aliasy BLIK, wszystkie polskie pay-by-linki, karty Visa/MC, Apple Pay, Google Pay, raty. | **Pełne:** BLIK Level 0, najszersza lista polskich banków pay-by-link, karty, Apple Pay, Google Pay. | **Pełne:** BLIK Level 0, pay-by-linki, karty, Apple Pay, Google Pay, PayPo/raty. | BLIK, karty, Apple/Google Pay oraz przelewy **przez integrację P24** (brak własnych bezpośrednich pay-by-linków). | **Pełne:** BLIK Level 0, bezpośrednie szybkie przelewy polskich banków, karty, Apple/Google Pay. | BLIK, karty, Apple/Google Pay; węższa obsługa niszowych banków spółdzielczych PBL. |
| **Prowizje publiczne (bazowe na 30.11.2026) i wycena Marketplace** | Publicznie: Starter **1,59% + 0,39 zł** (0 zł abonamentu; wypłata 2 zł) lub Business **0,99%** (99 zł/mies.). W umowie **Marketplace**: stawka negocjowana indywidualnie (zwykle **~1,19%–1,55%**, bez opłat stałych za subkonta). | Publicznie: **1,29% + 0,30 zł** (0 zł abonamentu, opłata aktywacyjna 59 zł zwracana po obrocie; 4 wypłaty/mies. 0 zł, kolejne 0,99 zł). W **Pasażu**: stawka ustalana w aneksie partnerskim (~**1,20%–1,59%**). | Publicznie: promocja 3 mies. **1,10% + 0,30 zł**, potem **1,49% + 0,30 zł** (aktywacja 199 zł, 0 zł abonamentu). W **Marketplace**: wyłącznie cennik indywidualny. | Publicznie: karty EOG **1,4% + 1,00 zł** (€0,10/lokalny ekwiwalent), **BLIK ~1,6%–1,9% + ~1,00 zł**, **P24 2,2% + ~1,20 zł** + w Connect Express: **~$2 (~8,50 zł)/mies.** za każdy aktywny sklep + **0,25% + ~1,00 zł** od wypłaty. | Publicznie e-commerce: **1,19%–1,25% + 0,25–0,34 zł** (aktywacja 49 zł). Dla **Marketplace**: stawka indywidualna z opiekunem. | Publicznie: BLIK **1,5% + ~$0,13 (~0,55 zł)**, karty Interchange++ (+€0,11), ale **obowiązkowe minimum miesięcznej faktury** (od 100–150 EUR wzwyż, dla Platforms wyższe). |
| **Rozliczenie prowizji platformy** | Dynamicznie w każdym `POST /marketplace/v1/transaction` (podział koszyka na subkonta sklepów i konto POS platformy; obsługuje `0 zł` w pilocie). | Dynamicznie w `Marketplace Management API` (`postPodział środków transakcji` — kwota dla submerchanta + prowizja pasażu; obsługuje `0 zł`). | Tablica podziału `submerchants` przy tworzeniu zamówienia OpenPayU (obsługuje `0 zł` prowizji platformy). | Pole `application_fee_amount` na `PaymentIntent` lub `Separate Charges and Transfers` (obsługuje `0`). | Konfigurowalne reguły marży/prowizji platformy w panelu i API splitu. | Pełny split wielopoziomowy (`splits` w żądaniu płatności: `MarketPlace`, `Commission`, `BalanceAccount`). |
| **Wypłaty do sklepów (PLN IBAN)** | Harmonogram cykliczny (dzienny/tygodniowy/miesięczny) lub dyspozycja wypłaty; bezpośrednio na polski IBAN sklepu. | Z subkonta submerchanta wg harmonogramu lub na żądanie przez API (`getSaldo` / wypłata) na IBAN sklepu. | Automatyczne wg harmonogramu (np. D+1 / tygodniowo) lub wstrzymywane do dyspozycji API. | Bardzo elastyczne: automatyczne lub `manual payouts` przez API (po odbiorze zamówienia). | Cykliczne (np. D+1) lub na żądanie z panelu/API. | Harmonogramowe lub całkowicie sterowane przez API z `BalanceAccount`. |
| **Onboarding / KYC sklepu** | **API + polski AML:** `POST /accounts` (słowniki form prawnych CEIDG/KRS, reprezentanci, IBAN, upload dokumentów) lub wsparcie panelowe + przelew weryfikacyjny. | **API + formularz P24:** `Marketplace Merchant API` (`merchant/register` po NIP, typ działalności, IBAN) + dokończenie KYC po stronie P24. | Formularz webowy PayU dla submerchanta lub onboarding API (rozbudowany proces KYB). | **Najwygodniejszy UX:** hostowany formularz **Stripe Express** po polsku (link OAuth/AccountLink, brak budowania formularzy dokumentów). | Ścieżka weryfikacji sprzedawców wspierana przez API/formularz operatora. | Hostowany formularz KYC (Adyen Hosted Onboarding) lub pełne API KYB. |
| **Zwroty pełne i częściowe przez API** | **Tak** — zwroty per transakcja i pozycja podziału submerchanta przez REST API, ze zwrotem tą samą metodą płatności. | **Tak** — `postZwrot podzielonej transakcji` w `Marketplace Management API` (pełny lub częściowy dla wybranego sklepu z korektą prowizji). | **Tak** — zwroty w OpenPayU ze wskazaniem submerchanta i kwoty w groszach. | **Tak** — wzorcowe `Refunds API` z flagą `reverse_transfer` i `refund_application_fee`. | **Tak** — zwroty całkowite i częściowe przez REST API. | **Tak** — pełne i częściowe ze szczegółową tablicą odwrócenia splitu. |
| **Płatność odroczona / preautoryzacja** | **Tylko karty** (blokada `auth` → `capture`/`void`). **Brak dla BLIK T6 i pay-by-link** (tam możliwe jedynie pobranie + wstrzymanie wypłaty na subkoncie). | **Tylko karty.** BLIK i przelewy rozliczane natychmiastowo (możliwe wstrzymanie podziału/wypłaty u operatora). | **Tylko karty** (`autoReceive=false`). BLIK i pay-by-link rozliczane od razu (wstrzymanie wypłaty). | **Tylko karty / portfele** (`capture_method=manual`, do 7 dni). **BLIK i P24 w Stripe nie wspierają `manual capture`!** | **Tylko karty.** BLIK i szybkie przelewy natychmiastowe. | **Tylko karty** (manual capture). BLIK natychmiastowy. |
| **Środowisko testowe (Sandbox)** | Dedykowany `openapi.sandbox.tpay.com`; flagę Marketplace na koncie sandbox włącza wsparcie Tpay. | Sandbox `sandbox.przelewy24.pl`; aktywacja modułu Marketplace API przez zgłoszenie z ID Partnera. | Sandbox `secure.snd.payu.com`; konfiguracja POS Marketplace przez wsparcie techniczne. | **Natychmiastowy** tryb testowy bez kontaktu z handlowcem (pełny symulator Connect, BLIK i zwrotów). | Środowisko testowe udostępniane po rejestracji konta partnerskiego. | Test environment z pełnym symulatorem, po podpisaniu NDA/konta testowego. |
| **SDK / biblioteka PHP** | Oficjalne `tpay-com/tpay-openapi-php` + czyste REST JSON OAuth2 (idealne pod natywne `Http::` w Laravel 13). | Brak jednego nowoczesnego pakietu Marketplace na Packagist — proste REST JSON (`Basic Auth` + `SHA-384`) pisane bezpośrednio na `Http::`. | Oficjalne `openpayu/openpayu` (starsza architektura klas statycznych; w Laravel 13 lepiej użyć REST JSON przez `Http::`). | Wzorcowe, silnie typowane `stripe/stripe-php`. | Dokumentacja REST/XML; w Laravel 13 integracja własnym adapterem `Http::`. | Oficjalne `adyen/php-api-library`. |
| **Webhooki** | JSON POST + podpis kryptograficzny **JWS (`X-JWS-Signature`, RFC 7515)** weryfikowany certyfikatem Tpay; odpowiedź `TRUE` / JSON. | JSON POST + podpis `sign` (**SHA-384** z kluczem CRC) + obowiązkowe wywołanie zwrotne `PUT /transaction/verify` lub status pasażu. | JSON POST + nagłówek `OpenPayu-Signature` (MD5 / **SHA-256**); ponowienia przy braku HTTP 200. | JSON POST + `Stripe-Signature` (**HMAC-SHA256** ze znacznikiem czasu przeciw atakom *replay*). | POST + podpis **HMAC-SHA256**; konfigurowalne ponowienia. | JSON POST + **HMAC-SHA256** w payloadzie/nagłówku. |
| **Wymagania umowne** | Umowa ramowa Marketplace z Tpay + akceptacja regulaminu submerchanta przez każdy sklep, klauzula informacyjna i logotypy na stronie koszyka. | Umowa Pasażu z PayPro S.A. + rejestracja i akceptacja regulaminu P24 przez sklepy, klauzula P24 przy płatności. | Umowa Marketplace z PayU S.A., weryfikacja regulaminu serwisu przez dział prawny PayU. | Akceptacja Stripe Connected Account Agreement (online), wymóg zgodności kategorii towarów (żywe zwierzęta wymagają pisemnej zgody wsparcia Stripe!). | Umowa partnerska Marketplace z Autopay S.A., weryfikacja regulaminu platformy. | Kontrakt korporacyjny Adyen for Platforms, wysokie wymogi compliance. |

### 2.2. Koszt na małym koszyku i sposób rozliczenia prowizji w okresie pilotażu

Typowe zamówienie w lokalnym sklepie akwarystycznym (np. stadko ryb lub roślina + pokarm) to często **40–80 zł**:
- Przy koszyku **50,00 zł** płatnym BLIK-iem:
  - **Tpay / Przelewy24 / Autopay** (przy stawce partnerskiej ok. `1,30% + 0,30 zł` i `0 zł` za konto sklepu): łączny koszt operatora wynosi **ok. 0,95 zł** (1,9% wartości koszyka).
  - **Stripe Connect Express**: `1,6% + 1,00 zł` (BLIK = 1,80 zł) + `0,25% + 1,00 zł` (wypłata = 1,12 zł) = **2,92 zł** na samej transakcji, a dodatkowo **~8,50 zł miesięcznie** za samo to, że sklep przyjął choć jedną wypłatę w miesiącu. Przy małych sklepach stacjonarnych z kilkoma zamówieniami miesięcznie Stripe zjada marżę sklepu lub budżet platformy.
- **Kto płaci prowizję operatora w trakcie pilotażu (`pilot_free = true`)?**
  - *Prowizja Aikwarium* wynosi `0 groszy` (serwis nic nie zarabia).
  - *Prowizja operatora płatności* (~1,3%) musi zostać pokryta przez jedną ze stron w zależności od konstrukcji umowy z Tpay/P24:
    1. **Wariant standardowy u polskich KIP (rekomendowany):** opłatę transakcyjną operator potrąca bezpośrednio z subkonta sklepu i wystawia sklepowi fakturę za usługę pośrednictwa finansowego (zwolnioną z VAT na mocy art. 43 ust. 1 pkt 40 ustawy o VAT) — zupełnie tak samo, jak terminal kartowy stojący na ladzie w sklepie potrąca sklepowi ~0,6%–1,2% od płatności zbliżeniowej klienta. „Pilotaż bez opłat” komunikujemy wtedy sklepom precyzyjnie: *„0 zł abonamentu i 0% prowizji Aikwarium; przy płatnościach online obowiązuje wyłącznie standardowa opłata operatora płatności, jak na terminalu płatniczym”*.
    2. **Wariant subsydiowany przez Aikwarium:** cała opłata operatora obciąża saldo rozliczeniowe platformy — niezalecany bez twardego limitu budżetowego, ponieważ każde opłacone i zwrócone zamówienie generowałoby bezpośrednią stratę gotówkową właściciela.

### 2.3. Dlaczego wstrzymanie wypłaty wygrywa z preautoryzacją w Polsce?

W Polsce **ponad 65–70% transakcji internetowych odbywa się BLIK-iem (6-cyfrowy kod T6) lub szybkim przelewem pay-by-link**. Żadna z tych dwóch metod nie obsługuje klasycznej preautoryzacji koszykowej (`authorize` → `capture` po 24 h) u żadnego z badanych operatorów — preautoryzacja dwufazowa działa wyłącznie dla kart płatniczych oraz Apple Pay / Google Pay.
- Gdybyśmy oparli system na preautoryzacji przed potwierdzeniem sklepu, musielibyśmy **wyłączyć BLIK i szybkie przelewy**, co obniżyłoby konwersję wielokrotnie bardziej niż dwukrokowy proces potwierdzenia.
- Dlatego w modelu `after_confirm` klient płaci BLIK-iem dopiero po odłożeniu towaru przez sklep, a w modelu `before_confirm` operator pobiera środki BLIK-iem od razu na subkonto rozliczeniowe z **wstrzymaną wypłatą na IBAN sklepu** do czasu rozstrzygnięcia zamówienia (w razie odrzucenia lub korekty ilości API zleca natychmiastowy zwrot z subkonta przed wypłatą).

### 2.4. Rekomendacja i Plan B

1. **Rekomendacja nr 1 — Tpay Marketplace:**
   - Nowoczesne, spójne REST API (`/marketplace/v1/transaction`, OAuth2, weryfikacja podpisów JWS RFC 7515), natywna obsługa jednego wielosklepowego koszyka opłacanego jednym kodem **BLIK Level 0 na stronie Aikwarium** (`POST /marketplace/v1/transactions/{id}/pay`), endpoint `bank-groups` wyliczający część wspólną metod płatności dla wybranych sklepów, brak opłat miesięcznych za subkonta sklepów, polskie wsparcie AML dla jednoosobowych działalności gospodarczych (CEIDG) oraz gotowe aliasy BLIK pod przyszłą płatną subskrypcję planu **Fishroom**.
2. **Plan B (równoległe zapytanie ofertowe) — Przelewy24 Marketplace (Pasaż):**
   - Najbardziej rozpoznawalna i budząca zaufanie marka wśród właścicieli małych sklepów stacjonarnych w Polsce, atrakcyjna stawka bazowa (`1,29% + 0,30 zł`), dojrzałe API podziału i zwrotów podzielonych transakcji.
   - Zgodnie z architekturą projektu ukrywamy integrację za wąskim kontraktem `App\Domain\Shops\Contracts\PaymentGateway` — zapytanie ofertowe wysyłamy **równocześnie do Tpay i Przelewy24**, wybierając operatora z niższą stawką dla BLIK + zwrotów oraz prostszym onboardingiem JDG.
3. **Plan awaryjny C — Autopay Marketplace** (gdyby obaj powyżsi wydłużali procedurę umowy pasażowej; **odrzucamy Stripe Connect** z uwagi na wysokie opłaty stałe przy małych koszykach, opłatę miesięczną za aktywne konta sklepów oraz ryzyko blokady branży *live animals* w regulaminie Stripe, oraz **odrzucamy Adyen** z powodu progów minimalnej faktury).

---

## 3. Projekt techniczny dla kodu Aikwarium v2

### 3.1. Punkt wyjścia w repozytorium (co już istnieje, a czego brakuje)

Przegląd aktualnego kodu w `app/Domain/Shops` i `app/Domain/Settings` potwierdza, że fundament z Etapu I jest już wdrożony:
- [PaymentMode.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Shops/Models/PaymentMode.php) posiada oba warianty: `AtPickup` (`at_pickup`) i `Online` (`online` — obecna etykieta `'Przed odbiorem'`, do doprecyzowania na `'Płatność online'`).
- [OrderState.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Shops/Models/OrderState.php) ma kompletny zestaw stanów: `New`, `AwaitingCustomer`, `Confirmed`, `Rejected`, `Paid`, `Preparing`, `Ready`, `PickedUp`, `Closed`.
- [Order.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Shops/Models/Order.php) ma już kolumny `payment_mode`, `total_grosze`, `commission_bps`, `commission_grosze`, `decision_due_at`, `customer_due_at`, `payment_due_at`, `pickup_due_at`, `seller_snapshot` oraz relację [OrderInvoice.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Shops/Models/OrderInvoice.php).
- [ProposeOrderAdjustment.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Shops/Actions/ProposeOrderAdjustment.php), [AcceptOrderAdjustment.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Shops/Actions/AcceptOrderAdjustment.php) i [ExpireOverdueOrders.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Shops/Actions/ExpireOverdueOrders.php) działają dla zamówień płatnych przy odbiorze.

**Wykryte luki i błędy w obecnym kodzie, które zamkniemy przy wdrożeniu:**
1. **Brak przeliczenia prowizji po korekcie ilości:** w [AcceptOrderAdjustment.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Shops/Actions/AcceptOrderAdjustment.php#L37) przeliczane jest `$order->total_grosze`, ale `$order->commission_grosze` pozostaje od pierwotnej, wyższej kwoty zamówienia.
2. **Sztywne blokady w `SettingKey::ShopPaymentModes`:** w [SettingKey.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Settings/SettingKey.php#L459-L470) reguły walidacji dopuszczają dziś wyłącznie `'in:at_pickup'`, a [SubmitCart.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Shops/Actions/SubmitCart.php#L162) narzuca jeden globalny tryb z ustawienia zamiast przyjąć wybór klienta z walidacją uprawnień sklepu.
3. **Ręczne oznaczanie `Paid` przez sklep:** [AdvanceOrder.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Shops/Actions/AdvanceOrder.php#L54-L57) pozwala pracownikowi sklepu kliknąć przejście `Confirmed → Paid` bez płatności u operatora, a w stanie `Ready` ustawia `pickup_due_at` tylko dla `AtPickup` (linia 58) i nie generuje kodu odbioru.
4. **Brak wygaszania nieopłaconych `Confirmed`:** [ExpireOverdueOrders.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Shops/Actions/ExpireOverdueOrders.php#L20-L24) nie obsługuje jeszcze upływu `payment_due_at`, a [CloseOrder.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Shops/Actions/CloseOrder.php#L41-L42) żąda ręcznego opisu rozliczenia poza platformą zamiast automatycznego zwrotu przez API.

### 3.2. Moment płatności i automat stanów zamówienia

- **Rekomendacja domyślna: `online_timing = 'after_confirm'` (płatność po potwierdzeniu dostępności przez sklep).**
  - W małym sklepie akwarystycznym bez czytników magazynowych w czasie rzeczywistym ryba lub roślina mogła sprzedać się stacjonarnie chwilę przed złożeniem koszyka. Uruchomienie płatności dopiero po fizycznym odłożeniu towaru przez sklep (`ApproveOrder` lub `AcceptOrderAdjustment`) oznacza **zero pustych zwrotów z winy braku towaru** i zawsze ostateczną kwotę po korekcie ilości.
  - Aby zminimalizować porzucenia przy powrocie klienta do płatności: 1) natychmiast po decyzji sklepu wysyłamy e-mail i powiadomienie **Web Push (PWA)** z bezpośrednim linkiem do opłacenia zamówienia (lub wszystkich potwierdzonych zamówień z tego samego `checkout_id` jednym kodem BLIK); 2) ustawiamy czytelny termin `payment_due_at` (domyślnie 24 h) i wysyłamy jedno przypomnienie na 4 h przed wygaśnięciem.
- **Alternatywa za przełącznikiem ustawień: `online_timing = 'before_confirm'` (płatność natychmiast po `SubmitCart`).**
  - Zgodnie z decyzją z [16-zakupy-i-platnosci.md](file:///E:/workspace/aqua/aquawiedza-v2/docs/02-projekt/16-zakupy-i-platnosci.md#L126) oba warianty obsługujemy **jednym przełącznikiem w `SettingKey::ShopPaymentModes['online_timing']`** (z opcjonalnym nadpisaniem na sklepie `shops.online_timing_override` dla sklepów ze sprawdzonym stanem magazynowym sprzętu), bez zmian w kodzie przy przełączaniu.

```mermaid
stateDiagram-v2
    state "Nowe (new)" as New
    state "Propozycja korekty (awaiting_customer)" as Awaiting
    state "Potwierdzone — czeka na płatność / przygotowanie (confirmed)" as Confirmed
    state "Opłacone online (paid)" as Paid
    state "W przygotowaniu (preparing)" as Preparing
    state "Gotowe do odbioru z kodem (ready)" as Ready
    state "Odebrane (picked_up)" as PickedUp
    state "Odrzucone (rejected)" as Rejected
    state "Zamknięte bez realizacji (closed)" as Closed

    [*] --> New : SubmitCart (wybór online lub at_pickup)
    New --> Confirmed : ApproveOrder (after_confirm lub at_pickup)
    New --> Paid : ApproveOrder (gdy już opłacono w before_confirm)
    New --> Awaiting : ProposeOrderAdjustment (częściowa dostępność)
    New --> Rejected : RejectOrder (w before_confirm -> zwrot 100%)
    New --> Closed : Wycofanie klienta / ExpireOverdueOrders (w before_confirm -> zwrot 100%)

    Awaiting --> Confirmed : AcceptOrderAdjustment (after_confirm lub at_pickup)
    Awaiting --> Paid : AcceptOrderAdjustment (before_confirm -> zwrot różnicy)
    Awaiting --> Closed : Rezygnacja / ExpireOverdueOrders (before_confirm -> zwrot 100%)

    Confirmed --> Paid : HandlePaymentWebhook (online, sukces wpłaty)
    Confirmed --> Preparing : AdvanceOrder (tylko at_pickup)
    Confirmed --> Ready : AdvanceOrder (tylko at_pickup)
    Confirmed --> Closed : Brak wpłaty do payment_due_at / rezygnacja klienta (zwolnienie rezerwacji)

    Paid --> Preparing : AdvanceOrder
    Preparing --> Ready : AdvanceOrder (dla online generuje 6-cyfrowy kod odbioru)
    Ready --> PickedUp : CompleteOrderPickup (dla online wymaga kodu odbioru)

    Paid --> Closed : CloseOrder (zwolnienie rezerwacji + zwrot 100% przez API)
    Preparing --> Closed : CloseOrder (zwolnienie rezerwacji + zwrot 100% przez API)
    Ready --> Closed : CloseOrder (zwolnienie rezerwacji + zwrot 100% przez API)
```

**Mapowanie wszystkich scenariuszy zwrotów i wyścigów:**
1. **Korekta ilości (`ProposeOrderAdjustment` → `AcceptOrderAdjustment`):**
   - W trybie `after_confirm`: klient jeszcze nie płacił — `AcceptOrderAdjustment` przelicza `total_grosze` oraz `commission_grosze`, nadaje `ean13`, ustawia `payment_due_at` i otwiera możliwość płatności online na nową, niższą kwotę.
   - W trybie `before_confirm`: klient zapłacił już `paid_grosze` za pełny koszyk — `AcceptOrderAdjustment` w jednej transakcji obniża `total_grosze` i `commission_grosze`, wystawia rekord `shop_payment_refunds` na różnicę `paid_grosze - new_total_grosze` (`reason_code = 'quantity_adjusted'`), przechodzi od razu do `Paid` i w `DB::afterCommit` wysyła zadanie `ProcessPaymentRefund` do operatora.
2. **Odrzucenie (`RejectOrder`), wygaśnięcie (`ExpireOverdueOrders`) lub anulowanie (`CloseOrder` przed `PickedUp`):**
   - Jeżeli `paid_grosze - refunded_grosze > 0`, mutacja w tej samej transakcji bazodanowej zwalnia aktywne rezerwacje (`released` dokładnie raz) i zapisuje rekord `shop_payment_refunds` na pełną pozostałą kwotę `paid_grosze - refunded_grosze`, zlecając zwrot po `DB::afterCommit`. Ręczne wpisywanie tekstowego rozliczenia w `CloseOrder` zostaje całkowicie zastąpione automatycznym zwrotem API.
3. **Wyścig „spóźniony webhook po wygaśnięciu zamówienia”:**
   - Jeżeli `ExpireOverdueOrders` zamknęło nieopłacone zamówienie o `payment_due_at` i zwolniło rezerwację ryby, a minutę później dotarł spóźniony webhook bankowy `succeeded`, `HandlePaymentWebhook` pod blokadą `Order::lockForUpdate()` wykrywa stan końcowy (`Closed`/`Rejected`) — **nie wznawia zamówienia bez rezerwacji towaru**, lecz zapisuje wpływ na intencji i natychmiast tworzy automatyczny zwrot 100% (`reason_code = 'late_payment_after_expiry'`) z powiadomieniem e-mail do klienta.
4. **Częściowy lub pełny zwrot po odbiorze (`PickedUp`, np. uznana reklamacja w sklepie):**
   - Nowa akcja `RefundPickedUpOrder` (dostępna dla właściciela sklepu lub administratora): zwiększa `shop_order_items.refunded_qty` (z kontrolą `refunded_qty <= qty_confirmed`), wylicza kwotę w groszach i zleca zwrot przez API operatora bez naruszania stanów magazynowych (towar został już wydany).

### 3.3. Kwoty w groszach i arytmetyka prowizji

- W całej domenie i bazie danych używamy wyłącznie typu `int` w groszach (`1 zł = 100 groszy`) oraz stawek prowizji w punktach bazowych (`1% = 100 bps`, `10000 bps = 100%`).
- Wyliczenie prowizji zamówienia (zarówno w `SubmitCart`, jak i po korekcie ilości w `AcceptOrderAdjustment`):
  ```php
  $commissionGrosze = $order->commission_bps === 0
      ? 0
      : (int) round($order->total_grosze * $order->commission_bps / 10000);
  $netShopGrosze = $order->total_grosze - $commissionGrosze;
  ```
- Przy zwrocie częściowym (gdy ustawienie `refund_reverses_commission = true`): nowa prowizja liczona jest od kwoty pozostałej po zwrocie, a różnica `old_commission_grosze - new_commission_grosze` koryguje prowizję platformy, dzięki czemu suma częściowych zwrotów zawsze schodzi co do grosza do `0` przy pełnym zwrocie (brak błędów zaokrągleń kumulacyjnych).
- Konwersja formatu kwoty odbywa się **wyłącznie wewnątrz adaptera konkretnego operatora** (np. Przelewy24 przyjmuje grosze jako `int`; Tpay Open API przyjmuje złote jako tekst `'45.99'` formatowany przez `number_format($grosze / 100, 2, '.', '')`, a kwotę z webhooka zamieniamy na grosze bez operacji zmiennoprzecinkowych).

### 3.4. Model danych MySQL 8.4 (rozszerzenia i nowe tabele w `Shops`)

Wykorzystujemy istniejące tabele i dodajemy wyłącznie niezbędne struktury:

1. **Rozszerzenie `shops`:**
   - `allows_at_pickup TINYINT(1) NOT NULL DEFAULT 1` — czy sklep dopuszcza płatność przy odbiorze obok płatności online,
   - `online_timing_override VARCHAR(16) NULL` — opcjonalne nadpisanie `after_confirm` / `before_confirm` dla sklepu (`NULL` = wartość globalna).
2. **Nowa tabela `shop_merchant_accounts` (konta sklepów u operatorów):**
   - `id BIGINT UNSIGNED PK`, `shop_id BIGINT UNSIGNED FK`, `provider VARCHAR(32)` (`tpay`, `p24`, `fake`), `external_merchant_id VARCHAR(128)`, `external_pos_id VARCHAR(128) NULL`, `kyc_status VARCHAR(24)` (`pending`, `verified`, `restricted`, `rejected`), `payout_iban_masked VARCHAR(16) NULL` (np. `PL**...1234` — pełny IBAN przechowuje operator lub zaszyfrowany profil prawny pod DAC7, nigdy tabela zamówienia), `verified_at DATETIME(6) NULL`, `last_synced_at DATETIME(6) NULL`, `timestamps`.
   - Ograniczenia: `UNIQUE(shop_id, provider)`, `UNIQUE(provider, external_merchant_id)`. Sklep kwalifikuje się do `PaymentMode::Online` wtedy i tylko wtedy, gdy ma rekord z `kyc_status = 'verified'` dla aktywnego operatora.
3. **Rozszerzenie `shop_orders` i `shop_order_items`:**
   - W `shop_orders` (gdzie mamy już `payment_mode`, `total_grosze`, `commission_bps`, `commission_grosze`, `payment_due_at`, `pickup_due_at`): dodajemy `paid_grosze INT UNSIGNED NOT NULL DEFAULT 0`, `refunded_grosze INT UNSIGNED NOT NULL DEFAULT 0`, `refunded_commission_grosze INT UNSIGNED NOT NULL DEFAULT 0`, `pickup_code_encrypted TEXT NULL` (szyfrowane `encrypted` w Laravel, żeby klient widział swój 6-cyfrowy kod odbioru na telefonie w `/zamowienia/{id}`, a przy pseudonimizacji zerowane do `NULL`) oraz `pickup_code_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0` (blokada zgadywania kodu po 5 nieudanych próbach).
   - W `shop_order_items`: dodajemy `refunded_qty INT UNSIGNED NOT NULL DEFAULT 0`.
4. **Nowe tabele płatności, podziału, zwrotów i webhooków:**
   - `shop_payment_intents`: `id`, `checkout_id BIGINT UNSIGNED NULL`, `user_id BIGINT UNSIGNED NULL` (`ON DELETE SET NULL`), `provider VARCHAR(32)`, `idempotency_key VARCHAR(64) UNIQUE`, `provider_tx_id VARCHAR(128) NULL`, `status VARCHAR(24)` (`created`, `pending`, `succeeded`, `failed`, `expired`), `amount_grosze INT UNSIGNED`, `currency CHAR(3) DEFAULT 'PLN'`, `redirect_url VARCHAR(1024) NULL`, `expires_at DATETIME(6)`, `paid_at DATETIME(6) NULL`, `UNIQUE(provider, provider_tx_id)`.
   - `shop_payment_allocations` (obsługuje zarówno płatność za 1 zamówienie, jak i 1 zbiorczy BLIK za kilka sklepów z jednego `checkout_id`): `id`, `payment_intent_id FK`, `order_id FK`, `shop_id FK`, `external_merchant_id VARCHAR(128)`, `gross_grosze INT UNSIGNED`, `commission_grosze INT UNSIGNED`, `net_shop_grosze INT UNSIGNED`, `UNIQUE(payment_intent_id, order_id)`.
   - `shop_payment_refunds`: `id`, `order_id FK`, `payment_intent_id FK`, `shop_id FK`, `idempotency_key VARCHAR(64) UNIQUE`, `provider_refund_id VARCHAR(128) NULL`, `amount_grosze INT UNSIGNED`, `commission_refund_grosze INT UNSIGNED`, `reason_code VARCHAR(40)`, `note VARCHAR(255) NULL`, `status VARCHAR(24)` (`pending`, `processing`, `succeeded`, `failed`), `initiated_by BIGINT UNSIGNED NULL`, `requested_at DATETIME(6)`, `completed_at DATETIME(6) NULL`, `failure_reason VARCHAR(255) NULL`.
   - `shop_webhook_events`: `id`, `provider VARCHAR(32)`, `event_id VARCHAR(128)`, `provider_tx_id VARCHAR(128) NULL`, `event_type VARCHAR(64)`, `payload JSON`, `status VARCHAR(24)` (`processed`, `ignored`, `failed`), `error_message VARCHAR(255) NULL`, `received_at DATETIME(6)`, `processed_at DATETIME(6) NULL`, `UNIQUE(provider, event_id)`.
   - **Prywatność i RODO:** rozszerzamy [PseudonymizeOrders.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Shops/Actions/PseudonymizeOrders.php) tak, aby po 90 dniach (lub przy usunięciu konta) czyściło `pickup_code_encrypted`, odłączało `shop_payment_intents.user_id = null` i usuwało dane osobowe płatnika z `shop_webhook_events.payload`, zachowując kwoty, identyfikatory transakcji i rozliczenia pod wymogi księgowe i DAC7.

### 3.5. Kontrakt operatora (`PaymentGateway`) i idempotencja webhooków

Tworzymy interfejs w `app/Domain/Shops/Contracts/PaymentGateway.php` (bez zależności od HTTP/Filament/Livewire, zgodnie z testami Pest Arch):

```php
<?php

namespace App\Domain\Shops\Contracts;

use App\Domain\Shops\Data\Payments\CreateSplitPaymentCommand;
use App\Domain\Shops\Data\Payments\CreatedPaymentResult;
use App\Domain\Shops\Data\Payments\MerchantOnboardingData;
use App\Domain\Shops\Data\Payments\MerchantStatusResult;
use App\Domain\Shops\Data\Payments\ParsedWebhookEvent;
use App\Domain\Shops\Data\Payments\RefundResult;
use App\Domain\Shops\Data\Payments\RefundSplitCommand;

interface PaymentGateway
{
    public function providerKey(): string;

    public function createSplitPayment(CreateSplitPaymentCommand $command): CreatedPaymentResult;

    /** @param array<string, string> $headers */
    public function verifyAndParseWebhook(string $rawBody, array $headers, ?string $sourceIp = null): ParsedWebhookEvent;

    public function refund(RefundSplitCommand $command): RefundResult;

    public function registerOrSyncMerchant(MerchantOnboardingData $data): MerchantStatusResult;
}
```

**Zasady bezpieczeństwa i idempotencji:**
- **Webhooki (`POST /webhooki/platnosci/{provider}`, wyłączone z CSRF, objęte osobnym limitem żądań):**
  1. Weryfikacja podpisu kryptograficznego (`verifyAndParseWebhook`: certyfikat JWS RFC 7515 w Tpay / SHA-384 w P24) na surowym `$request->getContent()` **zanim** cokolwiek zapiszemy w domenie; błędny podpis zwraca HTTP `401` i loguje ostrzeżenie bezpieczeństwa bez danych osobowych.
  2. Zapis rekordu w `shop_webhook_events` z kluczem `UNIQUE(provider, event_id)`. Powtórzony webhook natychmiast zwraca HTTP `200` (dla Tpay ciało `TRUE`) bez ponownego wywołania logiki domenowej.
  3. W transakcji blokujemy powiązane `Order` rosnąco po `id` (`lockForUpdate()`), weryfikujemy zgodność kwoty `amount_grosze` i waluty `PLN` co do grosza, aktualizujemy `paid_grosze`, zmieniamy stan na `Paid` (lub zlecamy automatyczny zwrot przy spóźnionym wpływie na zamknięte zamówienie) i wysyłamy powiadomienia wyłącznie przez `DB::afterCommit`.
- **Brak nowych zależności Composer:** adaptery `TpayMarketplaceGateway` i `Przelewy24MarketplaceGateway` piszemy na wbudowanym `Illuminate\Support\Facades\Http` (z timeoutem 8 s, tokenem OAuth2 buforowanym w `Cache` i kluczem idempotencji) oraz natywnym rozszerzeniu `openssl` w PHP 8.4 do weryfikacji podpisów JWS/SHA-384.

### 3.6. Ustawienia w panelu admina (`SettingKey`) i konfiguracja środowiska

1. **Aktualizacja `SettingKey::ShopPaymentModes` (`shops.payments.modes`):**
   - `allowed_modes`: `['online', 'at_pickup']` (reguła `in:online,at_pickup`),
   - `default_mode`: `'online'` (reguła: musi należeć do `allowed_modes`),
   - `online_timing`: `'after_confirm'` (`in:after_confirm,before_confirm`),
   - `active_provider`: `'fake'` lokalnie / `'tpay'` lub `'p24'` na produkcji (`in:fake,tpay,p24`),
   - `before_confirm_payment_minutes`: `30` (czas na dokończenie płatności w wariancie przed potwierdzeniem).
2. **Aktualizacja `SettingKey::ShopBilling` (`shops.billing`):**
   - istniejące pola zostają bez zmian (`pilot_free: true`, `subscription_enabled`, `subscription_monthly_grosze`, `subscription_period_days`, `online_commission_enabled`, `online_commission_bps`),
   - dodajemy `refund_reverses_commission: true` (czy zwrot dla klienta koryguje naliczoną prowizję platformy).
3. **Sekrety techniczne (`config/payments.php` czytający `.env`):**
   - `PAYMENTS_SANDBOX=true|false`, `TPAY_CLIENT_ID`, `TPAY_CLIENT_SECRET`, `TPAY_POS_ID`, `TPAY_JWS_CERT_URL`, analogicznie `P24_MERCHANT_ID`, `P24_POS_ID`, `P24_API_KEY`, `P24_CRC_KEY`. Żadne klucze kryptograficzne nie trafiają do bazy ustawień.

### 3.7. UX „płatność online preferowana” (bez dark patterns, zgodność z UOKiK i WCAG AA)

W widoku koszyka ([show.blade.php](file:///E:/workspace/aqua/aquawiedza-v2/resources/views/cart/show.blade.php)):
1. **Równorzędna wizualnie kontrolka `<fieldset>` wyboru metody płatności** (cele dotykowe min. 44 px, pełna obsługa klawiatury i czytników ekranu, kontrast ≥ 4,5:1):
   - **Opcja 1 (domyślnie zaznaczona — `checked`): „Płatność online (BLIK, szybki przelew, karta)”**  
     Rzeczowy opis zależny od `online_timing`: *„Zapłacisz online po potwierdzeniu dostępności towaru przez sklep. Odbiór osobisty w sklepie po podaniu 6-cyfrowego kodu odbioru.”*
   - **Opcja 2: „Płatność w sklepie przy odbiorze (gotówką lub kartą)”**  
     Dostępna zawsze, gdy `at_pickup` jest w `allowed_modes` i dany sklep ma `allows_at_pickup = true`.
2. **Zero dark patterns (zgodność z decyzjami Prezesa UOKiK i art. 10 UPK):**
   - brak ukrywania płatności przy odbiorze w zwiniętych sekcjach lub drobnym drukiem,
   - brak manipulacyjnych etykiet (*confirmshaming*),
   - brak jakichkolwiek dopłat za wybór metody płatności (zakaz surcharge z art. 62 ust. 2 UUP),
   - w koszyku wielosklepowym, gdzie np. Sklep A ma aktywne płatności online, a Sklep B jeszcze przechodzi weryfikację KYC i przyjmuje tylko płatność przy odbiorze — system pokazuje wybór per sklep (z domyślnym `online` tam, gdzie jest dostępne) oraz czytelne podsumowanie przed kliknięciem przycisku wysyłki: *„Sklep A: płatność online po potwierdzeniu sklepu; Sklep B: płatność przy odbiorze w sklepie”*.
3. **Widok szczegółów zamówienia ([orders/show.blade.php](file:///E:/workspace/aqua/aquawiedza-v2/resources/views/orders/show.blade.php)):**
   - w stanie `Confirmed` dla `online`: wyraźna karta z kwotą, terminem `payment_due_at`, regulaminem operatora płatności i głównym przyciskiem **„Opłać zamówienie online”** (oraz przyciskiem zbiorczym na liście zamówień, jeśli z tego samego koszyka czekają potwierdzone zamówienia z kilku sklepów),
   - w stanie `Ready` dla `online`: wyeksponowany **6-cyfrowy kod odbioru** do okazania przy ladzie wraz z adresem i godzinami otwarcia placówki.

### 3.8. Testy (automatyczne i piaskownica)

1. **`FakePaymentGateway` + symulator lokalny:** wszystkie testy w `composer check` działają bez dostępu do sieci (`Http::preventStrayRequests()`). Lokalnie w `app()->isLocal()` trasa `/_symulator-platnosci/{intent}` pozwala przeklikać sukces wpłaty, odmowę i zwrot jednym przyciskiem w przeglądarce.
2. **Zestaw testów Pest (`tests/Feature/Shops/OnlinePaymentsTest.php` i `tests/Unit/Shops/Gateways/`):**
   - wybór metody w koszyku (domyślność `online`, blokada `online` dla sklepu bez `kyc_status = verified`, blokada `at_pickup` gdy sklep ma `allows_at_pickup = false`, mieszany koszyk wielosklepowy),
   - obie ścieżki przełącznika `online_timing` (`after_confirm` oraz `before_confirm`),
   - idempotencja `CreatePaymentIntent`, `HandlePaymentWebhook` (powtórka tego samego `event_id`, odrzucenie sfałszowanego podpisu, niezgodna kwota) oraz `InitiateRefund`,
   - korekta ilości `AcceptOrderAdjustment` → przeliczenie `commission_grosze` + automatyczny zwrot częściowy w `before_confirm`,
   - odrzucenie, wycofanie i `ExpireOverdueOrders` → automatyczny zwrot pełny + jednokrotne zwolnienie rezerwacji,
   - spóźniony webhook po wygaśnięciu zamówienia → automatyczny zwrot 100% bez wznowienia wygasłego zamówienia,
   - odbiór `Ready → PickedUp` z weryfikacją 6-cyfrowego kodu odbioru i limitem 5 błędnych prób,
   - pseudonimizacja danych płatniczych po 90 dniach i przy usunięciu konta,
   - testy kontraktowe adaptera docelowego operatora na nagranych ładunkach JSON (`Http::fake`).
3. **Testy w piaskownicy operatora (przed startem produkcyjnym):** ręczny przebieg na koncie testowym operatora: rejestracja testowego submerchanta, płatność BLIK za koszyk z 2 sklepów (split z `0 zł` prowizji pilotażowej oraz z prowizją np. `300 bps`), zwrot częściowy i pełny, odbiór prawdziwego webhooka przez tunel HTTPS na stagingu.

### 3.9. Pakiety wdrożenia dopasowane do wykonawców

Prace dzielimy na 5 niewielkich, dobrze odgraniczonych pakietów (pierwszy jest fundamentem, pakiety 2, 3 i 4 mogą iść równolegle w osobnych kopiach roboczych po scaleniu pakietu 1):

| Kolejność i nazwa pakietu | Zakres i główne pliki | Profil wykonawcy |
|---|---|---|
| **1. Fundament danych, ustawień i kontraktu płatności** | Migracja tabel (`shop_merchant_accounts`, `shop_payment_intents`, `shop_payment_allocations`, `shop_payment_refunds`, `shop_webhook_events` + kolumny na `shops`, `shop_orders`, `shop_order_items`), kontrakt `Contracts\PaymentGateway` z DTO, `FakePaymentGateway`, odblokowanie `'online'` w [SettingKey.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Settings/SettingKey.php), poprawka `commission_grosze` w [AcceptOrderAdjustment.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Shops/Actions/AcceptOrderAdjustment.php). | Wykonawca złożonej logiki domenowej i bezpieczeństwa (wysoki rygor typów i migracji). |
| **2. Maszyna stanów płatności online, webhooki, zwroty i kod odbioru** | Akcje `CreatePaymentIntent`, `HandlePaymentWebhook`, `InitiateOrderRefund`, `CompleteOrderPickup`, adaptacja [SubmitCart.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Shops/Actions/SubmitCart.php), [ApproveOrder.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Shops/Actions/ApproveOrder.php), [AdvanceOrder.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Shops/Actions/AdvanceOrder.php), [CloseOrder.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Shops/Actions/CloseOrder.php), [ExpireOverdueOrders.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Shops/Actions/ExpireOverdueOrders.php) i [PseudonymizeOrders.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Shops/Actions/PseudonymizeOrders.php), kontroler webhooka, testy wyścigów i obu trybów `online_timing`. | Wykonawca złożonej logiki domenowej i bezpieczeństwa (transakcje, blokady, idempotencja, pieniądze). |
| **3. Adapter produkcyjnego operatora płatności (Tpay / Przelewy24)** | `config/payments.php`, klasa `TpayMarketplaceGateway` (lub `Przelewy24MarketplaceGateway` po decyzji handlowej właściciela), weryfikacja podpisów kryptograficznych JWS/SHA-384, rejestracja/synchronizacja statusu KYC submerchanta, testy jednostkowe na nagranych odpowiedziach API. | Wykonawca złożonej logiki i bezpieczeństwa (kryptografia webhooków, protokół OAuth2/REST). |
| **4. Koszyk i ekrany klienta oraz panele sklepu i administratora** | Wybór metody płatności („online preferowana” bez dark patterns) w [cart/show.blade.php](file:///E:/workspace/aqua/aquawiedza-v2/resources/views/cart/show.blade.php) i [CartController.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Http/Controllers/CartController.php), przycisk płatności i prezentacja kodu odbioru w [orders/show.blade.php](file:///E:/workspace/aqua/aquawiedza-v2/resources/views/orders/show.blade.php), formularz danych KYC/ustawień płatności i weryfikacja kodu odbioru w panelu sklepu Filament, podgląd statusów KYC, płatności, zwrotów i błędów webhooków w panelu `/admin`. | Wykonawca pakietów średniej wielkości i interfejsu użytkownika (Blade, Filament, dostępność WCAG AA). |
| **5. Powiadomienia, szablony e-mail/push i dokumentacja** | Rozszerzenie [OrderNotice.php](file:///E:/workspace/aqua/aquawiedza-v2/app/Domain/Shops/Notifications/OrderNotice.php) (wezwanie do płatności po potwierdzeniu sklepu, potwierdzenie wpłaty, kod odbioru w `ready`, informacja o zleconym zwrocie), podglądy poczty lokalnej, aktualizacja `docs/02-projekt/16-zakupy-i-platnosci.md`. | Wykonawca prac prostych i bramki jakości (szablony wiadomości, etykiety, testy powiadomień). |

---

## 4. Zadania po stronie właściciela i pytania decyzyjne

### 4.1. Lista rzeczy do załatwienia po stronie właściciela

1. **Równoległe zapytanie ofertowe o umowę Marketplace w Tpay i Przelewy24:**
   - W zapytaniu poprosić o konkretne liczby na piśmie: 1) prowizja od BLIK, pay-by-link i kart dla małych koszyków (40–100 zł); 2) wysokość opłaty za zwrot pełny i częściowy; 3) potwierdzenie, że opłata transakcyjna operatora jest potrącana i fakturowana bezpośrednio submerchantom (sklepom), również gdy prowizja platformy wynosi `0%`; 4) maksymalny czas wstrzymania wypłaty środków na subkoncie sklepu (pod odbiór osobisty i wariant `before_confirm`); 5) jak wygląda proces KYC dla jednoosobowej działalności gospodarczej (CEIDG) oraz natychmiastowe włączenie modułu Marketplace w środowisku Sandbox.
2. **Przygotowanie danych i dokumentów właściciela do weryfikacji KYB konta głównego platformy:**
   - aktualny wpis CEIDG lub odpis KRS, NIP, REGON, zgłoszenie w CRBR (dla spółki), dokument tożsamości reprezentanta, firmowy rachunek bankowy w PLN (na przyszłe prowizje i abonamenty platformy), działająca domena produkcyjna z certyfikatem HTTPS oraz opublikowane docelowe strony `/regulamin`, `/prywatnosc`, `/dla-sklepow` i `/kontakt`.
3. **Zlecenie przeglądu prawnikowi e-commerce oraz księgowemu (konkretny wsad):**
   - *dla prawnika:* 1) Regulamin dla Kupujących z wyraźnym podziałem ról (art. 12a UPK), rozróżnieniem charakteru prawnego rezerwacji płatnej w sklepie (`at_pickup`) od umowy na odległość opłacanej online (`online`) oraz zatwierdzeniem treści pouczenia z art. 38 ust. 1 pkt 4/5 UPK dla żywych zwierząt i roślin; 2) Regulamin dla Sklepów zgodny z P2B (15 dni na zmiany), RODO (odrębni administratorzy) i wymogami wybranego operatora płatności; 3) weryfikacja zwolnienia z art. 29 ust. 1 DSA;
   - *dla księgowego / doradcy podatkowego:* 1) schemat miesięcznego fakturowania prowizji i abonamentów sklepów w KSeF (oraz korekt po zwrotach); 2) krótka instrukcja dla sklepów dotycząca nabijania przedpłat online na kasę fiskalną z NIP nabywcy; 3) potwierdzenie zakresu corocznego raportu DAC7 (`DPI-IS`).
4. **Przekazanie kluczy do pliku `.env` (najpierw Sandbox, potem produkcja):**
   - identyfikator i sekret OAuth2 / klucz API, identyfikator POS platformy, klucz podpisu CRC / adres certyfikatu JWS oraz skonfigurowanie w panelu operatora produkcyjnego adresu URL webhooka.

### 4.2. Pytania do właściciela (6 pytań)

1. **Koszt operatora w bezpłatnym pilotażu:** Czy przyjmujemy standard rynkowy, w którym w trakcie pilotażu prowizja Aikwarium wynosi `0 zł`, a sklep pokrywa wyłącznie opłatę operatora płatności (~1,3% od transakcji online — analogicznie jak przy terminalu kartowym na ladzie), czy też Aikwarium miałoby dopłacać za opłaty operatora z własnych środków?
2. **Prawo sklepu do wyłączenia płatności przy odbiorze:** Czy sklep posiadający zweryfikowane konto płatności online może wyłączyć u siebie płatność przy odbiorze (`allows_at_pickup = false`) i przyjmować wyłącznie zamówienia opłacane online (np. w celu eliminacji nieodebranych rezerwacji), czy płatność przy odbiorze ma pozostać obowiązkową opcją w każdym sklepie?
3. **Domyślne ustawienie momentu płatności na start:** Czy startujemy z rekomendowanym ustawieniem `online_timing = 'after_confirm'` (klient płaci online dopiero po potwierdzeniu i odłożeniu towaru przez sklep — zero pustych zwrotów), zostawiając `before_confirm` jako gotowy przełącznik w panelu admina?
4. **Nieodebrane w terminie zamówienie opłacone online (`Ready` po upływie 48 h):** Czy po bezskutecznym upływie terminu odbioru opłaconego zamówienia system ma automatycznie zamykać zamówienie, zwalniać rezerwację i zlecać pełny zwrot pieniędzy klientowi, czy też (ze względu na żywe zwierzęta przygotowane do wydania) ma zostawiać decyzję pracownikowi sklepu?
5. **Moment wypłaty środków ze subkonta operatora na rachunek bankowy sklepu:** Czy środki po opłaceniu zamówienia mają trafiać do wypłaty dla sklepu zgodnie ze standardowym cyklem operatora (np. w kolejnym dniu roboczym), czy wstrzymujemy dyspozycję wypłaty u operatora do momentu kliknięcia wydania towaru (`PickedUp` po podaniu kodu odbioru)?
6. **Zakres pouczenia o wyjątku od 14-dniowego prawa odstąpienia:** Czy do zlecenia dla prawnika oprócz żywych zwierząt (`fauna`) włączamy również żywe rośliny akwariowe (`flora`, w tym kubeczki *in-vitro*) oraz pokarmy żywe/mrożone z obszaru pielęgnacji?

---

## Podsumowanie

1. **Prawo:** Aikwarium nie może przyjmować pieniędzy sklepów na własne konto (usługa płatnicza z art. 3 UUP, sankcja do 5 mln zł; wyłączenie przedstawiciela handlowego z art. 6 pkt 1 lit. b UUP nie działa dla platform wielostronnych ani pod PSD2, ani w nowym rozporządzeniu PSR).
2. **Rozwiązanie regulacyjne:** Usługa Marketplace u licencjonowanego KIP — wpłata klienta dzieli się u operatora bezpośrednio na subkonta sklepów i prowizję Aikwarium (w pilocie `0 zł`), bez licencji KNF po stronie serwisu.
3. **Podatki i konsument:** Sklep wystawia paragon (z NIP, jeśli podano) na 100% ceny towaru; Aikwarium wystawia sklepowi fakturę w KSeF za prowizję/abonament i raportuje obroty w DAC7; płatność online przy odbiorze osobistym to umowa na odległość (14 dni na zwrot sprzętu, wyjątek art. 38 pkt 4 UPK dla żywych zwierząt do zatwierdzenia przez prawnika).
4. **Wybór operatora:** Rekomendowany **Tpay Marketplace** (Open API OAuth2, wielosklepowy koszyk jednym BLIK-iem Level 0, brak opłat za subkonta, aliasy BLIK pod Fishroom) oraz równoległe zapytanie ofertowe do **Przelewy24 Marketplace** jako Plan B; integracja za wspólnym kontraktem `PaymentGateway`.
5. **Moment płatności:** Rekomendowana płatność **po potwierdzeniu dostępności przez sklep (`after_confirm`)** (BLIK i przelewy nie mają preautoryzacji koszykowej, a ten wariant eliminuje puste zwroty); tryb `before_confirm` (z wstrzymaną wypłatą i automatycznymi zwrotami) działa za przełącznikiem w panelu admina.
6. **Architektura i UX:** Kwoty w groszach, idempotentne webhooki (`UNIQUE(provider, event_id)`) i zwroty przez `DB::afterCommit`, 6-cyfrowy kod odbioru dla opłaconych zamówień, poprawka przeliczania prowizji po korekcie ilości oraz domyślnie zaznaczona płatność online w koszyku bez dark patterns — podzielone na 5 niezależnych pakietów wdrożeniowych.
