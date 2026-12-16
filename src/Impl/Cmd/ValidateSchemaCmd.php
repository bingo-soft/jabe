<?php

namespace Jabe\Impl\Cmd;

use Jabe\Impl\Interceptor\{
    CommandInterface,
    CommandContext
};
use Jabe\Schema\{
    SchemaValidationResult,
    SchemaValidator
};

class ValidateSchemaCmd implements CommandInterface
{
    public function execute(CommandContext $commandContext, ...$args)
    {
        $configuration = $commandContext->getProcessEngineConfiguration();
        $connection = $commandContext
            ->getDbSqlSession()
            ->getSqlSession()
            ->getConnection();

        return SchemaValidator::validateConnection(
            $connection,
            $configuration->getDatabaseSchema(),
            $configuration->getDatabaseTablePrefix()
        );
    }

    public function isRetryable(): bool
    {
        return false;
    }
}
