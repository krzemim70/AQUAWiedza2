#!/usr/bin/env bash
set -Eeuo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$APP_DIR"

PHP_BIN="${PHP_BIN:-php}"
COMPOSER_BIN="${COMPOSER_BIN:-composer}"
NPM_BIN="${NPM_BIN:-npm}"
DOWN_RETRY="${DOWN_RETRY:-60}"
DOWN_SECRET="${DEPLOY_DOWN_SECRET:-}"
IN_MAINTENANCE=0

on_error() {
    local exit_code=$?
    echo "[deploy] Błąd wdrożenia (kod: ${exit_code})." >&2
    if [[ "$IN_MAINTENANCE" -eq 1 ]]; then
        echo "[deploy] Aplikacja pozostaje w trybie konserwacji. Po usunięciu przyczyny uruchom ponownie wdrożenie lub wykonaj: ${PHP_BIN} artisan up" >&2
    fi
    exit "$exit_code"
}
trap on_error ERR

if [[ ! -f .env ]]; then
    echo "[deploy] Brak pliku .env w ${APP_DIR}. Utwórz go na podstawie .env.production.example." >&2
    exit 1
fi

echo "[deploy] Włączanie trybu konserwacji..."
DOWN_ARGS=(--render="errors::503" --retry="${DOWN_RETRY}")
if [[ -n "$DOWN_SECRET" ]]; then
    DOWN_ARGS+=(--secret="${DOWN_SECRET}")
fi
"$PHP_BIN" artisan down "${DOWN_ARGS[@]}"
IN_MAINTENANCE=1

echo "[deploy] Instalacja zależności PHP (--no-dev)..."
"$COMPOSER_BIN" install --no-dev --no-interaction --prefer-dist --optimize-autoloader

echo "[deploy] Budowanie zasobów frontendu..."
if [[ -f package-lock.json ]]; then
    "$NPM_BIN" ci --no-audit --no-fund
fi
"$NPM_BIN" run build

echo "[deploy] Uruchamianie migracji bazy danych..."
"$PHP_BIN" artisan migrate --force

echo "[deploy] Tworzenie dowiązania public/storage..."
"$PHP_BIN" artisan storage:link --force

echo "[deploy] Odświeżanie pamięci podręcznej aplikacji..."
"$PHP_BIN" artisan optimize

echo "[deploy] Sygnalizowanie restartu workerów kolejki..."
"$PHP_BIN" artisan queue:restart

echo "[deploy] Wyłączanie trybu konserwacji..."
"$PHP_BIN" artisan up
IN_MAINTENANCE=0

echo "[deploy] Wdrożenie zakończone pomyślnie."
