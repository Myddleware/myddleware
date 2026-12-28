<?php

namespace App\Tests\Service\Formula;

use App\Manager\FormulaFunctionManager;
use App\Manager\FormulaManager;
use App\Service\DebugLogger;
use App\Service\Formula\FormulaConversionResult;
use App\Service\Formula\FormulaConverter;
use App\Service\Formula\FormulaExpressionLanguage;
use App\Service\Formula\FormulaFunctionPolicy;
use PHPUnit\Framework\TestCase;

class FormulaScriptTest extends TestCase
{
    private FormulaManager $formulaManager;
    private FormulaFunctionManager $functionManager;

    protected function setUp(): void
    {
        $debugLogger = $this->createMock(DebugLogger::class);
        $this->functionManager = new FormulaFunctionManager($debugLogger);
        $this->formulaManager = new FormulaManager($this->functionManager, $debugLogger);
    }

    /**
     * @dataProvider provideScripts
     */
    public function testScript(string $formula, mixed $expected): void
    {
        $fields = ['first' => 'Ann', 'last' => 'Lee', 'qty' => 3, 'a.b' => 'dotted', 'json' => '{"name":"Acme","tags":["x","y"]}', 'none' => null];

        self::assertNull($this->formulaManager->getError($formula, true, array_keys($fields)));
        self::assertSame($expected, $this->formulaManager->evaluate($formula, $fields));
        // Same result with the line breaks sent by a browser, and from the cache
        self::assertSame($expected, $this->formulaManager->evaluate(str_replace("\n", "\r\n", $formula), $fields));
        self::assertSame($expected, $this->formulaManager->evaluate($formula, $fields));
    }

    public static function provideScripts(): iterable
    {
        yield 'only return' => ['return {first};', 'Ann'];
        yield 'no last semicolon' => ["\$n = {first};\nreturn \$n", 'Ann'];
        yield 'on one line' => ['$a = 1; $b = 2; return $a + $b;', 3];
        yield 'new syntax' => ["\$name = {first} ~ \" \" ~ {last};\nreturn upper(\$name);", 'ANN LEE'];
        yield 'php syntax' => ["\$name = {first}.\" \".{last};\nreturn \$name.\"!\";", 'Ann Lee!'];
        yield 'php concatenation of variables' => ["\$a = {first};\n\$b = {last};\nreturn \$a.\$b;", 'AnnLee'];
        yield 'php concatenation with a function' => ['$a = {first}; return $a.trim({last});', 'AnnLee'];
        yield 'reassigned' => ['$a = 1; $a = $a + 1; return $a * 10;', 20];
        yield 'condition' => ['$a = {qty}; return $a > 2 ? "many" : "few";', 'many'];
        yield 'equality is not an assignment' => ['$a = {qty} == 3; return $a;', true];
        yield 'dot in a field' => ['$a = {a.b}; return $a;', 'dotted'];
        yield 'semicolon and return in a text' => ['$a = "x; return 1; // y # z"; return $a;', 'x; return 1; // y # z'];
        yield 'comments' => ["// first; comment\n\$a = 1; # other\n/* return 5;\n */ return \$a; // end", 1];
        yield 'property' => ['$r = json_decode({json}); return $r.name;', 'Acme'];
        yield 'nullsafe property' => ['$r = json_decode({json}); return $r?.name ~ $r?.tags[1];', 'Acmey'];
        yield 'php property' => ['$r = json_decode({json}); return $r->name;', 'Acme'];
        yield 'property of null' => ['$r = {none}; return $r?.name ?? "empty";', 'empty'];
        yield 'array' => ['$list = [{first}, {last}]; return $list[1];', 'Lee'];
        yield 'hash on several lines' => ["\$h = {\n  \"n\": {first}\n};\nreturn json_encode(\$h);", '{"n":"Ann"}'];
        yield 'variable named as a field' => ['$first = "Bob"; return $first ~ {first};', 'BobAnn'];
        yield 'variable starting like another' => ['$a = 1; $ab = 2; return $ab ~ $a;', '21'];
        yield 'if' => ["if ({qty} > 2) {\n  return \"many\";\n}\nreturn \"few\";", 'many'];
        yield 'if not executed' => ['if ({qty} > 5) { return "many"; } return "few";', 'few'];
        yield 'if else' => ['if ({qty} > 5) { return "many"; } else { return "few"; }', 'few'];
        yield 'elseif' => ['if ({qty} > 5) { return 1; } elseif ({qty} == 3) { return 2; } else { return 3; }', 2];
        yield 'else if' => ['if ({qty} > 5) { return 1; } else if ({qty} == 4) { return 2; } else { return 3; }', 3];
        yield 'only the first true branch' => ['$a = 0; if (true) { $a = $a + 1; } elseif (true) { $a = $a + 10; } else { $a = 100; } return $a;', 1];
        yield 'variable assigned in both branches' => ["if ({first} == \"Ann\") {\n  \$a = \"A\";\n} else {\n  \$a = \"B\";\n}\nreturn \$a;", 'A'];
        yield 'variable not assigned' => ['if ({qty} > 5) { $a = 1; } return $a ?? "none";', 'none'];
        yield 'nested' => ['if ({qty} > 1) { if ({first} == "Bob") { return 1; } else { $a = 5; } $a = $a * 2; } else { $a = 0; } return $a;', 10];
        yield 'without braces' => ['if ({qty} > 5) return 1; else return 2;', 2];
        yield 'dangling else' => ['$a = 0; if (true) if (false) $a = 1; else $a = 2; return $a;', 2];
        yield 'empty block' => ['if (true) {} else { return 1; } return 2;', 2];
        yield 'upper case' => ['IF (true) { RETURN 1; } ELSE { RETURN 2; }', 1];
        yield 'php condition' => ['if (!empty({first}) and {last} === "Lee") { return {first}.{last}; } return "";', 'AnnLee'];
        yield 'brackets in the condition' => ['if (({qty} + 1) * 2 == 8 && {first} in ["Ann", ")"]) { return ");"; } return "(";', ');'];
        yield 'array in a block' => ['if (true) { $h = {"a": {first}}; return json_encode($h); } return "";', '{"a":"Ann"}'];
        yield 'return null' => ['if (true) { return null; } return 1;', null];
        yield 'function of the other branch not executed' => ['if (true) { return 1; } else { return lookup({first}, "r"); }', 1];
        yield 'dollar in a text' => ['$a = "5$ or \$b"; return $a ~ \'$c\';', '5$ or $b$c'];
        yield 'dollar in a pattern' => ['$a = preg_match("/^A.*n$/", {first}); return $a;', 1];
    }

    /**
     * @dataProvider provideErrors
     */
    public function testError(string $formula, string $expected, bool $withContext = true): void
    {
        self::assertStringContainsString($expected, (string) $this->formulaManager->getError($formula, $withContext, ['first', 'last']));
    }

    public static function provideErrors(): iterable
    {
        yield 'no return' => ["\$a = 1;\n\$b = 2;", 'Line 2: The formula has to end with a return'];
        yield 'code after return' => ["return 1;\n\$a = 1;", 'Line 2: This statement is never executed'];
        yield 'code after if else' => ["if (true) { return 1; } else { return 2; }\nreturn 3;", 'Line 2: This statement is never executed'];
        yield 'no return without else' => ['if ({first}) { return 1; }', 'The formula has to end with a return'];
        yield 'no return in else' => ['if ({first}) { return 1; } else { $a = 1; }', 'The formula has to end with a return'];
        yield 'else without if' => ['else { return 1; }', 'The else has no matching if.'];
        yield 'two else' => ['if (true) { $a = 1; } else { $a = 2; } else { $a = 3; } return $a;', 'The else has no matching if.'];
        yield 'brace not closed' => ['if ({first}) { return 1; return 2;', 'never executed'];
        yield 'brace not closed at the end' => ['if ({first}) { return 1;', 'The brace of the condition is not closed.'];
        yield 'too many braces' => ["if ({first}) { return 1; }\n} return 2;", 'Line 2: Unexpected "}".'];
        yield 'parenthesis not closed' => ['if ({first} { return 1; } return 2;', 'Line 1:'];
        yield 'no parenthesis' => ['if {first} { return 1; } return 2;', 'has to be written between parentheses'];
        yield 'empty condition' => ['if () { return 1; } return 2;', 'The value is missing.'];
        yield 'no statement' => ['if ({first}); return 2;', 'The statements of the condition are missing.'];
        yield 'assignment in the condition' => ['$a = 1; if ($a = 2) { return 1; } return 2;', 'A variable can\'t be assigned'];
        yield 'variable of another branch' => ['if ({first}) { $a = 1; } else { return $a; } return $a;', 'The variable $a is not defined.'];
        yield 'function not allowed in a branch' => ["if ({first}) {\n  return exec(\"ls\");\n}\nreturn 1;", 'Line 2: The function exec is not allowed.'];
        yield 'function not allowed in a condition' => ["\$a = 1;\nif (exec(\"ls\")) { return 1; }\nreturn 1;", 'Line 2: The function exec is not allowed.'];
        yield 'misspelled field in a branch' => ['if ({first}) { return {lst}; } return 1;', 'Did you mean "last"?'];
        yield 'lookup of a branch in a workflow' => ['if ({first}) { return lookup({first}, "r"); } return 1;', 'The function lookup is not available here.', false];
        yield 'undefined variable' => ["\$name = 1;\nreturn \$nme;", 'Line 2: The variable $nme is not defined.'];
        yield 'used in its first assignment' => ['$a = $a + 1; return $a;', 'The variable $a is not defined.'];
        yield 'misspelled field' => ["\$a = 1;\nreturn {frst};", 'Did you mean "first"?'];
        yield 'function not allowed' => ["\$a = 1;\n\n\$b = system(\"ls\");\nreturn \$b;", 'Line 3: The function system is not allowed.'];
        yield 'dynamic call' => ['$a = "system"; return $a("ls");', 'Line 1:'];
        yield 'variable in a text' => ['$a = 1; return "x $a";', 'can\'t be used inside a text'];
        yield 'nested assignment' => ['$a = 1; $b = $a = 2; return $b;', 'A variable can\'t be assigned'];
        yield 'loop' => ['while (true) {}', 'The statement while is not available in a formula.'];
        yield 'other statement' => ['{first}; return 1;', 'is expected'];
        yield 'operator' => ['$a = 1; $a .= 2; return $a;', 'is expected'];
        yield 'missing value' => ['$a = ; return 1;', 'The value is missing.'];
        yield 'missing semicolon' => ["\$a = 1\nreturn \$a;", 'Line 1:'];
        yield 'this' => ['return $this;', 'The variable $this is not defined.'];
        yield 'variable variable' => ['$a = "b"; return $$a;', 'Line 1:'];
        yield 'object' => ['$a = new DateTime(); return $a;', 'Objects can\'t be created'];
        yield 'lookup in a workflow' => ['$a = lookup({first}, "r"); return $a == 1;', 'The function lookup is not available here.', false];
    }

    /**
     * @dataProvider provideSimpleFormulas
     */
    public function testSimpleFormulaIsNotAScript(string $formula, mixed $expected): void
    {
        self::assertSame($expected, $this->formulaManager->evaluate($formula, ['x' => 'a', 'return' => 'r']));
    }

    public static function provideSimpleFormulas(): iterable
    {
        yield ['{x}', 'a'];
        yield ['{x};', 'a'];
        yield ["{x}\n  ~ \"b\"", 'ab'];
        yield ['{x} == "a" ? "1" : "0"', '1'];
        yield ['"return ".{x}', 'return a'];
        yield ['{return}', 'r'];
        yield ['\'x = 1; y\'', 'x = 1; y'];
    }

    public function testMigrationKeepsTheScripts(): void
    {
        $policy = new FormulaFunctionPolicy();
        $converter = new FormulaConverter($this->formulaManager, $this->functionManager, $policy, new FormulaExpressionLanguage($policy, $this->functionManager));

        $script = "\$a = {x}.\"b\";\nreturn \$a;";
        $result = $converter->convert($script);
        self::assertSame([FormulaConversionResult::IDENTICAL, $script], [$result->status, $result->formula]);
        self::assertSame(FormulaConversionResult::MANUAL, $converter->convert('$a = 1;')->status);
    }
}
