<?php

namespace App\Service\Formula;

class FormulaConversionResult
{
    public const IDENTICAL = 'identical';
    public const CONVERTED = 'converted';
    public const MANUAL = 'manual';

    /**
     * @param string|null $formula Formula in the new language, null if it can't be converted
     * @param string|null $message Reason of the failure or information about the conversion
     */
    public function __construct(
        public readonly string $status,
        public readonly ?string $formula,
        public readonly ?string $message = null
    ) {
    }
}
