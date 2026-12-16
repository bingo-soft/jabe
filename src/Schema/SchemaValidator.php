<?php

namespace Jabe\Schema;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Jabe\Impl\Cfg\ProcessEngineConfigurationImpl;
use Jabe\ProcessEngineConfiguration;
use Jabe\ProcessEngineException;

/**
 * Read-only preflight validation of the minimum Jabe schema required at runtime.
 */
class SchemaValidator
{
    public const REQUIRED_TABLES = [
        'ACT_RU_JOB',
        'ACT_RU_EXECUTION',
        'ACT_RU_TASK',
        'ACT_HI_PROCINST',
        'ACT_HI_ACTINST',
        'ACT_HI_JOB_LOG',
        'ACT_RE_PROCDEF',
        'ACT_GE_BYTEARRAY',
    ];

    protected ?string $schema;
    protected string $tablePrefix;

    public function __construct(?string $schema = null, ?string $tablePrefix = '')
    {
        $this->schema = self::normalizeOptional($schema);
        $this->tablePrefix = $tablePrefix ?? '';
    }

    public static function requiredTables(): array
    {
        return self::REQUIRED_TABLES;
    }

    public static function validateConnection(
        Connection $connection,
        ?string $schema = null,
        ?string $tablePrefix = ''
    ): SchemaValidationResult {
        return (new self($schema, $tablePrefix))->validate($connection);
    }

    /**
     * Builds a short-lived connection from the engine configuration and validates the schema.
     * Does not initialize or start a process engine.
     */
    public static function validateConfiguration(ProcessEngineConfiguration $configuration): SchemaValidationResult
    {
        $schema = null;
        $tablePrefix = '';
        if ($configuration instanceof ProcessEngineConfigurationImpl) {
            $schema = $configuration->getDatabaseSchema();
            $tablePrefix = $configuration->getDatabaseTablePrefix() ?? '';
        }

        $connection = self::createConnection($configuration);
        try {
            return self::validateConnection($connection, $schema, $tablePrefix);
        } finally {
            $connection->close();
        }
    }

    public function validate(Connection $connection): SchemaValidationResult
    {
        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof PostgreSQLPlatform) {
            return $this->validatePostgres($connection);
        }
        if ($platform instanceof AbstractMySQLPlatform) {
            return $this->validateMySql($connection);
        }

        throw new ProcessEngineException(sprintf(
            'Schema validation is not supported for database platform %s',
            get_class($platform)
        ));
    }

    protected static function createConnection(ProcessEngineConfiguration $configuration): Connection
    {
        $driver = self::normalizeOptional($configuration->getDbDriver());
        $url = self::normalizeOptional($configuration->getDbUrl());
        if ($driver === null && $url === null) {
            throw new ProcessEngineException('Database driver or URL must be configured for schema validation');
        }

        $properties = [
            'user' => $configuration->getDbUsername(),
            'password' => $configuration->getDbPassword(),
        ];
        if ($driver !== null) {
            $properties['driver'] = $driver;
        }
        if ($url !== null) {
            $properties['url'] = $url;
        }
        if (($host = self::normalizeOptional($configuration->getDbHost())) !== null) {
            $properties['host'] = $host;
        }
        if (($port = self::normalizeOptional($configuration->getDbPort())) !== null) {
            $properties['port'] = $port;
        }
        if (($dbName = self::normalizeOptional($configuration->getDbName())) !== null) {
            $properties['dbname'] = $dbName;
        }

        return DriverManager::getConnection($properties);
    }

    protected function validatePostgres(Connection $connection): SchemaValidationResult
    {
        [$schema, $tablePrefix] = $this->resolveSchemaAndTablePrefix();
        if ($schema === null) {
            $resolvedSchema = $connection->fetchOne('SELECT current_schema()');
            $schema = is_string($resolvedSchema) ? self::normalizeOptional($resolvedSchema) : null;
        }

        $expectedTables = $this->expectedTablesByLowerName($tablePrefix);
        if ($schema === null) {
            return $this->missingAllResult($schema);
        }

        $placeholders = implode(', ', array_fill(0, count($expectedTables), '?'));
        $sql = "SELECT table_name FROM information_schema.tables "
            . "WHERE table_schema = ? "
            . "AND table_type IN ('BASE TABLE', 'PARTITIONED TABLE') "
            . "AND LOWER(table_name) IN ($placeholders)";
        $params = array_merge([$schema], array_keys($expectedTables));
        $rows = $connection->fetchAllAssociative($sql, $params);

        return $this->buildResult($rows, $expectedTables, $schema);
    }

    protected function validateMySql(Connection $connection): SchemaValidationResult
    {
        [$schema, $tablePrefix] = $this->resolveSchemaAndTablePrefix();
        if ($schema === null) {
            $resolvedSchema = $connection->fetchOne('SELECT DATABASE()');
            $schema = is_string($resolvedSchema) ? self::normalizeOptional($resolvedSchema) : null;
        }

        $expectedTables = $this->expectedTablesByLowerName($tablePrefix);
        if ($schema === null) {
            return $this->missingAllResult($schema);
        }

        $placeholders = implode(', ', array_fill(0, count($expectedTables), '?'));
        $sql = "SELECT table_name FROM information_schema.tables "
            . "WHERE table_schema = ? "
            . "AND table_type = 'BASE TABLE' "
            . "AND LOWER(table_name) IN ($placeholders)";
        $params = array_merge([$schema], array_keys($expectedTables));
        $rows = $connection->fetchAllAssociative($sql, $params);

        return $this->buildResult($rows, $expectedTables, $schema);
    }

    protected function resolveSchemaAndTablePrefix(): array
    {
        $schema = $this->schema;
        $tablePrefix = $this->tablePrefix;
        $dotPosition = strpos($tablePrefix, '.');
        if ($dotPosition !== false) {
            $prefixSchema = substr($tablePrefix, 0, $dotPosition);
            if ($schema === null && $prefixSchema !== '') {
                $schema = $prefixSchema;
            }
            $tablePrefix = substr($tablePrefix, $dotPosition + 1);
        }

        return [$schema, $tablePrefix];
    }

    protected function expectedTablesByLowerName(string $tablePrefix): array
    {
        $expected = [];
        foreach (self::REQUIRED_TABLES as $table) {
            $expected[strtolower($tablePrefix . $table)] = $table;
        }
        return $expected;
    }

    protected function buildResult(array $rows, array $expectedTables, ?string $schema): SchemaValidationResult
    {
        $presentFound = [];
        foreach ($rows as $row) {
            if (!is_array($row) || empty($row)) {
                continue;
            }
            $tableName = reset($row);
            if (!is_string($tableName)) {
                continue;
            }
            $key = strtolower(trim($tableName));
            if (isset($expectedTables[$key])) {
                $presentFound[$expectedTables[$key]] = true;
            }
        }

        $presentTables = [];
        $missingTables = [];
        foreach (self::REQUIRED_TABLES as $table) {
            if (isset($presentFound[$table])) {
                $presentTables[] = $table;
            } else {
                $missingTables[] = $table;
            }
        }

        return new SchemaValidationResult(
            self::REQUIRED_TABLES,
            $presentTables,
            $missingTables,
            $schema,
            $this->tablePrefix
        );
    }

    protected function missingAllResult(?string $schema): SchemaValidationResult
    {
        return new SchemaValidationResult(
            self::REQUIRED_TABLES,
            [],
            self::REQUIRED_TABLES,
            $schema,
            $this->tablePrefix
        );
    }

    protected static function normalizeOptional(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim($value);
        return $value === '' ? null : $value;
    }
}
