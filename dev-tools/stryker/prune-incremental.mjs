// Called by filter-mutate.sh before StrykerJS starts. With --incremental and a narrowed --mutate,
// StrykerJS keeps the out-of-scope mutants of the incremental report and reports them as if this
// run had tested them. Out of scope are lines a later push no longer changes, pieces another shard
// now owns, and on a developer machine the files of another branch. This keeps only the mutants
// that lie inside one of this run's ranges; the others are tested again if they come back in scope.
//
// Usage: node prune-incremental.mjs <incremental report> <ranges>
// The ranges are those of --mutate (path:start-end,...), the paths as stryker.sh writes them, each
// glob character in a class of its own ([*]) and a leading "!" behind "./".
/* global console, process, Map */
import {existsSync, readFileSync, writeFileSync} from 'node:fs'

const [file, list = ''] = process.argv.slice(2)
if (!file || !existsSync(file)) process.exit(0)

const scope = new Map()
for (const range of list.split(',').filter(Boolean)) {
  const at = range.lastIndexOf(':')
  const path = range
    .slice(0, at)
    .replace(/\[(.)\]/g, '$1')
    .replace(/^\.\//, '')
  const [start, end] = range
    .slice(at + 1)
    .split('-')
    .map(Number)
  if (!scope.has(path)) scope.set(path, [])
  scope.get(path).push([start, end])
}

const report = JSON.parse(readFileSync(file, 'utf8'))
let dropped = 0
for (const [path, result] of Object.entries(report.files ?? {})) {
  const own = scope.get(path) ?? []
  const kept = result.mutants.filter(({location}) =>
    own.some(
      ([start, end]) =>
        start <= location.start.line && location.end.line <= end,
    ),
  )
  dropped += result.mutants.length - kept.length
  if (kept.length === 0) delete report.files[path]
  else result.mutants = kept
}

if (dropped > 0) {
  writeFileSync(file, JSON.stringify(report))
  console.log(
    `Incremental report: ${dropped} mutants out of this run's scope left out.`,
  )
}
