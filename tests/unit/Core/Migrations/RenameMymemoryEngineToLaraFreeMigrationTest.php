<?php

declare(strict_types=1);

namespace Matecat\Core\Migrations;

use Matecat\TestHelpers\AbstractTest;
use Matecat\TestHelpers\RealSqlDaoTestTrait;
use Model\DataAccess\Database;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use RuntimeException;

/**
 * The rename of the MyMemory engine (id 1) to "Lara (free)", and back.
 *
 * Each test runs inside a transaction it rolls back: the seeded engine 1 must come out unchanged.
 */
#[Group('PersistenceNeeded')]
#[Group('DaoRealSql')]
class RenameMymemoryEngineToLaraFreeMigrationTest extends AbstractTest
{
    use RealSqlDaoTestTrait;

    private const string MIGRATION = __DIR__ . '/../../../../migrations/20261214120000_rename_mymemory_engine_to_lara_free.php';

    private PDO $pdo;

    protected function realSqlTableDeps(): array
    {
        return ['engines'];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->realSqlSetUp();

        $database = $this->realSqlDb();
        if (!$database instanceof Database) {
            throw new RuntimeException('The migration tests need the concrete Database to roll back');
        }

        $database->begin();
        $this->pdo = $database->getConnection();
    }

    protected function tearDown(): void
    {
        // Not realSqlDb(): after a skipped setUp it would open a connection only to roll it back.
        $database = $this->realSqlConnection;
        if ($database instanceof Database) {
            $database->rollback();
        }

        $this->realSqlTearDown(static function (): void {
        });
        parent::tearDown();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function classLoadProvider(): array
    {
        return [
            'short class_load' => ['MyMemory'],
            'namespaced class_load' => ['Utils\Engines\MyMemory'],
        ];
    }

    #[Test]
    #[DataProvider('classLoadProvider')]
    public function engineOneIsRenamedAndRestoredWhateverFormItsClassLoadHas(string $classLoad): void
    {
        $stmt = $this->pdo->prepare("UPDATE engines SET name = 'ModernMT Lite', class_load = :class_load WHERE id = 1");
        $stmt->execute(['class_load' => $classLoad]);

        $this->runMigrationSql('sql_up');
        self::assertSame('Lara (free)', $this->engineOneName());

        $this->runMigrationSql('sql_down');
        self::assertSame('ModernMT Lite', $this->engineOneName());
    }

    #[Test]
    public function anotherEngineInIdOneIsLeftAlone(): void
    {
        $this->pdo->exec("UPDATE engines SET name = 'Not MyMemory', class_load = 'Utils\\\\Engines\\\\DeepL' WHERE id = 1");

        $this->runMigrationSql('sql_up');

        self::assertSame('Not MyMemory', $this->engineOneName());
    }

    /**
     * Executes the migration's `sql_up` or `sql_down` as AbstractMatecatMigration would, statement
     * by statement, on the test connection.
     */
    private function runMigrationSql(string $property): void
    {
        if (!class_exists('Phinx\Migration\AbstractMigration')) {
            require_once __DIR__ . '/PhinxAbstractMigrationStub.php';
        }
        require_once dirname(self::MIGRATION) . '/AbstractMatecatMigration.php';
        require_once self::MIGRATION;

        $statements = (new ReflectionClass(\RenameMymemoryEngineToLaraFree::class))->getDefaultProperties()[$property];

        foreach ((array)$statements as $sql) {
            $this->pdo->exec($sql);
        }
    }

    private function engineOneName(): string
    {
        return (string)$this->pdo->query('SELECT name FROM engines WHERE id = 1')->fetchColumn();
    }
}
