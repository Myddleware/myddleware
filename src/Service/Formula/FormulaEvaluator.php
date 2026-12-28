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
    /** @var array<string, array<int, array<string, mixed>>> Formula of the rule => statements, see FormulaScript */
    private array $statements = [];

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
        $statements = $this->statements[$formula] ??= $this->converter->compile($formula);

        $missingFields = array_diff($this->getFields($statements), array_map('strval', array_keys($fields)));
        if (!empty($missingFields)) {
            // Not blocking, as before: the value is null
            $this->logger?->warning('Unknown field(s) '.implode(', ', $missingFields).' in the formula '.$formula);
        }

        return $this->execute($statements, $fields, $context)[0] ?? null;
    }

    /**
     * @param array<string, mixed> $fields The variables of the script are added to the fields
     *
     * @return array{0: mixed}|null Value returned, null if there was no return in these statements
     */
    private function execute(array $statements, array &$fields, array $context): ?array
    {
        foreach ($statements as $statement) {
            if (isset($statement['branches'])) {
                foreach ($statement['branches'] as $branch) {
                    if (null === $branch['expression'] || $this->expressionLanguage->evaluateFormula($branch['expression'], $fields, $context)) {
                        $result = $this->execute($branch['statements'], $fields, $context);
                        if (null !== $result) {
                            return $result;
                        }
                        break;
                    }
                }
                continue;
            }
            $value = $this->expressionLanguage->evaluateFormula($statement['expression'], $fields, $context);
            if (null === $statement['variable']) {
                return [$value];
            }
            $fields[FormulaScript::VARIABLE_PREFIX.$statement['variable']] = $value;
        }

        return null;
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
        $statements = $this->converter->compile($formula);
        FormulaScript::map($statements, function (string $expression, ?int $line) use ($withContext): string {
            try {
                $this->expressionLanguage->check($expression, $withContext);
            } catch (FormulaConversionException $e) {
                throw null === $line ? $e : FormulaScript::getError($line, $e->getMessage());
            }

            return $expression;
        });
        if (null === $availableFields) {
            return;
        }
        foreach ($this->getFields($statements) as $field) {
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

    /**
     * @return string[] Fields used in the statements, without the variables
     */
    private function getFields(array $statements): array
    {
        $fields = [];
        FormulaScript::map($statements, function (string $expression) use (&$fields): string {
            array_push($fields, ...$this->expressionLanguage->getFields($expression));

            return $expression;
        });

        return array_values(array_unique(array_filter($fields, static fn (string $field): bool => !str_starts_with($field, FormulaScript::VARIABLE_PREFIX))));
    }
}
