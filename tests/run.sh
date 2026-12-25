#!/usr/bin/env bash
# run.sh <panel container>: the unit tests, then everything on a test panel with the extension installed, against a pretended Zrzur inside that container.
# It starts and stops the server with the short id 7884b7d9 there. Never point it at a panel people use.
set -e; cd "$(dirname "$0")"; export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'; box=${1:?which container}; shift
# Further words are the test files to run, all of them without.
# run.php:3 is its third part alone. Each file has a limit of its own (LIMIT, seconds), and nothing is left when the caller ends.
files=${*:-units.php run.php:1 run.php:2 run.php:3 run.php:4 run.php:5 events.php hand.php more.php}; limit=${LIMIT:-900}
docker exec "$box" sh -c 'rm -rf /tmp/zbot-tests && mkdir -p /tmp/zbot-tests'
end() { docker exec "$box" sh -c 'kill $(cat /tmp/zbot-tests/pid /tmp/zbot-tests/pid2 /tmp/zbot-tests/pid3) 2>/dev/null; rm -rf /tmp/zbot-tests'; }
trap end EXIT; trap 'exit 129' HUP INT TERM
tar -cf - ./*.php | docker exec -i "$box" tar -C /tmp/zbot-tests -xf -
# The short ids of "Survival" and "Lobby" differ from panel to panel.
ids=$(docker exec "$box" php -r 'require "/app/vendor/autoload.php"; $app=require "/app/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); foreach (["Survival","Lobby"] as $n) echo Pterodactyl\Models\Server::where("name",$n)->value("uuidShort"), " "; echo Pterodactyl\Models\Server::where("name","Survival")->first()->allocation->port;')
read -r one two port <<< "$ids"
docker exec "$box" sed -i "s/7884b7d9/$one/g; s/c95c0d3a/$two/g" /tmp/zbot-tests/run.php
docker exec -d -e PHP_CLI_SERVER_WORKERS=16 "$box" sh -c 'echo $$ > /tmp/zbot-tests/pid; exec timeout 5400 php -S 127.0.0.1:9177 /tmp/zbot-tests/zrzur.php >/tmp/zbot-tests/api.log 2>&1'
docker exec -d "$box" sh -c 'echo $$ > /tmp/zbot-tests/pid2; exec timeout 5400 php /tmp/zbot-tests/minecraft.php '"$port"''
sleep 1; code=0
# A refusal, or Zrzur being down, must never be written down as the extension being broken (RULES-FOR-AGENTS).
broken='cat /app/storage/logs/laravel-*.log 2>/dev/null | grep -c "Failed to load .zrzurbot" || true'
before=$(docker exec "$box" sh -c "$broken")
for file in $files; do
    said=$(docker exec "$box" sh -c 'echo $$ > /tmp/zbot-tests/pid3; exec timeout "$0" php "$@"' "$limit" "/tmp/zbot-tests/${file%%:*}" $([[ $file == *:* ]] && echo "${file#*:}") 2>&1 | tee >(cat >&2)) || true
    # A test that broke off in the middle ends without this line, whatever its exit code says.
    grep -qE '[0-9]+ fine, 0 wrong' <<< "$said" || code=1
done
new=$(($(docker exec "$box" sh -c "$broken") - before))
if [ "$new" -ne 0 ]; then echo "WRONG the log says $new times that the extension failed to load"; code=1; else echo 'the log: no "Failed to load" from these tests'; fi
exit $code
