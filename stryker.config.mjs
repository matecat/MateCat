// StrykerJS (mutation testing of the frontend). Run it with `yarn mutation`, which goes
// through dev-tools/stryker/run.sh and mutates only the lines of public/js changed since
// origin/develop: a bare `stryker run` would mutate the whole frontend, which takes hours.
/** @type {import('@stryker-mutator/api/core').PartialStrykerOptions} */
export default {
  packageManager: 'yarn',
  testRunner: 'jest',
  jest: {
    projectType: 'custom',
    configFile: 'jest.config.js',
    // Only the tests that cover a mutant run against it.
    enableFindRelatedTests: true,
  },
  coverageAnalysis: 'perTest',
  // Each runner is one Jest process on one core: @stryker-mutator/jest-runner always runs Jest with
  // runInBand, so maxWorkers in jest.config.js does not apply. Four runners fill the 4 cores of the
  // CI machine. Stryker's default of one runner per core on a 17-core machine made every mutant time
  // out with empty per-test coverage (CPU and memory contention), a score that measures nothing.
  concurrency: 4,
  timeoutMS: 10000,
  // A static mutant (module-level code, run once on import) can only be tested by re-running the
  // whole suite: on a large change they are a few percent of the mutants and most of the time.
  ignoreStatic: true,
  // The sandbox copies the project: leave out what the Jest suite never reads.
  ignorePatterns: [
    '/vendor',
    '/lib',
    '/tests',
    '/plugins',
    '/docker',
    '/storage',
    '/local_storage',
    '/MateCat-docs',
    '/INSTALL',
    '/migrations',
    '/public/build',
    '/tmp',
  ],
  tempDirName: 'tmp/stryker/.stryker-tmp',
  // Keeps the results of the last run and, on the next one, tests again only the mutants whose
  // code or covering tests changed: a large change pays the full run once, then each round of new
  // tests takes minutes. Delete the file, or pass --force, to test every mutant again.
  incremental: true,
  incrementalFile: 'tmp/stryker/incremental.json',
  // A changed message, label or log text is not behaviour a test should pin down: string mutants
  // were most of the noise in the survivors.
  mutator: {excludedMutations: ['StringLiteral']},
  jsonReporter: {fileName: 'tmp/stryker/mutation.json'},
  htmlReporter: {fileName: 'tmp/stryker/mutation.html'},
  // Starting values while mutation testing is new to the frontend: below 50% the run fails. Raise
  // break as the score of real pull requests shows what is reachable (Infection gates PHP at 80%).
  thresholds: {high: 80, low: 60, break: 50},
}
