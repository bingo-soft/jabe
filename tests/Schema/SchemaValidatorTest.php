<?php

namespace Tests\Schema;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Jabe\ProcessEngineConfiguration;
use Jabe\ProcessEngineException;
use Jabe\Schema\SchemaValidationResult;
use Jabe\Schema\SchemaValidator;
use PHPUnit\Framework\TestCase;

class SchemaValidatorTest extends TestCase
{
    public function testRequiredTablesAreCanonical(): void
    {
        $this->assertSame([
            'ACT_RU_JOB',
            'ACT_RU_EXECUTION',
            'ACT_RU_TASK',
            'ACT_HI_PROCINST',
            'ACT_HI_ACTINST',
            'ACT_HI_JOB_LOG',
            'ACT_RE_PROCDEF',
            'ACT_GE_BYTEARRAY',
        ], SchemaValidator::requiredTables());
    }

    public function testPostgresValidSchemaMatchesTableNamesCaseInsensitively(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $connection->expects($this->once())
            ->method('fetchOne')
            ->with('SELECT current_schema()')
            ->willReturn('public');
        $connection->expects($this->once())
            ->method('fetchAllAssociative')
            ->with(
                $this->callback(function (string $sql): bool {
                    return str_contains($sql, 'information_schema.tables')
                        && str_contains($sql, 'table_schema = ?')
                        && str_contains($sql, "'PARTITIONED TABLE'")
                        && str_contains($sql, 'LOWER(table_name) IN (?, ?, ?, ?, ?, ?, ?, ?)');
                }),
                $this->callback(function (array $params): bool {
                    return count($params) === 9
                        && $params[0] === 'public'
                        && $params[1] === 'act_ru_job'
                        && $params[8] === 'act_ge_bytearray';
                })
            )
            ->willReturn([
                ['table_name' => 'act_ru_job'],
                ['table_name' => 'ACT_RU_EXECUTION'],
                ['table_name' => 'Act_Ru_Task'],
                ['table_name' => 'act_hi_procinst'],
                ['table_name' => 'act_hi_actinst'],
                ['table_name' => 'act_hi_job_log'],
                ['table_name' => 'act_re_procdef'],
                ['table_name' => 'act_ge_bytearray'],
            ]);

        $result = SchemaValidator::validateConnection($connection);

        $this->assertInstanceOf(SchemaValidationResult::class, $result);
        $this->assertTrue($result->isValid());
        $this->assertSame([], $result->getMissingTables());
        $this->assertSame(SchemaValidator::requiredTables(), $result->getPresentTables());
        $this->assertNull($result->getFirstMissingTable());
        $this->assertSame('public', $result->getSchema());
        $this->assertSame('', $result->getTablePrefix());
    }

    public function testPostgresReportsMissingTable(): void
    {
        $present = array_values(array_filter(
            SchemaValidator::requiredTables(),
            fn (string $table) => $table !== 'ACT_RU_JOB'
        ));

        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $connection->method('fetchOne')->willReturn('public');
        $connection->expects($this->once())
            ->method('fetchAllAssociative')
            ->willReturn(array_map(fn (string $table) => ['table_name' => strtolower($table)], $present));

        $result = SchemaValidator::validateConnection($connection);

        $this->assertFalse($result->isValid());
        $this->assertSame(['ACT_RU_JOB'], $result->getMissingTables());
        $this->assertSame('ACT_RU_JOB', $result->getFirstMissingTable());
        $this->assertSame($present, $result->getPresentTables());
    }

    public function testEmptySchemaReportsAllTablesMissing(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $connection->method('fetchOne')->willReturn('public');
        $connection->method('fetchAllAssociative')->willReturn([]);

        $result = SchemaValidator::validateConnection($connection);

        $this->assertFalse($result->isValid());
        $this->assertSame(SchemaValidator::requiredTables(), $result->getMissingTables());
        $this->assertSame('ACT_RU_JOB', $result->getFirstMissingTable());
    }

    public function testConfiguredSchemaAndTablePrefixAreApplied(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $connection->expects($this->never())->method('fetchOne');
        $connection->expects($this->once())
            ->method('fetchAllAssociative')
            ->with(
                $this->callback(function (string $sql): bool {
                    return str_contains($sql, 'table_schema = ?');
                }),
                $this->callback(function (array $params): bool {
                    return count($params) === 9
                        && $params[0] === 'custom_schema'
                        && $params[1] === 'pre_act_ru_job'
                        && $params[8] === 'pre_act_ge_bytearray';
                })
            )
            ->willReturn(array_map(
                fn (string $table) => ['table_name' => 'pre_' . strtolower($table)],
                SchemaValidator::requiredTables()
            ));

        $result = SchemaValidator::validateConnection($connection, 'custom_schema', 'custom_schema.PRE_');

        $this->assertTrue($result->isValid());
        $this->assertSame('custom_schema', $result->getSchema());
        $this->assertSame('custom_schema.PRE_', $result->getTablePrefix());
    }

    public function testSchemaCanBeInferredFromTablePrefix(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $connection->expects($this->never())->method('fetchOne');
        $connection->expects($this->once())
            ->method('fetchAllAssociative')
            ->with(
                $this->anything(),
                $this->callback(function (array $params): bool {
                    return count($params) === 9
                        && $params[0] === 'tenant_schema'
                        && $params[1] === 'act_ru_job';
                })
            )
            ->willReturn(array_map(
                fn (string $table) => ['table_name' => strtolower($table)],
                SchemaValidator::requiredTables()
            ));

        $result = SchemaValidator::validateConnection($connection, null, 'tenant_schema.');

        $this->assertTrue($result->isValid());
        $this->assertSame('tenant_schema', $result->getSchema());
    }

    public function testTablePrefixWithoutSchemaUsesCurrentSchema(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $connection->expects($this->once())
            ->method('fetchOne')
            ->with('SELECT current_schema()')
            ->willReturn('public');
        $connection->expects($this->once())
            ->method('fetchAllAssociative')
            ->with(
                $this->anything(),
                $this->callback(function (array $params): bool {
                    return count($params) === 9
                        && $params[0] === 'public'
                        && $params[1] === 'engine_act_ru_job'
                        && $params[8] === 'engine_act_ge_bytearray';
                })
            )
            ->willReturn(array_map(
                fn (string $table) => ['table_name' => 'engine_' . strtolower($table)],
                SchemaValidator::requiredTables()
            ));

        $result = SchemaValidator::validateConnection($connection, null, 'engine_');

        $this->assertTrue($result->isValid());
        $this->assertSame('public', $result->getSchema());
        $this->assertSame('engine_', $result->getTablePrefix());
    }

    public function testMySqlUsesCurrentDatabase(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->expects($this->once())
            ->method('fetchOne')
            ->with('SELECT DATABASE()')
            ->willReturn('jabe_db');
        $connection->expects($this->once())
            ->method('fetchAllAssociative')
            ->with(
                $this->callback(function (string $sql): bool {
                    return str_contains($sql, 'information_schema.tables')
                        && str_contains($sql, "table_type = 'BASE TABLE'")
                        && str_contains($sql, 'LOWER(table_name) IN (?, ?, ?, ?, ?, ?, ?, ?)');
                }),
                $this->callback(function (array $params): bool {
                    return count($params) === 9
                        && $params[0] === 'jabe_db'
                        && $params[1] === 'act_ru_job';
                })
            )
            ->willReturn(array_map(
                fn (string $table) => ['table_name' => strtolower($table)],
                SchemaValidator::requiredTables()
            ));

        $result = SchemaValidator::validateConnection($connection);

        $this->assertTrue($result->isValid());
        $this->assertSame('jabe_db', $result->getSchema());
    }

    public function testUnsupportedPlatformIsRejected(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new SqlitePlatform());

        $this->expectException(ProcessEngineException::class);
        $this->expectExceptionMessage('Schema validation is not supported');

        SchemaValidator::validateConnection($connection);
    }

    public function testConfigurationValidationRequiresDriverOrUrl(): void
    {
        $configuration = $this->createMock(ProcessEngineConfiguration::class);

        $this->expectException(ProcessEngineException::class);
        $this->expectExceptionMessage('Database driver or URL must be configured');

        SchemaValidator::validateConfiguration($configuration);
    }
}
