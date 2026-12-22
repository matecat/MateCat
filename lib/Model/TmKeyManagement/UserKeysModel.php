<?php
/**
 * Created by PhpStorm.
 * User: fregini
 * Date: 19/02/2018
 * Time: 14:50
 */

namespace Model\TmKeyManagement;

use Exception;
use Model\DataAccess\Database;
use Model\DataAccess\IDatabase;
use Model\Users\UserStruct;
use TypeError;
use Utils\Logger\LoggerFactory;
use Utils\TmKeyManagement\ClientTmKeyStruct;
use Utils\TmKeyManagement\Filter;

class UserKeysModel
{

    /** @var array{totals: array<int, ClientTmKeyStruct>, job_keys: list<ClientTmKeyStruct>} */
    protected array $_user_keys = ['totals' => [], 'job_keys' => []];

    protected UserStruct $user;

    protected IDatabase $database;

    protected string $userRole;

    public function __construct(UserStruct $user, IDatabase $database, string $role = Filter::ROLE_TRANSLATOR)
    {
        $this->user = $user;
        $this->database = $database;
        $this->userRole = $role;
    }

    /**
     * @param string $jobKeys
     * @param int $ttl
     *
     * @return array{totals: array<int, ClientTmKeyStruct>, job_keys: list<ClientTmKeyStruct>}
     * @throws Exception
     * @throws TypeError
     */
    public function getKeys(string $jobKeys, int $ttl = 0): array
    {
        /*
         * Take the keys of the user
         */
        try {
            $_keyDao = new MemoryKeyDao($this->database);
            $dh = new MemoryKeyStruct(['uid' => $this->user->uid]);
            $keyList = $_keyDao->read($dh, false, $ttl);
        } catch (Exception $e) {
            $keyList = [];
            LoggerFactory::getLogger('engines')->error($e->getMessage());
        }

        $reverse_lookup_user_personal_keys = ['pos' => [], 'elements' => []];

        /** @var MemoryKeyStruct[] $keyList */
        foreach ($keyList as $_j => $key) {
            $tmKey = $key->tm_key;
            if ($tmKey === null) {
                continue;
            }

            $reverse_lookup_user_personal_keys['pos'][$_j] = $tmKey->key;
            $reverse_lookup_user_personal_keys['elements'][$_j] = $key;

            $this->_user_keys['totals'][$_j] = new ClientTmKeyStruct($tmKey);
        }

        /*
         * Now take the JOB keys
         */
        $job_keyList = json_decode($jobKeys, true);
        $uid = $this->user->uid;

        /** @var array<int, array<string, mixed>> $job_keyList */
        foreach ($job_keyList as $jobKey) {
            $jobKey = new ClientTmKeyStruct($jobKey);
            $jobKey->complete_format = true;
            $jobKey->set_by_other_user = $jobKey->isSetByOtherThan($this->userRole);
            $jobKey->added_in_other_phase = $uid !== null && $jobKey->isAddedInOtherPhase($uid, $this->userRole);

            if ($uid !== null && count($reverse_lookup_user_personal_keys['pos'])) {
                /*
                 * If user has some personal keys, check for the job keys if they are present, and obfuscate
                 * when they are not
                 */
                $_index_position = array_search($jobKey->key, $reverse_lookup_user_personal_keys['pos']);
                if ($_index_position !== false) {
                    //I FOUND A KEY IN THE JOB THAT IS PRESENT IN MY KEYRING
                    //i'm owner?? and the key is an owner type key?
                    if (!$jobKey->owner && $this->userRole != Filter::OWNER) {
                        if ($jobKey->isAddedBy($uid)) {
                            // my own key: the grants of the role I am working in
                            $jobKey->r = $jobKey->{Filter::$GRANTS_MAP[$this->userRole]['r']};
                            $jobKey->w = $jobKey->{Filter::$GRANTS_MAP[$this->userRole]['w']};
                        } else {
                            // someone else's key: masked, with the grants they chose
                            self::setAddedByGrants($jobKey);
                        }
                        $jobKey = $jobKey->hideKey($uid);
                    } elseif (!$jobKey->owner && $this->userRole == Filter::OWNER) {
                        // I'm the job owner and the key is in my keyring, but another user added it to the job:
                        // the job uses it with their grants, which only they can change. Nothing is written to it
                        // in my name either: its glossary stays read-only for me, whatever grants it shows.
                        self::setAddedByGrants($jobKey);
                        $jobKey->edit = false;
                    } elseif ($jobKey->owner && $this->userRole != Filter::OWNER) {
                        // I'm not the job owner, but i know the key because it is in my keyring
                        // so, i can upload and download TMX, but i don't want it to be removed from job
                        // in tm.html relaxed the control to "key.edit" to enable buttons
                        // $jobKey = $jobKey->hideKey( $uid ); // enable editing

                    } elseif ($jobKey->owner && $this->userRole == Filter::OWNER) {
                        //do Nothing
                    }

                    $keyringKey = $reverse_lookup_user_personal_keys['elements'][$_index_position]->tm_key;

                    //copy the is_shared value from the key inside the Keyring into the key coming from job
                    $jobKey->setShared($keyringKey?->isShared() ?? false);
                    $jobKey->keyring_name = $keyringKey?->name;

                    unset($this->_user_keys['totals'][$_index_position]);
                } else {
                    /*
                     * This is not a key of that user: obfuscate it, keeping the grants the job uses it with
                     */
                    $jobKey = self::hideWithJobGrants($jobKey);
                }

                $this->_user_keys['job_keys'][] = $jobKey;
            } else {
                /*
                 * This user is anonymous or it has no keys in its keyring, obfuscate all
                 */
                $this->_user_keys['job_keys'][] = self::hideWithJobGrants($jobKey);
            }
        }

        //clean unordered keys
        $this->_user_keys['totals'] = array_values($this->_user_keys['totals']);

        return $this->_user_keys;
    }

    /**
     * Masks a job key the user does not hold, keeping the grants the job really uses it with:
     * the owner's r/w for an owner key, the r/w of whoever added it otherwise.
     *
     * @throws TypeError
     */
    public static function hideWithJobGrants(ClientTmKeyStruct $jobKey): ClientTmKeyStruct
    {
        if (!$jobKey->owner) {
            self::setAddedByGrants($jobKey);
        }

        return $jobKey->hideKey(-1);
    }

    /**
     * Sets r/w of a key the job owner did not add to the grants of the translator or revisor who added it.
     *
     * @throws TypeError
     */
    private static function setAddedByGrants(ClientTmKeyStruct $jobKey): void
    {
        $role = self::addedByRole($jobKey);

        $jobKey->r = (bool)$jobKey->{Filter::$GRANTS_MAP[$role]['r']};
        $jobKey->w = (bool)$jobKey->{Filter::$GRANTS_MAP[$role]['w']};
    }

    /**
     * The role whose grants the job uses a key the job owner did not add with: the side whose grants are still set,
     * since removing the key clears that side's grants but keeps its uid. A key added by a logged-out user has no
     * uid at all.
     */
    private static function addedByRole(ClientTmKeyStruct $jobKey): string
    {
        if ($jobKey->r_transl !== null || $jobKey->w_transl !== null) {
            return Filter::ROLE_TRANSLATOR;
        }

        if ($jobKey->r_rev !== null || $jobKey->w_rev !== null) {
            return Filter::ROLE_REVISOR;
        }

        return $jobKey->uid_transl !== null ? Filter::ROLE_TRANSLATOR : Filter::ROLE_REVISOR;
    }
}