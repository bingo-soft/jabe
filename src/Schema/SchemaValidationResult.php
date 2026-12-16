<?php

namespace Jabe\Schema;

class SchemaValidationResult
{
    protected array $requiredTables;
    protected array $presentTables;
    protected array $missingTables;
    protected ?string $schema;
    protected string $tablePrefix;

    public function __construct(
        array $requiredTables,
        array $presentTables,
        array $missingTables,
        ?string $schema = null,
        ?string $tablePrefix = ''
    ) {
        $this->requiredTables = array_values($requiredTables);
        $this->presentTables = array_values($presentTables);
        $this->missingTables = array_values($missingTables);
        $this->schema = $schema;
        $this->tablePrefix = $tablePrefix ?? '';
    }

    public function isValid(): bool
    {
        return empty($this->missingTables);
    }

    public function getRequiredTables(): array
    {
        return $this->requiredTables;
    }

    public function getPresentTables(): array
    {
        return $this->presentTables;
    }

    public function getMissingTables(): array
    {
        return $this->missingTables;
    }

    public function getFirstMissingTable(): ?string
    {
        return $this->missingTables[0] ?? null;
    }

    public function getSchema(): ?string
    {
        return $this->schema;
    }

    public function getTablePrefix(): string
    {
        return $this->tablePrefix;
    }
}
