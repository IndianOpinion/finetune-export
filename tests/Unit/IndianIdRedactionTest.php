<?php

declare(strict_types=1);

namespace IndianOpinion\FinetuneExport\Tests\Unit;

use IndianOpinion\FinetuneExport\Profile;
use IndianOpinion\FinetuneExport\Redaction\AadhaarRule;
use IndianOpinion\FinetuneExport\Redaction\AddressRule;
use IndianOpinion\FinetuneExport\Redaction\EmailRule;
use IndianOpinion\FinetuneExport\Redaction\IpRule;
use IndianOpinion\FinetuneExport\Redaction\NameRule;
use IndianOpinion\FinetuneExport\Redaction\PanRule;
use IndianOpinion\FinetuneExport\Redaction\PhoneRule;
use IndianOpinion\FinetuneExport\Redaction\RedactionContext;
use IndianOpinion\FinetuneExport\Redaction\RedactionResult;
use IndianOpinion\FinetuneExport\Redaction\RedactionRule;
use IndianOpinion\FinetuneExport\Redaction\Redactor;
use IndianOpinion\FinetuneExport\Redaction\UrlRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Aadhaar and PAN redaction (issues #12 and #13).
 *
 * Every number here is invented. The "valid" Aadhaar fixtures are patterned
 * prefixes with a computed Verhoeff check digit, so they pass the check the
 * way a real number would.
 */
final class IndianIdRedactionTest extends TestCase
{
    /**
     * @param list<RedactionRule> $rules
     */
    private function redact(string $text, array $rules): RedactionResult
    {
        return (new Redactor($rules))->redact($text, new RedactionContext(Profile::DEFAULT_PLACEHOLDERS));
    }

    /**
     * The default rules in the factory's order.
     *
     * @return list<RedactionRule>
     */
    private function all(): array
    {
        return [
            new UrlRule(), new EmailRule(), new IpRule(), new AadhaarRule(), new PanRule(), new PhoneRule(),
            new AddressRule(), new NameRule([], [], NameRule::HONORIFICS, NameRule::STOPLIST, []),
        ];
    }

    public function testVerhoeff(): void
    {
        self::assertTrue(AadhaarRule::verhoeff('2363'), 'textbook example');
        self::assertFalse(AadhaarRule::verhoeff('2364'));
        self::assertTrue(AadhaarRule::verhoeff('234567890124'));
        self::assertFalse(AadhaarRule::verhoeff('234567890123'));
        self::assertFalse(AadhaarRule::verhoeff(''));
        self::assertFalse(AadhaarRule::verhoeff('12a4'));
        // Every single-digit change and every adjacent swap is caught.
        $good = '987654321012';
        for ($i = 0; $i < 12; $i++) {
            for ($n = 0; $n <= 9; $n++) {
                $changed = substr_replace($good, (string) $n, $i, 1);
                if ($changed !== $good) {
                    self::assertFalse(AadhaarRule::verhoeff($changed), $changed);
                }
            }
            if ($i < 11 && $good[$i] !== $good[$i + 1]) {
                $swapped = substr_replace($good, $good[$i + 1] . $good[$i], $i, 2);
                self::assertFalse(AadhaarRule::verhoeff($swapped), $swapped);
            }
        }
    }

    public function testAsciiDigits(): void
    {
        self::assertSame('234567890124', AadhaarRule::asciiDigits('२३४५ ६७८९ ०१२४'));
        self::assertSame('0123456789', AadhaarRule::asciiDigits('০১২৩৪৫৬৭৮৯'));
        self::assertSame('0123456789', AadhaarRule::asciiDigits('௦௧௨௩௪௫௬௭௮௯'));
        self::assertSame('5', AadhaarRule::asciiDigits('5-٩'), 'Arabic-Indic digits are not accepted');
        self::assertSame('234567890124', AadhaarRule::asciiDigits('２３４５ ６７８９ ０１２４'), 'fullwidth');
    }

    public function testLeadStartsOnAWholeCharacter(): void
    {
        $text = 'आधार 1234';
        $offset = strpos($text, '1');
        self::assertSame('धार ', Redactor::lead($text, (int) $offset, 10), 'cut inside the first letter moves forward');
        self::assertSame('आधार ', Redactor::lead($text, (int) $offset));
        self::assertSame('', Redactor::lead($text, 0));
    }

    #[DataProvider('aadhaarFound')]
    public function testAadhaarFound(string $input, string $expected): void
    {
        $result = $this->redact($input, [new AadhaarRule()]);
        self::assertSame($expected, $result->text);
        self::assertSame(substr_count($expected, '[AADHAAR]'), $result->counts['aadhaar'] ?? 0);
    }

    /** @return array<string, array{string, string}> */
    public static function aadhaarFound(): array
    {
        return [
            'issue example, keyword, check digit wrong' => ['My Aadhaar is 2345 6789 0123.', 'My Aadhaar is [AADHAAR].'],
            'issue example unspaced' => ['My Aadhaar is 234567890123.', 'My Aadhaar is [AADHAAR].'],
            'spaces, valid' => ['Card 2345 6789 0124 was shown.', 'Card [AADHAAR] was shown.'],
            'hyphens, valid' => ['ID 9876-5432-1012 on file', 'ID [AADHAAR] on file'],
            'unbroken, valid' => ['Number 555566667771 noted', 'Number [AADHAAR] noted'],
            'no-break spaces' => ["Number 3141\u{00A0}5926\u{00A0}5351 noted", 'Number [AADHAAR] noted'],
            'narrow no-break spaces' => ["3141\u{202F}5926\u{202F}5351", '[AADHAAR]'],
            'non-breaking hyphens' => ["3141\u{2011}5926\u{2011}5351", '[AADHAAR]'],
            'in brackets' => ['(2345 6789 0124)', '([AADHAAR])'],
            'in quotes' => ['"9876 5432 1012"', '"[AADHAAR]"'],
            'colon, no space' => ['Aadhaar:234567890123,', 'Aadhaar:[AADHAAR],'],
            'end of sentence' => ['It was 2345-6789-0124.', 'It was [AADHAAR].'],
            'start of line' => ["Note\n2345 6789 0124 here", "Note\n[AADHAAR] here"],
            'two in a row' => ['2345 6789 0124, 9876 5432 1012', '[AADHAAR], [AADHAAR]'],
            'misspelt keyword' => ['Aadhar no. 1234 5678 9012', 'Aadhar no. [AADHAAR]'],
            'UID keyword' => ['UID: 1234-5678-9012', 'UID: [AADHAAR]'],
            'UIDAI keyword, lower case' => ['uidai number 000011112222', 'uidai number [AADHAAR]'],
            'Devanagari digits, valid' => ['संख्या २३४५ ६७८९ ०१२४ है', 'संख्या [AADHAAR] है'],
            'Devanagari keyword' => ['मेरा आधार नंबर २३४५ ६७८९ ०१२३ है', 'मेरा आधार नंबर [AADHAAR] है'],
            'Bengali digits, valid' => ['নম্বর ২৩৪৫ ৬৭৮৯ ০১২৪', 'নম্বর [AADHAAR]'],
            'Tamil keyword, ASCII digits' => ['ஆதார் எண் 1234 5678 9012', 'ஆதார் எண் [AADHAAR]'],
            'Gujarati digits, valid' => ['૨૩૪૫ ૬૭૮૯ ૦૧૨૪', '[AADHAAR]'],
            'masked, capitals' => ['Aadhaar XXXX XXXX 1234 verified', 'Aadhaar [AADHAAR] verified'],
            'masked, no keyword' => ['Shown as xxxx-xxxx-5678.', 'Shown as [AADHAAR].'],
            'masked, unbroken' => ['XXXXXXXX9012', '[AADHAAR]'],
            'masked, stars' => ['**** **** 4321', '[AADHAAR]'],
            'masked, bullets' => ["\u{2022}\u{2022}\u{2022}\u{2022} \u{2022}\u{2022}\u{2022}\u{2022} 4321", '[AADHAAR]'],
            // Accepted cost: a 12-digit number that passes the check is
            // replaced whatever it is. A phone number with the country code
            // is still personal data, so losing it is harmless.
            'country-code phone that happens to pass' => ['Call 919876543216', 'Call [AADHAAR]'],
            // Review of 5 December 2026: misses that are now caught.
            'en dash groups, keyword' => ["Aadhaar 2345\u{2013}6789\u{2013}0123", 'Aadhaar [AADHAAR]'],
            'en dash groups, Devanagari' => ["आधार २३४५\u{2013}६७८९\u{2013}०१२३", 'आधार [AADHAAR]'],
            'figure dash groups, valid' => ["2345\u{2012}6789\u{2012}0124", '[AADHAAR]'],
            'dotted groups after the keyword' => ['आधार नंबर २३४५.६७८९.०१२३', 'आधार नंबर [AADHAAR]'],
            'a short number after it' => ['Aadhaar 2345 6789 0123 2 copies', 'Aadhaar [AADHAAR] 2 copies'],
            'a serial number before it' => ['Sl 1 2345 6789 0124', 'Sl 1 [AADHAAR]'],
            'keyword glued to Devanagari digits' => ['आधार२३४५६७८९०१२३', 'आधार[AADHAAR]'],
            'keyword glued to ASCII digits' => ['Aadhaar234567890123', 'Aadhaar[AADHAAR]'],
            'keyword followed by a sign' => ['आधार: २३४५६७८९०१२३।', 'आधार: [AADHAAR]।'],
            'keyword with a case ending' => ['आधार-कार्ड २३४५ ६७८९ ०१२३', 'आधार-कार्ड [AADHAAR]'],
            'unbroken years that pass, keyword' => ['Aadhaar 202320242025', 'Aadhaar [AADHAAR]'],
            'CJK text around, valid' => ['身份证号码 2345 6789 0124', '身份证号码 [AADHAAR]'],
            // Issue #26: keyword-labelled numbers split loosely.
            'keyword, line breaks' => ["Aadhaar 2345\n6789\n0124 end.", 'Aadhaar [AADHAAR] end.'],
            'keyword, line breaks, check digit wrong' => ["Aadhaar 2345\n6789\n0123 end.", 'Aadhaar [AADHAAR] end.'],
            'keyword, CRLF line breaks' => ["Aadhaar 2345\r\n6789\r\n0124", 'Aadhaar [AADHAAR]'],
            'keyword, hyphen then space' => ['Aadhaar 2345-6789 0124 end.', 'Aadhaar [AADHAAR] end.'],
            'keyword, space then hyphen' => ['Aadhaar 2345 6789-0124', 'Aadhaar [AADHAAR]'],
            'keyword, two spaces' => ['Aadhaar 2345  6789  0124', 'Aadhaar [AADHAAR]'],
            'keyword, spaced hyphens' => ['Aadhaar 2345 - 6789 - 0123', 'Aadhaar [AADHAAR]'],
            'keyword, space and no-break space' => ["Aadhaar: 2345 \u{00A0}6789 \u{00A0}0124 end.", 'Aadhaar: [AADHAAR] end.'],
            'keyword, zero-width spaces' => ["Aadhaar 2345\u{200B}6789\u{200B}0124", 'Aadhaar [AADHAAR]'],
            'keyword, tabs' => ["UID\t2345\t6789\t0123", "UID\t[AADHAAR]"],
            'keyword, Devanagari, mixed' => ["आधार २३४५-६७८९ ०१२३", 'आधार [AADHAAR]'],
            'fullwidth digits, keyword' => ['Aadhaar ２３４５ ６７８９ ０１２３', 'Aadhaar [AADHAAR]'],
            'fullwidth digits, valid' => ['２３４５ ６７８９ ０１２４', '[AADHAAR]'],
            'keyword on the line before' => ["Aadhaar:\n2345 6789 0123", "Aadhaar:\n[AADHAAR]"],
            'keyword on the line before, loose' => ["Aadhaar:\n2345\n6789\n0123", "Aadhaar:\n[AADHAAR]"],
            'a number on the next line' => ["Aadhaar 2345\n6789\n0123\n2024 issued", "Aadhaar [AADHAAR]\n2024 issued"],
        ];
    }

    #[DataProvider('aadhaarLeft')]
    public function testAadhaarLeftAlone(string $input): void
    {
        self::assertSame($input, $this->redact($input, [new AadhaarRule()])->text);
    }

    /** @return array<string, array{string}> */
    public static function aadhaarLeft(): array
    {
        return [
            'check digit wrong, no keyword' => ['Order 2345 6789 0123 shipped.'],
            'country-code phone, unbroken' => ['Call 919876543210 now.'],
            'plus phone in 4-4-4 groups' => ['Call +91 9876 5432 1012.'],
            'valid but starts with 1' => ['Ref 123456789010 closed.'],
            'valid but starts with 0' => ['Ref 012345678906 closed.'],
            'keyword too far away' => ['Aadhaar enrolment centres opened in many towns this week, and order 2345 6789 0123 arrived.'],
            'card number' => ['Card 4111 1111 1111 1111 declined.'],
            'valid groups inside a card number' => ['Card 9876 5432 1012 3456 declined.'],
            'valid groups after a longer number' => ['Card 4111 9876 5432 1012 declined.'],
            'thirteen digits' => ['EAN 2345678901245 on the box.'],
            'eleven digits' => ['Ref 23456789012 only.'],
            'mixed separators' => ['Ref 2345 6789-0124 only.'],
            'separator only once' => ['Ref 2345 67890124 only.'],
            'glued to letters' => ['INV234567890124 and 234567890124X.'],
            'glued to Devanagari letters' => ['क२३४५६७८९०१२४'],
            'decimal part' => ['Total 2345 6789 0124.50 settled.'],
            'decimal comma' => ['Total 234567890124,50 settled.'],
            'after a rupee sign' => ['Budget ₹234567890124 approved.'],
            'after Rs' => ['Budget Rs. 2345 6789 0124 approved.'],
            'three years' => ['Seasons 1990 1990 1993 were dry.'],
            'Indian digit grouping' => ['Rs 2,34,56,78,90,124 in all.'],
            'dotted groups' => ['Version 2345.6789.0124 shipped.'],
            'masked card number' => ['Card XXXX XXXX XXXX 1234 declined.'],
            'masked with two digits' => ['XXXX XXXX 12'],
            'Arabic-Indic digits' => ['٢٣٤٥ ٦٧٨٩ ٠١٢٤'],
            // Review of 5 December 2026: over-redaction that is now left alone.
            'Hindi basis, three years' => ['इस आधार पर 2023 2024 2025 के आंकड़े देखें'],
            'Hindi basis, years to date' => ['इस आधार पर 1990 2001 2024 तक'],
            'Hindi basis, amount in rupees' => ['इस आधार पर कंपनी ने 2345 6789 0123 रुपये जुटाए'],
            'Hindi basic, prefix of the keyword' => ['आधारभूत ढांचे पर 234567890123 रुपये खर्च'],
            'Hindi based-on, prefix of the keyword' => ['आधारित 2345 6789 0123'],
            'keyword then three years' => ['Aadhaar data for 2022 2023 2024 shows growth'],
            'UID then three years' => ['UID 2022 2023 2024 rows'],
            'three years after the keyword, hyphens' => ['आधार 2022-2023-2024'],
            'Hindi rupee abbreviation, Devanagari digits' => ['रु. २३४५६७८९०१२४ का बजट'],
            'Hindi rupee word before' => ['रुपये 234567890124 का बजट'],
            'Bengali taka before' => ['টাকা ২৩৪৫৬৭৮৯০১২৪ খরচ'],
            'rupees after the number' => ['Budget 234567890124 rupees approved.'],
            'dotted groups without keyword' => ['Build २३४५.६७८९.०१२४'],
            'short number glued after by a hyphen' => ['Ref 2345 6789 0124-5 only.'],
            'card number with a valid tail group' => ['Card 4111 2345 6789 0124 declined.'],
            'card number with a valid head group' => ['Card 2345 6789 0124 1111 declined.'],
            'CJK years' => ['2023年 2024年 2025年'],
            // Issue #26: loose splits count only after the keyword, and the
            // usual guards still apply to them.
            'line breaks, valid, no keyword' => ["Totals\n2345\n6789\n0124"],
            'two spaces, valid, no keyword' => ['Ref 2345  6789  0124 only.'],
            'keyword two lines up' => ["Aadhaar\n\n2345 6789 0123"],
            'keyword, loose card number' => ['Aadhaar card 2345 6789-0123 4567 declined.'],
            'keyword, loose years' => ["Aadhaar data 2022\n2023\n2024"],
            'keyword, loose, after a rupee sign' => ['Aadhaar fee ₹ 2345 6789-0123'],
            'keyword, loose, too many separators' => ['Aadhaar 2345     6789     0123'],
            'fullwidth digits, check digit wrong, no keyword' => ['２３４５ ６７８９ ０１２３'],
        ];
    }

    #[DataProvider('panFound')]
    public function testPanFound(string $input, string $expected): void
    {
        $result = $this->redact($input, [new PanRule()]);
        self::assertSame($expected, $result->text);
        self::assertSame(substr_count($expected, '[PAN]'), $result->counts['pan'] ?? 0);
    }

    /** @return array<string, array{string, string}> */
    public static function panFound(): array
    {
        return [
            'issue example, keyword, fourth letter D' => ['My PAN is ABCDE1234F.', 'My PAN is [PAN].'],
            'person' => ['Filed under ABCPE1234F today.', 'Filed under [PAN] today.'],
            'company' => ['Company AAACZ9999K filed.', 'Company [PAN] filed.'],
            'Hindu undivided family' => ['AAAHQ1111Z', '[PAN]'],
            'firm, trust, government' => ['AAAFQ1111Z AAATQ1111Z AAAGQ1111Z', '[PAN] [PAN] [PAN]'],
            'in brackets' => ['(ABCPE1234F)', '([PAN])'],
            'after a colon' => ['PAN:ABCPE1234F,', 'PAN:[PAN],'],
            'possessive' => ["ABCPE1234F's return", "[PAN]'s return"],
            'end of sentence' => ['It is ABCPE1234F.', 'It is [PAN].'],
            'lower case with keyword' => ['pan abcpe1234f', 'pan [PAN]'],
            'mixed case with keyword' => ['PAN card AbCdE1234f', 'PAN card [PAN]'],
            'spaced with keyword' => ['PAN: ABCDE 1234 F', 'PAN: [PAN]'],
            'hyphenated with keyword' => ['PAN no. ABCDE-1234-F', 'PAN no. [PAN]'],
            'long keyword' => ['Permanent Account Number ABCDE1234F', 'Permanent Account Number [PAN]'],
            'Hindi keyword' => ['पैन नंबर ABCDE1234F है', 'पैन नंबर [PAN] है'],
            'Devanagari text around' => ['संख्या ABCPE1234F है', 'संख्या [PAN] है'],
            'spaced once, capitals, keyword' => ['PAN: ABCPE 1234F', 'PAN: [PAN]'],
            'lower-case keyword with a colon' => ['pan: abcpe 1234 f', 'pan: [PAN]'],
            'Pan card in title case' => ['Pan card ABCDE1234F', 'Pan card [PAN]'],
            'PAN number in title case' => ['Pan No. abcde1234f', 'Pan No. [PAN]'],
            'Hindi keyword, spaced lower case' => ['पैन: abcde 1234 f', 'पैन: [PAN]'],
            'keyword glued to CJK' => ['PAN番号 ABCDE1234F', 'PAN番号 [PAN]'],
            'en dash parts, capitals' => ["PAN ABCDE\u{2013}1234\u{2013}F", 'PAN [PAN]'],
            // QA review of 5 December 2026: characters 3 to 12 of a GSTIN are
            // the PAN, so the whole GSTIN goes.
            'GSTIN' => ['GSTIN 27ABCPE1234F1Z5 on the bill.', 'GSTIN [PAN] on the bill.'],
            'GSTIN in lower case' => ['gstin: 27abcpe1234f1z5', 'gstin: [PAN]'],
            'two GSTINs' => ['Seller 29AAACZ9999K1ZX, buyer 07AAAFQ1111Z2Z9.', 'Seller [PAN], buyer [PAN].'],
            'GSTIN with a wrong check character' => ['GSTIN 27ABCPE1234F1Z0 here', 'GSTIN [PAN] here'],
            'GSTIN spaced around the PAN' => ['GSTIN 27 ABCPE1234F 1Z5', 'GSTIN 27 [PAN] 1Z5'],
            'GSTIN in Devanagari text' => ['जीएसटी नंबर: 27ABCPE1234F1Z5।', 'जीएसटी नंबर: [PAN]।'],
            'GSTIN glued to CJK' => ['税号27ABCPE1234F1Z5', '税号[PAN]'],
            'GSTIN after a full-width colon' => ['GST番号：27ABCPE1234F1Z5', 'GST番号：[PAN]'],
        ];
    }

    #[DataProvider('panLeft')]
    public function testPanLeftAlone(string $input): void
    {
        self::assertSame($input, $this->redact($input, [new PanRule()])->text);
    }

    /** @return array<string, array{string}> */
    public static function panLeft(): array
    {
        return [
            'fourth letter not a holder type' => ['Code ABCDE1234F printed.'],
            'capitalised word and digits' => ['The COVID1234X batch.'],
            'lower case, no keyword' => ['token abcpe1234f here'],
            'spaced, no keyword' => ['Ref ABCPE 1234 F here'],
            // QA review of 5 December 2026: GSTIN-shaped codes that are not
            // a GSTIN carrying a PAN stay.
            'GSTIN shape, fourth letter not a holder type' => ['Batch 12ABCDE1234F1Z5 shipped'],
            'GSTIN shape glued to a letter' => ['Code 27ABCPE1234F1Z5X printed'],
            'GSTIN shape without the Z' => ['Part 27ABCPE1234F1A5 here'],
            'GSTIN shape with entity number 0' => ['Part 27ABCPE1234F0Z5 here'],
            'GSTIN shape in mixed case' => ['Mixed 27AbCPE1234F1Z5 case'],
            'UN body UIN' => ['UIN 9917UNO00001OSS for a UN body'],
            'five digits' => ['ABCPE12345F'],
            'three digits' => ['ABCPE123F'],
            'no final letter' => ['ABCPE1234'],
            'extra leading letter' => ['XABCPE1234F'],
            'extra trailing letter' => ['ABCPE1234FG'],
            'vehicle registration' => ['Car MH12AB1234 seized.'],
            'IFSC' => ['IFSC HDFC0001234 branch.'],
            'standard name' => ['ISO9001 and IS14543 certified.'],
            'keyword too far away' => ['PAN-India rollout of the new scheme continues across many states, code ABCDE1234F.'],
            'Japan is not the keyword' => ['Japan abcde1234f'],
            // Review of 5 December 2026: over-redaction that is now left alone.
            'month, year and a after PAN' => ['Her PAN was filed in April 2025 a year late.'],
            'month, year and I after PAN' => ['Link your PAN with Aadhaar by March 2026 I think.'],
            'month, year and a, lower case' => ['Link PAN and Aadhaar before march 2026 a deadline.'],
            'place, year and A after PAN' => ['The PAN India scheme reaches Delhi 2024 A list.'],
            'Peter Pan' => ['Peter Pan sold ABCDE1234F stamps'],
            'pan masala' => ['pan masala brand COVID1234X'],
            'Hindi panel is not the keyword' => ['पैनल ने ABCDE1234F कोड दिया'],
            'Hindi panel, spaced capitals' => ['पैनल ने APRIL 2025 A रिपोर्ट दी'],
        ];
    }

    /** Both rules in the default set, with the phone rule after them (issue repros). */
    public function testDefaultRuleSet(): void
    {
        $result = $this->redact(
            'My Aadhaar is 2345 6789 0123. My PAN is ABCDE1234F. Call +91 98765 43210 or +91 9876 5432 1012.',
            $this->all()
        );
        self::assertSame('My Aadhaar is [AADHAAR]. My PAN is [PAN]. Call [PHONE] or [PHONE].', $result->text);
        self::assertSame(['aadhaar' => 1, 'pan' => 1, 'phone' => 2], $result->counts);
        // The existing phone traps are untouched by the new rules.
        $text = 'Between 1998 and 2024 2025 2026 sales grew. It cost Rs 1234567890. Room 12345 on floor 3.';
        self::assertSame($text, $this->redact($text, $this->all())->text);
    }
}
