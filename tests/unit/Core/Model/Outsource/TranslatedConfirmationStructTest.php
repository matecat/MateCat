<?php

namespace Matecat\Core\Model\Outsource;

use Matecat\TestHelpers\AbstractTest;
use Model\Outsource\TranslatedConfirmationStruct;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Utils\Registry\AppConfig;

#[CoversClass(TranslatedConfirmationStruct::class)]
class TranslatedConfirmationStructTest extends AbstractTest
{
    private string $otsUrl;

    protected function setUp(): void
    {
        parent::setUp();
        $this->otsUrl = AppConfig::$TRANSLATED_OTS_URL;
        AppConfig::$TRANSLATED_OTS_URL = 'https://ots.staging.translated.com/ots';
    }

    protected function tearDown(): void
    {
        AppConfig::$TRANSLATED_OTS_URL = $this->otsUrl;
        parent::tearDown();
    }

    #[Test]
    public function theReviewLinkIsTheCustomerAreaOfTheEnvironmentOnTheProject(): void
    {
        self::assertSame('https://ots.staging.translated.com/ots?pid=9001', TranslatedConfirmationStruct::reviewOrderLink(9001));
    }

    #[Test]
    public function aConfirmationLinksItsOwnProject(): void
    {
        $confirmation = new TranslatedConfirmationStruct();
        $confirmation->quote_pid = '4321';

        self::assertSame('https://ots.staging.translated.com/ots?pid=4321', $confirmation->getReviewOrderLink());
    }
}
