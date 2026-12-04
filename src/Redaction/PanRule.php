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
 * With a PAN keyword (PAN, Permanent Account Number, or the Hindi word)
 * within 40 characters before it, any fourth letter and any letter case
 * count, and the three parts may be split by one space or hyphen
 * (ABCDE 1234 F), because the writer has said what the number is.
 *
 * Left alone: a match glued to other letters or digits on either side, so a
 * PAN inside a GSTIN (27ABCPE1234F1Z5) is not replaced.
 */
final class PanRule implements RedactionRule
{
    private const BEFORE = '(?<![\p{L}\p{N}\p{M}_])';
    private const AFTER = '(?![\p{L}\p{N}\p{M}_])';
    private const KEYWORD = '/(?:\bPAN\b|\bpermanent\s+account\s+(?:number|no\b)|पैन)[^\n]{0,40}$/iu';

    public function type(): string
    {
        return 'pan';
    }

    public function apply(string $text, RedactionContext $context): RedactionResult
    {
        $strict = '/' . self::BEFORE . '[A-Z]{3}[ABCEFGHJLPT][A-Z][0-9]{4}[A-Z]' . self::AFTER . '/u';
        $text = Redactor::replaceCallback($strict, static fn (array $m): string => $context->placeholder('pan'), $text);

        $loose = '/' . self::BEFORE . '[A-Za-z]{5}[ \-]?[0-9]{4}[ \-]?[A-Za-z]' . self::AFTER . '/u';
        // One pass with offsets, so the run stays linear in the text length.
        $text = preg_replace_callback(
            $loose,
            static function (array $m) use ($text, $context): string {
                [$candidate, $offset] = $m[0];
                $lead = Redactor::lead($text, $offset);
                return preg_match(self::KEYWORD, $lead) === 1 ? $context->placeholder('pan') : $candidate;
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
}
