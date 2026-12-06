#!/usr/bin/env python3
"""Narzędzie fotomodel — budowanie modeli 3D ryb (GLB) z pojedynczych zdjęć z boku."""

from __future__ import annotations

import argparse
import base64
from datetime import datetime, timezone
import glob
from http import HTTPStatus
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import io
import json
import math
import os
from pathlib import Path
import re
import shutil
import socket
import sys
import threading
import time
from typing import Any
from urllib.parse import unquote, urlsplit


DOMYSLNY_KATALOG_ROBOCZY = Path("E:/workspace/aqua/tools/tmp/fotomodel")
DOMYSLNY_KATALOG_MODELI = "E:/workspace/aqua/tools/fotomodel-models"
DOMYSLNA_SESJA_WYCINANIA = "isnet-general-use"
DOMYSLNY_MODEL_WYCINANIA = DOMYSLNA_SESJA_WYCINANIA
DOZWOLONE_SESJE_WYCINANIA = (
    "isnet-general-use",
    "birefnet-general",
    "birefnet-general-lite",
)
ROZSZERZENIA_OBRAZOW = {".jpg", ".jpeg", ".png", ".webp"}
DOMYSLNY_PROG_ALFY = 128
NISKI_PROG_ALFY = 16
SIGMA_WYGLADZENIA_ALFY = 0.8
PASMO_MIEKKIEJ_KRAWEDZI = 12
DOMYSLNA_GRUBOSC = 0.12
DOMYSLNA_LICZBA_TROJKATOW = 2500
DOMYSLNY_LIMIT_KB = 60
KOREKTA_NEUTRALNA = 128
KOREKTA_DODAJ = 255
KOREKTA_USUN = 0
DOMYSLNY_HOST = "0.0.0.0"
DOMYSLNA_SILA_ODBARWIENIA = 0.65
ODBARWIENIE_MAKS_BOK_TLA = 160
ODBARWIENIE_PROG_RDZENIA = 0.52
ODBARWIENIE_OGON_START = 0.68
ODBARWIENIE_OGON_PELNY = 0.80
ODBARWIENIE_DE_PELNE = 10.0
ODBARWIENIE_DE_KONIEC = 44.0
ODBARWIENIE_MIN_ALFA_PLETW = 0.18
ODBARWIENIE_MIN_MIANOWNIK = 0.15
PROG_PRZEBARWIENIA_DE = 26.0
PROG_PRZEBARWIENIA_UDZIAL_PLETW = 0.14
PROG_PRZEBARWIENIA_UDZIAL_MASKI = 0.06
PROG_PRZEBARWIENIA_UDZIAL_OGONA = 0.25
PROG_PRZEBARWIENIA_UDZIAL_KRAWEDZI = 0.28
PROG_PRZEBARWIENIA_PAS_KRAWEDZI = 6.0
PROG_PRZEBARWIENIA_MIN_MASKI = 0.03

KATALOG_SKRYPTU = Path(__file__).resolve().parent
KATALOG_WEB = KATALOG_SKRYPTU / "web"
KATALOG_REPO = KATALOG_SKRYPTU.parent.parent

MAPA_POLSKICH_ZNAKOW = str.maketrans(
    "ąćęłńóśźżĄĆĘŁŃÓŚŹŻ",
    "acelnoszzACELNOSZZ",
)

TYPY_MIME = {
    ".html": "text/html; charset=utf-8",
    ".js": "application/javascript; charset=utf-8",
    ".mjs": "application/javascript; charset=utf-8",
    ".css": "text/css; charset=utf-8",
    ".json": "application/json; charset=utf-8",
    ".glb": "model/gltf-binary",
    ".webp": "image/webp",
    ".png": "image/png",
    ".jpg": "image/jpeg",
    ".jpeg": "image/jpeg",
    ".svg": "image/svg+xml",
    ".hdr": "application/octet-stream",
    ".wasm": "application/wasm",
}


def konfiguruj_wyjscie() -> None:
    """Ustawia UTF-8 na stdout/stderr, aby uniknąć błędów kodowania w konsoli Windows."""
    if hasattr(sys.stdout, "reconfigure"):
        sys.stdout.reconfigure(encoding="utf-8", errors="replace")
    if hasattr(sys.stderr, "reconfigure"):
        sys.stderr.reconfigure(encoding="utf-8", errors="replace")


def teraz_iso() -> str:
    return datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


def bezpieczna_nazwa(nazwa_pliku: str) -> str:
    """Zamienia nazwę pliku (bez rozszerzenia) na bezpieczny identyfikator [A-Za-z0-9_-]."""
    bez_polskich = nazwa_pliku.translate(MAPA_POLSKICH_ZNAKOW)
    oczyszczona = re.sub(r"[^A-Za-z0-9_-]+", "-", bez_polskich).strip("-_")
    if not oczyszczona:
        oczyszczona = "ryba"
    return oczyszczona[:64]


def wczytaj_json(sciezka: Path, domyslny: dict[str, Any]) -> dict[str, Any]:
    if not sciezka.is_file():
        return json.loads(json.dumps(domyslny))
    with sciezka.open("r", encoding="utf-8") as plik:
        dane = json.load(plik)
    if not isinstance(dane, dict):
        return json.loads(json.dumps(domyslny))
    return dane


def zapisz_json_atomowo(sciezka: Path, dane: dict[str, Any]) -> None:
    sciezka.parent.mkdir(parents=True, exist_ok=True)
    tymczasowy = sciezka.with_suffix(sciezka.suffix + ".tmp")
    with tymczasowy.open("w", encoding="utf-8", newline="\n") as plik:
        json.dump(dane, plik, ensure_ascii=False, indent=2)
        plik.write("\n")
    os.replace(tymczasowy, sciezka)


def rozwin_sciezki_zdjec(argumenty: list[str]) -> list[Path]:
    """Rozwija wzorce glob i katalogi (przydatne w powłokach Windows, które nie rozwijają '*')."""
    wynik: list[Path] = []
    widziane: set[Path] = set()

    for arg in argumenty:
        kandydaci: list[Path] = []
        if any(znak in arg for znak in ("*", "?", "[")):
            kandydaci = [Path(p) for p in sorted(glob.glob(arg, recursive=True))]
        else:
            sciezka = Path(arg)
            if sciezka.is_dir():
                kandydaci = sorted(
                    p for p in sciezka.iterdir()
                    if p.is_file() and p.suffix.lower() in ROZSZERZENIA_OBRAZOW
                )
            elif sciezka.is_file():
                kandydaci = [sciezka]
            else:
                print(f"Ostrzeżenie: pominięto nieistniejącą ścieżkę: {arg}", file=sys.stderr)

        for plik in kandydaci:
            if not plik.is_file() or plik.suffix.lower() not in ROZSZERZENIA_OBRAZOW:
                continue
            rozwiazany = plik.resolve()
            if rozwiazany not in widziane:
                widziane.add(rozwiazany)
                wynik.append(rozwiazany)

    return wynik


def oczysc_maske_binarna(maska_bin: Any) -> Any:
    """Zostawia największą spójną część i wypełnia małe zamknięte dziury wewnątrz sylwetki."""
    import cv2
    import numpy as np
    from scipy.ndimage import binary_fill_holes

    bin_u8 = maska_bin.astype(np.uint8)
    liczba, etykiety, statystyki, _ = cv2.connectedComponentsWithStats(bin_u8, connectivity=8)
    if liczba <= 1:
        return maska_bin.astype(bool), np.zeros_like(maska_bin, dtype=bool)

    pola = statystyki[1:, cv2.CC_STAT_AREA]
    najwieksza = int(np.argmax(pola)) + 1
    zachowana = etykiety == najwieksza
    pole_ryby = int(pola[najwieksza - 1])

    wypelniona = binary_fill_holes(zachowana)
    dziury = wypelniona & (~zachowana)
    wypelnione_dziury = np.zeros_like(zachowana, dtype=bool)

    if dziury.any():
        l_dziur, e_dziur, s_dziur, _ = cv2.connectedComponentsWithStats(
            dziury.astype(np.uint8),
            connectivity=8,
        )
        maks_dziura = max(64, int(round(pole_ryby * 0.02)))
        for idx in range(1, l_dziur):
            if int(s_dziur[idx, cv2.CC_STAT_AREA]) <= maks_dziura:
                fragment = e_dziur == idx
                zachowana[fragment] = True
                wypelnione_dziury[fragment] = True

    return zachowana, wypelnione_dziury


def formatuj_czas(sekundy: float) -> str:
    """Formatuje czas trwania po polsku w czytelnej postaci (s / min / godz)."""
    cale = max(0, int(round(sekundy)))
    if cale < 60:
        return f"{cale} s"
    minuty, sek = divmod(cale, 60)
    if minuty < 60:
        return f"{minuty} min {sek:02d} s"
    godz, minuty = divmod(minuty, 60)
    return f"{godz} godz {minuty:02d} min"


def klucz_sciezki(sciezka_str: str) -> str:
    return os.path.normcase(os.path.normpath(sciezka_str))


def czy_juz_wyciete(katalog: Path, wpis: Any) -> bool:
    if not isinstance(wpis, dict):
        return False
    for klucz in ("oryginal", "wycinek", "maska"):
        rel = wpis.get(klucz)
        if not rel or not (katalog / str(rel)).is_file():
            return False
    return True


def analizuj_maske_ryby(alfa_przed: Any, alfa_po: Any) -> tuple[str, list[dict[str, str]]]:
    """Wyznacza podpowiedź kierunku głowy oraz ostrzeżenia jakościowe z maski ryby."""
    import cv2
    import numpy as np

    wys_img, szer_img = alfa_po.shape[:2]
    pole_kadru = max(1, int(wys_img) * int(szer_img))
    ostrzezenia: list[dict[str, str]] = []

    # 1. Więcej niż jedna duża spójna część przed odcięciem mniejszych obiektów
    surowa_bin = alfa_przed >= DOMYSLNY_PROG_ALFY
    if not surowa_bin.any():
        surowa_bin = alfa_przed >= 16

    if surowa_bin.any():
        liczba_cz, _, stat_cz, _ = cv2.connectedComponentsWithStats(
            surowa_bin.astype(np.uint8),
            connectivity=8,
        )
        if liczba_cz > 2:
            pola_cz = sorted(
                (int(stat_cz[idx, cv2.CC_STAT_AREA]) for idx in range(1, liczba_cz)),
                reverse=True,
            )
            pole_glowne = pola_cz[0]
            prog_duzej = max(int(round(pole_glowne * 0.12)), int(round(pole_kadru * 0.012)))
            duze = [p for p in pola_cz if p >= prog_duzej]
            if len(duze) >= 2:
                ostrzezenia.append(
                    {
                        "kod": "wiele_obiektow",
                        "etykieta": "Kilka obiektów",
                        "opis": (
                            f"Wykryto {len(duze)} duże spójne części — na zdjęciu może być "
                            "kilka ryb lub duży element tła."
                        ),
                    }
                )

    maska_glowna = alfa_po >= DOMYSLNY_PROG_ALFY
    if not maska_glowna.any():
        maska_glowna = alfa_po >= 16

    if not maska_glowna.any():
        ostrzezenia.append(
            {
                "kod": "maly_udzial",
                "etykieta": "Mała maska",
                "opis": "Maska jest pusta (< 4% kadru) — nie udało się wyciąć ryby.",
            }
        )
        return "prawo", ostrzezenia

    maska_glowna, _ = oczysc_maske_binarna(maska_glowna)
    pole_maski = int(maska_glowna.sum())
    udzial = float(pole_maski) / float(pole_kadru)

    # 2. Maska dotyka krawędzi zdjęcia (ryba ucięta)
    dotkniete: list[str] = []
    if int(maska_glowna[0, :].sum()) >= 2:
        dotkniete.append("górnej")
    if int(maska_glowna[-1, :].sum()) >= 2:
        dotkniete.append("dolnej")
    if int(maska_glowna[:, 0].sum()) >= 2:
        dotkniete.append("lewej")
    if int(maska_glowna[:, -1].sum()) >= 2:
        dotkniete.append("prawej")
    if dotkniete:
        ostrzezenia.append(
            {
                "kod": "dotyka_krawedzi",
                "etykieta": "Ryba ucięta",
                "opis": (
                    f"Maska dotyka krawędzi zdjęcia ({', '.join(dotkniete)}) — "
                    "ryba może być ucięta."
                ),
            }
        )

    # 3. Bardzo mały udział maski (< 4% kadru)
    if udzial < 0.04:
        procent = f"{udzial * 100.0:.1f}".replace(".", ",")
        ostrzezenia.append(
            {
                "kod": "maly_udzial",
                "etykieta": "Mała maska",
                "opis": (
                    f"Maska zajmuje tylko {procent}% kadru (< 4%) — "
                    "ryba może być zbyt mała lub źle wycięta."
                ),
            }
        )

    ys, xs = np.nonzero(maska_glowna)
    y0, y1 = int(ys.min()), int(ys.max())
    x0, x1 = int(xs.min()), int(xs.max())
    wys_ryby = y1 - y0 + 1
    szer_ryby = x1 - x0 + 1

    # 1 px zerowego obramowania zapewnia pomiar odległości od wszystkich brzegów sylwetki
    wycinek_bin = np.pad(
        maska_glowna[y0 : y1 + 1, x0 : x1 + 1].astype(np.uint8),
        pad_width=1,
        mode="constant",
        constant_values=0,
    )
    dist = cv2.distanceTransform(wycinek_bin, cv2.DIST_L2, cv2.DIST_MASK_PRECISE)[1:-1, 1:-1]
    d_max = float(dist.max())

    # 4. Proporcje nietypowe dla widoku z boku (wysokość > szerokość × 1,6 bez wysokich płetw)
    if szer_ryby > 0 and float(wys_ryby) > float(szer_ryby) * 1.6:
        ma_wysokie_pletwy = False
        if d_max > 0.0:
            rdzen = dist >= (0.35 * d_max)
            if rdzen.any():
                ry, _ = np.nonzero(rdzen)
                wys_rdzenia = int(ry.max()) - int(ry.min()) + 1
                ma_wysokie_pletwy = (float(wys_rdzenia) / float(wys_ryby)) < 0.62
        if not ma_wysokie_pletwy:
            stosunek = f"{wys_ryby / float(szer_ryby):.2f}".replace(".", ",")
            ostrzezenia.append(
                {
                    "kod": "nietypowe_proporcje",
                    "etykieta": "Nietypowe proporcje",
                    "opis": (
                        f"Wysokość sylwetki przekracza szerokość × 1,6 ({stosunek}:1) "
                        "bez wyraźnych wysokich płetw — może to być widok z przodu lub z góry."
                    ),
                }
            )

    # 5. Podpowiedź kierunku głowy: porównanie grubości ciała (mapa odległości) w skrajnych 20% długości
    glowa_podpowiedz = "prawo"
    if szer_ryby >= 5 and d_max > 0.0:
        pas_len = max(1, int(round(szer_ryby * 0.20)))
        max_d_kol = dist.max(axis=0)
        grubosc_lewa = float(np.mean(max_d_kol[:pas_len]))
        grubosc_prawa = float(np.mean(max_d_kol[szer_ryby - pas_len :]))
        glowa_podpowiedz = "lewo" if grubosc_lewa > grubosc_prawa else "prawo"

    return glowa_podpowiedz, ostrzezenia


def sciezka_korekty(katalog: Path, slug: str) -> Path:
    return katalog / "korekty" / f"{slug}.png"


def sciezka_korekty_odbarwienia(katalog: Path, slug: str) -> Path:
    return katalog / "korekty" / f"{slug}.odbarwienie.png"


def sciezka_parametrow_korekty(katalog: Path, slug: str) -> Path:
    return katalog / "korekty" / f"{slug}.json"


def ogranicz_sile_odbarwienia(wartosc: Any, domyslna: float = DOMYSLNA_SILA_ODBARWIENIA) -> float:
    """Normalizuje siłę odbarwienia płetw do zakresu 0..1 (zaokrągloną do 0,01)."""
    if isinstance(wartosc, bool) or wartosc is None:
        return round(max(0.0, min(1.0, float(domyslna))), 2)
    try:
        liczba = float(wartosc)
    except (TypeError, ValueError):
        return round(max(0.0, min(1.0, float(domyslna))), 2)
    if not math.isfinite(liczba):
        return round(max(0.0, min(1.0, float(domyslna))), 2)
    return round(max(0.0, min(1.0, liczba)), 2)


def wczytaj_nadpisanie_odbarwienia(katalog: Path, slug: str) -> float | None:
    """Wczytuje indywidualną siłę odbarwienia z korekty/<id>.json, jeśli istnieje."""
    plik = sciezka_parametrow_korekty(katalog, slug)
    if not plik.is_file():
        return None
    dane = wczytaj_json(plik, {})
    surowa = dane.get("odbarwienie")
    if isinstance(surowa, bool) or surowa is None:
        return None
    try:
        liczba = float(surowa)
    except (TypeError, ValueError):
        return None
    if not math.isfinite(liczba):
        return None
    return round(max(0.0, min(1.0, liczba)), 2)


def zapisz_nadpisanie_odbarwienia(katalog: Path, slug: str, sila: float | None) -> float | None:
    """Zapisuje lub usuwa indywidualną siłę odbarwienia w korekty/<id>.json."""
    plik = sciezka_parametrow_korekty(katalog, slug)
    if sila is None:
        if plik.is_file():
            plik.unlink()
        return None
    wartosc = ogranicz_sile_odbarwienia(sila)
    zapisz_json_atomowo(
        plik,
        {
            "odbarwienie": wartosc,
            "zaktualizowano": teraz_iso(),
        },
    )
    return wartosc


def efektywna_sila_odbarwienia(
    katalog: Path,
    slug: str,
    domyslna: Any = None,
) -> tuple[float, bool]:
    """Zwraca (siła_odbarwienia, czy_nadpisana_w_korekcie) dla podanej ryby."""
    nadpisana = wczytaj_nadpisanie_odbarwienia(katalog, slug)
    if nadpisana is not None:
        return nadpisana, True
    bazowa = ogranicz_sile_odbarwienia(
        domyslna if domyslna is not None else DOMYSLNA_SILA_ODBARWIENIA,
        DOMYSLNA_SILA_ODBARWIENIA,
    )
    return bazowa, False


def _wczytaj_warstwe_korekty(plik: Path, wysokosc: int, szerokosc: int) -> tuple[Any, Any]:
    """Wczytuje 8-bitową warstwę korekty (255 = tryb dodatni, 0 = tryb ujemny, 128 = bez zmiany)."""
    import numpy as np
    from PIL import Image

    if not plik.is_file():
        pusta = np.zeros((wysokosc, szerokosc), dtype=bool)
        return pusta, pusta.copy()

    with Image.open(plik) as obraz:
        szary = obraz.convert("L")
        if szary.size != (szerokosc, wysokosc):
            szary = szary.resize((szerokosc, wysokosc), Image.Resampling.NEAREST)
        tab = np.array(szary, dtype=np.uint8)

    return tab > 191, tab < 64


def wczytaj_maske_korekty(katalog: Path, slug: str, wysokosc: int, szerokosc: int) -> tuple[Any, Any]:
    """Wczytuje warstwę korekty z korekty/<id>.png (255 = dodaj, 0 = usuń, 128 = bez zmiany)."""
    return _wczytaj_warstwe_korekty(sciezka_korekty(katalog, slug), wysokosc, szerokosc)


def wczytaj_maske_odbarwienia(katalog: Path, slug: str, wysokosc: int, szerokosc: int) -> tuple[Any, Any]:
    """Wczytuje warstwę pędzla odbarwienia z korekty/<id>.odbarwienie.png (255 = odbarw, 0 = chroń, 128 = auto)."""
    return _wczytaj_warstwe_korekty(sciezka_korekty_odbarwienia(katalog, slug), wysokosc, szerokosc)


def _zapisz_warstwe_korekty_png(
    plik: Path,
    dane_png: bytes,
    oczekiwany_rozmiar: tuple[int, int] | None,
) -> bool:
    """Zapisuje 8-bitową warstwę korekty PNG (0/128/255) lub usuwa plik, gdy warstwa jest pusta."""
    import numpy as np
    from PIL import Image, UnidentifiedImageError

    try:
        with Image.open(io.BytesIO(dane_png)) as obraz:
            szary = obraz.convert("L")
            rozmiar = szary.size
            tab = np.array(szary, dtype=np.uint8)
    except (UnidentifiedImageError, OSError, ValueError) as blad:
        raise ValueError("Nieprawidłowy obraz PNG warstwy korekty.") from blad

    if oczekiwany_rozmiar is not None and rozmiar != oczekiwany_rozmiar:
        raise ValueError(
            f"Wymiary korekty ({rozmiar[0]}x{rozmiar[1]}) nie zgadzają się "
            f"ze zdjęciem ({oczekiwany_rozmiar[0]}x{oczekiwany_rozmiar[1]})."
        )

    znormalizowana = np.full(tab.shape, KOREKTA_NEUTRALNA, dtype=np.uint8)
    znormalizowana[tab > 191] = KOREKTA_DODAJ
    znormalizowana[tab < 64] = KOREKTA_USUN

    ma_zmiany = bool((znormalizowana != KOREKTA_NEUTRALNA).any())
    if not ma_zmiany:
        if plik.is_file():
            plik.unlink()
        return False

    plik.parent.mkdir(parents=True, exist_ok=True)
    tymczasowy = plik.with_suffix(".png.tmp")
    obraz_wyj = Image.fromarray(znormalizowana, mode="L")
    with tymczasowy.open("wb") as uchwyt:
        obraz_wyj.save(uchwyt, format="PNG", optimize=True)
    os.replace(tymczasowy, plik)
    return True


def zapisz_korekty_png(
    katalog: Path,
    slug: str,
    dane_png: bytes,
    oczekiwany_rozmiar: tuple[int, int] | None,
) -> bool:
    """Zapisuje warstwę korekty maski do korekty/<id>.png (0/128/255)."""
    return _zapisz_warstwe_korekty_png(sciezka_korekty(katalog, slug), dane_png, oczekiwany_rozmiar)


def zapisz_korekty_odbarwienia_png(
    katalog: Path,
    slug: str,
    dane_png: bytes,
    oczekiwany_rozmiar: tuple[int, int] | None,
) -> bool:
    """Zapisuje warstwę pędzla Odbarw/Chroń do korekty/<id>.odbarwienie.png (0/128/255)."""
    return _zapisz_warstwe_korekty_png(sciezka_korekty_odbarwienia(katalog, slug), dane_png, oczekiwany_rozmiar)


def oblicz_miekka_alfe(
    alfa_surowa: Any,
    wypelnione_dziury: Any,
    korekta_dodaj: Any,
    korekta_usun: Any,
) -> Any:
    """Wyznacza miękką alfę tekstury z surowej maski (wygładzonej i obciętej poniżej niskiego progu) oraz korekty."""
    import cv2
    import numpy as np

    alfa_gladka = cv2.GaussianBlur(
        alfa_surowa.astype(np.float32),
        (0, 0),
        sigmaX=SIGMA_WYGLADZENIA_ALFY,
        sigmaY=SIGMA_WYGLADZENIA_ALFY,
    )
    prog_niski = float(NISKI_PROG_ALFY)
    skala = max(1.0, 255.0 - prog_niski)
    alfa_miekka = np.where(
        alfa_gladka >= prog_niski,
        np.clip((alfa_gladka - prog_niski) / skala, 0.0, 1.0),
        0.0,
    )
    alfa_miekka = np.where(wypelnione_dziury, 1.0, alfa_miekka)
    alfa_miekka = np.where(korekta_dodaj, 1.0, alfa_miekka)
    alfa_miekka = np.where(korekta_usun, 0.0, alfa_miekka)
    return np.rint(np.clip(alfa_miekka, 0.0, 1.0) * 255.0).astype(np.uint8)


def oszacuj_kolor_tla(rgb: Any, maska_ryby: Any) -> Any:
    """Szacuje lokalny kolor tła B pod rybą metodą cv2.inpaint na zmniejszonym obrazie."""
    import cv2
    import numpy as np

    wys, szer = rgb.shape[:2]
    if wys < 2 or szer < 2 or not maska_ryby.any():
        return rgb.copy()

    maks_wym = max(wys, szer)
    if maks_wym > ODBARWIENIE_MAKS_BOK_TLA:
        skala = float(ODBARWIENIE_MAKS_BOK_TLA) / float(maks_wym)
        mw = max(8, int(round(szer * skala)))
        mh = max(8, int(round(wys * skala)))
        rgb_male = cv2.resize(rgb, (mw, mh), interpolation=cv2.INTER_AREA)
        maska_mala = cv2.resize(
            maska_ryby.astype(np.uint8) * 255,
            (mw, mh),
            interpolation=cv2.INTER_NEAREST,
        ) > 0
    else:
        mw, mh = szer, wys
        rgb_male = rgb.copy()
        maska_mala = maska_ryby.astype(bool)

    jadro = cv2.getStructuringElement(cv2.MORPH_ELLIPSE, (5, 5))
    maska_dyl = cv2.dilate(maska_mala.astype(np.uint8), jadro) > 0
    maska_inpaint = maska_dyl if (~maska_dyl).any() else maska_mala
    if not (~maska_inpaint).any():
        return rgb.copy()

    tlo_male = cv2.inpaint(
        rgb_male,
        maska_inpaint.astype(np.uint8) * 255,
        inpaintRadius=7,
        flags=cv2.INPAINT_TELEA,
    )
    tlo_male = cv2.GaussianBlur(tlo_male, (0, 0), sigmaX=2.0, sigmaY=2.0)
    if (mw, mh) != (szer, wys):
        return cv2.resize(tlo_male, (szer, wys), interpolation=cv2.INTER_LINEAR)
    return tlo_male


def oblicz_odleglosc_od_brzegu(maska_ryby: Any) -> Any:
    """Oblicza mapę odległości Euklidesowej od brzegu maski (z 1 px zerowego obramowania)."""
    import cv2
    import numpy as np

    pad_bin = np.pad(
        maska_ryby.astype(np.uint8),
        pad_width=1,
        mode="constant",
        constant_values=0,
    )
    return cv2.distanceTransform(pad_bin, cv2.DIST_L2, cv2.DIST_MASK_PRECISE)[1:-1, 1:-1]


def oblicz_pozycje_od_glowy(maska_ryby: Any, glowa: str | None) -> Any | None:
    """Zwraca wektor 1D (0..1 wzdłuż osi X: 0 przy głowie, 1 przy ogonie) albo None przy nieznanym kierunku."""
    import numpy as np

    if glowa not in ("lewo", "prawo") or not maska_ryby.any():
        return None
    _, xs = np.nonzero(maska_ryby)
    x0, x1 = int(xs.min()), int(xs.max())
    if x1 <= x0:
        return None
    kolumny = np.arange(maska_ryby.shape[1], dtype=np.float32)
    dlugosc = float(x1 - x0)
    if glowa == "lewo":
        pozycja = (kolumny - float(x0)) / dlugosc
    else:
        pozycja = (float(x1) - kolumny) / dlugosc
    return np.clip(pozycja, 0.0, 1.0)


def oblicz_wage_obszaru_pletw(
    maska_ryby: Any,
    glowa: str | None = None,
    korekta_odbarw: Any | None = None,
    korekta_chron: Any | None = None,
    dist: Any | None = None,
) -> Any:
    """Wyznacza wagę 0..1: chroni rdzeń tułowia, podbija cienkie płetwy, strefę ogona i korekty pędzla."""
    import cv2
    import numpy as np

    if not maska_ryby.any():
        return np.zeros(maska_ryby.shape[:2], dtype=np.float32)

    if dist is None:
        dist = oblicz_odleglosc_od_brzegu(maska_ryby)
    d_max = float(dist.max())
    if d_max <= 2.0:
        waga_pletw = maska_ryby.astype(np.float32)
    else:
        r_eroz = max(2, int(round(d_max * ODBARWIENIE_PROG_RDZENIA)))
        rdzen = dist >= float(r_eroz)
        if not rdzen.any():
            rdzen = dist >= (0.65 * d_max)
        if not rdzen.any():
            waga_pletw = maska_ryby.astype(np.float32)
        else:
            # Odległość od rdzenia odtwarza tułów bez cienkich płetw, zostawiając wąski margines krawędzi
            dist_od_rdzenia = cv2.distanceTransform(
                (~rdzen).astype(np.uint8),
                cv2.DIST_L2,
                cv2.DIST_MASK_PRECISE,
            )
            margines_krawedzi = max(2, int(round(d_max * 0.08)))
            r_dyl = float(max(1, r_eroz - margines_krawedzi))
            szer_przejscia = max(3.0, d_max * 0.14)
            t = np.clip((dist_od_rdzenia - r_dyl) / szer_przejscia, 0.0, 1.0)
            waga_pletw = (t * t * (3.0 - 2.0 * t)).astype(np.float32)

    # Strefa płetwy ogonowej: płynne przejście od ODBARWIENIE_OGON_START do ODBARWIENIE_OGON_PELNY
    pozycja_od_glowy = oblicz_pozycje_od_glowy(maska_ryby, glowa)
    if pozycja_od_glowy is not None:
        zakres_ogona = max(1e-6, ODBARWIENIE_OGON_PELNY - ODBARWIENIE_OGON_START)
        t_ogon = np.clip((pozycja_od_glowy - ODBARWIENIE_OGON_START) / zakres_ogona, 0.0, 1.0)
        waga_ogona = (t_ogon * t_ogon * (3.0 - 2.0 * t_ogon))[None, :]
        waga_pletw = np.maximum(waga_pletw, waga_ogona).astype(np.float32)

    if korekta_odbarw is not None:
        waga_pletw = np.where(korekta_odbarw, 1.0, waga_pletw).astype(np.float32)
    if korekta_chron is not None:
        waga_pletw = np.where(korekta_chron, 0.0, waga_pletw).astype(np.float32)

    return np.where(maska_ryby, waga_pletw, 0.0).astype(np.float32)


def oblicz_odleglosc_lab(rgb: Any, tlo_rgb: Any) -> Any:
    """Oblicza odległość barw CIE Lab (Delta E76) między obrazem a oszacowanym tłem."""
    import cv2
    import numpy as np

    rgb_f = np.ascontiguousarray(rgb, dtype=np.float32) / 255.0
    tlo_f = np.ascontiguousarray(tlo_rgb, dtype=np.float32) / 255.0
    lab_obr = cv2.cvtColor(rgb_f, cv2.COLOR_RGB2LAB)
    lab_tla = cv2.cvtColor(tlo_f, cv2.COLOR_RGB2LAB)
    return np.linalg.norm(lab_obr - lab_tla, axis=2).astype(np.float32)


def analizuj_przebarwienie_tlem(
    rgb: Any,
    alfa_u8: Any,
    glowa: str | None = None,
    tlo_rgb: Any | None = None,
    waga_pletw: Any | None = None,
) -> tuple[dict[str, str] | None, dict[str, Any]]:
    """Wykrywa płetwy przebarwione lokalnym kolorem tła (cała maska, strefa ogonowa, płetwy i krawędź)."""
    import numpy as np

    maska = alfa_u8 >= NISKI_PROG_ALFY
    if not maska.any():
        maska = alfa_u8 > 0
    if not maska.any():
        return None, {
            "udzial_pletw": 0.0,
            "udzial_ogona": 0.0,
            "udzial_krawedzi": 0.0,
            "udzial_maski": 0.0,
            "tlo_rgb": None,
            "waga_pletw": None,
            "delta_e": None,
        }

    dist = oblicz_odleglosc_od_brzegu(maska)
    if tlo_rgb is None:
        tlo_rgb = oszacuj_kolor_tla(rgb, maska)
    if waga_pletw is None:
        waga_pletw = oblicz_wage_obszaru_pletw(maska, glowa=glowa, dist=dist)
    delta_e = oblicz_odleglosc_lab(rgb, tlo_rgb)

    bliskie_tla = maska & (delta_e <= PROG_PRZEBARWIENIA_DE)
    pole_maski = max(1, int(maska.sum()))
    udzial_maski = float(bliskie_tla.sum()) / float(pole_maski)

    obszar_pletw = maska & (waga_pletw >= 0.5)
    pole_pletw = int(obszar_pletw.sum())
    pole_pletw_bliskie = int((obszar_pletw & bliskie_tla).sum())
    udzial_pletw = float(pole_pletw_bliskie) / float(max(1, pole_pletw)) if pole_pletw > 0 else 0.0
    udzial_pletw_w_masce = float(pole_pletw_bliskie) / float(pole_maski)

    pozycja_od_glowy = oblicz_pozycje_od_glowy(maska, glowa)
    pole_ogona = 0
    udzial_ogona = 0.0
    if pozycja_od_glowy is not None:
        obszar_ogona = maska & ((pozycja_od_glowy >= ODBARWIENIE_OGON_START)[None, :])
        pole_ogona = int(obszar_ogona.sum())
        if pole_ogona > 0:
            udzial_ogona = float((obszar_ogona & bliskie_tla).sum()) / float(pole_ogona)

    obszar_krawedzi = maska & (dist <= PROG_PRZEBARWIENIA_PAS_KRAWEDZI)
    pole_krawedzi = int(obszar_krawedzi.sum())
    udzial_krawedzi = (
        float((obszar_krawedzi & bliskie_tla).sum()) / float(max(1, pole_krawedzi))
        if pole_krawedzi > 0
        else 0.0
    )

    wykryto_maska = udzial_maski >= PROG_PRZEBARWIENIA_UDZIAL_MASKI
    wykryto_ogon = pole_ogona > 0 and udzial_ogona >= PROG_PRZEBARWIENIA_UDZIAL_OGONA
    wykryto_pletwy = (
        pole_pletw > 0
        and udzial_pletw >= PROG_PRZEBARWIENIA_UDZIAL_PLETW
        and udzial_pletw_w_masce >= PROG_PRZEBARWIENIA_MIN_MASKI
    )
    wykryto_krawedz = (
        pole_krawedzi > 0
        and udzial_krawedzi >= PROG_PRZEBARWIENIA_UDZIAL_KRAWEDZI
        and udzial_maski >= PROG_PRZEBARWIENIA_MIN_MASKI
    )

    ostrzezenie: dict[str, str] | None = None
    if wykryto_maska or wykryto_ogon or wykryto_pletwy or wykryto_krawedz:
        procent_maski = f"{udzial_maski * 100.0:.1f}".replace(".", ",")
        procent_krawedzi = f"{udzial_krawedzi * 100.0:.0f}"
        if pole_ogona > 0:
            procent_ogona = f"{udzial_ogona * 100.0:.0f}"
            szczegoly = (
                f"ok. {procent_ogona}% w strefie ogona, {procent_krawedzi}% przy krawędzi, "
                f"{procent_maski}% całej maski"
            )
        else:
            procent_pletw = f"{udzial_pletw * 100.0:.0f}"
            szczegoly = (
                f"ok. {procent_pletw}% w płetwach, {procent_krawedzi}% przy krawędzi, "
                f"{procent_maski}% całej maski"
            )
        ostrzezenie = {
            "kod": "przebarwienie_tlem",
            "etykieta": "Przebarwione płetwy",
            "opis": (
                f"Piksele o barwie bliskiej tłu: {szczegoly} - "
                "sprawdź suwak odbarwienia i pędzel Odbarw/Chroń."
            ),
        }

    return ostrzezenie, {
        "udzial_pletw": round(udzial_pletw, 4),
        "udzial_ogona": round(udzial_ogona, 4),
        "udzial_krawedzi": round(udzial_krawedzi, 4),
        "udzial_maski": round(udzial_maski, 4),
        "tlo_rgb": tlo_rgb,
        "waga_pletw": waga_pletw,
        "delta_e": delta_e,
    }


def odbarw_tlo_pletw(
    rgb: Any,
    alfa_u8: Any,
    sila: float = DOMYSLNA_SILA_ODBARWIENIA,
    glowa: str | None = None,
    korekta_odbarw: Any | None = None,
    korekta_chron: Any | None = None,
    tlo_rgb: Any | None = None,
    waga_pletw: Any | None = None,
    delta_e: Any | None = None,
) -> tuple[Any, Any]:
    """Usuwa zafarb koloru tła z półprzezroczystych płetw i obniża ich alfę bez naruszania tułowia."""
    import numpy as np

    sila_clamped = ogranicz_sile_odbarwienia(sila, 0.0)
    if sila_clamped <= 0.0:
        return rgb.copy(), alfa_u8.copy()

    maska = alfa_u8 >= NISKI_PROG_ALFY
    if not maska.any():
        maska = alfa_u8 > 0
    if not maska.any():
        return rgb.copy(), alfa_u8.copy()

    if tlo_rgb is None:
        tlo_rgb = oszacuj_kolor_tla(rgb, maska)
    if waga_pletw is None:
        waga_pletw = oblicz_wage_obszaru_pletw(
            maska,
            glowa=glowa,
            korekta_odbarw=korekta_odbarw,
            korekta_chron=korekta_chron,
        )
    elif korekta_odbarw is not None or korekta_chron is not None:
        waga_pletw = waga_pletw.copy()
        if korekta_odbarw is not None:
            waga_pletw = np.where(korekta_odbarw, 1.0, waga_pletw).astype(np.float32)
        if korekta_chron is not None:
            waga_pletw = np.where(korekta_chron, 0.0, waga_pletw).astype(np.float32)
        waga_pletw = np.where(maska, waga_pletw, 0.0).astype(np.float32)
    if delta_e is None:
        delta_e = oblicz_odleglosc_lab(rgb, tlo_rgb)

    zakres_de = max(1e-6, ODBARWIENIE_DE_KONIEC - ODBARWIENIE_DE_PELNE)
    t = np.clip((ODBARWIENIE_DE_KONIEC - delta_e) / zakres_de, 0.0, 1.0)
    bliskosc_tla = t * t * (3.0 - 2.0 * t)

    udzial_tla = np.where(maska, bliskosc_tla * waga_pletw * sila_clamped, 0.0).astype(np.float32)
    udzial_tla = np.clip(udzial_tla, 0.0, 1.0)
    aktywne = udzial_tla > 1e-4
    if not aktywne.any():
        return rgb.copy(), alfa_u8.copy()

    # Nowa alfa: (1 - a) z zachowaniem minimalnej alfy płetw
    mnoznik_alfy = np.maximum(ODBARWIENIE_MIN_ALFA_PLETW, 1.0 - udzial_tla)
    alfa_wyliczona = np.rint(
        np.clip(alfa_u8.astype(np.float32) * mnoznik_alfy, 0.0, 255.0)
    ).astype(np.uint8)
    alfa_nowa = np.where(aktywne, alfa_wyliczona, alfa_u8).astype(np.uint8)

    # Odzyskanie koloru: F = (I - a * B) / (1 - a) z ograniczeniem mianownika i tłumieniem resztki barwy tła
    img_f = rgb.astype(np.float32)
    tlo_f = tlo_rgb.astype(np.float32)
    a_eff = np.minimum(udzial_tla, 1.0 - ODBARWIENIE_MIN_MIANOWNIK)[..., None]
    mianownik = np.maximum(ODBARWIENIE_MIN_MIANOWNIK, 1.0 - a_eff)
    f_unmix = np.clip((img_f - a_eff * tlo_f) / mianownik, 0.0, 255.0)

    bc = tlo_f - np.mean(tlo_f, axis=2, keepdims=True)
    fc = f_unmix - np.mean(f_unmix, axis=2, keepdims=True)
    bc_norm2 = np.sum(bc * bc, axis=2, keepdims=True) + 16.0
    proj = np.clip(np.sum(fc * bc, axis=2, keepdims=True) / bc_norm2, 0.0, 1.0)
    f_kolor = np.clip(f_unmix - (udzial_tla[..., None] * proj) * bc, 0.0, 255.0)

    rgb_nowe = np.where(aktywne[..., None], np.rint(f_kolor), img_f).astype(np.uint8)
    return rgb_nowe, alfa_nowa


def zapisz_wycinek_png_atomowo(sciezka: Path, rgb: Any, alfa_u8: Any) -> None:
    """Zapisuje wycinek RGBA jako PNG atomowo (przez plik tymczasowy)."""
    import numpy as np
    from PIL import Image

    sciezka.parent.mkdir(parents=True, exist_ok=True)
    tymczasowy = sciezka.with_suffix(".png.tmp")
    wycinek_rgba = np.dstack([rgb, alfa_u8])
    with tymczasowy.open("wb") as uchwyt:
        Image.fromarray(wycinek_rgba, mode="RGBA").save(uchwyt, format="PNG")
    os.replace(tymczasowy, sciezka)


def przelicz_wycinek_ryby(
    katalog: Path,
    slug: str,
    sila_odbarwienia: float | None = None,
    glowa: str | None = None,
) -> dict[str, Any]:
    """Przelicza wycinki/<id>.png dla pojedynczej ryby na podstawie oryginału, maski, korekt i odbarwienia."""
    import numpy as np
    from PIL import Image

    indeks = wczytaj_json(katalog / "indeks.json", {"wersja": 1, "ryby": {}})
    ryby_meta = indeks.get("ryby", {}) if isinstance(indeks.get("ryby"), dict) else {}
    meta = ryby_meta.get(slug, {}) if isinstance(ryby_meta.get(slug), dict) else {}

    sciezka_oryginalu = katalog / str(meta.get("oryginal") or f"oryginaly/{slug}.jpg")
    sciezka_maski = katalog / str(meta.get("maska") or f"maski/{slug}.png")
    if not sciezka_oryginalu.is_file() or not sciezka_maski.is_file():
        raise FileNotFoundError(f"Brak oryginału lub maski dla ryby {slug}.")

    with Image.open(sciezka_oryginalu) as obraz_oryg:
        rgb = np.array(obraz_oryg.convert("RGB"), dtype=np.uint8)
    with Image.open(sciezka_maski) as obraz_maski:
        alfa_surowa = np.array(obraz_maski.convert("L"), dtype=np.uint8)

    if rgb.shape[:2] != alfa_surowa.shape[:2]:
        raise ValueError(f"Niezgodne wymiary oryginału i maski dla ryby {slug}.")

    wys, szer = alfa_surowa.shape
    korekta_dodaj, korekta_usun = wczytaj_maske_korekty(katalog, slug, wys, szer)
    korekta_odbarw, korekta_chron = wczytaj_maske_odbarwienia(katalog, slug, wys, szer)
    puste_dziury = np.zeros((wys, szer), dtype=bool)
    alfa_miekka = oblicz_miekka_alfe(alfa_surowa, puste_dziury, korekta_dodaj, korekta_usun)

    glowa_efektywna = glowa if glowa in ("lewo", "prawo") else None
    if glowa_efektywna is None:
        decyzje = wczytaj_json(katalog / "decyzje.json", {"wersja": 1, "ryby": {}})
        ryby_dec = decyzje.get("ryby", {}) if isinstance(decyzje.get("ryby"), dict) else {}
        dec = ryby_dec.get(slug, {}) if isinstance(ryby_dec.get(slug), dict) else {}
        if dec.get("glowa") in ("lewo", "prawo"):
            glowa_efektywna = str(dec["glowa"])
        elif meta.get("glowa_podpowiedz") in ("lewo", "prawo"):
            glowa_efektywna = str(meta["glowa_podpowiedz"])

    if sila_odbarwienia is not None:
        sila = ogranicz_sile_odbarwienia(sila_odbarwienia)
    else:
        sila, _ = efektywna_sila_odbarwienia(katalog, slug, meta.get("odbarwienie"))

    rgb_odbarwione, alfa_odbarwiona = odbarw_tlo_pletw(
        rgb,
        alfa_miekka,
        sila,
        glowa=glowa_efektywna,
        korekta_odbarw=korekta_odbarw,
        korekta_chron=korekta_chron,
    )
    rel_wycinka = str(meta.get("wycinek") or f"wycinki/{slug}.png")
    zapisz_wycinek_png_atomowo(katalog / rel_wycinka, rgb_odbarwione, alfa_odbarwiona)
    return {
        "wycinek": rel_wycinka,
        "odbarwienie": sila,
        "wersja": int(time.time() * 1000),
    }


def wykryj_adresy_ipv4() -> list[str]:
    """Zwraca listę aktywnych adresów IPv4 komputera w sieci lokalnej (bez pętli zwrotnej)."""
    adresy: list[str] = []

    def dodaj_jesli_lokalny(ip: str) -> None:
        if not ip or ip in adresy:
            return
        if ip.startswith("127.") or ip.startswith("169.254.") or ip == "0.0.0.0":
            return
        adresy.append(ip)

    for cel in (("8.8.8.8", 80), ("10.255.255.255", 1)):
        try:
            with socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as gniazdo:
                gniazdo.connect(cel)
                dodaj_jesli_lokalny(gniazdo.getsockname()[0])
        except OSError:
            pass

    try:
        for wpis in socket.getaddrinfo(socket.gethostname(), None, family=socket.AF_INET):
            sockaddr = wpis[4]
            if sockaddr:
                dodaj_jesli_lokalny(str(sockaddr[0]))
    except OSError:
        pass

    return adresy


def wypisz_adresy_serwera(
    etykieta: str,
    host: str,
    port: int,
    sufiks_zrzutu: str | None = None,
) -> None:
    """Wypisuje adres lokalny oraz wykryte adresy IPv4 w sieci lokalnej po starcie serwera."""
    if host in ("0.0.0.0", ""):
        adres_lokalny = f"http://127.0.0.1:{port}/"
        print(f"{etykieta} uruchomiony lokalnie: {adres_lokalny}")
        adresy_lan = wykryj_adresy_ipv4()
        if adresy_lan:
            for ip in adresy_lan:
                print(f"Adres w sieci lokalnej: http://{ip}:{port}/")
        else:
            print("Adres w sieci lokalnej: brak wykrytego aktywnego adresu IPv4.")
        if sufiks_zrzutu:
            print(f"Widok zrzutu porównawczego: {adres_lokalny}{sufiks_zrzutu}")
        return

    adres = f"http://{host}:{port}/"
    print(f"{etykieta} uruchomiony pod adresem: {adres}")
    if sufiks_zrzutu:
        print(f"Widok zrzutu porównawczego: {adres}{sufiks_zrzutu}")


def cmd_wytnij(args: argparse.Namespace) -> int:
    katalog = Path(args.katalog)

    if not math.isfinite(args.odbarwienie) or args.odbarwienie < 0.0 or args.odbarwienie > 1.0:
        print("Błąd: parametr --odbarwienie musi być liczbą z zakresu 0..1.", file=sys.stderr)
        return 1
    sila_domyslna = round(float(args.odbarwienie), 2)

    tylko_lista: list[str] = []
    if args.tylko:
        for pozycja in args.tylko:
            for fragment in str(pozycja).split(","):
                czysty = fragment.strip()
                if czysty and czysty not in tylko_lista:
                    tylko_lista.append(czysty)

    if not args.zdjecia and not tylko_lista:
        print("Błąd: podaj ścieżki do zdjęć lub użyj --tylko <id...>.", file=sys.stderr)
        return 1

    zdjecia = rozwin_sciezki_zdjec(args.zdjecia) if args.zdjecia else []
    if args.zdjecia and not zdjecia and not tylko_lista:
        print("Błąd: nie znaleziono żadnych plików graficznych do wycięcia.", file=sys.stderr)
        return 1

    katalog_oryginalow = katalog / "oryginaly"
    katalog_wycinkow = katalog / "wycinki"
    katalog_masek = katalog / "maski"
    for podkatalog in (katalog_oryginalow, katalog_wycinkow, katalog_masek):
        podkatalog.mkdir(parents=True, exist_ok=True)

    sciezka_indeksu = katalog / "indeks.json"
    sciezka_decyzji = katalog / "decyzje.json"
    indeks = wczytaj_json(sciezka_indeksu, {"wersja": 1, "ryby": {}})
    ryby_indeks: dict[str, Any] = indeks.setdefault("ryby", {})

    istniejace_zrodla = {
        klucz_sciezki(str(wpis.get("sciezka_zrodlowa", ""))): klucz
        for klucz, wpis in ryby_indeks.items()
        if isinstance(wpis, dict) and wpis.get("sciezka_zrodlowa")
    }
    zajete_slugi = {
        klucz: klucz_sciezki(str(wpis.get("sciezka_zrodlowa", "")))
        for klucz, wpis in ryby_indeks.items()
        if isinstance(wpis, dict)
    }

    # Elementy: (sciezka_do_wczytania, slug, czy_ponowne)
    do_wyciecia: list[tuple[Path, str, bool]] = []
    pominiete = 0

    if tylko_lista:
        klucze_ci = {klucz.lower(): klucz for klucz in ryby_indeks.keys()}
        zdjecia_wg_slugu: dict[str, Path] = {}
        zdjecia_wg_nazwy: dict[str, Path] = {}
        for p in zdjecia:
            norm_p = klucz_sciezki(str(p))
            if norm_p in istniejace_zrodla:
                zdjecia_wg_slugu[istniejace_zrodla[norm_p]] = p
            zdjecia_wg_nazwy.setdefault(bezpieczna_nazwa(p.stem).lower(), p)

        widziane_slugi: set[str] = set()
        for cel_id in tylko_lista:
            dopasowany = cel_id if cel_id in ryby_indeks else klucze_ci.get(cel_id.lower())
            if dopasowany is not None:
                if dopasowany in widziane_slugi:
                    continue
                wpis = ryby_indeks.get(dopasowany, {})
                zrodlo: Path | None = zdjecia_wg_slugu.get(dopasowany)
                if zrodlo is None and isinstance(wpis, dict) and wpis.get("sciezka_zrodlowa"):
                    kandydat_zrodlo = Path(str(wpis["sciezka_zrodlowa"]))
                    if kandydat_zrodlo.is_file():
                        zrodlo = kandydat_zrodlo
                if zrodlo is None and isinstance(wpis, dict):
                    rel_oryg = wpis.get("oryginal") or f"oryginaly/{dopasowany}.jpg"
                    kandydat_oryg = katalog / str(rel_oryg)
                    if kandydat_oryg.is_file():
                        zrodlo = kandydat_oryg
                if zrodlo is None:
                    zrodlo = zdjecia_wg_nazwy.get(dopasowany.lower())
                if zrodlo is None:
                    print(
                        f"Ostrzeżenie: brak pliku źródłowego i oryginału w katalogu roboczym dla '{dopasowany}'.",
                        file=sys.stderr,
                    )
                    continue
                widziane_slugi.add(dopasowany)
                do_wyciecia.append((zrodlo, dopasowany, True))
            else:
                kandydat_plik = zdjecia_wg_nazwy.get(bezpieczna_nazwa(cel_id).lower())
                if kandydat_plik is None:
                    print(
                        f"Ostrzeżenie: nie znaleziono ryby o ID '{cel_id}' w indeksie ani wśród podanych zdjęć.",
                        file=sys.stderr,
                    )
                    continue
                nowy_slug = bezpieczna_nazwa(kandydat_plik.stem)
                if nowy_slug in widziane_slugi:
                    continue
                widziane_slugi.add(nowy_slug)
                do_wyciecia.append((kandydat_plik, nowy_slug, nowy_slug in ryby_indeks))

        if not do_wyciecia:
            print("Błąd: żadne z podanych ID w --tylko nie nadaje się do wycięcia.", file=sys.stderr)
            return 1
    else:
        for sciezka_zdjecia in zdjecia:
            klucz_zrodla = str(sciezka_zdjecia)
            norm_zrodla = klucz_sciezki(klucz_zrodla)
            if norm_zrodla in istniejace_zrodla:
                slug = istniejace_zrodla[norm_zrodla]
                if not args.od_nowa and czy_juz_wyciete(katalog, ryby_indeks.get(slug)):
                    pominiete += 1
                    continue
                czy_ponowne = True
            else:
                bazowy_slug = bezpieczna_nazwa(sciezka_zdjecia.stem)
                slug = bazowy_slug
                licznik = 2
                while slug in zajete_slugi and zajete_slugi[slug] != norm_zrodla:
                    sufiks = f"-{licznik}"
                    slug = f"{bazowy_slug[: 64 - len(sufiks)]}{sufiks}"
                    licznik += 1
                zajete_slugi[slug] = norm_zrodla
                czy_ponowne = False
            do_wyciecia.append((sciezka_zdjecia, slug, czy_ponowne))

        if not do_wyciecia:
            print(
                f"Wszystkie znalezione zdjęcia ({pominiete}) są już wycięte w katalogu: {katalog}. "
                "Użyj --od-nowa lub --tylko <id...>, aby przetworzyć wybrane zdjęcia ponownie."
            )
            return 0

    if tylko_lista:
        print(
            f"Ponowne wycinanie wybranych ryb (--tylko): {len(do_wyciecia)} szt., sesja: {args.sesja}.",
            flush=True,
        )
    else:
        print(
            f"Znaleziono {len(zdjecia)} zdjęć: do wycięcia {len(do_wyciecia)}, "
            f"pominięto już wyciętych {pominiete}, sesja: {args.sesja}.",
            flush=True,
        )

    os.environ.setdefault("U2NET_HOME", DOMYSLNY_KATALOG_MODELI)

    import numpy as np
    from PIL import Image, ImageOps
    from rembg import new_session, remove

    print(
        f"Ładowanie sesji rembg ({args.sesja}, U2NET_HOME={os.environ['U2NET_HOME']})...",
        flush=True,
    )
    import onnxruntime as ort

    # Pełny birefnet-general na CPU wymaga wyłączonej puli pamięci (inaczej „bad allocation”).
    opcje = ort.SessionOptions()
    opcje.enable_cpu_mem_arena = False
    opcje.enable_mem_pattern = False
    sesja = new_session(args.sesja, providers=["CPUExecutionProvider"], sess_opts=opcje)

    czas_start = time.monotonic()
    przetworzone = 0
    z_ostrzezeniami = 0
    lacznie = len(do_wyciecia)

    try:
        for sciezka_zdjecia, slug, czy_ponowne in do_wyciecia:
            with Image.open(sciezka_zdjecia) as obraz_wej:
                orientacja = obraz_wej.getexif().get(274, 1)
                transponowany = ImageOps.exif_transpose(obraz_wej)
                obraz_rgb = transponowany.convert("RGB")
                rozmiar = obraz_rgb.size

            wyciety = remove(obraz_rgb, session=sesja).convert("RGBA")
            rgba = np.array(wyciety, dtype=np.uint8)
            rgb = np.array(obraz_rgb, dtype=np.uint8)
            alfa_przed = rgba[:, :, 3].copy()
            alfa = alfa_przed.copy()

            wsparcie = alfa >= 10
            if wsparcie.any():
                zachowana, wypelnione_dziury = oczysc_maske_binarna(wsparcie)
                alfa[wypelnione_dziury] = 255
                alfa[~zachowana] = 0
            else:
                print(f"Ostrzeżenie: pusta maska dla {sciezka_zdjecia.name}", file=sys.stderr)

            glowa_podpowiedz, ostrzezenia = analizuj_maske_ryby(alfa_przed, alfa)
            glowa_efektywna = glowa_podpowiedz
            if sciezka_decyzji.is_file():
                dec_istniejace = wczytaj_json(sciezka_decyzji, {"wersja": 1, "ryby": {}})
                ryby_dec_ist = dec_istniejace.get("ryby")
                if isinstance(ryby_dec_ist, dict) and isinstance(ryby_dec_ist.get(slug), dict):
                    glowa_z_dec = ryby_dec_ist[slug].get("glowa")
                    if glowa_z_dec in ("lewo", "prawo"):
                        glowa_efektywna = str(glowa_z_dec)

            ostrzezenie_przebarwienia, info_przebarwienia = analizuj_przebarwienie_tlem(
                rgb,
                alfa,
                glowa=glowa_efektywna,
            )
            if ostrzezenie_przebarwienia is not None:
                ostrzezenia.append(ostrzezenie_przebarwienia)

            plik_oryginalu = f"{slug}.jpg"
            sciezka_oryginalu = katalog_oryginalow / plik_oryginalu
            ten_sam_plik = (
                sciezka_oryginalu.exists()
                and sciezka_zdjecia.resolve() == sciezka_oryginalu.resolve()
            )
            if not ten_sam_plik:
                if sciezka_zdjecia.suffix.lower() in {".jpg", ".jpeg"} and orientacja == 1:
                    shutil.copy2(sciezka_zdjecia, sciezka_oryginalu)
                else:
                    obraz_rgb.save(sciezka_oryginalu, format="JPEG", quality=95)

            stary_wpis = ryby_indeks.get(slug) if isinstance(ryby_indeks.get(slug), dict) else {}
            if ten_sam_plik and stary_wpis:
                nazwa_ryby = stary_wpis.get("nazwa", slug)
                plik_zrodlowy = stary_wpis.get("plik_zrodlowy", sciezka_zdjecia.name)
                sciezka_zrodlowa = stary_wpis.get("sciezka_zrodlowa", str(sciezka_zdjecia))
            else:
                nazwa_ryby = sciezka_zdjecia.stem
                plik_zrodlowy = sciezka_zdjecia.name
                sciezka_zrodlowa = str(sciezka_zdjecia)

            # Zapisujemy 8-bitową miękką maskę (skala szarości), aby zachować przezroczyste płetwy
            plik_maski = f"{slug}.png"
            Image.fromarray(alfa, mode="L").save(katalog_masek / plik_maski, format="PNG")

            korekta_dodaj, korekta_usun = wczytaj_maske_korekty(katalog, slug, rgb.shape[0], rgb.shape[1])
            korekta_odbarw, korekta_chron = wczytaj_maske_odbarwienia(katalog, slug, rgb.shape[0], rgb.shape[1])
            ma_korekty_maski = bool(korekta_dodaj.any() or korekta_usun.any())
            puste_dziury = np.zeros(alfa.shape[:2], dtype=bool)
            alfa_miekka = oblicz_miekka_alfe(alfa, puste_dziury, korekta_dodaj, korekta_usun)
            sila_ryby, _ = efektywna_sila_odbarwienia(katalog, slug, sila_domyslna)
            rgb_wycinka, alfa_wycinka = odbarw_tlo_pletw(
                rgb,
                alfa_miekka,
                sila_ryby,
                glowa=glowa_efektywna,
                korekta_odbarw=korekta_odbarw,
                korekta_chron=korekta_chron,
                tlo_rgb=None if ma_korekty_maski else info_przebarwienia["tlo_rgb"],
                waga_pletw=None if ma_korekty_maski else info_przebarwienia["waga_pletw"],
                delta_e=None if ma_korekty_maski else info_przebarwienia["delta_e"],
            )

            plik_wycinka = f"{slug}.png"
            zapisz_wycinek_png_atomowo(katalog_wycinkow / plik_wycinka, rgb_wycinka, alfa_wycinka)

            ryby_indeks[slug] = {
                "id": slug,
                "nazwa": nazwa_ryby,
                "plik_zrodlowy": plik_zrodlowy,
                "sciezka_zrodlowa": sciezka_zrodlowa,
                "oryginal": f"oryginaly/{plik_oryginalu}",
                "wycinek": f"wycinki/{plik_wycinka}",
                "maska": f"maski/{plik_maski}",
                "sesja": args.sesja,
                "odbarwienie": sila_domyslna,
                "szerokosc": rozmiar[0],
                "wysokosc": rozmiar[1],
                "glowa_podpowiedz": glowa_podpowiedz,
                "ostrzezenia": ostrzezenia,
                "wycieto": teraz_iso(),
            }
            zapisz_json_atomowo(sciezka_indeksu, indeks)

            zresetowano_status = False
            if czy_ponowne and sciezka_decyzji.is_file():
                decyzje = wczytaj_json(sciezka_decyzji, {"wersja": 1, "ryby": {}})
                ryby_dec = decyzje.get("ryby")
                if isinstance(ryby_dec, dict) and isinstance(ryby_dec.get(slug), dict):
                    if ryby_dec[slug].get("status") != "oczekuje":
                        ryby_dec[slug]["status"] = "oczekuje"
                        ryby_dec[slug]["zaktualizowano"] = teraz_iso()
                        zapisz_json_atomowo(sciezka_decyzji, decyzje)
                        zresetowano_status = True

            przetworzone += 1
            if ostrzezenia:
                z_ostrzezeniami += 1

            uplynelo = time.monotonic() - czas_start
            procent = int(round((przetworzone / float(lacznie)) * 100.0))
            if przetworzone < lacznie:
                pozostalo = (uplynelo / float(przetworzone)) * float(lacznie - przetworzone)
                eta_opis = f"pozostało ~{formatuj_czas(pozostalo)}"
            else:
                eta_opis = f"czas łączny {formatuj_czas(uplynelo)}"

            ostrzezenia_opis = ""
            if ostrzezenia:
                etykiety = ", ".join(o["etykieta"] for o in ostrzezenia)
                ostrzezenia_opis = f" | UWAGA: {etykiety}"
            status_opis = " | status -> Oczekuje" if zresetowano_status else ""

            print(
                f"[{przetworzone}/{lacznie} | {procent}%] {plik_zrodlowy} -> {slug} "
                f"({rozmiar[0]}x{rozmiar[1]}, sesja: {args.sesja}, głowa: {glowa_podpowiedz})"
                f"{ostrzezenia_opis}{status_opis} | {eta_opis}",
                flush=True,
            )
    except KeyboardInterrupt:
        zapisz_json_atomowo(sciezka_indeksu, indeks)
        print(
            f"\nPrzerwano. Zapisano postęp: wycięto {przetworzone}/{lacznie}, pominięto {pominiete}.",
            file=sys.stderr,
        )
        return 130

    czas_caly = time.monotonic() - czas_start
    print(
        f"Gotowe w {formatuj_czas(czas_caly)}. Wycięto: {przetworzone}, "
        f"pominięto: {pominiete}, z ostrzeżeniami: {z_ostrzezeniami}, sesja: {args.sesja}. Katalog: {katalog}"
    )
    return 0


def zbierz_wpisy_ryb(katalog: Path) -> list[dict[str, Any]]:
    """Łączy indeks.json (lub pliki z dysku) z decyzje.json."""
    indeks = wczytaj_json(katalog / "indeks.json", {"wersja": 1, "ryby": {}})
    decyzje = wczytaj_json(katalog / "decyzje.json", {"wersja": 1, "ryby": {}})
    ryby_indeks: dict[str, Any] = dict(indeks.get("ryby", {}))
    ryby_decyzje: dict[str, Any] = dict(decyzje.get("ryby", {}))

    if not ryby_indeks and (katalog / "maski").is_dir():
        for maska_plik in sorted((katalog / "maski").glob("*.png")):
            slug = maska_plik.stem
            oryginal_kandydat = None
            for ext in (".jpg", ".jpeg", ".png", ".webp"):
                kandydat = katalog / "oryginaly" / f"{slug}{ext}"
                if kandydat.is_file():
                    oryginal_kandydat = f"oryginaly/{kandydat.name}"
                    break
            ryby_indeks[slug] = {
                "id": slug,
                "nazwa": slug,
                "plik_zrodlowy": f"{slug}.jpg",
                "oryginal": oryginal_kandydat or f"wycinki/{slug}.png",
                "wycinek": f"wycinki/{slug}.png",
                "maska": f"maski/{slug}.png",
            }

    lista: list[dict[str, Any]] = []
    for slug in sorted(ryby_indeks.keys(), key=lambda s: s.lower()):
        meta = ryby_indeks[slug]
        dec_raw = ryby_decyzje.get(slug)
        ma_decyzje = isinstance(dec_raw, dict)
        dec = dec_raw if ma_decyzje else {}

        glowa_podpowiedz = meta.get("glowa_podpowiedz")
        if glowa_podpowiedz not in ("prawo", "lewo"):
            glowa_podpowiedz = None
        domyslna_glowa = glowa_podpowiedz or "prawo"
        glowa = dec.get("glowa") if dec.get("glowa") in ("prawo", "lewo") else domyslna_glowa

        surowe_ostrzezenia = meta.get("ostrzezenia", [])
        ostrzezenia = (
            [
                o
                for o in surowe_ostrzezenia
                if isinstance(o, dict) and o.get("kod") and o.get("etykieta")
            ]
            if isinstance(surowe_ostrzezenia, list)
            else []
        )

        ma_korekty = sciezka_korekty(katalog, slug).is_file()
        ma_korekty_odbarwienia = sciezka_korekty_odbarwienia(katalog, slug).is_file()
        odbarwienie_domyslne = ogranicz_sile_odbarwienia(
            meta.get("odbarwienie", DOMYSLNA_SILA_ODBARWIENIA),
            DOMYSLNA_SILA_ODBARWIENIA,
        )
        odbarwienie, ma_nadpisanie_odbarwienia = efektywna_sila_odbarwienia(
            katalog,
            slug,
            odbarwienie_domyslne,
        )
        lista.append(
            {
                "id": slug,
                "nazwa": meta.get("nazwa", slug),
                "plik_zrodlowy": meta.get("plik_zrodlowy", ""),
                "oryginal": meta.get("oryginal", f"oryginaly/{slug}.jpg"),
                "wycinek": meta.get("wycinek", f"wycinki/{slug}.png"),
                "maska": meta.get("maska", f"maski/{slug}.png"),
                "korekta": f"korekty/{slug}.png" if ma_korekty else None,
                "ma_korekty": ma_korekty,
                "korekta_odbarwienia": f"korekty/{slug}.odbarwienie.png" if ma_korekty_odbarwienia else None,
                "ma_korekty_odbarwienia": ma_korekty_odbarwienia,
                "odbarwienie": odbarwienie,
                "odbarwienie_domyslne": odbarwienie_domyslne,
                "ma_nadpisanie_odbarwienia": ma_nadpisanie_odbarwienia,
                "sesja": str(meta.get("sesja") or ""),
                "szerokosc": meta.get("szerokosc"),
                "wysokosc": meta.get("wysokosc"),
                "status": dec.get("status", "oczekuje"),
                "prog_alfy": int(dec.get("prog_alfy", DOMYSLNY_PROG_ALFY)),
                "glowa": glowa,
                "glowa_podpowiedz": glowa_podpowiedz,
                "glowa_sprawdzona": ma_decyzje,
                "grubosc": float(dec.get("grubosc", DOMYSLNA_GRUBOSC)),
                "uwagi": str(dec.get("uwagi", "")),
                "ostrzezenia": ostrzezenia,
                "zaktualizowano": dec.get("zaktualizowano"),
            }
        )
    return lista


def bezpieczna_sciezka_w_katalogu(baza: Path, rel: str) -> Path | None:
    czysty = unquote(rel).lstrip("/")
    if not czysty:
        return None
    baza_abs = baza.resolve()
    cel = (baza_abs / czysty).resolve()
    try:
        cel.relative_to(baza_abs)
    except ValueError:
        return None
    return cel if cel.is_file() else None


def wyslij_plik(handler: BaseHTTPRequestHandler, sciezka: Path) -> None:
    mime = TYPY_MIME.get(sciezka.suffix.lower(), "application/octet-stream")
    dane = sciezka.read_bytes()
    handler.send_response(HTTPStatus.OK)
    handler.send_header("Content-Type", mime)
    handler.send_header("Content-Length", str(len(dane)))
    handler.send_header("Cache-Control", "no-store")
    handler.end_headers()
    handler.wfile.write(dane)


def wyslij_json(handler: BaseHTTPRequestHandler, dane: Any, status: int = HTTPStatus.OK) -> None:
    tresc = json.dumps(dane, ensure_ascii=False).encode("utf-8")
    handler.send_response(status)
    handler.send_header("Content-Type", "application/json; charset=utf-8")
    handler.send_header("Content-Length", str(len(tresc)))
    handler.send_header("Cache-Control", "no-store")
    handler.end_headers()
    handler.wfile.write(tresc)


def parsuj_decyzje(dane: Any) -> tuple[str, dict[str, Any]]:
    if not isinstance(dane, dict):
        raise ValueError("Oczekiwano obiektu JSON.")

    slug = str(dane.get("id", "")).strip()
    if not slug or not re.fullmatch(r"[A-Za-z0-9_-]{1,64}", slug):
        raise ValueError("Nieprawidłowy identyfikator ryby.")

    status = str(dane.get("status", "oczekuje"))
    if status not in ("oczekuje", "zatwierdzona", "odrzucona"):
        raise ValueError("Nieprawidłowy status decyzji.")

    glowa = str(dane.get("glowa", "prawo"))
    if glowa not in ("prawo", "lewo"):
        raise ValueError("Nieprawidłowy kierunek głowy.")

    try:
        prog_alfy = max(1, min(254, int(dane.get("prog_alfy", DOMYSLNY_PROG_ALFY))))
        grubosc = round(max(0.04, min(0.30, float(dane.get("grubosc", DOMYSLNA_GRUBOSC)))), 3)
    except (TypeError, ValueError) as blad:
        raise ValueError("Nieprawidłowe wartości liczbowe.") from blad

    uwagi = str(dane.get("uwagi", "")).strip()[:500]
    return slug, {
        "status": status,
        "prog_alfy": prog_alfy,
        "glowa": glowa,
        "grubosc": grubosc,
        "uwagi": uwagi,
    }


def cmd_przeglad(args: argparse.Namespace) -> int:
    katalog = Path(args.katalog)
    strona = KATALOG_WEB / "przeglad.html"
    if not strona.is_file():
        print(f"Błąd: brak pliku interfejsu: {strona}", file=sys.stderr)
        return 1
    if not katalog.is_dir():
        print(f"Błąd: katalog roboczy nie istnieje: {katalog}", file=sys.stderr)
        return 1

    sciezka_decyzji = katalog / "decyzje.json"
    blokada_decyzji = threading.Lock()
    blokada_korekt = threading.Lock()

    class HandlerPrzegladu(BaseHTTPRequestHandler):
        def log_message(self, format: str, *log_args: Any) -> None:
            pass

        def do_GET(self) -> None:
            sciezka_url = urlsplit(self.path).path
            if sciezka_url in ("/", "/index.html"):
                wyslij_plik(self, strona)
                return
            if sciezka_url == "/api/dane":
                wyslij_json(
                    self,
                    {
                        "katalog": str(katalog),
                        "pasmo_krawedzi": PASMO_MIEKKIEJ_KRAWEDZI,
                        "niski_prog_alfy": NISKI_PROG_ALFY,
                        "odbarwienie_domyslne": DOMYSLNA_SILA_ODBARWIENIA,
                        "ryby": zbierz_wpisy_ryb(katalog),
                    },
                )
                return
            if sciezka_url.startswith("/pliki/"):
                rel = sciezka_url[len("/pliki/"):]
                plik = bezpieczna_sciezka_w_katalogu(katalog, rel)
                if plik is not None:
                    wyslij_plik(self, plik)
                    return
            self.send_error(HTTPStatus.NOT_FOUND, "Nie znaleziono zasobu.")

        def do_POST(self) -> None:
            sciezka_url = urlsplit(self.path).path
            if sciezka_url not in ("/api/decyzje", "/api/decyzje-wsadowo", "/api/korekty", "/api/odbarwienie"):
                self.send_error(HTTPStatus.NOT_FOUND, "Nieznany punkt końcowy.")
                return

            maks_rozmiar = 5_000_000 if sciezka_url in ("/api/decyzje-wsadowo", "/api/korekty") else 1_000_000
            try:
                dlugosc = int(self.headers.get("Content-Length", "0"))
                if dlugosc <= 0 or dlugosc > maks_rozmiar:
                    raise ValueError("Nieprawidłowy rozmiar żądania.")
                cialo = self.rfile.read(dlugosc)
                dane = json.loads(cialo.decode("utf-8"))
                if not isinstance(dane, dict):
                    raise ValueError("Oczekiwano obiektu JSON.")
            except (ValueError, json.JSONDecodeError) as blad:
                wyslij_json(self, {"blad": str(blad)}, HTTPStatus.BAD_REQUEST)
                return

            if sciezka_url == "/api/odbarwienie":
                slug = str(dane.get("id", "")).strip()
                if not slug or not re.fullmatch(r"[A-Za-z0-9_-]{1,64}", slug):
                    wyslij_json(self, {"blad": "Nieprawidłowy identyfikator ryby."}, HTTPStatus.BAD_REQUEST)
                    return

                indeks = wczytaj_json(katalog / "indeks.json", {"wersja": 1, "ryby": {}})
                meta = indeks.get("ryby", {}).get(slug) if isinstance(indeks.get("ryby"), dict) else None
                plik_maski_ryby = katalog / "maski" / f"{slug}.png"
                if not isinstance(meta, dict) and not plik_maski_ryby.is_file():
                    wyslij_json(self, {"blad": "Nie znaleziono ryby o podanym identyfikatorze."}, HTTPStatus.NOT_FOUND)
                    return

                czy_domyslne = bool(dane.get("domyslne"))
                if czy_domyslne:
                    nowa_sila: float | None = None
                else:
                    surowa_sila = dane.get("odbarwienie")
                    if isinstance(surowa_sila, bool) or not isinstance(surowa_sila, (int, float)):
                        wyslij_json(self, {"blad": "Parametr 'odbarwienie' musi być liczbą z zakresu 0..1."}, HTTPStatus.BAD_REQUEST)
                        return
                    wartosc_f = float(surowa_sila)
                    if not math.isfinite(wartosc_f) or wartosc_f < 0.0 or wartosc_f > 1.0:
                        wyslij_json(self, {"blad": "Parametr 'odbarwienie' musi być liczbą z zakresu 0..1."}, HTTPStatus.BAD_REQUEST)
                        return
                    nowa_sila = round(wartosc_f, 2)

                glowa_zad = dane.get("glowa")
                glowa_param = str(glowa_zad) if glowa_zad in ("lewo", "prawo") else None

                try:
                    with blokada_korekt:
                        zapisana = zapisz_nadpisanie_odbarwienia(katalog, slug, nowa_sila)
                        domyslna_ryby = (
                            meta.get("odbarwienie", DOMYSLNA_SILA_ODBARWIENIA)
                            if isinstance(meta, dict)
                            else DOMYSLNA_SILA_ODBARWIENIA
                        )
                        efektywna = zapisana if zapisana is not None else ogranicz_sile_odbarwienia(domyslna_ryby)
                        wynik_wycinka = przelicz_wycinek_ryby(katalog, slug, efektywna, glowa=glowa_param)
                except (FileNotFoundError, ValueError, OSError) as blad:
                    wyslij_json(self, {"blad": str(blad)}, HTTPStatus.BAD_REQUEST)
                    return

                wyslij_json(
                    self,
                    {
                        "ok": True,
                        "id": slug,
                        "odbarwienie": wynik_wycinka["odbarwienie"],
                        "ma_nadpisanie_odbarwienia": zapisana is not None,
                        "wycinek": wynik_wycinka["wycinek"],
                        "wersja": wynik_wycinka["wersja"],
                    },
                )
                return

            if sciezka_url == "/api/korekty":
                slug = str(dane.get("id", "")).strip()
                if not slug or not re.fullmatch(r"[A-Za-z0-9_-]{1,64}", slug):
                    wyslij_json(self, {"blad": "Nieprawidłowy identyfikator ryby."}, HTTPStatus.BAD_REQUEST)
                    return

                warstwa = str(dane.get("warstwa", "maska")).strip()
                if warstwa not in ("maska", "odbarwienie", "wszystkie"):
                    wyslij_json(self, {"blad": "Nieprawidłowa warstwa korekty."}, HTTPStatus.BAD_REQUEST)
                    return
                glowa_zad = dane.get("glowa")
                glowa_param = str(glowa_zad) if glowa_zad in ("lewo", "prawo") else None

                indeks = wczytaj_json(katalog / "indeks.json", {"wersja": 1, "ryby": {}})
                meta = indeks.get("ryby", {}).get(slug) if isinstance(indeks.get("ryby"), dict) else None
                plik_maski_ryby = katalog / "maski" / f"{slug}.png"
                if not isinstance(meta, dict) and not plik_maski_ryby.is_file():
                    wyslij_json(self, {"blad": "Nie znaleziono ryby o podanym identyfikatorze."}, HTTPStatus.NOT_FOUND)
                    return

                if bool(dane.get("wyczysc")):
                    wynik_wycinka = None
                    with blokada_korekt:
                        if warstwa in ("maska", "wszystkie"):
                            plik_kor = sciezka_korekty(katalog, slug)
                            if plik_kor.is_file():
                                plik_kor.unlink()
                        if warstwa in ("odbarwienie", "wszystkie"):
                            plik_odb = sciezka_korekty_odbarwienia(katalog, slug)
                            if plik_odb.is_file():
                                plik_odb.unlink()
                        ma_maski = sciezka_korekty(katalog, slug).is_file()
                        ma_odb = sciezka_korekty_odbarwienia(katalog, slug).is_file()
                        try:
                            wynik_wycinka = przelicz_wycinek_ryby(katalog, slug, glowa=glowa_param)
                        except (FileNotFoundError, ValueError, OSError):
                            wynik_wycinka = None
                    odp_kor: dict[str, Any] = {
                        "ok": True,
                        "id": slug,
                        "ma_korekty": ma_maski,
                        "korekta": f"korekty/{slug}.png" if ma_maski else None,
                        "ma_korekty_odbarwienia": ma_odb,
                        "korekta_odbarwienia": f"korekty/{slug}.odbarwienie.png" if ma_odb else None,
                    }
                    if wynik_wycinka is not None:
                        odp_kor["wycinek"] = wynik_wycinka["wycinek"]
                        odp_kor["wersja"] = wynik_wycinka["wersja"]
                    wyslij_json(self, odp_kor)
                    return

                if warstwa == "wszystkie":
                    wyslij_json(self, {"blad": "Dla zapisu PNG podaj warstwę 'maska' lub 'odbarwienie'."}, HTTPStatus.BAD_REQUEST)
                    return

                png_raw = dane.get("png")
                if not isinstance(png_raw, str) or not png_raw.strip():
                    wyslij_json(self, {"blad": "Brak danych obrazu korekty (pole 'png')."}, HTTPStatus.BAD_REQUEST)
                    return

                tekst_b64 = png_raw.split(",", 1)[1] if png_raw.startswith("data:") and "," in png_raw else png_raw
                try:
                    bajty_png = base64.b64decode(tekst_b64, validate=True)
                except ValueError:
                    wyslij_json(self, {"blad": "Nieprawidłowe kodowanie base64 obrazu korekty."}, HTTPStatus.BAD_REQUEST)
                    return

                oczekiwany_rozmiar: tuple[int, int] | None = None
                if isinstance(meta, dict):
                    szer_m = meta.get("szerokosc")
                    wys_m = meta.get("wysokosc")
                    if isinstance(szer_m, int) and isinstance(wys_m, int) and szer_m > 0 and wys_m > 0:
                        oczekiwany_rozmiar = (szer_m, wys_m)
                if oczekiwany_rozmiar is None and plik_maski_ryby.is_file():
                    from PIL import Image

                    with Image.open(plik_maski_ryby) as obr_m:
                        oczekiwany_rozmiar = obr_m.size

                wynik_wycinka = None
                try:
                    with blokada_korekt:
                        if warstwa == "odbarwienie":
                            zapisz_korekty_odbarwienia_png(katalog, slug, bajty_png, oczekiwany_rozmiar)
                        else:
                            zapisz_korekty_png(katalog, slug, bajty_png, oczekiwany_rozmiar)
                        ma_maski = sciezka_korekty(katalog, slug).is_file()
                        ma_odb = sciezka_korekty_odbarwienia(katalog, slug).is_file()
                        try:
                            wynik_wycinka = przelicz_wycinek_ryby(katalog, slug, glowa=glowa_param)
                        except (FileNotFoundError, ValueError, OSError):
                            wynik_wycinka = None
                except ValueError as blad:
                    wyslij_json(self, {"blad": str(blad)}, HTTPStatus.BAD_REQUEST)
                    return

                odp_zapis: dict[str, Any] = {
                    "ok": True,
                    "id": slug,
                    "ma_korekty": ma_maski,
                    "korekta": f"korekty/{slug}.png" if ma_maski else None,
                    "ma_korekty_odbarwienia": ma_odb,
                    "korekta_odbarwienia": f"korekty/{slug}.odbarwienie.png" if ma_odb else None,
                }
                if wynik_wycinka is not None:
                    odp_zapis["wycinek"] = wynik_wycinka["wycinek"]
                    odp_zapis["wersja"] = wynik_wycinka["wersja"]
                wyslij_json(self, odp_zapis)
                return

            if sciezka_url == "/api/decyzje":
                try:
                    slug, pola = parsuj_decyzje(dane)
                except ValueError as blad:
                    wyslij_json(self, {"blad": str(blad)}, HTTPStatus.BAD_REQUEST)
                    return

                stara_glowa = None
                with blokada_decyzji:
                    indeks = wczytaj_json(katalog / "indeks.json", {"wersja": 1, "ryby": {}})
                    meta = indeks.get("ryby", {}).get(slug, {})
                    decyzje = wczytaj_json(sciezka_decyzji, {"wersja": 1, "ryby": {}})
                    stary_dec = decyzje.get("ryby", {}).get(slug, {}) if isinstance(decyzje.get("ryby"), dict) else {}
                    stara_glowa = stary_dec.get("glowa") or (meta.get("glowa_podpowiedz") if isinstance(meta, dict) else None)
                    wpis = {
                        "nazwa": meta.get("nazwa", slug),
                        "plik_zrodlowy": meta.get("plik_zrodlowy", ""),
                        **pola,
                        "zaktualizowano": teraz_iso(),
                    }
                    decyzje.setdefault("ryby", {})[slug] = wpis
                    zapisz_json_atomowo(sciezka_decyzji, decyzje)
                odp_dec: dict[str, Any] = {"ok": True, "id": slug, "decyzja": wpis}
                if stara_glowa != pola["glowa"]:
                    try:
                        with blokada_korekt:
                            wynik_wycinka = przelicz_wycinek_ryby(katalog, slug, glowa=pola["glowa"])
                        odp_dec["wycinek"] = wynik_wycinka["wycinek"]
                        odp_dec["wersja"] = wynik_wycinka["wersja"]
                    except (FileNotFoundError, ValueError, OSError):
                        pass
                wyslij_json(self, odp_dec)
                return

            lista_decyzji = dane.get("decyzje")
            if not isinstance(lista_decyzji, list) or not lista_decyzji:
                wyslij_json(self, {"blad": "Brak listy decyzji do zapisania."}, HTTPStatus.BAD_REQUEST)
                return

            sparsowane: list[tuple[str, dict[str, Any]]] = []
            try:
                for element in lista_decyzji:
                    sparsowane.append(parsuj_decyzje(element))
            except ValueError as blad:
                wyslij_json(self, {"blad": str(blad)}, HTTPStatus.BAD_REQUEST)
                return

            zapisane: dict[str, dict[str, Any]] = {}
            czas_teraz = teraz_iso()
            with blokada_decyzji:
                indeks = wczytaj_json(katalog / "indeks.json", {"wersja": 1, "ryby": {}})
                ryby_meta = indeks.get("ryby", {})
                decyzje = wczytaj_json(sciezka_decyzji, {"wersja": 1, "ryby": {}})
                ryby_dec = decyzje.setdefault("ryby", {})
                for slug, pola in sparsowane:
                    meta = ryby_meta.get(slug, {}) if isinstance(ryby_meta, dict) else {}
                    wpis = {
                        "nazwa": meta.get("nazwa", slug),
                        "plik_zrodlowy": meta.get("plik_zrodlowy", ""),
                        **pola,
                        "zaktualizowano": czas_teraz,
                    }
                    ryby_dec[slug] = wpis
                    zapisane[slug] = wpis
                zapisz_json_atomowo(sciezka_decyzji, decyzje)
            wyslij_json(self, {"ok": True, "zapisano": len(zapisane), "decyzje": zapisane})

    host = (args.host or DOMYSLNY_HOST).strip()
    serwer = ThreadingHTTPServer((host, args.port), HandlerPrzegladu)
    wypisz_adresy_serwera("Przegląd ryb", host, args.port)
    print(f"Katalog roboczy: {katalog}")
    print("Zatrzymanie serwera: Ctrl+C")
    try:
        serwer.serve_forever()
    except KeyboardInterrupt:
        print("\nZatrzymano serwer przeglądu.")
    finally:
        serwer.server_close()
    return 0


def rozlej_kolory_pod_alfe(rgb: Any, alfa_u8: Any) -> Any:
    """Rozlewa kolory najbliższych pikseli ryby pod półprzezroczyste i przezroczyste piksele."""
    import numpy as np
    from scipy.ndimage import distance_transform_edt

    pewne = alfa_u8 >= 128
    if not pewne.any():
        pewne = alfa_u8 > 0
    if not pewne.any():
        return rgb.copy()

    indeksy = distance_transform_edt(~pewne, return_distances=False, return_indices=True)
    najblizszy = rgb[indeksy[0], indeksy[1]]

    wynik = rgb.astype(np.float32)
    waga = np.clip(alfa_u8.astype(np.float32) / 128.0, 0.0, 1.0)[..., None]
    rozlane = wynik * waga + najblizszy.astype(np.float32) * (1.0 - waga)
    return np.rint(np.clip(rozlane, 0.0, 255.0)).astype(np.uint8)


def zbuduj_siatke_ryby(
    h_mapa: Any,
    maska_aktywna: Any,
    cx: float,
    cy: float,
    dlugosc_px: float,
    krok_s: float,
) -> tuple[Any, Any, Any, Any, int]:
    """Tworzy regularną siatkę dwuarkuszową (przód +h, tył -h) obejmującą maskę + 1 komórkę marginesu."""
    import numpy as np
    from scipy.ndimage import binary_dilation, map_coordinates

    crop_h, crop_w = h_mapa.shape
    skala = 1.0 / dlugosc_px

    liczba_wx = max(4, int(round((crop_w - 1) / krok_s)) + 1)
    liczba_wy = max(4, int(round((crop_h - 1) / krok_s)) + 1)
    gx = np.linspace(0.0, float(crop_w - 1), liczba_wx, dtype=np.float64)
    gy = np.linspace(0.0, float(crop_h - 1), liczba_wy, dtype=np.float64)

    komorki_x = liczba_wx - 1
    komorki_y = liczba_wy - 1
    komorki_maska = np.zeros((komorki_y, komorki_x), dtype=bool)

    r_start = np.clip(np.floor(gy[:-1]).astype(int), 0, crop_h - 1)
    r_koniec = np.clip(np.ceil(gy[1:]).astype(int) + 1, 1, crop_h)
    c_start = np.clip(np.floor(gx[:-1]).astype(int), 0, crop_w - 1)
    c_koniec = np.clip(np.ceil(gx[1:]).astype(int) + 1, 1, crop_w)

    for i in range(komorki_y):
        pas = maska_aktywna[r_start[i]:r_koniec[i], :]
        if not pas.any():
            continue
        kolumny_aktywne = pas.any(axis=0)
        for j in range(komorki_x):
            if kolumny_aktywne[c_start[j]:c_koniec[j]].any():
                komorki_maska[i, j] = True

    komorki_aktywne = binary_dilation(komorki_maska, structure=np.ones((3, 3), dtype=bool))
    ci, cj = np.nonzero(komorki_aktywne)
    if len(ci) == 0:
        raise ValueError("Siatka nie zawiera żadnych aktywnych komórek.")

    uzyte_wierzcholki = np.zeros((liczba_wy, liczba_wx), dtype=bool)
    uzyte_wierzcholki[ci, cj] = True
    uzyte_wierzcholki[ci, cj + 1] = True
    uzyte_wierzcholki[ci + 1, cj] = True
    uzyte_wierzcholki[ci + 1, cj + 1] = True

    vi, vj = np.nonzero(uzyte_wierzcholki)
    liczba_w_arkusza = len(vi)
    mapa_indeksow = np.full((liczba_wy, liczba_wx), -1, dtype=np.int32)
    mapa_indeksow[vi, vj] = np.arange(liczba_w_arkusza, dtype=np.int32)

    px = gx[vj]
    py = gy[vi]
    h_wierzch = map_coordinates(h_mapa, [py, px], order=1, mode="constant", cval=0.0)
    h_wierzch = np.maximum(0.0, h_wierzch).astype(np.float32)

    wx = ((px - cx) * skala).astype(np.float32)
    wy = ((cy - py) * skala).astype(np.float32)
    u = np.clip((px + 0.5) / float(crop_w), 0.0, 1.0).astype(np.float32)
    v = np.clip((py + 0.5) / float(crop_h), 0.0, 1.0).astype(np.float32)

    poz_przod = np.column_stack([wx, wy, h_wierzch])
    poz_tyl = np.column_stack([wx, wy, -h_wierzch])
    uv_arkusz = np.column_stack([u, v])

    v00 = mapa_indeksow[ci, cj]
    v01 = mapa_indeksow[ci, cj + 1]
    v10 = mapa_indeksow[ci + 1, cj]
    v11 = mapa_indeksow[ci + 1, cj + 1]

    # Przód (+Z): nawinięcie CCW patrząc od +Z
    tri_przod = np.concatenate(
        [
            np.column_stack([v00, v10, v11]),
            np.column_stack([v00, v11, v01]),
        ],
        axis=0,
    )
    # Tył (-Z): odwrotne nawinięcie (CCW patrząc od -Z)
    przesuniecie = liczba_w_arkusza
    tri_tyl = np.concatenate(
        [
            np.column_stack([v00 + przesuniecie, v11 + przesuniecie, v10 + przesuniecie]),
            np.column_stack([v00 + przesuniecie, v01 + przesuniecie, v11 + przesuniecie]),
        ],
        axis=0,
    )

    def policz_normalne(pozycje: Any, trojkaty: Any, domyslny_z: float) -> Any:
        normalne = np.zeros_like(pozycje, dtype=np.float64)
        p0 = pozycje[trojkaty[:, 0]].astype(np.float64)
        p1 = pozycje[trojkaty[:, 1]].astype(np.float64)
        p2 = pozycje[trojkaty[:, 2]].astype(np.float64)
        n_scian = np.cross(p1 - p0, p2 - p0)
        np.add.at(normalne, trojkaty[:, 0], n_scian)
        np.add.at(normalne, trojkaty[:, 1], n_scian)
        np.add.at(normalne, trojkaty[:, 2], n_scian)
        dlugosci = np.linalg.norm(normalne, axis=1, keepdims=True)
        zerowe = dlugosci[:, 0] < 1e-8
        normalne[~zerowe] /= dlugosci[~zerowe]
        normalne[zerowe] = np.array([0.0, 0.0, domyslny_z], dtype=np.float64)
        return normalne.astype(np.float32)

    norm_przod = policz_normalne(poz_przod, tri_przod, 1.0)
    norm_tyl = policz_normalne(poz_tyl, tri_tyl - przesuniecie, -1.0)

    pozycje = np.vstack([poz_przod, poz_tyl])
    normalne = np.vstack([norm_przod, norm_tyl])
    uv = np.vstack([uv_arkusz, uv_arkusz])
    indeksy = np.vstack([tri_przod, tri_tyl]).reshape(-1)

    komorek_na_dlugosc = max(1, int(round(dlugosc_px / krok_s)))
    return pozycje, normalne, uv, indeksy, komorek_na_dlugosc


def zakoduj_teksture_webp(rgba: Any, jakosc: int, maks_bok: int | None = None) -> bytes:
    from PIL import Image

    obraz = Image.fromarray(rgba, mode="RGBA")
    if maks_bok is not None and max(obraz.size) > maks_bok:
        obraz.thumbnail((maks_bok, maks_bok), Image.Resampling.LANCZOS)
    bufor = io.BytesIO()
    obraz.save(bufor, format="WEBP", quality=jakosc, method=6)
    return bufor.getvalue()


def spakuj_glb(
    slug: str,
    pozycje: Any,
    normalne: Any,
    uv: Any,
    indeksy: Any,
    webp_dane: bytes,
) -> bytes:
    """Buduje binarny GLB 2.0 z kwantyzacją atrybutów (KHR_mesh_quantization) i WebP (EXT_texture_webp)."""
    import numpy as np
    import pygltflib

    liczba_wierzcholkow = int(pozycje.shape[0])
    liczba_indeksow = int(indeksy.shape[0])

    maks_wsp = float(np.max(np.abs(pozycje))) if liczba_wierzcholkow else 1.0
    skala_wezla = 1.0 if maks_wsp <= 1.0 else maks_wsp

    poz_norm = np.clip(pozycje / skala_wezla, -1.0, 1.0)
    poz_q3 = np.rint(poz_norm * 32767.0).astype("<i2")
    poz_q4 = np.zeros((liczba_wierzcholkow, 4), dtype="<i2")
    poz_q4[:, :3] = poz_q3
    poz_min = [int(v) for v in poz_q3.min(axis=0)]
    poz_max = [int(v) for v in poz_q3.max(axis=0)]

    norm_q3 = np.rint(np.clip(normalne, -1.0, 1.0) * 127.0).astype("i1")
    norm_q4 = np.zeros((liczba_wierzcholkow, 4), dtype="i1")
    norm_q4[:, :3] = norm_q3

    uv_q2 = np.rint(np.clip(uv, 0.0, 1.0) * 65535.0).astype("<u2")

    if liczba_wierzcholkow <= 65535:
        idx_arr = indeksy.astype("<u2")
        idx_typ = pygltflib.UNSIGNED_SHORT
    else:
        idx_arr = indeksy.astype("<u4")
        idx_typ = pygltflib.UNSIGNED_INT

    blob = bytearray()
    buffer_views: list[pygltflib.BufferView] = []

    def dodaj_widok(dane: bytes, cel: int | None = None, krok: int | None = None) -> int:
        wyrownanie = (-len(blob)) % 4
        if wyrownanie:
            blob.extend(b"\x00" * wyrownanie)
        offset = len(blob)
        blob.extend(dane)
        buffer_views.append(
            pygltflib.BufferView(
                buffer=0,
                byteOffset=offset,
                byteLength=len(dane),
                byteStride=krok,
                target=cel,
            )
        )
        return len(buffer_views) - 1

    bv_poz = dodaj_widok(poz_q4.tobytes(), cel=pygltflib.ARRAY_BUFFER, krok=8)
    bv_norm = dodaj_widok(norm_q4.tobytes(), cel=pygltflib.ARRAY_BUFFER, krok=4)
    bv_uv = dodaj_widok(uv_q2.tobytes(), cel=pygltflib.ARRAY_BUFFER, krok=4)
    bv_idx = dodaj_widok(idx_arr.tobytes(), cel=pygltflib.ELEMENT_ARRAY_BUFFER)
    bv_img = dodaj_widok(webp_dane)

    wyrownanie_konca = (-len(blob)) % 4
    if wyrownanie_konca:
        blob.extend(b"\x00" * wyrownanie_konca)

    accessors = [
        pygltflib.Accessor(
            bufferView=bv_poz,
            componentType=pygltflib.SHORT,
            normalized=True,
            count=liczba_wierzcholkow,
            type=pygltflib.VEC3,
            min=poz_min,
            max=poz_max,
        ),
        pygltflib.Accessor(
            bufferView=bv_norm,
            componentType=pygltflib.BYTE,
            normalized=True,
            count=liczba_wierzcholkow,
            type=pygltflib.VEC3,
        ),
        pygltflib.Accessor(
            bufferView=bv_uv,
            componentType=pygltflib.UNSIGNED_SHORT,
            normalized=True,
            count=liczba_wierzcholkow,
            type=pygltflib.VEC2,
        ),
        pygltflib.Accessor(
            bufferView=bv_idx,
            componentType=idx_typ,
            normalized=False,
            count=liczba_indeksow,
            type=pygltflib.SCALAR,
        ),
    ]

    material = pygltflib.Material(
        name=slug,
        pbrMetallicRoughness=pygltflib.PbrMetallicRoughness(
            baseColorFactor=[1.0, 1.0, 1.0, 1.0],
            metallicFactor=0.0,
            roughnessFactor=0.45,
            baseColorTexture=pygltflib.TextureInfo(index=0),
        ),
        alphaMode=pygltflib.BLEND,
        doubleSided=False,
    )

    sampler = pygltflib.Sampler(
        magFilter=pygltflib.LINEAR,
        minFilter=pygltflib.LINEAR_MIPMAP_LINEAR,
        wrapS=pygltflib.CLAMP_TO_EDGE,
        wrapT=pygltflib.CLAMP_TO_EDGE,
    )

    image = pygltflib.Image(
        bufferView=bv_img,
        mimeType="image/webp",
        name=slug,
    )

    texture = pygltflib.Texture(
        sampler=0,
        source=None,
        extensions={"EXT_texture_webp": {"source": 0}},
    )

    primitive = pygltflib.Primitive(
        attributes=pygltflib.Attributes(POSITION=0, NORMAL=1, TEXCOORD_0=2),
        indices=3,
        material=0,
        mode=pygltflib.TRIANGLES,
    )

    wezel = pygltflib.Node(
        mesh=0,
        name=slug,
        scale=[skala_wezla, skala_wezla, skala_wezla] if skala_wezla != 1.0 else None,
    )

    gltf = pygltflib.GLTF2(
        asset=pygltflib.Asset(version="2.0", generator="fotomodel"),
        extensionsUsed=["EXT_texture_webp", "KHR_mesh_quantization"],
        extensionsRequired=["EXT_texture_webp", "KHR_mesh_quantization"],
        scene=0,
        scenes=[pygltflib.Scene(nodes=[0])],
        nodes=[wezel],
        meshes=[pygltflib.Mesh(name=slug, primitives=[primitive])],
        materials=[material],
        samplers=[sampler],
        images=[image],
        textures=[texture],
        accessors=accessors,
        bufferViews=buffer_views,
        buffers=[pygltflib.Buffer(byteLength=len(blob))],
    )
    gltf.set_binary_blob(bytes(blob))
    return b"".join(gltf.save_to_bytes())


def zbuduj_jedna_rybe(
    katalog: Path,
    wpis: dict[str, Any],
    cel_trojkatow: int,
    limit_kb: int,
) -> dict[str, Any]:
    import cv2
    import numpy as np
    from PIL import Image

    slug = wpis["id"]
    sciezka_oryginalu = katalog / wpis["oryginal"]
    sciezka_maski = katalog / wpis["maska"]
    if not sciezka_oryginalu.is_file() or not sciezka_maski.is_file():
        raise FileNotFoundError(f"Brak plików źródłowych dla {slug}.")

    with Image.open(sciezka_oryginalu) as obraz_oryg:
        rgb = np.array(obraz_oryg.convert("RGB"), dtype=np.uint8)
    with Image.open(sciezka_maski) as obraz_maski:
        alfa_surowa = np.array(obraz_maski.convert("L"), dtype=np.uint8)

    if rgb.shape[:2] != alfa_surowa.shape[:2]:
        raise ValueError(f"Niezgodne wymiary oryginału i maski dla {slug}.")

    img_h, img_w = alfa_surowa.shape
    korekta_dodaj, korekta_usun = wczytaj_maske_korekty(katalog, slug, img_h, img_w)
    korekta_odbarw, korekta_chron = wczytaj_maske_odbarwienia(katalog, slug, img_h, img_w)

    if wpis["glowa"] == "lewo":
        rgb = np.ascontiguousarray(np.fliplr(rgb))
        alfa_surowa = np.ascontiguousarray(np.fliplr(alfa_surowa))
        korekta_dodaj = np.ascontiguousarray(np.fliplr(korekta_dodaj))
        korekta_usun = np.ascontiguousarray(np.fliplr(korekta_usun))
        korekta_odbarw = np.ascontiguousarray(np.fliplr(korekta_odbarw))
        korekta_chron = np.ascontiguousarray(np.fliplr(korekta_chron))

    prog = max(1, min(254, int(wpis["prog_alfy"])))
    grubosc = max(0.04, min(0.30, float(wpis["grubosc"])))

    # Geometria: maska po progu + ręczna korekta (korekta ma pierwszeństwo przed maską)
    maska_bazowa = alfa_surowa >= prog
    if maska_bazowa.any():
        maska_bazowa, wypelnione_dziury = oczysc_maske_binarna(maska_bazowa)
    else:
        wypelnione_dziury = np.zeros_like(maska_bazowa, dtype=bool)

    maska_bin = (maska_bazowa | korekta_dodaj) & (~korekta_usun)
    wypelnione_dziury = wypelnione_dziury & (~korekta_usun)
    if not maska_bin.any():
        raise ValueError(f"Maska po progu {prog} i korekcie jest pusta dla {slug}.")

    # Alfa tekstury: miękka surowa maska wygładzona i obcięta poniżej niskiego progu + korekta
    alfa_u8 = oblicz_miekka_alfe(alfa_surowa, wypelnione_dziury, korekta_dodaj, korekta_usun)

    # Odbarwienie płetw z koloru tła (po odbiciu głowa zawsze w prawo; maska_bin geometrii bez zmian)
    sila_odbarwienia = ogranicz_sile_odbarwienia(wpis.get("odbarwienie", DOMYSLNA_SILA_ODBARWIENIA))
    rgb_tekstura, alfa_tekstura = odbarw_tlo_pletw(
        rgb,
        alfa_u8,
        sila_odbarwienia,
        glowa="prawo",
        korekta_odbarw=korekta_odbarw,
        korekta_chron=korekta_chron,
    )

    ys_bin, xs_bin = np.nonzero(maska_bin)
    fx0, fx1 = int(xs_bin.min()), int(xs_bin.max())
    fy0, fy1 = int(ys_bin.min()), int(ys_bin.max())
    dlugosc_px = float(max(1, fx1 - fx0 + 1))
    wysokosc_px = float(max(1, fy1 - fy0 + 1))

    # Krok siatki dobrany bezpośrednio pod docelową liczbę trójkątów (4 trójkąty na komórkę)
    cel_trojkatow = max(100, int(cel_trojkatow))
    maska_pelna = maska_bin | (alfa_tekstura > 0)
    pole_maski = max(1, int(maska_pelna.sum()))
    krok_wstepny = max(
        1.0,
        math.sqrt(float(pole_maski) / max(1.0, (float(cel_trojkatow) / 4.0) * 0.80)),
    )

    ys_alfa, xs_alfa = np.nonzero(maska_pelna)
    margines = max(8, int(math.ceil(krok_wstepny * 2.0)))
    cx0 = max(0, int(xs_alfa.min()) - margines)
    cy0 = max(0, int(ys_alfa.min()) - margines)
    cx1 = min(img_w, int(xs_alfa.max()) + margines + 1)
    cy1 = min(img_h, int(ys_alfa.max()) + margines + 1)

    rgb_crop = rgb_tekstura[cy0:cy1, cx0:cx1]
    alfa_crop = alfa_tekstura[cy0:cy1, cx0:cx1]
    bin_crop = maska_bin[cy0:cy1, cx0:cx1]

    cx_lokalny = (fx0 + fx1) * 0.5 - cx0
    cy_lokalny = (fy0 + fy1) * 0.5 - cy0

    dist = cv2.distanceTransform(bin_crop.astype(np.uint8), cv2.DIST_L2, cv2.DIST_MASK_PRECISE)
    sigma = max(0.8, min(3.0, wysokosc_px * 0.015))
    dist_gladki = cv2.GaussianBlur(dist, (0, 0), sigmaX=sigma, sigmaY=sigma)
    dist_czysty = np.where(bin_crop, dist_gladki, 0.0)
    d_max = float(dist_czysty.max())
    if d_max <= 0.0:
        raise ValueError(f"Zerowa mapa odległości dla {slug}.")

    wysokosc_swiat = wysokosc_px / dlugosc_px
    h_mapa = (grubosc * wysokosc_swiat * np.sqrt(np.clip(dist_czysty / d_max, 0.0, 1.0))).astype(np.float32)

    rgb_rozlane = rozlej_kolory_pod_alfe(rgb_crop, alfa_crop)
    rgba_tekstura = np.dstack([rgb_rozlane, alfa_crop])

    jakosc_webp = 88
    maks_bok = 1024 if max(rgb_crop.shape[:2]) > 1024 else None
    webp_dane = zakoduj_teksture_webp(rgba_tekstura, jakosc_webp, maks_bok)
    limit_bajtow = limit_kb * 1024

    maska_siatki = bin_crop | (alfa_crop > 0)
    aktualny_s = krok_wstepny
    najlepsza_siatka: tuple[float, tuple[Any, Any, Any, Any, int]] | None = None

    for _ in range(6):
        wynik_siatki = zbuduj_siatke_ryby(
            h_mapa=h_mapa,
            maska_aktywna=maska_siatki,
            cx=cx_lokalny,
            cy=cy_lokalny,
            dlugosc_px=dlugosc_px,
            krok_s=aktualny_s,
        )
        trojkaty_teraz = int(len(wynik_siatki[3]) // 3)
        blad_wzgl = abs(trojkaty_teraz - cel_trojkatow) / float(cel_trojkatow)
        if najlepsza_siatka is None or blad_wzgl < najlepsza_siatka[0]:
            najlepsza_siatka = (blad_wzgl, wynik_siatki)
        if blad_wzgl <= 0.05 or trojkaty_teraz <= 0:
            break
        wsp = math.sqrt(float(trojkaty_teraz) / float(cel_trojkatow))
        nowy_s = max(1.0, aktualny_s * wsp)
        if abs(nowy_s - aktualny_s) < 1e-3:
            break
        aktualny_s = nowy_s

    assert najlepsza_siatka is not None
    pozycje, normalne, uv, indeksy, komorek_na_dlugosc = najlepsza_siatka[1]
    glb_dane = spakuj_glb(slug, pozycje, normalne, uv, indeksy, webp_dane)
    trojkaty = int(len(indeksy) // 3)

    katalog_glb = katalog / "glb"
    katalog_glb.mkdir(parents=True, exist_ok=True)
    plik_glb = katalog_glb / f"{slug}.glb"
    plik_glb.write_bytes(glb_dane)

    return {
        "id": slug,
        "nazwa": wpis["nazwa"],
        "plik_glb": f"glb/{slug}.glb",
        "rozmiar_kb": round(len(glb_dane) / 1024.0, 1),
        "tekstura_kb": round(len(webp_dane) / 1024.0, 1),
        "tekstura_px": [int(rgb_crop.shape[1]), int(rgb_crop.shape[0])],
        "komorki_dlugosc": komorek_na_dlugosc,
        "trojkaty": trojkaty,
        "grubosc": grubosc,
        "odbarwienie": sila_odbarwienia,
        "w_limicie": len(glb_dane) <= limit_bajtow,
    }


def cmd_zbuduj(args: argparse.Namespace) -> int:
    katalog = Path(args.katalog)
    if not (katalog / "decyzje.json").is_file():
        print(f"Błąd: brak pliku decyzji: {katalog / 'decyzje.json'}", file=sys.stderr)
        return 1

    wpisy = [w for w in zbierz_wpisy_ryb(katalog) if w["status"] == "zatwierdzona"]
    if not wpisy:
        print("Brak zatwierdzonych ryb w decyzje.json. Uruchom najpierw polecenie 'przeglad'.")
        return 0

    zbudowane: list[dict[str, Any]] = []
    bledy = 0

    for idx, wpis in enumerate(wpisy, start=1):
        try:
            wynik = zbuduj_jedna_rybe(katalog, wpis, args.trojkaty, args.limit_kb)
            zbudowane.append(wynik)
            znak = "OK" if wynik["w_limicie"] else f">{args.limit_kb} KB"
            print(
                f"[{idx}/{len(wpisy)}] {wynik['id']}.glb — {wynik['rozmiar_kb']} KB "
                f"(tekstura {wynik['tekstura_kb']} KB, {wynik['komorki_dlugosc']} kom./dł., "
                f"{wynik['trojkaty']} trójk.) [{znak}]",
                flush=True,
            )
        except Exception as blad:
            bledy += 1
            print(f"[{idx}/{len(wpisy)}] BŁĄD dla {wpis['id']}: {blad}", file=sys.stderr)

    # Szkic manifestu w formacie ImportVisualAssets — import celowo zablokowany do czasu uzupełnienia licencji
    manifest = {
        "assets": [
            {
                "id": pozycja["id"],
                "kind": "glb",
                "path": f"creator/fauna/{pozycja['id']}.glb",
                "scale_cm": None,
                "licence": "",
                "author": "",
                "source": "",
                "attribution_required": True,
                "verified": False,
                "publication": False,
                "modification": False,
                "frame_export": False,
            }
            for pozycja in zbudowane
        ]
    }
    zapisz_json_atomowo(katalog / "manifest-szkic.json", manifest)
    zapisz_json_atomowo(
        katalog / "zbudowane.json",
        {"wersja": 1, "zaktualizowano": teraz_iso(), "ryby": zbudowane},
    )

    if zbudowane:
        sredni_kb = sum(p["rozmiar_kb"] for p in zbudowane) / float(len(zbudowane))
        maks_kb = max(p["rozmiar_kb"] for p in zbudowane)
        srednie_tr = int(round(sum(p["trojkaty"] for p in zbudowane) / float(len(zbudowane))))
        print(
            f"Zbudowano {len(zbudowane)} modeli GLB "
            f"(śr. {sredni_kb:.1f} KB, maks. {maks_kb:.1f} KB, śr. {srednie_tr} trójk.). "
            f"Manifest szkicowy: {katalog / 'manifest-szkic.json'}"
        )
    else:
        print(f"Zbudowano 0 modeli GLB. Manifest szkicowy: {katalog / 'manifest-szkic.json'}")
    return 1 if bledy and not zbudowane else 0


def lista_ryb_podgladu(katalog: Path) -> list[dict[str, Any]]:
    katalog_glb = katalog / "glb"
    if not katalog_glb.is_dir():
        return []

    zbudowane = wczytaj_json(katalog / "zbudowane.json", {"ryby": []}).get("ryby", [])
    meta_zbudowane = {
        item["id"]: item
        for item in zbudowane
        if isinstance(item, dict) and "id" in item
    }
    wpisy = {w["id"]: w for w in zbierz_wpisy_ryb(katalog)}

    wynik: list[dict[str, Any]] = []
    for glb in sorted(katalog_glb.glob("*.glb"), key=lambda p: p.stem.lower()):
        slug = glb.stem
        wpis = wpisy.get(slug)
        if wpis is not None and wpis.get("status") != "zatwierdzona":
            continue
        meta = meta_zbudowane.get(slug, {})
        wynik.append(
            {
                "id": slug,
                "nazwa": (wpis or {}).get("nazwa", meta.get("nazwa", slug)),
                "url": f"/roboczy/glb/{glb.name}",
                "rozmiar_kb": round(glb.stat().st_size / 1024.0, 1),
                "trojkaty": meta.get("trojkaty"),
                "grubosc": (wpis or {}).get("grubosc", meta.get("grubosc", DOMYSLNA_GRUBOSC)),
            }
        )
    return wynik


def cmd_podglad(args: argparse.Namespace) -> int:
    katalog = Path(args.katalog)
    strona = KATALOG_WEB / "podglad.html"
    if not strona.is_file():
        print(f"Błąd: brak pliku podglądu: {strona}", file=sys.stderr)
        return 1
    if not (KATALOG_REPO / "node_modules" / "three" / "build" / "three.module.js").is_file():
        print(
            "Ostrzeżenie: brak node_modules/three w repozytorium — podgląd 3D wymaga zainstalowanych zależności JS.",
            file=sys.stderr,
        )

    class HandlerPodgladu(BaseHTTPRequestHandler):
        def log_message(self, format: str, *log_args: Any) -> None:
            pass

        def do_GET(self) -> None:
            sciezka_url = urlsplit(self.path).path
            if sciezka_url in ("/", "/index.html"):
                wyslij_plik(self, strona)
                return
            if sciezka_url == "/api/ryby":
                wyslij_json(self, {"katalog": str(katalog), "ryby": lista_ryb_podgladu(katalog)})
                return
            if sciezka_url.startswith("/roboczy/"):
                rel = sciezka_url[len("/roboczy/"):]
                plik = bezpieczna_sciezka_w_katalogu(katalog, rel)
                if plik is not None:
                    wyslij_plik(self, plik)
                    return
                self.send_error(HTTPStatus.NOT_FOUND, "Brak pliku w katalogu roboczym.")
                return

            dozwolone_katalogi = (
                ("/node_modules/", KATALOG_REPO / "node_modules"),
                ("/public/creator-materials/", KATALOG_REPO / "public" / "creator-materials"),
                ("/scripts/fotomodel/web/", KATALOG_WEB),
            )
            for prefiks, baza_kat in dozwolone_katalogi:
                if sciezka_url.startswith(prefiks):
                    plik_repo = bezpieczna_sciezka_w_katalogu(baza_kat, sciezka_url[len(prefiks):])
                    if plik_repo is not None:
                        wyslij_plik(self, plik_repo)
                        return
                    break
            self.send_error(HTTPStatus.NOT_FOUND, "Nie znaleziono zasobu.")

    host = (args.host or DOMYSLNY_HOST).strip()
    serwer = ThreadingHTTPServer((host, args.port), HandlerPodgladu)
    wypisz_adresy_serwera("Podgląd 3D", host, args.port, sufiks_zrzutu="?zrzut=1")
    print(f"Katalog repozytorium: {KATALOG_REPO}")
    print(f"Katalog roboczy: {katalog}")
    print("Zatrzymanie serwera: Ctrl+C")
    try:
        serwer.serve_forever()
    except KeyboardInterrupt:
        print("\nZatrzymano serwer podglądu.")
    finally:
        serwer.server_close()
    return 0


def zbuduj_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(
        prog="fotomodel.py",
        description="Lokalne narzędzie do budowania modeli 3D ryb (GLB) ze zdjęć z boku.",
    )
    sub = parser.add_subparsers(dest="polecenie", required=True)

    p_wytnij = sub.add_parser("wytnij", help="Wycina tło ze zdjęć ryb i zapisuje wycinki oraz maski.")
    p_wytnij.add_argument(
        "zdjecia",
        nargs="*",
        help="Ścieżki do zdjęć, katalogów lub wzorce glob (opcjonalne przy użyciu --tylko dla ryb z indeksu).",
    )
    p_wytnij.add_argument(
        "--katalog",
        default=str(DOMYSLNY_KATALOG_ROBOCZY),
        help=f"Katalog roboczy (domyślnie: {DOMYSLNY_KATALOG_ROBOCZY}).",
    )
    p_wytnij.add_argument(
        "--sesja",
        "--model",
        dest="sesja",
        choices=DOZWOLONE_SESJE_WYCINANIA,
        default=DOMYSLNA_SESJA_WYCINANIA,
        help=(
            f"Nazwa sesji wycinania rembg (domyślnie: {DOMYSLNA_SESJA_WYCINANIA}; "
            f"dozwolone: {', '.join(DOZWOLONE_SESJE_WYCINANIA)})."
        ),
    )
    p_wytnij.add_argument(
        "--tylko",
        nargs="+",
        metavar="ID",
        help="Ponownie wycina tylko wskazane ID ryb (korekty i parametry decyzji zostają, status wraca na Oczekuje).",
    )
    p_wytnij.add_argument(
        "--odbarwienie",
        type=float,
        default=DOMYSLNA_SILA_ODBARWIENIA,
        help=(
            f"Domyślna siła odbarwiania płetw z koloru tła (0..1, domyślnie: {DOMYSLNA_SILA_ODBARWIENIA}; "
            "0 wyłącza odbarwienie)."
        ),
    )
    p_wytnij.add_argument(
        "--od-nowa",
        action="store_true",
        help="Ponownie wycina także zdjęcia, które są już w katalogu roboczym.",
    )
    p_wytnij.set_defaults(funkcja=cmd_wytnij)

    p_przeglad = sub.add_parser("przeglad", help="Uruchamia lokalną stronę ręcznego przeglądu i decyzji.")
    p_przeglad.add_argument(
        "--katalog",
        default=str(DOMYSLNY_KATALOG_ROBOCZY),
        help=f"Katalog roboczy (domyślnie: {DOMYSLNY_KATALOG_ROBOCZY}).",
    )
    p_przeglad.add_argument(
        "--host",
        default=DOMYSLNY_HOST,
        help=f"Adres nasłuchu serwera HTTP (domyślnie {DOMYSLNY_HOST}; 127.0.0.1 ogranicza do tego komputera).",
    )
    p_przeglad.add_argument("--port", type=int, default=8765, help="Port lokalnego serwera HTTP (domyślnie 8765).")
    p_przeglad.set_defaults(funkcja=cmd_przeglad)

    p_zbuduj = sub.add_parser("zbuduj", help="Buduje modele GLB i szkic manifestu dla zatwierdzonych ryb.")
    p_zbuduj.add_argument(
        "--katalog",
        default=str(DOMYSLNY_KATALOG_ROBOCZY),
        help=f"Katalog roboczy (domyślnie: {DOMYSLNY_KATALOG_ROBOCZY}).",
    )
    p_zbuduj.add_argument(
        "--trojkaty",
        type=int,
        default=DOMYSLNA_LICZBA_TROJKATOW,
        help=f"Docelowa liczba trójkątów siatki na rybę (domyślnie: {DOMYSLNA_LICZBA_TROJKATOW}).",
    )
    p_zbuduj.add_argument(
        "--limit-kb",
        type=int,
        default=DOMYSLNY_LIMIT_KB,
        help=f"Docelowy próg rozmiaru pliku GLB w KB do raportowania (domyślnie: {DOMYSLNY_LIMIT_KB}).",
    )
    p_zbuduj.set_defaults(funkcja=cmd_zbuduj)

    p_podglad = sub.add_parser("podglad", help="Uruchamia lokalny podgląd 3D (Three.js) zatwierdzonych ryb.")
    p_podglad.add_argument(
        "--katalog",
        default=str(DOMYSLNY_KATALOG_ROBOCZY),
        help=f"Katalog roboczy (domyślnie: {DOMYSLNY_KATALOG_ROBOCZY}).",
    )
    p_podglad.add_argument(
        "--host",
        default=DOMYSLNY_HOST,
        help=f"Adres nasłuchu serwera HTTP (domyślnie {DOMYSLNY_HOST}; 127.0.0.1 ogranicza do tego komputera).",
    )
    p_podglad.add_argument("--port", type=int, default=8766, help="Port lokalnego serwera HTTP (domyślnie 8766).")
    p_podglad.set_defaults(funkcja=cmd_podglad)

    return parser


def main(argv: list[str] | None = None) -> int:
    konfiguruj_wyjscie()
    parser = zbuduj_parser()
    args = parser.parse_args(argv)
    return int(args.funkcja(args))


if __name__ == "__main__":
    raise SystemExit(main())
