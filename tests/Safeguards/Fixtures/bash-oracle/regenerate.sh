#!/bin/bash
# Regenerates oracle.json, the frozen ground truth of the bash oracle (tests/Safeguards/BashOracleTest.php). Needs Docker and the images php:8.3-cli and
# php:8.3-cli-alpine; run from anywhere, e.g. `bash tests/Safeguards/Fixtures/bash-oracle/regenerate.sh`. On Windows Git Bash, prefix `MSYS_NO_PATHCONV=1`.
# Neither the product nor the test suite runs a shell: only this script does, on a developer's machine.
#
# The shapes are run in three parts at a time (three containers): first bash (twice: `-e` and `-eo pipefail`), the Travis `eval` and dash in php:8.3-cli,
# then busybox ash in an Alpine image with bash added (Dockerfile.ash). The runs files are written to a temporary directory, joined by id, and
# `build.php freeze` writes oracle.json. A shape whose verdict is not the same in five runs is dropped and listed in the fixture.
#
# The scripts are the cores of cores/*.txt (../OracleCores.php): add a template at the end of a family file, or a family at the end of the list, so that
# the ids of the shapes stay. Afterwards update the counts pinned in BashOracleTest by hand. After a change of the code alone, no shell is needed:
#   php -d auto_prepend_file=vendor/autoload.php tests/Safeguards/Fixtures/bash-oracle/build.php refresh tests/Safeguards/Fixtures/bash-oracle/oracle.json
set -euo pipefail
# (Git Bash: `pwd -W` is the Windows form of the path, which the docker CLI needs; elsewhere `pwd -W` does not exist and `pwd` is used)
here() { (cd "$1" && { pwd -W 2>/dev/null || pwd; }); }
dir="$(here "$(dirname "${BASH_SOURCE[0]}")")"
root="$(here "$dir/../../../..")"
out="${ORACLE_RUNS:-$(mktemp -d)}"
mkdir -p "$out"
docker build -q -t trellis-oracle-ash -f "$dir/Dockerfile.ash" "$dir" > /dev/null
# PARTS containers at a time (default 3), each with JOBS workers (default 4)
parts="${PARTS:-3}"
for i in $(seq 0 $((parts - 1))); do
  docker run --rm -v "$root:/src:ro" -v "$out:/out" -e SHARD="$i/$parts" -e JOBS="${JOBS:-4}" -e SHELLS="github bash travis dash" -e RUNS="runs.a$i.tsv" php:8.3-cli bash /src/tests/Safeguards/Fixtures/bash-oracle/oracle.sh &
done
wait
for i in $(seq 0 $((parts - 1))); do
  docker run --rm -v "$root:/src:ro" -v "$out:/out" -e SHARD="$i/$parts" -e JOBS="${JOBS:-4}" -e SHELLS="ash" -e RUNS="runs.b$i.tsv" trellis-oracle-ash bash /src/tests/Safeguards/Fixtures/bash-oracle/oracle.sh &
done
wait
# (nothing is frozen unless every container wrote its runs file: a run that was interrupted would write a fixture with every shape dropped)
for i in $(seq 0 $((parts - 1))); do
  for f in "$out/runs.a$i.tsv" "$out/runs.b$i.tsv"; do
    [ -s "$f" ] || { echo "missing runs file $f: a container did not finish; oracle.json is left as it is" >&2; exit 1; }
  done
done
# (`freeze` reads every script with trellis: build.php includes nothing outside tests/Safeguards, so the autoloader of the repository is given here)
php "$dir/build.php" shapes | php -d auto_prepend_file="$root/vendor/autoload.php" "$dir/build.php" freeze "$dir/oracle.json" "$out"/runs.*.tsv
echo "runs files in $out"
