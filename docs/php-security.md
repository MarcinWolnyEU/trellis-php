# PHP runtime security advisory

`trellis audit` ends its safeguards block with an advisory about the **PHP that
runs the audit** (not the audited workspace): known CVEs that affect it, the
release to move to, and end-of-security-support warnings. It is trellis-php
specific — there is no upstream peer — and it follows the no-model, offline
invariant: it reads two committed JSON files, never the network.

```
Found PHP 8.3.13 with security vulnerabilities:
[Critical]
CVE-2026-109618 [RCE] PHP2Shell, CVE-2026-109619 [RCE] PHP2Shell
[Medium]
CVE-2026-93682 [Memory Leak] Out-of-bounds read in the HTTP stream wrapper …, …

Update your version of PHP to 8.3.36
Please, prepare to update your PHP to 8.5 as your version 8.3 is about to reach its end of security updates in 58 days.
```

## Behaviour

| Situation | Output |
| --- | --- |
| Known CVEs affect the version | `Found PHP <v> with security vulnerabilities:` then one `[Severity]` line per rating (Critical → Low) followed by a comma-separated `<CVE, else GHSA> [<type>] <common name, else name>` list |
| …and the branch is still supported | `Update your version of PHP to <first unaffected release in the branch>`; if the branch has no fixed release yet: `No fixed X.Y release is available yet; update your version of PHP to <newest supported branch>` |
| The branch is past its end of life | `Update your version of PHP to <first unaffected release of the oldest branch that still gets security fixes>` then `Your current version of PHP requires an update to <N.N> as <X.Y> reached its end of life at <YYYY-MM-DD>` — printed **even when no CVE matches**, because fixes for an EOL branch are never published |
| End of security support is under 6 months away | `Please, prepare to update your PHP to <newest released branch> as your version <X.Y> is about to reach its end of security updates in <N> days.` |
| Nothing to report | nothing is printed |

The end-of-life day itself still counts as supported. `--php-version <x.y.z>`
checks another version (for example the production runtime); `--php-version off`
skips the check. The section appears only in the terminal rendering: `--json`
and `--md` artifacts stay machine-independent and reproducible, so the advisory
is deliberately **not** part of the §6.4 report contract. Programmatic use:
`Trellis\PhpSecurity\Advisory::forRuntime(?string $version, ?DateTimeImmutable $now)`.

Pre-release suffixes are ignored (`8.4.0RC1` is treated as `8.4.0`), and a
version whose branch is unknown to the lifetime database gets no EOL advice.

## Data files

Both live in `src/PhpSecurity/data/` so they ship in the Composer package.

### `php-cves.json`

`{schemaVersion, sources, latestPublished, count, entries[]}`, newest first.
Absent optional values are absent keys.

| Key | Meaning |
| --- | --- |
| `ghsa` | `GHSA-…` id, when php-src published an advisory |
| `cve` | `CVE-…` id, when assigned (also for CVEs that only exist in the php.net ChangeLog, e.g. `CVE-2020-7071`) |
| `affected` | `{"8.2": [{"<": "8.2.34"}], "8.1": [{">": "8.1.11", "<": "8.1.28"}]}` — per branch, a list of ranges (alternatives); each range is an object keyed by relational operator (`<`, `<=`, `>`, `>=`, `=`), all of which must hold |
| `severity` | CVSS base score (GitHub's v3 → v4, else NVD v3.1 → v4.0 → v3.0) |
| `severityRating` | `Critical`/`High`/`Medium`/`Low` — **only** when no numeric score exists anywhere (advisory bucket) |
| `name` | advisory summary / changelog description |
| `commonName` | popular name (e.g. `PHP2Shell`), curated |
| `type` | `RCE`, `DoS`, `Memory Leak`, `Memory Corruption`, `Privilege Escalation`, `Information Disclosure`, `Injection` (SQL), `XSS`, `Security Bypass`, … |
| `classification` | `curated` (reviewed, from the overlay) or `heuristic` (CWE/keyword guess) — present with `type` |
| `cwe`, `published`, `url` | CWE ids, publication date, advisory/NVD link |

`Memory Leak` covers disclosure of process memory (over-reads, uninitialised
reads, leaked allocations); other leaks (credentials, headers) are
`Information Disclosure`. Changelog-only CVEs carry `< <fixing release>` per
branch, i.e. every earlier release of that branch is treated as affected (the
changelog does not record when the bug was introduced).

### `php-lifetimes.json`

`{schemaVersion, sources, versions}`; for each branch from 5.4:
`initialRelease`, `activeSupport` (end of active support) and `eol` (end of
security support), all `YYYY-MM-DD`.

## Validation (`check:security-data`)

`composer check:all` runs `scripts/security/validate-php-security-data.php`, a conditional gate
(`check-all.php` runs it because `composer.json` defines it). It checks both files against the
JSON Schemas in `scripts/security/data/` (`php-cves.schema.json`, `php-lifetimes.schema.json`,
draft 2020-12) and then the rules a schema cannot express: unique ids, `count` and
`latestPublished` consistency, newest-first ordering, per-branch bounds that belong to their
branch and can match something, the schema's `type` enum staying equal to
`Database::TYPES`, ascending branches and ordered lifetime dates. The repo carries no JSON
Schema package, so `scripts/security/lib/JsonSchema.php` implements the subset the schemas use
and throws on any other keyword — a schema can never hold a silently unenforced rule. The weekly
workflow validates its output before opening the PR.

## Updating

```bash
composer data:php                          # both files (needs network)
composer data:php-cves -- --full --dry-run # re-read every advisory, write nothing
composer data:php-lifetimes -- --backfill  # also re-read the archived snapshots
```

`scripts/security/update-php-cve-db.php` merges php-src security advisories (GitHub
API), the php.net ChangeLog-8 page and NVD (scores only, for entries nobody
scored). It is incremental — the committed file is the cache: advisories are
fetched newest-first until the last known publication date minus 60 days, and
existing entries are only refreshed or extended, never dropped. An unchanged
upstream yields a byte-identical file. It refuses to write when the ChangeLog
parses to nothing (page redesign). `GITHUB_TOKEN` raises API limits;
`NVD_API_KEY` speeds up scoring (6.5 s per lookup without it).

`scripts/security/update-php-lifetimes.php` merges, lowest to highest precedence: the
existing file, four archived `supported-versions.php` snapshots (2014, 2016,
2019, 2022 — only on first run or `--backfill`), the live page, and `eol.php`
(actual EOL dates override planned ones).

`.github/workflows/update-php-security-data.yml` runs both every Monday and
opens a pull request when the data changed.

### Curation (`type`, `commonName`)

`scripts/security/data/php-cve-curation.json` (`{"entries": {"<CVE or GHSA>": {"type": …,
"commonName": …}}}`) holds reviewed values and always wins over the heuristic.
It is produced by research (web sources for common names, judgement for types)
and reviewed in git. New weekly entries get a heuristic `type` and no
`commonName` until someone adds them; the workflow's PR body lists them as
`needs-curation`. Only record a common name that a source actually uses.
