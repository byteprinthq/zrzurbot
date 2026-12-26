#!/usr/bin/env bash
# life.sh <panel container> <package> [older package]: installed on a panel that never had it, over an older version, and removed without leftovers.
# Needs byp beside Docker. It takes Zrzur Bot and everything it stored off that panel, so only on a test panel of your own.
set -e; box=${1:?which container}; new=$(realpath "${2:?which package}"); old=${3:+$(realpath "$3")}; good=0; bad=0; export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'
byp_() { BYP_PANEL=docker:$box timeout 600 byp "$@" --yes 2>&1 || true; }
ask() { docker exec -u nginx -i "$box" php -r 'require "/app/vendor/autoload.php"; $app=require "/app/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); use Illuminate\Support\Facades\DB; '"$1"; }
is() { if [ "$2" = "$3" ]; then good=$((good + 1)); else bad=$((bad + 1)); echo "WRONG $1: expected \"$3\", got \"$2\""; fi; }
tables='echo implode(" ", array_values(array_filter(array_map(fn ($t) => $t["name"], Illuminate\Support\Facades\Schema::getTables()), fn ($n) => str_contains($n, "zrzurbot"))));'
rows='echo DB::table("migrations")->where("migration", "like", "%zrzurbot%")->count(), " ", DB::table("extension_settings")->where("extension", "zrzurbot")->count();'
files="ls -d /app/extensions/zrzurbot /app/public/assets/extensions/zrzurbot 2>/dev/null | wc -l"
nothing() { is "$1: no table" "$(ask "$tables")" ''; is "$1: no step, no setting" "$(ask "$rows")" '0 0'; is "$1: no file" "$(docker exec "$box" sh -c "$files")" 0; is "$1: nothing left in the storage" "$(docker exec "$box" sh -c 'ls /app/storage/framework | grep -c zrzurbot || true')" 0; }
there() {
    is "$1: version" "$(docker exec "$box" php -r 'echo json_decode(file_get_contents("/app/extensions/zrzurbot/extension.json"))->version;')" "$2"
    is "$1: every step of the database ran" "$(ask 'echo DB::table("migrations")->where("migration", "like", "%zrzurbot%")->count();')" "$(docker exec "$box" sh -c 'ls /app/extensions/zrzurbot/database/migrations | wc -l')"
    is "$1: its page answers" "$(ask '$u=Pterodactyl\Models\User::where("root_admin",true)->first(); $k=$app->make(Illuminate\Contracts\Http\Kernel::class); $r=Illuminate\Http\Request::create("/api/admin/extensions/zrzurbot/state","GET",[],[],[],["HTTP_ACCEPT"=>"application/json"]); $r->setUserResolver(fn()=>$u); Illuminate\Support\Facades\Auth::login($u); echo $k->handle($r)->getStatusCode();')" 200
}
number() { basename "$1" .byp | sed 's/^zrzurbot-//'; }
byp_ remove zrzurbot > /dev/null; nothing 'before'
said=$(byp_ install "$new" --new-source --wait); there 'on a new panel' "$(number "$new")"
byp_ remove zrzurbot > /dev/null; nothing 'removed'
if [ -n "$old" ]; then
    byp_ install "$old" --new-source --wait > /dev/null; there 'the older one' "$(number "$old")"
    ask '$u=Pterodactyl\Models\User::where("root_admin",true)->first(); $s=new Pterodactyl\Services\Extensions\ExtensionSettings("zrzurbot"); $s->set("shown_name","Kept"); DB::table("zrzurbot_links")->insert(["user_id"=>$u->id,"zrzur_id"=>"01PERS0N0000000000000000ZZ","name"=>"kept","created_at"=>now(),"updated_at"=>now()]);'
    said=$(byp_ install "$new" --new-source --wait); there 'over the older one' "$(number "$new")"
    is 'over the older one: what was set stays' "$(ask 'echo (new Pterodactyl\Services\Extensions\ExtensionSettings("zrzurbot"))->get("shown_name"), " ", DB::table("zrzurbot_links")->where("zrzur_id","01PERS0N0000000000000000ZZ")->count();')" 'Kept 1'
    byp_ remove zrzurbot > /dev/null; nothing 'removed again'
fi
byp_ install "$new" --new-source --wait > /dev/null; there 'put back' "$(number "$new")"
[ $bad = 0 ] || echo "$said" | grep -vE '^ *$|█|▓' | tail -8
echo "$good fine, $bad wrong."; [ $bad = 0 ]
