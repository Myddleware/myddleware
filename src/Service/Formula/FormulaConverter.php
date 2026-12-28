<?php

namespace App\Service\Formula;

use App\Manager\FormulaFunctionManager;
use App\Manager\FormulaManager;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * Convert a formula written in PHP (executed by eval) into the formula expression language.
 * The PHP code is analysed but never executed.
 */
class FormulaConverter
{
    // Precedence of the expression language. The PHP one is different, so the brackets are calculated again.
    private const TERNARY = 0;
    private const ATOM = 1000;
    private const BINARY_OPERATORS = [
        Expr\BinaryOp\BooleanOr::class => ['||', 10],
        Expr\BinaryOp\LogicalOr::class => ['||', 10],
        Expr\BinaryOp\LogicalXor::class => ['xor', 12],
        Expr\BinaryOp\BooleanAnd::class => ['&&', 15],
        Expr\BinaryOp\LogicalAnd::class => ['&&', 15],
        Expr\BinaryOp\Equal::class => ['==', 20],
        Expr\BinaryOp\Identical::class => ['===', 20],
        Expr\BinaryOp\NotEqual::class => ['!=', 20],
        Expr\BinaryOp\NotIdentical::class => ['!==', 20],
        Expr\BinaryOp\Smaller::class => ['<', 20],
        Expr\BinaryOp\SmallerOrEqual::class => ['<=', 20],
        Expr\BinaryOp\Greater::class => ['>', 20],
        Expr\BinaryOp\GreaterOrEqual::class => ['>=', 20],
        Expr\BinaryOp\Plus::class => ['+', 30],
        Expr\BinaryOp\Minus::class => ['-', 30],
        Expr\BinaryOp\Concat::class => ['~', 40],
        Expr\BinaryOp\Mul::class => ['*', 60],
        Expr\BinaryOp\Div::class => ['/', 60],
        Expr\BinaryOp\Mod::class => ['%', 60],
        Expr\BinaryOp\Pow::class => ['**', 200],
    ];

    private const CASTS = [
        Expr\Cast\Int_::class => 'intval',
        Expr\Cast\Double::class => 'floatval',
        Expr\Cast\String_::class => 'strval',
        Expr\Cast\Bool_::class => 'boolval',
    ];

    // PHP names broken by FormulaManager::replaceStringFunction, e.g. str_replace( is changed into str_str_replace(
    private const BROKEN_FUNCTIONS = [
        'str_str_replace' => 'str_replace',
        'str_istr_replace' => 'str_ireplace',
        'preg_str_replace' => 'preg_replace',
        'substr_str_replace' => 'substr_replace',
        'array_str_replace' => 'array_replace',
        'strtomb_strtolower' => 'strtolower',
        'strtomb_strtoupper' => 'strtoupper',
        'mb_strtomb_strtolower' => 'mb_strtolower',
        'mb_strtomb_strtoupper' => 'mb_strtoupper',
        'mb_mb_substr' => 'mb_substr',
        'ctype_mb_strtolower' => 'ctype_lower',
        'ctype_mb_strtoupper' => 'ctype_upper',
    ];

    private const DOT = '___dot___';

    // The formula manager replaces { [ ] by $ ( ), removes } and adds a path before the functions, even in the texts.
    // These characters are hidden in the texts, behind characters which can't be a part of a PHP variable.
    private const HIDDEN_CHARACTERS = ['{' => "\x11", '}' => "\x12", '[' => "\x13", ']' => "\x14", '(' => "\x15"];

    private Parser $parser;
    private string $source = '';
    private ?string $message = null;

    public function __construct(
        private FormulaManager $formulaManager,
        private FormulaFunctionManager $formulaFunctionManager,
        private FormulaFunctionPolicy $functionPolicy,
        private FormulaExpressionLanguage $expressionLanguage
    ) {
        $this->parser = (new ParserFactory())->createForHostVersion();
    }

    /**
     * PHP is tried first, so a formula valid in both languages keeps its PHP meaning.
     * A formula already written in the new language isn't changed.
     */
    public function convert(string $formula): FormulaConversionResult
    {
        try {
            if (null !== FormulaScript::parse($formula)) {
                // Never executed by the PHP formulas, so there is nothing to convert
                $this->compile($formula);

                return new FormulaConversionResult(FormulaConversionResult::IDENTICAL, $formula);
            }
        } catch (FormulaConversionException $e) {
            return new FormulaConversionResult(FormulaConversionResult::MANUAL, null, $e->getMessage());
        }

        return $this->convertExpression($formula);
    }

    /**
     * Statements to execute, in the new language. A simple formula is only one return.
     *
     * @return array<int, array<string, mixed>> See FormulaScript
     *
     * @throws FormulaConversionException
     */
    public function compile(string $formula): array
    {
        $statements = FormulaScript::parse($formula) ?? [['line' => null, 'variable' => null, 'expression' => $formula]];

        return FormulaScript::map($statements, function (string $expression, ?int $line): string {
            $result = $this->convertExpression($expression);
            if (null === $result->formula) {
                throw null === $line ? new FormulaConversionException($result->message) : FormulaScript::getError($line, $result->message);
            }

            return $result->formula;
        });
    }

    private function convertExpression(string $formula): FormulaConversionResult
    {
        // The brackets are changed into parentheses in the PHP formulas, so [{field}] would lose its array
        if ($this->hasArray($formula) && null === $this->getLanguageError($formula)) {
            return new FormulaConversionResult(FormulaConversionResult::IDENTICAL, $formula);
        }

        $this->source = $formula;
        $this->message = null;
        try {
            [$converted] = $this->convertNode($this->parsePhp($this->getPhpCode($formula)));
            // The formula generated has to be accepted by the new language
            $this->expressionLanguage->check($converted);
        } catch (\Exception $e) {
            $languageError = $this->getLanguageError($formula);
            if (null === $languageError) {
                return new FormulaConversionResult(FormulaConversionResult::IDENTICAL, $formula);
            }

            // If the formula isn't valid in PHP, it is probably written in the new language: give the error of this language
            return new FormulaConversionResult(FormulaConversionResult::MANUAL, null, $e->getPrevious() instanceof Error ? $languageError : $e->getMessage());
        }

        if ($this->expressionLanguage->isSame($formula, $converted)) {
            // Keep the layout written by the user
            return new FormulaConversionResult(FormulaConversionResult::IDENTICAL, $formula, $this->message);
        }

        return new FormulaConversionResult(FormulaConversionResult::CONVERTED, $converted, $this->message);
    }

    private function getLanguageError(string $formula): ?string
    {
        try {
            $this->expressionLanguage->check($formula);
        } catch (\Exception $e) {
            return $e->getMessage();
        }

        return null;
    }

    // Search [ outside the texts
    private function hasArray(string $formula): bool
    {
        return str_contains((string) preg_replace('/"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'/s', '', $formula), '[');
    }

    // Use the current formula manager to get exactly the PHP code executed today
    private function getPhpCode(string $formula): string
    {
        $formula = $this->hideTextBrackets($formula);
        // Same change as in DocumentManager::getTransformValue
        $formula = preg_replace_callback('/\{[^{}]*\}/', static fn (array $match): string => str_replace('.', self::DOT, $match[0]), $formula);

        // The errors and the fields are kept from one formula to another in the manager
        $formulaManager = clone $this->formulaManager;
        $formulaManager->parse = ['error' => 0];
        $formulaManager->init($formula);
        $formulaManager->generateFormule();
        $code = $formulaManager->execFormule();
        if (false === $code) {
            throw new FormulaConversionException('Invalid field name.');
        }

        return $code;
    }

    // Hide the brackets of the texts, except the ones of the fields: "Hello {name}"
    private function hideTextBrackets(string $formula): string
    {
        return (string) preg_replace_callback('/"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'/s', static function (array $text): string {
            // No field is replaced between single quotes
            if ('\'' === $text[0][0]) {
                return strtr($text[0], self::HIDDEN_CHARACTERS);
            }

            // \{name} is the text {name}, see quote()
            return preg_replace_callback(
                '/\\\\(?<text>'.FormulaExpressionLanguage::TEXT_FIELD.')|(?<field>'.FormulaExpressionLanguage::TEXT_FIELD.')|\\\\.|[{}\[\](]/su',
                static fn (array $match): string => '' !== ($match['field'] ?? '') ? $match[0] : strtr('' !== ($match['text'] ?? '') ? $match['text'] : $match[0], self::HIDDEN_CHARACTERS),
                $text[0]
            ) ?? $text[0];
        }, $formula);
    }

    private function parsePhp(string $code): Expr
    {
        try {
            $statements = $this->parser->parse('<?php return '.$code.';');
        } catch (Error $e) {
            throw new FormulaConversionException('PHP syntax error, this formula already fails today: '.$e->getRawMessage(), 0, $e);
        }
        // Ignore the empty statement when the formula ends with a semicolon
        $statements = array_values(array_filter($statements ?? [], static fn (Node $node): bool => !$node instanceof Node\Stmt\Nop));
        if (1 !== count($statements) || !$statements[0] instanceof Node\Stmt\Return_ || null === $statements[0]->expr) {
            throw new FormulaConversionException('The formula has to contain only one expression.');
        }

        return $statements[0]->expr;
    }

    /**
     * @return array{0: string, 1: int} Formula and its precedence
     */
    private function convertNode(Node $node): array
    {
        if (isset(self::BINARY_OPERATORS[$node::class])) {
            return $this->convertBinary($node);
        }
        if (isset(self::CASTS[$node::class])) {
            return [self::CASTS[$node::class].'('.$this->convertNode($node->expr)[0].')', self::ATOM];
        }

        return match (true) {
            $node instanceof Scalar\String_ => [$this->quote($node->value), self::ATOM],
            $node instanceof Scalar\Int_, $node instanceof Scalar\Float_ => [var_export($node->value, true), self::ATOM],
            $node instanceof Scalar\InterpolatedString => $this->convertInterpolatedString($node),
            $node instanceof Expr\Variable => [$this->convertVariable($node), self::ATOM],
            $node instanceof Expr\ConstFetch => [$this->convertConstant($node), self::ATOM],
            $node instanceof Expr\Array_ => [$this->convertArray($node), self::ATOM],
            $node instanceof Expr\FuncCall => [$this->convertFunction($node), self::ATOM],
            $node instanceof Expr\StaticCall => [$this->convertStaticCall($node), self::ATOM],
            // PHP returns null when the property of a null value is read (record not found by getRecord), so does ?.
            $node instanceof Expr\PropertyFetch, $node instanceof Expr\NullsafePropertyFetch => [
                $this->wrap($node->var, self::ATOM).'?.'.$this->getIdentifier($node->name), self::ATOM,
            ],
            $node instanceof Expr\MethodCall, $node instanceof Expr\NullsafeMethodCall => [
                $this->wrap($node->var, self::ATOM).($node instanceof Expr\MethodCall ? '.' : '?.')
                    .$this->getIdentifier($node->name).'('.$this->convertArguments($node).')',
                self::ATOM,
            ],
            $node instanceof Expr\BooleanNot => ['!'.$this->wrap($node->expr, self::ATOM), 50],
            $node instanceof Expr\UnaryMinus => ['-'.$this->wrap($node->expr, self::ATOM), 500],
            $node instanceof Expr\UnaryPlus => ['+'.$this->wrap($node->expr, self::ATOM), 500],
            $node instanceof Expr\Ternary => $this->convertTernary($node),
            $node instanceof Expr\BinaryOp\Coalesce => [$this->wrap($node->left, 1).' ?? '.$this->wrap($node->right, 1), self::TERNARY],
            $node instanceof Expr\Empty_ => ['isEmpty('.$this->convertNode($node->expr)[0].')', self::ATOM],
            $node instanceof Expr\Isset_ => $this->convertIsset($node),
            default => throw new FormulaConversionException($this->getRefusalReason($node)),
        };
    }

    // Convert a node and add brackets if its precedence is too low
    private function wrap(Node $node, int $minimumPrecedence): string
    {
        [$code, $precedence] = $this->convertNode($node);

        return $precedence < $minimumPrecedence ? '('.$code.')' : $code;
    }

    private function convertBinary(Node $node): array
    {
        [$operator, $precedence] = self::BINARY_OPERATORS[$node::class];
        $rightAssociative = $node instanceof Expr\BinaryOp\Pow;

        return [
            $this->wrap($node->left, $rightAssociative ? $precedence + 1 : $precedence)
                .' '.$operator.' '
                .$this->wrap($node->right, $rightAssociative ? $precedence : $precedence + 1),
            $precedence,
        ];
    }

    private function convertTernary(Expr\Ternary $node): array
    {
        $condition = $this->wrap($node->cond, 1);
        $else = $this->wrap($node->else, 1);
        if (null === $node->if) {
            return [$condition.' ?: '.$else, self::TERNARY];
        }

        return [$condition.' ? '.$this->wrap($node->if, 1).' : '.$else, self::TERNARY];
    }

    private function convertIsset(Expr\Isset_ $node): array
    {
        $conditions = [];
        foreach ($node->vars as $variable) {
            $code = $this->convertNode($variable)[0];
            $conditions[] = ($variable instanceof Expr\Variable ? $code : '('.$code.' ?? null)').' !== null';
        }

        return [implode(' && ', $conditions), 1 === count($conditions) ? 20 : 15];
    }

    // "Hello {name}" => "Hello " ~ {name}
    private function convertInterpolatedString(Scalar\InterpolatedString $node): array
    {
        $parts = [];
        foreach ($node->parts as $part) {
            $parts[] = $part instanceof Node\InterpolatedStringPart ? $this->quote($part->value) : $this->wrap($part, 41);
        }
        // The result has to be a string, even with only one field
        if (1 === count($parts)) {
            array_unshift($parts, '""');
        }

        return [implode(' ~ ', $parts), 40];
    }

    private function convertVariable(Expr\Variable $node): string
    {
        if (!is_string($node->name)) {
            throw new FormulaConversionException('Dynamic variables are not allowed.');
        }
        if ('this' === $node->name) {
            throw new FormulaConversionException('The variable $this is not allowed.');
        }

        return '{'.str_replace(self::DOT, '.', $node->name).'}';
    }

    private function convertConstant(Expr\ConstFetch $node): string
    {
        $name = $node->name->toString();
        if (in_array(strtolower($name), ['true', 'false', 'null'], true)) {
            return strtolower($name);
        }
        // The language has no constant, the value is written in the formula
        $constants = get_defined_constants(true);
        unset($constants['user']);
        foreach ($constants as $extensionConstants) {
            if (array_key_exists($name, $extensionConstants) && is_scalar($extensionConstants[$name])) {
                $value = $extensionConstants[$name];
                $this->message = 'The constant '.$name.' has been replaced by its value.';

                return is_string($value) ? $this->quote($value) : '('.var_export($value, true).')';
            }
        }

        throw new FormulaConversionException('Unknown constant '.$name.' (missing quotes or braces?).');
    }

    private function convertArray(Expr\Array_ $node): string
    {
        $items = [];
        $keys = 0;
        foreach ($node->items as $item) {
            if ($item->unpack || $item->byRef) {
                throw new FormulaConversionException('Spread operator and references are not allowed in an array.');
            }
            $value = $this->wrap($item->value, 1);
            if (null !== $item->key) {
                ++$keys;
                $key = $this->convertNode($item->key)[0];
                $value = ($item->key instanceof Scalar\String_ || $item->key instanceof Scalar\Int_ ? $key : '('.$key.')').': '.$value;
            }
            $items[] = $value;
        }
        if (0 === $keys) {
            return '['.implode(', ', $items).']';
        }
        if ($keys !== count($items)) {
            throw new FormulaConversionException('An array can\'t mix elements with and without key.');
        }

        return '{'.implode(', ', $items).'}';
    }

    private function convertFunction(Expr\FuncCall $node): string
    {
        if (!$node->name instanceof Node\Name) {
            throw new FormulaConversionException('Dynamic function call, or value read with [ ], which is changed into ( ) by the current formulas.');
        }
        $name = $node->name->toString();
        if (isset(self::BROKEN_FUNCTIONS[$name])) {
            $name = self::BROKEN_FUNCTIONS[$name];
            $this->message = 'The function '.$name.' doesn\'t work today, it will after the conversion.';
        }

        return $this->getFunctionName($name).'('.$this->convertArguments($node).')';
    }

    private function getFunctionName(string $name): string
    {
        $allowedFunctions = $this->functionPolicy->getAllowedFunctions();
        // The names of the PHP functions are case insensitive, not the ones of the expression language
        if (!in_array($name, $allowedFunctions, true)) {
            $originalName = $name;
            $name = strtolower($name);
        }
        if (!in_array($name, $allowedFunctions, true)) {
            throw new FormulaConversionException(
                function_exists($name)
                    ? 'The function '.$name.' is not allowed.'
                    : 'Unknown function '.$originalName.' (a custom function has to be added to the parameter formula_extra_functions).'
            );
        }
        // Keep the short name if it has been used
        foreach (FormulaFunctionPolicy::ALIASES as $alias => $phpFunction) {
            if ($phpFunction === $name && preg_match('/(?<!\w)'.$alias.'\s*\(/', $this->source)) {
                return $alias;
            }
        }
        // substr is the alias of mb_substr
        if (isset(FormulaFunctionPolicy::ALIASES[$name])) {
            return FormulaFunctionPolicy::ALIASES[$name];
        }

        return $name;
    }

    private function convertStaticCall(Expr\StaticCall $node): string
    {
        if (!$node->class instanceof Node\Name || !$node->name instanceof Node\Identifier) {
            throw new FormulaConversionException('Dynamic static calls are not allowed.');
        }
        $class = $node->class->toString();
        $method = $node->name->toString();
        if (
            str_starts_with($node->class->getLast(), 'FormulaFunctionManager')
            && in_array($method, $this->formulaFunctionManager->getNamesFunctions(), true)
        ) {
            return $method.'('.$this->convertArguments($node).')';
        }
        // \Locale::getDisplayRegion() => locale_get_display_region()
        if ('locale' === strtolower($class)) {
            $function = 'locale_'.strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $method));

            return $this->getFunctionName($function).'('.$this->convertArguments($node).')';
        }

        throw new FormulaConversionException('The call to '.$class.'::'.$method.' is not allowed.');
    }

    private function convertArguments(Expr\CallLike $node): string
    {
        $arguments = [];
        foreach ($node->getRawArgs() as $argument) {
            if (!$argument instanceof Node\Arg || $argument->unpack || null !== $argument->name) {
                throw new FormulaConversionException('Named arguments and spread operator are not allowed.');
            }
            $arguments[] = $this->convertNode($argument->value)[0];
        }

        return implode(', ', $arguments);
    }

    private function getIdentifier(Node $name): string
    {
        if (!$name instanceof Node\Identifier) {
            throw new FormulaConversionException('Dynamic properties and methods are not allowed.');
        }

        return $name->toString();
    }

    // The expression language reads the strings with stripcslashes and replaces the real line breaks by spaces
    private function quote(string $value): string
    {
        $value = strtr($value, array_flip(self::HIDDEN_CHARACTERS));
        $value = strtr($value, [
            '\\' => '\\\\', '"' => '\\"', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t', "\v" => '\\v', "\f" => '\\f', "\0" => '\\000',
        ]);

        // "{name}" and "$name" would be read as a field if the formula was read as PHP
        $value = preg_replace('/'.FormulaExpressionLanguage::TEXT_FIELD.'/u', '\\\\$0', $value) ?? $value;

        return '"'.preg_replace('/\$(?=[a-zA-Z_\x80-\xff{])/', '\\\\$', $value).'"';
    }

    private function getRefusalReason(Node $node): string
    {
        return match (true) {
            $node instanceof Expr\Assign, $node instanceof Expr\AssignOp, $node instanceof Expr\AssignRef => 'A variable can\'t be assigned in a formula.',
            $node instanceof Expr\ShellExec, $node instanceof Expr\Eval_, $node instanceof Expr\Include_, $node instanceof Expr\Exit_ => 'Code execution is not allowed.',
            $node instanceof Expr\New_ => 'Objects can\'t be created in a formula.',
            $node instanceof Expr\Closure, $node instanceof Expr\ArrowFunction => 'Functions can\'t be defined in a formula.',
            default => 'The PHP syntax "'.$node->getType().'" is not supported.',
        };
    }
}
