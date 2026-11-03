-- trellis-php hardening: the repository identity no longer takes its label from
-- the audited manifest's `name` (a pull request could rename the package and
-- escape its baseline). The label is now the basename of the root; the hash of
-- the canonical root is unchanged. Relabel the rows written before, so an
-- existing history keeps its baseline: `replace(root, rtrim(root, <root
-- without '/'>), '')` is the text after the last '/' of the POSIX root.

UPDATE audit_runs
SET repo_identity = replace(repo_root, rtrim(repo_root, replace(repo_root, '/', '')), '')
    || substr(repo_identity, instr(repo_identity, '#'))
WHERE instr(repo_identity, '#') > 0;
