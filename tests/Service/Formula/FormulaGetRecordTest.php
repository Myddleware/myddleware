<?php

namespace App\Tests\Service\Formula;

use App\Manager\DocumentManager;
use App\Manager\FormulaFunctionManager;
use App\Manager\FormulaManager;
use App\Manager\SolutionManager;
use App\Service\DebugLogger;
use App\Solutions\solution;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Statement;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class FormulaGetRecordTest extends TestCase
{
    // The connections are kept by connector in a static property
    private static int $connectorId = 9000;
    private ?array $query = null;

    private function getDocumentManager(bool $connected, array $records = [], bool $connectorExists = true): DocumentManager
    {
        ++self::$connectorId;
        $_SERVER['APP_ENV'] ??= 'test';

        $solution = $this->createMock(solution::class);
        $solution->connexion_valide = $connected;
        $solution->method('login')->willReturn($connected ? null : ['error' => 'Wrong password']);
        $solution->method('readData')->willReturnCallback(function (array $param) use ($records): array {
            $this->query = $param['query'];

            return ['count' => count($records), 'values' => $records];
        });
        $solutionManager = $this->createMock(SolutionManager::class);
        $solutionManager->method('get')->willReturn($solution);

        $result = $this->createMock(Result::class);
        $result->method('fetchAssociative')->willReturn($connectorExists ? ['name' => 'fake'] : false);
        $result->method('fetchAllAssociative')->willReturn([]);
        $statement = $this->createMock(Statement::class);
        $statement->method('executeQuery')->willReturn($result);
        $connection = $this->createMock(Connection::class);
        $connection->method('prepare')->willReturn($statement);

        $debugLogger = $this->createMock(DebugLogger::class);

        return new DocumentManager(
            new NullLogger(),
            $connection,
            $this->createMock(EntityManagerInterface::class),
            new FormulaManager(new FormulaFunctionManager($debugLogger), $debugLogger),
            $solutionManager
        );
    }

    private function transform(DocumentManager $documentManager, string $formula): mixed
    {
        return $documentManager->getTransformValue(
            ['id' => '5'],
            ['source_field_name' => 'id', 'formula' => str_replace('CONNECTOR', (string) self::$connectorId, $formula)]
        );
    }

    public function testRecordFound(): void
    {
        $documentManager = $this->getDocumentManager(true, ['5' => ['id' => '5', 'name' => 'Acme']]);

        self::assertSame('Acme', $this->transform($documentManager, 'getRecord(CONNECTOR, "Accounts", "name", {id})?.name'));
        self::assertSame('Acme', $this->transform($documentManager, 'implode(",", getRecords(CONNECTOR, "Accounts", "name", {id}))'));
    }

    public function testRecordNotFoundIsEmpty(): void
    {
        $documentManager = $this->getDocumentManager(true);

        self::assertSame('none', $this->transform($documentManager, 'getRecord(CONNECTOR, "Accounts", "name", {id})?.name ?? "none"'));
        self::assertSame('none', $this->transform($documentManager, 'getRecords(CONNECTOR, "Accounts", "name", {id}) ?? "none"'));
        self::assertEmpty($documentManager->getMessage());
    }

    /**
     * @dataProvider provideFunctions
     */
    public function testFailedConnectionIsAnError(string $function, string $formula): void
    {
        $documentManager = $this->getDocumentManager(false);
        $this->transform($documentManager, $formula);

        self::assertStringContainsString($function.' : Failed to connect to the connector '.self::$connectorId, (string) $documentManager->getMessage());
        self::assertStringContainsString('Wrong password', (string) $documentManager->getMessage());
    }

    public static function provideFunctions(): iterable
    {
        yield ['getRecord', 'getRecord(CONNECTOR, "Accounts", "name", {id})?.name ?? "none"'];
        yield ['getRecords', 'getRecords(CONNECTOR, "Accounts", "name", {id}) ?? "none"'];
    }

    public function testUnknownConnectorIsAnError(): void
    {
        $documentManager = $this->getDocumentManager(false, [], false);
        $this->transform($documentManager, 'getRecord(CONNECTOR, "Accounts", "name", {id})?.name');

        self::assertStringContainsString('does not exist', (string) $documentManager->getMessage());
    }

    /**
     * @dataProvider provideSearches
     */
    public function testSearchQuery(string $arguments, array $expected): void
    {
        $documentManager = $this->getDocumentManager(true, ['5' => ['id' => '5', 'name' => 'Acme']]);
        foreach (['getRecord', 'getRecords'] as $function) {
            $this->query = null;
            $this->transform($documentManager, $function.'(CONNECTOR, "Accounts", "name", '.$arguments.')');
            self::assertSame($expected, $this->query, $function);
        }
        self::assertEmpty($documentManager->getMessage());
    }

    public static function provideSearches(): iterable
    {
        yield 'default field' => ['{id}', ['id' => '5']];
        yield 'comma in the value' => ['"Smith, John", "name"', ['name' => 'Smith, John']];
        yield 'several fields' => ['"Smith,Paris", "name,city"', ['name' => 'Smith', 'city' => 'Paris']];
        yield 'array' => ['["Smith, John", "Paris"], "name,city"', ['name' => 'Smith, John', 'city' => 'Paris']];
        yield 'array in php' => ['array("Smith, John", {id}), "name,city"', ['name' => 'Smith, John', 'city' => '5']];
        yield 'array with one value' => ['["Smith, John"], "name"', ['name' => 'Smith, John']];
        yield 'empty value' => ['null, "name"', ['name' => '']];
    }

    public function testDifferentNumberOfFieldsAndValuesIsAnError(): void
    {
        $documentManager = $this->getDocumentManager(true, ['5' => ['id' => '5', 'name' => 'Acme']]);
        self::assertSame('none', $this->transform($documentManager, 'getRecord(CONNECTOR, "Accounts", "name", "Smith, John,Paris", "name,city", true)?.name ?? "none"'));
        self::assertEmpty($documentManager->getMessage());

        $this->transform($documentManager, 'getRecord(CONNECTOR, "Accounts", "name", "Smith, John,Paris", "name,city")?.name');
        self::assertStringContainsString('2 search fields and 3 search values', (string) $documentManager->getMessage());
        self::assertNull($this->query);
    }

    public function testErrorsCanBeIgnored(): void
    {
        $documentManager = $this->getDocumentManager(false);

        self::assertSame('none', $this->transform($documentManager, 'getRecord(CONNECTOR, "Accounts", "name", {id}, "id", true)?.name ?? "none"'));
        self::assertSame('none', $this->transform($documentManager, 'getRecords(CONNECTOR, "Accounts", "name", {id}, "id", true) ?? "none"'));
        self::assertEmpty($documentManager->getMessage());
    }
}
