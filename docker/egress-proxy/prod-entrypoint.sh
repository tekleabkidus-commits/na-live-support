#!/bin/sh
# Two jobs from one small image (ADR 0024):
#   proxy  the allowlisted way out to the internet
#   mail   a pipe for SMTP, which cannot use an HTTP proxy by itself. The app connects to
#          the real mail server's NAME, Docker points that name at this container, and the
#          bytes go through the proxy. TLS stays end to end between the app and the mail
#          server; this pipe sees only encrypted traffic.
set -eu

case "${MAIL_HOST:-}" in
	''|*[!A-Za-z0-9.-]*) echo "MAIL_HOST must be a plain host name" >&2; exit 78 ;;
esac

case "${1:-}" in
	proxy)
		cp /etc/tinyproxy/filter /tmp/allowlist
		printf '^%s$\n' "$(printf '%s' "$MAIL_HOST" | sed 's/\./\\./g')" >> /tmp/allowlist
		exec tinyproxy -d -c /etc/tinyproxy/tinyproxy.conf
		;;
	mail)
		case "${MAIL_PORT:-}" in
			465|587) ;;
			*) echo "MAIL_PORT must be 465 or 587" >&2; exit 78 ;;
		esac
		exec socat "TCP-LISTEN:${MAIL_PORT},fork,reuseaddr" "PROXY:egress-proxy:${MAIL_HOST}:${MAIL_PORT},proxyport=8888"
		;;
	*)
		echo "usage: proxy | mail" >&2
		exit 64
		;;
esac
