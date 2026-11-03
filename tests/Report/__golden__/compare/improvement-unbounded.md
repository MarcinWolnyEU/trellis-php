# trellis compare — fixture-sloppy → fixture-clean

comparable: yes — measurement semantics match (SPEC §3.5)
caveat (configuration-unverifiable): audit configurations were not supplied: configuration compatibility could not be verified
caveat (source-scope-changed): source coverage differs between the two reports: the compared populations are not identical

## Index

| baseline | current | delta |
| --- | --- | --- |
| 54/100 | 41.25/100 | -12.75 |

Lower is better · scoring 0.2.0-provisional.

## Metric deltas (20 changed of 35)

| metric | baseline | current | delta |
| --- | --- | --- | --- |
| complexity.cc.max.production | 12 | 2 | -10 |
| complexity.cc.p50.production | 10 | 2 | -8 |
| complexity.cc.p90.production | 12 | 2 | -10 |
| complexity.functions.production | 3 | 1 | -2 |
| duplication.density.production | 0.3881 | 0 | -0.3881 |
| duplication.density.test | not-applicable | 0 | — |
| duplication.duplicated-lines.production | 26 | 0 | -26 |
| duplication.groups.production | 1 | 0 | -1 |
| erosion.eroded-count.production | 1 | 0 | -1 |
| erosion.eroded-share.production | 0.4415 | 0 | -0.4415 |
| erosion.mass.production | 61.204 | 3.5 | -57.704 |
| graph.files | 5 | 3 | -2 |
| import-cycle.density | 0.4 | 0 | -0.4 |
| import-cycle.groups | 1 | 0 | -1 |
| import-cycle.modules | 2 | 0 | -2 |
| provider.jscpd.duplication.clone-pairs | — | 2 | — |
| zz.gained-value | not-applicable | 0.1235 | — |
| zz.lost-metric | unsupported | — | — |
| zz.state-change | unsupported | not-applicable | — |
| zz.tiny\|delta | 0.1 | 0.3 | +0.2 |

## Findings

1 new · 4 resolved · 0 persistent

### New (1)

| kind | location | summary |
| --- | --- | --- |
| graph.unresolved-import | src/Beta.php:4 | unresolved runtime 'App\Missing': no declaring file \| not in scope see facts |
### Resolved (4)

| kind | location | summary |
| --- | --- | --- |
| complexity.hotspot | src/Tangled.php:3-39 | CC 12, mass 30.602, nesting 1, SLOC 37 |
| duplication.clone-group | src/CloneA.php:1-13 | 2 copies of 105 normalized tokens |
| duplication.clone-group | src/Tangled.php:20-32 | 2 copies of 105 normalized tokens |
| import-cycle | src/CycA.php:5 | runtime import cycle over 2 module(s): src/CycA.php → src/CycB.php → src/CycA.php |