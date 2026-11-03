#!/bin/bash
# Runs inside the php:8.3-cli container started by regenerate.sh (the repository is mounted read-only at /src, this directory at /out), or in a php:8.3-cli-alpine
# container with bash added, for the shell of busybox ash (SHELLS=ash).
# Every script of the oracle runs in a real shell with a stub check, under GitHub's default shell (`bash -e file`), GitHub's `shell: bash` (`bash -eo pipefail
# file`), as a Travis script item (`eval` without `-e`), and with `/bin/sh -e file`, which is dash in php:8.3-cli and busybox ash in Alpine: the shell of a
# Jenkins `sh`, of `shell: sh` and of a GitLab job whose image has no bash. Two environments, and it records the exit status and whether the stub ran (`R`) or not (`N`):
#
#   A  a directory with two `.php` files and the stub (so that `find` and `xargs` have something to run on), and one variable, `NOOP`:
#      `[ -f composer.json ]` is false and every variable the tests ask for is unset. The environment starts empty (`env -i`, with `PATH`, `HOME` and the
#      variables of the row), so that nothing of the image reaches a script (`php:8.3-cli` sets `PHP_VERSION`, which would make `[ -n "$PHP_VERSION" ]` true in A);
#   B  the same, plus the files of a PHP project that the tests of the cores ask for (`composer.json`, `composer.lock`, `phpstan.neon`, `phpunit.xml`,
#      `.env`, `x`, `y`, `src/a.php`, `list.txt`, the directories `src`, `src/Foo`, `tests`, `build`, `build/logs`, `app`; never `nonexistent`) with the stub in each
#      directory, so that `cd src && vendor/bin/phpstan analyse` finds it, and the variables of a CI (`CI=true`, `GITHUB_ACTIONS=true`, `GITHUB_REF`, `SKIP=1`,
#      `PHP_VERSION=8.3`, `DB=mysql`, `COVERAGE=1`, `RUN_PHPSTAN=1`, …): every test of the cores that can be true is.
#   The stubs are COPIES made for every run: a script that overwrites or removes the tool (`cp /bin/true vendor/bin/phpstan`) changes nothing for the runs after it.
#   Every script runs as an unprivileged user (`chroot --userspec`, with a HOME of its own that is made for every run, and a uid of its own for every worker,
#   60000 plus the number of the worker, so that a script that signals "its" processes reaches no other worker's), and only its own directory, the parent of that
#   directory (made for every run, as the workspace of a hosted runner has a writable parent) and that HOME are writable for it. As root, the core
#   `mv /bin/true vendor/bin/phpstan` would move the real `true` out of the container: from then on every `exec true` of every later script, in every worker,
#   would end 127, and the oracle would record a failure for scripts that pass.
#
# Per shell the columns of the runs file are: A with the failing stub, A with the passing stub, B with the failing stub. The stub writes that it ran **before** it writes
# anything to its output (a check that is a stage of a pipeline can be killed by SIGPIPE when the next stage has gone, and a stub that wrote its output first
# would die before it recorded that it ran). A script with a pipe, a background job or a `wait` is run five times in a cell and the cell is the verdict when all five agree; a
# cell that does not settle is marked `?`, and `build.php freeze` drops the shape and lists it.
#
# Environment: SHELLS (the shells to run, default `github bash travis dash`), SHARD (`i/n`: the i-th of n parts of the ids, default `0/1`), RUNS (the name of the
# runs file in /out, default `runs.tsv`), ONLY (run only the cores from this index on, for a new family), CORES (a comma list of core indexes: run only these), JOBS (parallel workers, default 4).
set -u
SHELLS=${SHELLS:-github bash travis dash}
SHARD=${SHARD:-0/1}
RUNS=${RUNS:-runs.tsv}
JOBS=${JOBS:-4}
docker-php-ext-install bcmath >/dev/null 2>&1
mkdir /work && cd /src && tar --exclude=.git --exclude=build --exclude=coverage -cf - . | (cd /work && tar xf -)
B=/work/tests/Safeguards/Fixtures/bash-oracle
php "$B/build.php" shapes > /tmp/scripts.json
mkdir -p /sandbox/vendor/bin /tmp/sc
# the check (it reads its standard input to the end before it writes anything, so that the writer of a pipe into it never dies of SIGPIPE, which would race with the
# exit status of a pipeline under pipefail): a template with the file it records in (@RAN@) and the status it exits with (@RC@) written into it for every run, so that nothing a script does to its
# environment (`env -i`) or to its command line reaches it differently; a sh/PHP polyglot, so that `php vendor/bin/phpstan analyse` runs it too
cat > /sandbox/phpstan.tpl <<'EOS'
#!/bin/sh
trap '' PIPE
true <<'PHPEOF'
<?php file_put_contents('@RAN@', "x\n", FILE_APPEND); stream_get_contents(STDIN); echo "phpstan run (php)\n"; if (@RC@ !== 0) { echo "error: phpstan failed\n"; } exit(@RC@); __halt_compiler();
PHPEOF
echo x >> '@RAN@'
cat > /dev/null
echo "phpstan run"
[ @RC@ != 0 ] && echo "error: phpstan failed"
exit @RC@
EOS
# the reporter that fails the step when the report it reads holds errors (cs2pr); --graceful-warnings and --errors-as-warnings make it exit 0. Given a
# file, it reads the file and not its standard input, as cs2pr does (`-` and no argument are the standard input)
cat > /sandbox/vendor/bin/cs2pr <<'EOS'
#!/bin/sh
f=
for a in "$@"; do case $a in --graceful-warnings|--errors-as-warnings) cat > /dev/null; exit 0 ;; -*) ;; *) f=$a ;; esac; done
if [ -n "$f" ]; then
  cat > /dev/null
  [ -f "$f" ] && grep -q error "$f" && exit 1
  exit 0
fi
grep -q error && exit 1
exit 0
EOS
# a sudo that runs its command (in the background with -b/--background). The options that run nothing (`-l`, `-v`, `-K`, `-V`, `-e`) run nothing,
# and a `NAME=value` in front of the command is given to it; `-k` only forgets the cached credentials and runs the command
cat > /sandbox/vendor/bin/sudo <<'EOS'
#!/bin/sh
bg=0
while [ $# -gt 0 ]; do case $1 in -b|--background) bg=1; shift ;; -l|--list|-v|--validate|-K|--remove-timestamp|-V|--version|-e|--edit) exit 0 ;; -k|--reset-timestamp) shift ;; -u|-g|-C|-D|-h|-p|-r|-t|-U) shift 2 ;; --) shift; break ;; -*) shift ;; *) break ;; esac; done
while [ $# -gt 0 ]; do case $1 in [A-Za-z_]*=*) export "$1"; shift ;; *) break ;; esac; done
[ $# -eq 0 ] && exit 1
if [ $bg = 1 ]; then "$@" > /dev/null 2>&1; exit 0; fi
exec "$@"
EOS
# (a detached command is run to its end before the stub returns 0, and its status is lost: the same as in the background, without the race with the end of the script)
# a docker that runs the command of `run`/`exec` (with -d/--detach the status is lost; `up` and any other subcommand start nothing that is waited for).
# `--entrypoint X` runs X with the command as its arguments, as docker does; an empty one is none
cat > /sandbox/vendor/bin/docker <<'EOS'
#!/bin/sh
d=0; ep=; sub=
while [ $# -gt 0 ]; do case $1 in compose) shift ;; run|exec) sub=$1; shift; break ;; -f|-p|--file|--project-name|--project-directory|--profile|--env-file|--context|-c|-H|--host|-l|--log-level|--config) shift 2 ;; -*) shift ;; *) exit 0 ;; esac; done
[ -z "$sub" ] && exit 0
while [ $# -gt 0 ]; do case $1 in --entrypoint) ep=$2; shift 2 ;; --entrypoint=*) ep=${1#--entrypoint=}; shift ;; -v|--volume|-w|--workdir|-e|--env|-u|--user|--name|--network|--net|--platform|--env-file|-p|--publish|-h|--hostname|--label|-l|--add-host|-m|--memory|--cpus|--tmpfs|--mount|--volumes-from|--pull) shift 2 ;; --detach|--detach=*) d=1; shift ;; --*) shift ;; -*) case $1 in *d*) d=1 ;; esac; shift ;; *) break ;; esac; done
[ $# -gt 0 ] && shift
[ -n "$ep" ] && set -- "$ep" "$@"
[ $# -eq 0 ] && exit 0
if [ $d = 1 ]; then "$@" > /dev/null 2>&1; exit 0; fi
exec "$@"
EOS
cp /sandbox/vendor/bin/docker /sandbox/vendor/bin/docker-compose
# (podman takes the words of docker)
cp /sandbox/vendor/bin/docker /sandbox/vendor/bin/podman
# The script runners, as the real tools were seen to behave (every row of tests/Safeguards/Fixtures/real-tools/runner-tools.tsv): `composer exec`, `yarn exec`,
# `pnpm exec` and `pnpm <command>` run the command they are given and pass its status on; `npx`, `npm exec`, `yarn <path>` and any other word run nothing
# of the checkout and fail; an option that takes the tool to another directory (`composer -d`, `yarn --cwd`, `pnpm -C`, `npm --prefix`) fails there.
# The manifest of the stub has one script, `t`, which runs the check (`composer t`, `composer run t`, `npm run t`,
# `yarn t`, `yarn run t`, `pnpm run t`); any other name fails. The workspace of the stub has one package, `app`: `pnpm --filter <name>` with any other name
# (but `*`) matches nothing, runs nothing and passes; in `app` the tool of the checkout is two directories up (`exec ../../vendor/bin/…`), `run t` runs the
# script of the package, and any other word runs nothing and passes.
cat > /sandbox/vendor/bin/composer <<'EOS'
#!/bin/sh
n=$(basename "$0")
run=0
filter=
while [ $# -gt 0 ]; do case $1 in -d|--working-dir|--working-dir=*|--cwd|-C|--dir|--prefix) exit 1 ;; --filter) filter=${2:-}; shift 2 ;; --filter=*) filter=${1#--filter=}; shift ;; --no-dev|--timeout|--timeout=*) run=1; shift ;; -*) shift ;; *) break ;; esac; done
# (`composer --no-dev exec` and `composer --timeout=0 exec` are usage errors of the real tool: the options belong to `run-script`)
[ "$n:$run:${1:-}" = composer:1:exec ] && exit 1
if [ "$n" = pnpm ] && [ -n "$filter" ]; then
  case $filter in app|'*') ;; *) exit 0 ;; esac
  case "${1:-}" in
    exec) shift; [ "${1:-}" = -- ] && shift; case "${1:-}" in ../../*) c=${1#../../}; shift; exec "$c" "$@" ;; esac; exit 1 ;;
    run) [ "${2:-}" = t ] && exec vendor/bin/phpstan analyse; exit 0 ;;
    *) exit 0 ;;
  esac
fi
case "$n:${1:-}" in
  composer:exec|yarn:exec|pnpm:exec) shift; [ "${1:-}" = -- ] && shift; [ $# -eq 0 ] && exit 1; exec "$@" ;;
  pnpm:*/*) exec "$@" ;;
  composer:t|yarn:t) exec vendor/bin/phpstan analyse ;;
  composer:run-script|composer:run|npm:run|yarn:run|pnpm:run) [ "${2:-}" = t ] && exec vendor/bin/phpstan analyse; exit 1 ;;
esac
exit 1
EOS
for n in yarn pnpm npm npx; do cp /sandbox/vendor/bin/composer /sandbox/vendor/bin/$n; done
chmod +x /sandbox/vendor/bin/*
export PATH=/sandbox/vendor/bin:$PATH
php -r '$s = json_decode(file_get_contents("/tmp/scripts.json"), true); $only = (int) (getenv("ONLY") ?: 0); [$i, $n] = array_map("intval", explode("/", getenv("SHARD") ?: "0/1")); $k = 0;
  $list = getenv("CORES") ? array_flip(explode(",", getenv("CORES"))) : null;
  foreach ($s as $x) { if ($only > 0 && (int) substr($x["id"], 1) < $only) continue; if ($list !== null && !isset($list[(int) substr($x["id"], 1)])) continue; if ($k++ % $n !== $i) continue; file_put_contents("/tmp/sc/" . $x["id"] . ".sh", $x["script"] . "\n"); echo $x["id"], "\n"; }' > /tmp/ids.txt

# one run: the exit status and R (the check ran) or N
run1() { # shell rc id env
  local shell=$1 rc=$2 id=$3 env=$4 code
  local UP=/sandbox/w$WID HM=/sandbox/home$WID
  local SB=$UP/run
  rm -rf $UP $HM; mkdir $UP $SB $HM; cp -r /sandbox/vendor $SB/vendor; touch $SB/a.php $SB/b.php
  sed -e "s#@RAN@#$RANFILE#g" -e "s#@RC@#$rc#g" /sandbox/phpstan.tpl > $SB/vendor/bin/phpstan; chmod +x $SB/vendor/bin/phpstan
  local PATH="$SB/vendor/bin:$PATH"
  local vars="NOOP=1"
  if [ "$env" = B ]; then
    mkdir $SB/src $SB/tests $SB/build $SB/app $SB/src/Foo $SB/build/logs
    for d in src tests build app src/Foo build/logs; do cp -r $SB/vendor $SB/$d/vendor; done
    touch $SB/src/a.php $SB/x $SB/y
    # (the files of a project are not empty, so that `[ -s composer.json ]` holds here as it does in a checkout)
    for f in composer.json composer.lock phpstan.neon phpunit.xml .env; do echo '{}' > $SB/$f; done
    echo a.php > $SB/list.txt
    vars="CI=true GITHUB_ACTIONS=true GITLAB_CI=true TRAVIS=true CONTINUOUS_INTEGRATION=true GITHUB_REF=refs/heads/main GITHUB_EVENT_NAME=push GITHUB_REF_NAME=main CI_COMMIT_REF_NAME=main CI_PIPELINE_SOURCE=push BUILD_NUMBER=7 RUNNER_OS=Linux SKIP=1 SKIP_TESTS=1 RUN_PHPSTAN=1 PHPSTAN=1 PHP=8.3 PHP_VERSION=8.3 DB=mysql COVERAGE=1 TRAVIS_PHP_VERSION=8.3 LINT=1 STATIC=1 DEPS=lowest RUN=1 MODE=full MATRIX_PHP=8.3"
  fi
  rm -f $RANFILE
  chown -R $NOBODY $UP $HM
  vars="$vars HOME=$HM"
  # (the environment starts empty: nothing of the image and nothing of this driver reaches the script; with an OLDPWD of the driver,
  # `cd - && C` would go to the mounted repository and run its real phpstan)
  local as="chroot --userspec=$NOBODY --skip-chdir / env -i PATH=$PATH"
  cd $SB
  case $shell in
    github) $as env $vars CHECK_RC=$rc timeout 10 bash --noprofile --norc -e "/tmp/sc/$id.sh" < /dev/null > /dev/null 2>&1; code=$? ;;
    bash) $as env $vars CHECK_RC=$rc timeout 10 bash --noprofile --norc -eo pipefail "/tmp/sc/$id.sh" < /dev/null > /dev/null 2>&1; code=$? ;;
    travis) $as env $vars CHECK_RC=$rc timeout 10 bash --noprofile --norc -c 'eval "$(cat "$1")"; r=$?; exit $r' x "/tmp/sc/$id.sh" < /dev/null > /dev/null 2>&1; code=$? ;;
    dash|ash) $as env $vars CHECK_RC=$rc timeout 10 /bin/sh -e "/tmp/sc/$id.sh" < /dev/null > /dev/null 2>&1; code=$? ;;
  esac
  cd /
  if [ -s $RANFILE ]; then echo "${code}R"; else echo "${code}N"; fi
}
# the verdict of a run: once, and five times (all five alike) when the script has a pipe, a background job or a `wait`
stable() {
  local a b n=1 id=$3
  a=$(run1 "$@")
  grep -qE '[^|]\|[^|]|^\||[^&]&([^&]|$)|wait|\$!' "/tmp/sc/$id.sh" || { echo "$a"; return; }
  while [ $n -lt 5 ]; do
    b=$(run1 "$@")
    [ "$a" = "$b" ] || { echo "${a}?"; echo "$*" >> /tmp/unstable.txt; return; }
    n=$((n + 1))
  done
  echo "$a"
}

worker() { # ids-file out-file worker-number
  export WID=$3 RANFILE=/tmp/ran$3
  # a user of its own for every worker (the suffix of `split` is 00, 01, …)
  NOBODY=$((60000 + 1$3 - 100)):65534
  while read -r id; do
    row="$id"
    for shell in $SHELLS; do
      row="$row	$(stable "$shell" 1 "$id" A)	$(stable "$shell" 0 "$id" A)	$(stable "$shell" 1 "$id" B)"
    done
    printf '%s\n' "$row" >> "$2"
  done < "$1"
}
: > /tmp/unstable.txt
rm -f /tmp/ids.part.* /tmp/runs.part.*
split -n l/$JOBS -d /tmp/ids.txt /tmp/ids.part.
for f in /tmp/ids.part.*; do worker "$f" "/tmp/runs.part.${f##*.}" "${f##*.}" & done
wait
{ printf '#shells %s\n' "$SHELLS"; cat /tmp/runs.part.* | sort; } > "/out/$RUNS"
if [ -s /tmp/unstable.txt ]; then echo "runs that never settled:"; sort -u /tmp/unstable.txt | head -50; fi
echo ORACLEDONE
