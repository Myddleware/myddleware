<?php

namespace App\Service\Formula;

/**
 * Read a formula written on several lines:
 *
 *   $account = getRecord("6", "Accounts", "name,country", {account_id});
 *   if ($account?.country == "FR") {
 *       return $account.name ~ " (France)";
 *   }
 *   return $account?.name ?? "";
 *
 * Only the assignments, the conditions and the returns are read here, each value is an ordinary formula.
 * No PHP code is executed.
 *
 * Statements returned:
 *   - assignment: ['line' => int, 'variable' => string, 'expression' => string]
 *   - return: ['line' => int|null, 'variable' => null, 'expression' => string]
 *   - condition: ['line' => int, 'branches' => [['line' => int, 'expression' => string|null (else), 'statements' => array], ...]]
 */
class FormulaScript
{
    // The variables are read as fields by the language, this prefix distinguishes them from the real ones
    public const VARIABLE_PREFIX = 'mdw_var_';

    private const TOKENS = '/"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|\/\*.*?\*\/|(?:\/\/|#)[^\r\n]*|\$?[A-Za-z_][A-Za-z0-9_]*|\s+|./su';
    private const VARIABLE = '/^\$[A-Za-z_]/';
    private const NOT_AVAILABLE = ['for', 'foreach', 'while', 'do', 'switch', 'function', 'echo'];
    private const KEYWORDS = ['return', 'if', 'else', 'elseif', ...self::NOT_AVAILABLE];

    /** @var array<int, array{text: string, line: int}> */
    private array $tokens = [];
    private int $position = 0;

    private function __construct(string $formula)
    {
        preg_match_all(self::TOKENS, $formula, $matches);
        $line = 1;
        foreach ($matches[0] ?? [] as $text) {
            $isComment = str_starts_with($text, '//') || str_starts_with($text, '/*') || '#' === $text[0];
            $this->tokens[] = ['text' => $isComment ? ' ' : $text, 'line' => $line];
            $line += substr_count($text, "\n");
        }
    }

    /**
     * @return array<int, array<string, mixed>>|null null if it is a simple formula
     *
     * @throws FormulaConversionException
     */
    public static function parse(string $formula): ?array
    {
        $script = new self($formula);
        if (!$script->isScript()) {
            return null;
        }
        $variables = [];
        $statements = $script->readStatements($variables);
        if (null !== $script->current()) {
            throw self::getError($script->getLine(), 'Unexpected "}".');
        }
        if (!self::alwaysReturns($statements)) {
            throw self::getError($script->getLine(), 'The formula has to end with a return, whatever the conditions.');
        }

        return $statements;
    }

    /**
     * Apply a function to all the expressions, including the ones of the conditions.
     *
     * @param callable(string, int|null): string $callback
     */
    public static function map(array $statements, callable $callback): array
    {
        foreach ($statements as &$statement) {
            if (!isset($statement['branches'])) {
                $statement['expression'] = $callback($statement['expression'], $statement['line']);
                continue;
            }
            foreach ($statement['branches'] as &$branch) {
                if (null !== $branch['expression']) {
                    $branch['expression'] = $callback($branch['expression'], $branch['line']);
                }
                $branch['statements'] = self::map($branch['statements'], $callback);
            }
            unset($branch);
        }

        return $statements;
    }

    public static function getError(int $line, string $message): FormulaConversionException
    {
        // Display the variables as they have been written
        return new FormulaConversionException('Line '.$line.': '.preg_replace('/\{?'.self::VARIABLE_PREFIX.'(\w+)\}?/', '\$$1', $message));
    }

    // At least one statement starts with a variable assigned or with a keyword
    private function isScript(): bool
    {
        $depth = 0;
        $isStart = true;
        $count = count($this->tokens);
        for ($this->position = 0; $this->position < $count; ++$this->position) {
            $text = $this->tokens[$this->position]['text'];
            if ('' === trim($text)) {
                continue;
            }
            if ($isStart && (in_array(strtolower($text), self::KEYWORDS, true) || $this->isAssignment())) {
                $this->position = 0;

                return true;
            }
            $depth += $this->getDepthChange($text);
            $isStart = ';' === $text && $depth <= 0;
        }

        return false;
    }

    /**
     * Read the statements until the end of the formula or of the block.
     *
     * @param array<string, true> $variables Variables already assigned
     */
    private function readStatements(array &$variables): array
    {
        $statements = [];
        while (!in_array($this->current(), [null, '}'], true)) {
            if (';' === $this->current()) {
                ++$this->position;
                continue;
            }
            if (self::alwaysReturns($statements)) {
                throw self::getError($this->getLine(), 'This statement is never executed because it is after a return.');
            }
            $statements[] = $this->readStatement($variables);
        }

        return $statements;
    }

    private function readStatement(array &$variables): array
    {
        $line = $this->getLine();
        $text = (string) $this->current();
        $keyword = strtolower($text);
        if ('if' === $keyword) {
            return $this->readCondition($variables);
        }
        if (in_array($keyword, ['else', 'elseif'], true)) {
            throw self::getError($line, 'The '.$keyword.' has no matching if.');
        }
        if (in_array($keyword, self::NOT_AVAILABLE, true)) {
            throw self::getError($line, 'The statement '.$keyword.' is not available in a formula.');
        }

        $variable = null;
        if ($this->isAssignment()) {
            $variable = substr($text, 1);
            ++$this->position;
            // Go to the equal sign
            $this->current();
        } elseif ('return' !== $keyword) {
            throw self::getError($line, 'A variable ($name = value;), a condition or a return is expected.');
        }
        ++$this->position;

        // The variable can be used only after its assignment
        $expression = $this->readExpression([';', '}'], $variables, $line);
        if (';' === $this->current()) {
            ++$this->position;
        }
        if (null !== $variable) {
            $variables[$variable] = true;
        }

        return ['line' => $line, 'variable' => $variable, 'expression' => $expression];
    }

    private function readCondition(array &$variables): array
    {
        $statement = ['line' => $this->getLine(), 'branches' => []];
        $variablesBefore = $variables;
        do {
            $line = $this->getLine();
            $keyword = strtolower((string) $this->current());
            ++$this->position;
            $expression = null;
            if ('else' !== $keyword) {
                if ('(' !== $this->current()) {
                    throw self::getError($line, 'The condition has to be written between parentheses.');
                }
                ++$this->position;
                $expression = $this->readExpression([')'], $variablesBefore, $line);
                if (')' !== $this->current()) {
                    throw self::getError($line, 'The parenthesis of the condition is not closed.');
                }
                ++$this->position;
            }
            // A variable assigned in a branch can't be used in the other ones. After the condition, it is null if it hasn't been assigned.
            $branchVariables = $variablesBefore;
            $statement['branches'][] = ['line' => $line, 'expression' => $expression, 'statements' => $this->readBlock($branchVariables, $line)];
            $variables += $branchVariables;
        } while ('else' !== $keyword && in_array(strtolower((string) $this->current()), ['else', 'elseif'], true));

        return $statement;
    }

    // Statements between braces, or only one statement as in PHP
    private function readBlock(array &$variables, int $line): array
    {
        if ('{' !== $this->current()) {
            if (in_array($this->current(), [null, '}', ';'], true)) {
                throw self::getError($line, 'The statements of the condition are missing.');
            }

            return [$this->readStatement($variables)];
        }
        ++$this->position;
        $statements = $this->readStatements($variables);
        if ('}' !== $this->current()) {
            throw self::getError($line, 'The brace of the condition is not closed.');
        }
        ++$this->position;

        return $statements;
    }

    /**
     * Read until one of the end characters, except the ones in the texts or between brackets.
     */
    private function readExpression(array $ends, array $variables, int $line): string
    {
        $expression = '';
        $depth = 0;
        for ($count = count($this->tokens); $this->position < $count; ++$this->position) {
            $text = $this->tokens[$this->position]['text'];
            if ($depth <= 0 && in_array($text, $ends, true)) {
                break;
            }
            $depth += $this->getDepthChange($text);
            $expression .= $this->replaceVariable($text, $variables, $line);
        }
        if ('' === trim($expression)) {
            throw self::getError($line, 'The value is missing.');
        }

        return trim($expression);
    }

    private function replaceVariable(string $text, array $variables, int $line): string
    {
        // PHP would replace the variable in the text, but not the language of the formulas
        if ('"' === $text[0] && preg_match('/(?<!\\\\)(?:\\\\\\\\)*\$\{?([A-Za-z_][A-Za-z0-9_]*)/', $text, $name)) {
            throw self::getError($line, 'The variable $'.$name[1].' can\'t be used inside a text, use ~ to concatenate: "text" ~ $'.$name[1].'. Write \$ to display the character $.');
        }
        if (!preg_match(self::VARIABLE, $text)) {
            return $text;
        }
        $name = substr($text, 1);
        if (!isset($variables[$name])) {
            throw self::getError($line, 'The variable $'.$name.' is not defined.');
        }

        return '{'.self::VARIABLE_PREFIX.$name.'}';
    }

    // The blocks can't contain anything after a statement which always returns, so only the last one is checked
    private static function alwaysReturns(array $statements): bool
    {
        $last = end($statements);
        if (false === $last) {
            return false;
        }
        if (!isset($last['branches'])) {
            return null === $last['variable'];
        }
        foreach ($last['branches'] as $branch) {
            if (!self::alwaysReturns($branch['statements'])) {
                return false;
            }
        }

        return null === $branch['expression'];
    }

    // $name = value, but not $name == value
    private function isAssignment(): bool
    {
        if (!preg_match(self::VARIABLE, $this->tokens[$this->position]['text'])) {
            return false;
        }
        $next = $this->position + 1;
        while ('' === trim($this->tokens[$next]['text'] ?? '=')) {
            ++$next;
        }

        return '=' === ($this->tokens[$next]['text'] ?? null) && !in_array($this->tokens[$next + 1]['text'] ?? null, ['=', '>'], true);
    }

    // Next token which isn't a space, null at the end
    private function current(): ?string
    {
        while (isset($this->tokens[$this->position]) && '' === trim($this->tokens[$this->position]['text'])) {
            ++$this->position;
        }

        return $this->tokens[$this->position]['text'] ?? null;
    }

    private function getLine(): int
    {
        $this->current();
        for ($position = min($this->position, count($this->tokens) - 1); $position > 0 && '' === trim($this->tokens[$position]['text']); --$position);

        return $this->tokens[$position]['line'] ?? 1;
    }

    private function getDepthChange(string $text): int
    {
        return match ($text) {
            '(', '[', '{' => 1,
            ')', ']', '}' => -1,
            default => 0,
        };
    }
}
