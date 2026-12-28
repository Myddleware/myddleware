<?php

namespace App\Tests\Service\Formula;

use App\Manager\DocumentManager;
use App\Manager\FormulaFunctionManager;
use App\Manager\FormulaManager;
use App\Service\DebugLogger;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Statement;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class FormulaEvaluatorTest extends TestCase
{
    private LoggerInterface $logger;
    private FormulaManager $formulaManager;

    protected function setUp(): void
    {
        $debugLogger = $this->createMock(DebugLogger::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->formulaManager = new FormulaManager(new FormulaFunctionManager($debugLogger), $debugLogger, null, $this->logger);
    }

    /**
     * @dataProvider provideFormulas
     */
    public function testBothSyntaxes(string $formula, mixed $expected): void
    {
        $fields = ['first' => 'Ann', 'last' => 'Lee', 'status' => 'No_send', 'a.b' => 'dotted'];

        // Twice: the second one uses the cache
        self::assertSame($expected, $this->formulaManager->evaluate($formula, $fields));
        self::assertSame($expected, $this->formulaManager->evaluate($formula, $fields));
    }

    public static function provideFormulas(): iterable
    {
        yield 'php' => ['{first}." ".{last}', 'Ann Lee'];
        yield 'php without space' => ['{first}.{last}', 'AnnLee'];
        yield 'php function after a field' => ['{first}.trim({last})', 'AnnLee'];
        yield 'new' => ['{first} ~ " " ~ {last}', 'Ann Lee'];
        yield 'new array' => ['implode("-", [{first}, {last}])', 'Ann-Lee'];
        yield 'dot' => ['{a.b} ~ "!"', 'dotted!'];
        yield 'php workflow' => ['{status} == "Send" OR {status} == "No_send"', true];
        yield 'new workflow' => ['{status} in ["Send", "Error"]', false];
    }

    public function testMissingFieldIsNullAndLogged(): void
    {
        $this->logger->expects(self::once())->method('warning')->with(self::stringContains('unknown_field'));

        self::assertSame('Ann', $this->formulaManager->evaluate('{first}.{unknown_field}', ['first' => 'Ann']));
    }

    /**
     * @dataProvider provideRefusedFormulas
     */
    public function testRefusedFormula(string $formula): void
    {
        $this->expectException(\Exception::class);
        $this->formulaManager->evaluate($formula, ['x' => 1], ['getRecord' => [new \stdClass()]]);
    }

    public static function provideRefusedFormulas(): iterable
    {
        foreach (['system("whoami")', '`whoami`', '$this', 'context', 'this.context', 'constant("PHP_OS")', 'lookup({x}, "rule")', '({x} = 2)', '["system"][0]("whoami")'] as $formula) {
            yield $formula => [$formula];
        }
    }

    public function testInvalidFormulaDoesNotAffectTheNextOne(): void
    {
        try {
            $this->formulaManager->evaluate('{bad-name}', []);
            self::fail('Exception expected');
        } catch (\Exception) {
        }
        self::assertSame('ok', $this->formulaManager->evaluate('{x}', ['x' => 'ok']));
    }

    public function testDocumentManagerGivesTheContextToLookup(): void
    {
        $result = $this->createMock(Result::class);
        $rule = ['name' => 'r', 'conn_id_source' => 1, 'conn_id_target' => 2, 'module_source' => 'a', 'module_target' => 'b'];
        $result->method('fetchAssociative')->willReturnOnConsecutiveCalls($rule, $rule, ['record_id' => 'target-42', 'document_id' => 'doc']);
        $statement = $this->createMock(Statement::class);
        $statement->method('executeQuery')->willReturn($result);
        $connection = $this->createMock(Connection::class);
        $connection->method('prepare')->willReturn($statement);

        $_SERVER['APP_ENV'] ??= 'test';
        $documentManager = new DocumentManager($this->logger, $connection, $this->createMock(EntityManagerInterface::class), $this->formulaManager);

        self::assertSame('id: target-42', $documentManager->getTransformValue(
            ['user' => '7'],
            ['source_field_name' => 'user', 'formula' => '"id: ".lookup({user}, "rule1")']
        ), (string) $documentManager->getMessage());
    }
}
