#!/bin/bash
# First start of an empty PRODUCTION database (ADR 0024).
#
# The roles and grants are NOT copied: this runs docker/postgres/init/01-roles.sql, the
# same file local and CI use, with the three published passwords replaced. Parity (Doc 01
# SEC-01) with one source, and it stops if any published password would survive.
set -euo pipefail

sql=$(sed \
	-e "s/'app_local_password'/'${DB_APP_PASSWORD}'/" \
	-e "s/'migrator_local_password'/'${DB_MIGRATOR_PASSWORD}'/" \
	-e "s/'platform_admin_local_password'/'${DB_PLATFORM_PASSWORD}'/" \
	/na-init/01-roles.sql)

if grep -v '^--' <<<"$sql" | grep -q '_local_password'; then
	echo "REFUSING: 01-roles.sql still contains a published password after replacement." >&2
	exit 1
fi

psql -v ON_ERROR_STOP=1 -q -U "$POSTGRES_USER" -d postgres <<<"$sql"
psql -v ON_ERROR_STOP=1 -q -U "$POSTGRES_USER" -d postgres -f /na-init/02-extensions.sql
# The shared file also creates the test runner's database. Production has no use for it.
psql -v ON_ERROR_STOP=1 -q -U "$POSTGRES_USER" -d postgres -c 'DROP DATABASE na_live_support_test'
