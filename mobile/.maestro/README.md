# Przepływy Maestro

Uruchomienie (emulator z klientem deweloperskim `pl.aikwarium.app`):

1. `npx expo start --port 8081` w `mobile/` i poczekaj na pierwszy pakiet (zimny start ok. 40 s).
2. Gdy na emulatorze działa też inna aplikacja z Metro (inny port), `adb reverse tcp:8081 tcp:8081`.
3. `maestro test -e EMAIL=... -e PASSWORD=... .maestro/login.yaml` (analogicznie `guest.yaml`, `tank.yaml`).

Uwagi: start aplikacji po czyszczeniu stanu bywa gubiony na obciążonym emulatorze (czarny ekran), więc `launchApp` jest w `retry`.
