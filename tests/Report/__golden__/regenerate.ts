// Golden regeneration, step 2 of 2 (docs/parity/report.md §4): render the
// serialized catalogue with upstream's own renderers (trellis @ 5dc9442,
// src/report/*.ts, zod 4.4.3) and write the golden files.
//
// Run from a scratch copy of upstream's src/contract, src/report and
// src/providers (plus a stub src/index.ts exporting VERSION and a
// node_modules with zod@4.4.3) — never from inside trellis-php:
//
//   bun run regenerate.ts <cases.json> <trellis-php>/tests/Report/__golden__
import { mkdirSync, writeFileSync } from "node:fs";
import { join } from "node:path";
import { renderAuditJson } from "./src/report/audit-json.ts";
import { renderAuditMarkdown } from "./src/report/audit-markdown.ts";
import { renderAuditTerminal } from "./src/report/audit-terminal.ts";
import { renderComparisonMarkdown, renderComparisonTerminal } from "./src/report/compare-render.ts";

const [input, outDir] = process.argv.slice(2);
const cases = JSON.parse(await Bun.file(input).text());
mkdirSync(join(outDir, "audit"), { recursive: true });
mkdirSync(join(outDir, "compare"), { recursive: true });
for (const c of cases.audits) {
	writeFileSync(join(outDir, "audit", `${c.name}.terminal.txt`), renderAuditTerminal(c.report, c.options));
	writeFileSync(join(outDir, "audit", `${c.name}.md`), renderAuditMarkdown(c.report, c.options));
	writeFileSync(join(outDir, "audit", `${c.name}.json`), renderAuditJson(c.report));
}
for (const c of cases.comparisons) {
	writeFileSync(
		join(outDir, "compare", `${c.name}.terminal.txt`),
		renderComparisonTerminal(c.comparison, c.baseline, c.current, c.options),
	);
	writeFileSync(
		join(outDir, "compare", `${c.name}.md`),
		renderComparisonMarkdown(c.comparison, c.baseline, c.current, c.options),
	);
}
console.log(`rendered ${cases.audits.length} audit and ${cases.comparisons.length} comparison cases`);
