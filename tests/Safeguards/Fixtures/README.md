# Fixtures of `tests/Safeguards`

Frozen data. Neither the product nor the suite runs a shell, a CI or a tool: what the real ones do was recorded once, by the
scripts kept next to each fixture, and the tests read the records.

## `bash-oracle/`: what a real shell does with a script around a check

| File | What it is |
| --- | --- |
| `cores/<family>.txt` | The scripts, one template a line, grouped by what they exercise. |
| `../OracleCores.php` | The loader: `OracleCores::all()` is the list of cores, `OracleCores::family($name)` one family. |
| `oracle.json` | The frozen verdicts: every core with three prefixes and two suffixes, 19,740 shapes. |
| `build.php` | The maintenance tool: `shapes` prints the scripts, `freeze` writes `oracle.json` from the runs, `refresh` re-reads the scripts with trellis. |
| `oracle.sh`, `Dockerfile.ash` | The driver that runs every shape inside a container, and the image for busybox ash. |
| `regenerate.sh` | Runs the containers and freezes the result. Needs Docker. |

A **core** is a script around one check, `vendor/bin/phpstan analyse`, that a CI step could run. `build.php` crosses every core
with the prefixes none, `set -o pipefail`, `set +e` and the suffixes none, `echo done`; the id of a shape is
`c<position of the core>-<prefix>-<suffix>`. Because an id is a position, **a template is added at the end of its file and a
family at the end of the list in `OracleCores`**; nothing is inserted or reordered.

`oracle.json` holds, for each shape: the script; whether each of five shells fails on it with the failing check after running the
check (`githubGates` is `bash -e`, `bashGates` is `bash -eo pipefail`, `travisGates` is `eval` without `-e`, `dashGates` and
`ashGates` are `/bin/sh -e`); what trellis read when the fixture was made (`githubWired`, `bashWired`, `travisWired`, `shWired`);
and, per shell, what the script did with the failing check in environment A (a bare directory) and B (the files of a PHP project
and the variables of a CI): 1 the check ran and the script failed, 0 it ran and the script passed, 2 it did not run and the script
failed, 3 it did not run and the script passed. `BashOracleTest` asserts that no shape read as wired passes in a shell, and pins
how many are read as wired.

### The format of a family file

- A line is one template. An empty line is skipped, and a line that starts with `#` is a comment.
- In a template, `\\` is a backslash, `\n` a line break, `\t` a tab and `\xHH` the byte with that code (two hexadecimal digits in
  lower case; write `\x20` for a blank at either end of a line and `\x23` for a `#` at its start). Any other backslash sequence
  is an error. Every other character, quotes included, stands for itself.
- Placeholders: `%C` the check (`vendor/bin/phpstan analyse`), `%T` the tool (`vendor/bin/phpstan`), and the command that
  overwrites the tool, `cp /bin/true vendor/bin/phpstan`, as `%B` in base64 (with its line break), `%R` reversed and `%O` in rot13.
- A core is in the list once, at its first position, even when a template is listed under two headings or in two families.
- The templates of `grammar-productions.txt` are each listed twice: as written, and between the statements `x=1`, `mkdir -p out`
  and `true`.
- `OracleCores::all()` leaves out the scripts whose verdict differs from run to run (a process substitution, a background job
  nobody waits for, a pipe into a builtin that reads nothing, a pipeline that reads the file its last stage writes): the patterns
  are in `OracleCores`.

### Regenerating

```sh
# every shape in the real shells (Docker, the images php:8.3-cli and php:8.3-cli-alpine; on Git Bash for Windows prefix
# MSYS_NO_PATHCONV=1 and give ORACLE_RUNS a Windows path)
bash tests/Safeguards/Fixtures/bash-oracle/regenerate.sh

# after a change of the code alone: what trellis reads now, without a shell (prints every shape whose reading changed, and
# rewrites the *Wired columns only with --accept-wired-change)
php -d auto_prepend_file=vendor/autoload.php tests/Safeguards/Fixtures/bash-oracle/build.php refresh tests/Safeguards/Fixtures/bash-oracle/oracle.json
```

`build.php` includes nothing outside `tests/Safeguards`: `freeze` and `refresh` read the scripts with trellis, so the caller gives
them the autoloader with `-d auto_prepend_file=…` (they exit with a message when it is missing); `shapes` needs none. After either
command, update the counts pinned in `BashOracleTest.php` by hand: no tool writes them, so that a regression cannot be refreshed
away.

## `pwsh-oracle.json`: what real PowerShell does

Thirty scripts around the check, each run in the `mcr.microsoft.com/powershell` image the way GitHub runs a `shell: pwsh` step
(`$ErrorActionPreference = 'stop'` first, `exit $LASTEXITCODE` last, `pwsh -command ". file.ps1"`), with a stub check that exits 1
and then 0. Columns: the script; `gates`, 1 when the step fails with the failing check and passes with the passing one; `wired`,
what trellis read when the table was made. A script that gates and reads 0 is a false negative, and the table has five: an `exit 0`
inside a block that no status guards (two), and a check in a function, in a script block held by a variable, or in an `if ($true)`
block credit nothing. `PwshGrammarTest` asserts that no script that does not gate reads as wired, and pins how many do.

## `real-tools/`: what the real tools and shells do

- `runner-tools.tsv` (made by `runner-tools.sh`): the script runners `composer`, `npm`, `npx`, `yarn` and `pnpm` given a command or
  a script name. Columns: the tools, the command, and `<exit status>:<R when the check ran, N when it did not>` with the failing
  and with the passing check.
- `shell-templates.tsv` (made by `shell-templates.sh`): the words of a `shell:` line in bash, dash and busybox ash. Columns: the
  shell, the words after its name (`{0}` is the script), a variable set for the run or `-`, what the shell does with a script whose
  first command fails (`stops`, `goes-on`, `nothing`, `error`), and whether it runs a script at all (`ran`, `not-run`).

The header of each `.sh` file holds the `docker run` lines that make its table.

## `ci-repositories/`: small repositories with the level they must read

Each file is a list of blocks separated by a line `===`. The first line of a block is `<label> => <level>`; a line
`#file <path>` starts a file of the repository, and `%C` in a file is the check. A label starts with the CI the repository is for
and is the title of its test, so it is unique across the files. `CiRepositoriesTest` reads every repository at its pinned level.

- `gating-keys.txt`: the keys and values of each CI that keep a job, a stage or a step from running or let its failure pass, and
  the conditions that never hold.
- `config-probes.txt`: one key or value at a time: unknown keys and values of the wrong type (a file the CI rejects), local
  includes and `spec:` inputs, triggers, patterns and conditions.
- `regex-dialects.txt`: patterns that RE2, Ruby and PCRE read differently.
