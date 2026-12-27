<?php

namespace App\Service\Formula;

use App\Manager\FormulaFunctionManager;
use Symfony\Component\ExpressionLanguage\ExpressionFunction;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;

/**
 * Language of the Myddleware formulas. The fields are written {field}, like in the PHP formulas.
 */
class FormulaExpressionLanguage extends ExpressionLanguage
{
    // These functions need the context of the document (connection, current rule...)
    private const CONTEXT_FUNCTIONS = ['lookup', 'getRecord', 'getRecords'];

    // Everything between quotes is skipped, then {field} is searched. A hash ({"key": value}) always contains a colon.
    private const FIELD_PATTERN = '/(?:"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\')(*SKIP)(*FAIL)|\{\s*([\p{L}\p{N}_.¿]+)\s*\}/su';

    public function __construct(
        private FormulaFunctionPolicy $functionPolicy,
        private FormulaFunctionManager $formulaFunctionManager
    ) {
        parent::__construct();
    }

    // The parent isn't called on purpose: it would add the functions constant() and enum()
    protected function registerFunctions(): void
    {
        foreach ($this->functionPolicy->getAllowedFunctions() as $name => $phpFunction) {
            $this->addFunction(ExpressionFunction::fromPhp($phpFunction, $name));
        }

        // empty() isn't a function in PHP
        $this->addMyddlewareFunction('isEmpty', static fn (array $variables, $value): bool => empty($value));

        $class = $this->formulaFunctionManager::class;
        foreach ($this->formulaFunctionManager->getNamesFunctions() as $name) {
            if (in_array($name, self::CONTEXT_FUNCTIONS, true)) {
                $evaluator = static fn () => throw new \LogicException('The function '.$name.' can\'t be executed without the context of a document.');
            } else {
                $evaluator = static fn (array $variables, ...$arguments) => $class::$name(...$arguments);
            }
            $this->addMyddlewareFunction($name, $evaluator);
        }
    }

    /**
     * Check the syntax and the functions of a formula.
     *
     * @throws \Symfony\Component\ExpressionLanguage\SyntaxError
     */
    public function check(string $formula): void
    {
        $this->parse($this->prepare($formula), $this->getVariables($formula));
    }

    /**
     * @param array<string, mixed> $fields Field name => value
     */
    public function evaluateFormula(string $formula, array $fields): mixed
    {
        $values = [];
        foreach ($fields as $name => $value) {
            $values[$this->getVariableName((string) $name)] = $value;
        }

        return $this->evaluate($this->prepare($formula), $values);
    }

    /**
     * @return bool true if both formulas do exactly the same thing (only the layout can be different)
     */
    public function isSame(string $formula1, string $formula2): bool
    {
        try {
            $nodes = [];
            foreach ([$formula1, $formula2] as $formula) {
                $nodes[] = serialize($this->parse($this->prepare($formula), $this->getVariables($formula))->getNodes());
            }

            return $nodes[0] === $nodes[1];
        } catch (\Exception) {
            return false;
        }
    }

    // Replace {field} by a variable name accepted by the expression language
    private function prepare(string $formula): string
    {
        $prepared = preg_replace_callback(self::FIELD_PATTERN, fn (array $match): string => ' '.$this->getVariableName($match[1]).' ', $formula);
        if (null === $prepared) {
            throw new \InvalidArgumentException('Failed to read the fields of the formula: '.preg_last_error_msg());
        }

        return $prepared;
    }

    /**
     * @return string[]
     */
    private function getVariables(string $formula): array
    {
        preg_match_all(self::FIELD_PATTERN, $formula, $matches);

        return array_values(array_unique(array_map($this->getVariableName(...), $matches[1] ?? [])));
    }

    // The prefix avoids conflicts with the operators and constants of the language (fields named "in", "not", "true"...)
    private function getVariableName(string $field): string
    {
        return 'field_'.preg_replace_callback('/[^A-Za-z0-9_]/', static fn (array $match): string => '_x'.bin2hex($match[0]).'_', $field);
    }

    private function addMyddlewareFunction(string $name, \Closure $evaluator): void
    {
        $this->addFunction(new ExpressionFunction(
            $name,
            static fn () => throw new \LogicException('The function '.$name.' can\'t be compiled.'),
            $evaluator
        ));
    }
}
