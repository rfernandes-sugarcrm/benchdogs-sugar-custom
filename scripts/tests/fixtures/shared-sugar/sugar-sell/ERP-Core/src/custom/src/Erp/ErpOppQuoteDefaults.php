<?php

namespace Sugarcrm\Sugarcrm\custom\Erp;

/**
 * What Create Opportunity & Quote seeds that differs per package: the fragments of the `erp_opp_quote_defaults` Sugar
 * extension merged per key (highest `priority` wins, ties go to the later `source` name), over the generic values below.
 * The fragment format and the winner rule are in sugar-sell/AGENTS.md.
 */
final class ErpOppQuoteDefaults
{
    public const EXTENSION = 'erp_opp_quote_defaults';

    private const GENERIC = [
        'quote_type' => 'sales_order',
        'seed_placeholder' => false,
        'placeholder_name' => '',
        'placeholder_part' => '',
        'placeholder_line_flags' => [],
        'opportunity_revenue_line' => false,
    ];

    /** @var array<string, mixed>|null The generic values with every fragment applied; null until first read. */
    private static ?array $loaded = null;

    public static function quoteType(): string
    {
        $value = self::value('quote_type');
        return is_string($value) && $value !== '' ? $value : self::GENERIC['quote_type'];
    }

    public static function seedPlaceholder(): bool
    {
        return self::value('seed_placeholder') === true;
    }

    public static function placeholderName(): string
    {
        $value = self::value('placeholder_name');
        return is_string($value) ? $value : self::GENERIC['placeholder_name'];
    }

    public static function placeholderPart(): string
    {
        $value = self::value('placeholder_part');
        return is_string($value) ? $value : self::GENERIC['placeholder_part'];
    }

    /** @return array<string, mixed> Stamps written on the placeholder line only. */
    public static function placeholderLineFlags(): array
    {
        $value = self::value('placeholder_line_flags');
        return is_array($value) ? $value : self::GENERIC['placeholder_line_flags'];
    }

    public static function opportunityRevenueLine(): bool
    {
        return self::value('opportunity_revenue_line') === true;
    }

    /** Forgets what was read, so the next accessor loads the compiled fragments again. */
    public static function reload(): void
    {
        self::$loaded = null;
    }

    /**
     * @param array<int, mixed> $fragments
     * @return array<string, mixed> GENERIC with, per key, the value of the fragment that ranks highest.
     */
    public static function merge(array $fragments): array
    {
        $merged = self::GENERIC;
        $rankOf = [];
        foreach ($fragments as $fragment) {
            if (!is_array($fragment)) {
                continue;
            }
            $rank = [(int) ($fragment['priority'] ?? 0), (string) ($fragment['source'] ?? '')];
            foreach (self::GENERIC as $key => $generic) {
                if (array_key_exists($key, $fragment) && (!isset($rankOf[$key]) || $rank >= $rankOf[$key])) {
                    $merged[$key] = $fragment[$key];
                    $rankOf[$key] = $rank;
                }
            }
        }
        return $merged;
    }

    /** @return mixed */
    private static function value(string $key)
    {
        if (self::$loaded === null) {
            self::$loaded = self::merge(self::fragments());
        }
        return self::$loaded[$key];
    }

    /** @return array<int, mixed> The fragments Sugar compiled, none when no package ships one. */
    private static function fragments(): array
    {
        $file = \SugarAutoLoader::loadExtension(self::EXTENSION);
        if ($file === false) {
            return [];
        }
        $erp_opp_quote_defaults = [];
        include \Sugarcrm\Sugarcrm\Util\Files\FileLoader::validateFilePath($file);
        return is_array($erp_opp_quote_defaults) ? $erp_opp_quote_defaults : [];
    }
}
