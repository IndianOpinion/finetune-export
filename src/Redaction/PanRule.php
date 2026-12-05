<?php

declare(strict_types=1);

namespace IndianOpinion\FinetuneExport\Redaction;

/**
 * PAN (India's Permanent Account Number): five letters, four digits, one
 * letter, for example ABCPE1234F.
 *
 * Without context a match must be in capitals and its fourth letter must be
 * one of the holder types the Income Tax Department issues: P (person),
 * C (company), H (Hindu undivided family), F (firm), A (association of
 * persons), T (trust), B (body of individuals), L (local authority),
 * J (artificial juridical person), G (government). E is accepted too, as
 * some published lists give it for limited liability partnerships. This
 * keeps ordinary capitalised codes such as COVID1234X out.
 *
 * With a PAN keyword within 40 characters before it, any fourth letter
 * counts, because the writer has said what the number is. The keyword is
 * PAN in capitals; Pan or pan only when card, no, number or a colon follows;
 * Permanent Account Number in any case; or the Hindi word पैन standing alone
 * (पैनल, "panel", does not count). Pan or pan without those words is a weak
 * keyword: it lets through only an unbroken match with a holder-type fourth
 * letter in any case (pan abcpe1234f), so Peter Pan ABCDE1234F and pan masala
 * COVID1234X stay.
 *
 * After the keyword, an unbroken match may be in any case (abcde1234f).
 * Parts split by a space, hyphen, figure dash or en dash (ABCDE 1234 F,
 * ABCDE-1234F) count in capitals. In lower or mixed case a split match counts
 * only with the same separator twice and straight after the keyword and its
 * label ("pan: abcde 1234 f"). This keeps a month, a year and a one-letter
 * word ("PAN was filed in April 2025 a year late") out.
 *
 * A GSTIN (two-digit state code, the holder's PAN, entity number, Z, check
 * character: 27ABCPE1234F1Z5) is replaced whole with the PAN placeholder,
 * because characters 3 to 12 are the PAN and leaving it whole exports the
 * PAN in readable form. The PAN part must have a holder-type fourth letter,
 * the GSTIN must be all capitals or all lower case, and only ASCII letters,
 * digits and _ count as glued on either side, so a GSTIN written straight
 * after Devanagari or CJK text (税号27ABCPE1234F1Z5) is still replaced. The
 * check character is not verified: a GSTIN with a typo still shows the PAN.
 *
 * Left alone: a PAN-shaped match glued to other letters or digits on either
 * side (XABCPE1234F, ABCPE1234FG), other than a whole GSTIN.
 */
final class PanRule implements RedactionRule
{
    private const BEFORE = '(?<![\p{L}\p{N}\p{M}_])';
    private const AFTER = '(?![\p{L}\p{N}\p{M}_])';
    private const SEP = '[ \-\x{2010}-\x{2013}]';
    /** The keyword; see the class comment. */
    private const KEYWORD = '(?:(?<![A-Za-z0-9])(?:PAN|[Pp]an(?=\s*(?::|(?i:card|no\b|number|num\b))))(?![A-Za-z])'
        . '|(?<![A-Za-z])(?i:permanent\s+account\s+(?:number|no\b))'
        . '|(?<![\p{L}\p{M}])पैन(?![\p{L}\p{M}]))';
    /** A GSTIN; see the class comment. */
    private const GSTIN = '/(?<![A-Za-z0-9_])(?:[0-9]{2}[A-Z]{3}[ABCEFGHJLPT][A-Z][0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]'
        . '|[0-9]{2}[a-z]{3}[abcefghjlpt][a-z][0-9]{4}[a-z][1-9a-z]z[0-9a-z])(?![A-Za-z0-9_])/u';
    /** Pan or pan alone; see the class comment. */
    private const WEAK_KEYWORD = '(?<![A-Za-z0-9])(?i:pan)(?![A-Za-z])';
    /** What may sit between the keyword and a lower-case split match. */
    private const LABEL = '(?:[\s:.\-#]|(?i:card|number|num|no|is)(?![A-Za-z])|(?:का|नंबर|संख्या|कार्ड|है)(?![\p{L}\p{M}]))*';

    public function type(): string
    {
        return 'pan';
    }

    public function apply(string $text, RedactionContext $context): RedactionResult
    {
        $text = Redactor::replaceCallback(self::GSTIN, static fn (array $m): string => $context->placeholder('pan'), $text);
        $strict = '/' . self::BEFORE . '[A-Z]{3}[ABCEFGHJLPT][A-Z][0-9]{4}[A-Z]' . self::AFTER . '/u';
        $text = Redactor::replaceCallback($strict, static fn (array $m): string => $context->placeholder('pan'), $text);

        $sep = self::SEP;
        $loose = '/' . self::BEFORE . '([A-Za-z]{5})(' . $sep . '?)[0-9]{4}(' . $sep . '?)([A-Za-z])' . self::AFTER . '/u';
        // One pass with offsets, so the run stays linear in the text length.
        $text = preg_replace_callback(
            $loose,
            static function (array $m) use ($text, $context): string {
                $lead = Redactor::lead($text, $m[0][1]);
                return self::counts($m, $lead) ? $context->placeholder('pan') : $m[0][0];
            },
            $text,
            -1,
            $count,
            PREG_OFFSET_CAPTURE
        );
        if ($text === null) {
            throw new \IndianOpinion\FinetuneExport\RegexLimitExceeded('PAN pattern failed: ' . preg_last_error_msg());
        }
        return new RedactionResult($text);
    }

    /**
     * Whether a loose match counts, given the text before it.
     *
     * @param array<int, array{string, int}> $m Groups: letters, separator, separator, last letter.
     */
    private static function counts(array $m, string $lead): bool
    {
        [$letters, $first, $second, $last] = [$m[1][0], $m[2][0], $m[3][0], $m[4][0]];
        if (preg_match('/' . self::KEYWORD . '[^\n]{0,40}$/u', $lead) !== 1) {
            return $first === '' && $second === ''
                && str_contains('ABCEFGHJLPT', strtoupper($letters[3]))
                && preg_match('/' . self::WEAK_KEYWORD . '[^\n]{0,40}$/u', $lead) === 1;
        }
        if ($first === '' && $second === '') {
            return true;
        }
        if (ctype_upper($letters) && ctype_upper($last)) {
            return true;
        }
        return $first !== '' && $first === $second
            && preg_match('/' . self::KEYWORD . self::LABEL . '$/uD', $lead) === 1;
    }
}
