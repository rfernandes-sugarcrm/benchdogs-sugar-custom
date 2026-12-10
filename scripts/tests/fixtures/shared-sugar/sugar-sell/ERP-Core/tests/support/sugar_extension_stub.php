<?php

/**
 * Test-only stand-in for the part of Sugar's extension framework package code relies on: SugarAutoLoader::loadExtension()
 * (SugarEnt 26.1.0 include/utils/autoloader.php) and FileLoader::validateFilePath().
 *
 * erp_test_compile_extension() builds the compiled file the way ModuleInstaller::getExtensionFileContents() does (each
 * source file with its opening and closing tag stripped, wrapped in its own tag pair, in the order given), then registers
 * it as the file loadExtension($name) returns. Passing no files registers none, which is what an instance has when no
 * package ships a fragment: loadExtension() answers false.
 */

namespace Sugarcrm\Sugarcrm\Util\Files {
    if (!class_exists(FileLoader::class, false)) {
        class FileLoader
        {
            public static function validateFilePath(string $path): string
            {
                return $path;
            }
        }
    }
}

namespace {
    if (!class_exists('SugarAutoLoader', false)) {
        class SugarAutoLoader
        {
            /** @return string|false */
            public static function loadExtension($extname, $module = 'application')
            {
                return $GLOBALS['erp_test_extension_files'][$extname] ?? false;
            }
        }
    }

    /**
     * Compiles $sourceFiles in the order given into one file and registers it for extension $name. The first call
     * allocates the temporary file, which is removed at shutdown.
     *
     * @param string[] $sourceFiles
     * @return string|null the compiled file, null when there is none
     */
    function erp_test_compile_extension(string $name, array $sourceFiles): ?string
    {
        unset($GLOBALS['erp_test_extension_files'][$name]);
        if ($sourceFiles === array()) {
            return null;
        }
        $contents = "<?php\n// WARNING: The contents of this file are auto-generated.\n?>\n";
        foreach ($sourceFiles as $path) {
            $body = (string) file_get_contents($path);
            $body = (string) preg_replace('/^\s*<\?(php|PHP)?/', '', $body);
            $body = (string) preg_replace('/\?>\s*$/', '', $body);
            $contents .= "<?php\n// Merged from $path\n" . $body . "\n?>\n";
        }
        $compiled = tempnam(sys_get_temp_dir(), 'erp_ext_');
        file_put_contents($compiled, $contents);
        register_shutdown_function(static function () use ($compiled): void {
            @unlink($compiled);
        });
        $GLOBALS['erp_test_extension_files'][$name] = $compiled;
        return $compiled;
    }
}
