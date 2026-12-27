#!/usr/bin/env bash
# TEST ONLY: make a throw-away root certificate and what the test needs to trust it.
# Usage: make-ca.sh FOLDER MAIL_HOST
set -euo pipefail
dir=$1 mail=$2
mkdir -p "$dir"
cd "$dir"
openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 365 -subj '/CN=Na Live Support TEST ROOT' \
	-addext 'basicConstraints=critical,CA:true' -addext 'keyUsage=critical,keyCertSign,cRLSign' \
	-keyout root.key -out root.crt 2>/dev/null
openssl req -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -subj "/CN=$mail" -keyout mail.key -out mail.csr 2>/dev/null
openssl x509 -req -in mail.csr -CA root.crt -CAkey root.key -days 90 -extfile <(printf 'subjectAltName=DNS:%s' "$mail") -out mail.crt 2>/dev/null
# System roots plus the test root: real sites (Telegram) must still be checked properly.
cat "${SSL_CERT_FILE:-/etc/ssl/certs/ca-certificates.crt}" root.crt >bundle.crt
printf 'curl.cainfo=/test-ca/bundle.crt\nopenssl.cafile=/test-ca/bundle.crt\n' >trust.ini
# The mounted files are read by other users inside the containers. Throw-away keys only.
chmod 755 .
chmod 644 ./*
