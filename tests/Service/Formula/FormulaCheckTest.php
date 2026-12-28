<?php

namespace App\Tests\Service\Formula;

use App\Form\Type\WorkflowType;
use App\Manager\FormulaFunctionManager;
use App\Manager\FormulaManager;
use App\Manager\JobManager;
use App\Repository\RuleRepository;
use App\Service\DebugLogger;
use App\Service\Rule\RulePersistenceService;
use App\Service\RuleCleanupService;
use App\Service\RuleDuplicateService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Validation;
use Symfony\Contracts\Translation\TranslatorInterface;

class FormulaCheckTest extends TestCase
{
    private FormulaManager $formulaManager;

    protected function setUp(): void
    {
        $debugLogger = $this->createMock(DebugLogger::class);
        $this->formulaManager = new FormulaManager(new FormulaFunctionManager($debugLogger), $debugLogger);
    }

    /**
     * @dataProvider provideErrors
     */
    public function testError(string $formula, ?string $expected): void
    {
        $error = $this->formulaManager->getError($formula);
        if (null === $expected) {
            self::assertNull($error);
        } else {
            self::assertStringContainsString($expected, (string) $error);
            self::assertStringNotContainsString('field_', (string) $error);
        }
    }

    public static function provideErrors(): iterable
    {
        yield 'php' => ['{a}." ".lookup({b}, "rule", 0, 1)', null];
        yield 'new' => ["{a} ~\n\t\" \" ~ {b}", null];
        yield 'forbidden php' => ['system("whoami")', 'The function system is not allowed.'];
        yield 'forbidden new' => ['system("whoami") ~ {a}', 'The function "system" does not exist.'];
        yield 'typo' => ['{a} ~ trimm({b})', 'Did you mean "trim"?'];
        yield 'bracket' => ['trim({a}', 'Unclosed "("'];
        yield 'function in a text' => ['"Hello {a}" ~ system("ls")', 'system'];
        yield 'assignment' => ['({a} = 1)', 'assigned'];
        yield 'missing braces' => ['{a} ~ name', 'Variable "name" is not valid.'];
    }

    public function testLookupIsNotAvailableInWorkflow(): void
    {
        self::assertNull($this->formulaManager->getError('{status} == "Send" && lookup({a}, "r") == 1'));
        self::assertStringContainsString('lookup', (string) $this->formulaManager->getError('{status} == "Send" && trim(lookup({a}, "r")) == 1', false));
    }

    public function testRuleWithInvalidFormulaIsNotSaved(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('transactional');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('last_name : The function system is not allowed.');
        $this->saveRule($connection, ['last_name' => ['system("whoami")'], 'first_name' => ['{a}." "']]);
    }

    public function testRuleWithValidFormulaIsSaved(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('transactional');

        $this->saveRule($connection, ['last_name' => ['{a}." "'], 'empty' => ['']]);
    }

    public function testFormulaAlreadySavedIsNotCheckedAgain(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn([]);
        $connection->method('fetchAllAssociative')->willReturn([['formula' => "custom_function(\r\n{b})", 'source_field_name' => 'a']]);
        $connection->expects(self::once())->method('transactional');

        $this->saveRule($connection, ['last_name' => ["custom_function(\n{b})"]], 'rule1');
    }

    public function testFormulaIsCheckedAgainWhenTheSourceFieldsChange(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([['formula' => '{a} ~ {b}', 'source_field_name' => 'a;b']]);
        $connection->expects(self::never())->method('transactional');

        $this->expectExceptionMessage('The field "b" is not available here.');
        $this->saveRule($connection, ['last_name' => ['{a} ~ {b}']], 'rule1');
    }

    /**
     * @dataProvider provideFields
     */
    public function testFields(string $formula, array $fields, ?string $expected): void
    {
        self::assertSame($expected, $this->formulaManager->getError($formula, true, $fields));
    }

    public static function provideFields(): iterable
    {
        yield 'valid' => ['{email} ~ {a.b} ~ {mdwvar_x}', ['email', 'a.b', 'mdwvar_x'], null];
        yield 'misspelled' => ['{emial} ~ "x"', ['name', 'email'], 'The field "emial" is not available here. Did you mean "email"?'];
        yield 'case' => ['{Email}', ['email'], 'The field "Email" is not available here. Did you mean "email"?'];
        yield 'php syntax' => ['"Hello {emial}"."x"', ['email'], 'The field "emial" is not available here. Did you mean "email"?'];
        yield 'not selected' => ['{phone_number}', ['email', 'name'], 'The field "phone_number" is not available here. Available fields: email, name.'];
        yield 'no field' => ['{email}', [], 'The field "email" is not available here.'];
        yield 'text between single quotes' => ['"a" ~ \'{emial}\'', ['email'], null];
        yield 'field in a text' => ['"a" ~ "{emial}"', ['email'], 'The field "emial" is not available here. Did you mean "email"?'];
        yield 'wildcard' => ['{history_x}', ['history_*'], null];
    }

    /**
     * @dataProvider provideConditions
     */
    public function testWorkflowCondition(string $condition, int $violations, ?string $existing = null): void
    {
        $constraints = [];
        $builder = $this->createMock(FormBuilderInterface::class);
        $builder->method('add')->willReturnCallback(function ($name, $type, $options) use (&$constraints, $builder) {
            $constraints[$name] = $options['constraints'] ?? [];

            return $builder;
        });
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $repository = $this->createMock(\Doctrine\ORM\EntityRepository::class);
        $repository->method('findBy')->willReturn([]);
        $entityManager->method('getRepository')->willReturn($repository);
        $entity = $this->createMock(\App\Entity\Workflow::class);
        $entity->method('getCondition')->willReturn((string) $existing);
        (new WorkflowType($this->formulaManager))->buildForm($builder, ['entityManager' => $entityManager, 'entity' => null === $existing ? null : $entity]);

        self::assertCount($violations, Validation::createValidator()->validate($condition, $constraints['condition']));
    }

    public static function provideConditions(): iterable
    {
        yield 'php' => ['{status} == "Send" OR {status} == "No_send"', 0];
        yield 'new' => ['{status} == "Send" && {source_id} in [1, 2]', 0];
        yield 'incomplete' => ['{status} == "', 1];
        yield 'forbidden' => ['{status} == "Send" && system("whoami")', 1];
        yield 'lookup' => ['{status} == "Send" && lookup({source_id}, "r")', 1];
        yield 'not modified' => ['{status} == "Send" && custom({a})', 0, '{status} == "Send" && custom({a})'];
    }

    private function saveRule(Connection $connection, array $formulas, string $ruleId = ''): void
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);
        $service = new RulePersistenceService(
            $this->createMock(EntityManagerInterface::class), $connection, $this->createMock(RuleCleanupService::class),
            $this->createMock(RuleDuplicateService::class), $this->createMock(RuleRepository::class), $this->createMock(JobManager::class),
            $this->formulaManager, $translator
        );
        $service->saveRule([
            'name' => 'Rule', 'src_connector_id' => 1, 'tgt_connector_id' => 2, 'src_module' => 'a', 'tgt_module' => 'b', 'rule_id' => $ruleId,
            'champs' => array_map(static fn () => ['a'], $formulas), 'formules' => $formulas,
        ], null);
    }
}
