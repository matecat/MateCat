<?php

declare(strict_types=1);

namespace Model\FeaturesBase\Hook\Event\Filter;

use Model\FeaturesBase\Hook\FilterEvent;
use Utils\OutsourceTo\Translated;
use Utils\Session\SessionStore;

/**
 * Lets a plugin replace the provider of the outsource quotes with its own, built on the same session store.
 *
 * @see \Controller\API\App\OutsourceToController::getOutsourceService() — dispatch site
 */
final class OutsourceProviderEvent extends FilterEvent
{
    public static function hookName(): string
    {
        return 'outsourceProvider';
    }

    public function __construct(
        private Translated $provider,
        private readonly SessionStore $session,
    ) {
    }

    public function getFilterable(): Translated
    {
        return $this->provider;
    }

    public function setFilterable(Translated $provider): void
    {
        $this->provider = $provider;
    }

    public function getSession(): SessionStore
    {
        return $this->session;
    }
}
