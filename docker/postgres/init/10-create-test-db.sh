#!/bin/bash
# ─────────────────────────────────────────────────────────────────
# Crea la base de PRUEBAS al inicializar el contenedor.
#
# §7.1 — Regla de paridad: dev y test comparten contenedor y versión
# de motor (PostgreSQL 18), pero JAMÁS la misma base. Nunca SQLite.
#
# §7.2 — `pest --parallel` clona la base de test en pos_test_1..N,
# por eso el usuario necesita CREATEDB (el superusuario ya lo tiene).
#
# Este script SOLO corre la primera vez, cuando el volumen está vacío.
# Para re-ejecutarlo hay que destruir el volumen: docker compose down -v
# ─────────────────────────────────────────────────────────────────
set -e

TEST_DB="${POSTGRES_TEST_DB:-pos_test}"

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname postgres <<-EOSQL
    CREATE DATABASE "${TEST_DB}";
EOSQL

echo "Base de pruebas '${TEST_DB}' creada."
