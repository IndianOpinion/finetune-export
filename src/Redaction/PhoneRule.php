<?php

declare(strict_types=1);

namespace IndianOpinion\FinetuneExport\Redaction;

/**
 * Case 39: international numbers (a leading + and 8 to 15 digits) and
 * national numbers of 10 or 11 digits with space, dot, hyphen or bracket
 * separators. Twelve digits count only as India's code 91 written without
 * the + and then a mobile number (919876543210, 91 98765 43210). Years, dates, times, money with a currency sign, percentages,
 * ISBN and DOI forms are left alone.
 *
 * Digits may be ASCII or any of the Indic digit sets that AadhaarRule
 * accepts (Devanagari, Bengali, Gurmukhi, Gujarati, Odia, Tamil, Telugu,
 * Kannada, Malayalam), and one number may mix them. Other digit sets
 * (Arabic-Indic, fullwidth) are not matched.
 */
final class PhoneRule implements RedactionRule
{
    /** First code point (digit zero) of each digit block accepted besides ASCII. */
    private const ZEROS = [0x0966, 0x09E6, 0x0A66, 0x0AE6, 0x0B66, 0x0BE6, 0x0C66, 0x0CE6, 0x0D66];

    private const DIGIT = '[0-9\x{0966}-\x{096F}\x{09E6}-\x{09EF}\x{0A66}-\x{0A6F}\x{0AE6}-\x{0AEF}'
        . '\x{0B66}-\x{0B6F}\x{0BE6}-\x{0BEF}\x{0C66}-\x{0C6F}\x{0CE6}-\x{0CEF}\x{0D66}-\x{0D6F}]';
    private const CURRENCY = '/(?:[$£€¥₹₨৳]|\b(?:Rs|INR|USD|GBP|EUR|Rupees?)\.?'
        . '|(?<![\p{L}\p{M}])(?:रु\.?|रुपये|रुपए|रुपया|টাকা))\s*$/iu';
    private const IDENTIFIER = '/\b(?:ISBN(?:-1[03])?|DOI|doi\.org\/|ISSN|arXiv)\b[^\n]{0,12}$/iu';

    public function type(): string
    {
        return 'phone';
    }

    public function apply(string $text, RedactionContext $context): RedactionResult
    {
        $d = self::DIGIT;
        $international = '/(?<![\w+])\+' . $d . '(?:' . $d . '|[ \t().\-]){6,24}' . $d . '(?![\w\/])(?![.,]' . $d . ')/u';
        $text = Redactor::replaceCallback(
            $international,
            function (array $m) use ($context): string {
                $digits = strlen((string) preg_replace('/\D/', '', self::toAscii($m[0])));
                if ($digits < 8 || $digits > 15) {
                    return $m[0];
                }
                return $context->placeholder('phone');
            },
            $text
        );
        $national = '/(?<![\w+.\/\-])\(?' . $d . '(?:' . $d . '|[ \t().\-]){8,20}' . $d . '(?![\w\/%])(?![.,]' . $d . ')(?!\s*%)/u';
        $text = $this->nationals($national, $text, $context);
        return new RedactionResult($text);
    }

    private function nationals(string $pattern, string $text, RedactionContext $context): string
    {
        $found = preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE);
        if ($found === false) {
            throw new \IndianOpinion\FinetuneExport\RegexLimitExceeded('Phone pattern failed: ' . preg_last_error_msg());
        }
        for ($i = count($matches[0]) - 1; $i >= 0; $i--) {
            [$candidate, $offset] = $matches[0][$i];
            // The lead starts on a whole character: a window cut inside a
            // multibyte character is invalid UTF-8 and no guard would match.
            if (!$this->looksLikePhone(self::toAscii($candidate), Redactor::lead($text, $offset, 24))) {
                continue;
            }
            $text = substr_replace($text, $context->placeholder('phone'), $offset, strlen($candidate));
        }
        return $text;
    }

    /**
     * Converts the Indic digits of a candidate to ASCII and keeps everything
     * else, so the separator, year and date checks below see one form.
     */
    private static function toAscii(string $candidate): string
    {
        $out = '';
        foreach (mb_str_split($candidate, 1, 'UTF-8') as $char) {
            $code = mb_ord($char, 'UTF-8');
            foreach (self::ZEROS as $zero) {
                if ($code >= $zero && $code <= $zero + 9) {
                    $char = (string) ($code - $zero);
                    break;
                }
            }
            $out .= $char;
        }
        return $out;
    }

    /**
     * @param string $candidate The match with its digits already in ASCII.
     * @param string $before    Text before the match.
     */
    private function looksLikePhone(string $candidate, string $before): bool
    {
        $digits = strlen((string) preg_replace('/\D/', '', $candidate));
        // Twelve digits only as India's country code without the +, then a
        // mobile number: 919876543210, 91 98765 43210, 91-9876543210. Groups
        // of four (9123 4567 8901) are left to the Aadhaar rule.
        if ($digits === 12 && preg_match('/^91[ \-]?[6-9]\d{4}[ \-]?\d{5}$/', trim($candidate)) !== 1) {
            return false;
        }
        if ($digits < 10 || $digits > 12) {
            return false;
        }
        if (preg_match(self::CURRENCY, $before) === 1 || preg_match(self::IDENTIFIER, $before) === 1) {
            return false;
        }
        $groups = preg_split('/[^\d]+/', $candidate, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $years = array_filter($groups, static fn (string $g): bool => preg_match('/^(?:1[5-9]|20)\d\d$/', $g) === 1);
        if (count($years) === count($groups)) {
            return false;
        }
        // Dates written with separators: 2024-01-15 or 15.01.2024 or 15/01/2024 10:30.
        if (preg_match('/^\d{4}[.\-]\d{1,2}[.\-]\d{1,2}\b|\b\d{1,2}[.\-]\d{1,2}[.\-]\d{4}$/', trim($candidate)) === 1) {
            return false;
        }
        return true;
    }
}
