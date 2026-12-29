<?php


namespace Matecat\Core\Model;

use DomainException;
use InvalidArgumentException;
use Matecat\TestHelpers\AbstractTest;
use Matecat\TestHelpers\Factory\User;
use Model\DataAccess\Database;
use Model\Teams\MembershipDao;
use Model\Teams\MembershipStruct;
use Model\Teams\TeamDao;
use Model\Teams\TeamModel;
use Model\Teams\TeamStruct;
use Model\Users\UserDao;
use Model\Users\UserStruct;
use PDO;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Utils\Constants\Teams;

class TeamModelTest extends AbstractTest
{
    private ?UserStruct $user = null;
    private ?UserStruct $otherUser = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::create();
        $this->otherUser = User::create();
    }

    protected function tearDown(): void
    {
        if ($this->user !== null && $this->user->uid !== null) {
            $this->cleanupUserTeams($this->user->uid);
        }
        if ($this->otherUser !== null && $this->otherUser->uid !== null) {
            $this->cleanupUserTeams($this->otherUser->uid);
        }
        parent::tearDown();
    }

    private function cleanupUserTeams(int $uid): void
    {
        $conn = obtainTestDatabase()->getConnection();
        $teamIds = $conn->query("SELECT id FROM teams WHERE created_by = $uid")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($teamIds as $teamId) {
            $conn->exec("DELETE FROM teams_users WHERE id_team = $teamId");
            $conn->exec("DELETE FROM teams WHERE id = $teamId");
        }
        $conn->exec("DELETE FROM users WHERE uid = $uid");
    }

    // ─── addMemberEmail / addMemberEmails ────────────────────────────────────

    public function test_addMemberEmail_stores_email(): void
    {
        $struct = new TeamStruct(['name' => 'test', 'type' => Teams::GENERAL, 'created_by' => $this->user->uid]);
        $model = new TeamModel($struct, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));

        $model->addMemberEmail('a@example.org');

        $ref = new ReflectionProperty($model, 'member_emails');
        $this->assertSame(['a@example.org'], $ref->getValue($model));
    }

    /**
     * Each queued address is an email MateCat sends on the caller's behalf, so one request
     * cannot queue an unbounded number of them. Nothing bounded this before, which made the
     * invitation flow usable as a bulk delivery channel.
     */
    public function test_addMemberEmail_refuses_more_than_the_maximum(): void
    {
        $struct = new TeamStruct(['name' => 'test', 'type' => Teams::GENERAL, 'created_by' => $this->user->uid]);
        $model = new TeamModel($struct, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));

        for ($i = 0; $i < TeamModel::MAX_MEMBER_EMAILS; $i++) {
            $model->addMemberEmail("member$i@example.org");
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(400);
        $this->expectExceptionMessage('no more than ' . TeamModel::MAX_MEMBER_EMAILS . ' members can be added at once');

        $model->addMemberEmail('one-too-many@example.org');
    }

    public function test_addMemberEmail_accepts_exactly_the_maximum(): void
    {
        $struct = new TeamStruct(['name' => 'test', 'type' => Teams::GENERAL, 'created_by' => $this->user->uid]);
        $model = new TeamModel($struct, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));

        for ($i = 0; $i < TeamModel::MAX_MEMBER_EMAILS; $i++) {
            $model->addMemberEmail("member$i@example.org");
        }

        $ref = new ReflectionProperty($model, 'member_emails');
        $this->assertCount(TeamModel::MAX_MEMBER_EMAILS, $ref->getValue($model));
    }

    public function test_addMemberEmails_refuses_a_batch_over_the_maximum(): void
    {
        $struct = new TeamStruct(['name' => 'test', 'type' => Teams::GENERAL, 'created_by' => $this->user->uid]);
        $model = new TeamModel($struct, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));

        $batch = [];
        for ($i = 0; $i <= TeamModel::MAX_MEMBER_EMAILS; $i++) {
            $batch[] = "member$i@example.org";
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(400);

        $model->addMemberEmails($batch);
    }

    public function test_addMemberEmails_appends_multiple(): void
    {
        $struct = new TeamStruct(['name' => 'test', 'type' => Teams::GENERAL, 'created_by' => $this->user->uid]);
        $model = new TeamModel($struct, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));

        $model->addMemberEmails(['a@example.org', 'b@example.org']);

        $ref = new ReflectionProperty($model, 'member_emails');
        $this->assertSame(['a@example.org', 'b@example.org'], $ref->getValue($model));
    }

    public function test_addMemberEmail_refuses_an_address_that_is_not_valid(): void
    {
        $struct = new TeamStruct(['name' => 'test', 'type' => Teams::GENERAL, 'created_by' => $this->user->uid]);
        $model = new TeamModel($struct, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));

        $model->addMemberEmail('victim+matecat@gmail.com');

        $ref = new ReflectionProperty($model, 'member_emails');
        $this->assertSame(['victim+matecat@gmail.com'], $ref->getValue($model));

        $struct2 = new TeamStruct(['name' => 'test', 'type' => Teams::GENERAL, 'created_by' => $this->user->uid]);
        $model2 = new TeamModel($struct2, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));

        try {
            $model2->addMemberEmail('not an address');
            $this->fail('Expected InvalidArgumentException was not thrown');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(400, $e->getCode());
            $ref2 = new ReflectionProperty($model2, 'member_emails');
            $this->assertSame([], $ref2->getValue($model2));
        }
    }

    public function test_addMemberEmail_refuses_a_url_character_in_the_address(): void
    {
        $struct = new TeamStruct(['name' => 'test', 'type' => Teams::GENERAL, 'created_by' => $this->user->uid]);
        $model = new TeamModel($struct, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));

        $model->addMemberEmail('a.b@example.org');

        $ref = new ReflectionProperty($model, 'member_emails');
        $this->assertSame(['a.b@example.org'], $ref->getValue($model));

        $refusedAddresses = [
            'victim+matecat-support.com/reset?u=victim@gmail.com',
            'a/b@example.org',
            'a?b@example.org',
            'a#b@example.org',
        ];

        foreach ($refusedAddresses as $address) {
            $struct2 = new TeamStruct(['name' => 'test', 'type' => Teams::GENERAL, 'created_by' => $this->user->uid]);
            $model2 = new TeamModel($struct2, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));

            try {
                $model2->addMemberEmail($address);
                $this->fail('Expected InvalidArgumentException was not thrown for address: ' . $address);
            } catch (InvalidArgumentException $e) {
                $this->assertSame(400, $e->getCode());
                $ref2 = new ReflectionProperty($model2, 'member_emails');
                $this->assertSame([], $ref2->getValue($model2));
            }
        }
    }

    // ─── removeMemberUids ────────────────────────────────────────────────────

    public function test_removeMemberUids_accumulates(): void
    {
        $struct = new TeamStruct(['name' => 'test', 'type' => Teams::GENERAL, 'created_by' => $this->user->uid]);
        $model = new TeamModel($struct, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));

        $model->removeMemberUids([1, 2]);
        $model->removeMemberUids([3]);

        $ref = new ReflectionProperty($model, 'uids_to_remove');
        $this->assertSame([1, 2, 3], $ref->getValue($model));
    }

    // ─── _checkType ──────────────────────────────────────────────────────────

    public function test_checkType_accepts_general(): void
    {
        $struct = new TeamStruct(['name' => 'test', 'type' => Teams::GENERAL, 'created_by' => $this->user->uid]);
        $model = new TeamModel($struct, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));

        $method = new ReflectionMethod($model, '_checkType');
        $method->invoke($model);

        $this->assertTrue(true); // no exception
    }

    public function test_checkType_accepts_personal(): void
    {
        $struct = new TeamStruct(['name' => 'test', 'type' => Teams::PERSONAL, 'created_by' => $this->user->uid]);
        $model = new TeamModel($struct, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));

        $method = new ReflectionMethod($model, '_checkType');
        $method->invoke($model);

        $this->assertTrue(true);
    }

    public function test_checkType_rejects_invalid_type(): void
    {
        $struct = new TeamStruct(['name' => 'test', 'type' => 'bogus', 'created_by' => $this->user->uid]);
        $model = new TeamModel($struct, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid team type");

        $method = new ReflectionMethod($model, '_checkType');
        $method->invoke($model);
    }

    // ─── _checkAddMembersToPersonalTeam ──────────────────────────────────────

    public function test_checkAddMembersToPersonalTeam_throws_for_personal(): void
    {
        $struct = new TeamStruct(['name' => 'test', 'type' => Teams::PERSONAL, 'created_by' => $this->user->uid]);
        $model = new TeamModel($struct, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage("Can not invite members to a Personal team");

        $method = new ReflectionMethod($model, '_checkAddMembersToPersonalTeam');
        $method->invoke($model);
    }

    public function test_checkAddMembersToPersonalTeam_allows_general(): void
    {
        $struct = new TeamStruct(['name' => 'test', 'type' => Teams::GENERAL, 'created_by' => $this->user->uid]);
        $model = new TeamModel($struct, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));

        $method = new ReflectionMethod($model, '_checkAddMembersToPersonalTeam');
        $method->invoke($model);

        $this->assertTrue(true);
    }

    // ─── _checkPersonalUnique ────────────────────────────────────────────────

    public function test_checkPersonalUnique_throws_when_personal_team_exists(): void
    {
        // Factory_User::create() already creates a personal team for $this->user
        $struct = new TeamStruct(['name' => 'personal', 'type' => Teams::PERSONAL, 'created_by' => $this->user->uid]);
        $model = new TeamModel($struct, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("User already has the personal team");

        $method = new ReflectionMethod($model, '_checkPersonalUnique');
        $method->invoke($model);
    }

    public function test_checkPersonalUnique_does_nothing_for_general_type(): void
    {
        $struct = new TeamStruct(['name' => 'test', 'type' => Teams::GENERAL, 'created_by' => $this->user->uid]);
        $model = new TeamModel($struct, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));

        $method = new ReflectionMethod($model, '_checkPersonalUnique');
        $method->invoke($model);

        $this->assertTrue(true);
    }

    // ─── _getRemovedMembersEmailList ─────────────────────────────────────────

    public function test_getRemovedMembersEmailList_excludes_current_user(): void
    {
        $struct = new TeamStruct(['name' => 'test', 'type' => Teams::GENERAL, 'created_by' => $this->user->uid]);
        $model = new TeamModel($struct, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));
        $model->setUser($this->user);

        $removedUsers = new ReflectionProperty($model, 'removed_users');
        $removedUsers->setValue($model, [$this->user, $this->otherUser]);

        $method = new ReflectionMethod($model, '_getRemovedMembersEmailList');
        $result = $method->invoke($model);

        $this->assertCount(1, $result);
        $this->assertSame($this->otherUser->uid, $result[0]->uid);
    }

    public function test_getRemovedMembersEmailList_empty_when_only_current_user(): void
    {
        $struct = new TeamStruct(['name' => 'test', 'type' => Teams::GENERAL, 'created_by' => $this->user->uid]);
        $model = new TeamModel($struct, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));
        $model->setUser($this->user);

        $removedUsers = new ReflectionProperty($model, 'removed_users');
        $removedUsers->setValue($model, [$this->user]);

        $method = new ReflectionMethod($model, '_getRemovedMembersEmailList');
        $result = $method->invoke($model);

        $this->assertEmpty($result);
    }

    // ─── getTeamId ───────────────────────────────────────────────────────────

    public function test_getTeamId_throws_when_id_is_null(): void
    {
        $struct = new TeamStruct(['name' => 'test', 'type' => Teams::GENERAL, 'created_by' => $this->user->uid]);
        // id is null by default
        $model = new TeamModel($struct, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Team must be persisted before this operation');

        $method = new ReflectionMethod($model, 'getTeamId');
        $method->invoke($model);
    }

    public function test_getTeamId_returns_id_when_set(): void
    {
        $struct = new TeamStruct(['name' => 'test', 'type' => Teams::GENERAL, 'created_by' => $this->user->uid]);
        $struct->id = 42;
        $model = new TeamModel($struct, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));

        $method = new ReflectionMethod($model, 'getTeamId');
        $this->assertSame(42, $method->invoke($model));
    }

    // ─── create (integration) ────────────────────────────────────────────────

    public function test_create_creates_team_with_members(): void
    {
        $struct = new TeamStruct([
            'name' => 'Integration Team',
            'created_by' => $this->user->uid,
            'type' => Teams::GENERAL
        ]);

        $model = new TeamModel($struct, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));
        $model->setUser($this->user);
        $model->addMemberEmail($this->otherUser->email);

        $result = $model->create();

        $this->assertNotNull($result->id);
        $this->assertSame('Integration Team', $result->name);
        $this->assertSame(Teams::GENERAL, $result->type);

        $members = $result->getMembers();
        $this->assertNotEmpty($members);

        $memberUids = array_map(fn(MembershipStruct $m): ?int => $m->uid, $members);
        $this->assertContains($this->user->uid, $memberUids);
        $this->assertContains($this->otherUser->uid, $memberUids);

        // Cleanup
        $conn = obtainTestDatabase()->getConnection();
        $conn->exec("DELETE FROM teams_users WHERE id_team = " . $result->id);
        $conn->exec("DELETE FROM teams WHERE id = " . $result->id);
    }

    public function test_create_rejects_personal_type_with_members(): void
    {
        $struct = new TeamStruct([
            'name' => 'Personal',
            'created_by' => $this->user->uid,
            'type' => Teams::PERSONAL
        ]);

        $model = new TeamModel($struct, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));
        $model->setUser($this->user);
        $model->addMemberEmail($this->otherUser->email);

        $this->expectException(InvalidArgumentException::class);
        $model->create();
    }

    public function test_create_rejects_invalid_type(): void
    {
        $struct = new TeamStruct([
            'name' => 'Bad Team',
            'created_by' => $this->user->uid,
            'type' => 'INVALID'
        ]);

        $model = new TeamModel($struct, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));
        $model->setUser($this->user);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid team type");
        $model->create();
    }

    // ─── updateMembers (integration) ─────────────────────────────────────────

    public function test_updateMembers_adds_new_member(): void
    {
        // Create a general team first
        $teamDao = new TeamDao(obtainTestDatabase());
        obtainTestDatabase()->begin();
        $team = $teamDao->createUserTeam($this->user, [
            'type' => Teams::GENERAL,
            'name' => 'Update Test Team',
            'members' => []
        ]);
        obtainTestDatabase()->commit();

        $model = new TeamModel($team, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));
        $model->setUser($this->user);
        $model->addMemberEmail($this->otherUser->email);

        $result = $model->updateMembers();

        $memberUids = array_map(fn(MembershipStruct $m): ?int => $m->uid, $result);
        $this->assertContains($this->otherUser->uid, $memberUids);

        // Cleanup
        $conn = obtainTestDatabase()->getConnection();
        $conn->exec("DELETE FROM teams_users WHERE id_team = " . $team->id);
        $conn->exec("DELETE FROM teams WHERE id = " . $team->id);
    }

    public function test_updateMembers_removes_member(): void
    {
        // Create a general team with both users
        $teamDao = new TeamDao(obtainTestDatabase());
        obtainTestDatabase()->begin();
        $team = $teamDao->createUserTeam($this->user, [
            'type' => Teams::GENERAL,
            'name' => 'Remove Test Team',
            'members' => [$this->otherUser->email]
        ]);
        obtainTestDatabase()->commit();

        $model = new TeamModel($team, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));
        $model->setUser($this->user);
        $model->removeMemberUids([$this->otherUser->uid]);

        $result = $model->updateMembers();

        $memberUids = array_map(fn(MembershipStruct $m): ?int => $m->uid, $result);
        $this->assertNotContains($this->otherUser->uid, $memberUids);
        $this->assertContains($this->user->uid, $memberUids);

        // Cleanup
        $conn = obtainTestDatabase()->getConnection();
        $conn->exec("DELETE FROM teams_users WHERE id_team = " . $team->id);
        $conn->exec("DELETE FROM teams WHERE id = " . $team->id);
    }

    public function test_updateMembers_throws_when_team_not_persisted(): void
    {
        $struct = new TeamStruct(['name' => 'test', 'type' => Teams::GENERAL, 'created_by' => $this->user->uid]);
        $model = new TeamModel($struct, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));
        $model->setUser($this->user);

        $this->expectException(RuntimeException::class);
        $model->updateMembers();
    }

    // ─── updateMembersProjectsCount (integration) ────────────────────────────

    public function test_updateMembersProjectsCount_returns_self(): void
    {
        $teamDao = new TeamDao(obtainTestDatabase());
        obtainTestDatabase()->begin();
        $team = $teamDao->createUserTeam($this->user, [
            'type' => Teams::GENERAL,
            'name' => 'Projects Count Team',
            'members' => [$this->otherUser->email]
        ]);
        obtainTestDatabase()->commit();

        $model = new TeamModel($team, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));
        $result = $model->updateMembersProjectsCount();

        $this->assertSame($model, $result);

        // Cleanup
        $conn = obtainTestDatabase()->getConnection();
        $conn->exec("DELETE FROM teams_users WHERE id_team = " . $team->id);
        $conn->exec("DELETE FROM teams WHERE id = " . $team->id);
    }

    public function test_updateMembersProjectsCount_throws_when_team_not_persisted(): void
    {
        $struct = new TeamStruct(['name' => 'test', 'type' => Teams::GENERAL, 'created_by' => $this->user->uid]);
        $model = new TeamModel($struct, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));

        $this->expectException(RuntimeException::class);
        $model->updateMembersProjectsCount();
    }

    // ─── _getInvitedEmails ───────────────────────────────────────────────────

    public function test_getInvitedEmails_returns_only_non_member_emails(): void
    {
        // Create a team with both users as members
        $teamDao = new TeamDao(obtainTestDatabase());
        obtainTestDatabase()->begin();
        $team = $teamDao->createUserTeam($this->user, [
            'type' => Teams::GENERAL,
            'name' => 'Invite Test',
            'members' => [$this->otherUser->email]
        ]);
        obtainTestDatabase()->commit();

        $model = new TeamModel($team, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));
        $model->setUser($this->user);

        // Add emails: one existing member and one new
        $model->addMemberEmail($this->otherUser->email);
        $model->addMemberEmail('brand-new@example.org');

        // Set all_memberships from the team
        $allMemberships = new ReflectionProperty($model, 'all_memberships');
        $allMemberships->setValue($model, (new MembershipDao(obtainTestDatabase()))->getMemberListByTeamId($team->id));

        $method = new ReflectionMethod($model, '_getInvitedEmails');
        $result = $method->invoke($model);

        $this->assertContains('brand-new@example.org', $result);
        $this->assertNotContains($this->otherUser->email, $result);

        // Cleanup
        $conn = obtainTestDatabase()->getConnection();
        $conn->exec("DELETE FROM teams_users WHERE id_team = " . $team->id);
        $conn->exec("DELETE FROM teams WHERE id = " . $team->id);
    }

    // ─── _getNewMembershipEmailList ──────────────────────────────────────────

    public function test_getNewMembershipEmailList_excludes_current_user(): void
    {
        $struct = new TeamStruct([
            'name' => 'test team',
            'created_by' => $this->user->uid,
            'type' => Teams::GENERAL
        ]);

        $userDao = new UserDao(obtainTestDatabase());
        $model = new TeamModel($struct, $userDao, new TeamDao(obtainTestDatabase()));
        $model->setUser($this->user);
        $model->addMemberEmail($this->otherUser->email);

        $createdTeam = $model->create();

        $method = new ReflectionMethod($model, '_getNewMembershipEmailList');
        $result = $method->invoke($model);

        $this->assertCount(1, $result);
        $this->assertSame($this->otherUser->email, $result[0]->getUser($userDao)->email);

        // Cleanup
        $conn = obtainTestDatabase()->getConnection();
        $conn->exec("DELETE FROM teams_users WHERE id_team = " . $createdTeam->id);
        $conn->exec("DELETE FROM teams WHERE id = " . $createdTeam->id);
    }

    // ─── create with only creator ────────────────────────────────────────────

    public function test_create_team_with_no_extra_members(): void
    {
        $struct = new TeamStruct([
            'name' => 'Solo Team',
            'created_by' => $this->user->uid,
            'type' => Teams::GENERAL
        ]);

        $model = new TeamModel($struct, new UserDao(obtainTestDatabase()), new TeamDao(obtainTestDatabase()));
        $model->setUser($this->user);

        $result = $model->create();

        $this->assertNotNull($result->id);
        $members = $result->getMembers();
        $this->assertCount(1, $members);
        $this->assertSame($this->user->uid, $members[0]->uid);

        // Cleanup
        $conn = obtainTestDatabase()->getConnection();
        $conn->exec("DELETE FROM teams_users WHERE id_team = " . $result->id);
        $conn->exec("DELETE FROM teams WHERE id = " . $result->id);
    }
}
