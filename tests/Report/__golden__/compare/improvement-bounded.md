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
| … | | | +17 more |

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
| … | | +2 more |