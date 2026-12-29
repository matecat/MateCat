<?php

namespace Utils\LQA\BxExG;

class Element
{

    /**
     * @var ?string
     */
    public ?string $name = null;

    /**
     * @var array<string, string>
     */
    public array $attributes = [];

    /**
     * @var Element[]
     */
    public array $children = [];

    public function correspondsTo(Element $anotherElement): bool
    {
        return $this->name === $anotherElement->name and $this->attributes === $anotherElement->attributes;
    }

    public function isG(): bool
    {
        return $this->name === 'g';
    }

    public function isExOrBx(): bool
    {
        return $this->name === 'ex' or $this->name === 'bx';
    }

    public function getTotalTagsCount(): int
    {
        $count = 1;
        $count += $this->incrementTagsCount($this);

        return $count;
    }

    private function incrementTagsCount(Element $element): int
    {
        $c = 0;

        foreach ($element->children as $child) {
            $c++;
            $c += $this->incrementTagsCount($child);
        }

        return $c;
    }

    public function hasNestedBxOrEx(): bool
    {
        return $this->searchForNestedBxOrEx($this->children);
    }

    /**
     * @param array<Element> $children
     */
    private function searchForNestedBxOrEx(array $children): bool
    {
        foreach ($children as $child) {
            if ($child->isExOrBx()) {
                return true;
            }

            return $this->searchForNestedBxOrEx($child->children);
        }

        return false;
    }
}
