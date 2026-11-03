# trellis audit — fixture-sloppy

**sloppiness index 54/100 · lower is better · scoring 0.2.0-provisional** · completeness: complete

## Source coverage

| scope | files | sloc | note |
|---|---|---|---|
| production | 5 | 67 |  |
| test | 0 | 0 |  |

## Score contributions

Every point traces to raw metrics on this report (SPEC §7).

| dimension | points | traceable metrics |
|---|---|---|
| complexity-erosion | 26 | erosion.eroded-count.production, erosion.eroded-share.production |
| duplication | 16 | duplication.density.production, duplication.groups.production |
| import-cycle | 12 | import-cycle.density, import-cycle.groups |

## Metrics

| metric | value |
|---|---|
| complexity.cc.max.production | 12 cc |
| complexity.cc.max.test | n/a |
| complexity.cc.p50.production | 10 cc |
| complexity.cc.p50.test | n/a |
| complexity.cc.p90.production | 12 cc |
| complexity.cc.p90.test | n/a |
| complexity.functions.production | 3 |
| complexity.functions.test | 0 |
| complexity.nesting.max.production | 1 depth |
| complexity.nesting.max.test | 0 depth |
| duplication.density.production | 0.3881 ratio (26/67) |
| duplication.density.test | n/a |
| duplication.duplicated-lines.production | 26 lines |
| duplication.duplicated-lines.test | 0 lines |
| duplication.groups.production | 1 |
| duplication.groups.test | 0 |
| erosion.eroded-count.production | 1 |
| erosion.eroded-count.test | 0 |
| erosion.eroded-share.production | 0.4415 ratio |
| erosion.eroded-share.test | n/a |
| erosion.mass.production | 61.204 mass |
| erosion.mass.test | 0 mass |
| graph.edges.external | 0 |
| graph.edges.local | 2 |
| graph.edges.unresolved | 0 |
| graph.files | 5 |
| import-cycle.density | 0.4 ratio (2/5) |
| import-cycle.groups | 1 |
| import-cycle.modules | 2 |

## Hotspots (top 4 of 4)

| kind | location | summary |
|---|---|---|
| complexity.hotspot | src/Tangled.php:3-39 | CC 12, mass 30.602, nesting 1, SLOC 37 |
| duplication.clone-group | src/CloneA.php:1-13 | 2 copies of 105 normalized tokens |
| duplication.clone-group | src/Tangled.php:20-32 | 2 copies of 105 normalized tokens · line overlap: these matches overlap within one file; review the repeated structure before treating them as separate implementations to consolidate. Line overlap does not prove token overlap or semantic duplication; see JSON facts.lineOverlap for ranges. |
| import-cycle | src/CycA.php:5 | runtime import cycle over 2 module(s): src/CycA.php → src/CycB.php → src/CycA.php |

## Safeguards

Configuration evidence only — safeguards never enter the sloppiness index (SPEC §5.5).

| safeguard | evidence | locations | notes |
|---|---|---|---|
| pre-commit-hook | unknown | .git/hooks/pre-commit | hook body is arbitrary shell \| not verified |
| agent-hooks | absent |  |  |
| lint-script | configured | composer.json:7 |  |
| typecheck-script | absent |  |  |
| test-script | structurally-wired | composer.json:8-9, phpunit.xml | runs vendor/bin/pest |
| coverage-budget | absent |  |  |
| file-size-budget | absent |  |  |
| duplication-budget | absent |  |  |