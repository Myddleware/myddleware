<?php

namespace App\Service\Formula;

use App\Manager\FormulaFunctionManager;
use App\Manager\FormulaManager;
use Psr\Log\LoggerInterface;

/**
 * Execute the formulas with the formula expression language.
 * The formulas still written in PHP are converted in memory, they are never executed as PHP code.
 */
class FormulaEvaluator
{
    private FormulaExpressionLanguage $expressionLanguage;
    private FormulaConverter $converter;
    /** @var array<string, string> Formula of the rule => formula in the expression language */
    private array $expressions = [];

    public function __construct(
        FormulaManager $formulaManager,
        FormulaFunctionManager $formulaFunctionManager,
        FormulaFunctionPolicy $functionPolicy,
        private ?LoggerInterface $logger = null
    ) {
        $this->expressionLanguage = new FormulaExpressionLanguage($functionPolicy, $formulaFunctionManager);
        $this->converter = new FormulaConverter($formulaManager, $formulaFunctionManager, $functionPolicy, $this->expressionLanguage);
    }

    /**
     * @param array<string, mixed>   $fields  Field name => value
     * @param array<string, mixed[]> $context Function name => first arguments
     */
    public function evaluate(string $formula, array $fields, array $context = []): mixed
    {
        $expression = $this->expressions[$formula] ??= $this->getExpression($formula);

        $missingFields = array_diff($this->expressionLanguage->getFields($expression), array_map('strval', array_keys($fields)));
        if (!empty($missingFields)) {
            // Not blocking, as before: the value is null
            $this->logger?->warning('Unknown field(s) '.implode(', ', $missingFields).' in the formula '.$formula);
        }

        return $this->expressionLanguage->evaluateFormula($expression, $fields, $context);
    }

    /**
     * Check a formula without executing it.
     *
     * @param bool $withContext false if the functions which need the context of a document (lookup...) aren't available
     * @param string[]|null $availableFields Fields which can be used, null to not check them. "history_*" allows all the fields starting with history_
     *
     * @throws \Exception
     */
    public function check(string $formula, bool $withContext = true, ?array $availableFields = null): void
    {
        $expression = $this->getExpression($formula);
        $this->expressionLanguage->check($expression, $withContext);
        if (null === $availableFields) {
            return;
        }
        foreach ($this->expressionLanguage->getFields($expression) as $field) {
            if (!$this->isFieldAvailable($field, $availableFields)) {
                throw new FormulaConversionException('The field "'.$field.'" is not available here.'.$this->getFieldSuggestion($field, $availableFields));
            }
        }
    }

    private function isFieldAvailable(string $field, array $availableFields): bool
    {
        foreach ($availableFields as $availableField) {
            if (
                $field === $availableField
                || (str_ends_with($availableField, '*') && str_starts_with($field, substr($availableField, 0, -1)))
            ) {
                return true;
            }
        }

        return false;
    }

    private function getFieldSuggestion(string $field, array $availableFields): string
    {
        $suggestion = null;
        $minimum = 3;
        foreach ($availableFields as $availableField) {
            $distance = levenshtein(strtolower($field), strtolower($availableField));
            if ($distance < $minimum && $distance < strlen($field)) {
                $minimum = $distance;
                $suggestion = $availableField;
            }
        }
        if (null !== $suggestion) {
            return ' Did you mean "'.$suggestion.'"?';
        }

        return empty($availableFields) ? '' : ' Available fields: '.implode(', ', array_slice($availableFields, 0, 15)).(count($availableFields) > 15 ? '...' : '').'.';
    }

    private function getExpression(string $formula): string
    {
        $result = $this->converter->convert($formula);

        return $result->formula ?? throw new FormulaConversionException($result->message);
    }
}
