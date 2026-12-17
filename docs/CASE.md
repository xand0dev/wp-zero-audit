# Case: WP Zero Audit

A WordPress plugin that audits a public website from the outside, as an anonymous visitor, and returns 18 checks
with `pass / warn / fail / skipped`, evidence and a recommendation. Built by three AI coding agents in parallel;
I was the tech lead: I set the requirements and boundaries, decided at every gate and did every merge.

## Problem

Before an agency talks to a prospect, it needs a quick first look at the prospect's site without admin access
(the same starting point as DevOut's Free AI Audit). The tool must be safe to point at someone else's site:
passive GET requests only, explicit permission, no way to turn the form into an attack tool.

## Process

Six SDD stations (01 Plan, 02 Design, 03 Build, 04 Test, 05 Deploy, 06 Maintain), each gate closed by my "ok".
01–04 are done.

- **Gates before code:** [intent v1.1](intent.md) with boundaries B1–B9 and a Definition of Done, then a JSON Schema
  [contract](../contracts/README.md) and two ADRs. An AI session drafted them; I edited and approved them.
- **Build:** three Claude Code agents (`lane/checks`, `lane/ui`, `lane/ci`), each in its own git worktree, each
  allowed only its own folders ([AGENTS.md](../AGENTS.md)), test first. An orchestrator session relayed their
  questions; I answered them.
- **Review:** Codex, in a read-only sandbox, reviewed PRs #1–#3 against a fixed checklist and its comments are on
  the PRs. PR #4 (17 lines, UI note with a test) went in with CI only.

## Numbers

| From git, GitHub and CI | |
|---|---|
| First commit → last PR merged | 21:49 → 23:00 (UTC+2), 71 min; spec work before the first commit is not counted |
| Commits on `main` up to the last PR merge | 64, including 4 merges |
| Pull requests | 4, all merged by me |
| Tests | PHPUnit 219 tests / 1085 assertions, Jest 34; network mocked in all tests |
| Static checks | PHPCS (WordPress Coding Standards), ESLint, contract validation, boundary script: all clean |

| Station 04, 18.12.2026, three sites with the owner's permission | |
|---|---|
| Fast endpoint | 1.0 s / 1.0 s / 3.3 s; 2 / 2 / 6 requests to the site (limit 20), 4 DNS lookups each |
| `http://localhost` | `400 wpzero_target_not_public` |

## Decisions I made as tech lead

- **SSRF boundary B8 is mandatory:** the target must resolve to a public IP, re-checked on every redirect hop.
- **Two endpoints:** PageSpeed without a key answers in 10–30 s and PHP `max_execution_time` is often 30 s, so
  `/audit` (15 s budget) returns the fast checks and `/audit/pagespeed` (25 s timeout) runs separately
  ([ADR 0002](adr/0002-rest-contract.md)).
- **Node 26 in CI:** the first CI run on PR #2 failed at `npm ci` (lockfile from npm 11, Node 22 ships npm 10).
  The orchestrator reproduced it locally; I chose to pin Node 26 in `.nvmrc` and CI.
- **AGENTS.md rule 8:** on PR #1 Jest was green while the webpack build was red (imports without `.js` in a
  `"type": "module"` project). The UI agent proposed a rule; I approved it for all lanes: `.js` in imports,
  `npm run build` before every PR.

## What the review caught

- **PR #1:** PageSpeed evidence was hidden whenever metrics were present. Fixed with a regression test.
- **PR #2:** the boundary script was case-sensitive (`WP_REMOTE_POST()` slipped through) and its HTTP-client
  exception was too broad. Fixed with 5 tests for the script. The Playground finding was deferred as TD3.
- **PR #3:** consent sent as the string `"true"` passed; PageSpeed could follow redirects; a refused redirect with
  `user:pass@` could leak into evidence; HTTP 500 gave `pass`. Each has a `fix(checks)` commit in the PR.

## Limits

- A prototype for a first look, not a pentest ([ADR 0001](adr/0001-passive-audit-only.md)).
- Verified only locally in wp-env and on three permitted sites. PageSpeed returned 429 (no key) on all three.
- PR #1 was merged before the CI workflow existed; its code is covered by CI on `main` since.
- No Public Suffix List: on `xand0dev.github.io` the SPF record of `github.io` was counted as the site's.
- Debt in [tech-debt.md](tech-debt.md): Playground demo without a build (TD3), DNS rebinding window (TD5),
  IPv6-only sites (TD6).

## Next steps

1. Release workflow with a built ZIP so the Playground demo works (TD3).
2. Pin the checked IP for the request (`CURLOPT_RESOLVE`) to close the rebinding window (TD5, TD8).
3. Public Suffix List for the SPF/DMARC fallback; IPv6-only sites (TD6).
