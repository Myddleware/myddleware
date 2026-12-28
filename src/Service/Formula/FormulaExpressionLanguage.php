<?php

namespace App\Service\Formula;

use App\Manager\FormulaFunctionManager;
use Symfony\Component\ExpressionLanguage\ExpressionFunction;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\ExpressionLanguage\Node\FunctionNode;
use Symfony\Component\ExpressionLanguage\Node\GetAttrNode;
use Symfony\Component\ExpressionLanguage\Node\NameNode;
use Symfony\Component\ExpressionLanguage\Node\Node;
use Symfony\Component\ExpressionLanguage\SyntaxError;

/**
 * Language of the Myddleware formulas. The fields are written {field}, like in the PHP formulas.
 */
class FormulaExpressionLanguage extends ExpressionLanguage
{
    // These functions need the context of the document (connection, current rule...)
    private const CONTEXT_FUNCTIONS = ['lookup', 'getRecord', 'getRecords'];

    // Everything between quotes is skipped, then {field} is searched. A hash ({"key": value}) always contains a colon.
    private const FIELD_PATTERN = '/(?:"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\')(*SKIP)(*FAIL)|\{\s*([\p{L}\p{N}_.¿]+)\s*\}/su';

    /** @var array<string, mixed[]> First arguments of the context functions, during the execution of a formula */
    private array $context = [];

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
                $evaluator = function (array $variables, ...$arguments) use ($class, $name) {
                    if (!isset($this->context[$name])) {
                        throw new \LogicException('The function '.$name.' is not available here.');
                    }

                    return $class::$name(...$this->context[$name], ...$arguments);
                };
            } else {
                $evaluator = static fn (array $variables, ...$arguments) => $class::$name(...$arguments);
            }
            $this->addMyddlewareFunction($name, $evaluator);
        }
    }

    /**
     * Check the syntax and the functions of a formula.
     *
     * @param bool $withContext false if the functions which need the context of a document (lookup...) aren't available
     *
     * @throws FormulaConversionException
     */
    public function check(string $formula, bool $withContext = true): void
    {
        try {
            $nodes = $this->parse($this->prepare($formula), $this->getVariables($formula))->getNodes();
        } catch (SyntaxError $e) {
            // The position and the expression are the ones of the prepared formula, they would be confusing
            $message = preg_replace('/ around position \d+( for expression `.*`)?\./s', '.', $e->getMessage());

            throw new FormulaConversionException(str_replace('"field_', '"', $message), 0, $e);
        }
        $this->checkNode($nodes, $withContext);
    }

    private function checkNode(Node $node, bool $withContext): void
    {
        if (!$withContext && $node instanceof FunctionNode && in_array($node->attributes['name'], self::CONTEXT_FUNCTIONS, true)) {
            throw new FormulaConversionException('The function '.$node->attributes['name'].' is not available here.');
        }
        // E.g. {field1}.{field2}: a field is never an object, this is the PHP concatenation
        if (
            $node instanceof GetAttrNode
            && GetAttrNode::ARRAY_CALL !== $node->attributes['type']
            && $node->nodes['node'] instanceof NameNode
        ) {
            throw new FormulaConversionException('A field has no property, use ~ to concatenate two values.');
        }
        foreach ($node->nodes as $child) {
            $this->checkNode($child, $withContext);
        }
    }

    /**
     * @param array<string, mixed>   $fields  Field name => value. A field used in the formula but missing here is null.
     * @param array<string, mixed[]> $context Function name => first arguments. They can't be read by the formula.
     */
    public function evaluateFormula(string $formula, array $fields, array $context = []): mixed
    {
        // Only the fields used are given, so the formula analysed is the same for all the documents
        $values = [];
        foreach ($this->getFields($formula) as $field) {
            $values[$this->getVariableName($field)] = $fields[$field] ?? null;
        }

        $previousContext = $this->context;
        $this->context = $context;
        try {
            return $this->evaluate($this->prepare($formula), $values);
        } finally {
            $this->context = $previousContext;
        }
    }

    /**
     * @return string[] Names of the fields used in the formula
     */
    public function getFields(string $formula): array
    {
        preg_match_all(self::FIELD_PATTERN, $formula, $matches);

        return array_values(array_unique($matches[1] ?? []));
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
        return array_map($this->getVariableName(...), $this->getFields($formula));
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
