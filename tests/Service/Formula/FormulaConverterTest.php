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

class FormulaConverterTest extends TestCase
{
    private const FIELDS = [
        'name' => 'Élodie "Test" Martin', 'first' => 'Ann', 'empty' => '', 'nothing' => null, 'zero' => '0', 'num' => 7, 'price' => '12.50',
        'date' => '2026-12-27 10:30:00', 'in' => 'keyword', 'json' => '{"a":{"b":"deep"}}', 'a.b' => 'dotted',
    ];

    private FormulaManager $formulaManager;
    private FormulaExpressionLanguage $language;
    private FormulaFunctionPolicy $policy;
    private FormulaConverter $converter;

    protected function setUp(): void
    {
        $debugLogger = $this->createMock(DebugLogger::class);
        $functionManager = new FormulaFunctionManager($debugLogger);
        $this->formulaManager = new FormulaManager($functionManager, $debugLogger);
        $this->policy = new FormulaFunctionPolicy();
        $this->language = new FormulaExpressionLanguage($this->policy, $functionManager);
        $this->converter = new FormulaConverter($this->formulaManager, $functionManager, $this->policy, $this->language);
    }

    /**
     * The converted formula has to return exactly the same value as the PHP one.
     *
     * @dataProvider provideEquivalentFormulas
     */
    public function testSameResult(string $formula): void
    {
        $result = $this->converter->convert($formula);

        self::assertNotNull($result->formula, (string) $result->message);
        self::assertSame($this->evaluatePhp($formula), $this->language->evaluateFormula($result->formula, self::FIELDS), $result->formula);
    }

    /**
     * A converted formula can be read again by the converter (execution, second migration) without any change.
     *
     * @dataProvider provideEquivalentFormulas
     */
    public function testConvertedFormulaIsStable(string $formula): void
    {
        $converted = (string) $this->converter->convert($formula)->formula;
        $result = $this->converter->convert($converted);

        self::assertSame(FormulaConversionResult::IDENTICAL, $result->status, $converted.' => '.$result->formula);
        self::assertSame($converted, $result->formula);
    }

    public static function provideEquivalentFormulas(): iterable
    {
        $formulas = [
            '{first}." ".{name}',
            '"Total: ".{num}+3',
            '{num}-2-1',
            '{num}-(2-1)',
            '2**3**2',
            '-{num}**2',
            '10/4*2',
            '10/(4*2)',
            '!{empty} && {num} > 5',
            '!({num} == 7)',
            '{empty} == "" ? "none" : {empty}',
            '({empty}=="" ? ({zero}=="" ? "a" : "b") : "c")',
            '{empty} ?: "default"',
            '{nothing} ?? "default"',
            '{num} == 7 AND {first} == "Bob" OR {first} == "Ann"',
            '{num} == 7 xor {first} == "Ann"',
            '"{first}"',
            '"{num}"',
            '"Hello {first}!"',
            '"{first}{name}"',
            '\'single\'',
            '"line\\nbreak \\\\ \\"quoted\\""',
            '"[brackets]"',
            '"a  b"',
            'lower({name})',
            'upper({name})',
            'substr({name}, 0, 3)',
            'replace("n", "N", {first})',
            'htmlEntityDecode("&eacute;")',
            'round({price} * 1.2, 1)',
            '(int){price} + 1',
            '(string){num}',
            '(float){price}',
            'empty({zero})',
            '!empty({first}) ? {first} : "x"',
            'isset({nothing})',
            'isset({first}, {num})',
            'json_encode(array("n" => "{num}", "first name" => {first}, 3 => 1.5))',
            'implode(",", array({first}, {num}))',
            'json_decode({json})->a->b',
            'json_decode("null")->a',
            'date_create({date})->format("d/m/Y")',
            'htmlentities({name}, ENT_QUOTES)',
            'changeFormatDate({date}, "Y-m-d H:i:s", "d/m/Y")',
            'changeValue({num}, "(\'7\':\'seven\',\'8\':\'eight\')")',
            '{in}."x"',
            'json_encode(array({first}))',
            '\'$first\'',
            '"\$first costs 5$"',
            '\'{first}\'',
            'implode("|", preg_split("/\\D+/", {date}))',
            'trim({first}).trim({num})',
            'STRREV({first})',
        ];
        foreach ($formulas as $formula) {
            yield $formula => [$formula];
        }
    }

    /**
     * @dataProvider provideConversions
     */
    public function testConversion(string $formula, string $status, ?string $expected): void
    {
        $result = $this->converter->convert($formula);

        self::assertSame($expected, $result->formula, (string) $result->message);
        self::assertSame($status, $result->status);
    }

    public static function provideConversions(): iterable
    {
        $identical = FormulaConversionResult::IDENTICAL;
        $converted = FormulaConversionResult::CONVERTED;
        yield ['"Consumable"', $identical, '"Consumable"'];
        yield ['lookup( {userid},"contact",0, 1)', $identical, 'lookup( {userid},"contact",0, 1)'];
        yield ['{a.b}." x"', $converted, '{a.b} ~ " x"'];
        yield ['{status} == "Send" OR {status} == "No_send"', $converted, '{status} == "Send" || {status} == "No_send"'];
        yield ['getRecord(4, "Accounts", "name", {id})->name', $converted, 'getRecord(4, "Accounts", "name", {id})?.name'];
        yield ['\Locale::getDisplayLanguage({x}, "en")', $converted, 'locale_get_display_language({x}, "en")'];
        // This function is broken by the current formula manager
        yield ['str_replace("a", "b", {x})', $identical, 'str_replace("a", "b", {x})'];
    }

    /**
     * @dataProvider provideRefusedFormulas
     */
    public function testRefusedFormula(string $formula): void
    {
        $result = $this->converter->convert($formula);

        self::assertSame(FormulaConversionResult::MANUAL, $result->status, (string) $result->formula);
        self::assertNull($result->formula);
        self::assertNotEmpty($result->message);
    }

    public static function provideRefusedFormulas(): iterable
    {
        $formulas = [
            'system("whoami")', '\system("whoami")', 'SYSTEM("whoami")', '`whoami`', '("sys"."tem")("whoami")', '"system"("whoami")',
            'array_map("system", array("whoami"))', 'array_udiff(array("whoami"), array(1), "system")',
            'preg_replace_callback_array(array("/.+/" => "system"), "whoami")',
            'filter_var("whoami", 1024, array("options" => "system"))', 'file_get_contents(".env")', 'getenv("DATABASE_URL")',
            'constant("PHP_OS")', 'include "x.php"', 'new DateTime()', '$this->connection', '($a = 1) ? $a : 2', '"a"; system("whoami")',
            'App\Kernel::boot()', 'fn() => 1', 'unknown_function(1)', 'UNKNOWN_CONSTANT', '{bad-name}', '{first}.',
        ];
        foreach ($formulas as $formula) {
            yield $formula => [$formula];
        }
    }

    public function testCodeInTextIsNotExecuted(): void
    {
        $formula = '"{${system(1)}}"';

        self::assertSame('{${system(1)}}', $this->language->evaluateFormula((string) $this->converter->convert($formula)->formula, []));
    }

    public function testErrorDoesNotAffectTheNextFormula(): void
    {
        self::assertSame(FormulaConversionResult::MANUAL, $this->converter->convert('{bad-name}')->status);
        self::assertSame(FormulaConversionResult::IDENTICAL, $this->converter->convert('{good}')->status);
    }

    public function testAllowedFunctions(): void
    {
        $functions = $this->policy->getAllowedFunctions();
        foreach (['trim', 'str_replace', 'preg_replace', 'sprintf', 'explode', 'array_unique', 'strtotime', 'number_format', 'md5', 'mb_strlen', 'strlen', 'fmod', 'array_sum'] as $function) {
            self::assertContains($function, $functions);
        }
        foreach (['exec', 'proc_open', 'fopen', 'file', 'file_put_contents', 'md5_file', 'hash_hmac_file', 'curl_exec', 'mail', 'mb_send_mail', 'usort', 'call_user_func', 'preg_replace_callback', 'preg_replace_callback_array', 'assert', 'set_file_buffer', 'ob_start', 'ini_set', 'phpinfo', 'putenv', 'unserialize', 'parse_ini_string', 'constant', 'define', 'filter_var', 'simplexml_load_file', 'array_diff_ukey', 'array_intersect_uassoc', 'array_uintersect_assoc', 'stream_get_contents', 'dir'] as $function) {
            self::assertNotContains($function, $functions);
        }
    }

    // Same execution as in DocumentManager
    private function evaluatePhp(string $formula): mixed
    {
        $this->formulaManager->init($formula);
        $this->formulaManager->generateFormule();
        $code = $this->formulaManager->execFormule();
        self::assertNotFalse($code);

        return (static function (string $code, array $fields): mixed {
            extract($fields);

            return @eval('return '.$code.';');
        })($code, self::FIELDS);
    }
}
