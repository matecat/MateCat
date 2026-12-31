<?php
/**
 * Created by PhpStorm.
 * @author Domenico Lupinetti (hashashiyyin) domenico@translated.net / ostico@gmail.com
 * Date: 16/04/25
 * Time: 18:47
 *
 */

namespace Model\MTQE\PayableRate;

use DomainException;
use InvalidArgumentException;
use JsonSerializable;
use Model\DataAccess\AbstractDaoSilentStruct;
use Model\MTQE\PayableRate\DTO\MTQEPayableRateBreakdowns;
use TypeError;
use Utils\Validation\UserSuppliedName;

class MTQEPayableRateStruct extends AbstractDaoSilentStruct implements JsonSerializable
{

    public int $id = 0;
    public string $name = "";
    public int $uid = 0;
    public int $version = 1;
    public ?string $created_at = null;
    public ?string $modified_at = null;
    public ?string $deleted_at = null;

    /**
     * @var MTQEPayableRateBreakdowns|null
     */
    public ?MTQEPayableRateBreakdowns $breakdowns = null;

    /**
     * @param string $json
     * @param int $uid the authenticated user, always the owner
     *
     * @return $this
     * @throws DomainException
     * @throws TypeError
     * @throws InvalidArgumentException when the name is empty, holds a character the connection
     *                                  cannot carry, or will not fit the column
     */
    public function hydrateFromJSON(string $json, int $uid): MTQEPayableRateStruct
    {
        $decoded_json = json_decode($json, true);

        if (!isset($decoded_json['name'])) {
            throw new DomainException("Cannot instantiate a new MTQEPayableRateStruct. Invalid data provided.", 400);
        }

        // the owner is always the authenticated user: a `uid` in the payload is never read
        if (empty($uid)) {
            throw new DomainException("Cannot instantiate a new MTQEPayableRateStruct. Invalid user id provided.", 400);
        }

        $this->uid = $uid;
        // Normalised like every other template name. The column here is a latin1 varchar(255),
        // so a name in a non-Latin-1 script still cannot be stored — that is a separate schema
        // problem, not a reason to leave a control character or a decomposed form in the value.
        $this->name = UserSuppliedName::validated(
            $decoded_json['name'],
            'name',
            UserSuppliedName::TEMPLATE_NAME_MAX_LENGTH
        );

        if (isset($decoded_json['id'])) {
            $this->id = $decoded_json['id'];
        }

        if (isset($decoded_json['version'])) {
            $this->version = $decoded_json['version'];
        }

        if (isset($decoded_json['created_at'])) {
            $this->created_at = $decoded_json['created_at'];
        }

        if (isset($decoded_json['deleted_at'])) {
            $this->deleted_at = $decoded_json['deleted_at'];
        }

        if (isset($decoded_json['modified_at'])) {
            $this->modified_at = $decoded_json['modified_at'];
        }

        // params
        if (isset($decoded_json['breakdowns'])) {
            (is_string($decoded_json['breakdowns'])) ? $this->hydrateBreakdownsFromJson($decoded_json['breakdowns']) : $this->hydrateBreakdownsFromDataArray($decoded_json['breakdowns']);
        }

        return $this;
    }

    /**
     * @param string $jsonParams
     *
     * @return MTQEPayableRateStruct
     */
    public function hydrateBreakdownsFromJson(string $jsonParams): MTQEPayableRateStruct
    {
        $rules = json_decode($jsonParams, true);

        return $this->hydrateBreakdownsFromDataArray($rules);
    }

    /** @param array<string, mixed> $params */
    public function hydrateBreakdownsFromDataArray(array $params): MTQEPayableRateStruct
    {
        $this->breakdowns = new MTQEPayableRateBreakdowns();

        // rules
        if (!empty($params)) {
            $this->breakdowns = new MTQEPayableRateBreakdowns($params);
        }

        return $this;
    }

    /**
     * @inheritDoc
     */
    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->getArrayCopy();
    }

    public function __toString(): string
    {
        return json_encode($this->jsonSerialize()) ?: '';
    }

}