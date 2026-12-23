<?php

namespace Matecat\TestHelpers;

use Model\FeaturesBase\FeatureSet;
use RuntimeException;

/**
 * Fails on one event class, so tests can drive the controller's dispatch-failure branches. Anything else
 * keeps the real (empty feature list) behaviour.
 */
class FailingFeatureSet extends FeatureSet
{
    public string $failOn = '';

    public function dispatch(object $event): object
    {
        if ($this->failOn !== '' && $event instanceof $this->failOn) {
            throw new RuntimeException('feature handler blew up');
        }

        return parent::dispatch($event);
    }
}
