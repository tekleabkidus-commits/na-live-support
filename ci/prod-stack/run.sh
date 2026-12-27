#!/usr/bin/env bash
# Doc 18 / ADR 0024 — the production stack, proven from an empty machine:
#   install → use → break-in checks → backup → restore into an empty database → update →
#   a broken update that must go back by itself → total loss → restore on a "new server".
#
# It drives the owner's own command (docker/prod/na), not a copy of what it does. The only
# additions are in compose.test.yaml. Needs root, Docker, Node and Playwright's Chromium.
# Commit first: the "server" is a clone of HEAD.
#
# PROOF_DIR     an empty folder to work in (default: a new temporary one)
# NO_INTERNET=1 this machine's containers have no internet: skip, and say so, the one
#               check that needs it. Never set in CI.
set -euo pipefail

here=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
source_repo=$(cd "$here/../.." && pwd)
work=${PROOF_DIR:-$(mktemp -d)}
export APP_DOMAIN=support.prod-test.example MEDIA_DOMAIN=media.support.prod-test.example MAIL_HOST=smtp.prod-test.example
PROOF_PASSWORD=$(openssl rand -hex 16)
export PROOF_PASSWORD

use_server() { # a "server" is one set of folders
	server=$work/$1/repo
	export NA_ETC=$work/$1/etc NA_LIB=$work/$1/lib NA_VAULT=$work/$1/vault
	mkdir -p "$work/$1"
	git clone -q --branch main "$work/origin.git" "$server"
}
export NA_TEST_SERVER=1 NA_COMPOSE_EXTRA=$here/compose.test.yaml
OFFSITE_IMAGE=dappros/minio@sha256:a1a8bd4ac40ad7881a245bab97323e18f971e4d4cba2c2007ec1bedd21cbaba2
passed=0 failed=()

title() { printf '\n\033[1m######## %s  [%s s]\033[0m\n' "$*" "$SECONDS"; }
ok()    { passed=$((passed + 1)); printf '\033[32mPROVEN\033[0m  %s\n' "$*"; }
# One run reports every failed check; any one of them fails the run at the end.
bad()   { failed+=("$*"); printf '\033[31mFAILED\033[0m  %s\n' "$*" >&2; }
same()  { if [ "$2" = "$3" ]; then ok "$1: ${3:-none}"; else bad "$1: expected '$2', got '$3'"; fi; }
na()    { "$server/docker/prod/na" "$@"; }

# Compose with exactly the files and settings `na` uses.
stack() {
	env -i PATH="$PATH" HOME="${HOME:-/root}" RELEASE="$(cat "$NA_LIB/current" 2>/dev/null || echo none)" \
		docker compose -p na-live-support-prod --env-file "$NA_ETC/settings.env" --env-file "$NA_ETC/secrets.env" \
		-f "$server/docker/compose.prod.yaml" -f "$NA_COMPOSE_EXTRA" "$@"
}
secret() { sed -n "s/^$1='\(.*\)'\$/\1/p" "$NA_ETC/secrets.env"; }

# The visitor: this machine, straight to 127.0.0.1, certificate CHECKED.
visit() {
	curl -sS --max-time 20 --noproxy '*' --resolve "$APP_DOMAIN:443:127.0.0.1" --resolve "$APP_DOMAIN:80:127.0.0.1" \
		--resolve "$MEDIA_DOMAIN:443:127.0.0.1" "$@"
}
status() { visit -o /dev/null -w '%{http_code}' "$@"; }

on_exit() {
	local code=$?
	if [ "$code" != 0 ]; then
		title "FAILED — what the programs said"
		stack ps -a || true
		stack logs --tail=40 2>&1 | cut -c1-600 || true
	fi
	docker rm -f na-proof-offsite >/dev/null 2>&1 || true
	stack down -v --timeout 5 >/dev/null 2>&1 || true
	exit "$code"
}

# ─────────────────────────────────────────────────────────────────────────────
title "Preparing a test certificate authority, off-server storage and a 'server'"
export TEST_CA_DIR=$work/ca
"$here/make-ca.sh" "$TEST_CA_DIR" "$MAIL_HOST"
export SSL_CERT_FILE=$TEST_CA_DIR/bundle.crt CURL_CA_BUNDLE=$TEST_CA_DIR/bundle.crt
git clone -q --bare "$source_repo" "$work/origin.git"
git -C "$work/origin.git" update-ref refs/heads/main "$(git -C "$source_repo" rev-parse HEAD)"
use_server first
trap on_exit EXIT
docker run -d --name na-proof-offsite -p 127.0.0.1:19000:9000 -e MINIO_ROOT_USER=fixtureoffsite \
	-e MINIO_ROOT_PASSWORD=fixtureoffsitesecret "$OFFSITE_IMAGE" server /data >/dev/null
for _ in $(seq 30); do
	docker exec na-proof-offsite sh -c 'mc alias set o http://127.0.0.1:9000 fixtureoffsite fixtureoffsitesecret && mc mb --ignore-existing o/fixture-backups' >/dev/null 2>&1 && break
	sleep 1
done
mkdir -p "$NA_ETC"
# The one setting that is not the owner's: where the test files are.
printf "TEST_CA_DIR='%s'\n" "$TEST_CA_DIR" >"$NA_ETC/settings.env"

title "na install — answering its questions as the owner would"
printf '%s\n' "$APP_DOMAIN" "" ops@prod-test.example \
	"$MAIL_HOST" 587 fixture-mail fixture-mail-password support@prod-test.example \
	fixture-ai-key-not-real \
	http://127.0.0.1:19000 fixture-backups fixtureoffsite fixtureoffsitesecret | na install 2>&1 | tee "$work/install.log"
first=$(cat "$NA_LIB/current")
image=na-live-support/app:$first
ok "installed version $first"
same "secret files are readable by root only" "600 600 600" "$(stat -c %a "$NA_ETC/settings.env" "$NA_ETC/secrets.env" "$NA_ETC/backup.key" | xargs)"
printed=()
for key in $(cut -d= -f1 "$NA_ETC/secrets.env"); do
	if grep -qF -- "$(secret "$key")" "$work/install.log"; then printed+=("$key"); fi
done
same "secrets printed during the installation" "" "${printed[*]}"

# ─────────────────────────────────────────────────────────────────────────────
title "HTTPS and the front door"
same "https://$APP_DOMAIN/login, certificate checked" 200 "$(status "https://$APP_DOMAIN/login")"
same "http:// is sent to https://" "308 https://$APP_DOMAIN/login" "$(visit -o /dev/null -w '%{http_code} %{redirect_url}' "http://$APP_DOMAIN/login")"
same "a visitor cannot lie about X-Forwarded-Proto" 200 "$(status -H 'X-Forwarded-Proto: http' "https://$APP_DOMAIN/login")"
same "a neighbour container that skips the edge is refused, even claiming https" 426 \
	"$(stack exec -T reverb curl -s -o /dev/null -w '%{http_code}' -H 'X-Forwarded-Proto: https' http://app:8000/login)"
same "the live-update publishing API is hidden from the internet" 404 "$(status "https://$APP_DOMAIN/apps/x/events")"
policy=$(visit -D - -o /dev/null "https://$APP_DOMAIN/login" | tr -d '\r' | grep -i '^content-security-policy:')
if grep -q "connect-src[^;]*wss://$APP_DOMAIN" <<<"$policy" && grep -q "img-src[^;]*https://$MEDIA_DOMAIN" <<<"$policy"; then
	ok "the page policy allows wss://$APP_DOMAIN and https://$MEDIA_DOMAIN"
else bad "page policy: $policy"; fi

title "Using it: company, person, bot, file, email"
link=$(stack exec -T -e PROOF_PASSWORD="$PROOF_PASSWORD" app php <"$here/seed.php" | tail -n 1)
if [[ $link == "https://$MEDIA_DOMAIN/"* ]]; then ok "file links use the media address"; else bad "unexpected file link: $link"; fi
same "a signed file link opens" "fixture file contents" "$(visit "$link")"
same "the same file without the signature" 404 "$(status "${link%%\?*}")"
same "a changed signature" 403 "$(status "$(sed -E 's/(X-Amz-Signature=).{4}/\10000/' <<<"$link")")"
same "email went out with TLS and a login, through the proxy" "Fixture mail" \
	"$(stack exec -T mail-test wget -qO- http://127.0.0.1:8025/api/v1/messages | sed -n 's/.*"Subject":"\([^"]*\)".*/\1/p')"

title "A real browser"
PUSH_COMMAND="$(declare -f stack); $(declare -p server NA_LIB NA_ETC NA_COMPOSE_EXTRA); stack exec -T app php <'$here/push.php'" \
	REVERB_KEY="$(secret REVERB_APP_KEY)" node "$here/browser.mjs" \
	&& ok "login page, live updates and sign-in work in a browser" || bad "the browser"

# ─────────────────────────────────────────────────────────────────────────────
title "What the internet can reach"
same "ports in the production file" "80 443" "$(env -i PATH="$PATH" RELEASE=x docker compose --env-file "$NA_ETC/settings.env" --env-file "$NA_ETC/secrets.env" \
	-f "$server/docker/compose.prod.yaml" config --format json | node -e '
		const c = JSON.parse(require("fs").readFileSync(0));
		console.log(Object.values(c.services).flatMap((s) => (s.ports ?? []).map((p) => p.published)).sort((a, b) => a - b).join(" "))')"
same "ports the running stack opened on this machine" "80 443" \
	"$(docker ps --filter label=com.docker.compose.project=na-live-support-prod --format '{{.Ports}}' | tr ',' '\n' | sed -n 's/.*:\([0-9]*\)->.*/\1/p' | sort -un | xargs)"
open=()
for port in 5432 6379 6380 7700 9000 8080 8000 3310 8888; do
	if (exec 3<>"/dev/tcp/127.0.0.1/$port") 2>/dev/null; then open+=("$port"); fi
done
same "open PostgreSQL, Redis, search, storage, Reverb, app, scanner or proxy ports" "" "${open[*]}"

title "What the platform can reach"
through_proxy() { stack exec -T app curl -s -o /dev/null --max-time 15 -w '%{http_connect}' -x http://egress-proxy:8888 "$1" || true; }
same "a host that is not on the list" 403 "$(through_proxy https://example.com/)"
same "a mock host" 403 "$(through_proxy https://telegram-mock/)"
if [ -n "${NO_INTERNET:-}" ]; then
	echo "NOT CHECKED  Telegram through the proxy: containers on this machine have no internet"
else
	same "Telegram, through the proxy" 200 "$(through_proxy https://api.telegram.org/)"
	if stack exec -T app curl -s -o /dev/null --max-time 5 https://1.1.1.1/; then bad "the app reached the internet without the proxy"
	elif stack exec -T postgres timeout 5 bash -c 'exec 3<>/dev/tcp/1.1.1.1/443' 2>/dev/null; then bad "the database reached the internet"
	else ok "without the proxy there is no way out, for the app and for the database"; fi
fi

# ─────────────────────────────────────────────────────────────────────────────
title "The production image"
inside() { docker run --rm --entrypoint sh "$image" -c "$1"; }
same "runs as" www-data "$(inside 'id -un')"
same "development packages" "" "$(docker run --rm -i --entrypoint php "$image" <<'PHP'
<?php
$installed = json_decode((string) file_get_contents('/app/vendor/composer/installed.json'), true);
echo implode(' ', array_filter($installed['dev-package-names'], fn (string $p): bool => is_dir("/app/vendor/$p")));
PHP
)"
same "private keys built in" "" "$(docker run --rm --user root --entrypoint sh "$image" -c 'grep -rlE --include="*.key" --include="*.pem" --include="*.crt" "BEGIN [A-Z ]*PRIVATE KEY" /app /etc /data /config /usr/local 2>/dev/null || true')"
same "tests, docs, mocks, .env or git history" "" \
	"$(inside 'ls -d /app/tests /app/docs /app/.git /app/.env /app/docker/mocks /app/docker/harness /app/sidecars /app/docker/app/generate-dev-certs.sh 2>/dev/null || true')"

title "It refuses the published local passwords"
refuses() { # refuses "what" NAME=value…
	local what=$1 out code=0 args=() pair
	shift
	for pair in "$@"; do args+=(-e "$pair"); done
	out=$(docker run --rm --env-file "$work/good.env" "${args[@]}" "$image" php -r 'echo "STARTED";' 2>&1) || code=$?
	if [ "$code" = 78 ] && [[ $out == *"REFUSING TO START"* ]]; then ok "$what → ${out##*TO START: }"; else bad "$what: exit $code, $out"; fi
}
(umask 077; stack run --rm -T --no-deps app env 2>/dev/null \
	| grep -E '^(APP_|DB_|REDIS_|REVERB_|MEILISEARCH_|AWS_|TELEGRAM_|ADDIS_|AI_|MAIL_)' >"$work/good.env")
same "control: with this server's own values it starts" STARTED "$(docker run --rm --env-file "$work/good.env" "$image" php -r 'echo "STARTED";')"
published=$(grep -E '^(DB_PASSWORD|DB_PLATFORM_PASSWORD|DB_MIGRATOR_PASSWORD|REDIS_VOLATILE_PASSWORD|REDIS_DURABLE_PASSWORD|REVERB_APP_SECRET|MEILISEARCH_KEY|AWS_SECRET_ACCESS_KEY)=' "$server/.env.example")
same "published passwords to try" 8 "$(wc -l <<<"$published")"
while IFS='=' read -r name value; do
	refuses "$name from .env.example" "$name=$value"
done <<<"$published"
refuses "no APP_KEY" APP_KEY=
refuses "APP_ENV=local" APP_ENV=local
refuses "APP_DEBUG=true" APP_DEBUG=true
code=0
out=$(docker run --rm -v "$server/docker/postgres/prod:/na-prod:ro" -e POSTGRES_PASSWORD="$(openssl rand -hex 32)" \
	-e DB_APP_PASSWORD=app_local_password -e DB_MIGRATOR_PASSWORD="$(openssl rand -hex 32)" -e DB_PLATFORM_PASSWORD="$(openssl rand -hex 32)" \
	--entrypoint /na-prod/entrypoint.sh "$(docker inspect -f '{{.Image}}' "$(stack ps -q postgres)")" postgres 2>&1) || code=$?
if [ "$code" = 78 ]; then ok "PostgreSQL with a published password → ${out##*TO START: }"; else bad "PostgreSQL started: exit $code, $out"; fi
opens() { stack exec -T -e PGPASSWORD="$2" app php -r 'new PDO("pgsql:host=postgres;dbname=na_live_support", $argv[1], getenv("PGPASSWORD"));' "$1" >/dev/null 2>&1; }
if opens app "$(secret DB_PASSWORD)"; then ok "control: the real password opens the live database"; else bad "control: the real password does not open it"; fi
accepted=()
for role in app migrator platform_admin; do
	if opens "$role" "${role}_local_password"; then accepted+=("$role"); fi
done
same "roles whose published password opens the live database" "" "${accepted[*]}"

# ─────────────────────────────────────────────────────────────────────────────
title "Backup, then restore into an empty database"
na backup
if grep -rqF -e FAKECRED -e 'fixture file contents' -e agent@fixture.example "$NA_VAULT"; then bad "the backup is readable without its key"
else ok "the backup on disk is encrypted"; fi
na restore-test 2>&1 | tee "$work/restore-test.log" || bad "na restore-test"
says() { if grep -q "$2" "$1"; then ok "$3"; else bad "$3"; fi; }
says "$work/restore-test.log" 'copy from the off-server storage' "the restore test used the off-server copy"
says "$work/restore-test.log" 'empty database: 0 tables' "it started from an empty database"
says "$work/restore-test.log" 'every count matches the backup' "every table's row count matches"
says "$work/restore-test.log" 'telegram bot tokens: 1 of 1 readable' "the bot token is readable"
code=0
out=$(stack run --rm -T --no-deps -e APP_KEY="base64:$(openssl rand -base64 32)" migrate php artisan ops:verify-secrets 2>/dev/null) || code=$?
if [ "$code" != 0 ] && grep -q 'telegram bot tokens: 0 of 1 readable' <<<"$out"; then
	ok "control: with a different APP_KEY the token is NOT readable, and the check says so"
else bad "the wrong APP_KEY was not noticed: $out"; fi

title "na doctor"
tail -c 7 "$NA_ETC/backup.key" | na show-backup-key >/dev/null
na doctor 2>&1 | tee "$work/doctor.log" || true
# Exactly these may fail: the two processes that are not in this version yet, and Telegram
# rejecting a bot that does not exist.
expected=("telegram @fixture_bot")
grep -q '^  lanes:' "$server/docker/compose.prod.yaml" || expected+=(lanes)
grep -q "'broadcasts' =>" "$server/config/horizon.php" || expected+=("live updates")
same "the only failing checks" "$(printf '%s\n' "${expected[@]}" | sort | paste -sd,)" \
	"$(sed 's/\x1b\[[0-9;]*m//g' "$work/doctor.log" | sed -n 's/^  \[FAIL\] \(.\{24\}\).*/\1/p' | sed 's/ *$//' | sort | paste -sd,)"
if stack logs scheduler 2>&1 | grep -E ' FAIL|"level_name":"(ERROR|CRITICAL)"' | cut -c1-500 | sort -u | grep .; then bad "a scheduled task failed (above)"
else ok "no scheduled task failed"; fi

# ─────────────────────────────────────────────────────────────────────────────
title "na update"
change() { # change "message" — a new version arrives on main
	git -C "$work/next" add -A
	git -C "$work/next" -c user.name=fixture -c user.email=fixture@fixture.example -c commit.gpgsign=false commit -qm "$1"
	git -C "$work/next" push -q origin HEAD:main
}
git clone -q --branch main "$work/origin.git" "$work/next"
echo '{{-- fixture change --}}' >>"$work/next/resources/views/app.blade.php"
change "test: a harmless new version"
na update 2>&1 | tee "$work/update.log" | tail -n 60
second=$(cat "$NA_LIB/current")
if [ "$second" != "$first" ]; then ok "updated from $first to $second"; else bad "still on $first"; fi
at() { grep -n -m1 "$1" "$work/update.log" | cut -d: -f1; }
if [ "$(at '==> Backup')" -lt "$(at 'Updating the database structure')" ]; then ok "the backup came before the database change"; else bad "order of backup and migration"; fi
same "login page after the update" 200 "$(status "https://$APP_DOMAIN/login")"

title "A new version that cannot serve must not take the platform down"
echo 'fixture: this web server file is broken' >>"$work/next/docker/app/Caddyfile.prod"
change "test: a version that cannot serve"
if na update >"$work/broken.log" 2>&1; then bad "the broken version was accepted"; else ok "the broken version was refused"; fi
tail -n 5 "$work/broken.log"
says "$work/broken.log" "Going back to $second" "it went back by itself"
same "version after the refused update" "$second" "$(cat "$NA_LIB/current")"
same "login page after the refused update" 200 "$(status "https://$APP_DOMAIN/login")"

title "na rollback"
na rollback 2>&1 | tail -n 4
same "version after rollback" "$first" "$(cat "$NA_LIB/current")"
same "login page after rollback" 200 "$(status "https://$APP_DOMAIN/login")"

# ─────────────────────────────────────────────────────────────────────────────
title "Total loss: only the off-server copy and the backup key remain"
key=$(cat "$NA_ETC/backup.key")
stack down -v --timeout 10 >/dev/null 2>&1
use_server second
git -C "$server" checkout -q --detach "$first"
printf '%s\n' "$key" http://127.0.0.1:19000 fixture-backups fixtureoffsite fixtureoffsitesecret RESTORE \
	| na restore 2>&1 | tee "$work/restore.log" | tail -n 80
says "$work/restore.log" 'telegram bot tokens: 1 of 1 readable' "the bot token is readable on the new server"
same "login page on the new server" 200 "$(status "https://$APP_DOMAIN/login")"
same "the company is back" "Fixture Production Proof" "$(stack exec -T postgres psql -U postgres -d na_live_support -At -c 'SELECT name FROM tenants')"

if [ ${#failed[@]} -gt 0 ]; then
	title "${#failed[@]} CHECK(S) FAILED, $passed passed"
	printf 'FAILED  %s\n' "${failed[@]}"
	exit 1
fi
title "ALL $passed CHECKS PASSED in $SECONDS seconds"
