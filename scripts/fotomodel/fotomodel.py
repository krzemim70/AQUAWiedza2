#!/usr/bin/env python3
"""Narzędzie fotomodel — budowanie modeli 3D ryb (GLB) z pojedynczych zdjęć z boku."""

from __future__ import annotations

import argparse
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
import sys
import threading
from typing import Any
from urllib.parse import unquote, urlsplit


DOMYSLNY_KATALOG_ROBOCZY = Path("E:/workspace/aqua/tools/tmp/fotomodel")
DOMYSLNY_KATALOG_MODELI = "E:/workspace/aqua/tools/fotomodel-models"
DOMYSLNY_MODEL_WYCINANIA = "isnet-general-use"
ROZSZERZENIA_OBRAZOW = {".jpg", ".jpeg", ".png", ".webp"}
DOMYSLNY_PROG_ALFY = 128
PASMO_MIEKKIEJ_KRAWEDZI = 12
DOMYSLNA_GRUBOSC = 0.12
DOMYSLNY_LIMIT_KB = 150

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


def cmd_wytnij(args: argparse.Namespace) -> int:
    katalog = Path(args.katalog)
    zdjecia = rozwin_sciezki_zdjec(args.zdjecia)
    if not zdjecia:
        print("Błąd: nie znaleziono żadnych plików graficznych do wycięcia.", file=sys.stderr)
        return 1

    os.environ.setdefault("U2NET_HOME", DOMYSLNY_KATALOG_MODELI)

    import numpy as np
    from PIL import Image, ImageOps
    from rembg import new_session, remove

    katalog_oryginalow = katalog / "oryginaly"
    katalog_wycinkow = katalog / "wycinki"
    katalog_masek = katalog / "maski"
    for podkatalog in (katalog_oryginalow, katalog_wycinkow, katalog_masek):
        podkatalog.mkdir(parents=True, exist_ok=True)

    sciezka_indeksu = katalog / "indeks.json"
    indeks = wczytaj_json(sciezka_indeksu, {"wersja": 1, "ryby": {}})
    ryby_indeks: dict[str, Any] = indeks.setdefault("ryby", {})

    istniejace_zrodla = {
        str(wpis.get("sciezka_zrodlowa", "")): klucz
        for klucz, wpis in ryby_indeks.items()
        if isinstance(wpis, dict)
    }

    print(f"Ładowanie sesji rembg ({args.model}, U2NET_HOME={os.environ['U2NET_HOME']})...")
    sesja = new_session(args.model, providers=["CPUExecutionProvider"])

    przetworzone = 0
    for sciezka_zdjecia in zdjecia:
        klucz_zrodla = str(sciezka_zdjecia)
        if klucz_zrodla in istniejace_zrodla:
            slug = istniejace_zrodla[klucz_zrodla]
        else:
            bazowy_slug = bezpieczna_nazwa(sciezka_zdjecia.stem)
            slug = bazowy_slug
            licznik = 2
            while slug in ryby_indeks and ryby_indeks[slug].get("sciezka_zrodlowa") != klucz_zrodla:
                sufiks = f"-{licznik}"
                slug = f"{bazowy_slug[: 64 - len(sufiks)]}{sufiks}"
                licznik += 1

        with Image.open(sciezka_zdjecia) as obraz_wej:
            orientacja = obraz_wej.getexif().get(274, 1)
            transponowany = ImageOps.exif_transpose(obraz_wej)
            obraz_rgb = transponowany.convert("RGB")
            rozmiar = obraz_rgb.size

        wyciety = remove(obraz_rgb, session=sesja).convert("RGBA")
        rgba = np.array(wyciety, dtype=np.uint8)
        rgb = np.array(obraz_rgb, dtype=np.uint8)
        alfa = rgba[:, :, 3].copy()

        wsparcie = alfa >= 16
        if wsparcie.any():
            zachowana, wypelnione_dziury = oczysc_maske_binarna(wsparcie)
            alfa[wypelnione_dziury] = 255
            alfa[~zachowana] = 0
        else:
            print(f"Ostrzeżenie: pusta maska dla {sciezka_zdjecia.name}", file=sys.stderr)

        plik_oryginalu = f"{slug}.jpg"
        sciezka_oryginalu = katalog_oryginalow / plik_oryginalu
        if sciezka_zdjecia.suffix.lower() in {".jpg", ".jpeg"} and orientacja == 1:
            shutil.copy2(sciezka_zdjecia, sciezka_oryginalu)
        else:
            obraz_rgb.save(sciezka_oryginalu, format="JPEG", quality=95)

        plik_maski = f"{slug}.png"
        Image.fromarray(alfa, mode="L").save(katalog_masek / plik_maski, format="PNG")

        plik_wycinka = f"{slug}.png"
        wycinek_rgba = np.dstack([rgb, alfa])
        Image.fromarray(wycinek_rgba, mode="RGBA").save(katalog_wycinkow / plik_wycinka, format="PNG")

        ryby_indeks[slug] = {
            "id": slug,
            "nazwa": sciezka_zdjecia.stem,
            "plik_zrodlowy": sciezka_zdjecia.name,
            "sciezka_zrodlowa": klucz_zrodla,
            "oryginal": f"oryginaly/{plik_oryginalu}",
            "wycinek": f"wycinki/{plik_wycinka}",
            "maska": f"maski/{plik_maski}",
            "szerokosc": rozmiar[0],
            "wysokosc": rozmiar[1],
            "wycieto": teraz_iso(),
        }
        przetworzone += 1
        print(f"[{przetworzone}/{len(zdjecia)}] {sciezka_zdjecia.name} -> {slug} ({rozmiar[0]}x{rozmiar[1]})")

    zapisz_json_atomowo(sciezka_indeksu, indeks)
    print(f"Gotowe. Zapisano {przetworzone} ryb w katalogu: {katalog}")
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
        dec = ryby_decyzje.get(slug, {}) if isinstance(ryby_decyzje.get(slug), dict) else {}
        lista.append(
            {
                "id": slug,
                "nazwa": meta.get("nazwa", slug),
                "plik_zrodlowy": meta.get("plik_zrodlowy", ""),
                "oryginal": meta.get("oryginal", f"oryginaly/{slug}.jpg"),
                "wycinek": meta.get("wycinek", f"wycinki/{slug}.png"),
                "maska": meta.get("maska", f"maski/{slug}.png"),
                "szerokosc": meta.get("szerokosc"),
                "wysokosc": meta.get("wysokosc"),
                "status": dec.get("status", "oczekuje"),
                "prog_alfy": int(dec.get("prog_alfy", DOMYSLNY_PROG_ALFY)),
                "glowa": dec.get("glowa", "prawo"),
                "grubosc": float(dec.get("grubosc", DOMYSLNA_GRUBOSC)),
                "uwagi": str(dec.get("uwagi", "")),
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
            if sciezka_url != "/api/decyzje":
                self.send_error(HTTPStatus.NOT_FOUND, "Nieznany punkt końcowy.")
                return

            try:
                dlugosc = int(self.headers.get("Content-Length", "0"))
                if dlugosc <= 0 or dlugosc > 1_000_000:
                    raise ValueError("Nieprawidłowy rozmiar żądania.")
                cialo = self.rfile.read(dlugosc)
                dane = json.loads(cialo.decode("utf-8"))
                if not isinstance(dane, dict):
                    raise ValueError("Oczekiwano obiektu JSON.")
            except (ValueError, json.JSONDecodeError) as blad:
                wyslij_json(self, {"blad": str(blad)}, HTTPStatus.BAD_REQUEST)
                return

            slug = str(dane.get("id", "")).strip()
            if not slug or not re.fullmatch(r"[A-Za-z0-9_-]{1,64}", slug):
                wyslij_json(self, {"blad": "Nieprawidłowy identyfikator ryby."}, HTTPStatus.BAD_REQUEST)
                return

            status = str(dane.get("status", "oczekuje"))
            if status not in ("oczekuje", "zatwierdzona", "odrzucona"):
                wyslij_json(self, {"blad": "Nieprawidłowy status decyzji."}, HTTPStatus.BAD_REQUEST)
                return

            glowa = str(dane.get("glowa", "prawo"))
            if glowa not in ("prawo", "lewo"):
                wyslij_json(self, {"blad": "Nieprawidłowy kierunek głowy."}, HTTPStatus.BAD_REQUEST)
                return

            try:
                prog_alfy = max(1, min(254, int(dane.get("prog_alfy", DOMYSLNY_PROG_ALFY))))
                grubosc = round(max(0.04, min(0.30, float(dane.get("grubosc", DOMYSLNA_GRUBOSC)))), 3)
            except (TypeError, ValueError):
                wyslij_json(self, {"blad": "Nieprawidłowe wartości liczbowe."}, HTTPStatus.BAD_REQUEST)
                return

            uwagi = str(dane.get("uwagi", "")).strip()[:500]

            with blokada_decyzji:
                indeks = wczytaj_json(katalog / "indeks.json", {"wersja": 1, "ryby": {}})
                meta = indeks.get("ryby", {}).get(slug, {})
                decyzje = wczytaj_json(sciezka_decyzji, {"wersja": 1, "ryby": {}})
                wpis = {
                    "nazwa": meta.get("nazwa", slug),
                    "plik_zrodlowy": meta.get("plik_zrodlowy", ""),
                    "status": status,
                    "prog_alfy": prog_alfy,
                    "glowa": glowa,
                    "grubosc": grubosc,
                    "uwagi": uwagi,
                    "zaktualizowano": teraz_iso(),
                }
                decyzje.setdefault("ryby", {})[slug] = wpis
                zapisz_json_atomowo(sciezka_decyzji, decyzje)
            wyslij_json(self, {"ok": True, "id": slug, "decyzja": wpis})

    serwer = ThreadingHTTPServer(("127.0.0.1", args.port), HandlerPrzegladu)
    adres = f"http://127.0.0.1:{args.port}/"
    print(f"Przegląd ryb uruchomiony pod adresem: {adres}")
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
    """Tworzy regularną siatkę dwuarkuszową (przód +h, tył -h) obejmującą maskę + 2 komórki."""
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

    komorki_aktywne = binary_dilation(komorki_maska, structure=np.ones((5, 5), dtype=bool))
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
    limit_kb: int,
) -> dict[str, Any]:
    import cv2
    import numpy as np
    from PIL import Image
    from scipy.ndimage import binary_dilation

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

    if wpis["glowa"] == "lewo":
        rgb = np.ascontiguousarray(np.fliplr(rgb))
        alfa_surowa = np.ascontiguousarray(np.fliplr(alfa_surowa))

    prog = max(1, min(254, int(wpis["prog_alfy"])))
    grubosc = max(0.04, min(0.30, float(wpis["grubosc"])))

    maska_bin = alfa_surowa >= prog
    if not maska_bin.any():
        raise ValueError(f"Maska po progu {prog} jest pusta dla {slug}.")
    maska_bin, wypelnione_dziury = oczysc_maske_binarna(maska_bin)

    lo = max(0, prog - PASMO_MIEKKIEJ_KRAWEDZI)
    hi = min(255, prog + PASMO_MIEKKIEJ_KRAWEDZI)
    if hi > lo:
        alfa_miekka = np.clip((alfa_surowa.astype(np.float32) - lo) / float(hi - lo), 0.0, 1.0)
    else:
        alfa_miekka = maska_bin.astype(np.float32)

    obszar_krawedzi = binary_dilation(maska_bin, iterations=4)
    alfa_miekka = np.where(obszar_krawedzi, alfa_miekka, 0.0)
    alfa_miekka = np.where(wypelnione_dziury, 1.0, alfa_miekka)
    alfa_u8 = np.rint(alfa_miekka * 255.0).astype(np.uint8)

    ys_bin, xs_bin = np.nonzero(maska_bin)
    fx0, fx1 = int(xs_bin.min()), int(xs_bin.max())
    fy0, fy1 = int(ys_bin.min()), int(ys_bin.max())
    dlugosc_px = float(max(1, fx1 - fx0 + 1))
    wysokosc_px = float(max(1, fy1 - fy0 + 1))

    # Krok siatki dobrany pod ok. 100-140 komórek na długość i budżet rozmiaru GLB
    proporcja = dlugosc_px / wysokosc_px
    cel_nx = int(np.clip(round(math.sqrt(2050.0 * proporcja / 0.56)), 100, 140))
    krok_s = max(1.0, dlugosc_px / float(cel_nx))

    ys_alfa, xs_alfa = np.nonzero(alfa_u8 > 0)
    margines = max(8, int(math.ceil(krok_s * 3.0)))
    img_h, img_w = alfa_u8.shape
    cx0 = max(0, int(xs_alfa.min()) - margines)
    cy0 = max(0, int(ys_alfa.min()) - margines)
    cx1 = min(img_w, int(xs_alfa.max()) + margines + 1)
    cy1 = min(img_h, int(ys_alfa.max()) + margines + 1)

    rgb_crop = rgb[cy0:cy1, cx0:cx1]
    alfa_crop = alfa_u8[cy0:cy1, cx0:cx1]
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
    maks_bok: int | None = None
    webp_dane = zakoduj_teksture_webp(rgba_tekstura, jakosc_webp, maks_bok)
    limit_bajtow = limit_kb * 1024

    if len(webp_dane) > int(limit_bajtow * 0.45) and max(rgb_crop.shape[:2]) > 1024:
        maks_bok = 1024
        webp_dane = zakoduj_teksture_webp(rgba_tekstura, jakosc_webp, maks_bok)

    maska_siatki = bin_crop | (alfa_crop > 0)
    aktualny_s = krok_s

    glb_dane = b""
    trojkaty = 0
    komorek_na_dlugosc = cel_nx
    for _ in range(4):
        pozycje, normalne, uv, indeksy, komorek_na_dlugosc = zbuduj_siatke_ryby(
            h_mapa=h_mapa,
            maska_aktywna=maska_siatki,
            cx=cx_lokalny,
            cy=cy_lokalny,
            dlugosc_px=dlugosc_px,
            krok_s=aktualny_s,
        )
        glb_dane = spakuj_glb(slug, pozycje, normalne, uv, indeksy, webp_dane)
        trojkaty = int(len(indeksy) // 3)
        if len(glb_dane) <= limit_bajtow:
            break

        if jakosc_webp > 82 and len(webp_dane) > 30_000:
            jakosc_webp = 82
            webp_dane = zakoduj_teksture_webp(rgba_tekstura, jakosc_webp, maks_bok)
            glb_dane = spakuj_glb(slug, pozycje, normalne, uv, indeksy, webp_dane)
            if len(glb_dane) <= limit_bajtow:
                break

        bajty_siatki = max(1, len(glb_dane) - len(webp_dane))
        budzet_siatki = max(16_384, limit_bajtow - len(webp_dane) - 2048)
        wspolczynnik = math.sqrt(bajty_siatki / float(budzet_siatki)) * 1.04
        aktualny_s *= max(1.05, wspolczynnik)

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
            wynik = zbuduj_jedna_rybe(katalog, wpis, args.limit_kb)
            zbudowane.append(wynik)
            znak = "OK" if wynik["w_limicie"] else f">{args.limit_kb} KB"
            print(
                f"[{idx}/{len(wpisy)}] {wynik['id']}.glb — {wynik['rozmiar_kb']} KB "
                f"(tekstura {wynik['tekstura_kb']} KB, {wynik['komorki_dlugosc']} kom./dł., "
                f"{wynik['trojkaty']} trójk.) [{znak}]"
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

    print(f"Zbudowano {len(zbudowane)} modeli GLB. Manifest szkicowy: {katalog / 'manifest-szkic.json'}")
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

    serwer = ThreadingHTTPServer(("127.0.0.1", args.port), HandlerPodgladu)
    adres = f"http://127.0.0.1:{args.port}/"
    print(f"Podgląd 3D uruchomiony pod adresem: {adres}")
    print(f"Widok zrzutu porównawczego: {adres}?zrzut=1")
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
    p_wytnij.add_argument("zdjecia", nargs="+", help="Ścieżki do zdjęć, katalogów lub wzorce glob.")
    p_wytnij.add_argument(
        "--katalog",
        default=str(DOMYSLNY_KATALOG_ROBOCZY),
        help=f"Katalog roboczy (domyślnie: {DOMYSLNY_KATALOG_ROBOCZY}).",
    )
    p_wytnij.add_argument(
        "--model",
        default=DOMYSLNY_MODEL_WYCINANIA,
        help=f"Nazwa sesji rembg (domyślnie: {DOMYSLNY_MODEL_WYCINANIA}).",
    )
    p_wytnij.set_defaults(funkcja=cmd_wytnij)

    p_przeglad = sub.add_parser("przeglad", help="Uruchamia lokalną stronę ręcznego przeglądu i decyzji.")
    p_przeglad.add_argument(
        "--katalog",
        default=str(DOMYSLNY_KATALOG_ROBOCZY),
        help=f"Katalog roboczy (domyślnie: {DOMYSLNY_KATALOG_ROBOCZY}).",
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
        "--limit-kb",
        type=int,
        default=DOMYSLNY_LIMIT_KB,
        help=f"Docelowy limit rozmiaru pliku GLB w KB (domyślnie: {DOMYSLNY_LIMIT_KB}).",
    )
    p_zbuduj.set_defaults(funkcja=cmd_zbuduj)

    p_podglad = sub.add_parser("podglad", help="Uruchamia lokalny podgląd 3D (Three.js) zatwierdzonych ryb.")
    p_podglad.add_argument(
        "--katalog",
        default=str(DOMYSLNY_KATALOG_ROBOCZY),
        help=f"Katalog roboczy (domyślnie: {DOMYSLNY_KATALOG_ROBOCZY}).",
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
