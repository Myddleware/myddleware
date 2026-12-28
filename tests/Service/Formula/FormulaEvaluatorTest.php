<?php

namespace App\Tests\Service\Formula;

use App\Manager\DocumentManager;
use App\Manager\FormulaFunctionManager;
use App\Manager\FormulaManager;
use App\Service\DebugLogger;
use App\Service\Formula\FormulaConverter;
use App\Service\Formula\FormulaExpressionLanguage;
use App\Service\Formula\FormulaFunctionPolicy;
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

    /**
     * @dataProvider provideBraces
     */
    public function testBracesInTexts(string $formula, mixed $expected): void
    {
        $fields = ['first' => 'Ann', 'zip' => '75001', 'a.b' => 'dotted'];
        self::assertSame($expected, $this->formulaManager->evaluate($formula, $fields));
        self::assertSame($expected, $this->formulaManager->evaluate('$v = '.$formula.'; return $v;', $fields));

        // The formula saved by the migration gives the same result
        $debugLogger = $this->createMock(DebugLogger::class);
        $functionManager = new FormulaFunctionManager($debugLogger);
        $policy = new FormulaFunctionPolicy();
        $converter = new FormulaConverter($this->formulaManager, $functionManager, $policy, new FormulaExpressionLanguage($policy, $functionManager));
        $converted = (string) $converter->convert($formula)->formula;
        self::assertSame($expected, $this->formulaManager->evaluate($converted, $fields), $converted);
        self::assertSame($converted, $converter->convert($converted)->formula);
    }

    public static function provideBraces(): iterable
    {
        yield 'closing' => ['"}"', '}'];
        yield 'middle' => ['"a}b"', 'a}b'];
        yield 'opening' => ["'{'", '{'];
        yield 'empty' => ['"{}"', '{}'];
        yield 'php concatenation' => ['"{".{first}."}"', '{Ann}'];
        yield 'new concatenation' => ['"{" ~ {first} ~ "}"', '{Ann}'];
        yield 'json, single quotes' => ['\'{"name":"\'.{first}.\'"}\'', '{"name":"Ann"}'];
        yield 'json, double quotes' => ['"{\"name\":\"{first}\"}"', '{"name":"Ann"}'];
        yield 'field in a text' => ['"Hello {first}!"', 'Hello Ann!'];
        yield 'field with a dot in a text' => ['"{a.b}"', 'dotted'];
        yield 'field between braces' => ['"{{first}}"', '{Ann}'];
        yield 'name between single quotes' => ["'{first}'", '{first}'];
        yield 'escaped name' => ['"\{first} {first}"', '{first} Ann'];
        yield 'escaped backslash' => ['"\\\\{first}"', '\\Ann'];
        yield 'pattern' => ['preg_match("/^[0-9]{5}$/", {zip})', 1];
        yield 'pattern with 2 limits' => ['preg_match("/^\d{2,5}$/", {zip})', 1];
        yield 'pattern without bracket' => ['preg_match("/^\d{5}$/", {zip})', 1];
        yield 'not a field name' => ['"{first name}"', '{first name}'];
        yield 'dollar and brace' => ['"5$} {"', '5$} {'];
        yield 'square brackets' => ['"[a] ".{first}', '[a] Ann'];
        yield 'field between square brackets' => ['"[{first}]"', '[Ann]'];
        yield 'negative class' => ['preg_replace("/[^0-9(]/", "", "(7a5")', '(75'];
        yield 'field in a text, new syntax' => ['"Hello {first}" ~ "!"', 'Hello Ann!'];
        yield 'several fields, new syntax' => ['"{first} ({zip}), {a.b}" ~ ""', 'Ann (75001), dotted'];
        yield 'field alone in a text, new syntax' => ['"" ~ "{zip}"', '75001'];
        yield 'field in an argument, new syntax' => ['upper("x{first}" ~ "y")', 'XANNY'];
        yield 'field in an array' => ['implode("-", ["{first}", "a{first}"])', 'Ann-aAnn'];
        yield 'field in a hash' => ['json_encode({"n": "{first}!", "{first}": ["b"]})', '{"n":"Ann!","Ann":["b"]}'];
        yield 'escaped name, new syntax' => ['"\{first} {first}" ~ "!"', '{first} Ann!'];
        yield 'single quotes, new syntax' => ["'{first}' ~ '!'", '{first}!'];
        yield 'escaped backslash, new syntax' => ['"\\\\{first}" ~ "!"', '\\Ann!'];
        yield 'json, new syntax' => ['"{\"n\":\"{first}\"}" ~ "!"', '{"n":"Ann"}!'];
        yield 'condition, new syntax' => ['"{first}" == "Ann" && "{zip}" in ["75001"]', true];
        yield 'function name in a text' => ['"lookup(1) lower(2)"', 'lookup(1) lower(2)'];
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
