#!/usr/bin/env bash
# run.sh <panel container>: the unit tests, then everything on a test panel with the extension installed, against a pretended Zrzur inside that container.
# It starts and stops the server with the short id 7884b7d9 there. Never point it at a panel people use.
# PHP runs as the panel's own user: as root it would make log files the panel cannot write to.
set -e; cd "$(dirname "$0")"; export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'; box=${1:?which container}; shift
# A rule with something to the right of :has() makes the browser work out the whole panel again after every change on it: none in the sheet.
awk '{ s = $0; sub(/[{].*/, "{", s); while ((i = index(s, ":has("))) { s = substr(s, i + 5); d = 1; for (n = 1; d && n <= length(s); n++) { c = substr(s, n, 1); d += (c == "(") - (c == ")") } s = substr(s, n)
    if (s !~ /^[ \t\r]*([{,]|$)/) { print "WRONG dear :has, styles.css:" NR; bad = 1 } } } END { exit bad }' ../src/styles.css
# Further words are the test files to run, all of them without.
# run.php:3 is its third part alone. Each file has a limit of its own (LIMIT, seconds), and nothing is left when the caller ends.
files=${*:-units.php routes.php idle.php run.php:1 run.php:2 run.php:3 run.php:4 run.php:5 events.php hand.php more.php bots.php access.php texts.php shop.php noshop.php}; limit=${LIMIT:-900}
docker exec "$box" sh -c 'rm -rf /tmp/zbot-tests /tmp/zbot-zrzur.json && mkdir -m 777 /tmp/zbot-tests'
end() { docker exec "$box" sh -c 'kill $(cat /tmp/zbot-tests/pid /tmp/zbot-tests/pid2 /tmp/zbot-tests/pid3) 2>/dev/null; rm -rf /tmp/zbot-tests'; }
trap end EXIT; trap 'exit 129' HUP INT TERM
tar -cf - ./*.php | docker exec -i "$box" tar -C /tmp/zbot-tests -xf -
# The short ids of "Survival" and "Lobby" differ from panel to panel.
ids=$(docker exec -u nginx "$box" php -r 'require "/app/vendor/autoload.php"; $app=require "/app/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); foreach (["Survival","Lobby"] as $n) echo Pterodactyl\Models\Server::where("name",$n)->value("uuidShort"), " "; echo Pterodactyl\Models\Server::where("name","Survival")->first()->allocation->port;')
read -r one two port <<< "$ids"
docker exec "$box" sed -i "s/7884b7d9/$one/g; s/c95c0d3a/$two/g" /tmp/zbot-tests/run.php
docker exec -u nginx -d -e PHP_CLI_SERVER_WORKERS=16 "$box" sh -c 'echo $$ > /tmp/zbot-tests/pid; exec timeout 5400 php -S 127.0.0.1:9177 /tmp/zbot-tests/zrzur.php >/tmp/zbot-tests/api.log 2>&1'
docker exec -u nginx -d "$box" sh -c 'echo $$ > /tmp/zbot-tests/pid2; exec timeout 5400 php /tmp/zbot-tests/minecraft.php '"$port"''
sleep 1; code=0
# A refusal, or Zrzur being down, must never be written down as the extension being broken (RULES-FOR-AGENTS).
broken='cat /app/storage/logs/laravel-*.log 2>/dev/null | grep -c "Failed to load .zrzurbot" || true'
before=$(docker exec "$box" sh -c "$broken")
for file in $files; do
    said=$(docker exec -u nginx "$box" sh -c 'echo $$ > /tmp/zbot-tests/pid3; exec timeout "$0" php "$@"' "$limit" "/tmp/zbot-tests/${file%%:*}" $([[ $file == *:* ]] && echo "${file#*:}") 2>&1 | tee >(cat >&2)) || true
    # A test that broke off in the middle ends without this line, whatever its exit code says.
    grep -qE '[0-9]+ fine, 0 wrong' <<< "$said" || code=1
    # Neither is it fine when putting things back afterwards fails.
    if grep -qE '^ +at (vendor|/tmp/zbot-tests|/app)/' <<< "$said"; then echo "WRONG $file: something was thrown at the end"; code=1; fi
done
new=$(($(docker exec "$box" sh -c "$broken") - before))
if [ "$new" -ne 0 ]; then echo "WRONG the log says $new times that the extension failed to load"; code=1; else echo 'the log: no "Failed to load" from these tests'; fi
exit $code
