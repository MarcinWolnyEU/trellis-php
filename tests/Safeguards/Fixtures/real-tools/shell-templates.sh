#!/bin/sh
# What a shell does with the words of a `shell:` line (GitHub's template with `{0}`, CircleCI's command line) and with a variable that changes how it
# starts. The frozen result is shell-templates.tsv, which `RealToolsTest` reads; neither the product nor the suite runs a shell. Run by hand:
#
#   docker run --rm -v "$PWD/tests/Safeguards/Fixtures/real-tools:/in:ro" php:8.3-cli sh /in/shell-templates.sh bash dash > a.tsv
#   docker run --rm -v "$PWD/tests/Safeguards/Fixtures/real-tools:/in:ro" trellis-oracle-ash sh /in/shell-templates.sh ash > b.tsv
#   cat a.tsv b.tsv > tests/Safeguards/Fixtures/real-tools/shell-templates.tsv
#
# Each line: the shell, the words after its name (`{0}` is the script), the variable set for the run (or `-`), and two cells. The first cell is the script
# `false; echo AFTER`: `stops` when the shell left with a failure and printed nothing (it runs the script under errexit), `goes-on` when it printed AFTER,
# `nothing` when it left with 0 and printed nothing, `error` when it left with a failure whatever the script is. The second is the script `echo RAN`:
# `ran` or `not-run`. A line is one a check gates on only when it reads `stops` and `ran`.
mkdir -p /tmp/w && cd /tmp/w || exit 1
printf 'false\necho AFTER\n' > f.sh
printf 'echo RAN\n' > r.sh
printf 'exit 0\n' > benv.sh
row() { # shell, words, variable
  var=$3
  [ "$var" = - ] && var=NOOP=1
  f=$(echo "$2" | sed 's#{0}#f.sh#'); r=$(echo "$2" | sed 's#{0}#r.sh#')
  fout=$(env -i PATH="$PATH" "$var" sh -c "$1 $f" < /dev/null 2> /dev/null); frc=$?
  rout=$(env -i PATH="$PATH" "$var" sh -c "$1 $r" < /dev/null 2> /dev/null); rrc=$?
  case "$fout:$frc" in *AFTER*) a=goes-on ;; :0) a=nothing ;; *) a=stops ;; esac
  case "$rout" in *RAN*) b=ran ;; *) b=not-run; [ "$a" = stops ] && a=error ;; esac
  printf '%s\t%s\t%s\t%s\t%s\n' "$1" "$2" "$3" "$a" "$b"
}
for sh in "$@"; do
  for words in '-e {0}' '{0}' '-n {0}' '-en {0}' '-e -o noexec {0}' '-eo noexec {0}' '-noprofile -norc {0}' '--noprofile --norc {0}' '--noprofile --norc -eo pipefail {0}' \
    '-noprofile -norc -e {0}' '-noprofile --norc -eo pipefail {0}' '-E {0}' '-Ee {0}' '-s {0}' '-ec {0}' '-el {0}' '-l -eo pipefail {0}' '-e --noprofile {0}' '--login -eo pipefail {0}' \
    '-login -e {0}' '-login {0}' '-eu -o pipefail {0}' '-euxo pipefail {0}' '-ev {0}' '+e {0}' '-e +e {0}' '-o errexit {0}' '-eo nounset {0}' '-eu -o errexit {0}' '-ex {0}' '-i -e {0}' \
    '-e -- {0}' '-e - {0}' '-O extglob -e {0}' '-eo pipefail -o noexec {0}' '--posix -e {0}' '--rcfile /dev/null -e {0}' '-r -e {0}' '-eC {0}' '-ea {0}' '-ef {0}' '-eh {0}' '-ek {0}' '-ep {0}' \
    '-eB {0}' '-eH {0}' '-eP {0}' '-eT {0}' '-eb {0}' '-o {0}'; do
    row "$sh" "$words" -
  done
  for var in SHELLOPTS=noexec SHELLOPTS=errexit SHELLOPTS=xtrace:noexec BASHOPTS=extglob BASH_ENV=benv.sh ENV=benv.sh POSIXLY_CORRECT=1; do
    row "$sh" '-e {0}' "$var"
  done
done
