#!/usr/bin/env bash
# The connection to Zrzur, against a pretended gateway: tests/socket.sh <container> listen.php|many.php [args]. The extension must be installed there.
# PHP runs as the panel's own user: as root it would make log files the panel cannot write to.
set -e; cd "$(dirname "$0")"; export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'; box=${1:?which container}; shift
docker exec "$box" sh -c 'rm -rf /tmp/zbot-tests /tmp/zbot-zrzur.json && mkdir -m 777 /tmp/zbot-tests'
end() { docker exec "$box" sh -c 'head -5 /tmp/zbot-tests/ws.log; kill $(cat /tmp/zbot-tests/pid /tmp/zbot-tests/pid2 /tmp/zbot-tests/pid3) 2>/dev/null; rm -rf /tmp/zbot-tests' || true; }
trap end EXIT; trap 'exit 129' HUP INT TERM
tar -cf - ./*.php | docker exec -i "$box" tar -C /tmp/zbot-tests -xf -
docker exec -u nginx -d -e PHP_CLI_SERVER_WORKERS=16 "$box" sh -c 'echo $$ > /tmp/zbot-tests/pid; exec timeout 5400 php -S 127.0.0.1:9177 /tmp/zbot-tests/zrzur.php >/tmp/zbot-tests/api.log 2>&1'
docker exec -u nginx -d "$box" sh -c 'echo $$ > /tmp/zbot-tests/pid2; exec timeout 5400 php /tmp/zbot-tests/socket.php 9178 /tmp/zbot-tests >/tmp/zbot-tests/ws.log 2>&1'
sleep 1; code=0; t=$1; shift
docker exec -u nginx "$box" sh -c 'echo $$ > /tmp/zbot-tests/pid3; exec timeout "$0" php "$@"' "${LIMIT:-900}" "/tmp/zbot-tests/$t" "$@" || code=$?
exit $code
