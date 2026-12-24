#!/usr/bin/env bash
# share.sh <id>: copy the shared file of Zrzur Bot into ext/<id> as php/Zrzur.php. See CONTRACT.md.
set -e; here=$(cd "$(dirname "$0")" && pwd); id=$1; dir=$here/../$1
[ -n "$id" ] && [ "$id" != zrzurbot ] && [ -f "$dir/extension.json" ] || { echo "usage: share.sh <id of an extension in ext/>"; exit 1; }
ns=$(python -c 'import json,sys;print(next(n for n,d in json.load(open(sys.argv[1],encoding="utf8"))["autoload"].items() if d.rstrip("/")=="php").rstrip("\\"))' "$(cygpath -m "$dir/extension.json" 2>/dev/null || echo "$dir/extension.json")" | tr -d '\r')
f=php/Zrzur.php
[ ! -e "$dir/$f" ] || grep -q 'Copied by ext/zrzurbot/share.sh' "$dir/$f" || { echo "$id/$f is there already and is not ours"; exit 1; }
sed -e "s|__NAMESPACE__|${ns//\\/\\\\}|" -e "s|__ID__|$id|" "$here/share/Zrzur.php" > "$dir/$f"; echo "$id/$f ($ns\\Zrzur)"
