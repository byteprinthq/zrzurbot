#!/usr/bin/env bash
# run.sh <panel container>: the unit tests, then everything on a test panel with the extension installed, against a pretended Zrzur inside that container.
# It starts and stops the server with the short id 7884b7d9 there. Never point it at a panel people use.
set -e; cd "$(dirname "$0")"; export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'; box=${1:?which container}
docker exec "$box" sh -c 'rm -rf /tmp/zbot-tests && mkdir -p /tmp/zbot-tests'
tar -cf - ./*.php | docker exec -i "$box" tar -C /tmp/zbot-tests -xf -
# The short ids of "Survival" and "Lobby" differ from panel to panel.
ids=$(docker exec "$box" php -r 'require "/app/vendor/autoload.php"; $app=require "/app/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); foreach (["Survival","Lobby"] as $n) echo Pterodactyl\Models\Server::where("name",$n)->value("uuidShort"), " "; echo Pterodactyl\Models\Server::where("name","Survival")->first()->allocation->port;')
read -r one two port <<< "$ids"
docker exec "$box" sed -i "s/7884b7d9/$one/g; s/c95c0d3a/$two/g" /tmp/zbot-tests/run.php
docker exec "$box" php /tmp/zbot-tests/units.php
docker exec -d -e PHP_CLI_SERVER_WORKERS=4 "$box" sh -c 'echo $$ > /tmp/zbot-tests/pid; exec php -S 127.0.0.1:9177 /tmp/zbot-tests/zrzur.php >/tmp/zbot-tests/api.log 2>&1'
docker exec -d "$box" sh -c 'echo $$ > /tmp/zbot-tests/pid2; exec php /tmp/zbot-tests/minecraft.php '"$port"''
sleep 1; code=0
# A refusal, or Zrzur being down, must never be written down as the extension being broken (RULES-FOR-AGENTS).
broken='cat /app/storage/logs/laravel-*.log 2>/dev/null | grep -c "Failed to load .zrzurbot" || true'
before=$(docker exec "$box" sh -c "$broken")
docker exec "$box" php /tmp/zbot-tests/run.php || code=$?
docker exec "$box" php /tmp/zbot-tests/events.php || code=$?
docker exec "$box" php /tmp/zbot-tests/hand.php || code=$?
new=$(($(docker exec "$box" sh -c "$broken") - before))
if [ "$new" -ne 0 ]; then echo "WRONG the log says $new times that the extension failed to load"; code=1; else echo 'the log: no "Failed to load" from these tests'; fi
docker exec "$box" sh -c 'kill $(cat /tmp/zbot-tests/pid /tmp/zbot-tests/pid2); rm -rf /tmp/zbot-tests'
exit $code
