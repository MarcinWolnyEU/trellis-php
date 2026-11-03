# CLI brand standard (PHP / Composer)

[Back to the README](../README.md)

This is the os-eco CLI brand standard from upstream trellis, mapped to
Composer-distributed PHP command-line tools built on `symfony/console`.
Every CLI that follows it looks and behaves the same way. This file
describes the target state. Each tool implements it in its own code; there
is no shared runtime package.

`trellis brand <repo-path>` checks the static rules (marked **checked**).
It reads files as text and never runs, includes, or autoloads anything in
the target. It reports findings and exits `0`; `--fail-on findings` exits
`2`. It never feeds the sloppiness index.

## Package

- **Bin pair** (checked, `bin-pair`). `composer.json` `bin` lists the long
  name and a short alias. Bin names are the basenames of the `bin` entries,
  because that is the name Composer links into `vendor/bin/`. The long name
  is the package name without the vendor and without trailing `-cli` and
  `-php` suffixes: `acme/ledger-cli` ships `bin/ledger` and `bin/lg`, and
  `marcinwolnyeu/trellis-php` ships `bin/trellis` plus a short alias. A string
  `bin` counts as one entry. Duplicate basenames count once.
- **Description** (checked, `description`). `composer.json` `description`
  is one plain line with no emoji (Unicode `Extended_Pictographic`). Style:
  `<Git-native noun> for AI agents`.

## README

- **Badges** (checked, `readme-badges`). Put the Packagist version, CI
  workflow, and license badges at the top:

  ```md
  [![Packagist](https://img.shields.io/packagist/v/<vendor>/<tool>-cli)](https://packagist.org/packages/<vendor>/<tool>-cli)
  [![CI](https://github.com/<owner>/<tool>/actions/workflows/ci.yml/badge.svg)](https://github.com/<owner>/<tool>/actions/workflows/ci.yml)
  [![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)
  ```

  The check looks for `img.shields.io/packagist/v/` (Packagist), any
  `actions/workflows/<file>/badge.svg` (CI), and either
  `img.shields.io/badge/license` or the Packagist license badge
  `img.shields.io/packagist/l/` (license; case-insensitive).

## Commands

- **Agent commands** (checked, `commands`). The CLI registers `prime`,
  `onboard`, and `setup`, plus a `setup:claude` command (the symfony/console
  peer of commander's `setup claude` subcommand). The check scans `.php`
  files under `src/` and skips test files (`*Test.php`, `*TestCase.php`,
  `.test.`/`.spec.` names), test directories (`test`, `tests`, `Tests`,
  `__tests__`), vendored directories (`vendor`, `third_party`,
  `node_modules`), Blade templates, and symlinked directories. A command
  counts as registered when one of these symfony/console forms names it:

  ```php
  #[AsCommand(name: 'prime')]            // or #[AsCommand('prime', ...)]
  $this->setName('onboard');
  new Command('setup');                  // also fully qualified
  protected static $defaultName = 'setup';  // symfony/console < 6.1 style
  ```

  The name must be followed by a word boundary. A registered `setup:claude`
  therefore also satisfies `setup`, the namespace that hosts it. The check
  does not verify that `setup:claude` exists. `Application::register('…')`
  is not recognized: `register` is too common a method name for a text scan
  (service containers use it too).
- **Guard hooks.** `setup:claude` installs agent hooks that block
  hand-edits of the tool's data files. Agents change data through the CLI
  only.

## Output

- **Color.** One accent color per tool for its brand. IDs use the shared
  amber `rgb(255,183,77)`. Color is off for `NO_COLOR`, a non-TTY stdout,
  and `--json` (symfony/console: `--no-ansi`, or
  `OutputInterface::isDecorated()` false).
- **Errors.** `Error: <msg>` on stderr (`$output->getErrorOutput()`), then
  an optional `Hint: <fix>` line. Exit code `1` (`Command::FAILURE`).
- **JSON.** `--json` prints one envelope:
  `{ "success": boolean, "command": string, "error"?: string, "code"?: string }`
  plus the command's own fields.
