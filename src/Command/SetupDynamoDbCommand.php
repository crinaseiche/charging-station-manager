<?php

declare(strict_types=1);

namespace App\Command;

use App\Telemetry\DynamoDb\TelemetryTable;
use AsyncAws\Core\Exception\Exception as AwsException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Creates the DynamoDB telemetry table if it does not exist (Task 020). Safe to run again: it never changes or deletes
 * an existing table. The DynamoDB counterpart of a migration, but there is no schema beyond keys and indexes.
 *
 *   php bin/console app:dynamodb:setup
 */
#[AsCommand(name: 'app:dynamodb:setup', description: 'Create the DynamoDB telemetry table (keys, GSI1, TTL) if missing')]
final class SetupDynamoDbCommand extends Command
{
    public function __construct(private readonly TelemetryTable $table)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $created = $this->table->create();
        } catch (AwsException $e) {
            $io->error('DynamoDB is not reachable or refused the request: '.$e->getMessage());

            return Command::FAILURE;
        }
        $io->success(sprintf($created ? 'Table "%s" created (PK/SK, GSI1, TTL on %s).' : 'Table "%s" already exists; TTL on %s.', $this->table->name(), TelemetryTable::TTL_ATTRIBUTE));

        return Command::SUCCESS;
    }
}
