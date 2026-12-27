#!/bin/sh
# Production start-up guard (Doc 18 FR-14, ADR 0024). Every container made from the
# production image passes through here before any PHP runs.
#
# It refuses to start with a missing secret, a short secret, or one of the fixed local
# passwords that are published in this repository. The list of published values is not
# copied here: it is READ from .env.example, so it cannot fall out of date.
#
# Prints variable NAMES, never values.
set -eu

refuse() {
	echo "REFUSING TO START: $1" >&2
	exit 78
}

value_of() { eval "printf '%s' \"\${$1:-}\""; }
published_value_of() { sed -n "s/^$1=//p" /app/.env.example | head -n 1 | tr -d '"'; }

[ "${APP_ENV:-}" = "production" ] || refuse "APP_ENV must be 'production'. In any other mode the AI refuses real customer messages."
[ "${APP_DEBUG:-}" = "false" ] || refuse "APP_DEBUG must be 'false'. Debug pages show secrets to visitors."

case "${APP_URL:-}" in
	https://localhost*) refuse "APP_URL is still the local address." ;;
	https://?*) ;;
	*) refuse "APP_URL must start with https://." ;;
esac

case "${APP_KEY:-}" in
	base64:????????????????????????????????????????????) ;;
	*) refuse "APP_KEY is missing or not a 256-bit key." ;;
esac

required="DB_PASSWORD DB_PLATFORM_PASSWORD REDIS_VOLATILE_PASSWORD REDIS_DURABLE_PASSWORD REVERB_APP_KEY REVERB_APP_SECRET MEILISEARCH_KEY AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY"
# Only the migrate and scheduler containers receive the schema owner's password.
[ -z "${DB_MIGRATOR_PASSWORD+set}" ] || required="$required DB_MIGRATOR_PASSWORD"

for name in $required; do
	value=$(value_of "$name")
	[ -n "$value" ] || refuse "$name is not set."
	[ "$value" != "$(published_value_of "$name")" ] || refuse "$name is the published local password."
	case "$value" in
		*local*) refuse "$name looks like a local password." ;;
	esac
	[ "${#value}" -ge 16 ] || refuse "$name is too short (at least 16 characters)."
done

for name in TELEGRAM_API_BASE ADDIS_AI_BASE_URL AI_EMBEDDINGS_BASE_URL MAIL_HOST; do
	case "$(value_of "$name")" in
		*mock*|*mailpit*) refuse "$name points to a test double." ;;
	esac
done

exec "$@"
