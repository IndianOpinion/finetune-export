<?php

declare(strict_types=1);

namespace IndianOpinion\FinetuneExport\Redaction;

/**
 * Aadhaar numbers (India's 12-digit resident identity number).
 *
 * A candidate is 12 digits, written either unbroken or as 4-4-4 groups with
 * the same separator twice (space, no-break space, thin space or a hyphen).
 * Digits may be ASCII or any of the common Indic scripts (Devanagari,
 * Bengali, Gurmukhi, Gujarati, Odia, Tamil, Telugu, Kannada, Malayalam);
 * one number may mix them.
 *
 * A candidate is replaced when either
 * - its first digit is 2 to 9 and the Verhoeff check digit is right (every
 *   real Aadhaar number has both; a random 12-digit number that starts
 *   with 2 to 9 passes about one time in ten), or
 * - an Aadhaar keyword (Aadhaar, Aadhar, UID, UIDAI, or the word in an
 *   Indic script) is within 40 characters before it. A typed-in or invented
 *   number next to the word is still meant as one.
 *
 * Masked forms (XXXX XXXX 1234, with X, x, * or bullet as the mask) are
 * replaced too: the last four digits are still part of an identity number.
 *
 * Left alone: a candidate inside a longer run of digits or digit groups
 * (card numbers, 13-digit barcodes), next to a letter, after a currency
 * sign, followed by a decimal part, or made only of years.
 */
final class AadhaarRule implements RedactionRule
{
    /** First code point (digit zero) of each digit block accepted besides ASCII. */
    private const ZEROS = [0x0966, 0x09E6, 0x0A66, 0x0AE6, 0x0B66, 0x0BE6, 0x0C66, 0x0CE6, 0x0D66];

    private const DIGIT = '[0-9\x{0966}-\x{096F}\x{09E6}-\x{09EF}\x{0A66}-\x{0A6F}\x{0AE6}-\x{0AEF}'
        . '\x{0B66}-\x{0B6F}\x{0BE6}-\x{0BEF}\x{0C66}-\x{0C6F}\x{0CE6}-\x{0CEF}\x{0D66}-\x{0D6F}]';
    private const MASK = '[Xx*\x{2022}]';
    private const SEP = '([ \x{00A0}\x{2009}\x{202F}\-\x{2010}\x{2011}]?)';
    /** Characters that join a candidate to a longer number when they sit between digits. */
    private const JOIN = '[ \x{00A0}\x{2009}\x{202F}\-\x{2010}\x{2011}.,\/:]';
    private const KEYWORD = '/(?:\b(?:aadhaa?r|adhaa?r|uid|uidai)\b|आधार|আধার|ਆਧਾਰ|આધાર|ଆଧାର|ஆதார்|ఆధార్|ಆಧಾರ್|ആധാർ|ആധാര്)'
        . '[^\n]{0,40}$/iu';
    private const CURRENCY = '/(?:[$£€¥₹₨]|\b(?:Rs|INR|USD|GBP|EUR|Rupees?)\.?)\s*$/iu';

    /** Verhoeff multiplication table. */
    private const D = [
        [0, 1, 2, 3, 4, 5, 6, 7, 8, 9],
        [1, 2, 3, 4, 0, 6, 7, 8, 9, 5],
        [2, 3, 4, 0, 1, 7, 8, 9, 5, 6],
        [3, 4, 0, 1, 2, 8, 9, 5, 6, 7],
        [4, 0, 1, 2, 3, 9, 5, 6, 7, 8],
        [5, 9, 8, 7, 6, 0, 4, 3, 2, 1],
        [6, 5, 9, 8, 7, 1, 0, 4, 3, 2],
        [7, 6, 5, 9, 8, 2, 1, 0, 4, 3],
        [8, 7, 6, 5, 9, 3, 2, 1, 0, 4],
        [9, 8, 7, 6, 5, 4, 3, 2, 1, 0],
    ];
    /** Verhoeff permutation table. */
    private const P = [
        [0, 1, 2, 3, 4, 5, 6, 7, 8, 9],
        [1, 5, 7, 6, 2, 8, 3, 0, 9, 4],
        [5, 8, 0, 3, 7, 9, 6, 1, 4, 2],
        [8, 9, 1, 6, 0, 4, 3, 5, 2, 7],
        [9, 4, 5, 3, 1, 2, 6, 8, 7, 0],
        [4, 2, 8, 6, 5, 7, 3, 9, 0, 1],
        [2, 7, 9, 3, 8, 0, 6, 4, 1, 5],
        [7, 0, 4, 6, 9, 1, 3, 2, 5, 8],
    ];

    public function type(): string
    {
        return 'aadhaar';
    }

    public function apply(string $text, RedactionContext $context): RedactionResult
    {
        $d = self::DIGIT;
        $m = self::MASK;
        $j = self::JOIN;
        $before = '(?<![\p{L}\p{N}\p{M}_+])(?<!' . $d . $j . ')';
        $after = '(?![\p{L}\p{N}\p{M}_])(?!' . $j . '?' . $d . ')';

        $masked = '/' . $before . '(?<!' . $m . ')(?<!' . $m . $j . ')' . $m . '{4}' . self::SEP . $m . '{4}\1' . $d . '{4}' . $after . '/u';
        $text = Redactor::replaceCallback($masked, static fn (array $x): string => $context->placeholder('aadhaar'), $text);

        $full = '/' . $before . $d . '{4}' . self::SEP . $d . '{4}\1' . $d . '{4}' . $after . '/u';
        // One pass with offsets: the lead text is read from the input, and
        // the run stays linear however many candidates a text holds.
        $text = preg_replace_callback(
            $full,
            function (array $x) use ($text, $context): string {
                [$candidate, $offset] = $x[0];
                $lead = Redactor::lead($text, $offset);
                return $this->isAadhaar($candidate, $lead) ? $context->placeholder('aadhaar') : $candidate;
            },
            $text,
            -1,
            $count,
            PREG_OFFSET_CAPTURE
        );
        if ($text === null) {
            throw new \IndianOpinion\FinetuneExport\RegexLimitExceeded('Aadhaar pattern failed: ' . preg_last_error_msg());
        }
        return new RedactionResult($text);
    }

    /**
     * True when the 12-digit string passes the Verhoeff check.
     */
    public static function verhoeff(string $digits): bool
    {
        if (preg_match('/^\d+$/D', $digits) !== 1) {
            return false;
        }
        $check = 0;
        foreach (array_reverse(str_split($digits)) as $i => $digit) {
            $check = self::D[$check][self::P[$i % 8][(int) $digit]];
        }
        return $check === 0;
    }

    /**
     * Converts the digits of a candidate to ASCII and drops separators.
     */
    public static function asciiDigits(string $candidate): string
    {
        $out = '';
        foreach (mb_str_split($candidate, 1, 'UTF-8') as $char) {
            $code = mb_ord($char, 'UTF-8');
            if ($code >= 0x30 && $code <= 0x39) {
                $out .= $char;
                continue;
            }
            foreach (self::ZEROS as $zero) {
                if ($code >= $zero && $code <= $zero + 9) {
                    $out .= (string) ($code - $zero);
                    break;
                }
            }
        }
        return $out;
    }

    private function isAadhaar(string $candidate, string $lead): bool
    {
        if (preg_match(self::CURRENCY, $lead) === 1) {
            return false;
        }
        $digits = self::asciiDigits($candidate);
        if (strlen($digits) !== 12) {
            return false;
        }
        if (preg_match(self::KEYWORD, $lead) === 1) {
            return true;
        }
        // Three years in a row (1990 2001 2024) is a list of years, not an ID.
        if (preg_match('/^(?:(?:19|20)\d\d){3}$/D', $digits) === 1) {
            return false;
        }
        return $digits[0] >= '2' && self::verhoeff($digits);
    }
}
