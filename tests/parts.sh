#!/bin/zsh
# All the tests of OPBackup, in twelve parts that run side by side, each on its own copy of the site.
#   zsh plugins/openplug-backup/tests/parts.sh [folder for the logs]
here="${0:A:h}"
logs="${1:-$(mktemp -d)}"
mkdir -p "$logs"
cd "$here/../../.."
run() { # name, part, only
	PART="$2" ONLY="$3" npm test --silent backup -- --script "$here/$4" > "$logs/$1.log" 2>&1
	echo "$? $1: $(grep -E ' ok, [0-9]+ failed' "$logs/$1.log" || echo 'did not finish')"
}
run page page '' test.mjs &
run safety safety '' part.mjs &
run accidents-1 accidents '1 ,A ,4 ,3 ,5 ,2 ' part.mjs &
run accidents-2 accidents 'T ,6 ,11,7 ,8 ,10,12,13' part.mjs &
run attacks-1 accidents 'B0' part.mjs &
run attacks-2 accidents 'B1' part.mjs &
run attacks-3 accidents 'C' part.mjs &
run around-1 around 'R1,R2,R3' part.mjs &
run around-2 around 'R4,R5,R6,R8' part.mjs &
run again-1 again 'F1,F2,F6' part.mjs &
run again-2 again 'F3,F4,F5' part.mjs &
run again-3 again 'F7,F8' part.mjs &
wait
