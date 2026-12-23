<?php

namespace Controller\API\App;

use ArrayObject;
use Controller\Abstracts\AbstractStatefulKleinController;
use Controller\API\Commons\Validators\LoginValidator;
use Exception;
use InvalidArgumentException;
use Model\FeaturesBase\Hook\Event\Filter\OutsourceProviderEvent;
use ReflectionException;
use TypeError;
use Utils\OutsourceTo\Translated;
use Utils\Registry\AppConfig;

/**
 * Stateful by declaration because it is stateful in fact: the outsource quote cart lives in the
 * session and is read back on a later request by Controller\Views\OutsourceTo\AbstractController.
 *
 * This used to extend KleinController — declared stateless — and got its session as a side effect of
 * constructing Utils\OutsourceTo\Translated, whose constructor called sessionStart(). That made a
 * stateless endpoint issue a PHPSESSID cookie from a constructor, and put the session outside the
 * store abstraction where nothing could see it. The session is now opened by the framework, for a
 * controller that admits it needs one.
 */
class OutsourceToController extends AbstractStatefulKleinController
{

    protected function registerValidators(): void
    {
        $this->appendValidator(new LoginValidator($this));
    }

    /**
     * @throws ReflectionException
     * @throws Exception
     * @throws TypeError
     */
    public function outsource(): void
    {
        $request = $this->validateTheRequest();
        $pid = $request['pid'];
        $ppassword = $request['ppassword'];
        $currency = $request['currency'];
        $timezone = $request['timezone'];
        $fixedDelivery = $request['fixedDelivery'];
        $typeOfService = $request['typeOfService'];
        $jobList = $request['jobList'];
        $orderPage = $request['orderPage'];

        $outsourceTo = $this->getOutsourceService($orderPage);
        $outsourceTo->setPid($pid)
            ->setPpassword($ppassword)
            ->setCurrency($currency)
            ->setTimezone($timezone)
            ->setJobList($jobList)
            ->setFixedDelivery($fixedDelivery)
            ->setTypeOfService($typeOfService)
            ->setUser($this->user)
            ->setFeatures($this->featureSet)
            ->performQuote();

        /*
         * Example:
         *
         *   $client_output = array (
         *       '5901-6decb661a182' =>
         *               array (
         *                       'id' => '5901-6decb661a182',
         *                       'quantity' => '1',
         *                       'name' => 'MATECAT_5901-6decb661a182',
         *                       'quote_pid' => '11180933',
         *                       'source' => 'it-IT',
         *                       'target' => 'en-GB',
         *                       'price' => '12.00',
         *                       'words' => '120',
         *                       'show_info' => '0',
         *                       'delivery_date' => '2014-04-29T15:00:00Z',
         *               ),
         *   );
         */
        $this->response->json([
            'code' => 1,
            'errors' => [],
            // a panel that cannot open the order page would send the keys of the quotes elsewhere
            'data' => $orderPage ? array_values($outsourceTo->getQuotesResult()) : self::withoutQuoteKeys(array_values($outsourceTo->getQuotesResult())),
            'return_url' => [
                'url_ok' => $outsourceTo->getOutsourceLoginUrlOk(),
                'url_ko' => $outsourceTo->getOutsourceLoginUrlKo(),
                'confirm_urls' => $outsourceTo->getOutsourceConfirmUrl(),
                'order_url' => AppConfig::$TRANSLATED_ORDER_URL,
            ]
        ]);
    }

    /**
     * The quotes without the keys that open them on the order page of translated.com
     */
    private static function withoutQuoteKeys(mixed $value): mixed
    {
        if ($value instanceof ArrayObject) {
            $value = $value->getArrayCopy();
        }

        if (!is_array($value)) {
            return $value;
        }

        unset($value['quote_k'], $value['r_quote_k']);

        return array_map(self::withoutQuoteKeys(...), $value);
    }

    /**
     * Testability/extension seam: isolates the external quote-service construction so tests can
     * inject a stub returning canned quote data instead of firing a live outbound HTTP call.
     *
     * A plugin may replace the provider through the outsourceProvider hook, for a panel that opens the order page: an
     * older panel, still open in a tab, gets the quotes it can buy.
     *
     * @throws Exception
     */
    protected function getOutsourceService(bool $orderPage): Translated
    {
        $session = $this->sessionStore();
        if (!$orderPage) {
            return new Translated($session);
        }

        $event = new OutsourceProviderEvent(new Translated($session), $session);
        $this->featureSet->dispatch($event);

        return $event->getFilterable();
    }

    /**
     * @return array<string, mixed>
     * @throws InvalidArgumentException
     */
    private function validateTheRequest(): array
    {
        $pid = filter_var($this->request->param('pid'), FILTER_SANITIZE_SPECIAL_CHARS);
        $ppassword = filter_var($this->request->param('ppassword'), FILTER_SANITIZE_SPECIAL_CHARS, ['flags' => FILTER_FLAG_STRIP_LOW | FILTER_FLAG_STRIP_HIGH]);
        $currency = filter_var($this->request->param('currency'), FILTER_SANITIZE_SPECIAL_CHARS);
        $timezone = filter_var($this->request->param('timezone'), FILTER_SANITIZE_SPECIAL_CHARS);
        $fixedDelivery = filter_var($this->request->param('fixedDelivery'), FILTER_SANITIZE_NUMBER_INT);
        $typeOfService = filter_var($this->request->param('typeOfService'), FILTER_SANITIZE_SPECIAL_CHARS);
        $orderPage = filter_var($this->request->param('orderPage'), FILTER_VALIDATE_BOOLEAN);
        $jobList = filter_var($this->request->param('jobs'), FILTER_SANITIZE_SPECIAL_CHARS, ['flags' => FILTER_REQUIRE_ARRAY | FILTER_FLAG_STRIP_LOW | FILTER_FLAG_STRIP_HIGH]);

        if (empty($pid)) {
            throw new InvalidArgumentException("No id project provided", -1);
        }

        if (empty($ppassword)) {
            throw new InvalidArgumentException("No project password provided", -2);
        }

        /**
         * The Job List form
         *
         * <pre>
         * Ex:
         *   [
         *      0 => [
         *          'id' => 5901,
         *          'jpassword' => '6decb661a182',
         *      ],
         *   ];
         * </pre>
         */
        if (empty($jobList)) {
            throw new InvalidArgumentException("No job list provided", -3);
        }

        if (empty($currency)) {
            $currency = $_COOKIE["matecat_currency"] ?? null;
        }

        if (empty($timezone) and $timezone !== "0") {
            $timezone = $_COOKIE["matecat_timezone"] ?? null;
        }

        if (!in_array($typeOfService, ["premium", "professional"])) {
            $typeOfService = "professional";
        }

        return [
            'pid' => $pid,
            'ppassword' => $ppassword,
            'currency' => $currency,
            'timezone' => $timezone,
            'fixedDelivery' => $fixedDelivery,
            'typeOfService' => $typeOfService,
            'jobList' => $jobList,
            'orderPage' => $orderPage,
        ];
    }
}