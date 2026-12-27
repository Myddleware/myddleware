<?php

namespace App\Service\Formula;

/**
 * Decides which PHP functions can be called in a formula: every function of the extensions below is allowed,
 * except the dangerous ones (files, system, network, configuration, output, callbacks...).
 */
class FormulaFunctionPolicy
{
    // Short names available in the formulas => PHP function
    public const ALIASES = [
        'lower' => 'mb_strtolower',
        'upper' => 'mb_strtoupper',
        'substr' => 'mb_substr',
        'replace' => 'str_replace',
        'striptags' => 'strip_tags',
        'utf8encode' => 'utf8_encode',
        'utf8decode' => 'utf8_decode',
        'htmlEntityDecode' => 'html_entity_decode',
    ];

    // The other extensions are refused because they give access to files, network, processes or callbacks.
    // E.g. filter: filter_var() can execute any function with FILTER_CALLBACK
    private const ALLOWED_EXTENSIONS = ['standard', 'date', 'pcre', 'json', 'ctype', 'mbstring', 'iconv', 'bcmath', 'hash', 'random', 'intl', 'calendar'];

    // The extension Core contains mainly functions about the PHP engine, only these ones are useful
    private const ALLOWED_CORE_FUNCTIONS = ['strlen', 'strcmp', 'strncmp', 'strcasecmp', 'strncasecmp'];

    private const DENIED_PATTERNS = [
        // Output, HTTP headers, streams and sockets
        '/^(ob|output|stream|socket|header|headers|sapi|cli)_/',
        // Execution, PHP engine and configuration
        '/^(proc|ini|php|register|unregister|call_user|forward_static|assert|memory|connection|error)_/',
        // Files
        '/^(file|is_(file|dir|link|readable|writable|writeable|executable|uploaded_file)$|realpath|disk)/',
        '/_file$/',
        // Network and server information
        '/^(dns_|gethost|getserv|getproto|getmy|net_get_)/',
        // Functions using a callback which isn't typed in the PHP signature
        '/_callback/',
        '/^array_(u(diff|intersect)|(diff|intersect)_(ukey|uassoc))/',
        // Global state kept between 2 documents
        '/^mb_(internal_encoding|language|http_|detect_order|substitute_character|regex_|ereg_search|output_handler|send_mail)/',
        // Read files
        '/^resourcebundle_/',
    ];

    private const DENIED_FUNCTIONS = [
        // Execution
        'exec', 'system', 'passthru', 'shell_exec', 'popen', 'pclose', 'dl', 'mail', 'unserialize', 'is_callable',
        'extract', 'compact', 'constant', 'highlight_string', 'show_source', 'assert', 'set_file_buffer',
        // Environment and configuration
        'getenv', 'putenv', 'getopt', 'get_cfg_var', 'get_current_user', 'phpinfo', 'phpversion', 'phpcredits', 'parse_ini_string',
        'get_include_path', 'set_include_path', 'getlastmod', 'getrusage', 'get_browser', 'ignore_user_abort', 'set_time_limit',
        'sleep', 'usleep', 'time_nanosleep', 'time_sleep_until', 'request_parse_body',
        // Files
        'fopen', 'fclose', 'feof', 'fgetc', 'fgets', 'fread', 'fscanf', 'fpassthru', 'ftruncate', 'fstat', 'fseek', 'ftell', 'fflush',
        'fsync', 'fdatasync', 'fwrite', 'fputs', 'fputcsv', 'fgetcsv', 'flock', 'readfile', 'rewind', 'opendir', 'dir', 'closedir',
        'chdir', 'getcwd', 'rewinddir', 'readdir', 'scandir', 'glob', 'rmdir', 'mkdir', 'rename', 'copy', 'tempnam', 'tmpfile', 'unlink',
        'umask', 'sys_get_temp_dir', 'stat', 'lstat', 'chown', 'chgrp', 'chmod', 'touch', 'clearstatcache', 'readlink', 'linkinfo',
        'symlink', 'link', 'ftok', 'php_strip_whitespace', 'iptcembed', 'getimagesize', 'hash_update_stream',
        // Network
        'fsockopen', 'pfsockopen', 'checkdnsrr', 'getmxrr', 'get_headers', 'get_meta_tags', 'openlog', 'closelog', 'syslog',
        // Output
        'flush', 'printf', 'vprintf', 'fprintf', 'vfprintf', 'var_dump', 'debug_zval_dump', 'setcookie', 'setrawcookie', 'header',
        'http_response_code', 'http_get_last_response_headers', 'http_clear_last_response_headers',
        // Global state kept between 2 documents
        'setlocale', 'date_default_timezone_set', 'iconv_set_encoding', 'bcscale', 'srand', 'mt_srand', 'locale_set_default',
    ];

    /** @var string[] */
    private array $extraFunctions;
    /** @var array<string, string>|null */
    private ?array $allowedFunctions = null;

    /**
     * @param string[] $extraFunctions Functions added by the parameter formula_extra_functions. They aren't checked.
     */
    public function __construct(array $extraFunctions = [])
    {
        $this->extraFunctions = $extraFunctions;
    }

    /**
     * @return array<string, string> Name in the formula => PHP function
     */
    public function getAllowedFunctions(): array
    {
        if (null === $this->allowedFunctions) {
            $functions = [];
            foreach (get_defined_functions()['internal'] as $function) {
                if ($this->isInternalFunctionAllowed($function)) {
                    $functions[$function] = $function;
                }
            }
            foreach ($this->extraFunctions as $function) {
                if (function_exists($function)) {
                    $functions[$function] = $function;
                }
            }
            $this->allowedFunctions = array_merge($functions, self::ALIASES);
        }

        return $this->allowedFunctions;
    }

    private function isInternalFunctionAllowed(string $name): bool
    {
        $function = new \ReflectionFunction($name);
        $extension = $function->getExtensionName();
        if ('Core' === $extension) {
            return in_array($name, self::ALLOWED_CORE_FUNCTIONS, true);
        }
        if (
            !in_array($extension, self::ALLOWED_EXTENSIONS, true)
            || in_array($name, self::DENIED_FUNCTIONS, true)
        ) {
            return false;
        }
        foreach (self::DENIED_PATTERNS as $pattern) {
            if (preg_match($pattern, $name)) {
                return false;
            }
        }
        // A callback would allow the execution of any function, e.g. array_map("system", ...)
        foreach ($function->getParameters() as $parameter) {
            if (str_contains((string) $parameter->getType(), 'callable')) {
                return false;
            }
        }

        return true;
    }
}
