<?php

namespace Utils\TmKeyManagement;

use DomainException;
use Exception;
use JsonException;
use Model\DataAccess\Database;
use Model\DataAccess\IDatabase;
use Model\TmKeyManagement\MemoryKeyDao;
use Model\TmKeyManagement\MemoryKeyStruct;
use Model\Users\UserDao;
use Model\Users\UserStruct;
use PDOException;
use TypeError;
use Utils\Logger\LoggerFactory;
use Utils\Validation\UserSuppliedName;

/**
 * Created by PhpStorm.
 * User: roberto
 * Date: 02/09/14
 * Time: 15.01
 */
class TmKeyManager
{

    /**
     * `memory_keys`.`key_name` is a varchar(512). Held to the column rather than to the 255 every
     * other name gets: this cap is applied on the merge path too, so a shorter one would rewrite a
     * stored name that had always fitted.
     */
    const int RESOURCE_NAME_MAX_LENGTH = 512;

    /**
     * Returns a TmKeyStruct object. <br/>
     * If a proper associative array is passed, it fills the fields
     * with the array values.
     *
     * @param array<string, mixed>|null $tmKey_arr An associative array having
     *                              the same keys of a
     *                              TmKeyStruct object
     *
     * @return TmKeyStruct The converted object
     *
     * @throws DomainException
     */
    public static function getTmKeyStructure(?array $tmKey_arr = null): TmKeyStruct
    {
        $tmKeyStruct = new TmKeyStruct($tmKey_arr);
        $tmKeyStruct->complete_format = true;

        return $tmKeyStruct;
    }

    /**
     * Returns a ClientTmKeyStruct object. <br/>
     * If a proper associative array is passed, it fills the fields
     * with the array values.
     *
     * @param array<string, mixed>|null $tmKey_arr An associative array having
     *                              the same keys of a
     *                              ClientTmKeyStruct object
     *
     * @return ClientTmKeyStruct The converted object
     *
     * @throws DomainException
     */
    public static function getClientTmKeyStructure(?array $tmKey_arr = null): ClientTmKeyStruct
    {
        return new ClientTmKeyStruct($tmKey_arr);
    }

    /**
     * Tells which keys sent by the client are not in the job yet, so they can be checked before
     * they are added.
     *
     * A key already in the job is left out whether the client sends it in full or masked. A masked
     * key (with `*`) is always left out: it can only be the form of a key someone else owns, and it
     * must never reach a key check. Empty keys are left out too.
     *
     * Example: client keys `aaa1` and `bbb2`, job key `aaa1` → `['bbb2']`.
     *
     * @param string $Json_clientKeys A json_encoded array of client keys, as for mergeJsonKeys()
     * @param string $Json_jobKeys    A json_encoded array of the job's TmKeyStruct objects
     *
     * @return list<string> The new keys, in the client's order
     *
     * @throws JsonException
     * @throws DomainException
     */
    public static function getNewKeys(string $Json_clientKeys, string $Json_jobKeys): array
    {
        $clientKeys = array_map(self::getTmKeyStructure(...), json_decode($Json_clientKeys, true, 512, JSON_THROW_ON_ERROR));
        $jobKeys    = array_map(self::getTmKeyStructure(...), json_decode($Json_jobKeys, true, 512, JSON_THROW_ON_ERROR));

        // A masked client key is skipped below, so only the job's full keys need to be known.
        $known = [];
        foreach ($jobKeys as $jobKey) {
            $known[(string)$jobKey->key] = true;
        }

        $newKeys = [];
        foreach ($clientKeys as $clientKey) {
            $key = (string)$clientKey->key;

            if ($key === '' || $clientKey->isEncryptedKey() || isset($known[$key])) {
                continue;
            }

            $newKeys[] = $key;
        }

        return $newKeys;
    }

    /**
     * Converts a string representing a json_encoded array of TmKeyStruct into an array
     * and filters the elements according to the grants passed.
     *
     * @param   $jsonTmKeys  string  A json string representing an array of TmKeyStruct Objects
     * @param   $grant_level string  One of the following strings : "r", "w", "rw"
     * @param   $type        string  One of the following strings : "tm", "glossary", "tm,glossary"
     * @param   $user_role   string  A constant string of one of the following: Filter::ROLE_TRANSLATOR, Filter::ROLE_REVISOR
     * @param   $uid         ?int     The user ID, used to retrieve the personal keys
     *
     * @return  TmKeyStruct[]  An array of TmKeyStruct objects
     * @throws  Exception    Throws Exception if :<br/>
     *                   <ul>
     *                      <li>Json string is malformed</li>
     *                      <li>grant_level string is wrong</li>
     *                      <li>if type string is wrong</li>
     *                      <li>if user role string is wrong</li>
     *                  </ul>
     *
     * @see TmKeyStruct
     */
    public static function getJobTmKeys(string $jsonTmKeys, string $grant_level = 'rw', string $type = "tm", ?int $uid = null, string $user_role = Filter::ROLE_TRANSLATOR): array
    {
        $tmKeys = json_decode($jsonTmKeys, true, 512, JSON_THROW_ON_ERROR);
        $filter = new Filter($uid);
        $filter->setGrants($grant_level)
            ->setTmType($type);

        $tmKeys = match ($user_role) {
            Filter::ROLE_TRANSLATOR => array_filter($tmKeys, [$filter, 'byTranslator']),
            Filter::ROLE_REVISOR => array_filter($tmKeys, [$filter, 'byRevisor']),
            default => throw new Exception("Filter type '$user_role' not allowed."),
        };

        $tmKeys = array_values($tmKeys);

        return array_map([TmKeyManager::class, 'getTmKeyStructure'], $tmKeys);
    }

    /**
     * Returns the keys the job owner linked to a job, with the owner's grants.
     * Unlike getJobTmKeys(), it never includes a translator's or revisor's own keys.
     *
     * @param string $jsonTmKeys A json string representing an array of TmKeyStruct objects
     * @param string $grant_level One of "r", "w", "rw"
     * @param string $type One of "tm", "glos", "tm,glos"
     *
     * @return list<string>
     * @throws Exception
     */
    public static function getOwnerJobTmKeys(string $jsonTmKeys, string $grant_level = 'rw', string $type = "tm"): array
    {
        $tmKeys = json_decode($jsonTmKeys, true, 512, JSON_THROW_ON_ERROR);
        $filter = new Filter();
        $filter->setGrants($grant_level)
            ->setTmType($type);

        $keys = [];
        foreach (array_filter($tmKeys, [$filter, 'byOwner']) as $tmKey) {
            if (!empty($tmKey['key'])) {
                $keys[] = (string)$tmKey['key'];
            }
        }

        return $keys;
    }

    /**
     * Generates a list of penalty objects based on the provided translation memory keys.
     *
     * @param string $jsonTmKeys A JSON string representing the translation memory keys.
     * @param string $grant_level The permission level for accessing the translation memory keys.
     *                                  Defaults to 'rw'.
     * @param string $type The type of translation memory. Defaults to "tm".
     * @param int|null $uid The user ID associated with the translation memory keys.
     *                                  If null, a default value may be considered.
     * @param string $user_role The role of the user affecting the translation memory keys
     *
     * @return list<object{key: string|null, penalty: float|int}>
     * @throws Exception
     */
    public static function getPenaltyMap(string $jsonTmKeys, string $grant_level = 'rw', string $type = "tm", ?int $uid = null, string $user_role = Filter::ROLE_TRANSLATOR): array
    {
        $tmKeys = self::getJobTmKeys($jsonTmKeys, $grant_level, $type, $uid, $user_role);
        $penalty_key_objects = [];
        foreach ($tmKeys as $tmKey) {
            $penalty_key_objects[] = (object)[
                'key' => $tmKey->key,
                'penalty' => $tmKey->penalty / 100
            ];
        }

        return $penalty_key_objects;
    }

    /**
     * Converts an array of strings representing a json_encoded array
     * of TmKeyStruct objects into the corresponding array.
     *
     * @param list<string> $jsonTmKeys_array An array of strings representing a json_encoded array of TmKeyStruct objects
     *
     * @return TmKeyStruct[] An array of TmKeyStruct objects
     * @throws Exception              Throws Exception if the input is not an array or if a string is not a valid json
     * @see TmKeyStruct
     */
    public static function getOwnerKeys(array $jsonTmKeys_array, string $grant_level = 'rw', string $type = "tm"): array
    {
        $result_arr = [];

        foreach ($jsonTmKeys_array as $tmKey) {
            $tmKey = json_decode($tmKey, true);

            if (is_null($tmKey)) {
                LoggerFactory::getLogger('engines')->error(__METHOD__ . " -> Invalid JSON.");
                throw new Exception ("Invalid JSON: " . var_export($jsonTmKeys_array, true), -2);
            }

            $filter = new Filter();
            $filter->setGrants($grant_level)
                ->setTmType($type);
            $tmKey = array_filter($tmKey, [$filter, 'byOwner']);

            $result_arr[] = $tmKey;
        }

        /**
         *
         * Note: Take the shortest array of keys, it's like an intersection between owner keys
         */
        asort($result_arr);

        //take only the first Job entries
        $result_arr = array_shift($result_arr);

        if ($result_arr === null) {
            return [];
        }

        //convert tm keys into TmKeyStruct objects
        $result_arr = array_map(self::getTmKeyStructure(...), $result_arr);

        return array_values($result_arr);
    }

    /**
     * Checks if a given array has the same structure of a TmKeyStruct object
     *
     * @param array<string, mixed> $arr The array whose structure has to be tested
     *
     * @return TmKeyStruct|bool True if the structure is compliant to a TmKeyStruct object. False otherwise.
     */
    public static function isValidStructure(array $arr): TmKeyStruct|bool
    {
        try {
            $myObj = new TmKeyStruct($arr);
        } catch (Exception) {
            return false;
        }

        return $myObj;
    }

    /**
     * This method sanitize fields received with struct
     *
     * @param TmKeyStruct $obj
     *
     * @return TmKeyStruct
     *
     * @throws TypeError
     * @throws DomainException
     */
    public static function sanitize(TmKeyStruct $obj): TmKeyStruct
    {
        if (!is_null($obj->tm)) {
            $obj->tm = filter_var($obj->tm, FILTER_VALIDATE_BOOLEAN, ['flags' => FILTER_NULL_ON_FAILURE]);
        }

        if (!is_null($obj->glos)) {
            $obj->glos = filter_var($obj->glos, FILTER_VALIDATE_BOOLEAN, ['flags' => FILTER_NULL_ON_FAILURE]);
        }

        if (!is_null($obj->owner)) {
            $obj->owner = filter_var($obj->owner, FILTER_VALIDATE_BOOLEAN, ['flags' => FILTER_NULL_ON_FAILURE]);
        }

        if (!is_null($obj->uid_transl)) {
            $sanitized = filter_var($obj->uid_transl, FILTER_SANITIZE_NUMBER_INT);
            $obj->uid_transl = $sanitized !== false ? (int)$sanitized : null;
        }

        if (!is_null($obj->uid_rev)) {
            $sanitized = filter_var($obj->uid_rev, FILTER_SANITIZE_NUMBER_INT);
            $obj->uid_rev = $sanitized !== false ? (int)$sanitized : null;
        }

        if (!is_null($obj->name)) {
            // A resource name is a name a user typed, so it goes through the same normalisation as
            // every other one. The allowlist that used to be here kept `. - _`, letters, digits,
            // whitespace and braces and deleted the rest, and the FILTER_SANITIZE_SPECIAL_CHARS
            // after it entity-encoded what was left — which is why TmKeyManagementController had to
            // html_entity_decode the name back on the way out.
            //
            // Cut to fit rather than refused: this runs on the job-keys merge path, over a list of
            // keys the caller already owns, where one over-long legacy name must not fail the whole
            // merge. The endpoints where a user is naming something check the length and answer 400.
            $obj->name = UserSuppliedName::normalizeAndTruncate($obj->name, self::RESOURCE_NAME_MAX_LENGTH);
        }

        if (!is_null($obj->key)) {
            $sanitized = filter_var($obj->key, FILTER_SANITIZE_SPECIAL_CHARS, ['flags' => FILTER_FLAG_STRIP_LOW]);
            $obj->key = $sanitized !== false ? $sanitized : null;
        }

        if (!is_null($obj->r)) {
            $obj->r = filter_var($obj->r, FILTER_VALIDATE_BOOLEAN, ['flags' => FILTER_NULL_ON_FAILURE]);
        }

        if (!is_null($obj->w)) {
            $obj->w = filter_var($obj->w, FILTER_VALIDATE_BOOLEAN, ['flags' => FILTER_NULL_ON_FAILURE]);
        }

        if (!is_null($obj->r_transl)) {
            $obj->r_transl = filter_var($obj->r_transl, FILTER_VALIDATE_BOOLEAN, ['flags' => FILTER_NULL_ON_FAILURE]);
        }

        if (!is_null($obj->w_transl)) {
            $obj->w_transl = filter_var($obj->w_transl, FILTER_VALIDATE_BOOLEAN, ['flags' => FILTER_NULL_ON_FAILURE]);
        }

        if (!is_null($obj->r_rev)) {
            $obj->r_rev = filter_var($obj->r_rev, FILTER_VALIDATE_BOOLEAN, ['flags' => FILTER_NULL_ON_FAILURE]);
        }

        if (!is_null($obj->w_rev)) {
            $obj->w_rev = filter_var($obj->w_rev, FILTER_VALIDATE_BOOLEAN, ['flags' => FILTER_NULL_ON_FAILURE]);
        }

        if (!is_null($obj->source)) {
            $sanitized = filter_var($obj->source, FILTER_SANITIZE_SPECIAL_CHARS, ['flags' => FILTER_FLAG_STRIP_LOW | FILTER_FLAG_STRIP_HIGH]);
            $obj->source = $sanitized !== false ? $sanitized : null;
        }

        if (!is_null($obj->target)) {
            $sanitized = filter_var($obj->target, FILTER_SANITIZE_SPECIAL_CHARS, ['flags' => FILTER_FLAG_STRIP_LOW | FILTER_FLAG_STRIP_HIGH]);
            $obj->target = $sanitized !== false ? $sanitized : null;
        }

        if ($obj->penalty < 0 or $obj->penalty > 100) {
            throw new DomainException("Penalty value must be included in the interval [0-100]");
        }

        return $obj;
    }

    /**
     * Merge the keys from CLIENT with those from DATABASE ( jobData )
     *
     * @param string $Json_clientKeys A json_encoded array of objects having the following structure:<br />
     *                                  <pre>
     *                                  array(
     *                                  'key'  => &lt;private_tm_key>,
     *                                  'name' => &lt;tm_name>,
     *                                  'r'    => true,
     *                                  'w'    => true
     *                                  )
     *                                  </pre>
     * @param string $Json_jobKeys A json_encoded array of TmKeyStruct objects
     * @param string $userRole One of the following strings: "owner", "translator", "revisor"
     * @param int|null $uid
     *
     * @return TmKeyStruct[] TmKeyStruct[]
     *
     * @throws Exception
     * @throws TypeError
     * @see TmKeyStruct
     *
     */
    public static function mergeJsonKeys(string $Json_clientKeys, string $Json_jobKeys, IDatabase $database, string $userRole = Filter::ROLE_TRANSLATOR, ?int $uid = null): array
    {
        //we put the already present job keys so they can be checked against the client keys when cycle advances
        //( jobs has more elements than the client objects )
        $clientDecodedJson = json_decode($Json_clientKeys, true, 512, JSON_THROW_ON_ERROR);
        $serverDecodedJson = json_decode($Json_jobKeys, true, 512, JSON_THROW_ON_ERROR);

        if (!array_key_exists($userRole, Filter::$GRANTS_MAP)) {
            throw new Exception ("Invalid role type string.", 4);
        }

        $client_tm_keys = array_map(self::getTmKeyStructure(...), $clientDecodedJson);
        $client_tm_keys = array_map(self::sanitize(...), $client_tm_keys);
        $job_tm_keys = array_map(self::getTmKeyStructure(...), $serverDecodedJson);

        $server_reorder_position = [];
        $reverse_lookup_client_json = ['pos' => [], 'elements' => [], 'unique' => []];
        foreach ($client_tm_keys as $_j => $_client_tm_key) {
            /** @var TmKeyStruct $_client_tm_key */

            //create a reverse lookup
            $reverse_lookup_client_json['pos'][$_j] = $_client_tm_key->key;
            $reverse_lookup_client_json['elements'][$_j] = $_client_tm_key;
            $reverse_lookup_client_json['unique'][$_j] = $_client_tm_key->getCrypt();

            if (empty($_client_tm_key->r) && empty($_client_tm_key->w)) {
                throw new Exception("Please, select Lookup and/or Update to activate your TM in this project", 4);
            }

            if (empty($_client_tm_key->key)) {
                throw new Exception("Invalid key provided", 5);
            }
        }

        $uniq_num = count(array_unique($reverse_lookup_client_json['unique']));

        if ($uniq_num != count($reverse_lookup_client_json['pos'])) {
            throw new Exception("A key is already present in this project.", 5);
        }

        //update existing job keys
        foreach ($job_tm_keys as $i => $_job_Key) {
            /** @var TmKeyStruct $_job_Key */

            $_index_position = array_search($_job_Key->key, $reverse_lookup_client_json['pos']);

            if (in_array($_job_Key->getCrypt(), $reverse_lookup_client_json['pos'])) {
                //DO NOTHING
                //reduce the stack
                $hashPosition = array_search($_job_Key->getCrypt(), $reverse_lookup_client_json['pos']);

                unset($reverse_lookup_client_json['pos'][$hashPosition]);
                unset($reverse_lookup_client_json['elements'][$hashPosition]);
                //PASS

                //take the new order
                $server_reorder_position[$hashPosition] = $_job_Key;
            } elseif ($_index_position !== false) { // so, here the key exists in client

                //this is an anonymous user, and a key exists in job
                if ($uid == null) {
                    //check anonymous user, an anonymous user can not change a not anonymous key
                    if ($userRole == Filter::ROLE_TRANSLATOR) {
                        if ($_job_Key->uid_transl != null) {
                            throw new Exception("Anonymous user can not modify existent keys.", 1);
                        }
                    } elseif ($userRole == Filter::ROLE_REVISOR) {
                        if ($_job_Key->uid_rev != null) {
                            throw new Exception("Anonymous user can not modify existent keys.", 2);
                        }
                    } else {
                        throw new Exception("Anonymous user can not be owner", 3);
                    }
                }

                // Only whoever set a key's grants can change it: the job owner for an owner key, the translator or
                // revisor who added it otherwise. A key sent back by the other side, who has it in their keyring, is
                // kept as it is: the grants they would write here are never read for it (see Filter).
                if ($_job_Key->isSetByOtherThan($userRole)) {
                    unset($reverse_lookup_client_json['pos'][$_index_position]);
                    unset($reverse_lookup_client_json['elements'][$_index_position]);

                    //take the new order
                    $server_reorder_position[$_index_position] = $_job_Key;

                    continue;
                }

                // A key another translator or revisor linked in this role: only they set how this role uses it.
                // Their grants decide whether their own saves write to it, so a second user of the same role who
                // knows the key must not turn its Update on for them.
                $roleUid = match ($userRole) {
                    Filter::ROLE_TRANSLATOR => $_job_Key->uid_transl,
                    Filter::ROLE_REVISOR => $_job_Key->uid_rev,
                    default => null,
                };
                if (!$_job_Key->owner && $roleUid !== null && $roleUid !== $uid) {
                    unset($reverse_lookup_client_json['pos'][$_index_position]);
                    unset($reverse_lookup_client_json['elements'][$_index_position]);

                    //take the new order
                    $server_reorder_position[$_index_position] = $_job_Key;

                    continue;
                }

                //override the static values
                $_job_key_element = $reverse_lookup_client_json['elements'][$_index_position];
                $_job_Key->tm = filter_var($_job_key_element->tm, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                $_job_Key->glos = filter_var($_job_key_element->glos, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                $_job_Key->penalty = filter_var($_job_key_element->penalty, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);

                if ($userRole == Filter::OWNER) {
                    //override grants
                    $_job_Key->r = filter_var($_job_key_element->r, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                    $_job_Key->w = filter_var($_job_key_element->w, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                } elseif ($userRole == Filter::ROLE_REVISOR || $userRole == Filter::ROLE_TRANSLATOR) {
                    //override role specific grants
                    $_job_Key->{Filter::$GRANTS_MAP[$userRole]['r']} = filter_var($_job_key_element->r, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                    $_job_Key->{Filter::$GRANTS_MAP[$userRole]['w']} = filter_var($_job_key_element->w, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                }

                //change name if modified
                if ($_job_Key->name != $_job_key_element->name) {
                    $_job_Key->name = $_job_key_element->name;
                }

                //set as owner if it is but should be already set
//                $_job_Key->owner = ( $userRole == Filter::OWNER );

                //reduce the stack
                unset($reverse_lookup_client_json['pos'][$_index_position]);
                unset($reverse_lookup_client_json['elements'][$_index_position]);

                //take the new order
                $server_reorder_position[$_index_position] = $_job_Key;
            } else {
                //the key must be deleted
                if ($userRole == Filter::OWNER) {
                    //override grants
                    $_job_Key->r = null;
                    $_job_Key->w = null;
                    $_job_Key->owner = false;
                } elseif (($uid !== null and ($uid == $_job_Key->uid_rev or $uid == $_job_Key->uid_transl)) and ($userRole == Filter::ROLE_REVISOR || $userRole == Filter::ROLE_TRANSLATOR)) {
                    //override role specific grants
                    $_job_Key->{Filter::$GRANTS_MAP[$userRole]['r']} = null;
                    $_job_Key->{Filter::$GRANTS_MAP[$userRole]['w']} = null;
                }

                //if the key is no more linked to someone, don't add to the resultset, else reorder if it is not an owner key.
                if ($_job_Key->owner || !is_null($_job_Key->uid_transl) || !is_null($_job_Key->uid_rev)) {
                    if (!$_job_Key->owner) {
                        //take the new order, put the deleted key at the end of the array
                        //a position VERY LOW ( 1 Million )
                        $server_reorder_position[1000000 + $i] = $_job_Key;
                    } elseif ($userRole != Filter::OWNER) {
                        //place on top of the owner keys, preserve the order of owner keys by adding it's normal index position
                        $server_reorder_position[-1000000 + $i] = $_job_Key;
                    } else {
                        // Remove the key!!!
                        //only the owner can remove its keys
                    }
                }
            }
        }

        /*
         * There are some new keys from client? Add them
         */
        if (!empty($reverse_lookup_client_json['pos'])) {
            foreach ($reverse_lookup_client_json['elements'] as $_pos => $newClientKey) {
                /** @var TmKeyStruct $newClientKey */

                // A new struct for each key: they all end up in $server_reorder_position.
                $justCreatedKey = new TmKeyStruct();

                //set the key value
                $justCreatedKey->key = $newClientKey->key;

                //override the static values
                $justCreatedKey->tm = filter_var($newClientKey->tm, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                $justCreatedKey->glos = filter_var($newClientKey->glos, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

                if ($userRole != Filter::OWNER) {
                    $justCreatedKey->{Filter::$GRANTS_MAP[$userRole]['r']} = filter_var($newClientKey->r, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                    $justCreatedKey->{Filter::$GRANTS_MAP[$userRole]['w']} = filter_var($newClientKey->w, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                } else {
                    //override grants
                    $justCreatedKey->r = filter_var($newClientKey->r, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                    $justCreatedKey->w = filter_var($newClientKey->w, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                }

                //set the uid property
                if ($userRole == Filter::ROLE_TRANSLATOR) {
                    $justCreatedKey->uid_transl = $uid;
                } elseif ($userRole == Filter::ROLE_REVISOR) {
                    $justCreatedKey->uid_rev = $uid;
                }

                //choose a name instead of null
                $justCreatedKey->name = $newClientKey->name;

                //choose an owner instead of null
                $justCreatedKey->owner = ($userRole == Filter::OWNER);


                //finally append to the job keys!!
                //take the new order, put the new key at the end of the array
                //a position VERY LOW, but BEFORE the deleted keys, so it goes not to the end ( 100 hundred thousand )
                $server_reorder_position[100000 + $_pos] = $justCreatedKey;

                if ($uid != null) {
                    //if uid is provided, check for key and try to add to it's memory key ring
                    try {
                        /*
                         * Take the keys of the user
                         */
                        $_keyDao = new MemoryKeyDao($database);
                        $dh = new MemoryKeyStruct([
                            'uid' => $uid,
                            'tm_key' => new TmKeyStruct([
                                'key' => $justCreatedKey->key
                            ])
                        ]);

                        $keyList = $_keyDao->read($dh);

                        if (empty($keyList)) {
                            // add the key to a new row struct
                            $dh->uid = $uid;
                            $dh->tm_key = $justCreatedKey;

                            $_keyDao->create($dh);
                        }
                    } catch (Exception $e) {
                        LoggerFactory::getLogger('engines')->error($e->getMessage());
                    }
                }
            }
        }

        ksort($server_reorder_position, SORT_NUMERIC);

        $merged_tm_keys = [];

        foreach ($server_reorder_position as $tm_key) {
            if (!self::excludeJobKeyFromMerge($tm_key, $uid)) {
                $merged_tm_keys[] = $tm_key;
            }
        }

        return $merged_tm_keys;
    }

    /**
     * Exclude keys if r/w are null (which will be deleted)
     *
     * @param TmKeyStruct $_job_Key
     * @param int|null $uid
     *
     * @return bool
     */
    private static function excludeJobKeyFromMerge(TmKeyStruct $_job_Key, ?int $uid = null): bool
    {
        if ($uid === null) {
            return false;
        }

        if ($_job_Key->owner) {
            return false;
        }

        if ($_job_Key->uid_transl == $uid) {
            if ($_job_Key->w_transl === null and $_job_Key->r_transl === null) {
                return true;
            }
        }

        if ($_job_Key->uid_rev == $uid) {
            if ($_job_Key->w_rev === null and $_job_Key->r_rev === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param TmKeyStruct[] $tm_keys
     * @param string|null $userEmail
     * @param string|null $jobOwnerEmail
     *
     * @return TmKeyStruct[]
     */
    public static function filterOutByOwnership(array $tm_keys, ?string $userEmail, ?string $jobOwnerEmail): array
    {
        foreach ($tm_keys as $k => $tm_key) {
            if ($userEmail != $jobOwnerEmail && $tm_key->owner) {
                unset($tm_keys[$k]);
            } elseif ($userEmail == $jobOwnerEmail && !$tm_key->owner) {
                unset($tm_keys[$k]);
            }
        }

        return $tm_keys;
    }

    /**
     * @param list<string> $emailList
     * @param MemoryKeyStruct $memoryKeyToUpdate
     * @param UserStruct $user
     * @param IDatabase $database
     *
     * @throws Exception
     * @throws TypeError
     */
    public function shareKey(array $emailList, MemoryKeyStruct $memoryKeyToUpdate, UserStruct $user, IDatabase $database): void
    {
        $mkDao = new MemoryKeyDao($database);
        $userDao = new UserDao($database);

        foreach ($emailList as $email) {
            $userQuery = UserStruct::getStruct();
            $userQuery->email = $email;
            $alreadyRegisteredRecipient = $userDao->setCacheTTL(60 * 10)->read($userQuery);

            if (!empty($alreadyRegisteredRecipient)) {
                $recipientUid = $alreadyRegisteredRecipient[0]->uid;
                if ($recipientUid === null) {
                    continue;
                }

                // do not send the email to myself
                if ($memoryKeyToUpdate->uid == $recipientUid) {
                    continue;
                }

                $memoryKeyToUpdate->uid = $recipientUid;
                $this->_addToUserKeyRing($memoryKeyToUpdate, $mkDao);

                /** @var UserStruct[] $alreadyRegisteredRecipient */
                $email = new ShareKeyEmail(
                    $user,
                    [
                        $alreadyRegisteredRecipient[0]->email ?? '',
                        $alreadyRegisteredRecipient[0]->fullName()
                    ],
                    $memoryKeyToUpdate
                );
            } else {
                $email = new ShareKeyEmail($user, [$email, ""], $memoryKeyToUpdate);
            }

            $email->send();
        }
    }

    /**
     * @param MemoryKeyStruct $memoryKeyToUpdate
     * @param MemoryKeyDao $mkDao
     *
     * @return MemoryKeyStruct|null
     * @throws Exception
     */
    protected function _addToUserKeyRing(MemoryKeyStruct $memoryKeyToUpdate, MemoryKeyDao $mkDao): ?MemoryKeyStruct
    {
        try {
            $userMemoryKeys = $mkDao->create($memoryKeyToUpdate);
        } catch (PDOException $e) {
            //if a constraint violation is raised, it's fine, the key is already in the user keyring
            //else raise an exception
            //SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '1-xxxxxxxxxxx' for key 'PRIMARY'
            if ($e->getCode() == 23000) {
                //Ensure the key is enabled on the client KeyRing
                $userMemoryKeys = $mkDao->enable($memoryKeyToUpdate);
            } else {
                throw $e;
            }
        }

        return $userMemoryKeys;
    }
}