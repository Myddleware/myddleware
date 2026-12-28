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
use Symfony\Component\Yaml\Yaml;

/**
 * The rule templates and the help have to use the formula expression language.
 */
class FormulaTemplatesTest extends TestCase
{
    /**
     * @dataProvider provideFormulas
     */
    public function testFormula(string $formula): void
    {
        $debugLogger = $this->createMock(DebugLogger::class);
        $functionManager = new FormulaFunctionManager($debugLogger);
        $policy = new FormulaFunctionPolicy();
        $language = new FormulaExpressionLanguage($policy, $functionManager);
        $result = (new FormulaConverter(new FormulaManager($functionManager, $debugLogger), $functionManager, $policy, $language))->convert($formula);

        self::assertSame(FormulaConversionResult::IDENTICAL, $result->status, $result->message ?? (string) $result->formula);
    }

    public static function provideFormulas(): iterable
    {
        $root = dirname(__DIR__, 3);
        foreach (glob($root.'/src/Templates/*.yml') as $file) {
            $formulas = [];
            $template = Yaml::parseFile($file);
            array_walk_recursive($template, static function ($value, $key) use (&$formulas): void {
                if ('formula' === $key && !empty($value)) {
                    $formulas[$value] = $value;
                }
            });
            foreach ($formulas as $formula) {
                yield basename($file).' '.$formula => [$formula];
            }
        }
        preg_match_all("/^    '\w+': '(.*)',\r?$/m", file_get_contents($root.'/templates/Rule/_formula_help.html.twig'), $matches);
        self::assertCount(17, $matches[1]);
        foreach ($matches[1] as $formula) {
            // Twig replaces \n by a line break
            yield 'help '.$formula => [str_replace('\n', "\n", $formula)];
        }
    }
}
