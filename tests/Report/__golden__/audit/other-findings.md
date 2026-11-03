# trellis audit — fixture-clean

**sloppiness index 0/100 · lower is better · scoring 0.2.0-provisional** · completeness: complete

## Source coverage

| scope | files | sloc | note |
|---|---|---|---|
| production | 2 | 9 |  |
| test | 1 | 5 |  |

## Score contributions

Every point traces to raw metrics on this report (SPEC §7).

| dimension | points | traceable metrics |
|---|---|---|
| complexity-erosion | 0 | erosion.eroded-count.production, erosion.eroded-share.production |
| duplication | 0 | duplication.density.production, duplication.groups.production |
| import-cycle | 0 | import-cycle.density, import-cycle.groups |

## Metrics

| metric | value |
|---|---|
| complexity.cc.max.production | 2 cc |
| complexity.cc.max.test | n/a |
| complexity.cc.p50.production | 2 cc |
| complexity.cc.p50.test | n/a |
| complexity.cc.p90.production | 2 cc |
| complexity.cc.p90.test | n/a |
| complexity.functions.production | 1 |
| complexity.functions.test | 0 |
| complexity.nesting.max.production | 1 depth |
| complexity.nesting.max.test | 0 depth |
| duplication.density.production | 0 ratio (0/9) |
| duplication.density.test | 0 ratio (0/5) |
| duplication.duplicated-lines.production | 0 lines |
| duplication.duplicated-lines.test | 0 lines |
| duplication.groups.production | 0 |
| duplication.groups.test | 0 |
| erosion.eroded-count.production | 0 |
| erosion.eroded-count.test | 0 |
| erosion.eroded-share.production | 0 ratio |
| erosion.eroded-share.test | n/a |
| erosion.mass.production | 3.5 mass |
| erosion.mass.test | 0 mass |
| graph.edges.external | 0 |
| graph.edges.local | 2 |
| graph.edges.unresolved | 0 |
| graph.files | 3 |
| import-cycle.density | 0 ratio (0/3) |
| import-cycle.groups | 0 |
| import-cycle.modules | 0 |

## Hotspots (top 0 of 0)

No ranked hotspots.

## Findings (3 of 3)

| kind | location | summary |
|---|---|---|
| graph.unresolved-import | src/Beta.php:4 | unresolved runtime 'App\Missing': no declaring file in the analyzed scope |
| graph.unresolved-import | src/Beta.php:9-11 | unresolved include '(non-literal)': dynamic include path |
| safeguard.broken-reference | composer.json:12 | scripts.lint references 'tools/lint.sh', which does not exist \| check the path |

## Safeguards

Configuration evidence only — safeguards never enter the sloppiness index (SPEC §5.5).

| safeguard | evidence | locations | notes |
|---|---|---|---|
| pre-commit-hook | absent |  |  |
| agent-hooks | absent |  |  |
| lint-script | absent |  |  |
| typecheck-script | absent |  |  |
| test-script | absent |  |  |
| coverage-budget | absent |  |  |
| file-size-budget | absent |  |  |
| duplication-budget | absent |  |  |