<?php

namespace zap\tests\db;

use InvalidArgumentException;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use zap\DB;
use zap\db\Query;
use zap\db\ZPDO;

/**
 * SQL 标识符引用、操作符白名单与参数绑定回归测试。
 */
final class SqlInjectionRegressionTest extends TestCase
{
    private string $file;

    private ZPDO $db;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/zap_sqlsec_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '.sqlite';
        @unlink($this->file);

        $setup = new PDO('sqlite:' . $this->file);
        $setup->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, name TEXT)');
        $stmt = $setup->prepare('INSERT INTO t (name) VALUES (?)');
        for ($i = 1; $i <= 5; $i++) {
            $stmt->execute(['row' . $i]);
        }
        unset($setup);

        $this->db = new ZPDO(['driver' => 'sqlite', 'dsn' => 'sqlite:' . $this->file, 'prefix' => '']);
    }

    protected function tearDown(): void
    {
        $prop = new ReflectionProperty(DB::class, 'connections');
        $prop->setValue(null, []);
        unset($this->db);
        @unlink($this->file);
    }

    private function withDriver(string $driver, string $prefix, callable $fn): mixed
    {
        $driverProp = new ReflectionProperty(ZPDO::class, 'driver');
        $prefixProp = new ReflectionProperty(ZPDO::class, 'tablePrefix');
        $oldDriver = $driverProp->getValue($this->db);
        $oldPrefix = $prefixProp->getValue($this->db);
        $driverProp->setValue($this->db, $driver);
        $prefixProp->setValue($this->db, $prefix);
        try {
            return $fn($this->db);
        } finally {
            $driverProp->setValue($this->db, $oldDriver);
            $prefixProp->setValue($this->db, $oldPrefix);
        }
    }

    public function testQuoteColumnEscapesEmbeddedQuotesForAllDrivers(): void
    {
        $this->assertSame('"a""b"', $this->withDriver('sqlite', '', fn (ZPDO $db) => $db->quoteColumn('a"b')));
        $this->assertSame('`a``b`', $this->withDriver('mysql', '', fn (ZPDO $db) => $db->quoteColumn('a`b')));
        $this->assertSame('"a""b"', $this->withDriver('pgsql', '', fn (ZPDO $db) => $db->quoteColumn('a"b')));
        $this->assertSame('[a]]b]', $this->withDriver('mssql', '', fn (ZPDO $db) => $db->quoteColumn('a]b')));
        $this->assertSame('"t"."id"', $this->db->quoteColumn('t.id'));
        $this->assertSame('"t".*', $this->db->quoteColumn('t.*'));
    }

    public function testQuoteTableEscapesEmbeddedQuotesAndAppliesPrefix(): void
    {
        $this->assertSame('"zap_a""b"', $this->withDriver('sqlite', 'zap_', fn (ZPDO $db) => $db->quoteTable('a"b')));
        $this->assertSame('`zap_a``b`', $this->withDriver('mysql', 'zap_', fn (ZPDO $db) => $db->quoteTable('a`b')));
        $this->assertSame('"zap_t"', $this->withDriver('pgsql', 'zap_', fn (ZPDO $db) => $db->quoteTable('t')));
    }

    public function testPrepareSqlReplacesTablePlaceholderWithoutPrefix(): void
    {
        $this->assertSame('SELECT * FROM "t"', $this->db->prepareSQL('SELECT * FROM {t}'));
    }

    public function testWhereRejectsUnsupportedOperator(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Query($this->db, 't'))->where('id', '= 1 OR 1=1 --', 1)->getSQL();
    }

    public function testWhereRejectsUnsupportedBoolean(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Query($this->db, 't'))->where(['id' => ['operator' => '=', 'value' => 1, 'boolean' => 'OR 1=1']]);
    }

    public function testMaliciousColumnNameIsNeutralised(): void
    {
        $sql = (new Query($this->db, 't'))
            ->where('id) OR 1=1 --', '=', 1)
            ->getSQL();

        $this->assertStringContainsString('"id) OR 1=1 --" = :', $sql);

        try {
            $result = (new Query($this->db, 't'))->where('id) OR 1=1 --', '=', 1)->count();
            // SQLite falls back to treating a double-quoted unknown name as a string literal.
            $this->assertSame(0, (int) $result);
        } catch (PDOException) {
            // Other drivers reject the unknown column; both outcomes mean the SQL was neutralised.
        }
        $this->assertSame(5, (int) $this->db->query('SELECT COUNT(*) FROM "t"')->fetchColumn());
    }

    public function testCountAndAggregateQuoteColumnNames(): void
    {
        $this->assertSame(5, (new Query($this->db, 't'))->count('name'));
        $this->assertSame(5, (int) (new Query($this->db, 't'))->max('id'));

        try {
            $result = (new Query($this->db, 't'))->count('name) FROM t; DROP TABLE t; --');
            $this->assertSame(5, (int) $result);
        } catch (PDOException) {
        }
        $this->assertSame(5, (int) $this->db->query('SELECT COUNT(*) FROM "t"')->fetchColumn());
    }

    public function testWhereColumnQuotesBothSidesExactlyOnce(): void
    {
        $sql = (new Query($this->db, 't'))->whereColumn('id', '=', 'id')->getSQL();

        $this->assertStringContainsString('"id" = "id"', $sql);
        $this->assertStringNotContainsString('"""id"""', $sql);
    }

    public function testExecInsertBindsParameters(): void
    {
        $prop = new ReflectionProperty(DB::class, 'connections');
        $prop->setValue(null, ['default' => $this->db]);

        DB::execInsert('INSERT INTO {t} (name) VALUES (:name)', ['name' => 'bound_value']);

        $this->assertSame(
            1,
            (int) $this->db->query('SELECT COUNT(*) FROM "t" WHERE "name" = :name', ['name' => 'bound_value'])->fetchColumn()
        );
    }
}
