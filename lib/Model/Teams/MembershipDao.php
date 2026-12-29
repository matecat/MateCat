<?php
/**
 * Created by PhpStorm.
 * User: fregini
 * Date: 20/12/2016
 * Time: 10:45
 */

namespace Model\Teams;

use Exception;
use Model\DataAccess\AbstractDao;
use Model\DataAccess\IDaoStruct;
use Model\DataAccess\InvalidatesUserProfileCache;
use Model\Users\MetadataDao;
use Model\Users\UserDao;
use Model\Users\UserStruct;
use PDOException;
use ReflectionException;
use TypeError;

class MembershipDao extends AbstractDao
{

    use InvalidatesUserProfileCache;

    const string TABLE = "teams_users";
    const string STRUCT_TYPE = MembershipStruct::class;

    /** @var list<string> */
    protected static array $auto_increment_field = ['id'];
    /** @var list<string> */
    protected static array $primary_keys = ['id'];

    protected static string $_query_team_from_uid_and_id = " SELECT teams.* FROM teams
              JOIN teams_users ON teams_users.id_team = teams.id
            WHERE teams_users.uid = ? AND teams.id = ?
            ";

    protected static string $_query_user_teams = "
          SELECT teams.* FROM teams
              JOIN teams_users ON teams_users.id_team = teams.id
            WHERE teams_users.uid = :uid 
    ";

    protected static string $_query_member_list = "
          SELECT ou.id, ou.id_team, ou.uid, ou.is_admin
          FROM teams_users ou
          WHERE ou.id_team = :id_team
    ";

    protected static string $_delete_member = "
        DELETE FROM teams_users WHERE uid = :uid AND id_team = :id_team
    ";

    /**
     * Find ONE team for the given user. This is to enforce the temporary requirement to
     * have just one team per user.
     *
     * @param UserStruct $user
     *
     * @return null|TeamStruct[]
     * @throws ReflectionException
     * @throws Exception
     */
    public function findUserTeams(UserStruct $user): ?array
    {
        $stmt = $this->_getStatementForQuery(self::$_query_user_teams);

        return $this->_fetchObjectMap(
            $stmt,
            TeamStruct::class,
            [
                'uid' => $user->uid,
            ]
        );
    }

    /**
     * The one way in from outside for a membership write: a caller names the row it added or removed,
     * and the three reads that could still answer as if it were still there - or not yet there - are
     * dropped.
     *
     * A team rename does not come through here. It stales the same reads, because two of them select
     * teams.* through the join, but no membership row changed and the caller holds no membership: see
     * {@see destroyCacheUserTeams()} and {@see destroyCacheMemberListByTeamId()}, which stay public
     * for it.
     *
     * Nor does a batch. destroyCacheMemberListByTeamId() re-reads the member list and invalidates
     * every member's profile, so calling this once per inserted row would sweep the whole team once
     * per member: {@see addMembersByEmail()} evicts per member and lists once, on purpose.
     *
     * @throws PDOException
     * @throws ReflectionException
     * @throws Exception
     * @throws TypeError
     */
    public function destroyCache(MembershipStruct $membership): void
    {
        $uid = $membership->uid ?? throw new TypeError('MembershipStruct::$uid cannot be null');

        $user = new UserStruct();
        $user->uid = $uid;

        $this->destroyCacheUserTeams($user);
        $this->destroyCacheTeamByIdAndUser($membership->id_team, $user);
        $this->destroyCacheMemberListByTeamId($membership->id_team);
    }

    /**
     * Cache deletion for @param UserStruct $user
     *
     * @return bool
     * @throws ReflectionException
     * @throws PDOException
     * @throws Exception
     * @see MembershipDao::findUserTeams
     *
     */
    public function destroyCacheUserTeams(UserStruct $user): bool
    {
        // The one deliberate exception to hooking writes only. Team-shaped changes do not all touch
        // a membership row — a rename touches only the team — and this is the established fan-out
        // point for them: it is already called internally on membership insert and delete, and
        // TeamsController already loops it over every member of a renamed team. Hooking here
        // inherits that whole fan-out instead of duplicating it.
        $this->invalidateUserProfileCache((int)$user->uid);

        $stmt = $this->_getStatementForQuery(self::$_query_user_teams);

        return $this->_destroyObjectCache(
            $stmt,
            TeamStruct::class,
            [
                'uid' => $user->uid,
            ]
        );
    }

    /**
     * Finds a team in user scope.
     *
     * @param int $id
     * @param UserStruct $user
     *
     * @return null|TeamStruct
     * @throws ReflectionException
     * @throws Exception
     */
    public function findTeamByIdAndUser(int $id, UserStruct $user): ?TeamStruct
    {
        $stmt = $this->_getStatementForQuery(self::$_query_team_from_uid_and_id);

        return $this->_fetchObjectMap($stmt, TeamStruct::class, [$user->uid, $id])[0] ?? null;
    }

    /**
     * Cache deletion for @param int $id
     *
     * @param UserStruct $user
     *
     * @return bool
     * @throws ReflectionException
     * @throws PDOException
     * @see MembershipDao::findTeamByIdAndUser
     *
     */
    private function destroyCacheTeamByIdAndUser(int $id, UserStruct $user): bool
    {
        $stmt = $this->_getStatementForQuery(self::$_query_team_from_uid_and_id);

        return $this->_destroyObjectCache($stmt, TeamStruct::class, [$user->uid, $id]);
    }

    /**
     * @param int $id_team
     * @param bool $traverse
     *
     * @return MembershipStruct[]
     * @throws ReflectionException
     * @throws Exception
     */
    public function getMemberListByTeamId(int $id_team, bool $traverse = true): array
    {
        $stmt = $this->_getStatementForQuery(self::$_query_member_list);

        /** @var MembershipStruct[] $members */
        $members = $this->_fetchObjectMap(
            $stmt,
            MembershipStruct::class,
            [
                'id_team' => $id_team,
            ]
        );

        if ($traverse) {
            $membersUIDs = [];
            foreach ($members as $member) {
                $membersUIDs[] = $member->uid;
            }

            $memberUIDs = array_values(array_filter($membersUIDs, fn($v): bool => $v !== null));

            $users = (new UserDao($this->database))->setCacheTTL(60 * 60 * 24)->getByUids($memberUIDs);
            $metadata = (new MetadataDao($this->database))->setCacheTTL(60 * 60 * 24)->getAllByUidList($memberUIDs);

            foreach ($members as $member) {
                if ($member->uid !== null && isset($users[$member->uid])) {
                    $member->setUser($users[$member->uid]);
                }

                if ($member->uid !== null && isset($metadata[$member->uid]) and is_array($metadata[$member->uid])) {
                    $member->setUserMetadata($metadata[$member->uid]);
                }
            }
        }

        return $members;
    }


    /**
     * Destroy cache for
     *
     * @param int $id_team
     *
     * @return bool
     * @throws PDOException
     * @throws ReflectionException  @see MembershipDao::getMemberListByTeamId()
     * @throws Exception
     */
    public function destroyCacheMemberListByTeamId(int $id_team): bool
    {
        $stmt = $this->_getStatementForQuery(self::$_query_member_list);

        $destroyed = $this->_destroyObjectCache(
            $stmt,
            MembershipStruct::class,
            [
                'id_team' => $id_team,
            ]
        );

        // Every member of this team carries the whole member list inside their own cached profile, so
        // a membership change invalidates all of them and not only the member who moved.
        // destroyCacheUserTeams() covers the member whose row changed; this covers the others, which
        // is what the two deleted TeamMembersController invalidation calls used to do for whoever was
        // making the change. Read after the bust above, and through a DAO with the default TTL of 0,
        // so this is the post-change list from a live query rather than the copy just evicted.
        foreach ((new self($this->database))->getMemberListByTeamId($id_team, false) as $member) {
            if ($member->uid !== null) {
                $this->invalidateUserProfileCache($member->uid);
            }
        }

        return $destroyed;
    }

    /**
     * @param int $uid
     * @param int $teamId
     *
     * @return UserStruct|null
     * @throws ReflectionException
     * @throws Exception
     * @throws PDOException
     * @throws TypeError
     */
    public function deleteUserFromTeam(int $uid, int $teamId): ?UserStruct
    {
        $user = (new UserDao($this->database))->setCacheTTL(3600)->getByUid($uid);

        $conn = $this->database->getConnection();
        $stmt = $conn->prepare(self::$_delete_member);
        $stmt->execute([
            'uid' => $uid,
            'id_team' => $teamId
        ]);

        $this->destroyCache(new MembershipStruct(['uid' => $uid, 'id_team' => $teamId]));
        if ($stmt->rowCount()) {
            return $user;
        } else {
            return null;
        }
    }


    /**
     * Puts every address that already has an account into the team, and reports the memberships it
     * created. An address matching no user creates nothing and is not an error: the invitation flow
     * hands over whatever was typed.
     *
     * One INSERT per member, so a failure partway through leaves the team holding half a member
     * list. The guard refuses to start outside a transaction rather than write that; entered inside
     * one already open it is a guest, and the owner's rollback undoes the whole set.
     *
     * @param list<string> $emails
     *
     * @return MembershipStruct[] one entry per address that produced a row, in the order the users
     *                            came back; addresses that matched nothing are absent
     * @throws Exception
     * @throws ReflectionException
     */
    public function addMembersByEmail(TeamStruct $team, array $emails): array
    {
        if (!$this->database->getConnection()->inTransaction()) {
            throw new Exception('This method requires to be wrapped in a transaction');
        }

        $users = (new UserDao($this->database))->getByEmails($emails);

        if (empty($users)) {
            return [];
        }

        $membersList = [];

        foreach ($users as $user) {
            // try to make an insert and ignore pkey errors
            $membershipStruct = (new MembershipStruct([
                'id_team' => $team->id,
                'uid' => $user->uid,
                'is_admin' => $team->created_by == $user->uid
            ]));

            $lastId = $this->insertStruct($membershipStruct, ['ignore' => true]);

            if ($lastId) {
                $membershipStruct->id = $lastId;
                $membershipStruct->setUser($user);
                $membersList[] = $membershipStruct;

                $this->destroyCacheUserTeams($user);
                if ($team->id !== null) {
                    $this->destroyCacheTeamByIdAndUser($team->id, $user);
                }
            }
        }

        if (count($membersList) && $team->id !== null) {
            $this->destroyCacheMemberListByTeamId($team->id);
        }

        return $membersList;
    }

}
