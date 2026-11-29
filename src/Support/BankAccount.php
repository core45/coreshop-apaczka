<?php

declare(strict_types=1);

namespace Core45\Apaczka\Support;

/**
 * A cash on delivery payout account number: a Polish NRB (26 digits) or an IBAN, both checked
 * with the ISO 13616 mod-97 checksum, so a typo cannot send the payouts to another account.
 */
final class BankAccount
{
    private const string POLAND = 'PL';

    private const int NRB_LENGTH = 26;

    /**
     * The account without spaces or dashes, uppercased; an NRB stays without its country code.
     * Null when it is neither a valid NRB nor a valid IBAN.
     */
    public static function normalize(string $account): ?string
    {
        $compact = strtoupper(str_replace([' ', '-'], '', trim($account)));

        if (preg_match('/^\d{'.self::NRB_LENGTH.'}\z/', $compact) === 1) {
            return self::isValidIban(self::POLAND.$compact) ? $compact : null;
        }

        return self::isValidIban($compact) ? $compact : null;
    }

    /**
     * Two letters, two check digits and up to 30 letters or digits, whose rearranged number
     * (country and check digits moved to the end, letters as 10..35) leaves 1 modulo 97.
     */
    private static function isValidIban(string $iban): bool
    {
        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}\z/', $iban) !== 1) {
            return false;
        }

        $remainder = 0;

        foreach (str_split(substr($iban, 4).substr($iban, 0, 4)) as $character) {
            $digits = ctype_digit($character) ? $character : (string) (ord($character) - 55);

            foreach (str_split($digits) as $digit) {
                $remainder = ($remainder * 10 + (int) $digit) % 97;
            }
        }

        return $remainder === 1;
    }
}
