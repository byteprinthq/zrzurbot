#!/usr/bin/env bash
# e2e.sh <panel container> up|phase <name>|down: the pretended Zrzur and its socket stay up while e2e.php runs in phases. About 25 minutes.
# It starts, stops and kills the server "Survival", changes its limits for a moment and puts them back. Never point it at a panel people use.
set -e; cd "$(dirname "$0")"; export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'; box=${1:?which container}
case ${2:?up, phase or down} in
up)
    docker exec "$box" sh -c 'rm -rf /tmp/zbot-e2e && mkdir -p /tmp/zbot-e2e'
    tar -cf - zrzur.php check.php socket.php e2e.php | docker exec -i "$box" tar -C /tmp/zbot-e2e -xf -
    docker exec -d -e PHP_CLI_SERVER_WORKERS=4 "$box" sh -c 'echo $$ > /tmp/zbot-e2e/pid; exec php -S 127.0.0.1:9177 /tmp/zbot-e2e/zrzur.php >/tmp/zbot-e2e/api.log 2>&1'
    docker exec -d "$box" sh -c 'echo $$ > /tmp/zbot-e2e/pid2; exec php /tmp/zbot-e2e/socket.php 9178 /tmp/zbot-e2e >/tmp/zbot-e2e/ws.log 2>&1' ;;
phase)
    docker exec "$box" timeout 2400 php /tmp/zbot-e2e/e2e.php "${3:?}" ;;
down)
    docker exec "$box" sh -c 'kill $(cat /tmp/zbot-e2e/pid /tmp/zbot-e2e/pid2); rm -rf /tmp/zbot-e2e' ;;
esac
