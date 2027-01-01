<?php

namespace Model\Xliff\DTO;

use Exception;

interface XliffRuleInterface
{

    /**
     * @return string[]
     * @throws Exception
     */
    public function getStates(?string $type = null): array;

    public function isNoStateRule(): bool;

    public function isLocked(): bool;

    /**
     * @throws Exception
     */
    public function asEditorStatus(): string;

    public function isTranslated(string $source, string $target): bool;

    /**
     * @throws Exception
     */
    public function asMatchType(): string;

    /**
     * @param array<string, int|float> $payable_rates
     *
     * @throws Exception
     */
    public function asStandardWordCount(int $raw_word_count, array $payable_rates): float;

    /**
     * @param array<string, int|float> $payable_rates
     *
     * @throws Exception
     */
    public function asEquivalentWordCount(int $raw_word_count, array $payable_rates): float;

}