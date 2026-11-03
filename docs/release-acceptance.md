# Release acceptance

[Back to the README](../README.md)

The release contract is a deterministic, offline PHP audit. Native metrics
determine the 0–100 sloppiness index; lower is better. Safeguards,
canonical drift and opt-in provider evidence (phase 1: always
`unsupported`) are reported separately.

| Contract | Executable evidence |
| --- | --- |
| Stateless native audit and explicit history | `tests/Audit/RunTest.php`, `tests/Cli/AuditTest.php` |
| Offline, zero-footprint audit (no process, network or writes; hostile target scripts never run) | `tests/Audit/OfflineTest.php` |
| CLI and SDK use the same measurement and policy | `tests/Client/ClientTest.php` |
| Fleet preserves per-target policy and failures | `tests/Fleet/OrchestrateTest.php`, `tests/Cli/FleetTest.php` |
| Existing audit artifacts remain readable | `tests/Store/AuditHistoryStorageTest.php`, `tests/Contract/ReportVersionsTest.php` |
| Compatible index history | `tests/History/DashboardTest.php`, `tests/Store/AuditStoreTest.php` |
| Renderers emit upstream's bytes | `tests/Report/GoldenTest.php` (81 renderings against upstream-generated goldens) |
| Fixed-corpus score behavior and budgets | `scripts/validate-corpus.php`, `tests/Scripts/ValidateCorpusTest.php` |
| Package contains a runnable CLI | not automated yet: the `smoke-package` peer is an open item; see [RUNBOOK §1.6](../RUNBOOK.md) |

Run `composer check:all` for the local quality gates and
`php scripts/validate-corpus.php` for the corpus record. These commands
validate the current checkout. The suite has been run on Windows 11
(PHP 8.3, XAMPP) during development; CI runs it on Ubuntu with
`shivammathur/setup-php` (PHP 8.3). This document does not assert
execution on other platforms or PHP versions.

See [corpus validation](corpus-validation.md) for fixed-corpus score and
resource evidence, [hotspot identity](hotspot-identity.md) for baseline,
policy and history regressions, and the [parity document](ts-php-parity.md)
for what differs from upstream and what is deferred.

The formula remains provisional and uncalibrated for PHP beyond the corpus
pair directions. Optional providers are not delivered; every request is
`unsupported`. Audits inspect safeguard configuration and never execute a
target's checks.
