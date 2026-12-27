#!/bin/bash
# Checks the four database passwords BEFORE PostgreSQL creates or opens anything
# (ADR 0024). Checking inside the init script would be too late: a refused init leaves a
# half-made data directory that the next start accepts.
set -eu

for name in POSTGRES_PASSWORD DB_APP_PASSWORD DB_MIGRATOR_PASSWORD DB_PLATFORM_PASSWORD; do
	value="${!name:-}"
	if [[ ! "$value" =~ ^[A-Za-z0-9]{32,}$ ]]; then
		echo "REFUSING TO START: $name must be at least 32 letters and digits (it is missing, short, or a published local password)." >&2
		exit 78
	fi
done

exec docker-entrypoint.sh "$@"
