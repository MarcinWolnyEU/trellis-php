#!/bin/sh
# What the script runners of the runner table (`composer`, `npm`, `npx`, `yarn`, `pnpm`) do with a command or a script name they are given, in the
# real tools. The images of the bash oracle hold none of them (its stubs follow this table); the frozen result is runner-tools.tsv, which `RealToolsTest` reads.
# Neither the product nor the suite runs a tool. Run by hand (the first two need no network; `pnpm` is installed from the registry):
#
#   docker run --rm --network none -v "$PWD/tests/Safeguards/Fixtures/real-tools:/in:ro" --entrypoint sh composer:2 /in/runner-tools.sh composer > a.tsv
#   docker run --rm --network none -v "$PWD/tests/Safeguards/Fixtures/real-tools:/in:ro" node:22-alpine sh /in/runner-tools.sh node > b.tsv
#   docker run --rm -v "$PWD/tests/Safeguards/Fixtures/real-tools:/in:ro" node:22-alpine sh /in/runner-tools.sh pnpm > c.tsv
#   cat a.tsv b.tsv c.tsv > tests/Safeguards/Fixtures/real-tools/runner-tools.tsv
#
# The project has a stub `vendor/bin/phpstan` that records that it ran, a script `t` (in composer.json and package.json) that runs it, and a workspace package
# `app` with the same script. Each line: the tools, the command, and two cells `<exit status>:<R when the stub ran, N when it did not>`: with the stub that
# fails, and with the stub that passes. A command is one a check gates on only when the first cell is a failure with R and the second is `0:R`; `0:N` in the
# second is a command that passes without the check, and a failure with N in both is one that never runs it.
set -u
mkdir -p /tmp/w/vendor/bin /tmp/w/packages/app && cd /tmp/w || exit 1
echo '{"name":"a/b","scripts":{"t":"vendor/bin/phpstan analyse"}}' > composer.json
echo '{"name":"x","version":"1.0.0","license":"MIT","scripts":{"t":"vendor/bin/phpstan analyse"}}' > package.json
echo '{"name":"app","version":"1.0.0","license":"MIT","scripts":{"t":"../../vendor/bin/phpstan analyse"}}' > packages/app/package.json
cell() { # stub status, command
  printf '#!/bin/sh\necho x >> /tmp/w/ran\nexit %s\n' "$1" > vendor/bin/phpstan; chmod +x vendor/bin/phpstan
  : > ran
  timeout 60 sh -c "$2" < /dev/null > /dev/null 2>&1; code=$?
  if [ -s ran ]; then printf '%s:R' "$code"; else printf '%s:N' "$code"; fi
}
row() { printf '%s\t%s\t%s\t%s\n' "$tools" "$1" "$(cell 1 "$1")" "$(cell 0 "$1")"; }
tools=$1
C='vendor/bin/phpstan analyse'
case $tools in
  composer)
    for c in "composer exec $C" "composer exec -- $C" 'composer exec phpstan analyse' 'composer exec phpstan -- analyse' 'composer -n exec phpstan analyse' \
      'composer --no-interaction --no-ansi -q exec phpstan analyse' 'composer --no-plugins -v exec phpstan analyse' 'composer --no-dev exec phpstan analyse' 'composer --timeout=0 exec phpstan analyse' \
      'composer t' 'composer run-script t' 'composer run t' 'composer --timeout=0 run t' 'composer --no-dev t' 'composer -d /tmp exec phpstan analyse' 'composer --working-dir=/tmp exec phpstan analyse'; do row "$c"; done ;;
  node)
    for c in "npx $C" "npx --no-install $C" "npx -y $C" "npm exec $C" "npm exec -- $C" 'npm run t' 'npm --silent run t' "yarn $C" "yarn -s $C" "yarn run $C" "yarn exec $C" "yarn --silent exec $C" \
      'yarn t' 'yarn run t' 'yarn --silent t' 'yarn phpstan'; do row "$c"; done ;;
  pnpm)
    npm i -g pnpm@9 > /dev/null 2>&1 || exit 1
    echo 'packages: ["packages/*"]' > pnpm-workspace.yaml
    A='../../vendor/bin/phpstan analyse'
    for c in "pnpm $C" "pnpm exec $C" "pnpm --silent exec $C" "pnpm --filter app exec $A" "pnpm --filter=app exec $A" "pnpm --filter nosuch exec $C" "pnpm --filter=nosuch exec $C" \
      "pnpm --filter '*' exec $A" 'pnpm run t' 'pnpm --filter app run t' 'pnpm --filter nosuch run t' 'pnpm --filter=nosuch t' 'pnpm --filter app t' 'pnpm --filter app phpstan' 'pnpm --filter nosuch phpstan' \
      'pnpm phpstan'; do row "$c"; done ;;
esac
