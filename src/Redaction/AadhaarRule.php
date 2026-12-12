<?php

declare(strict_types=1);

namespace IndianOpinion\FinetuneExport\Redaction;

/**
 * Aadhaar numbers (India's 12-digit resident identity number).
 *
 * A candidate is 12 digits, written either unbroken or as 4-4-4 groups with
 * the same separator twice (space, no-break space, thin space, a hyphen, a
 * figure dash or an en dash, which word processors put between digits).
 * Digits may be ASCII, fullwidth, or any of the common Indic scripts
 * (Devanagari, Bengali, Gurmukhi, Gujarati, Odia, Tamil, Telugu, Kannada,
 * Malayalam); one number may mix them.
 *
 * A candidate is replaced when either
 * - its first digit is 2 to 9 and the Verhoeff check digit is right (every
 *   real Aadhaar number has both; a random 12-digit number that starts
 *   with 2 to 9 passes about one time in ten), or
 * - an Aadhaar keyword (Aadhaar, Aadhar, UID, UIDAI, or the word in an
 *   Indic script) is within 40 characters before it. A typed-in or invented
 *   number next to the word is still meant as one. The Indic word must stand
 *   alone (आधारभूत, "basic", does not count), and the Hindi phrase आधार पर
 *   ("on the basis of") does not count. The keyword may sit on the line
 *   before the number (one line break, as a `<br>` leaves it). After the
 *   keyword, dots also count as a group separator, and the number may be
 *   glued to the keyword.
 *
 * After the keyword the groups may also be split loosely: each separator a
 * run of up to four spaces, tabs, line breaks, zero-width characters,
 * hyphens, dashes or dots, in any mix (2345 6789-0124, 2345<br>6789<br>0124,
 * 2345  6789  0124). Without the keyword a mixed or loose split is left
 * alone, because columns and lists of four-digit numbers are common.
 *
 * Masked forms (XXXX XXXX 1234, with X, x, * or bullet as the mask) are
 * replaced too: the last four digits are still part of an identity number.
 *
 * Left alone: a candidate next to another group of four or more digits
 * (card numbers, 13-digit barcodes) or joined to a longer number by a hyphen,
 * dot, comma, slash or colon; a candidate after a +country code; one glued to
 * a letter other than the keyword; one after a currency sign or word, or
 * followed by a rupee or taka word; one followed by a decimal part; and three
 * years in groups (2022 2023 2024), even after the keyword. A short number
 * next to it (a serial number, "2 copies") does not block it.
 */
final class AadhaarRule implements RedactionRule
{
    /** First code point (digit zero) of each digit block accepted besides ASCII. */
    private const ZEROS = [0x0966, 0x09E6, 0x0A66, 0x0AE6, 0x0B66, 0x0BE6, 0x0C66, 0x0CE6, 0x0D66, 0xFF10];

    private const DIGIT = '[0-9\x{0966}-\x{096F}\x{09E6}-\x{09EF}\x{0A66}-\x{0A6F}\x{0AE6}-\x{0AEF}'
        . '\x{0B66}-\x{0B6F}\x{0BE6}-\x{0BEF}\x{0C66}-\x{0C6F}\x{0CE6}-\x{0CEF}\x{0D66}-\x{0D6F}\x{FF10}-\x{FF19}]';
    private const MASK = '[Xx*\x{2022}]';
    /** Group separator of a masked form. */
    private const SEP = '([ \x{00A0}\x{2009}\x{202F}\-\x{2010}-\x{2013}]?)';
    /** Group separator of a full number; a dot only counts after the keyword (see isAadhaar). */
    private const FULL_SEP = '([ \x{00A0}\x{2009}\x{202F}\-\x{2010}-\x{2013}.]?)';
    /** Characters that join a candidate to a longer number when they sit between digits. */
    private const JOIN = '[ \x{00A0}\x{2009}\x{202F}\-\x{2010}-\x{2013}.,\/:]';
    /** The same without the spaces: these always join. */
    private const HARD_JOIN = '[\-\x{2010}-\x{2013}.,\/:]';
    private const SPACE = '[ \x{00A0}\x{2009}\x{202F}]';
    /**
     * One character of a loose group separator, accepted only after the
     * keyword: spaces, tabs, line breaks, zero-width characters, hyphens,
     * dashes and dots.
     */
    private const LOOSE = '[ \t\r\n\x{00A0}\x{2009}\x{202F}\x{200B}-\x{200D}\x{2060}\x{FEFF}\-\x{2010}-\x{2013}.]';
    /** LOOSE without the line breaks. */
    private const LOOSE_INLINE = '[ \t\x{00A0}\x{2009}\x{202F}\x{200B}-\x{200D}\x{2060}\x{FEFF}\-\x{2010}-\x{2013}.]';
    /** The keyword within 40 characters before, across at most one line break. */
    private const KEYWORD_NEAR = '(?=[\s\S]{0,40}\z)[^\n]*(?:\n[^\n]*)?\z';
    /**
     * The keyword. Latin forms must not touch other Latin letters; Indic forms
     * must not touch other letters or vowel signs, and आधार पर ("on the basis
     * of") is not the keyword.
     */
    private const KEYWORD_PART = '(?:(?<![A-Za-z0-9])(?:aadhaa?r|adhaa?r|uidai|uid)(?![A-Za-z])'
        . '|(?<![\p{L}\p{M}])(?:आधार|আধার|ਆਧਾਰ|આધાર|ଆଧାର|ஆதார்|ఆధార్|ಆಧಾರ್|ആധാർ|ആധാര്)(?![\p{L}\p{M}])'
        . '(?!\s+पर(?![\p{L}\p{M}])))';
    private const CURRENCY = '/(?:[$£€¥₹₨৳]|(?<![A-Za-z])(?:Rs|INR|USD|GBP|EUR|Rupees?|Tk)\.?'
        . '|(?<![\p{L}\p{M}])(?:रु\.?|रुपये|रुपए|रुपया|টাকা))\s*$/iu';
    private const CURRENCY_AFTER = '/^\s*(?:(?:Rupees?|INR|taka)(?![A-Za-z])|(?:रुपये|रुपए|रुपया|रु\.?|টাকা)(?![\p{L}\p{M}]))/iu';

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

        // A letter before the number and a space before or after it are
        // judged in isAadhaar(), which sees the text around the candidate.
        $h = self::HARD_JOIN;
        $fullBefore = '(?<![\p{N}_+])(?<!' . $d . $h . ')';
        $fullAfter = '(?![\p{L}\p{N}\p{M}_])(?!' . $h . $d . ')';
        $full = '/' . $fullBefore . $d . '{4}' . self::FULL_SEP . $d . '{4}\1' . $d . '{4}' . $fullAfter . '/u';
        // One pass with offsets: the lead text is read from the input, and
        // the run stays linear however many candidates a text holds.
        $text = preg_replace_callback(
            $full,
            function (array $x) use ($text, $context): string {
                [$candidate, $offset] = $x[0];
                $lead = Redactor::lead($text, $offset);
                $tail = substr($text, $offset + strlen($candidate), 64);
                return $this->isAadhaar($candidate, $x[1][0], $lead, $tail) ? $context->placeholder('aadhaar') : $candidate;
            },
            $text,
            -1,
            $count,
            PREG_OFFSET_CAPTURE
        );
        if ($text === null) {
            throw new \IndianOpinion\FinetuneExport\RegexLimitExceeded('Aadhaar pattern failed: ' . preg_last_error_msg());
        }

        // Second pass, keyword only: groups split by line breaks, runs of
        // spaces, zero-width characters or a mix of separators (issue #26).
        $l = self::LOOSE . '{1,4}';
        $loose = '/' . $fullBefore . $d . '{4}' . $l . $d . '{4}' . $l . $d . '{4}' . $fullAfter . '/u';
        $text = preg_replace_callback(
            $loose,
            function (array $x) use ($text, $context): string {
                [$candidate, $offset] = $x[0];
                $lead = Redactor::lead($text, $offset);
                $tail = substr($text, $offset + strlen($candidate), 64);
                return $this->isAadhaar($candidate, ' ', $lead, $tail, true) ? $context->placeholder('aadhaar') : $candidate;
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

    /**
     * @param string $separator The group separator, or '' for an unbroken number.
     * @param string $lead      Text before the candidate.
     * @param string $tail      Text after the candidate (may end inside a character).
     * @param bool   $loose     A loosely split candidate: only the keyword makes it one.
     */
    private function isAadhaar(string $candidate, string $separator, string $lead, string $tail, bool $loose = false): bool
    {
        $d = self::DIGIT;
        // A loose candidate is joined to a neighbouring group by the same
        // characters as its own groups, except a line break: a number on the
        // next line is a separate one.
        $s = $loose ? self::LOOSE_INLINE . '{1,4}' : self::SPACE;
        if (preg_match(self::CURRENCY, $lead) === 1 || preg_match(self::CURRENCY_AFTER, $tail) === 1) {
            return false;
        }
        $digits = self::asciiDigits($candidate);
        if (strlen($digits) !== 12) {
            return false;
        }
        // Another group of four or more digits, or a +country code, next to
        // it: part of a longer number. A shorter number is a separate token.
        if (
            preg_match('/(?:' . $d . '{4}|\+' . $d . '{1,3})' . $s . '$/uD', $lead) === 1
            || preg_match('/^' . $s . $d . '{4}/u', $tail) === 1
        ) {
            return false;
        }
        $keyword = preg_match('/' . self::KEYWORD_PART . self::KEYWORD_NEAR . '/iu', $lead) === 1;
        if ($loose && !$keyword) {
            return false;
        }
        // Glued to a letter: only the keyword itself may touch it.
        if (preg_match('/[\p{L}\p{M}]$/uD', $lead) === 1 && preg_match('/' . self::KEYWORD_PART . '$/iuD', $lead) !== 1) {
            return false;
        }
        if ($separator === '.' && !$keyword) {
            return false;
        }
        // Three years in groups (2022 2023 2024) is a list of years, not an
        // ID, even after the keyword ("Aadhaar data for 2022 2023 2024").
        // Unbroken, it counts after the keyword like any other number.
        if (
            preg_match('/^(?:(?:19|20)\d\d){3}$/D', $digits) === 1
            && ($separator !== '' || !$keyword)
        ) {
            return false;
        }
        if ($keyword) {
            return true;
        }
        return $digits[0] >= '2' && self::verhoeff($digits);
    }
}
