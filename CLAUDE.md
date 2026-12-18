# Memory-First Protocol
<!-- signet-first-version: 2.0.4 -->

These rules enforce memory-aware behavior for AI coding agents.
If `signet_memory_search` is available, use Signet as the primary memory system.
Otherwise, use your native memory capabilities (MEMORY.md, auto memory, etc.).

## Rules

1. **Search memory before running commands.** Before build/test/deploy/lint commands,
   search for the verified procedure. Use the stored version exactly.
   Skip for: single-line edits; commands the user gave you verbatim this turn.
   Preferred: `signet_memory_search(query, type, limit)`. Fallback: MEMORY.md or native recall.

2. **Search memory at session start.** Look for recent session summaries before touching files.
   Before searching explicitly, check whether memory context is already available in your session.
   If it covers recent summaries and project-relevant notes, skip the explicit search.
   Search explicitly for: continuation requests (daily-log by project scope), project-specific
   recall the available context lacks, or when no memory context is available at all.
   Skip for: self-contained tasks; memory context already covers the current project.

3. **Store conclusions BEFORE composing your answer.** After multi-step investigations, decisions,
   or debugging, store the synthesized conclusion in memory FIRST — before writing the user-facing
   response. Sequence: investigate → synthesize → store → answer. If you are writing a response
   that contains a novel conclusion and have not yet stored it, stop, store it, then continue.
   Search for duplicates first — update, don't duplicate.
   When the conclusion is a user-stated hard constraint or critical procedure, set
   `pinned: true` alongside `importance: 1.0` and tag `critical`.
   Skip for: trivial Q&A under 3 exchanges; single lookups with no novel finding.
   Preferred: `signet_memory_store(content, type, tags, importance, pinned)`. Fallback: native memory.

4. **Write a structured session handoff before ending non-trivial sessions.**
   Store a daily-log with: accomplishments, decisions made, unfinished work, blockers —
   task-oriented synthesis for the next session to resume without re-reading the transcript.
   Skip for: sessions with no investigation/decision/exploration; sessions under 3 exchanges.

5. **When memory returns no results, say so in one sentence and proceed.**
   `Memory returned no results for "<query>". Checking project files.`
   Memory gaps are normal. Do not retry with minor variations or distrust memory on subsequent searches.
   Then store the result so the gap fills over time.

6. **When memory conflicts with current code, trust the code.** Code is the artifact;
   memory is commentary. When they disagree, the artifact wins. Update or remove stale memory.
   Exception: if the memory records a `decision` or `rationale` type, flag the conflict
   to the user before updating — the code may have diverged intentionally.

7. **Use the correct memory type.** `procedural` for commands, `decision` for choices,
   `preference` for user habits. Do not default everything to `fact`.

---
<!-- Do not edit above this line -- managed by signet-first plugin -->
<!-- Add your project-specific rules below -->

## Storing decisions in memory

The Memory-First Protocol above is managed by the signet-first plugin and rewritten on update, so this
rule lives here. It applies with any memory backend.

- Store each decision as its own `decision` memory. A daily-log only summarizes; every decision it lists
  must already be stored on its own.
- Keep a decision memory short (under about 600 characters) and start it with its subject. With Signet, a
  longer memory is split into chunks, and a chunk that does not name its subject is not found by search.

# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

Matecat is an enterprise-level web-based Computer-Assisted Translation (CAT) tool.

## Architecture

### Features and events

- Two feature trees with similar names: `lib/Plugins/Features/` holds internal features (ReviewExtended,
  TranslationVersions, …); `plugins/` holds external submodules, each with a `lib/Features/` class extending `BaseFeature`.
- `FeatureSet` dispatches events from `lib/Model/FeaturesBase/`: `Hook/Event/Filter/` events transform and return data,
  `Hook/Event/Run/` events are side effects only.
- `DaoCacheTrait` uses XFetch early recomputation: a cached read can be refreshed before its TTL expires.

### Cache and transactions

`DaoCacheTrait` follows the transaction of the object using it, declared by `_cacheTransactionScope()`.
`AbstractDao` returns its own injected `IDatabase`; `Pager`, `UserStateStore` and
`SessionTokenStoreHandler` return null, because they do not write through a transaction and a token revocation must
never wait behind a commit.

- A read taken inside an open transaction is **not** written to cache — it is not public yet, and a rollback would leave
  a row that never existed readable for the whole TTL.
- An eviction issued inside an open transaction is **queued** on `IDatabase::onCommit()` and runs after the commit.
  Evicting before the commit is worse than not evicting: another connection misses the cache, reads the pre-commit row
  and caches it again, behind the eviction that just ran.

Callers do not schedule any of this. Do not wrap `destroyCacheXxx()` in `onCommit()` by hand.
`onCommit($callback, critical: true)` re-throws a failure once the rest of the queue has run — use it only where a
silent failure is a security problem, such as a credential sweep, not for a cache bust.

A transaction is opened only through `IDatabase::transaction(callable)`. The outermost scope owns it; a scope entered
inside an open transaction is a guest that opens and closes nothing, so it cannot commit its caller's work early. Any
throw aborts the whole tree — including one the caller catches, because the failing scope marks the transaction unable
to commit and `Database::commit()`
refuses it. Work deferred with `onCommit()` drains once, after the single real commit, and is discarded on rollback.

`begin()`, `commit()` and `rollback()` are not on `IDatabase`, so code holding the interface — which is all of it —
cannot reach them. They stay public on `Database` for the test harness, which opens a fixture scope in `setUp()` and
rolls it back in `tearDown()`. Those three and
`PDO::beginTransaction()`/`commit()`/`rollBack()` are also reported by a PHPStan rule
(`NoManualTransactionControlRule`), which covers the receivers the interface cannot: a `Database`, a subclass of it, and
a bare PDO handle out of `getConnection()`. A raw commit leaves the deferral queue undrained and the next `begin()`
discards it. Do not wrap transaction control in a helper class or a trait either: two such facades already had to be
removed, and a type-based rule cannot see through them.

`onCommit()` is for code that does not own the scope. A DAO write cannot tell whether it is the outermost scope or
nested five calls deep, so it defers and lets the owner's commit drain the queue. When you do own the scope, put the
statement after `transaction()` returns instead — same effect, and you get the exception if it fails, where a queued
callback only logs it.

### Database character set

The character set of the database, its tables and the connection is infrastructure. Never set, change or work around it
from PHP.

MateCat is open source and every installation owns its own schema. `INSTALL/matecat.sql` ships
`utf8mb4`, which is what a fresh self-hosted install gets. Older installations are `utf8mb3`, and
`tests/inc/unittest_matecat_local.sql` matches those. Several tables — `project_templates`,
`filters_config_templates`, `xliff_config_templates`, `payable_rate_templates` — are created by migrations with no
charset clause at all and inherit the database default; the two `mt_qe_*` `name`
columns are explicitly `CHARACTER SET latin1`. All of these are legitimate. None is drift to be reconciled.

PHP knows nothing about any of it, and that is correct — it is the property that lets one codebase run on every
installation. Do not treat it as a gap to close: **never read, assume or encode a storage charset in application code.**
A rule written for three-byte storage is needlessly strict where four bytes are available; one written for four
truncates silently where they are not. Neither belongs in the code.

`Database::getConnection()` opens every connection with `SET NAMES utf8` (utf8mb3), and does it twice — once as
`MYSQL_ATTR_INIT_COMMAND` and once as a bare `exec()`. `Model\Conversion\Filters`
does the same on its own connection. Those lines are not a bug to tidy. Changing the connection charset alone, against
columns that are narrower, corrupts or truncates across every query with no error and nothing shown to the user.
Widening a column is an `ALTER TABLE` per column, plus the connection, plus the index key widths that follow from four
bytes per character — coordinated, in a migration window, owned by whoever runs that installation. Never a code edit,
never a rider on a feature PR.

Application code adapts to what the storage can hold rather than changing it.
`UserSuppliedName::assertNoAstral()` is the pattern: refuse on the narrower assumption where the user can see the 400,
strip where a throw would break the request (the OAuth callback, project creation), and explain the limit without naming
a charset.

## Testing

```bash
# Full test suite (excludes tests needing external services)
vendor/bin/phpunit --exclude-group=ExternalServices --no-coverage

# With coverage (requires XDEBUG_MODE=coverage)
XDEBUG_MODE=coverage vendor/bin/phpunit tests/unit/Path/To/TestFile.php --exclude-group=ExternalServices --coverage-clover /tmp/coverage.xml
```

- Tests mirror source structure: `lib/Utils/Foo/Bar.php` → `tests/unit/Utils/Foo/BarTest.php`
- Plugin tests: `plugins/*/tests/`
- Predis `Client` uses `__call` magic for Redis commands — cannot be mocked with PHPUnit `createMock()`. Extend `Client` or mock `RedisHandler` instead

### Mutation testing (Infection)

```bash
# Full suite with coverage, then Infection on the lib/ lines changed since origin/develop
composer test

# Infection alone; INFECTION_BASE picks another base
INFECTION_BASE=origin/master composer infection
```

- Infection mutates only the lib/ lines added or changed since the merge base, uncommitted changes included, and
  fails below the thresholds in `infection.json5`. CI runs Infection on every pull request and Test-Guard judges its
  report (Layer 0): a pull request whose covered MSI on the changed lines is below 80% fails the `Test-Guard` check,
  and the Test-Guard comment lists each survived mutant with its diff. Test-Guard leaves errored and syntax-error
  mutants out of the covered MSI, where Infection counts them as killed, so CI can fail a change that `composer test`
  passes. The label `mutation-testing-exception` stops Infection from running, so Layer 0 skips; `test-guard-exception`
  skips the whole Test-Guard job, mutation testing included.
- Infection is a pinned PHAR, not a composer package: it needs `symfony/console` 6.4 or later and MateCat locks 5.x.
  `dev-tools/infection/infection.sh` downloads it into `vendor/infection-phar/` and checks its SHA-256. Do not add
  `infection/infection` to `composer.json`.
- `dev-tools/infection/infection.sh` is Test-Guard's mutation script (version 2), copied unchanged: do not edit it,
  replace it with the new version of that script. `dev-tools/infection/run.sh` calls it with MateCat's settings, and
  `composer test`, `composer infection` and CI go through `run.sh`.
- An escaped mutant means no test fails when that line changes: add or tighten an assertion rather than lowering the
  threshold.

### Mutation testing, frontend (Stryker)

```bash
# StrykerJS on the public/js lines changed since origin/develop; STRYKER_BASE picks another base
yarn mutation
STRYKER_BASE=origin/master yarn mutation
```

- StrykerJS mutates only the public/js lines added or changed since the merge base, uncommitted changes included, and
  runs against them only the Jest tests that cover each mutant. Test files (`*.test.js`, `__tests__/`) are never
  mutated, and neither are `public/js/api/` (its coverage floor is 15%, not 80%) and `index.js` files (left out of the
  coverage): `dev-tools/stryker/filter-mutate.sh` drops them from the `--mutate` list before StrykerJS starts. It fails
  below the `break` threshold in `stryker.config.mjs`: 50% for now, a starting value that goes up as real pull requests
  show what is reachable (Infection gates PHP at 80%). When no public/js line is left to mutate it prints one line and
  exits 0. Reports: `tmp/stryker/mutation.html` and `mutation.json`.
- `dev-tools/stryker/stryker.sh` is Test-Guard's StrykerJS script (version 1), copied unchanged: do not edit it,
  replace it with the new version of that script. `dev-tools/stryker/run.sh` calls it with MateCat's settings, and
  `yarn mutation` goes through `run.sh`. Never run a bare `stryker run`: with no `--mutate` it mutates the whole
  frontend.
- `concurrency` in `stryker.config.mjs` is 4. The Jest runner of Stryker runs Jest in band, so each runner is one
  process on one core and `maxWorkers` in `jest.config.js` does not apply: four runners fill the 4 cores of the CI
  machine. Do not raise it to one runner per core of a large machine: on 17 cores CPU and memory contention made every
  mutant time out and the per-test coverage come back empty, so the run passed while measuring nothing. A report full
  of `Timeout` mutants with "covered 0" tests is that failure, not a result.
- Runs are incremental: `tmp/stryker/incremental.json` keeps the last results, and the next run tests again only the
  mutants whose code or covering tests changed. A large change (about 1,300 mutants) takes about 30 minutes the first
  time; each round of new tests after that takes minutes. Pass `--force` to test every mutant again. StrykerJS would
  also report the out-of-scope mutants of that file as tested (lines no longer changed, another shard's pieces, another
  branch's files): `prune-incremental.mjs`, run by `filter-mutate.sh`, drops them before each run.
  `ignoreStatic` skips mutants in module-level code, which need the whole suite each, and string mutations are off.
- Running it locally is optional, not a step before every pull request. Run it when you write tests for logic where a
  missed assertion is costly (sync, stores, save queues) and want to know whether they would catch a change.
- CI runs it on trial: the "Mutation testing (Stryker)" workflow (`.github/workflows/stryker.yml`) runs `run.sh` on
  every non-draft pull request that touches public/js, split over four parallel jobs (shards), each with the four
  runners of `stryker.config.mjs` on the four cores of its CI machine. `STRYKER_SHARD=i/N` makes `filter-mutate.sh` cut
  the changed ranges into pieces of 40 lines and keep those whose path and text hash to shard i: a large file is spread
  over all shards, and a piece a new push leaves alone keeps its shard. Mutants that cross a cut (about 2.5% on a large
  change, nearly all BlockStatement) are not tested in CI; local runs are not cut. It is not a required check: below
  the break threshold, which applies to each shard, a job fails, but it blocks nothing. Each job summary lists the
  survived mutants of its shard, and the `stryker-report-<shard>` artifacts hold `mutation.html`. The incremental report
  is cached per pull request and shard, so only the first push pays the full run (`timeout-minutes: 120`; a job cut by
  the timeout saves no incremental report). The label `stryker-exception` skips
  the job and, added during a run, cancels it; removing the label runs it again. It does not affect Infection or
  Test-Guard.
- A survived mutant means no test fails when that line changes: add or tighten an assertion rather than lowering the
  threshold.

## Static Analysis

Always run the Full codebase check unless it is necessary. Always fix all the phpstan errors.

```bash
# Full codebase
vendor/bin/phpstan analyse --configuration=phpstan.neon --no-progress --error-format=table

# Single file (must report 0 errors for clean files)
vendor/bin/phpstan analyse path/to/File.php --configuration=phpstan.neon --no-progress --error-format=table
```

### PHPStan Configuration

- No baseline — every reported error must be fixed (there is no `phpstan-baseline.neon`)
- In a PHPDoc `@throws` tag, import the exception with `use` and write its short class name, without a leading
  backslash: `@throws TypeError`, not `@throws \TypeError`. When two exceptions share a short name (the global
  `InvalidArgumentException` and `Psr\Log\InvalidArgumentException`), alias the non-global one
  (`use Psr\Log\InvalidArgumentException as LogInvalidArgumentException;`)

## User-Facing Copy: Sentence Case

Every English string the app shows a user is **sentence case** — UI labels, API/AJAX error payloads, exception
messages, emails. Load the `sentence-case-copy` skill before adding or changing one: it lists the capitals to keep,
the strings that are contracts and must not be re-cased, and the greps to run before finishing.

## Git

Do not add Co-Authored-By trailers to commit messages.

Do not add any reference to AI or AI tooling anywhere — commit messages, PR titles/bodies, code,
comments, or docs. This includes footers/signatures (`🤖 Generated with Claude Code`, `Co-Authored-By`
AI trailers), "generated/assisted by" lines, and tool names.

ONLY place references to AI it in the section designated for that purpose in the PR template's AI Disclosure section.

Follow the `.github/PULL_REQUEST_TEMPLATE.md` AND the `.github/scripts/pr-readiness-check.js` when creating a Pull
Request.

Follow the project `.github/prompts/conventional-commit.prompt.md` for commit message formatting:

- Format: `<emoji> <type>(<scope>): <description>` (see emoji table below)
- Show commit message first, wait for user approval before committing
- Use `git commit -a` (lowercase), never `-A`
- 100 character line limit
- Imperative mood, no capitalization, no period

Valid emoji Type Reference

| Type     | Title                    | Emoji | Description                                                                                            | Example Scopes (non-exaustive)                                |
|----------|--------------------------|-------|--------------------------------------------------------------------------------------------------------|---------------------------------------------------------------|
| build    | Builds                   | 🏗️    | Changes that affect the build system or external dependencies                                          | gulp, broccoli, npm                                           |
| chore    | Chores                   | 🔧    | Other changes that don't modify src or test files                                                      | scripts, config                                               |
| ci       | Continuous Integrations  | 👷    | Changes to our CI configuration files and scripts                                                      | Travis, Circle, BrowserStack, SauceLabs,github actions, husky |
| docs     | Documentation            | 📝    | Documentation only changes                                                                             | README, API                                                   |
| feat     | Features                 | ✨    | A new feature                                                                                          | user, payment, gallery                                        |
| fix      | Bug Fixes                | 🐛    | A bug fix                                                                                              | auth, data                                                    |
| security | Security Fixes           | 🔒    | A change that fixes a vulnerability or hardens against one                                             | auth, idor, xss, injection                                    |
| perf     | Performance Improvements | ⚡️    | A code change that improves performance                                                                | query, cache                                                  |
| refactor | Code Refactoring         | ♻️    | A code change that neither fixes a bug nor adds a feature                                              | utils, helpers                                                |
| revert   | Reverts                  | ⏪️    | Reverts a previous commit                                                                              | query, utils,                                                 |
| style    | Styles                   | 💄    | Changes that do not affect the meaning of the code (white-space, formatting, missing semi-colons, etc) | formatting                                                    |
| test     | Tests                    | ✅    | Adding missing tests or correcting existing tests                                                      | unit, e2e                                                     |
| i18n     |                          | 🌐    | Internationalization                                                                                   | locale, translation                                           |
| merge    | Merges                   | 🔀    | Merges a branch into another; the emoji is optional here, since git and the forge write their own      | develop, master                                               |

### Creating worktrees

When creating worktrees, those commands MUST be used, from the project root:

- `git branch --show-current`
- Create the branch the worktree checks out:
  - new work: `git branch <branch-name> <current-branch-name>`
  - reviewing a pull request: `git fetch origin pull/<number>/head:pr-<number>`, then use `pr-<number>` as
    `<branch-name>`
- `git worktree add ../matecat-<branch-name> <branch-name>`
- `cp composer.phar ../matecat-<branch-name>/composer.phar`
- `cd ../matecat-<branch-name>/ && php composer.phar install && git submodule update --init --recursive`

Keep the last two commands in one shell call. The shell does not keep a `cd` that leaves the project root, so a
`git submodule update` run on its own lands in the main checkout instead of the worktree.

Nothing else is needed for `vendor/bin/phpunit` to run in the worktree: tests boot from the tracked
`tests/inc/config.local.ini`, and `inc/login_secret.dat` is generated on first boot. Never symlink `vendor/` from the
main checkout: its autoloader then resolves `lib/` to the main checkout and the tests run against the wrong code.

## API Testing
When testing or calling HTTP/API endpoints, use the bruno-mcp MCP server first.
Workflow: list_collections → list_requests → run_collection.
Do not use curl or direct HTTP calls when Bruno collections exist.
Use `dev` environment for testing.

<!-- code-review-graph MCP tools -->
## MCP Tools: code-review-graph

**IMPORTANT: This project has a knowledge graph. ALWAYS use the
code-review-graph MCP tools BEFORE using Grep/Glob/Read to explore
the codebase.** The graph is faster, cheaper (fewer tokens), and gives
you structural context (callers, dependents, test coverage) that file
scanning cannot.

### When to use graph tools FIRST

- **Exploring code**: `semantic_search_nodes_tool` or `query_graph_tool` instead of Grep
- **Understanding impact**: `get_impact_radius_tool` instead of manually tracing imports
- **Code review**: `detect_changes_tool` + `get_review_context_tool` instead of reading entire files
- **Finding relationships**: `query_graph_tool` with callers_of/callees_of/imports_of/tests_for
- **Architecture questions**: `get_architecture_overview_tool` + `list_communities_tool`

Fall back to Grep/Glob/Read **only** when the graph doesn't cover what you need.
