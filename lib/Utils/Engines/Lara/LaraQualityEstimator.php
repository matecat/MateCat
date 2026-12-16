<?php

declare(strict_types=1);

namespace Utils\Engines\Lara;

use Exception;
use Lara\QualityEstimationResult;
use Model\DataAccess\IDatabase;
use Psr\Log\LoggerInterface;
use Throwable;
use Utils\Engines\EngineInterface;
use Utils\Engines\EnginesFactory;
use Utils\Engines\Lara;
use Utils\Engines\Results\MyMemory\GetMemoryResponse;
use Utils\Engines\Results\MyMemory\Matches;

/**
 * Scores the first MT match with Lara quality estimation, paid by the engine owner's Lara engine.
 *
 * Example: after $estimator->scoreIfRequested($mtEngine, $response, $engineConfig),
 * $response->matches[0]->score holds the Lara score, such as 0.83.
 */
class LaraQualityEstimator
{
    /**
     * Example: new LaraQualityEstimator($database, LoggerFactory::getLogger('engines'));
     */
    public function __construct(
        private readonly IDatabase $database,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Sets the Lara score on the first match.
     * An active Lara engine scores with its own client, the one that just translated; any other
     * engine is scored with its owner's active Lara engine. Without one, or when the lookup or Lara
     * fails, the score stays null and a warning is logged: this method never throws, so a failed
     * score never loses the translation.
     *
     * Example: $estimator->scoreIfRequested($mtEngine, $response, ['include_score' => true, 'source' => 'en-US',
     * 'target' => 'it-IT', 'segment' => 'Hello']);
     *
     * @param array<string, mixed> $engineConfig
     */
    public function scoreIfRequested(EngineInterface $mtEngine, GetMemoryResponse $response, array $engineConfig): void
    {
        $match = $this->firstScorableMatch($response, $engineConfig);
        if ($match === null) {
            return;
        }

        // The project's Purfect model, or 2 without an MT QE workflow, as ModernMT QE used before v5.0.13.
        $purfectVersion = (string)($engineConfig['mt_qe_engine_id'] ?? '2');

        $result = $this->estimate($mtEngine, $match, $engineConfig, $purfectVersion);
        if ($result === null) {
            return;
        }

        $match->score = $result->getScore();

        $this->logger->debug('MT quality estimation score added', [
            'score' => $match->score,
            'purfect_version' => $purfectVersion,
        ]);
    }

    /**
     * Returns the first match of the response, when it can be scored; null when no score is wanted
     * or there is nothing to score.
     *
     * Example: a 500 response, or a match whose translation is empty or only blanks, gives null:
     * Lara would bill a score for a translation that holds no words.
     *
     * @param array<string, mixed> $engineConfig
     */
    private function firstScorableMatch(GetMemoryResponse $response, array $engineConfig): ?Matches
    {
        $match = $response->matches[0] ?? null;

        if (empty($engineConfig['include_score'])
            || $response->responseStatus >= 400
            || $match === null
            || self::isBlank($match->raw_translation)
        ) {
            return null;
        }

        return $match;
    }

    /**
     * Tells whether a text holds no words: empty, or only blanks. Blanks are the ASCII ones
     * (form feed included) and every Unicode space, such as the no-break space, which trim()
     * keeps.
     *
     * Example: isBlank("\u{00A0}\f ") is true; isBlank(' ciao ') is false.
     */
    private static function isBlank(string $text): bool
    {
        // Text that is not valid UTF-8 makes preg_match() return false: it is not blank.
        return preg_match('/^[\s\p{Z}]*$/u', $text) === 1;
    }

    /**
     * Asks Lara to score the match. Returns null when no Lara engine is found or the call fails (both
     * logged as a warning), and when Lara answers without a single score.
     *
     * Example: for "Hello" translated as "Ciao", Lara can answer a QualityEstimationResult with score 0.83.
     *
     * @param array<string, mixed> $engineConfig
     */
    private function estimate(EngineInterface $mtEngine, Matches $match, array $engineConfig, string $purfectVersion): ?QualityEstimationResult
    {
        $engineRecord = $mtEngine->getEngineRecord();

        try {
            $laraEngine = $mtEngine instanceof Lara && $engineRecord->active
                ? $mtEngine
                : $this->findOwnerLaraEngine($engineRecord->uid);

            if ($laraEngine === null) {
                $this->logger->warning(
                    'MT quality estimation skipped: the engine owner has no active Lara engine',
                    ['uid' => $engineRecord->uid, 'engine_id' => $engineRecord->id]
                );

                return null;
            }

            $result = $laraEngine->getLaraClient()->qualityEstimation(
                $engineConfig['source'] ?? '',
                $engineConfig['target'] ?? '',
                $engineConfig['segment'] ?? '',
                $match->raw_translation,
                $purfectVersion
            );

            return $result instanceof QualityEstimationResult ? $result : null;
        } catch (Throwable $exception) {
            // The translation is already paid for: a failed score must never lose it.
            $this->logger->warning(
                'MT quality estimation failed',
                [
                    'uid' => $engineRecord->uid,
                    'engine_id' => $engineRecord->id,
                    'error' => $exception->getMessage(),
                    'code' => $exception->getCode(),
                ]
            );

            return null;
        }
    }

    /**
     * Finds the owner's active Lara engine, built fresh for this run; tests override it.
     *
     * @throws Exception
     */
    protected function findOwnerLaraEngine(?int $uid): ?Lara
    {
        return EnginesFactory::getActiveInstanceByUserAndClass($uid, $this->database, Lara::class);
    }
}
