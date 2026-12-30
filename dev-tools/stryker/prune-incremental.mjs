// Called by filter-mutate.sh before StrykerJS starts. With --incremental and a narrowed --mutate,
// StrykerJS keeps the out-of-scope mutants of the incremental report and reports them as if this
// run had tested them. Out of scope are lines a later push no longer changes, pieces another shard
// now owns, and on a developer machine the files of another branch. This keeps only the mutants
// that lie inside one of this run's ranges; the others are tested again if they come back in scope.
//
// The report holds the lines of the previous run, the ranges those of the current files. Each kept
// mutant is first moved to its current lines through a line diff of the source the report stored
// against the file on disk, as StrykerJS does next; a mutant whose lines changed or went away is
// dropped and tested again. Without that, a mutant that lines inserted above it moved out of this
// shard could still match its old lines here and be scored in two shards.
//
// Usage: node prune-incremental.mjs <incremental report> <ranges>
// The ranges are those of --mutate (path:start-end,...), the paths as stryker.sh writes them, each
// glob character in a class of its own ([*]) and a leading "!" behind "./". Paths are relative to
// the current directory, the root of the repository.
/* global console, process, Map */
import {existsSync, readFileSync, writeFileSync} from 'node:fs'
import DiffMatchPatch from 'diff-match-patch'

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

// Maps each line of before that is unchanged in after to its line there, from 1.
const lineMap = (before, after) => {
  const dmp = new DiffMatchPatch()
  const {chars1, chars2} = dmp.diff_linesToChars_(before, after)
  const map = new Map()
  let oldLine = 1
  let newLine = 1
  for (const [operation, lines] of dmp.diff_main(chars1, chars2, false)) {
    if (operation === 0) {
      for (let i = 0; i < lines.length; i++) map.set(oldLine + i, newLine + i)
    }
    if (operation !== 1) oldLine += lines.length
    if (operation !== -1) newLine += lines.length
  }
  return map
}

const report = JSON.parse(readFileSync(file, 'utf8'))
let dropped = 0
for (const [path, result] of Object.entries(report.files ?? {})) {
  const own = scope.get(path) ?? []
  const current =
    own.length > 0 && existsSync(path) ? readFileSync(path, 'utf8') : null
  const moved = current === null ? null : lineMap(result.source ?? '', current)
  const kept = result.mutants.filter(({location}) => {
    const start = moved?.get(location.start.line)
    const end = moved?.get(location.end.line)
    if (start === undefined || end === undefined) return false
    return own.some(([from, to]) => from <= start && end <= to)
  })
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
